<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Audience;
use App\Access\ClubFunction;
use App\Access\Module;
use App\Entity\Schedule;
use App\Entity\SchedulePlan;
use App\Enum\SchedulePlanType;
use App\Plans\PendingChanges;
use App\Plans\StructureMark;
use App\Plans\ValidationImpact;
use App\Service\ScheduleCapabilityResolver;
use App\Service\SchedulePlanProvisioner;
use App\Service\WriteTargetSeasonResolver;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * « Ne pas retravailler le planning » (lot 5, étendu à tout plan au lot 12) : la version visée adopte ce qui attend,
 * sans régénérer ni déplacer de séance. La version visée est la version en vigueur, à défaut la version chargée (plan en
 * préparation). Plan de saison validé : {@see PendingChanges::apply} ; tout autre plan :
 * {@see PendingChanges::alignWithoutRegenerating}. Le plan n'est plus « à revoir » ensuite (la marque s'éteint).
 *
 * Exige le jeton de ce qui est vu (`confirmChanges`, celui de `GET …/pending-impact`) : sans lui, ou sur une annonce
 * qui a changé depuis, 409 `changes_to_confirm` avec l'annonce du jour, rien écrit. Refus 409 aussi sans version, avec
 * une version de travail ouverte (`work_version_open`), sans rien à revoir (ni marque, ni réglage en attente), pendant
 * une génération dans la saison. Un plan inconnu ou d'un autre club répond le même 404. Le jeton est relu sous le
 * verrou de la saison, et sous celui de l'entrée de calendrier pour un plan de période.
 */
#[AsController]
#[ClubFunction(module: Module::PLANNING, audience: Audience::MANAGER)]
final class ApplyPendingChangesController extends AbstractController implements SeasonScopedWriteInterface
{
    use ResolvesCurrentClubTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly SchedulePlanProvisioner $schedulePlanProvisioner,
        private readonly ScheduleCapabilityResolver $capabilityResolver,
        private readonly WriteTargetSeasonResolver $writeTargetSeasonResolver,
        private readonly PendingChanges $pendingChanges,
        private readonly ValidationImpact $validationImpact,
        private readonly StructureMark $structureMark,
        // L'instant réel : la marque se compare à la naissance d'une version, qui est réelle.
        #[Autowire(service: 'app.clock.real')]
        private readonly ClockInterface $realClock,
    ) {}

    // SEC-13 — la cible est le plan nommé dans l'URL ; sa saison gouverne le garde « archivée ».
    public function writeTargetSeasonId(Request $request): ?string
    {
        $id = $request->attributes->get('id');

        return \is_string($id) ? $this->writeTargetSeasonResolver->ofSchedulePlan($id) : null;
    }

    #[Route('/api/schedule_plans/{id}/apply-pending-changes', name: 'api_schedule_plan_apply_pending_changes', methods: ['POST'])]
    public function __invoke(string $id, Request $request): JsonResponse
    {
        try {
            $plan = $this->entityManager->getRepository(SchedulePlan::class)->find($id);
        } catch (Throwable) {
            $plan = null;
        }
        $currentClubId = $this->resolveCurrentClubId($this->requestStack);
        if (!$plan instanceof SchedulePlan || (null !== $currentClubId && $plan->getClubId() !== $currentClubId)) {
            return $this->json(['error' => 'Plan introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $isSeason = SchedulePlanType::SEASON === $plan->getType();
        $entryId = $plan->getCalendarEntryId();
        $clubId = (string) $plan->getClubId();
        $seasonId = $plan->getSeasonId();
        if ($this->capabilityResolver->inFlightInSeason($clubId, $seasonId)) {
            return $this->json(['code' => 'generation_in_progress', 'error' => 'Une génération est en cours — attendez sa fin avant de valider ces modifications.'], Response::HTTP_CONFLICT);
        }
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $request->getContent(), true) ?: [];
        $token = \is_string($body['confirmChanges'] ?? null) ? $body['confirmChanges'] : null;

        $outcome = $this->entityManager->wrapInTransaction(function () use ($id, $isSeason, $entryId, $seasonId, $clubId, $token): string|JsonResponse {
            // Ordre des clés : saison → entrée (patron de « Charger »).
            $this->schedulePlanProvisioner->lockPlanScope(SchedulePlanProvisioner::seasonScopeKey($seasonId));
            if (!$isSeason && null !== $entryId) {
                $this->schedulePlanProvisioner->lockPlanScope($entryId);
            }
            // Relu sous le verrou de la saison : une génération lancée entre le premier contrôle et le verrou réécrirait
            // l'étoile et ferait naître une version sur l'état d'avant le geste.
            if ($this->capabilityResolver->inFlightInSeason($clubId, $seasonId)) {
                return $this->json(['code' => 'generation_in_progress', 'error' => 'Une génération est en cours — attendez sa fin avant de valider ces modifications.'], Response::HTTP_CONFLICT);
            }
            $inForceId = $this->entityManager->getConnection()->fetchOne('SELECT chosen_schedule_id FROM schedule_plan WHERE id = ?', [$id]);
            $inForceId = \is_string($inForceId) ? $inForceId : null;
            // Une version de travail ouverte se valide ou se supprime : adopter ce qui attend dans la version en vigueur
            // pendant qu'elle le porte aussi ferait deux vérités. Lue par la maison de la version chargée.
            $loaded = $this->schedulePlanProvisioner->lockSourceScheduleIdOfPlan($id);
            if (null !== $inForceId && null !== $loaded && $loaded !== $inForceId) {
                return $this->json(['code' => 'work_version_open', 'error' => 'Une version de travail est ouverte : validez-la ou supprimez-la.'], Response::HTTP_CONFLICT);
            }
            $targetId = $inForceId ?? $loaded;
            $target = null === $targetId ? null : $this->entityManager->find(Schedule::class, $targetId);
            if (!$target instanceof Schedule || null === $this->pendingChanges->of($id)['review']) {
                return $this->json(['error' => 'Aucune modification n\'attend la validation.'], Response::HTTP_CONFLICT);
            }
            if ($this->validationImpact->ofPendingChanges($id)['token'] !== $token) {
                return 'changes_to_confirm';
            }
            if ($isSeason && null !== $inForceId) {
                $this->pendingChanges->apply($id);
            } else {
                $this->pendingChanges->alignWithoutRegenerating($id, $target);
            }
            // Le planning suit la structure du jour : il n'est plus « à revoir ».
            $this->structureMark->clear($id, DateTimeImmutable::createFromInterface($this->realClock->now()));

            return $target->getId();
        });
        if ($outcome instanceof JsonResponse) {
            return $outcome;
        }
        if ('changes_to_confirm' === $outcome) {
            // L'annonce du jour, contrôle d'incohérences compris, hors du verrou (le moteur peut prendre du temps).
            return $this->json([
                'code' => 'changes_to_confirm',
                'error' => 'Ce qui change a bougé depuis l\'annonce : confirmez la liste du jour.',
                ...$this->validationImpact->pendingBody($id, $clubId, $seasonId),
            ], Response::HTTP_CONFLICT);
        }

        return $this->json(['id' => $outcome], Response::HTTP_OK);
    }
}
