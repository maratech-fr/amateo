<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Audience;
use App\Access\ClubFunction;
use App\Access\Module;
use App\Entity\Fixture;
use App\Entity\Schedule;
use App\Enum\ScheduleStatus;
use App\Plans\PendingChanges;
use App\Plans\PlanChanges;
use App\Plans\PlanComposition;
use App\Plans\PlanStates;
use App\Plans\SessionCoaches;
use App\Plans\StructureMark;
use App\Plans\ValidationImpact;
use App\Service\FixtureVenueLossMarker;
use App\Service\OrphanedFixtureFinder;
use App\Service\OverlayManager;
use App\Service\ScheduleCapabilityResolver;
use App\Service\SchedulePlanProvisioner;
use App\Service\VersionEditability;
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
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Choose a COMPLETED version: the manager settles on it and the plan POINTS at
 * it (ADR-0002 inv. 1). A validated plan, season or period, is reworked (lots 5 and 6).
 *
 * "Validated" is not a status — it is derived from the pointer, which is the
 * single truth. Choosing a version also DELETES its siblings of the same scope
 * (season versions share calendarEntryId=null, a period's versions share that
 * period's id): the plan holds the one version that counts, not a graveyard.
 * Validating never deletes a period plan and needs no token, whatever cold
 * change it brings (ADR-0008); the request body is ignored. Validating a
 * season version while another one is in force also adopts what waits since
 * (the working state of the day, by {@see PendingChanges::apply}): no session
 * moves, nothing waits afterwards. A sibling still
 * generating blocks the choice (409) — a running solve cannot be deleted out
 * from under the worker.
 */
#[ClubFunction(module: Module::PLANNING, audience: Audience::MANAGER)]
final class ValidateScheduleController extends AbstractController implements SeasonScopedWriteInterface
{
    use ResolvesCurrentClubTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly OverlayManager $overlayManager,
        private readonly SchedulePlanProvisioner $schedulePlanProvisioner,
        private readonly ScheduleCapabilityResolver $capabilityResolver,
        private readonly WriteTargetSeasonResolver $writeTargetSeasonResolver,
        private readonly OrphanedFixtureFinder $orphanedFixtureFinder,
        private readonly FixtureVenueLossMarker $fixtureVenueLossMarker,
        private readonly VersionEditability $versionEditability,
        private readonly PlanStates $planStates,
        private readonly PlanComposition $planComposition,
        private readonly ValidationImpact $validationImpact,
        private readonly ClockInterface $clock,
        private readonly StructureMark $structureMark,
        private readonly PendingChanges $pendingChanges,
        private readonly SessionCoaches $sessionCoaches,
        #[Autowire(service: 'app.clock.real')]
        private readonly ClockInterface $realClock,
    ) {}

    // SEC-13 — la cible est le Schedule nommé dans l'URL (id de version).
    public function writeTargetSeasonId(Request $request): ?string
    {
        $id = $request->attributes->get('id');

        return \is_string($id) ? $this->writeTargetSeasonResolver->ofSchedule($id) : null;
    }

    #[Route('/api/schedules/{id}/validate', name: 'api_schedule_validate', methods: ['POST'])]
    public function __invoke(string $id): JsonResponse
    {
        try {
            $schedule = $this->entityManager->getRepository(Schedule::class)->find($id);
        } catch (Throwable) {
            $schedule = null;
        }

        if (!$schedule instanceof Schedule) {
            return $this->json(['error' => 'Planning introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $currentClubId = $this->resolveCurrentClubId($this->requestStack);
        if (null !== $currentClubId && $schedule->getClubId() !== $currentClubId) {
            return $this->json(['error' => 'Accès refusé.'], Response::HTTP_FORBIDDEN);
        }

        // Note : le statut est RE-VÉRIFIÉ sous le verrou (voir plus bas). Ce pré-contrôle
        // n'existe que pour rendre un 409 franc sans ouvrir de transaction.
        if (ScheduleStatus::COMPLETED !== $schedule->getStatus()) {
            return $this->json(['error' => 'Seul un planning terminé peut être validé.'], Response::HTTP_CONFLICT);
        }

        // TOUT ce qui décide vit sous le verrou de portée du plan, DANS la transaction :
        // `pg_advisory_xact_lock` n'existe qu'en transaction, et lire les sœurs ou le
        // pointeur avant de le prendre laisse deux validations concurrentes décider sur
        // la même photo. Avant la bascule, cette course ne faisait que mal poser deux
        // statuts, et ARCHIVED rendait tout récupérable. Désormais les sœurs sont
        // SUPPRIMÉES : deux validations simultanées (deux onglets, un double-clic)
        // détruiraient DÉFINITIVEMENT toutes les versions de la saison et laisseraient
        // `chosen_schedule_id` nommer une ligne morte.
        //
        // La portée est celle du linkSchedule : les versions de saison partagent
        // `season:{id}`, celles d'une période l'id de cette période — sérialiser sur une
        // autre clé ne protégerait rien.
        //
        // ADR-0002 C4 : l'entrée-période se dérive du PLAN (plan.calendarEntryId), plus de
        // schedule.calendarEntryId (redondant, même valeur). periodEntryIdOf LÈVE si le
        // schedule n'a pas de plan (ruling 2026-07-17) : un schedule sans plan ne se fait
        // JAMAIS passer pour le socle — l'ancien `null === calendarEntryId` l'y faisait
        // retomber, et valider ce faux-socle aurait supprimé TOUTES les versions de la saison.
        $entryId = $this->schedulePlanProvisioner->periodEntryIdOf($schedule);
        $planId = $schedule->getSchedulePlanId(); // non-null ici : periodEntryIdOf a levé sinon

        return $this->entityManager->wrapInTransaction(function () use ($schedule, $entryId, $planId): JsonResponse {
            $this->schedulePlanProvisioner->lockPlanScope($entryId ?? SchedulePlanProvisioner::seasonScopeKey($schedule->getSeasonId()));

            // RELIRE la version elle-même sous le verrou. Sérialiser le scan des sœurs
            // ne suffit pas : l'entité en mémoire a été chargée AVANT le verrou, et la
            // requête qui vient de commiter a pu la supprimer (c'était une de SES sœurs)
            // ou la faire repartir en solve. Sans ça, la seconde validation pointerait le
            // plan sur une ligne MORTE — `chosen_schedule_id` est une colonne guid nue,
            // aucune FK ne l'arrête — puis supprimerait la survivante : zéro version,
            // pointeur fantôme, club renvoyé au wizard avec ses matchs.
            //
            // La relecture se fait en SQL, pas via refresh()/find() : `refresh()` sur une
            // ligne disparue ne lève RIEN (il SELECTe puis hydrate zéro ligne — voir
            // BasicEntityPersister::refresh) et laisse l'entité MANAGED avec son état
            // d'avant le verrou ; `find()` la rendrait depuis l'identity map sans toucher
            // la base. Les deux répondraient « COMPLETED » sur une version morte.
            $fresh = $this->entityManager->getConnection()->fetchOne(
                'SELECT status FROM schedule WHERE id = :id',
                ['id' => $schedule->getId()],
            );
            if (false === $fresh) {
                return $this->json(['error' => 'Cette version n\'existe plus — rechargez le planning.'], Response::HTTP_CONFLICT);
            }
            if (ScheduleStatus::COMPLETED->value !== $fresh) {
                return $this->json(['error' => 'Cette version a changé entre-temps — rechargez le planning.'], Response::HTTP_CONFLICT);
            }

            // Seule la version chargée se valide : valider celle qu'on consulte détruirait la version
            // où le gestionnaire travaille. Lu sous le verrou, avec le même verdict que la capacité.
            if (VersionEditability::NOT_LOADED === $this->versionEditability->check($schedule)) {
                return $this->json(['code' => VersionEditability::NOT_LOADED, 'error' => VersionEditability::NOT_LOADED_VALIDATE_MESSAGE], Response::HTTP_CONFLICT);
            }

            // Les versions sœurs de MÊME portée = MÊME plan (C4 : schedulePlanId, plus
            // calendarEntryId). Une sœur en cours de solve bloque : on ne supprime pas un
            // planning sous les pieds du worker qui l'écrit.
            /** @var list<Schedule> $versions */
            $versions = $this->entityManager->getRepository(Schedule::class)->findBy([
                'clubId' => $schedule->getClubId(),
                'seasonId' => $schedule->getSeasonId(),
                'schedulePlanId' => $planId,
            ]);
            $siblings = [];
            foreach ($versions as $sibling) {
                if ($sibling->getId() === $schedule->getId()) {
                    continue;
                }
                if ($this->capabilityResolver->isInFlight($sibling)) {
                    return $this->json(['error' => 'Une autre version est en cours de génération — attendez sa fin avant de valider.'], Response::HTTP_CONFLICT);
                }
                $siblings[] = $sibling;
            }

            // ADR-0008 : valider ne supprime aucun planning de période et n'exige aucun jeton, quoi que change le froid ;
            // l'annonce ({@see ValidationImpact}) dit ce qui change, pour information.
            $currentlyChosen = $this->schedulePlanProvisioner->chosenOfSeasonPlan($schedule->getSeasonId());
            $socleChanges = null === $entryId && $schedule->getId() !== $currentlyChosen && $this->planStates->has($schedule->getId());

            // Pointeur + suppression des versions sœurs commitent ensemble (un échec en cours de route ne doit pas
            // laisser un plan à moitié basculé).
            // Ce que la validation change, lu avant de pointer (après, la version en vigueur est celle-ci et rien ne change).
            $changes = null === $currentlyChosen ? new PlanChanges([]) : $this->validationImpact->ofVersion($schedule)['changes'];
            // La date de la dernière validation qui a changé du froid : une doléance reçue avant porte la mention.
            if ($changes->changesCold()) {
                $this->entityManager->getConnection()->executeStatement(
                    'UPDATE schedule_plan SET cold_changed_at = ? WHERE id = ?',
                    [$this->clock->now()->format(\DATE_ATOM), $planId],
                );
            }

            // ADR-0002 inv. 1 — VALIDER = POINTER. Seule vérité : « validé » se dérive
            // du pointeur, il n'y a plus de statut pour le dire.
            if (!$this->schedulePlanProvisioner->choose($schedule)) {
                throw new ConflictHttpException('Cette version n\'est rattachée à aucun planning — impossible de la choisir.');
            }

            // La ★ (photo chargée) peut être posée sur une sœur qu'on s'apprête à
            // supprimer : la repointer sur la version choisie, dont la photo devient
            // la vérité (inv. 17 — la ★ reste, c'est l'auto-POINTEUR qui est mort).
            // Lot 4 : la ★ du socle vit sur son plan.
            if (null === $entryId) {
                $loadedId = $this->schedulePlanProvisioner->lockSourceScheduleIdOfPlan($planId);
                foreach ($siblings as $sibling) {
                    if ($sibling->getId() === $loadedId) {
                        $this->schedulePlanProvisioner->pointLockSource($planId, $schedule->getId());
                        break;
                    }
                }
            }

            // Le plan de la période pointe déjà sa version choisie : choose() ci-dessus
            // a posé chosenScheduleId sur le plan (SEASON ou période), source unique de
            // la version active depuis le lot D-b — plus de pointeur inverse sur l'entrée.

            // inv. 1 : les versions non choisies sont SUPPRIMÉES (plus de filet
            // ARCHIVED). Les pointeurs ont tous été déplacés sur la gagnante ci-dessus.
            foreach ($siblings as $sibling) {
                $this->overlayManager->deleteVersion($sibling);
            }

            // Une ligne manquante d'un plan de période naît décochée ({@see PlanComposition::ensureLines}) ; ses règles,
            // copiées à sa naissance, ne suivent pas le socle qui entre en vigueur (ADR-0008).
            if ($socleChanges) {
                $this->planComposition->ensureLines($schedule->getSeasonId());
            }
            // La structure décide, le planning suit : la version qui entre en vigueur adopte ce qui attend depuis sa
            // naissance (sa copie, le coach de ses séances, son entrée figée), sans déplacer de séance. Après les lignes
            // manquantes : son entrée figée se recalcule sur le plan complet.
            if ($socleChanges && null !== $currentlyChosen) {
                $this->pendingChanges->apply($planId);
            } else {
                // Les séances suivent les coachs principaux du jour (lot 12), sans rien déplacer.
                $this->sessionCoaches->align($schedule);
            }
            // Un changement de structure rend « à revoir » les plans de période où son équipe ou son gymnase est coché.
            $this->structureMark->markWhereChecked($schedule->getClubId(), $schedule->getSeasonId(), $changes);
            // Le planning validé suit la structure du jour : il n'est plus « à revoir ».
            $this->structureMark->clear($planId, DateTimeImmutable::createFromInterface($this->realClock->now()));

            // P2-52 (RMM-10) — LA VALIDATION EST LA GÂCHETTE. Un match pointant une salle
            // disparue (gymnase supprimé, ou pointeur laissé pendouillant par une exploration
            // « Charger cette version ») est dépointé ICI, à parité stricte avec la route
            // d'annonce `validate-impact` (MÊME prédicat, `OrphanedFixtureFinder`). N=0 →
            // `mark([])` ne touche RIEN, la validation reste byte-identique à hier. N>0 → les
            // matchs repassent « à placer » avec la raison persistante venue_lost, heure conservée.
            $orphanedIds = array_map(
                static fn (Fixture $fixture): string => $fixture->getId(),
                $this->orphanedFixtureFinder->orphanedFixtures($schedule->getClubId(), $schedule->getSeasonId()),
            );
            $this->fixtureVenueLossMarker->mark($orphanedIds);

            return $this->json(['id' => $schedule->getId(), 'chosen' => true], Response::HTTP_OK);
        });
    }
}
