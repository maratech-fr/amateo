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
 * Un planning est touché s'il porte au moins une ligne de l'objet autre que sa propre participation (lot 6, PR 2 :
 * cochée ou non, elle seule ne touche aucun planning ni ne rend la suppression forte) : une séance (dans n'importe
 * laquelle de ses versions), une règle ou une coche de règle que la cascade emporte, une passerelle, un créneau de
 * grille, une réservation. Pour chacun :
 *   - `sessions` : les séances de l'objet dans sa version en vigueur, à défaut sa version chargée, à défaut sa version
 *     terminée la plus récente ;
 *   - `settings` : ses autres lignes (participation cochée, règle ou coche de règle, passerelle, créneau de grille,
 *     réservation), comptées par planning : une règle et une passerelle vivent au planning de saison et, copiées, dans
 *     chaque période née après elles (bulle, PR 3b) ;
 *   - `rules` : parmi ces lignes, les règles et coches de règle que le planning perd ; elles disent pourquoi un planning
 *     sans séance de l'objet est touché (« 1 règle sur ce coach, aucune séance ») ;
 *   - `finished` : un planning de période dont la fin est passée au jour du club ({@see StructureMark::FINISHED_SQL}).
 * Un groupe mutualisé ou une occupation ne rendent aucun planning touché : ce sont des gestes du planning, chacun a les
 * siens, et leur départ est annoncé par sa ligne.
 * Ordre : le planning de saison, puis par date de début ; les périodes terminées comprises.
 *
 * SQL brut borné au club et à la saison de la cible (les filtres Doctrine sont coupés par l'appelant) ; la RLS le double.
 *
 * @phpstan-type TouchedPlan array{planId: string, name: string, finished: bool, sessions: int, settings: int, rules: int}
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
        // La participation cochée de l'objet lui-même (`plan_team`, `plan_venue`) se compte dans `settings`, mais elle seule
        // ne touche aucun planning (lot 6, PR 2) : elle est comptée à part.
        /** @var array<string, int> $participation */
        $participation = [];
        $participationTable = ['team' => 'plan_team', 'venue' => 'plan_venue'][$kind] ?? null;
        if (null !== $participationTable) {
            foreach ($connection->fetchAllAssociative($perPlan($participationTable, $column . ' = :id AND participates'), $scope) as $row) {
                $participation[(string) $row['plan']] = (int) $row['n'];
            }
        }
        if ('team' === $kind) {
            $add($connection->fetchAllAssociative($perPlan('reservation', 'team_id = :id'), $scope));
        }
        if ('venue' === $kind) {
            $add($connection->fetchAllAssociative($perPlan('reservation', 'venue_id = :id'), $scope));
            $add($connection->fetchAllAssociative($perPlan('venue_training_slot', 'venue_id = :id'), $scope));
        }
        // Une passerelle et une règle vivent dans chaque plan qui les porte (bulle, PR 3b) : le planning de saison, et la
        // copie de chaque période ; une règle datée est rangée au planning de saison.
        if ('team' === $kind) {
            $add($connection->fetchAllAssociative($perPlan('team_link', '(team_a_id = :id OR team_b_id = :id)'), $scope));
        }
        /** @var array<string, int> $rules */
        $rules = [];
        $ruleIds = $this->rulesCarriedAway($steps, $target);
        if ([] !== $ruleIds) {
            $scopeOfRules = ['club' => $target->clubId, 'season' => $target->seasonId, 'rules' => $ruleIds];
            foreach ([
                'SELECT schedule_plan_id AS plan, COUNT(*) AS n FROM "constraint" WHERE club_id = :club AND season_id = :season AND id IN (:rules) GROUP BY schedule_plan_id',
                // Les lignes de règle de l'ancienne forme, d'une base non convertie.
                'SELECT schedule_plan_id AS plan, COUNT(*) AS n FROM plan_constraint WHERE club_id = :club AND season_id = :season AND constraint_id IN (:rules) GROUP BY schedule_plan_id',
            ] as $sql) {
                $rows = $connection->fetchAllAssociative($sql, $scopeOfRules, ['rules' => ArrayParameterType::STRING]);
                $add($rows);
                foreach ($rows as $row) {
                    $rules[(string) $row['plan']] = ($rules[(string) $row['plan']] ?? 0) + (int) $row['n'];
                }
            }
        }

        $touched = [];
        foreach ($plans as $plan) {
            $planId = (string) $plan['id'];
            $planSessions = $sessions[$planId] ?? 0;
            $planSettings = $settings[$planId] ?? 0;
            if (0 === $planSessions && 0 === $planSettings && !isset($inSomeVersion[$planId])) {
                continue;
            }
            $touched[] = ['planId' => $planId, 'name' => (string) $plan['name'], 'finished' => (bool) $plan['finished'], 'sessions' => $planSessions, 'settings' => $planSettings + ($participation[$planId] ?? 0), 'rules' => $rules[$planId] ?? 0];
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
