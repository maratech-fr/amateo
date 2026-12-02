<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Audience;
use App\Access\ClubFunction;
use App\Access\Module;
use App\Entity\Schedule;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Enum\LockLevel;
use App\Enum\ScheduleStatus;
use App\Plans\LoadFeasibility;
use App\Plans\PlanStates;
use App\Service\AuditTrail;
use App\Service\ScheduleCapabilityResolver;
use App\Service\SchedulePlanProvisioner;
use App\Service\WriteTargetSeasonResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * « Charger cette version » (lot 5 conception, PR 3) : une seule définition, pour tout plan. Remet l'état de travail
 * du plan de la version d'après sa copie du froid ({@see PlanStates::restore}), puis fait d'elle la version chargée
 * (★) — sans rien générer. La prochaine « Régénérer » repart d'elle, ses verrous compris.
 *
 * Refus nommés, tous avant la moindre écriture : version inconnue ou d'un autre club (le même 404) ; version non
 * terminée, disparue ou changée entre-temps (relue sous le verrou) ; génération en cours dans la saison ; version qui ne se charge pas ({@see LoadFeasibility} : version en
 * vigueur du plan de saison, ou sans copie), `{code: 'load_blocked', error}` — le même texte que la capacité
 * `loadBlockedReason`. Seuls les réglages du planning sont remis, jamais la structure. Écrit une trace `lock.changed` agrégée (le nombre de verrous
 * de la version, jamais une ligne par verrou).
 */
#[AsController]
#[ClubFunction(module: Module::PLANNING, audience: Audience::MANAGER)]
final class LoadVersionController extends AbstractController implements SeasonScopedWriteInterface
{
    use ResolvesCurrentClubTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly SchedulePlanProvisioner $schedulePlanProvisioner,
        private readonly ScheduleCapabilityResolver $capabilityResolver,
        private readonly WriteTargetSeasonResolver $writeTargetSeasonResolver,
        private readonly PlanStates $planStates,
        private readonly LoadFeasibility $loadFeasibility,
        private readonly AuditTrail $auditTrail,
    ) {}

    // SEC-13 — la cible est le Schedule nommé dans l'URL (id de version).
    public function writeTargetSeasonId(Request $request): ?string
    {
        $id = $request->attributes->get('id');

        return \is_string($id) ? $this->writeTargetSeasonResolver->ofSchedule($id) : null;
    }

    #[Route('/api/schedules/{id}/load', name: 'api_schedule_load', methods: ['POST'])]
    public function __invoke(string $id): JsonResponse
    {
        try {
            $version = $this->entityManager->getRepository(Schedule::class)->find($id);
        } catch (Throwable) {
            $version = null;
        }

        // Une version introuvable OU d'un autre club répond le MÊME 404 : on ne révèle jamais qu'elle existe.
        $currentClubId = $this->resolveCurrentClubId($this->requestStack);
        if (!$version instanceof Schedule || (null !== $currentClubId && $version->getClubId() !== $currentClubId)) {
            return $this->json(['error' => 'Planning introuvable.'], Response::HTTP_NOT_FOUND);
        }

        if (ScheduleStatus::COMPLETED !== $version->getStatus()) {
            return $this->json(['error' => 'Seule une version terminée peut être chargée.'], Response::HTTP_CONFLICT);
        }

        $versionId = $version->getId();
        $planId = $version->getSchedulePlanId();
        $entryId = $this->schedulePlanProvisioner->periodEntryIdOf($version);
        $refusal = $this->entityManager->wrapInTransaction(function () use ($version, $versionId, $planId, $entryId): ?JsonResponse {
            // Ordre des clés : fenêtres du club → saison → entrée. La clé de saison sérialise deux chargements,
            // l'écriture des modifications en attente, « Régénérer » (tout plan) et la première génération d'une version
            // de SAISON ; celle de l'entrée, une version de période avec la validation de cette période. Limite : la
            // première génération d'une version de période ne prend aucune de ces clés ; seule la relecture « génération
            // en cours » ci-dessous la voit, et une telle génération mise en file juste après cette relecture n'est pas
            // arrêtée.
            $this->schedulePlanProvisioner->lockPlanScope(SchedulePlanProvisioner::seasonScopeKey($version->getSeasonId()));
            if (null !== $entryId) {
                $this->schedulePlanProvisioner->lockPlanScope($entryId);
            }

            // La version elle-même, relue sous le verrou et en SQL (`find()` la rendrait depuis l'identity map) : une
            // validation qui vient de commiter a pu la supprimer (une sœur), ou une génération la faire repartir en solve.
            // Même relecture et mêmes refus que `ValidateScheduleController`.
            $fresh = $this->entityManager->getConnection()->fetchOne('SELECT status FROM schedule WHERE id = :id', ['id' => $versionId]);
            if (false === $fresh) {
                return $this->json(['error' => 'Cette version n\'existe plus — rechargez le planning.'], Response::HTTP_CONFLICT);
            }
            if (ScheduleStatus::COMPLETED->value !== $fresh) {
                return $this->json(['error' => 'Cette version a changé entre-temps — rechargez le planning.'], Response::HTTP_CONFLICT);
            }

            // Relu sous le verrou : une génération réécrirait l'état et l'étoile à sa complétion, charger maintenant
            // serait écrasé.
            if ($this->capabilityResolver->inFlightInSeason($version->getClubId(), $version->getSeasonId())) {
                return $this->json(['code' => 'generation_in_progress', 'error' => 'Une génération est en cours — attendez sa fin avant de charger une autre version.'], Response::HTTP_CONFLICT);
            }

            // Un plan de période se charge sur toute version, celle en vigueur comprise ; le plan de saison jamais sur
            // la sienne. Le pointeur du plan ne bouge pas.
            $blocked = $this->loadFeasibility->blockedReason($version);
            if (null !== $blocked) {
                return $this->json(['code' => 'load_blocked', 'error' => $blocked], Response::HTTP_CONFLICT);
            }

            $this->planStates->restore($planId, $this->planStates->of($versionId));
            $this->schedulePlanProvisioner->pointLockSource($planId, $versionId);

            return null;
        });
        if ($refusal instanceof JsonResponse) {
            return $refusal;
        }

        // RGPD — « Charger » adopte en bloc les verrous d'une version : UN événement agrégé portant un compteur. Le
        // re-pointage à la complétion d'une génération (worker, sans acteur) n'est pas ce geste et n'est pas tracé.
        $actor = $this->getUser();
        $this->auditTrail->record(
            AuditAction::LOCK_CHANGED,
            $actor instanceof User ? $actor->getId() : null,
            $version->getClubId(),
            'Schedule',
            $versionId,
            ['count' => $this->countHardLocks($versionId)],
        );

        return $this->json(['id' => $versionId, 'status' => $version->getStatus()->value], Response::HTTP_OK);
    }

    /** Le nombre de séances verrouillées en dur de la version chargée : le compteur de la trace. */
    private function countHardLocks(string $scheduleId): int
    {
        return (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM schedule_slot_template WHERE schedule_id = :sid AND lock_level = :lvl',
            ['sid' => $scheduleId, 'lvl' => LockLevel::HARD->value],
        );
    }
}
