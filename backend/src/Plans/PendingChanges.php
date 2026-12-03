<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Fixture;
use App\Entity\PlanTeamLink;
use App\Entity\Schedule;
use App\Enum\SchedulePlanType;
use App\Service\FixtureVenueLossMarker;
use App\Service\OrphanedFixtureFinder;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SchedulePlanProvisioner;
use App\Structure\FamilyCatalog;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Ce qui attend la validation du planning de saison (lot 5) : l'état de travail du plan comparé à la copie de sa
 * version en vigueur, sur les seuls champs froids ({@see PlanState::changesTo}), et la présence d'une version de
 * travail chargée. Aucune famille n'attend sans version en vigueur, ni pour un plan de période ; le bandeau de tout plan
 * dit en plus ce qui est à revoir ({@see self::of}).
 *
 * « Valider ces modifications » ({@see self::apply}, {@see self::alignWithoutRegenerating}) fait valoir ce qui attend
 * sur la version en vigueur, sans régénérer : ce sont les SEULS écrivains de la version en vigueur (exception à « seule
 * la version chargée se modifie »), et ils n'en écrivent que le coach de ses séances, son entrée figée, son empreinte,
 * et pour le plan de saison sa copie du froid.
 */
final readonly class PendingChanges
{
    /** La famille des cases de passerelle d'un planning ({@see PlanTeamLink}). */
    private const string LINK_CASES = 'PlanTeamLink';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlanStates $planStates,
        private PlanComposition $planComposition,
        private ScheduleConstraintBuilder $constraintBuilder,
        private OrphanedFixtureFinder $orphanedFixtureFinder,
        private FixtureVenueLossMarker $fixtureVenueLossMarker,
        private ClockInterface $clock,
        #[Autowire(service: 'cache.schedule')]
        private TagAwareCacheInterface $scheduleCache,
        private SchedulePlanProvisioner $schedulePlanProvisioner,
        private SessionCoaches $sessionCoaches,
        private StructureMark $structureMark,
        private FamilyCatalog $catalog,
    ) {}

    /**
     * Le bandeau d'un plan, quel qu'il soit (lot 12). `review` : `structure` si le plan est marqué
     * ({@see StructureMark}), sinon `settings` si un réglage du plan de saison validé attend sans copie de travail, sinon
     * null. `canApply` : quelque chose est à revoir et aucune copie de travail n'est ouverte ; `canRework` : une version
     * en vigueur, sans copie de travail. Les familles en attente (`changes`) ne concernent que le plan de saison validé.
     *
     * @return array{pending: bool, hasWorkVersion: bool, changes: list<array{family: string, count: int, cold: bool}>, review: ?string, canApply: bool, canRework: bool}
     */
    public function of(string $planId): array
    {
        $plan = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT club_id, type, chosen_schedule_id FROM schedule_plan WHERE id = ?',
            [$planId],
        );
        if (false === $plan) {
            return ['pending' => false, 'hasWorkVersion' => false, 'changes' => [], 'review' => null, 'canApply' => false, 'canRework' => false];
        }
        $inForce = \is_string($plan['chosen_schedule_id']) ? $plan['chosen_schedule_id'] : null;

        $changes = null !== $inForce && SchedulePlanType::SEASON->value === $plan['type'] ? $this->changesOf($planId, $inForce)->lines() : [];
        // La version chargée, lue par sa maison (le pointeur s'il désigne une version terminée du plan, sinon la dernière
        // version terminée) : une version de travail supprimée rend la main à la précédente.
        $loaded = $this->schedulePlanProvisioner->lockSourceScheduleIdOfPlan($planId);
        $hasWorkVersion = null !== $inForce && null !== $loaded && $loaded !== $inForce;
        $today = $this->structureMark->todayOfCurrentClub();
        $marked = null !== $today && [] !== $this->structureMark->markedAmong((string) $plan['club_id'], [$planId], $today);
        $review = match (true) {
            $marked => 'structure',
            !$hasWorkVersion && [] !== $changes => 'settings',
            default => null,
        };

        return [
            'pending' => [] !== $changes || $hasWorkVersion,
            'hasWorkVersion' => $hasWorkVersion,
            'changes' => $changes,
            'review' => $review,
            'canApply' => null !== $review && !$hasWorkVersion,
            'canRework' => null !== $inForce && !$hasWorkVersion,
        ];
    }

    /**
     * Un réglage du plan diffère de la copie de sa version chargée ({@see PlanChanges::changesSettings}) : ce que
     * « Charger » perdrait. Faux sans version chargée ou sans copie.
     */
    public function unsavedSettings(string $planId): bool
    {
        $loaded = $this->schedulePlanProvisioner->lockSourceScheduleIdOfPlan($planId);
        if (null === $loaded || !$this->planStates->has($loaded)) {
            return false;
        }

        return $this->changesOf($planId, $loaded)->changesSettings();
    }

    /** Ce qui diffère entre la copie de la version en vigueur et l'état de travail du plan ({@see self::changesBetween}). */
    public function changesOf(string $planId, string $inForceId): PlanChanges
    {
        return $this->changesBetween($planId, $this->planStates->of($inForceId), $this->planStates->capture($planId));
    }

    /**
     * Maison unique de la règle du bandeau, lue par le bandeau, « Retravailler », le contrôle d'incohérences et
     * l'annonce de validation. Reçoit deux copies BRUTES. Des deux côtés, une ligne dont l'équipe, le gymnase, le coach
     * ou la passerelle n'existe plus ne compte pas (une ligne orpheline de l'état de travail n'est pas une modification).
     *
     * Les cases de passerelle ({@see self::LINK_CASES}) ne parlent que des entraînements : une case décochée vaut une
     * case absente (son intensité ne se compare pas), donc une passerelle créée ou dont le type change ne compte pas.
     * Une passerelle supprimée compte « retirée » si sa case était cochée en vigueur et que ses deux équipes existent
     * encore (une équipe supprimée n'ajoute rien pour ses passerelles).
     */
    public function changesBetween(string $planId, PlanState $inForce, PlanState $after): PlanChanges
    {
        // Seules les familles qu'une copie de ce plan porte se comparent : une clé de structure restée dans une copie
        // d'avant le lot 12 n'est pas une modification (la structure se lit en direct).
        $type = SchedulePlanType::from((string) $this->entityManager->getConnection()->fetchOne('SELECT type FROM schedule_plan WHERE id = ?', [$planId]));
        $carried = [];
        foreach ($this->catalog->coldOf($type) as $class) {
            $carried[substr($class, (int) strrpos($class, '\\') + 1)] = true;
        }
        $before = array_intersect_key($this->planStates->withoutDeadReferences($planId, $inForce)->toArray(), $carried);
        $now = array_intersect_key($this->planStates->withoutDeadReferences($planId, $after)->toArray(), $carried);
        $before[self::LINK_CASES] = $this->checkedCases($before[self::LINK_CASES] ?? [])
            + $this->removedLinkCases($planId, $inForce->toArray()[self::LINK_CASES] ?? [], $before[self::LINK_CASES] ?? []);
        $now[self::LINK_CASES] = $this->checkedCases($now[self::LINK_CASES] ?? []);

        return new PlanState($before)->changesTo(new PlanState($now));
    }

    /**
     * « Valider ces modifications » : la version en vigueur du plan de saison adopte l'état de travail, sans régénérer.
     * Elle écrit, et rien d'autre de la version : sa copie du froid (l'état de travail du jour) ; le coach de ses
     * séances, aligné sur les coachs principaux du jour ({@see SessionCoaches::align}) ; son entrée figée et son empreinte, recalculées sur l'état adopté, sans greffe. Aucune séance ne change
     * de place, de jour, d'heure, de gymnase ni de verrou ; aucune version ne naît.
     *
     * Hors de la version, comme toute validation du froid : les lignes manquantes des plans de période sont posées
     * ({@see PlanComposition::ensureLines}), aucun planning de période n'est supprimé ni ne change de règles (ADR-0008), la date du changement
     * de froid est posée (quand du froid change), les matchs d'un gymnase disparu repassent « à placer ». Les gardes (plan de saison, version en vigueur, jeton,
     * génération en cours, verrou de la saison) sont celles de l'appelant.
     */
    public function apply(string $planId): void
    {
        $plan = $this->entityManager->getConnection()->fetchAssociative('SELECT club_id, season_id, chosen_schedule_id FROM schedule_plan WHERE id = ?', [$planId]);
        $inForce = false === $plan || !\is_string($plan['chosen_schedule_id']) ? null : $this->entityManager->find(Schedule::class, $plan['chosen_schedule_id']);
        if (!$inForce instanceof Schedule) {
            throw new LogicException(\sprintf('Le plan %s n\'a pas de version en vigueur : rien ne se valide sans régénérer.', $planId));
        }
        $clubId = $inForce->getClubId();
        $seasonId = $inForce->getSeasonId();

        $this->entityManager->wrapInTransaction(function () use ($planId, $inForce, $clubId, $seasonId): void {
            $changes = $this->changesOf($planId, $inForce->getId());
            $adopted = $this->planStates->capture($planId);

            $this->planStates->store($inForce, $adopted);
            // La référence se rafraîchit ci-dessous avec toute l'entrée figée.
            $this->sessionCoaches->align($inForce, false);

            // L'entrée figée et l'empreinte, sur l'état adopté (patron de la transcription) : le cache du payload ne
            // voit pas les écritures SQL ci-dessus.
            $this->scheduleCache->invalidateTags([ScheduleConstraintBuilder::cacheTag($clubId)]);
            $payload = $this->constraintBuilder->buildForPlan($planId, versionId: $inForce->getId());
            $inForce->setSnapshotData($payload)
                ->setSnapshotHash(ScheduleConstraintBuilder::fingerprint($payload, $this->planStates->travelRuleIn($adopted)))
                ->setPayloadGraft(null);
            $this->entityManager->flush();

            $this->planComposition->ensureLines($seasonId);
            if ($changes->changesCold()) {
                $this->entityManager->getConnection()->executeStatement(
                    'UPDATE schedule_plan SET cold_changed_at = ? WHERE id = ?',
                    [$this->clock->now()->format(\DATE_ATOM), $planId],
                );
            }
            $this->fixtureVenueLossMarker->mark(array_map(
                static fn (Fixture $fixture): string => $fixture->getId(),
                $this->orphanedFixtureFinder->orphanedFixtures($clubId, $seasonId),
            ));
            $this->scheduleCache->invalidateTags([ScheduleConstraintBuilder::cacheTag($clubId)]);
        });
    }

    /**
     * « Ne pas retravailler le planning » hors du plan de saison validé (lot 12 : plan de période, plan en préparation) :
     * le coach des séances de `$target` s'aligne sur les coachs principaux du jour ({@see SessionCoaches::align}). Sans
     * réglage en attente ({@see self::unsavedSettings}), l'entrée figée et l'empreinte de `$target` sont recalculées sur
     * le plan du jour, sans greffe (patron de {@see self::apply}) ; avec un réglage en attente, seules les lignes de coach
     * de l'entrée figée changent et l'empreinte reste (« périmé » reste dit). Ni copie du froid adoptée, ni lignes posées,
     * ni date de changement de froid. Les gardes sont celles de l'appelant.
     */
    public function alignWithoutRegenerating(string $planId, Schedule $target): void
    {
        if ($this->unsavedSettings($planId)) {
            $this->sessionCoaches->align($target);

            return;
        }

        $this->sessionCoaches->align($target, false);
        $this->scheduleCache->invalidateTags([ScheduleConstraintBuilder::cacheTag($target->getClubId())]);
        $payload = $this->constraintBuilder->buildForPlan($planId, versionId: $target->getId());
        $target->setSnapshotData($payload)
            ->setSnapshotHash(ScheduleConstraintBuilder::fingerprint($payload, $this->constraintBuilder->travelRuleOf($planId)))
            ->setPayloadGraft(null);
        $this->entityManager->flush();
    }

    /**
     * @param array<string, array<string, mixed>> $cases
     *
     * @return array<string, array<string, mixed>>
     */
    private function checkedCases(array $cases): array
    {
        return array_filter($cases, static fn (array $case): bool => true === ($case['participates'] ?? false));
    }

    /**
     * Les cases cochées de la copie brute en vigueur dont la passerelle n'existe plus et dont les deux équipes vivent.
     *
     * @param array<string, array<string, mixed>> $raw   les cases de la copie brute
     * @param array<string, array<string, mixed>> $alive les cases gardées (références vivantes)
     *
     * @return array<string, array<string, mixed>>
     */
    private function removedLinkCases(string $planId, array $raw, array $alive): array
    {
        $candidates = array_diff_key($this->checkedCases($raw), $alive);
        if ([] === $candidates) {
            return [];
        }
        $plan = $this->entityManager->getConnection()->fetchAssociative('SELECT club_id, season_id FROM schedule_plan WHERE id = ?', [$planId]);
        if (false === $plan) {
            return [];
        }
        $idsOf = function (string $table, array $ids) use ($plan): array {
            $found = $this->entityManager->getConnection()->fetchFirstColumn(
                \sprintf('SELECT id FROM %s WHERE club_id = ? AND season_id = ? AND id IN (%s)', $table, implode(', ', array_fill(0, \count($ids), '?'))),
                [$plan['club_id'], $plan['season_id'], ...$ids],
            );

            return array_fill_keys(array_map(strval(...), $found), true);
        };
        $links = $idsOf('team_link', array_values(array_unique(array_map(static fn (array $case): string => (string) ($case['teamLinkId'] ?? ''), $candidates))));
        $teams = $idsOf('team', array_values(array_unique(array_merge(...array_map(static fn (array $case): array => [(string) ($case['teamAId'] ?? ''), (string) ($case['teamBId'] ?? '')], array_values($candidates))))));

        return array_filter($candidates, static fn (array $case): bool => !isset($links[(string) ($case['teamLinkId'] ?? '')])
            && isset($teams[(string) ($case['teamAId'] ?? '')], $teams[(string) ($case['teamBId'] ?? '')]));
    }
}
