<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Club;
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
 * périodes où sa case est cochée), la ligne posée décochée
 * d'un objet créé depuis ({@see PlanComposition::ensureLines}), la validation d'un changement de structure (les plans de
 * période où l'objet est coché). Deux extinctions : « J'ai vu », une version réussie du plan née après la marque.
 *
 * Un plan de période terminé au jour du club n'est jamais marqué. Toute écriture est bornée au club du contexte (le
 * GUC `app.club_id` que lit la RLS) : un identifiant d'un autre club ne s'écrit pas, et rien ne lève.
 */
final readonly class StructureMark
{
    /**
     * SQL (alias `p` sur `schedule_plan`) : le plan est un plan de période dont la fin civile est passée au jour
     * `:today`. La fin civile est celle de l'entrée de calendrier, à défaut celle du plan lue en UTC (patron de
     * {@see SchedulePlanProvisioner::periodPlanFacts}).
     */
    public const string FINISHED_SQL = '(p.type <> \'SEASON\' AND COALESCE((SELECT e.end_date FROM calendar_entry e WHERE e.id = p.calendar_entry_id), (p.end_date AT TIME ZONE \'UTC\')::date) < CAST(:today AS date))';

    /** SQL (alias `p`) : le plan appartient au club du contexte. */
    private const string OF_CURRENT_CLUB_SQL = 'p.club_id::text = current_setting(\'app.club_id\', true)';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClubDay $clubDay,
        // L'instant RÉEL, jamais la date simulée d'un club de démonstration : la marque se compare à la naissance d'une
        // version (`schedule.created_at`), qui est réelle.
        #[Autowire(service: 'app.clock.real')]
        private ClockInterface $realClock,
    ) {}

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
     * Marque ces plans, sauf un plan de période terminé au jour du club ; une marque déjà posée prend le nouvel instant.
     *
     * @param list<string> $planIds
     */
    public function mark(array $planIds, DateTimeImmutable $at): void
    {
        $today = $this->todayOfCurrentClub();
        if ([] === $planIds || null === $today) {
            return;
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE schedule_plan p SET structure_changed_at = CAST(:at AS timestamptz) WHERE p.id IN (:ids) AND ' . self::OF_CURRENT_CLUB_SQL . ' AND NOT ' . self::FINISHED_SQL,
            ['at' => $at->format(\DATE_ATOM), 'ids' => array_values(array_unique($planIds)), 'today' => $today],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /**
     * La validation d'un changement de structure (les deux guichets) : marque les plans de période de la saison où une
     * équipe ou un gymnase que la liste touche est coché — jamais le planning de saison qu'on valide, jamais une période
     * où l'objet est écarté.
     */
    public function markWhereChecked(string $clubId, string $seasonId, PlanChanges $changes): void
    {
        ['teams' => $teams, 'venues' => $venues] = $changes->structureObjects();
        $checked = [];
        $parameters = ['club' => $clubId, 'season' => $seasonId];
        $types = [];
        if ([] !== $teams) {
            $checked[] = 'EXISTS (SELECT 1 FROM plan_team t WHERE t.schedule_plan_id = p.id AND t.participates AND t.team_id IN (:teams))';
            $parameters['teams'] = $teams;
            $types['teams'] = ArrayParameterType::STRING;
        }
        if ([] !== $venues) {
            $checked[] = 'EXISTS (SELECT 1 FROM plan_venue v WHERE v.schedule_plan_id = p.id AND v.participates AND v.venue_id IN (:venues))';
            $parameters['venues'] = $venues;
            $types['venues'] = ArrayParameterType::STRING;
        }
        if ([] === $checked) {
            return;
        }

        $this->markNow(array_map(strval(...), $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT p.id FROM schedule_plan p WHERE p.club_id = :club AND p.season_id = :season AND p.type <> \'SEASON\' AND (' . implode(' OR ', $checked) . ')',
            $parameters,
            $types,
        )));
    }

    /**
     * La suppression d'une passerelle (lot 11), appelée avant elle : marque les plans de période où sa case est cochée —
     * jamais le planning de saison, jamais une période où elle est décochée.
     */
    public function markWhereLinkChecked(string $teamLinkId): void
    {
        $this->markNow(array_map(strval(...), $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT p.id FROM schedule_plan p WHERE p.type <> \'SEASON\' AND EXISTS (SELECT 1 FROM plan_team_link l WHERE l.schedule_plan_id = p.id AND l.participates AND l.team_link_id = :link)',
            ['link' => $teamLinkId],
        )));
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
}
