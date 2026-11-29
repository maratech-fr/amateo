<?php

declare(strict_types=1);

namespace App\Deletion;

use App\Entity\Club;
use App\Enum\ScheduleStatus;
use App\Plans\StructureMark;
use App\Service\ClubDay;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Les plannings qu'une suppression d'équipe, de gymnase ou de coach touche (chantier « bulle », PR 2, ADR-0008
 * décision 3) : maison unique, lue par l'annonce ({@see DeletionImpactCounter}, `DeletionImpact::$plans`) et par la
 * suppression ({@see EntityCascadeDeleter}, qui marque « à revoir » ceux qui ne sont pas terminés).
 *
 * Un planning est touché s'il porte au moins une ligne de l'objet, sauf une ligne de participation décochée : une
 * séance (dans n'importe laquelle de ses versions), une participation cochée, une règle ou une coche de règle que la
 * cascade emporte, une passerelle, un créneau de grille, une réservation. Pour chacun :
 *   - `sessions` : les séances de l'objet dans sa version en vigueur, à défaut sa version chargée, à défaut sa version
 *     terminée la plus récente ;
 *   - `settings` : ses autres lignes (participation cochée, règle ou coche de règle, passerelle, créneau de grille,
 *     réservation) ; une règle et une passerelle vivent au planning de saison ;
 *   - `finished` : un planning de période dont la fin est passée au jour du club ({@see StructureMark::FINISHED_SQL}).
 * Ordre : le planning de saison, puis par date de début ; les périodes terminées comprises.
 *
 * SQL brut borné au club et à la saison de la cible (les filtres Doctrine sont coupés par l'appelant) ; la RLS le double.
 *
 * @phpstan-type TouchedPlan array{planId: string, name: string, finished: bool, sessions: int, settings: int}
 */
final readonly class TouchedPlans
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClubDay $clubDay,
    ) {}

    /**
     * @param list<CascadeStep>      $steps le plan de cascade de l'objet (ses règles emportées en sont lues)
     * @param 'team'|'venue'|'coach' $kind
     *
     * @return list<TouchedPlan>
     */
    public function of(array $steps, DeletionTarget $target, string $kind): array
    {
        $club = $this->entityManager->find(Club::class, $target->clubId);
        if (!$club instanceof Club) {
            return [];
        }
        $connection = $this->entityManager->getConnection();
        $scope = ['club' => $target->clubId, 'season' => $target->seasonId, 'id' => $target->id];
        $column = ['team' => 'team_id', 'venue' => 'venue_id', 'coach' => 'coach_id'][$kind];

        $plans = $connection->fetchAllAssociative(
            'SELECT p.id, p.type, p.name, ' . StructureMark::FINISHED_SQL . ' AS finished FROM schedule_plan p'
            . ' WHERE p.club_id = :club AND p.season_id = :season ORDER BY (p.type = \'SEASON\') DESC, p.start_date, p.id',
            ['club' => $target->clubId, 'season' => $target->seasonId, 'today' => $this->clubDay->todayYmdFor($club)],
        );
        $seasonPlanId = null;
        foreach ($plans as $plan) {
            if ('SEASON' === $plan['type']) {
                $seasonPlanId = (string) $plan['id'];
            }
        }

        /** @var array<string, int> $sessions */
        $sessions = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT p.id, COUNT(s.id) AS n FROM schedule_plan p JOIN schedule_slot_template s ON s.schedule_id = COALESCE(p.chosen_schedule_id, p.lock_source_schedule_id,'
            . ' (SELECT v.id FROM schedule v WHERE v.schedule_plan_id = p.id AND v.status = :completed ORDER BY v.created_at DESC, v.version_number DESC LIMIT 1))'
            . ' WHERE p.club_id = :club AND p.season_id = :season AND s.' . $column . ' = :id GROUP BY p.id',
            [...$scope, 'completed' => ScheduleStatus::COMPLETED->value],
        ) as $row) {
            $sessions[(string) $row['id']] = (int) $row['n'];
        }
        /** @var array<string, true> $inSomeVersion */
        $inSomeVersion = [];
        foreach ($connection->fetchFirstColumn(
            'SELECT DISTINCT v.schedule_plan_id FROM schedule_slot_template s JOIN schedule v ON v.id = s.schedule_id'
            . ' WHERE s.club_id = :club AND s.season_id = :season AND s.' . $column . ' = :id',
            $scope,
        ) as $planId) {
            $inSomeVersion[(string) $planId] = true;
        }

        /** @var array<string, int> $settings */
        $settings = [];
        $add = static function (array $rows) use (&$settings): void {
            foreach ($rows as $row) {
                $settings[(string) $row['plan']] = ($settings[(string) $row['plan']] ?? 0) + (int) $row['n'];
            }
        };
        $perPlan = static fn (string $table, string $where): string => 'SELECT schedule_plan_id AS plan, COUNT(*) AS n FROM ' . $table
            . ' WHERE club_id = :club AND season_id = :season AND ' . $where . ' GROUP BY schedule_plan_id';
        if ('team' === $kind) {
            $add($connection->fetchAllAssociative($perPlan('plan_team', 'team_id = :id AND participates'), $scope));
            $add($connection->fetchAllAssociative($perPlan('reservation', 'team_id = :id'), $scope));
        }
        if ('venue' === $kind) {
            $add($connection->fetchAllAssociative($perPlan('plan_venue', 'venue_id = :id AND participates'), $scope));
            $add($connection->fetchAllAssociative($perPlan('reservation', 'venue_id = :id'), $scope));
            $add($connection->fetchAllAssociative($perPlan('venue_training_slot', 'venue_id = :id'), $scope));
        }
        $seasonLines = 'team' === $kind ? (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM team_link WHERE club_id = :club AND season_id = :season AND (team_a_id = :id OR team_b_id = :id)',
            $scope,
        ) : 0;
        $ruleIds = $this->rulesCarriedAway($steps, $target);
        if ([] !== $ruleIds) {
            $seasonLines += \count($ruleIds);
            $add($connection->fetchAllAssociative(
                'SELECT schedule_plan_id AS plan, COUNT(*) AS n FROM plan_constraint WHERE club_id = :club AND season_id = :season AND constraint_id IN (:rules) GROUP BY schedule_plan_id',
                ['club' => $target->clubId, 'season' => $target->seasonId, 'rules' => $ruleIds],
                ['rules' => ArrayParameterType::STRING],
            ));
        }
        if (null !== $seasonPlanId && $seasonLines > 0) {
            $settings[$seasonPlanId] = ($settings[$seasonPlanId] ?? 0) + $seasonLines;
        }

        $touched = [];
        foreach ($plans as $plan) {
            $planId = (string) $plan['id'];
            $planSessions = $sessions[$planId] ?? 0;
            $planSettings = $settings[$planId] ?? 0;
            if (0 === $planSessions && 0 === $planSettings && !isset($inSomeVersion[$planId])) {
                continue;
            }
            $touched[] = ['planId' => $planId, 'name' => (string) $plan['name'], 'finished' => (bool) $plan['finished'], 'sessions' => $planSessions, 'settings' => $planSettings];
        }

        return $touched;
    }

    /**
     * Les règles que la cascade emporte, lues sur ses propres étapes : elles disent ce qui part.
     *
     * @param list<CascadeStep> $steps
     *
     * @return list<string>
     */
    private function rulesCarriedAway(array $steps, DeletionTarget $target): array
    {
        $ids = [];
        foreach ($steps as $step) {
            if ($step instanceof ScopedConstraintStep || $step instanceof VenueConfigConstraintStep) {
                foreach ($step->constraintIds($this->entityManager, $target) as $id) {
                    $ids[$id] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($ids));
    }
}
