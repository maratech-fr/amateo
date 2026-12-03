<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Club;
use App\EventListener\StructureWriteMarkListener;
use App\Service\ClubDay;
use App\Service\SchedulePlanProvisioner;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * « La structure du club a changé : ce planning est à revoir. » (chantier « bulle », PR 2, ADR-0008) — la marque
 * `schedule_plan.structure_changed_at`, écrite et éteinte en SQL ici seulement. L'entrée publique est
 * {@see SchedulePlanProvisioner} ; {@see PlanComposition} écrit par cette classe, qu'il ne peut joindre autrement (le
 * provisionneur dépend de lui).
 *
 * Trois écrivains : la suppression d'une équipe, d'un gymnase, d'un coach (les plans touchés) ou d'une passerelle (les
 * plans où sa case est cochée), la ligne posée d'un objet créé depuis ({@see PlanComposition::ensureLines}), l'écriture
 * d'un champ déclaré de la structure ({@see StructureWriteMarkListener} : les plans où l'objet est coché). Deux
 * extinctions : « J'ai vu », une version réussie du plan née après la marque. La validation ne marque rien.
 *
 * Seul un plan qui a une version réussie se marque ; un plan de période terminé au jour du club, jamais. Toute écriture
 * est bornée au club du contexte (le GUC `app.club_id` que lit la RLS) : un identifiant d'un autre club ne s'écrit pas,
 * et rien ne lève. Sous {@see self::withoutMarking} (les seeds), aucune marque ne s'écrit.
 */
final class StructureMark
{
    /**
     * SQL (alias `p` sur `schedule_plan`) : le plan est un plan de période dont la fin civile est passée au jour
     * `:today`. La fin civile est celle de l'entrée de calendrier, à défaut celle du plan lue en UTC (patron de
     * {@see SchedulePlanProvisioner::periodPlanFacts}).
     */
    public const string FINISHED_SQL = '(p.type <> \'SEASON\' AND COALESCE((SELECT e.end_date FROM calendar_entry e WHERE e.id = p.calendar_entry_id), (p.end_date AT TIME ZONE \'UTC\')::date) < CAST(:today AS date))';

    /** SQL (alias `p`) : le plan appartient au club du contexte. */
    private const string OF_CURRENT_CLUB_SQL = 'p.club_id::text = current_setting(\'app.club_id\', true)';

    /** SQL (alias `p`) : le plan a une version réussie — un plan jamais généré n'est jamais « à revoir ». */
    private const string GENERATED_SQL = 'EXISTS (SELECT 1 FROM schedule s WHERE s.schedule_plan_id = p.id AND s.status = \'COMPLETED\')';

