<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Schedule;
use App\Enum\SchedulePlanType;
use App\Service\OrphanedFixtureFinder;
use App\Service\SchedulePlanProvisioner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ce que change une validation du planning de saison (lot 5), maison unique de l'annonce : la liste famille par
 * famille ({@see PlanChanges}), les séances qui changeront de coach ({@see SessionCoaches::gapOf}), et le jeton de ce
 * qui est vu, familles et séances (exigé par « Valider ces modifications »). « Ne pas retravailler le planning » s'annonce
 * pour tout plan ({@see self::pendingBody}).
 *
 * Une ligne de champ froid porte `cold: true` ; une séance déplacée s'annonce pour information, un verrou ne s'annonce
 * pas. Valider ne supprime aucun planning de période (ADR-0008). Valider la version déjà en vigueur, une version de
 * période, ou une version sans copie à comparer, n'annonce aucune famille ; les séances qui changeront de coach
 * s'annoncent toujours.
 */
final readonly class ValidationImpact
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SchedulePlanProvisioner $schedulePlanProvisioner,
        private PlanStates $planStates,
        private PendingChanges $pendingChanges,
        private InForceCoherence $inForceCoherence,
        private OrphanedFixtureFinder $orphanedFixtureFinder,
        private SessionCoaches $sessionCoaches,
    ) {}

    /**
     * La forme servie par l'annonce (et par le refus `changes_to_confirm`).
     *
     * @param array{changes: PlanChanges, token: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string, sessions: int}>} $impact
     *
     * @return array{changes: list<array{family: string, count: int, cold: bool}>, changesToken: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string, sessions: int}>}
     */
    public static function served(array $impact): array
    {
        return [
            'changes' => $impact['changes']->lines(),
            'changesToken' => $impact['token'],
            'coachChanges' => $impact['coachChanges'],
        ];
    }

    /**
     * Valider cette version : ce qui change entre la copie de la version en vigueur et l'état de travail du jour, plus
     * les séances déplacées d'une version à l'autre.
     *
     * @return array{changes: PlanChanges, token: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string, sessions: int}>}
     */
    public function ofVersion(Schedule $version): array
    {
        if (null !== $this->schedulePlanProvisioner->periodEntryIdOf($version)) {
            return $this->impact(new PlanChanges([]), $version);
        }
        $inForceId = $this->schedulePlanProvisioner->chosenOfSeasonPlan($version->getSeasonId());
        if ($inForceId === $version->getId()) {
            return $this->impact(new PlanChanges([]), $version);
        }
        if (null === $inForceId || !$this->planStates->has($inForceId) || !$this->planStates->has($version->getId())) {
            // Aucune copie à comparer : rien ne s'annonce.
            return $this->impact(new PlanChanges([]), $version);
        }

        // Valider adopte l'état de travail du jour ({@see PendingChanges::apply}) : la comparaison porte sur lui, pas sur
        // la copie de la version, qu'une modification faite après sa naissance laisserait en arrière.
        $planId = $version->getSchedulePlanId();
        $changes = $this->pendingChanges->changesOf($planId, $inForceId)
            ->withMovedSessions($this->movedSessions($inForceId, $version->getId()));

        return $this->impact($changes, $version);
    }

    /**
     * « Ne pas retravailler le planning », pour tout plan (lot 12) : la version visée est la version en vigueur, à
     * défaut la version chargée (plan en préparation) ; ses séances qui changeront de coach s'annoncent. Les familles
     * en attente ne concernent que le plan de saison validé.
     *
     * @return array{changes: PlanChanges, token: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string, sessions: int}>}
     */
    public function ofPendingChanges(string $planId): array
    {
        $plan = $this->entityManager->getConnection()->fetchAssociative('SELECT type, chosen_schedule_id FROM schedule_plan WHERE id = ?', [$planId]);
        $inForceId = false !== $plan && \is_string($plan['chosen_schedule_id']) ? $plan['chosen_schedule_id'] : null;
        $targetId = $inForceId ?? $this->schedulePlanProvisioner->lockSourceScheduleIdOfPlan($planId);
        $changes = false !== $plan && null !== $inForceId && SchedulePlanType::SEASON->value === $plan['type']
            ? $this->pendingChanges->changesOf($planId, $inForceId)
            : new PlanChanges([]);

        return $this->impact($changes, null === $targetId ? null : $this->entityManager->find(Schedule::class, $targetId));
    }

    /**
     * L'annonce de « Valider ces modifications » (et le corps de son refus `changes_to_confirm`) : la forme de
     * `validate-impact`, plus le contrôle d'incohérences avec le planning en vigueur ({@see InForceCoherence}).
     *
     * `$withCheck` : le contrôle appelle le moteur (jusqu'à six demandes) ; il n'est fait que pour un gestionnaire, seul
     * à pouvoir valider, et quand quelque chose est à revoir ({@see PendingChanges::of}). Sans lui, `checkPerformed` est
     * faux et les listes du contrôle sont vides.
     *
     * @return array<string, mixed>
     */
    public function pendingBody(string $planId, string $clubId, string $seasonId, bool $withCheck = true): array
    {
        $review = $this->pendingChanges->of($planId)['review'];
        $performed = $withCheck && null !== $review;
        // Un changement de structure ne laisse aucune ligne dans la copie : toute la version est contrôlée.
        $check = $performed ? $this->inForceCoherence->check($planId, 'structure' === $review) : ['incoherences' => [], 'missingSessions' => [], 'inconclusive' => false];

        return [
            ...$this->orphanedFixtureFinder->impact($clubId, $seasonId),
            ...self::served($this->ofPendingChanges($planId)),
            'incoherences' => $check['incoherences'],
            'missingSessions' => $check['missingSessions'],
            'checkInconclusive' => $check['inconclusive'],
            'checkPerformed' => $performed,
        ];
    }

    /**
     * `$target` : la version dont la validation aligne les séances ; ses séances qui changeront de coach s'annoncent
     * ({@see SessionCoaches::gapOf}).
     *
     * @return array{changes: PlanChanges, token: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string, sessions: int}>}
     */
    private function impact(PlanChanges $changes, ?Schedule $target = null): array
    {
        $coachChanges = $target instanceof Schedule ? $this->sessionCoaches->gapOf($target) : [];

        return [
            'changes' => $changes,
            // Le jeton de la liste vue : ce qui change, familles et séances qui changeront de coach.
            'token' => hash('sha256', $changes->token() . '|' . json_encode($coachChanges, \JSON_THROW_ON_ERROR)),
            'coachChanges' => $coachChanges,
        ];
    }

    /**
     * Les séances déplacées d'une version à l'autre : une séance (équipe, gymnase, jour, heure, durée) que l'autre version
     * ne place pas, comptée du côté qui en a le plus. Un verrou n'est pas une place : il ne compte pas.
     */
    private function movedSessions(string $inForceId, string $versionId): int
    {
        $placements = function (string $scheduleId): array {
            $counts = [];
            foreach ($this->entityManager->getConnection()->fetchFirstColumn(
                'SELECT team_id || \'|\' || venue_id || \'|\' || day_of_week || \'|\' || to_char(start_time, \'HH24:MI\') || \'|\' || duration_minutes FROM schedule_slot_template WHERE schedule_id = ?',
                [$scheduleId],
            ) as $placement) {
                $counts[(string) $placement] = ($counts[(string) $placement] ?? 0) + 1;
            }

            return $counts;
        };
        $before = $placements($inForceId);
        $after = $placements($versionId);
        $gone = 0;
        $arrived = 0;
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $placement) {
            $difference = ($after[$placement] ?? 0) - ($before[$placement] ?? 0);
            $arrived += max(0, $difference);
            $gone += max(0, -$difference);
        }

        return max($gone, $arrived);
    }
}
