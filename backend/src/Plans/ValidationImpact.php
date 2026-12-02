<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Coach;
use App\Entity\Schedule;
use App\Enum\SchedulePlanType;
use App\Enum\TeamCoachRole;
use App\Service\OrphanedFixtureFinder;
use App\Service\SchedulePlanProvisioner;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ce que change une validation du planning de saison (lot 5), maison unique de l'annonce : la liste famille par
 * famille ({@see PlanChanges}), le coach qui tiendra les séances d'une équipe dont le coach principal change, et le
 * jeton de la liste vue (exigé par « Valider ces modifications »).
 *
 * Une ligne de champ froid porte `cold: true` ; une séance déplacée s'annonce pour information, un verrou ne s'annonce
 * pas. Valider ne supprime aucun planning de période (ADR-0008). Valider la version déjà en vigueur, une version de
 * période, ou une version sans copie à comparer, n'annonce rien.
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
    ) {}

    /**
     * La forme servie par l'annonce (et par le refus `changes_to_confirm`).
     *
     * @param array{changes: PlanChanges, token: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string}>} $impact
     *
     * @return array{changes: list<array{family: string, count: int, cold: bool, structure: bool}>, changesToken: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string}>}
     */
    public static function served(array $impact): array
    {
        return [
            'changes' => $impact['changes']->servedLines(),
            'changesToken' => $impact['token'],
            'coachChanges' => $impact['coachChanges'],
        ];
    }

    /**
     * Valider cette version : ce qui change entre la copie de la version en vigueur et l'état de travail du jour, plus
     * les séances déplacées d'une version à l'autre.
     *
     * @return array{changes: PlanChanges, token: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string}>}
     */
    public function ofVersion(Schedule $version): array
    {
        if (null !== $this->schedulePlanProvisioner->periodEntryIdOf($version)) {
            return $this->impact($version->getClubId(), $version->getSeasonId(), new PlanChanges([]));
        }
        $inForceId = $this->schedulePlanProvisioner->chosenOfSeasonPlan($version->getSeasonId());
        if ($inForceId === $version->getId()) {
            return $this->impact($version->getClubId(), $version->getSeasonId(), new PlanChanges([]));
        }
        if (null === $inForceId || !$this->planStates->has($inForceId) || !$this->planStates->has($version->getId())) {
            // Aucune copie à comparer : rien ne s'annonce.
            return $this->impact($version->getClubId(), $version->getSeasonId(), new PlanChanges([]));
        }

        // Valider adopte l'état de travail du jour ({@see PendingChanges::apply}) : la comparaison porte sur lui, pas sur
        // la copie de la version, qu'une modification faite après sa naissance laisserait en arrière.
        $planId = $version->getSchedulePlanId();
        $changes = $this->pendingChanges->changesOf($planId, $inForceId)
            ->withMovedSessions($this->movedSessions($inForceId, $version->getId()));

        return $this->impact($version->getClubId(), $version->getSeasonId(), $changes, $this->planStates->capture($planId));
    }

    /**
     * Valider les modifications en attente du plan de saison, sans régénérer (rien sans version en vigueur).
     *
     * @return array{changes: PlanChanges, token: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string}>}
     */
    public function ofPendingChanges(string $planId, string $clubId, string $seasonId): array
    {
        $inForceId = $this->schedulePlanProvisioner->chosenOfSeasonPlan($seasonId);
        $changes = null === $inForceId ? new PlanChanges([]) : $this->pendingChanges->changesOf($planId, $inForceId);

        return $this->impact($clubId, $seasonId, $changes, null === $inForceId ? null : $this->planStates->capture($planId));
    }

    /**
     * L'annonce de « Valider ces modifications » (et le corps de son refus `changes_to_confirm`) : la forme de
     * `validate-impact`, plus le contrôle d'incohérences avec le planning en vigueur ({@see InForceCoherence}).
     *
     * `$withCheck` : le contrôle appelle le moteur (jusqu'à six demandes) ; il n'est fait que pour un gestionnaire, seul
     * à pouvoir valider. Sans lui, `checkPerformed` est faux et les listes du contrôle sont vides.
     *
     * @return array<string, mixed>
     */
    public function pendingBody(string $planId, string $clubId, string $seasonId, bool $withCheck = true): array
    {
        // Seul le plan de saison a des modifications qui attendent (la porte ne couvre que le socle).
        $isSeason = SchedulePlanType::SEASON->value === $this->entityManager->getConnection()->fetchOne('SELECT type FROM schedule_plan WHERE id = ?', [$planId]);
        $performed = $isSeason && $withCheck;
        $check = $performed ? $this->inForceCoherence->check($planId) : ['incoherences' => [], 'missingSessions' => [], 'inconclusive' => false];

        return [
            ...$this->orphanedFixtureFinder->impact($clubId, $seasonId),
            ...self::served($isSeason ? $this->ofPendingChanges($planId, $clubId, $seasonId) : $this->impact($clubId, $seasonId, new PlanChanges([]))),
            'incoherences' => $check['incoherences'],
            'missingSessions' => $check['missingSessions'],
            'checkInconclusive' => $check['inconclusive'],
            'checkPerformed' => $performed,
        ];
    }

    /**
     * `$after` : l'état que la validation fait entrer en vigueur (l'état de travail du jour), d'où se
     * lit le nouveau coach principal des équipes dont il change.
     *
     * @return array{changes: PlanChanges, token: string, coachChanges: list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string}>}
     */
    private function impact(string $clubId, string $seasonId, PlanChanges $changes, ?PlanState $after = null): array
    {
        return [
            'changes' => $changes,
            // Le jeton de la liste vue : ce qui change.
            'token' => $changes->token(),
            'coachChanges' => $after instanceof PlanState ? $this->coachChanges($clubId, $seasonId, $changes, $after) : [],
        ];
    }

    /**
     * Pour chaque équipe dont le coach principal change, l'équipe et le coach qui tiendra ses séances : le premier coach
     * principal de l'état adopté, dans l'ordre des liens (le premier lien tient la séance) ; null si l'équipe n'a plus
     * de coach principal. Triées par nom d'équipe.
     *
     * @return list<array{teamId: string, teamName: string, coachId: ?string, coachName: ?string}>
     */
    private function coachChanges(string $clubId, string $seasonId, PlanChanges $changes, PlanState $after): array
    {
        $teamIds = [];
        foreach ($changes->rows()['TeamCoach'] ?? [] as [$old, $new]) {
            foreach ([$old, $new] as $row) {
                if (\is_array($row) && \is_string($row['teamId'] ?? null)) {
                    $teamIds[$row['teamId']] = true;
                }
            }
        }
        if ([] === $teamIds) {
            return [];
        }
        $connection = $this->entityManager->getConnection();
        $linkIds = [];
        foreach ($after->toArray()['TeamCoach'] ?? [] as $linkId => $row) {
            if (TeamCoachRole::MAIN->value === ($row['role'] ?? null) && isset($teamIds[(string) ($row['teamId'] ?? '')])) {
                $linkIds[(string) $linkId] = $row;
            }
        }
        // L'ordre des liens vivants (création, puis id) ; un lien de la copie absent de la base vient après, par id.
        $ordered = [] === $linkIds ? [] : array_map(strval(...), $connection->fetchFirstColumn(
            'SELECT id FROM team_coach WHERE club_id = ? AND season_id = ? AND id IN (' . implode(', ', array_fill(0, \count($linkIds), '?')) . ') ORDER BY created_at, id',
            [$clubId, $seasonId, ...array_keys($linkIds)],
        ));
        $rest = array_values(array_diff(array_map(strval(...), array_keys($linkIds)), $ordered));
        sort($rest, \SORT_STRING);
        $holderOf = [];
        foreach ([...$ordered, ...$rest] as $linkId) {
            $holderOf[(string) $linkIds[$linkId]['teamId']] ??= (string) $linkIds[$linkId]['coachId'];
        }

        $teamNames = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT id, name FROM team WHERE club_id = ? AND season_id = ? AND id IN (' . implode(', ', array_fill(0, \count($teamIds), '?')) . ')',
            [$clubId, $seasonId, ...array_keys($teamIds)],
        ) as $team) {
            $teamNames[(string) $team['id']] = (string) $team['name'];
        }
        $coaches = [] === $holderOf ? [] : $this->entityManager->getRepository(Coach::class)->findBy(['id' => array_values(array_unique($holderOf))]);
        $names = [];
        foreach ($coaches as $coach) {
            $names[$coach->getId()] = $coach->identity()->fullName();
        }

        $coachChanges = [];
        foreach (array_keys($teamIds) as $teamId) {
            $teamId = (string) $teamId;
            if (!isset($teamNames[$teamId])) {
                continue; // une équipe supprimée depuis ne s'annonce pas
            }
            $coachId = $holderOf[$teamId] ?? null;
            $coachChanges[] = ['teamId' => $teamId, 'teamName' => $teamNames[$teamId], 'coachId' => $coachId, 'coachName' => null === $coachId ? null : ($names[$coachId] ?? null)];
        }
        usort($coachChanges, static fn (array $a, array $b): int => strcmp($a['teamName'], $b['teamName']) ?: strcmp($a['teamId'], $b['teamId']));

        return $coachChanges;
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
