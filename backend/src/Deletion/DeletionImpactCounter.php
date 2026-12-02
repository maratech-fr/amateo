<?php

declare(strict_types=1);

namespace App\Deletion;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\Coach;
use App\Entity\Competition;
use App\Entity\FederalTracking;
use App\Entity\Fixture;
use App\Entity\Team;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CompetitionSource;
use App\Enum\FederalState;
use App\Enum\LockLevel;
use App\Service\ClubDay;
use App\Service\DisablesTenantFilters;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * P3-16 — compte ce qu'une suppression emporterait, **sans rien modifier**.
 *
 * ⚑ Il ne connaît AUCUNE liste à lui : il parcourt le plan de {@see CascadePlan}, celui-là
 * même qu'`EntityCascadeDeleter` exécute. C'est tout l'objet du lot : avant, l'écran comptait
 * depuis son cache react-query et annonçait 2 ou 3 familles quand la cascade en emportait
 * dix — un gestionnaire confirmait une destruction qu'on ne lui avait jamais montrée.
 *
 * Lot 6, PR 2 (la suppression forte) — aucune suppression d'équipe, de gymnase ou de coach n'est refusée d'office :
 * celle qui emporte quelque chose est `strong` et ne passe qu'avec le `confirmToken` de l'annonce
 * ({@see StructureDeletionGate}). Le jeton est l'empreinte signée de l'annonce ET de l'objet : deux lectures sans
 * changement servent le même ; un match qui arrive, une séance qui part le change ; il ne confirme jamais un autre objet.
 * Il engage aussi les objets dont l'annonce ne dit que le nombre (réservations, séances verrouillées, liens d'un coach) :
 * une réservation remplacée par une autre, à compte égal, le change aussi.
 *
 * Filtres Doctrine désactivés comme dans le deleter (ils aliasent le nom de table, invalide
 * pour le mot réservé `constraint`) : la borne club+saison explicite de chaque étape EST la
 * frontière, RLS la double en base.
 */
