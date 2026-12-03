<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\PlanConstraint;
use App\Entity\PlanTeam;
use App\Entity\PlanTeamLink;
use App\Entity\PlanVenue;
use App\Entity\PriorityTier;
use App\Entity\Team;
use App\Entity\Venue;
use App\Enum\PlanTeamDefault;
use App\Enum\RuleIntensity;
use App\Enum\SchedulePlanType;
use App\Service\PlanTeamSelectionSeeder;
use App\Service\SchedulePlanProvisioner;
use App\Structure\LiveStructure;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Les équipes d'un plan (lot 4, PR 3a) : toute équipe a sa ligne dans chaque plan de sa saison, socle compris
 * ({@see PlanTeam}). Les gymnases (PR 3b ; le planning de saison compris depuis le lot 6, PR 4) : tout gymnase a sa
 * ligne dans chaque plan de sa saison ({@see PlanVenue}). Aucune case n'en écrit une autre (ADR-0008) ; seule la
 * naissance d'une période lit les cases du planning de saison en vigueur. Cette classe est la seule porte qui pose les lignes
 * ({@see ensureLines}) et la seule qui dit qu'une ligne de période « diffère du socle » (équipes) ou « du défaut »
 * (gymnases).
 *
 * Les règles d'une période (chantier « bulle », PR 3b, ADR-0008) ne sont plus des lignes : la période porte ses copies,
 * prises à sa naissance ({@see PlanBirth}). Une base d'avant porte encore des lignes {@see PlanConstraint} : lire les
 * règles d'un tel plan lève ({@see assertRulesCopied}) jusqu'à la conversion.
 *
 * Lire un plan où une ligne manque lève : jamais un défaut silencieux.
 *
 * SQL brut pour les lectures de structure : le plan, les équipes et les lignes d'une saison se lisent hors du
 * `season_filter` (la saison visée n'est pas forcément l'active de la requête) ; la RLS borne le club.
 */
final class PlanComposition
{
    /**
     * DQL : la ligne `e` (d'un plan de période) diffère de la ligne du socle de son équipe — elle ne participe pas,
     * ou ses séances ou son plafond ne sont pas ceux du socle du moment. Maison unique de la règle, lue aussi par la
     * cascade de suppression d'une équipe (le compte de la fenêtre).
     */
    public const string DIFFERS_FROM_SOCLE_DQL = 'EXISTS (SELECT 1 FROM App\Entity\PlanTeam socleLine, App\Entity\SchedulePlan soclePlan'
        . ' WHERE soclePlan.id = socleLine.schedulePlanId AND soclePlan.type = \'SEASON\' AND socleLine.teamId = e.teamId'
        . ' AND socleLine.schedulePlanId <> e.schedulePlanId'
        . ' AND (e.participates = false OR e.sessionsPerWeek <> socleLine.sessionsPerWeek OR e.maxSessionsPerDay <> socleLine.maxSessionsPerDay))';

    /**
     * DQL : la ligne de gymnase `e` diffère du défaut — le gymnase ne participe pas, l'effet de fermeture est levé, ou
     * un masque de jours est posé. Maison unique de la règle, lue par la route des réglages de gymnase et par la
     * cascade de suppression d'un gymnase (le compte de la fenêtre).
     */
    public const string VENUE_DIFFERS_FROM_DEFAULT_DQL = '(e.participates = false OR e.closureLifted = true OR e.dayOverrides IS NOT NULL)';

    /**
     * DQL : la ligne de gymnase `e` est un réglage de PÉRIODE — elle diffère du défaut et n'est pas la case du planning
     * de saison (lot 6, PR 4 : la participation au planning de saison n'est pas un réglage de période).
     */
    public const string VENUE_PERIOD_SETTING_DQL = self::VENUE_DIFFERS_FROM_DEFAULT_DQL
        . ' AND NOT EXISTS (SELECT 1 FROM App\Entity\SchedulePlan venuePlan WHERE venuePlan.id = e.schedulePlanId AND venuePlan.type = \'SEASON\')';