    /** Vrai pendant {@see self::withoutMarking}. */
    private bool $muted = false;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClubDay $clubDay,
        // L'instant RÉEL, jamais la date simulée d'un club de démonstration : la marque se compare à la naissance d'une
        // version (`schedule.created_at`), qui est réelle.
        #[Autowire(service: 'app.clock.real')]
        private readonly ClockInterface $realClock,
    ) {}

    /**
     * Un seed ne décrit aucun geste de gestionnaire : pendant `$work`, aucune marque ne s'écrit (écritures de structure,
     * lignes posées, suppressions). La marque est rétablie ensuite, exception comprise.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function withoutMarking(callable $work): mixed
    {
        $muted = $this->muted;
        $this->muted = true;
        try {
            return $work();
        } finally {
            $this->muted = $muted;
        }
    }

    /**
     * Marque ces plans maintenant (instant réel) : l'entrée des trois écrivains.
     *
     * @param list<string> $planIds
     */
    public function markNow(array $planIds): void
    {
        $this->mark($planIds, DateTimeImmutable::createFromInterface($this->realClock->now()));
    }

    /**
     * Marque ces plans, sauf un plan jamais généré ou un plan de période terminé au jour du club ; une marque déjà posée
     * prend le nouvel instant.
     *
     * @param list<string> $planIds
     */
    public function mark(array $planIds, DateTimeImmutable $at): void
    {
        if ($this->muted || [] === $planIds) {
            return;
        }
        $today = $this->todayOfCurrentClub();
        if (null === $today) {
            return;
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE schedule_plan p SET structure_changed_at = CAST(:at AS timestamptz) WHERE p.id IN (:ids) AND ' . self::OF_CURRENT_CLUB_SQL . ' AND ' . self::GENERATED_SQL . ' AND NOT ' . self::FINISHED_SQL,
            ['at' => $at->format(\DATE_ATOM), 'ids' => array_values(array_unique($planIds)), 'today' => $today],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /**
     * Une écriture de structure d'équipes ({@see StructureWriteMarkListener}) : marque les plans de la saison, planning
     * de saison compris, où une de ces équipes est cochée.
     *
     * @param list<string> $teamIds
     */
    public function markWhereTeamsChecked(string $clubId, string $seasonId, array $teamIds): void
    {
        $this->markWhere($clubId, $seasonId, 'EXISTS (SELECT 1 FROM plan_team t WHERE t.schedule_plan_id = p.id AND t.participates AND t.team_id IN (:ids))', $teamIds);
    }

    /**
     * Une écriture de structure de gymnases ({@see StructureWriteMarkListener}) : marque les plans de la saison, planning
     * de saison compris, où un de ces gymnases est coché.
     *
     * @param list<string> $venueIds
     */
    public function markWhereVenuesChecked(string $clubId, string $seasonId, array $venueIds): void
    {
        $this->markWhere($clubId, $seasonId, 'EXISTS (SELECT 1 FROM plan_venue v WHERE v.schedule_plan_id = p.id AND v.participates AND v.venue_id IN (:ids))', $venueIds);
    }

    /**
     * La suppression d'une passerelle (lot 11), appelée avant elle : marque les plans de la saison, planning de saison
     * compris, où sa case est cochée — jamais un plan où elle est décochée.
     */
    public function markWhereLinkChecked(string $clubId, string $seasonId, string $teamLinkId): void
    {
        $this->markWhere($clubId, $seasonId, 'EXISTS (SELECT 1 FROM plan_team_link l WHERE l.schedule_plan_id = p.id AND l.participates AND l.team_link_id IN (:ids))', [$teamLinkId]);
    }

    /**
     * Une version réussie du plan, née à `$versionBornAt`, éteint la marque posée avant elle. La marque et la naissance
     * d'une version (`schedule.created_at`) sont rangées à la seconde : une version née dans la seconde de la marque
     * compte comme née après (régénérer juste après une suppression éteint la marque).
     */
    public function clear(string $planId, DateTimeImmutable $versionBornAt): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE schedule_plan p SET structure_changed_at = NULL WHERE p.id = :id AND ' . self::OF_CURRENT_CLUB_SQL . ' AND p.structure_changed_at <= CAST(:born AS timestamptz)',
            ['id' => $planId, 'born' => $versionBornAt->format(\DATE_ATOM)],
        );
    }

    /**
     * « J'ai vu » : éteint la marque, et elle seule (le « J'ai vu » d'une alerte de période garde ses colonnes).
     *
     * @return bool false si le plan n'existe pas pour ce club
     */
    public function seen(string $planId): bool
    {
        return $this->entityManager->getConnection()->executeStatement(
            'UPDATE schedule_plan p SET structure_changed_at = NULL WHERE p.id = :id AND ' . self::OF_CURRENT_CLUB_SQL,
            ['id' => $planId],
        ) > 0;
    }

    /**
     * Parmi ces plans, ceux qui sont « à revoir » au jour `$today` (`AAAA-MM-JJ`) : marqués et non terminés. Lu en SQL
     * (la marque s'écrit hors de l'unité de travail).
     *
     * @param list<string> $planIds
     *
     * @return array<string, true>
     */
    public function markedAmong(string $clubId, array $planIds, string $today): array
    {
        if ([] === $planIds) {
            return [];
        }
        $marked = [];
        foreach ($this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT p.id FROM schedule_plan p WHERE p.club_id = :club AND p.id IN (:ids) AND p.structure_changed_at IS NOT NULL AND NOT ' . self::FINISHED_SQL,
            ['club' => $clubId, 'ids' => $planIds, 'today' => $today],
            ['ids' => ArrayParameterType::STRING],
        ) as $planId) {
            $marked[(string) $planId] = true;
        }

        return $marked;
    }

    /** Le jour du club du contexte (`AAAA-MM-JJ`), null hors contexte de club. */
    public function todayOfCurrentClub(): ?string
    {
        $clubId = (string) $this->entityManager->getConnection()->fetchOne('SELECT COALESCE(current_setting(\'app.club_id\', true), \'\')');
        $club = '' === $clubId ? null : $this->entityManager->find(Club::class, $clubId);

        return $club instanceof Club ? $this->clubDay->todayYmdFor($club) : null;
    }

    /**
     * Marque les plans du club et de la saison nommés, dans le club du contexte, qui vérifient `$checkedSql` (alias `p`,
     * paramètre `:ids`).
     *
     * @param list<string> $ids
     */
    private function markWhere(string $clubId, string $seasonId, string $checkedSql, array $ids): void
    {
        if ($this->muted || [] === $ids) {
            return;
        }

        $this->markNow(array_map(strval(...), $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT p.id FROM schedule_plan p WHERE p.club_id = :club AND p.season_id = :season AND ' . self::OF_CURRENT_CLUB_SQL . ' AND ' . $checkedSql,
            ['club' => $clubId, 'season' => $seasonId, 'ids' => array_values(array_unique($ids))],
            ['ids' => ArrayParameterType::STRING],
        )));
    }
}