final readonly class DeletionImpactCounter
{
    use DisablesTenantFilters;

    /**
     * Le match `e` est saisi ou validé dans FBI : sa ligne de suivi le dit et sa compétition est de source FBI — le
     * même stade que `FederalFollowUp::stageOf`, en DQL.
     */
    private const string ENTERED_IN_FBI = 'EXISTS (SELECT 1 FROM ' . FederalTracking::class . ' t, ' . Competition::class . ' c'
        . ' WHERE t.fixtureId = e.id AND c.id = e.competitionId AND c.source = :fbi AND t.state IN (:entered))';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TouchedPlans $touchedPlans,
        private ClubDay $clubDay,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {}

    public function forTeam(Team $team): DeletionImpact
    {
        return $this->build(CascadePlan::forTeam(), new DeletionTarget($team->getId(), $team->getClubId(), $team->getSeasonId()), 'team');
    }

    public function forVenue(Venue $venue): DeletionImpact
    {
        return $this->build(CascadePlan::forVenue(), new DeletionTarget($venue->getId(), $venue->getClubId(), $venue->getSeasonId()), 'venue');
    }

    public function forCoach(Coach $coach): DeletionImpact
    {
        // Une séance ne meurt pas avec son coach, elle le perd (`ClearFieldStep`) : ses plannings sont touchés quand même.
        return $this->build(CascadePlan::forCoach(), new DeletionTarget($coach->getId(), $coach->getClubId(), $coach->getSeasonId()), 'coach');
    }

    /**
     * Le CRÉNEAU de disponibilité. Sa cible porte le triplet et la couche (ses enfants ne citent jamais son id), et il
     * n'a pas de match. Lot 6, Restes : il est fort dès qu'il porte une séance verrouillée — la cascade la retire de
     * toutes les versions de son plan, celle en vigueur comprise ; l'annonce la nomme une fois (`lockedSessions`). Le
     * jeton engage les réservations et les séances verrouillées elles-mêmes : une séance déverrouillée dans une seule
     * version laisse l'annonce identique mais le change.
     */
    public function forSlot(VenueTrainingSlot $slot): DeletionImpact
    {
        $this->disableTenantFilters($this->entityManager);
        $target = SlotDeletionTarget::of($slot);
        $lines = $this->linesOf(CascadePlan::forSlot(), $target);
        $startTime = $target->startTime->format('H:i:s');
        $lockedSessions = $this->lockedSessions($target->clubId, $target->schedulePlanId, $target->venueId, $target->dayOfWeek, $startTime);
        $connection = $this->entityManager->getConnection();
        $reservationIds = $connection->fetchFirstColumn(
            'SELECT id FROM reservation WHERE club_id = :club AND season_id = :season AND schedule_plan_id = :plan AND venue_id = :venue'
            . ' AND day_of_week = :day AND start_time = :start ORDER BY id',
            ['club' => $target->clubId, 'season' => $target->seasonId, 'plan' => $target->schedulePlanId, 'venue' => $target->venueId, 'day' => $target->dayOfWeek, 'start' => $startTime],
        );
        $sessionIds = $connection->fetchFirstColumn(
            'SELECT t.id FROM schedule_slot_template t JOIN schedule s ON s.id = t.schedule_id'
            . ' WHERE t.club_id = :club AND s.schedule_plan_id = :plan AND t.venue_id = :venue AND t.day_of_week = :day AND t.start_time = :start'
            . ' AND t.lock_level = :hard ORDER BY t.id',
            ['club' => $target->clubId, 'plan' => $target->schedulePlanId, 'venue' => $target->venueId, 'day' => $target->dayOfWeek, 'start' => $startTime, 'hard' => LockLevel::HARD->value],
        );

        return new DeletionImpact(
            blocked: false,
            reason: null,
            lines: $lines,
            plans: [],
            placedFixtures: 0,
            declaredFixtures: 0,
            strong: [] !== $lockedSessions,
            confirmToken: $this->fingerprint('slot', $target->id, [$lines, $reservationIds, $sessionIds]),
            lockedSessions: $lockedSessions,
        );
    }

    /**
     * Lot 6, Restes — ce que « Vider » ou « Reprendre » la grille d'un gymnase dans une période emporte de verrouillé :
     * ses séances verrouillées, toutes versions du plan, nommées une fois. Lue en SQL borné au club, hors filtre de
     * saison (une période de la saison suivante se vise sans en-tête de saison) ; la RLS la double.
     *
     * @return list<array{teamName: string, dayOfWeek: int, startTime: string}>
     */
    public function lockedSessionsOfGrid(string $clubId, string $schedulePlanId, string $venueId): array
    {
        return $this->lockedSessions($clubId, $schedulePlanId, $venueId);
    }

    /**
     * Lot 6, PR 9 — la PÉRIODE (entrée de calendrier) : sa suppression est forte quand elle emporte un planning validé,
     * le sien ou celui d'une de ses semaines (la cascade suit `parentEntryId`). Seule ligne annoncée : ces plannings
     * validés ; une période sans planning validé se supprime sur la confirmation simple.
     */
    public function forCalendarEntry(CalendarEntry $entry): DeletionImpact
    {
        // Le jeton engage les plannings validés eux-mêmes (plan et version retenue), pas leur nombre : une autre semaine
        // validée à la place de l'annoncée l'invalide. Une seule requête : le compte et l'empreinte lisent les mêmes lignes.
        $validated = $this->entityManager->getConnection()->fetchAllNumeric(
            'SELECT p.id, p.chosen_schedule_id FROM schedule_plan p JOIN calendar_entry e ON e.id = p.calendar_entry_id'
            . ' WHERE (e.id = :id OR e.parent_entry_id = :id) AND e.club_id = :club AND p.chosen_schedule_id IS NOT NULL'
            . ' ORDER BY p.id',
            ['id' => $entry->getId(), 'club' => $entry->getClubId()],
        );
        $count = \count($validated);
        $lines = 0 === $count ? [] : [['key' => 'validated_period_plan', 'count' => $count, 'one' => 'planning validé effacé', 'many' => 'plannings validés effacés']];
        $strong = $count > 0;

        return new DeletionImpact(
            blocked: false,
            reason: null,
            lines: $lines,
            plans: [],
            placedFixtures: 0,
            declaredFixtures: 0,
            strong: $strong,
            confirmToken: $this->fingerprint('calendar_entry', $entry->getId(), [$lines, $strong, $validated]),
        );
    }

    /**
     * Les séances verrouillées (HARD) des versions du plan au gymnase — au créneau quand jour et heure sont donnés —,
     * une fois chacune quel que soit le nombre de versions qui la portent, rangées par jour, heure puis équipe.
     *
     * @return list<array{teamName: string, dayOfWeek: int, startTime: string}>
     */
    private function lockedSessions(string $clubId, string $schedulePlanId, string $venueId, ?int $dayOfWeek = null, ?string $startTime = null): array
    {
        $slotOnly = null === $dayOfWeek ? '' : ' AND t.day_of_week = :day AND t.start_time = :start';
        $params = ['club' => $clubId, 'plan' => $schedulePlanId, 'venue' => $venueId, 'hard' => LockLevel::HARD->value];
        if (null !== $dayOfWeek) {
            $params += ['day' => $dayOfWeek, 'start' => $startTime];
        }
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT tm.name AS team_name, t.day_of_week, to_char(t.start_time, \'HH24:MI\') AS start_time'
            . ' FROM schedule_slot_template t JOIN schedule s ON s.id = t.schedule_id JOIN team tm ON tm.id = t.team_id'
            . ' WHERE t.club_id = :club AND s.schedule_plan_id = :plan AND t.venue_id = :venue AND t.lock_level = :hard' . $slotOnly
            . ' ORDER BY t.day_of_week, start_time, team_name',
            $params,
        );

        return array_map(static fn (array $row): array => [
            'teamName' => (string) $row['team_name'],
            'dayOfWeek' => (int) $row['day_of_week'],
            'startTime' => (string) $row['start_time'],
        ], $rows);
    }

    /**
     * @param list<CascadeStep>      $steps
     * @param 'team'|'venue'|'coach' $kind
     */
    private function build(array $steps, DeletionTarget $target, string $kind): DeletionImpact
    {
        $this->disableTenantFilters($this->entityManager);

        $lines = $this->linesOf($steps, $target);
        $plans = $this->touchedPlans->of($steps, $target, $kind);
        // Le compte de la ligne « match » du gymnase : tout match qui le désigne, celui-là même que la cascade dépointe.
        $placedFixtures = 0;
        foreach ($lines as $line) {
            if (FixtureVenueLossStep::KEY === $line['key']) {
                $placedFixtures = $line['count'];
            }
        }
        $declaredFixtures = $placedFixtures > 0 ? $this->declaredFixturesOnVenue($target) : 0;
        $playedFixtures = $placedFixtures > 0 ? $this->playedFixturesOnVenue($target) : 0;
        $strong = [] !== $lines || [] !== $plans || $placedFixtures > 0;

        return new DeletionImpact(
            blocked: false,
            reason: null,
            lines: $lines,
            plans: $plans,
            placedFixtures: $placedFixtures,
            declaredFixtures: $declaredFixtures,
            playedFixtures: $playedFixtures,
            strong: $strong,
            confirmToken: $this->fingerprint($kind, $target->id, [$lines, $plans, $placedFixtures, $declaredFixtures, $playedFixtures, $strong, $this->dependencyIds($target, $kind)]),
        );
    }

    /**
     * Les identifiants triés de ce dont l'annonce ne dit que le nombre : les réservations de l'équipe ou du gymnase, ses
     * séances verrouillées (toutes versions), et pour un coach ses liens avec ses équipes. Le jeton engage ces objets, pas
     * leur compte (patron de `TeamUncheck`). SQL brut borné au club et à la saison de la cible ; la RLS le double.
     *
     * @param 'team'|'venue'|'coach' $kind
     *
     * @return list<list<string>>
     */
    private function dependencyIds(DeletionTarget $target, string $kind): array
    {
        $connection = $this->entityManager->getConnection();
        $column = ['team' => 'team_id', 'venue' => 'venue_id', 'coach' => 'coach_id'][$kind];
        $ids = static fn (string $table, string $where = ''): array => array_map(strval(...), $connection->fetchFirstColumn(
            'SELECT id FROM ' . $table . ' WHERE club_id = :club AND season_id = :season AND ' . $column . ' = :id' . $where . ' ORDER BY id',
            ['club' => $target->clubId, 'season' => $target->seasonId, 'id' => $target->id],
        ));

        return [
            'coach' === $kind ? [] : $ids('reservation'),
            $ids('schedule_slot_template', ' AND lock_level = \'' . LockLevel::HARD->value . '\''),
            'coach' === $kind ? $ids('team_coach') : [],
        ];
    }

    /**
     * @param list<CascadeStep> $steps
     *
     * @return list<array{key: string, count: int, one: string, many: string}>
     */
    private function linesOf(array $steps, DeletionTarget $target): array
    {
        $lines = [];
        foreach ($steps as $step) {
            $label = $step->label();
            if (null === $label) {
                continue; // étape délibérément silencieuse (cf. CascadeStep::label)
            }
            $count = $step->count($this->entityManager, $target);
            if (0 === $count) {
                continue; // ne jamais annoncer un dégât qui n'existe pas
            }
            $lines[] = ['key' => $label->key, 'count' => $count, 'one' => $label->one, 'many' => $label->many];
        }

        return $lines;
    }

    /**
     * L'empreinte signée (secret de l'application) de l'annonce pour cet objet : le type et l'id en font partie, pour
     * que le jeton d'un objet ne confirme jamais un autre dont l'annonce serait identique.
     *
     * @param list<mixed> $announcement
     */
    private function fingerprint(string $kind, string $id, array $announcement): string
    {
        return hash_hmac('sha256', json_encode([$kind, $id, $announcement], \JSON_THROW_ON_ERROR), $this->secret);
    }

    /** Les matchs déjà déposés à la fédération (saisis ou validés) qui perdront cette salle. */
    private function declaredFixturesOnVenue(DeletionTarget $target): int
    {
        return (int) $this->fixturesOnVenue($target)
            ->andWhere(self::ENTERED_IN_FBI)
            ->setParameter('entered', [FederalState::SUBMITTED, FederalState::VALIDATED])
            ->setParameter('fbi', CompetitionSource::FBI)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Les matchs de cette salle dont la date est passée au jour du club. */
    private function playedFixturesOnVenue(DeletionTarget $target): int
    {
        $club = $this->entityManager->find(Club::class, $target->clubId);
        if (!$club instanceof Club) {
            return 0;
        }

        return (int) $this->fixturesOnVenue($target)
            ->andWhere('e.matchDate < :today')
            ->setParameter('today', $this->clubDay->todayFor($club), Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Le compte des matchs qui désignent ce gymnase, borné club+saison (filtres Doctrine coupés, RLS double en base). */
    private function fixturesOnVenue(DeletionTarget $target): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(Fixture::class, 'e')
            ->where('e.venueId = :venueId')
            ->andWhere('e.clubId = :clubId')
            ->andWhere('e.seasonId = :seasonId')
            ->setParameter('venueId', $target->id)
            ->setParameter('clubId', $target->clubId)
            ->setParameter('seasonId', $target->seasonId);
    }
}