    /** SQL (alias `l`, une ligne de plan) : la ligne appartient au club du contexte (le GUC que lit la RLS). */
    private const string LINE_OF_CURRENT_CLUB_SQL = 'l.club_id::text = current_setting(\'app.club_id\', true)';

    /** SQL (alias `p` sur `schedule_plan`) : le plan appartient au club du contexte. */
    private const string PLAN_OF_CURRENT_CLUB_SQL = 'p.club_id::text = current_setting(\'app.club_id\', true)';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly InForce $inForce,
        // Lot 12 : les équipes et les gymnases de la saison, du jour.
        private readonly LiveStructure $liveStructure,
        // Absent d'un lecteur construit à la main (`TeamCaseOccupancyGuard`), qui ne pose aucune ligne.
        private readonly ?StructureMark $structureMark = null,
        // Lot 11 : les plans de période validés, où une passerelle créée ensuite arrive décochée. LAZY :
        // SchedulePlanProvisioner injecte CE service, le rendre eager boucle le conteneur. Absent du lecteur construit
        // à la main, comme ci-dessus.
        #[Autowire(lazy: true)]
        private readonly ?SchedulePlanProvisioner $provisioner = null,
    ) {}

    /**
     * Pose, dans chaque plan de la saison, les lignes qui manquent ; ne touche jamais une ligne existante. Écrit ce
     * qui attend d'être écrit avant de lire, puis écrit les lignes posées.
     *
     * - Ligne d'équipe du socle : cochée (sauf valeur donnée), aux valeurs données par le créateur pour cette équipe,
     *   sinon aux valeurs par défaut d'une équipe ({@see PlanTeam::DEFAULT_SESSIONS_PER_WEEK}).
     * - Ligne de gymnase du socle : cochée (sauf valeur donnée), fermeture non levée, sans masque, à l'identifiant
     *   calculé ({@see PlanVenue::socleLineId}).
     * - Ligne de période : les séances et le plafond du socle du moment ; ligne de gymnase sans réglage.
     *
     * Seul le plan qui naît (`$bornPlanId`) reçoit ses lignes du planning de saison EN VIGUEUR ({@see InForce}) : une
     * équipe y est cochée si sa nature la garde ({@see SchedulePlanType::defaultTeamSelection}) et si elle l'est au
     * planning de saison en vigueur, à ses séances et son plafond en vigueur ; un gymnase, s'il l'est au planning de
     * saison en vigueur (lot 6, PR 4 ; ADR-0008, décision 1). Une équipe ou un gymnase créé depuis la validation est lu en
     * direct. Toute autre ligne posée dans un plan de période (équipe ou gymnase créés après sa naissance, ligne
     * manquante posée à une validation) naît décochée : un plan de période garde ce qu'il avait à sa naissance
     * (ADR-0008). Un plan de période non terminé où une équipe ou un gymnase naît ainsi décoché est marqué « à revoir »
     * ({@see StructureMark}).
     *
     * Case de passerelle (lot 11, {@see ensureLinkLines}) : dans chaque plan, la passerelle qui n'a pas la sienne.
     *
     * @param array<string, array{sessionsPerWeek?: int, maxSessionsPerDay?: int, participates?: bool}> $socleValues      par équipe : ce que le créateur a saisi
     * @param array<string, bool>                                                                       $socleVenueValues par gymnase : sa coche au socle (la reprise à la saison suivante)
     * @param array<string, array{participates: bool, intensity: RuleIntensity}>                        $socleLinkValues  par passerelle : sa case au socle (la reprise à la saison suivante)
     */
    public function ensureLines(string $seasonId, array $socleValues = [], ?string $bornPlanId = null, array $socleVenueValues = [], array $socleLinkValues = []): void
    {
        $this->entityManager->flush();
        $connection = $this->entityManager->getConnection();

        /** @var list<array{id: string, type: string, club_id: string, calendar_entry_id: ?string}> $plans */
        $plans = $connection->fetchAllAssociative(
            'SELECT id, type, club_id, calendar_entry_id FROM schedule_plan WHERE season_id = :s ORDER BY (type = :season) DESC, id',
            ['s' => $seasonId, 'season' => SchedulePlanType::SEASON->value],
        );
        if ([] === $plans) {
            return;
        }
        /**
         * @var array<string, true> $unchecked plans où une équipe ou un gymnase créé depuis arrive : décoché dans une période,
         *                          dans le planning de saison aussi ({@see StructureMark::mark} ne garde que les plans générés)
         */
        $unchecked = [];
        $wrote = $this->ensureVenueLines($seasonId, $plans, $bornPlanId, $socleVenueValues, $unchecked);
        $wrote = $this->ensureLinkLines($seasonId, $plans, $bornPlanId, $socleLinkValues, $unchecked) || $wrote;
        // Les équipes de la saison, du jour (triées par id) ; les plans d'une saison sont ceux d'un seul club.
        $teams = array_map(
            static fn (Team $team): array => ['id' => $team->getId(), 'club_id' => $team->getClubId(), 'priority_tier_id' => $team->getPriorityTierId()],
            $this->liveStructure->rows($plans[0]['club_id'], $seasonId, Team::class),
        );
        if ([] === $teams) {
            if ($wrote) {
                $this->entityManager->flush();
            }
            $this->markUnchecked($unchecked);

            return;
        }

        /** @var array<string, array<string, array{sessions: int, max: int}>> $lines plan => équipe => valeurs */
        $lines = [];
        foreach ($connection->fetchAllAssociative('SELECT schedule_plan_id, team_id, sessions_per_week, max_sessions_per_day FROM plan_team WHERE season_id = :s', ['s' => $seasonId]) as $row) {
            $lines[(string) $row['schedule_plan_id']][(string) $row['team_id']] = ['sessions' => (int) $row['sessions_per_week'], 'max' => (int) $row['max_sessions_per_day']];
        }

        $socle = null;
        foreach ($plans as $plan) {
            $planId = (string) $plan['id'];
            $type = SchedulePlanType::from((string) $plan['type']);
            $planLines = $lines[$planId] ?? [];
            if (SchedulePlanType::SEASON === $type) {
                $socle = $planId;
                foreach ($teams as $team) {
                    $teamId = (string) $team['id'];
                    if (isset($planLines[$teamId])) {
                        continue;
                    }
                    $values = [
                        'sessions' => $socleValues[$teamId]['sessionsPerWeek'] ?? PlanTeam::DEFAULT_SESSIONS_PER_WEEK,
                        'max' => $socleValues[$teamId]['maxSessionsPerDay'] ?? PlanTeam::DEFAULT_MAX_SESSIONS_PER_DAY,
                    ];
                    $this->persistLine((string) $team['club_id'], $seasonId, $planId, $teamId, $socleValues[$teamId]['participates'] ?? true, $values['sessions'], $values['max']);
                    $lines[$planId][$teamId] = $values;
                    $unchecked[$planId] = true;
                    $wrote = true;
                }

                continue;
            }

            if (null === $socle) {
                // Cas impossible (CLAUDE.md §6) : une saison naît avec son plan de saison.
                throw new LogicException(\sprintf('La saison %s n\'a pas de planning de saison : ses plannings de période n\'ont pas de socle à suivre.', $seasonId));
            }
            $born = $planId === $bornPlanId;
            $kept = $born ? $this->keptAtBirth($type->defaultTeamSelection(), $teams) : [];
            $inForce = $born ? $this->inForceTeamLines($seasonId) : [];
            foreach ($teams as $team) {
                $teamId = (string) $team['id'];
                if (isset($planLines[$teamId])) {
                    continue;
                }
                // Le plan qui naît lit le planning de saison en vigueur ; une ligne de travail sinon (équipe sans ligne
                // en vigueur, ou plan qui ne naît pas : le socle du moment).
                $socleLine = $inForce[$teamId] ?? [...$lines[$socle][$teamId], 'participates' => true];
                $participates = $born ? (null === $kept || isset($kept[$teamId])) && $socleLine['participates'] : false;
                $this->persistLine((string) $team['club_id'], $seasonId, $planId, $teamId, $participates, $socleLine['sessions'], $socleLine['max']);
                if (!$born) {
                    $unchecked[$planId] = true;
                }
                $wrote = true;
            }
        }

        if ($wrote) {
            $this->entityManager->flush();
        }
        $this->markUnchecked($unchecked);
    }

    /**
     * Les lignes d'un plan, par équipe ; lève si une équipe de la saison du plan n'a pas la sienne.
     *
     * @return array<string, PlanTeam>
     */
    public function teamsOf(string $planId): array
    {
        $seasonId = $this->entityManager->getConnection()->fetchOne('SELECT season_id FROM schedule_plan WHERE id = :p', ['p' => $planId]);
        if (!\is_string($seasonId)) {
            throw new LogicException(\sprintf('Le plan %s n\'existe pas.', $planId));
        }

        $lines = [];
        foreach ($this->entityManager->getRepository(PlanTeam::class)->findBy(['schedulePlanId' => $planId]) as $line) {
            $lines[$line->getTeamId()] = $line;
        }
        foreach ($this->entityManager->getConnection()->fetchFirstColumn('SELECT id FROM team WHERE season_id = :s', ['s' => $seasonId]) as $teamId) {
            if (!isset($lines[(string) $teamId])) {
                throw new LogicException(\sprintf('L\'équipe %s n\'a pas de ligne dans le plan %s.', (string) $teamId, $planId));
            }
        }

        return $lines;
    }

    /**
     * Les lignes de gymnase d'un plan, planning de saison compris (lot 6, PR 4), par gymnase ; lève si un gymnase de la
     * saison du plan n'a pas la sienne.
     *
     * @return array<string, PlanVenue>
     */
    public function venuesOf(string $planId): array
    {
        $plan = $this->entityManager->getConnection()->fetchAssociative('SELECT season_id FROM schedule_plan WHERE id = :p', ['p' => $planId]);
        if (false === $plan) {
            throw new LogicException(\sprintf('Le plan %s n\'existe pas.', $planId));
        }

        $lines = [];
        foreach ($this->entityManager->getRepository(PlanVenue::class)->findBy(['schedulePlanId' => $planId]) as $line) {
            $lines[$line->getVenueId()] = $line;
        }
        foreach ($this->entityManager->getConnection()->fetchFirstColumn('SELECT id FROM venue WHERE season_id = :s', ['s' => $plan['season_id']]) as $venueId) {
            if (!isset($lines[(string) $venueId])) {
                throw new LogicException(\sprintf('Le gymnase %s n\'a pas de ligne dans le plan %s.', (string) $venueId, $planId));
            }
        }

        return $lines;
    }

    /**
     * Les équipes et les gymnases décochés d'un plan, lus sur ses lignes (lot 6, PR 4) : ce que la demande au moteur, le
     * Récap et les guichets écartent. Une ligne absente ne décoche rien. Bornée au club du contexte, en plus de la RLS :
     * le plan d'un autre club ne décoche rien.
     *
     * @return array{teams: array<string, true>, venues: array<string, true>}
     */
    public function uncheckedOf(string $planId): array
    {
        $connection = $this->entityManager->getConnection();
        $unchecked = ['teams' => [], 'venues' => []];
        foreach ($connection->fetchFirstColumn('SELECT team_id FROM plan_team l WHERE l.schedule_plan_id = :p AND NOT l.participates AND ' . self::LINE_OF_CURRENT_CLUB_SQL, ['p' => $planId]) as $teamId) {
            $unchecked['teams'][(string) $teamId] = true;
        }
        foreach ($connection->fetchFirstColumn('SELECT venue_id FROM plan_venue l WHERE l.schedule_plan_id = :p AND NOT l.participates AND ' . self::LINE_OF_CURRENT_CLUB_SQL, ['p' => $planId]) as $venueId) {
            $unchecked['venues'][(string) $venueId] = true;
        }

        return $unchecked;
    }

    /**
     * Le plan a des équipes (ou des gymnases), et aucune ne participe : il est voué à l'échec (lot 6, PR 4). Rend
     * `['teams' => bool, 'venues' => bool]`, vrai quand rien de cette sorte n'est coché. Bornée au club du contexte, en
     * plus de la RLS : le plan d'un autre club n'est jamais « rien de coché ».
     *
     * @return array{teams: bool, venues: bool}
     */
    public function noneChecked(string $planId): array
    {
        $connection = $this->entityManager->getConnection();
        $none = static fn (string $kind): bool => (bool) $connection->fetchOne(
            \sprintf('SELECT EXISTS (SELECT 1 FROM %1$s o JOIN schedule_plan p ON p.season_id = o.season_id WHERE p.id = :p AND %2$s)'
                . ' AND NOT EXISTS (SELECT 1 FROM %1$s o JOIN schedule_plan p ON p.season_id = o.season_id WHERE p.id = :p AND %2$s'
                . ' AND NOT EXISTS (SELECT 1 FROM plan_%1$s l WHERE l.schedule_plan_id = p.id AND l.%1$s_id = o.id AND NOT l.participates))', $kind, self::PLAN_OF_CURRENT_CLUB_SQL),
            ['p' => $planId],
        );

        return ['teams' => $none('team'), 'venues' => $none('venue')];
    }

    /**
     * Les règles d'un plan de période sont ses copies (bulle, PR 3b) : un plan qui porte encore une ligne de règle de
     * l'ancienne forme n'est pas converti, et le lire se tromperait en silence (sans règles). Lève en nommant la
     * commande de conversion.
     */
    public function assertRulesCopied(string $planId): void
    {
        if (false !== $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM plan_constraint WHERE schedule_plan_id = :p LIMIT 1', ['p' => $planId])) {
            throw new LogicException(\sprintf('Le plan %s porte encore des lignes de règle de l\'ancienne forme : jouez la commande %s.', $planId, SeasonSlotPhoto::CONVERSION_COMMAND));
        }
    }

    /** La ligne d'une équipe dans un plan ; lève si elle manque. */
    public function lineOf(string $planId, string $teamId): PlanTeam
    {
        $line = $this->entityManager->getRepository(PlanTeam::class)->findOneBy(['schedulePlanId' => $planId, 'teamId' => $teamId]);

        return $line instanceof PlanTeam ? $line : throw new LogicException(\sprintf('L\'équipe %s n\'a pas de ligne dans le plan %s.', $teamId, $planId));
    }

    /**
     * Les séances et le plafond du socle de chaque équipe d'une saison, lus hors du `season_filter` (la saison visée
     * n'est pas forcément l'active de la requête).
     *
     * @return array<string, array{sessionsPerWeek: int, maxSessionsPerDay: int}>
     */
    public function socleValuesOfSeason(string $seasonId): array
    {
        $values = [];
        foreach ($this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT l.team_id, l.sessions_per_week, l.max_sessions_per_day FROM plan_team l JOIN schedule_plan p ON p.id = l.schedule_plan_id WHERE p.season_id = :s AND p.type = :season',
            ['s' => $seasonId, 'season' => SchedulePlanType::SEASON->value],
        ) as $row) {
            $values[(string) $row['team_id']] = ['sessionsPerWeek' => (int) $row['sessions_per_week'], 'maxSessionsPerDay' => (int) $row['max_sessions_per_day']];
        }

        return $values;
    }

    /**
     * Les lignes du socle (plan de saison) de ces équipes, par équipe ; lève si une équipe n'a pas la sienne.
     *
     * @param list<string> $teamIds
     *
     * @return array<string, PlanTeam>
     */
    public function socleLinesOf(array $teamIds): array
    {
        if ([] === $teamIds) {
            return [];
        }
        /** @var list<PlanTeam> $found */
        $found = $this->entityManager->createQuery('SELECT e FROM App\Entity\PlanTeam e, App\Entity\SchedulePlan sp WHERE sp.id = e.schedulePlanId AND sp.type = :season AND e.teamId IN (:ids)')
            ->setParameter('season', SchedulePlanType::SEASON)
            ->setParameter('ids', $teamIds)
            ->getResult();
        $lines = [];
        foreach ($found as $line) {
            $lines[$line->getTeamId()] = $line;
        }
        foreach ($teamIds as $teamId) {
            if (!isset($lines[$teamId])) {
                throw new LogicException(\sprintf('L\'équipe %s n\'a pas de ligne au socle.', $teamId));
            }
        }

        return $lines;
    }

    /**
     * Les lignes d'un plan de période qui diffèrent du socle (le réglage propre de la période), par équipe. Vide pour
     * le plan de saison.
     *
     * @return array<string, PlanTeam>
     */
    public function teamLinesDifferingFromSocle(string $planId): array
    {
        /** @var list<PlanTeam> $differing */
        $differing = $this->entityManager->createQuery('SELECT e FROM App\Entity\PlanTeam e WHERE e.schedulePlanId = :p AND ' . self::DIFFERS_FROM_SOCLE_DQL)
            ->setParameter('p', $planId)
            ->getResult();
        $lines = [];
        foreach ($differing as $line) {
            $lines[$line->getTeamId()] = $line;
        }

        return $lines;
    }

    /**
     * Un plan où une équipe, un gymnase ou une passerelle créé depuis sa naissance arrive est « à revoir » (ADR-0008) ;
     * terminé ou jamais généré, il ne l'est pas ({@see StructureMark}).
     *
     * @param array<string, true> $unchecked
     */
    private function markUnchecked(array $unchecked): void
    {
        if ([] !== $unchecked) {
            $this->structureMark?->markNow(array_map(strval(...), array_keys($unchecked)));
        }
    }

    /**
     * Les lignes d'équipe du planning de saison en vigueur, par équipe ({@see InForce}) : ce dont naît un plan de période.
     *
     * @return array<string, array{sessions: int, max: int, participates: bool}>
     */
    private function inForceTeamLines(string $seasonId): array
    {
        $lines = [];
        foreach ($this->inForce->rows($seasonId, PlanTeam::class) as $line) {
            $lines[$line->getTeamId()] = ['sessions' => $line->getSessionsPerWeek(), 'max' => $line->getMaxSessionsPerDay(), 'participates' => $line->isParticipating()];
        }

        return $lines;
    }

    /**
     * Pose, dans chaque plan de la saison, la ligne de chaque gymnase qui n'en a pas : au planning de saison, cochée (ou
     * la coche donnée) à l'identifiant calculé ; dans le plan qui naît, la coche du planning de saison en vigueur ;
     * décochée ailleurs. Ne flush pas.
     *
     * @param list<array{id: string, type: string, club_id: string}> $plans
     * @param array<string, bool>                                    $socleVenueValues par gymnase : sa coche au socle
     * @param array<string, true>                                    $unchecked        reçoit les plans où une ligne arrive hors naissance
     *
     * @return bool vrai si une ligne a été posée
     */
    private function ensureVenueLines(string $seasonId, array $plans, ?string $bornPlanId, array $socleVenueValues, array &$unchecked): bool
    {
        $connection = $this->entityManager->getConnection();
        // Les gymnases de la saison, du jour (triés par id) ; les plans d'une saison sont ceux d'un seul club.
        $venues = array_map(static fn (Venue $venue): string => $venue->getId(), $this->liveStructure->rows($plans[0]['club_id'], $seasonId, Venue::class));
        if ([] === $venues) {
            return false;
        }
        $existing = [];
        foreach ($connection->fetchAllAssociative('SELECT schedule_plan_id, venue_id FROM plan_venue WHERE season_id = :s', ['s' => $seasonId]) as $row) {
            $existing[(string) $row['schedule_plan_id']][(string) $row['venue_id']] = true;
        }

        // Le plan qui naît lit la coche de chaque gymnase au planning de saison en vigueur ; un gymnase sans ligne en
        // vigueur (créé depuis la validation, lu en direct, ou d'avant la ligne de saison) participe.
        $inForce = [];
        if (null !== $bornPlanId) {
            foreach ($this->inForce->rows($seasonId, PlanVenue::class) as $line) {
                $inForce[$line->getVenueId()] = $line->isParticipating();
            }
        }

        $wrote = false;
        foreach ($plans as $plan) {
            $planId = (string) $plan['id'];
            $season = SchedulePlanType::SEASON->value === $plan['type'];
            foreach ($venues as $venueId) {
                if (isset($existing[$planId][(string) $venueId])) {
                    continue;
                }
                $line = (new PlanVenue)
                    ->setClubId((string) $plan['club_id'])
                    ->setSeasonId($seasonId)
                    ->setSchedulePlanId($planId)
                    ->setVenueId((string) $venueId);
                if ($season) {
                    $line->setId(PlanVenue::socleLineId($planId, (string) $venueId))->setParticipating($socleVenueValues[(string) $venueId] ?? true);
                    $unchecked[$planId] = true;
                } elseif ($planId === $bornPlanId) {
                    $line->setParticipating($inForce[(string) $venueId] ?? true);
                } else {
                    $line->setParticipating(false);
                    $unchecked[$planId] = true;
                }
                $this->entityManager->persist($line);
                $wrote = true;
            }
        }

        return $wrote;
    }

    /**
     * Pose, dans chaque plan de la saison, la case de chaque passerelle de la structure qui n'en a pas (lot 11), à
     * l'identifiant calculé ({@see PlanTeamLink::lineId}) :
     *  - plan qui naît : la case du planning de saison en vigueur, sinon sa case de travail ;
     *  - au planning de saison, la case donnée (reprise à la saison suivante) ;
     *  - sinon : décochée dans un planning validé, cochée ailleurs, à l'intensité de la structure.
     * Un plan qui reçoit une case hors naissance, planning de saison compris, est « à revoir ».
     * Ne flush pas.
     *
     * @param list<array{id: string, type: string, club_id: string, calendar_entry_id: ?string}> $plans
     * @param array<string, array{participates: bool, intensity: RuleIntensity}>                 $socleLinkValues par passerelle : sa case au socle
     * @param array<string, true>                                                                $unchecked       reçoit les plans qui reçoivent une case hors naissance
     *
     * @return bool vrai si une case a été posée
     */
    private function ensureLinkLines(string $seasonId, array $plans, ?string $bornPlanId, array $socleLinkValues, array &$unchecked): bool
    {
        $connection = $this->entityManager->getConnection();
        /** @var list<array{id: string, team_a_id: string, team_b_id: string, training_intensity: string}> $links */
        $links = $connection->fetchAllAssociative('SELECT id, team_a_id, team_b_id, training_intensity FROM team_link WHERE season_id = :s ORDER BY id', ['s' => $seasonId]);
        if ([] === $links) {
            return false;
        }
        /** @var array<string, array<string, array{participates: bool, intensity: RuleIntensity}>> $cases plan => passerelle => case */
        $cases = [];
        foreach ($connection->fetchAllAssociative('SELECT schedule_plan_id, team_link_id, participates, training_intensity FROM plan_team_link WHERE season_id = :s', ['s' => $seasonId]) as $row) {
            $cases[(string) $row['schedule_plan_id']][(string) $row['team_link_id']] = ['participates' => (bool) $row['participates'], 'intensity' => RuleIntensity::from((string) $row['training_intensity'])];
        }
        $inForce = [];
        if (null !== $bornPlanId) {
            foreach ($this->inForce->rows($seasonId, PlanTeamLink::class) as $case) {
                $inForce[$case->getTeamLinkId()] = ['participates' => $case->isParticipating(), 'intensity' => $case->getTrainingIntensity()];
            }
        }

        // Les plannings validés : le planning de saison par la porte de l'en vigueur, les périodes par leur pointeur.
        $socleValidated = null !== $this->inForce->socleVersionId($seasonId);
        $validatedPeriods = $this->provisioner?->chosenByPeriodPlans(array_values(array_filter(array_column($plans, 'calendar_entry_id')))) ?? [];

        $wrote = false;
        $socle = null;
        foreach ($plans as $plan) {
            $planId = (string) $plan['id'];
            $season = SchedulePlanType::SEASON->value === $plan['type'];
            if ($season) {
                $socle = $planId;
            }
            $validated = $season ? $socleValidated : isset($validatedPeriods[(string) $plan['calendar_entry_id']]);
            foreach ($links as $link) {
                $linkId = $link['id'];
                if (isset($cases[$planId][$linkId])) {
                    continue;
                }
                $value = ['participates' => !$validated, 'intensity' => RuleIntensity::from($link['training_intensity'])];
                if ($season) {
                    $value = $socleLinkValues[$linkId] ?? $value;
                    $unchecked[$planId] = true;
                } elseif ($planId === $bornPlanId) {
                    $value = $inForce[$linkId] ?? (null !== $socle ? $cases[$socle][$linkId] ?? $value : $value);
                } else {
                    $unchecked[$planId] = true;
                }
                $this->entityManager->persist(PlanTeamLink::of($linkId, $link['team_a_id'], $link['team_b_id'])
                    ->setId(PlanTeamLink::lineId($planId, $linkId))
                    ->setClubId((string) $plan['club_id'])
                    ->setSeasonId($seasonId)
                    ->setSchedulePlanId($planId)
                    ->setParticipating($value['participates'])
                    ->setTrainingIntensity($value['intensity']));
                $cases[$planId][$linkId] = $value;
                $wrote = true;
            }
        }

        return $wrote;
    }

    private function persistLine(string $clubId, string $seasonId, string $planId, string $teamId, bool $participates, int $sessionsPerWeek, int $maxSessionsPerDay): void
    {
        $this->entityManager->persist((new PlanTeam)
            ->setClubId($clubId)
            ->setSeasonId($seasonId)
            ->setSchedulePlanId($planId)
            ->setTeamId($teamId)
            ->setParticipating($participates)
            ->setSessionsPerWeek($sessionsPerWeek)
            ->setMaxSessionsPerDay($maxSessionsPerDay));
    }

    /**
     * Les équipes cochées à la naissance d'un plan, selon sa nature. La règle des rangs vit dans
     * {@see PlanTeamSelectionSeeder::keptTeamIds}, lue sur le référentiel des rangs.
     *
     * @param list<array{id: string, club_id: string, priority_tier_id: int|string}> $teams
     *
     * @return array<string, true>|null null = toutes
     */
    private function keptAtBirth(PlanTeamDefault $default, array $teams): ?array
    {
        if (PlanTeamDefault::ALL === $default) {
            return null;
        }

        $tiers = array_map(
            static fn (mixed $id): PriorityTier => (new PriorityTier)->setId((int) $id),
            $this->entityManager->getConnection()->fetchFirstColumn('SELECT id FROM priority_tier ORDER BY id'),
        );

        return PlanTeamSelectionSeeder::keptTeamIds(
            array_map(static fn (array $team): Team => (new Team)->setId((string) $team['id'])->setPriorityTierId((int) $team['priority_tier_id']), $teams),
            $tiers,
            false,
        );
    }
}
