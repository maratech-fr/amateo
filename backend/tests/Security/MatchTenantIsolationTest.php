<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Clock\DevClockStore;
use App\Entity\Club;
use App\Entity\ClubLeagueWindow;
use App\Entity\ClubTravelCache;
use App\Entity\ClubUser;
use App\Entity\Coach;
use App\Entity\Competition;
use App\Entity\ConflictResolution;
use App\Entity\FbiCorrection;
use App\Entity\FbiIngestion;
use App\Entity\Fixture;
use App\Entity\LeagueMatchWindow;
use App\Entity\MatchConstraint;
use App\Entity\OpponentVenueLink;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\TeamLink;
use App\Entity\TeamMatchHabit;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueMatchWindow;
use App\Enum\CompetitionType;
use App\Enum\ConflictResolutionStatus;
use App\Enum\ConstraintScope;
use App\Enum\FbiCorrectionField;
use App\Enum\FbiIngestionSource;
use App\Enum\FixtureHomeAway;
use App\Enum\FixtureReviewState;
use App\Enum\FixtureStatus;
use App\Enum\OpponentVenueLinkSource;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Enum\TeamLinkType;
use App\Matches\FederalFollowUp;
use App\Matches\FriendlyCompetitions;
use App\Plans\PlanComposition;
use App\Service\Basketball\VenueLabelNormalizer;
use App\Service\Geo\IgnRoutingClient;
use App\Service\Geo\TravelTimeCache;
use App\Service\SeasonResolver;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesCompetitionsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\Integration\Api\ConflictCoachMailApiTest;
use App\Tests\SeasonPlanOf;
use App\Tests\StagesFixturesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Uid\Uuid;

/**
 * Tenant/season isolation NR for the new match entities (spec gestion-matchs,
 * §7.1 tenant axis): Competition/Fixture of club/season A never leak to club B,
 * writes stamp the resolved club+season, and archived-season writes are
 * refused (409, inherited SeasonAccessGuard).
 */
#[Group('phase1')]
#[Group('integration')]
final class MatchTenantIsolationTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use CreatesReferencedStructureTrait;
    use StagesFixturesTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    public function testFixturesAreScopedToTheCallersClub(): void
    {
        [$clubA, $userA] = $this->createClubUser('a');
        $this->createFixture($clubA, 'Adversaire A');
        [$clubB] = $this->createClubUser('b');
        $this->createFixture($clubB, 'Adversaire B');

        $this->client->request('GET', '/api/fixtures', [], [], $this->authHeaders($userA));
        self::assertResponseStatusCodeSame(200);
        $labels = array_map(
            static fn (array $m): string => $m['opponentLabel'],
            $this->responseData()['member'] ?? [],
        );
        self::assertSame(['Adversaire A'], $labels);
    }

    public function testItemOfAnotherClubIs404(): void
    {
        [$clubA, $userA] = $this->createClubUser('a');
        [$clubB] = $this->createClubUser('b');
        $foreign = $this->createFixture($clubB, 'Adversaire B');
        $this->em->clear();

        $this->client->request('GET', '/api/fixtures/' . $foreign->getId(), [], [], $this->authHeaders($userA));
        self::assertResponseStatusCodeSame(404);
    }

    public function testPostStampsTheResolvedClubAndSeason(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        // Un match désigne une équipe du club (lot 7, PR 4a) : l'équipe du décor existe.
        $teamId = $this->createTeam($clubA, $seasonA, 'U15 A')->getId();

        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => $teamId,
            'matchDate' => '2026-10-04',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Nouvel adversaire',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        $fixture = $this->em->getRepository(Fixture::class)->findOneBy(['opponentLabel' => 'Nouvel adversaire']);
        self::assertNotNull($fixture);
        self::assertSame($clubA->getId(), $fixture->getClubId());
        self::assertSame($seasonA->getId(), $fixture->getSeasonId());
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture, $this->em));
    }

    public function testCompetitionCollectionIsScoped(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $this->createCompetition($clubA, $seasonA, 'Championnat A');
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $this->createCompetition($clubB, $seasonB, 'Championnat B');

        $this->client->request('GET', '/api/competitions', [], [], $this->authHeaders($userA));
        self::assertResponseStatusCodeSame(200);
        $names = array_map(static fn (array $m): string => $m['name'], $this->responseData()['member'] ?? []);
        self::assertSame(['Championnat A'], $names);
    }

    /**
     * Lot 7, PR 3b : la base refuse un engagement qui désigne la compétition d'un autre club, et un match qui désigne
     * un engagement d'un autre club (clés composées avec le club), même sous la RLS du club qui écrit. Témoin : le
     * même engagement sur la compétition du club passe.
     */
    public function testTheBaseRefusesAnEngagementOrAMatchOnAnotherClubsCompetition(): void
    {
        [$clubA, , $seasonA] = $this->createClubUser('enga');
        [$clubB, , $seasonB] = $this->createClubUser('engb');
        $teamB = $this->createTeam($clubB, $seasonB, 'U15 B');
        $this->scopeGucToClub($clubB->getId());
        $competitionB = $this->competitionFor($teamB->getId(), 'Championnat B');
        $teamA = $this->createTeam($clubA, $seasonA, 'U15 A');
        $secondTeamA = $this->createTeam($clubA, $seasonA, 'U17 A');
        $this->scopeGucToClub($clubA->getId());
        $competitionA = $this->competitionFor($teamA->getId(), 'Championnat A');
        $connection = $this->em->getConnection();

        self::assertSame('23503', $this->sqlStateOf(fn (): int|string => $this->insertEngagement($clubA, $seasonA, $competitionB->getId(), $teamA->getId())), 'un engagement du club A ne désigne jamais la compétition du club B');
        self::assertNull($this->sqlStateOf(fn (): int|string => $this->insertEngagement($clubA, $seasonA, $competitionA->getId(), $secondTeamA->getId())), 'témoin : un engagement sur la compétition du club passe');
        $this->scopeGucToClub($clubA->getId());
        self::assertSame('23503', $this->sqlStateOf(static fn (): int|string => $connection->executeStatement(
            'INSERT INTO fixture (id, version, created_at, updated_at, club_id, season_id, team_id, competition_id, match_date, home_away, opponent_label, status, review_state)'
            . ' VALUES (gen_random_uuid(), 1, now(), now(), ?, ?, ?, ?, \'2026-10-04\', \'AWAY\', \'Adversaire\', \'UNPLACED\', \'NEW\')',
            [$clubA->getId(), $seasonA->getId(), $teamB->getId(), $competitionB->getId()],
        )), 'un match du club A ne désigne jamais un engagement du club B');
    }

    /**
     * Lot 7, PR 6b : le suivi fédéral d'un match ne traverse jamais deux clubs. La base refuse une ligne de suivi du
     * club A qui désigne le match du club B (clé composée `(fixture_id, club_id)`), même sous la RLS du club qui écrit ;
     * la ligne de suivi du club B est invisible sous le club A (RLS). Témoins : le suivi du match du club passe, et le
     * club B voit le sien.
     */
    public function testTheFederalTrackingOfAMatchNeverCrossesClubs(): void
    {
        [$clubA] = $this->createClubUser('fta');
        [$clubB] = $this->createClubUser('ftb');
        $fixtureA = $this->createFixture($clubA, 'Adversaire A');
        $fixtureB = $this->createFixture($clubB, 'Adversaire B');

        self::assertSame('23503', $this->sqlStateOf(fn (): int|string => $this->insertTracking($clubA, $fixtureB)), 'un suivi du club A ne désigne jamais le match du club B');
        self::assertNull($this->sqlStateOf(fn (): int|string => $this->insertTracking($clubA, $fixtureA)), 'témoin : le suivi du match du club passe');

        $this->insertTracking($clubB, $fixtureB);
        $this->scopeGucToClub($clubA->getId());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture_federal_tracking WHERE fixture_id = ?', [$fixtureB->getId()]), 'le club A ne lit pas le suivi du club B');
        $this->scopeGucToClub($clubB->getId());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture_federal_tracking WHERE fixture_id = ?', [$fixtureB->getId()]), 'témoin : le club B lit le sien');
    }

    /**
     * Abus (lot 7, PR 3b) : `POST /api/competitions` avec l'équipe d'un autre club est refusé 422 (« Équipe inconnue
     * pour ce club et cette saison. »), rien n'est écrit dans aucun des deux clubs ; témoin : la même demande avec une
     * équipe du club crée la compétition, l'équipe engagée.
     */
    public function testCreatingACompetitionForAnotherClubsTeamIsRefused(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('cpa');
        [$clubB, , $seasonB] = $this->createClubUser('cpb');
        $teamB = $this->createTeam($clubB, $seasonB, 'U15 B');
        $teamA = $this->createTeam($clubA, $seasonA, 'U15 A');
        $body = ['name' => 'Championnat forgé', 'competitionType' => 'CHAMPIONSHIP'];

        $this->client->request('POST', '/api/competitions', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['teamId' => $teamB->getId()] + $body, \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Équipe inconnue pour ce club et cette saison.', $this->responseData()['violations'][0]['message'] ?? null);
        foreach ([$clubA, $clubB] as $club) {
            $this->scopeGucToClub($club->getId());
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM competition WHERE name = ?', ['Championnat forgé']), 'aucune compétition écrite');
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM engagement WHERE team_id = ?', [$teamB->getId()]), 'aucun engagement de l\'équipe étrangère');
        }

        $this->client->request('POST', '/api/competitions', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['teamId' => $teamA->getId()] + $body, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'témoin : une équipe du club engage sa compétition');
        self::assertSame([$teamA->getId()], array_column($this->responseData()['engagements'] ?? [], 'teamId'), 'la compétition servie porte l\'engagement de l\'équipe');
    }

    /**
     * Abus (lot 7, PR 3b) : une correspondance d'import qui propose la compétition (réelle) d'un autre club n'écrit
     * jamais chez lui — ni renommage, ni engagement, ni match — et l'import range le match dans une compétition du
     * club qui dépose, engagée pour son équipe.
     */
    public function testAnImportMappingOntoAnotherClubsCompetitionNeverWritesThere(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('impa');
        [$clubB, , $seasonB] = $this->createClubUser('impb');
        $teamB = $this->createTeam($clubB, $seasonB, 'U15 B');
        $this->scopeGucToClub($clubB->getId());
        $competitionB = $this->competitionFor($teamB->getId(), 'Ancien nom B');
        $teamA = $this->createTeam($clubA, $seasonA, 'U15 A');

        $this->client->request('POST', '/api/fixtures/import', [
            'mappings' => json_encode([['division' => 'DX', 'teamId' => $teamA->getId(), 'competitionId' => $competitionB->getId()]], \JSON_THROW_ON_ERROR),
        ], [
            'file' => new UploadedFile($this->fbiFile([['DX', 'X7', 'AS Ailleurs', strtoupper($clubA->getName()) . ' - 1', '14/11/2026', '15:30', '']]), 'fbi.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ], $this->authHeaders($userA));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->responseData()['created'] ?? null, 'le match est importé chez le club qui dépose');
        $this->scopeGucToClub($clubB->getId());
        $connection = $this->em->getConnection();
        self::assertSame('Ancien nom B', $connection->fetchOne('SELECT name FROM competition WHERE id = ?', [$competitionB->getId()]), 'la compétition de B n\'est pas renommée');
        self::assertSame([$teamB->getId()], $connection->fetchFirstColumn('SELECT team_id FROM engagement WHERE competition_id = ?', [$competitionB->getId()]), 'elle garde son seul engagement');
        self::assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM fixture WHERE competition_id = ?', [$competitionB->getId()]), 'aucun match n\'y entre');
        $this->scopeGucToClub($clubA->getId());
        $imported = $connection->fetchAssociative('SELECT f.competition_id, e.team_id FROM fixture f JOIN engagement e ON e.competition_id = f.competition_id AND e.team_id = f.team_id WHERE f.external_ref = ?', ['X7']);
        self::assertIsArray($imported, 'le match importé désigne un engagement du club qui dépose');
        self::assertSame($teamA->getId(), $imported['team_id']);
        self::assertNotSame($competitionB->getId(), $imported['competition_id']);
    }

    /**
     * Abus (lot 7, PR 4a) : « Amicaux » est la compétition d'office de chaque club. Un match du club A qui désigne
     * la « Amicaux » du club B est refusé (422), sans match ni engagement écrit chez B — l'engagement créé au passage
     * dans une compétition amicale ne franchit jamais la frontière du club ; un amical posé sans compétition par A
     * entre dans la « Amicaux » de A, jamais dans celle de B.
     */
    public function testAFriendlyNeverLandsInAnotherClubsAmicaux(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('amia');
        [$clubB, $userB, $seasonB] = $this->createClubUser('amib');
        $teamA = $this->createTeam($clubA, $seasonA, 'U15 A');
        $teamB = $this->createTeam($clubB, $seasonB, 'U15 B');
        $friendly = ['matchDate' => '2026-10-04', 'homeAway' => 'AWAY', 'opponentLabel' => 'Amical'];

        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userB) + ['CONTENT_TYPE' => 'application/json'], json_encode(['teamId' => $teamB->getId()] + $friendly, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'témoin : le club B pose son amical');
        $amicauxB = (string) ($this->responseData()['competitionId'] ?? '');
        $this->scopeGucToClub($clubB->getId());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM competition WHERE id = ? AND default_friendly', [$amicauxB]), 'témoin : l\'amical de B est rangé dans la « Amicaux » de B');

        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['teamId' => $teamA->getId(), 'competitionId' => $amicauxB] + $friendly, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'la « Amicaux » d\'un autre club est hors de portée');
        $this->scopeGucToClub($clubB->getId());
        self::assertSame([$teamB->getId()], $this->em->getConnection()->fetchFirstColumn('SELECT team_id FROM engagement WHERE competition_id = ?', [$amicauxB]), 'aucun engagement écrit dans la « Amicaux » de B');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture WHERE competition_id = ?', [$amicauxB]), 'aucun match du club A n\'y entre');

        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['teamId' => $teamA->getId()] + $friendly, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        self::assertNotSame($amicauxB, $this->responseData()['competitionId'] ?? null, 'l\'amical de A entre dans la « Amicaux » de A');
        $this->scopeGucToClub($clubA->getId());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM competition WHERE id = ? AND default_friendly AND club_id = ?', [$this->responseData()['competitionId'] ?? '', $clubA->getId()]), 'compétition d\'office du club A');
    }

    /**
     * Abus (lot 7, PR 4a) : un match posé pour une équipe que le club n'a pas — identifiant inventé, ou équipe d'un
     * autre club — est refusé (422) et n'écrit rien : ni match, ni engagement dans « Amicaux » portant cet identifiant,
     * chez aucun des deux clubs. Témoin : le même amical pour une équipe du club passe (201).
     * ⚠ ROUGE à l'écriture (passe tank PR 4a) : `POST /api/fixtures` ne contrôle pas l'équipe, et « Amicaux »
     * l'engage au passage ({@see FriendlyCompetitions::engageIn}) — trou signalé, à fermer par `neo`.
     */
    public function testAFriendlyForATeamTheClubDoesNotHaveIsRefusedAndWritesNothing(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('ghta');
        [$clubB, , $seasonB] = $this->createClubUser('ghtb');
        $teamA = $this->createTeam($clubA, $seasonA, 'U15 A');
        $teamB = $this->createTeam($clubB, $seasonB, 'U15 B');
        $friendly = ['matchDate' => '2026-10-04', 'homeAway' => 'AWAY', 'opponentLabel' => 'Amical'];

        foreach (['inventée' => Uuid::v4()->toRfc4122(), 'd\'un autre club' => $teamB->getId()] as $case => $teamId) {
            $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['teamId' => $teamId] + $friendly, \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(422, \sprintf('équipe %s : refusé', $case));
            foreach ([$clubA, $clubB] as $club) {
                $this->scopeGucToClub($club->getId());
                self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture WHERE team_id = ?', [$teamId]), \sprintf('équipe %s : aucun match écrit', $case));
                self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM engagement WHERE team_id = ?', [$teamId]), \sprintf('équipe %s : aucun engagement écrit', $case));
            }
        }

        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['teamId' => $teamA->getId()] + $friendly, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'témoin : un amical pour une équipe du club passe');
    }

    /**
     * Abus (lot 6 « Restes ») : le gymnase d'un autre club ne se pose jamais sur un match. Un amical à domicile du club A
     * qui désigne le gymnase du club B, en création comme en modification, est refusé (422 « Gymnase inconnu pour ce
     * club. ») et rien n'est écrit. Témoin : le même match avec le gymnase du club A passe. Le gymnase inexistant et
     * celui d'une autre saison sont prouvés par la feature `un-match-federal-vient-de-fbi.feature` (gestes du gestionnaire).
     */
    public function testAMatchNeverTakesTheVenueOfAnotherClub(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('vgya');
        [$clubB, , $seasonB] = $this->createClubUser('vgyb');
        $teamA = $this->createTeam($clubA, $seasonA, 'U15 A');
        $venueA = $this->createVenue($clubA, $seasonA, 'Gymnase A');
        $venueB = $this->createVenue($clubB, $seasonB, 'Gymnase B');
        $friendly = ['teamId' => $teamA->getId(), 'matchDate' => '2026-10-04', 'homeAway' => 'HOME', 'opponentLabel' => 'Amical'];
        $json = ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userA) + $json, json_encode($friendly + ['venueId' => $venueB->getId()], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'création : le gymnase d\'un autre club est refusé');
        self::assertSame('Gymnase inconnu pour ce club.', $this->responseData()['violations'][0]['message'] ?? null);
        foreach ([$clubA, $clubB] as $club) {
            $this->scopeGucToClub($club->getId());
            self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture WHERE team_id = ? OR venue_id = ?', [$teamA->getId(), $venueB->getId()]), 'création : aucun match écrit');
        }

        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userA) + $json, json_encode($friendly, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'témoin : l\'amical sans gymnase naît');
        $created = $this->responseData();
        $fixtureId = (string) ($created['id'] ?? '');

        $this->client->request('PUT', '/api/fixtures/' . $fixtureId, [], [], $this->authHeaders($userA) + $json, json_encode(['venueId' => $venueB->getId(), 'competitionId' => $created['competitionId'] ?? null] + $friendly, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'modification : le gymnase d\'un autre club est refusé');
        self::assertSame('Gymnase inconnu pour ce club.', $this->responseData()['violations'][0]['message'] ?? null);
        $this->scopeGucToClub($clubA->getId());
        self::assertNull($this->em->getConnection()->fetchOne('SELECT venue_id FROM fixture WHERE id = ?', [$fixtureId]), 'modification : le match garde son gymnase vide');

        $this->client->request('PUT', '/api/fixtures/' . $fixtureId, [], [], $this->authHeaders($userA) + $json, json_encode(['venueId' => $venueA->getId(), 'competitionId' => $created['competitionId'] ?? null] + $friendly, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(200, 'témoin : le gymnase du club se pose');
        self::assertSame($venueA->getId(), $this->responseData()['venueId'] ?? null);
    }

    public function testWriteOnArchivedSeasonIsRefused(): void
    {
        [$clubA, $userA] = $this->createClubUser('a');
        // Add a PAST season → it becomes archived (read-only).
        $this->scopeGucToClub($clubA->getId());
        $past = $this->season($clubA, SeasonResolver::seasonYear(new DateTimeImmutable('today')) - 1);
        $this->em->flush();

        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders($userA) + [
            'HTTP_X-Season-Id' => $past->getId(),
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([
            'teamId' => '11111111-1111-4111-8111-111111111111',
            'matchDate' => '2025-10-04',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Archive',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(409);
    }

    // ── Capacité matchs (P1-4 PR B) : mêmes frontières pour les deux nouvelles entités ──

    /** Axe tenant : une ouverture datée (même table, colonnes neuves) reste scopée, tamponnée et hors d'atteinte d'un autre club. */
    public function testDatedOpeningsAreScopedAndStampTheResolvedClub(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $venueA = $this->createVenue($clubA, $seasonA, 'Gymnase A');
        [$clubB, $userB, $seasonB] = $this->createClubUser('b');
        $this->createVenue($clubB, $seasonB, 'Gymnase B');

        $body = json_encode(['venueId' => $venueA->getId(), 'openingDate' => '2026-11-11', 'startTime' => '14:00', 'endTime' => '20:00', 'label' => 'Coupe du club A'], \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/api/venue_match_windows', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], $body);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $this->responseData()['id'];

        $window = $this->em->getRepository(VenueMatchWindow::class)->find($id);
        self::assertInstanceOf(VenueMatchWindow::class, $window);
        self::assertSame($clubA->getId(), $window->getClubId());
        self::assertSame($seasonA->getId(), $window->getSeasonId());

        $this->client->request('GET', '/api/venue_match_windows', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->responseData()['member'] ?? ['sentinel'], 'B ne voit pas la ligne ni son motif');

        $this->client->request('GET', '/api/venue_match_windows/' . $id, [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('DELETE', '/api/venue_match_windows/' . $id, [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(404);

        // B ne peut pas ouvrir le gymnase de A.
        $this->client->request('POST', '/api/venue_match_windows', [], [], $this->authHeaders($userB) + ['CONTENT_TYPE' => 'application/json'], $body);
        self::assertNotSame(201, $this->client->getResponse()->getStatusCode());
    }

    public function testVenueMatchWindowsAreScopedAndStampTheResolvedClub(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $venueA = $this->createVenue($clubA, $seasonA, 'Gymnase A');
        [$clubB, $userB, $seasonB] = $this->createClubUser('b');
        $this->createVenue($clubB, $seasonB, 'Gymnase B');

        $this->client->request('POST', '/api/venue_match_windows', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueId' => $venueA->getId(),
            'dayOfWeek' => 6,
            'startTime' => '14:00',
            'endTime' => '22:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        $window = $this->em->getRepository(VenueMatchWindow::class)->findOneBy(['venueId' => $venueA->getId()]);
        self::assertNotNull($window);
        self::assertSame($clubA->getId(), $window->getClubId());
        self::assertSame($seasonA->getId(), $window->getSeasonId());

        // Club B sees nothing of it.
        $this->client->request('GET', '/api/venue_match_windows', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->responseData()['member'] ?? ['sentinel']);
    }

    public function testCapacityWritesCannotTargetAForeignVenue(): void
    {
        // The venue of the OTHER club is invisible through the tenant filters →
        // 422, no dangling cross-club reference (both new entities).
        [, $userA] = $this->createClubUser('a');
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $venueB = $this->createVenue($clubB, $seasonB, 'Gymnase B');

        $this->client->request('POST', '/api/venue_match_windows', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueId' => $venueB->getId(), 'dayOfWeek' => 6, 'startTime' => '14:00', 'endTime' => '22:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        $this->scopeGucToClub($clubB->getId());
        self::assertCount(0, $this->em->getRepository(VenueMatchWindow::class)->findBy(['venueId' => $venueB->getId()]));
    }

    /**
     * NR tenant — remplace le cas « indisponibilité sur un gymnase étranger » (l'indisponibilité
     * séparée disparaît : la fermeture du calendrier est le seul fait saisi). Une fermeture que A
     * déclare en visant le gymnase de B n'atteint JAMAIS B : B ne la voit pas dans ses fermetures,
     * et l'aperçu d'impact de A sur le gymnase de B est un 404 (jamais un chiffre sur les données
     * de B), là où le même aperçu sur son propre gymnase répond 200 (témoin : la route existe).
     */
    public function testAClosureAimedAtAForeignVenueNeverReachesTheOtherClub(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $venueA = $this->createVenue($clubA, $seasonA, 'Gymnase A');
        [$clubB, $userB, $seasonB] = $this->createClubUser('b');
        $venueB = $this->createVenue($clubB, $seasonB, 'Gymnase B');
        $start = $seasonA->getStartDate()->modify('+60 days')->format('Y-m-d');
        $end = $seasonA->getStartDate()->modify('+66 days')->format('Y-m-d');
        $json = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];

        // Le geste réel du cockpit (queries.ts useCreateVenueClosure) : entrée, puis contrainte datée.
        $this->client->request('POST', '/api/calendar_entries', [], [], $json, json_encode([
            'kind' => 'period', 'periodType' => 'closure', 'title' => 'Fermeture visant B', 'startDate' => $start, 'endDate' => $end,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $entryId = (string) ($this->responseData()['id'] ?? '');
        $this->client->request('POST', '/api/constraints', [], [], $json, json_encode([
            'name' => 'Fermeture visant B', 'scope' => 'FACILITY', 'scopeTargetId' => $venueB->getId(), 'family' => 'FACILITY', 'ruleType' => 'HARD',
            'config' => ['type' => 'venue_closed', 'startDate' => $start, 'endDate' => $end], 'calendarEntryId' => $entryId,
        ], \JSON_THROW_ON_ERROR));

        // B ne voit aucune fermeture : rien de A n'a franchi la frontière du club.
        $this->client->request('GET', '/api/venue_closures', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseData()['member'] ?? ['sentinel'], 'B ne voit jamais une fermeture déclarée par A');

        // L'aperçu d'impact de A : 404 sur le gymnase de B, 200 sur le sien (témoin positif).
        $this->client->request('GET', '/api/venue-closure-impact?' . http_build_query(['venueId' => $venueB->getId(), 'startDate' => $start, 'endDate' => $end]), [], [], $this->authHeaders($userA));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/api/venue-closure-impact?' . http_build_query(['venueId' => $venueA->getId(), 'startDate' => $start, 'endDate' => $end]), [], [], $this->authHeaders($userA));
        self::assertResponseStatusCodeSame(200, 'témoin : l’aperçu répond sur le gymnase du club');
    }

    public function testExternalLabelAttachCannotTargetAForeignVenueNorBackfillAcrossClubs(): void
    {
        // P4-187a NR (axe tenant §7.1) — rattacher un libellé sur le gymnase d'un
        // AUTRE club est invisible → 404, zéro écriture ; et le backfill d'un rattachement
        // légitime ne touche jamais les rencontres d'un autre club.
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $venueA = $this->createVenue($clubA, $seasonA, 'Gymnase A');
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $venueB = $this->createVenue($clubB, $seasonB, 'Gymnase B');
        $foreignFixtureId = $this->createHomeFixtureWithLabel($clubB, $seasonB, 'GYMNASE MATEO');

        // (1) POST sur le gymnase de B, en tant que A → 404, rien écrit chez B.
        $this->client->request('POST', '/api/venues/' . $venueB->getId() . '/external-labels', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['label' => 'GYMNASE MATEO'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(404);

        // (2) Un rattachement LÉGITIME chez A ne backfille aucune rencontre de B.
        $this->client->request('POST', '/api/venues/' . $venueA->getId() . '/external-labels', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['label' => 'GYMNASE MATEO'], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->responseData()['attached'] ?? -1, 'aucune rencontre de A ne porte ce libellé → 0 rattaché');

        // Lecture BRUTE sous le scope de B (le season_filter épinglerait la lecture
        // ORM à la saison de A ; la RLS scope le club sur la connexion dama partagée).
        $this->scopeGucToClub($clubB->getId());
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame('[]', (string) $connection->fetchOne('SELECT external_labels FROM venue WHERE id = ?', [$venueB->getId()]), 'le gymnase de B n\'a rien reçu');
        self::assertNull($connection->fetchOne('SELECT venue_id FROM fixture WHERE id = ?', [$foreignFixtureId]) ?: null, 'la rencontre de B n\'est jamais backfillée par un rattachement de A');
    }

    public function testFbiLabelInventoryAndReassignNeverCrossClubs(): void
    {
        // E1 NR (axe tenant §7.1) — l'inventaire ne liste jamais les libellés d'un
        // autre club, et une ré-affectation ne re-pointe jamais un domicile étranger.
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $venueA = $this->createVenue($clubA, $seasonA, 'Gymnase A');
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $venueB = $this->createVenue($clubB, $seasonB, 'Gymnase B');
        // B : un domicile NON PLACÉ au même libellé, déjà pointé sur son propre gymnase.
        $foreignHome = $this->createHomeFixtureWithLabel($clubB, $seasonB, 'GYMNASE MATEO', $venueB->getId());

        // (1) L'inventaire de A (aucun domicile) ne remonte aucun libellé de B.
        $this->client->request('GET', '/api/venues/fbi-labels', [], [], $this->authHeaders($userA));
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->responseData()['labels'] ?? ['?'], 'A n\'a aucun domicile → aucun libellé, jamais ceux de B');

        // (2) Une ré-affectation légitime chez A ne re-pointe aucune rencontre de B.
        $this->client->request('POST', '/api/venues/' . $venueA->getId() . '/external-labels', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode(['label' => 'GYMNASE MATEO', 'reassign' => true], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->responseData()['attached'] ?? -1, 'aucune rencontre de A ne porte ce libellé → 0 re-pointé');

        // Lecture brute sous le scope de B : son domicile garde son gymnase.
        $this->scopeGucToClub($clubB->getId());
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame($venueB->getId(), (string) $connection->fetchOne('SELECT venue_id FROM fixture WHERE id = ?', [$foreignHome]), 'le domicile de B n\'est jamais re-pointé par une ré-affectation de A');
    }

    // ── Préférences matchs (P1-4 PR C) : habitudes + passerelles ──────────────

    public function testHabitsAreScopedStampedAndUniquePerDay(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $teamA = $this->createTeam($clubA, $seasonA, 'SF3');
        [, $userB] = $this->createClubUser('b');
        $headers = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/team_match_habits', [], [], $headers, json_encode([
            'teamId' => $teamA->getId(), 'dayOfWeek' => 7, 'kickoffTime' => '17:30',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        $habit = $this->em->getRepository(TeamMatchHabit::class)->findOneBy(['teamId' => $teamA->getId()]);
        self::assertSame($clubA->getId(), $habit?->getClubId());
        self::assertSame($seasonA->getId(), $habit?->getSeasonId());

        // One habit per weekday: readable 422, not a DB 500.
        $this->client->request('POST', '/api/team_match_habits', [], [], $headers, json_encode([
            'teamId' => $teamA->getId(), 'dayOfWeek' => 7, 'kickoffTime' => '10:30',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Club B sees nothing.
        $this->client->request('GET', '/api/team_match_habits', [], [], $this->authHeaders($userB));
        self::assertCount(0, $this->responseData()['member'] ?? ['sentinel']);
    }

    // ── Copie de la ligue par club (P4-272 ①) ────────────────────────────────

    public function testClubLeagueWindowIsScopedStampedManagementGatedAndBadged(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        [, $userB] = $this->createClubUser('b');

        // Seed GLOBAL (ligue effective AURA — le ffbbClubCode aléatoire n'est pas
        // catalogué) : une fenêtre Seniors/REGIONAL samedi 14:00-16:00 sert de
        // référence au badge « modifié »/« ajouté ».
        $this->scopeGucToClub($clubA->getId());
        $seed = new LeagueMatchWindow;
        $seed->setLeague('AURA')->setCategory('Seniors')->setLevel('REGIONAL')->setGender(null)
            ->setDayOfWeek(6)->setKickoffMin(new DateTimeImmutable('14:00'))->setKickoffMax(new DateTimeImmutable('16:00'));
        $this->em->persist($seed);
        $this->em->flush();

        $headers = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];

        // Écriture = management par défaut : un membre non-gestionnaire est refusé.
        $editor = $this->createMember($clubA, 'member');
        $this->client->request('POST', '/api/club_league_windows', [], [], $this->authHeaders($editor) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'category' => 'Seniors', 'level' => 'REGIONAL', 'gender' => null, 'dayOfWeek' => 6, 'kickoffMin' => '14:00', 'kickoffMax' => '18:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);

        // Gestionnaire : une fenêtre au MÊME clé naturelle que le seed mais avec une
        // borne de fin déplacée → badge « modifié ». Club/saison/ligue estampés.
        $this->client->request('POST', '/api/club_league_windows', [], [], $headers, json_encode([
            'category' => 'Seniors', 'level' => 'REGIONAL', 'gender' => null, 'dayOfWeek' => 6, 'kickoffMin' => '14:00', 'kickoffMax' => '18:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $modified = $this->em->getRepository(ClubLeagueWindow::class)->findOneBy(['category' => 'Seniors']);
        self::assertSame($clubA->getId(), $modified?->getClubId());
        self::assertSame($seasonA->getId(), $modified?->getSeasonId());
        self::assertSame('AURA', $modified?->getLeague());

        // Une fenêtre sans équivalent au seed → badge « ajouté ».
        $this->client->request('POST', '/api/club_league_windows', [], [], $headers, json_encode([
            'category' => 'Poussins', 'level' => 'DEPARTEMENTAL', 'gender' => 'M', 'dayOfWeek' => 7, 'kickoffMin' => '10:00', 'kickoffMax' => '11:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        // min > max → 422 nommé.
        $this->client->request('POST', '/api/club_league_windows', [], [], $headers, json_encode([
            'category' => 'Cadets', 'level' => 'REGIONAL', 'gender' => null, 'dayOfWeek' => 6, 'kickoffMin' => '18:00', 'kickoffMax' => '16:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Le badge est calculé SERVEUR sur la lecture.
        $this->client->request('GET', '/api/club_league_windows', [], [], $this->authHeaders($userA));
        self::assertResponseIsSuccessful();
        $badgeByCategory = [];
        foreach ($this->responseData()['member'] ?? [] as $item) {
            $badgeByCategory[$item['category']] = $item['badge'] ?? '(absent)';
        }
        self::assertSame('modified', $badgeByCategory['Seniors'] ?? null, 'la fenêtre à borne déplacée est « modifiée »');
        self::assertSame('added', $badgeByCategory['Poussins'] ?? null, 'la fenêtre sans équivalent est « ajoutée »');

        // Club B ne voit RIEN de la copie de A.
        $this->client->request('GET', '/api/club_league_windows', [], [], $this->authHeaders($userB));
        self::assertCount(0, $this->responseData()['member'] ?? ['sentinel']);
    }

    // ── Règles de match du club (P4-272 ③) ───────────────────────────────────

    public function testMatchConstraintIsScopedStampedManagementGatedAndValidated(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        [, $userB] = $this->createClubUser('b');
        $headers = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];

        // Écriture = management par défaut : un membre non-gestionnaire est refusé.
        $editor = $this->createMember($clubA, 'member');
        $this->client->request('POST', '/api/match_constraints', [], [], $this->authHeaders($editor) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'ruleType' => 'HARD', 'daysOfWeek' => [6], 'kickoffMax' => '21:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);

        // Gestionnaire : « pas après 21h » le samedi (scope CLUB par défaut). Club/saison estampés.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'ruleType' => 'HARD', 'daysOfWeek' => [6], 'kickoffMax' => '21:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $this->scopeGucToClub($clubA->getId());
        $rule = $this->em->getRepository(MatchConstraint::class)->findOneBy(['clubId' => $clubA->getId()]);
        self::assertInstanceOf(MatchConstraint::class, $rule);
        self::assertSame($clubA->getId(), $rule->getClubId());
        self::assertSame($seasonA->getId(), $rule->getSeasonId());
        self::assertSame('CLUB', $rule->getScope()->value);
        self::assertSame([6], $rule->getDaysOfWeek());

        // Aucune borne de coup d'envoi → 422 nommé (une règle doit borner quelque chose).
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'ruleType' => 'HARD', 'daysOfWeek' => [6],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // min > max → 422 nommé.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'ruleType' => 'PREFERRED', 'daysOfWeek' => [3], 'kickoffMin' => '20:00', 'kickoffMax' => '18:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Aucun jour → 422 (validation d'entrée).
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'ruleType' => 'HARD', 'daysOfWeek' => [], 'kickoffMax' => '21:00',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Club B ne voit RIEN des règles de A.
        $this->client->request('GET', '/api/match_constraints', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $this->responseData()['member'] ?? ['sentinel']);
    }

    /**
     * Durcissement (revue sécurité) : une règle de CLUB (③) ne porte NI cible
     * (scopeTargetId) NI gymnase (venueId) — une valeur non nulle est refusée (422) ;
     * le scope FACILITY reste réservé (422 nommé) ; et une valeur non-UUID rend un 422
     * LISIBLE (garde Uuid de l'input), jamais une 500 à l'écriture (colonne guid). Les
     * scopes TEAM (④) et COACH (⑤) sont éditables — testés à part
     * ({@see self::testTeamVenueBanIsScopedStampedAndTenantGuarded},
     * {@see self::testCoachUnavailabilityIsScopedStampedAndTenantGuarded}).
     */
    public function testMatchConstraintRestrictsScopeToClubAndRejectsNonNullTargets(): void
    {
        [$clubA, $userA] = $this->createClubUser('a');
        $headers = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];
        $uuid = '11111111-1111-4111-8111-111111111111';
        $base = ['ruleType' => 'HARD', 'daysOfWeek' => [6], 'kickoffMax' => '21:00'];

        // Scope FACILITY → 422 (réservé), refus nommé via le processeur.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['scope' => 'FACILITY'] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'le scope FACILITY doit être refusé');

        // scopeTargetId non-UUID → 422 LISIBLE (Uuid de l'input), jamais 500.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['scopeTargetId' => 'pas-un-uuid'] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'un scopeTargetId non-UUID doit rendre un 422, pas une 500');

        // scopeTargetId UUID valide mais NON NUL (scope CLUB) → 422 (une règle de club ne cible personne).
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['scopeTargetId' => $uuid] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'une règle de club ne porte pas de cible');

        // venueId non-UUID → 422 LISIBLE, jamais 500.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['venueId' => 'pas-un-uuid'] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'un venueId non-UUID doit rendre un 422, pas une 500');

        // venueId UUID valide mais NON NUL (scope CLUB) → 422.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['venueId' => $uuid] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'une règle de club ne porte pas de gymnase');

        // Aucune de ces tentatives n'a écrit en base.
        $this->scopeGucToClub($clubA->getId());
        self::assertCount(0, $this->em->getRepository(MatchConstraint::class)->findBy(['clubId' => $clubA->getId()]));
    }

    /**
     * P4-272 ④ (axe §7.1 tenant isolation) — une INTERDICTION de gymnase (scope TEAM)
     * s'écrit avec une équipe ET un gymnase DU CLUB (estampés club+saison), management-
     * gated ; et elle ne peut jamais viser l'équipe NI le gymnase d'un AUTRE club :
     * chacun est invisible sous les filtres tenant → 422, zéro écriture cross-club.
     */
    public function testTeamVenueBanIsScopedStampedAndTenantGuarded(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $teamA = $this->createTeam($clubA, $seasonA, 'SM1');
        $venueA = $this->createVenue($clubA, $seasonA, 'Gymnase A');
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $teamB = $this->createTeam($clubB, $seasonB, 'SM1 B');
        $venueB = $this->createVenue($clubB, $seasonB, 'Gymnase B');
        $headers = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];

        // Écriture = management par défaut : un membre non-gestionnaire est refusé.
        $editor = $this->createMember($clubA, 'member');
        $this->client->request('POST', '/api/match_constraints', [], [], $this->authHeaders($editor) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'scope' => 'TEAM', 'scopeTargetId' => $teamA->getId(), 'venueId' => $venueA->getId(), 'ruleType' => 'HARD',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);

        // Gestionnaire : l'interdiction équipe A ↔ gymnase A. Club/saison/scope estampés.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'scope' => 'TEAM', 'scopeTargetId' => $teamA->getId(), 'venueId' => $venueA->getId(), 'ruleType' => 'HARD',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $this->scopeGucToClub($clubA->getId());
        $ban = $this->em->getRepository(MatchConstraint::class)->findOneBy(['clubId' => $clubA->getId(), 'scope' => ConstraintScope::TEAM]);
        self::assertInstanceOf(MatchConstraint::class, $ban);
        self::assertSame($seasonA->getId(), $ban->getSeasonId());
        self::assertSame($teamA->getId(), $ban->getScopeTargetId());
        self::assertSame($venueA->getId(), $ban->getVenueId());
        self::assertSame(RuleIntensity::HARD, $ban->getRuleType());
        self::assertSame([], $ban->getDaysOfWeek(), 'une interdiction ne porte aucun jour');

        // Une PRÉFÉRENCE (PREFERRED) est refusée pour une interdiction (422 nommé).
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'scope' => 'TEAM', 'scopeTargetId' => $teamA->getId(), 'venueId' => $venueA->getId(), 'ruleType' => 'PREFERRED',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Un jour renseigné sur une interdiction → 422 (non pertinent).
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'scope' => 'TEAM', 'scopeTargetId' => $teamA->getId(), 'venueId' => $venueA->getId(), 'ruleType' => 'HARD', 'daysOfWeek' => [6],
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // L'équipe d'un AUTRE club est invisible → 422, aucune écriture cross-club.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'scope' => 'TEAM', 'scopeTargetId' => $teamB->getId(), 'venueId' => $venueA->getId(), 'ruleType' => 'HARD',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'une équipe d\'un autre club est inconnue → 422');

        // Le gymnase d'un AUTRE club est invisible → 422.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'scope' => 'TEAM', 'scopeTargetId' => $teamA->getId(), 'venueId' => $venueB->getId(), 'ruleType' => 'HARD',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'un gymnase d\'un autre club est inconnu → 422');

        // Une seule interdiction a été écrite (les tentatives cross-club n'ont rien créé).
        $this->scopeGucToClub($clubA->getId());
        self::assertCount(1, $this->em->getRepository(MatchConstraint::class)->findBy(['clubId' => $clubA->getId(), 'scope' => ConstraintScope::TEAM]));
        // Et le club B n'a AUCUNE règle (jamais d'écriture cross-club chez lui).
        $this->scopeGucToClub($clubB->getId());
        self::assertCount(0, $this->em->getRepository(MatchConstraint::class)->findBy(['clubId' => $clubB->getId()]));
    }

    /**
     * Lot 6, Restes A1 (axe *tenant isolation*) — une règle de match écrite dans une saison ne vise jamais l'équipe, le
     * gymnase ni l'entraîneur d'une AUTRE saison du même club : chacun est inconnu sous le filtre de saison → 422 nommé,
     * rien d'écrit. Témoin : la même interdiction avec l'équipe et le gymnase de la saison passe.
     * Jumeau cité, l'autre club : {@see testTeamVenueBanIsScopedStampedAndTenantGuarded}.
     */
    public function testAMatchRuleNeverTargetsTheTeamVenueOrCoachOfAnotherSeason(): void
    {
        [$club, $user, $current] = $this->createClubUser('a');
        $other = $this->season($club, SeasonResolver::seasonYear(new DateTimeImmutable('today')) - 1);
        $team = $this->createTeam($club, $current, 'SM1');
        $venue = $this->createVenue($club, $current, 'Gymnase A');
        $otherTeam = $this->createTeam($club, $other, 'SM1 saison passée');
        $otherVenue = $this->createVenue($club, $other, 'Gymnase saison passée');
        $otherCoach = $this->createCoach($club, $other, 'Anna');
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json', 'HTTP_X-Season-Id' => $current->getId()];
        $refusals = [
            'Équipe inconnue pour ce club.' => ['scope' => 'TEAM', 'scopeTargetId' => $otherTeam->getId(), 'venueId' => $venue->getId(), 'ruleType' => 'HARD'],
            'Gymnase inconnu pour ce club.' => ['scope' => 'TEAM', 'scopeTargetId' => $team->getId(), 'venueId' => $otherVenue->getId(), 'ruleType' => 'HARD'],
            'Entraîneur inconnu pour ce club.' => ['scope' => 'COACH', 'scopeTargetId' => $otherCoach->getId(), 'ruleType' => 'PREFERRED', 'daysOfWeek' => [6], 'kickoffMin' => '14:00'],
        ];

        foreach ($refusals as $message => $body) {
            $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode($body, \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(422, \sprintf('l\'objet d\'une autre saison est inconnu (%s)', $message));
            self::assertStringContainsString($message, json_encode($this->responseData(), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        }
        $this->scopeGucToClub($club->getId());
        self::assertCount(0, $this->em->getRepository(MatchConstraint::class)->findBy(['clubId' => $club->getId()]), 'rien n\'est écrit');

        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode([
            'scope' => 'TEAM', 'scopeTargetId' => $team->getId(), 'venueId' => $venue->getId(), 'ruleType' => 'HARD',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'témoin : l\'équipe et le gymnase de la saison passent');
    }

    /**
     * P4-272 ⑤ (axe §7.1 tenant isolation) — une INDISPONIBILITÉ d'entraîneur (scope COACH)
     * s'écrit avec un coach DU CLUB (estampée club+saison), management-gated, TOUJOURS SOFT
     * (PREFERRED — HARD refusé), avec jours + fourchette (au moins un jour, au moins une borne) ;
     * et elle ne peut jamais viser le coach d'un AUTRE club : il est invisible sous les filtres
     * tenant → 422, zéro écriture cross-club.
     */
    public function testCoachUnavailabilityIsScopedStampedAndTenantGuarded(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $coachA = $this->createCoach($clubA, $seasonA, 'Anna');
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $coachB = $this->createCoach($clubB, $seasonB, 'Bob');
        $headers = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];
        $base = ['scope' => 'COACH', 'scopeTargetId' => $coachA->getId(), 'ruleType' => 'PREFERRED', 'daysOfWeek' => [6], 'kickoffMin' => '14:00', 'kickoffMax' => '16:00'];

        // Écriture = management par défaut : un membre non-gestionnaire est refusé.
        $editor = $this->createMember($clubA, 'member');
        $this->client->request('POST', '/api/match_constraints', [], [], $this->authHeaders($editor) + ['CONTENT_TYPE' => 'application/json'], json_encode($base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);

        // Gestionnaire : l'indisponibilité du coach A, samedi 14h00-16h00. Club/saison/scope estampés.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode($base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $this->scopeGucToClub($clubA->getId());
        $unavailability = $this->em->getRepository(MatchConstraint::class)->findOneBy(['clubId' => $clubA->getId(), 'scope' => ConstraintScope::COACH]);
        self::assertInstanceOf(MatchConstraint::class, $unavailability);
        self::assertSame($seasonA->getId(), $unavailability->getSeasonId());
        self::assertSame($coachA->getId(), $unavailability->getScopeTargetId());
        self::assertSame(RuleIntensity::PREFERRED, $unavailability->getRuleType());
        self::assertSame([6], $unavailability->getDaysOfWeek());
        self::assertSame('14:00', $unavailability->getKickoffMin()?->format('H:i'));
        self::assertNull($unavailability->getVenueId(), 'une indisponibilité ne porte aucun gymnase');

        // Une indisponibilité HARD est refusée (elle est toujours SOFT) → 422 nommé.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['ruleType' => 'HARD'] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Aucun jour → 422.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['daysOfWeek' => []] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Aucune borne de coup d'envoi → 422.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['scope' => 'COACH', 'scopeTargetId' => $coachA->getId(), 'ruleType' => 'PREFERRED', 'daysOfWeek' => [6]], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Un gymnase renseigné sur une indisponibilité → 422 (non pertinent).
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['venueId' => '11111111-1111-4111-8111-111111111111'] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // Le coach d'un AUTRE club est invisible → 422, aucune écriture cross-club.
        $this->client->request('POST', '/api/match_constraints', [], [], $headers, json_encode(['scopeTargetId' => $coachB->getId()] + $base, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'un coach d\'un autre club est inconnu → 422');

        // Une seule indisponibilité a été écrite (les tentatives invalides/cross-club n'ont rien créé).
        $this->scopeGucToClub($clubA->getId());
        self::assertCount(1, $this->em->getRepository(MatchConstraint::class)->findBy(['clubId' => $clubA->getId(), 'scope' => ConstraintScope::COACH]));
        // Et le club B n'a AUCUNE règle (jamais d'écriture cross-club chez lui).
        $this->scopeGucToClub($clubB->getId());
        self::assertCount(0, $this->em->getRepository(MatchConstraint::class)->findBy(['clubId' => $clubB->getId()]));
    }

    public function testTeamLinkIsSymmetricUniqueAndTenantScoped(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('a');
        $planA = SeasonPlanOf::id(self::getContainer(), $seasonA->getId());
        $sm1 = $this->createTeam($clubA, $seasonA, 'SM1');
        $sm2 = $this->createTeam($clubA, $seasonA, 'SM2');
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $foreign = $this->createTeam($clubB, $seasonB, 'Étrangère');
        $headers = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/team_links', [], [], $headers, json_encode([
            'teamAId' => $sm1->getId(), 'teamBId' => $sm2->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $planA,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        // SM2–SM1 is the SAME couple (normalized) → readable 422 duplicate.
        $this->client->request('POST', '/api/team_links', [], [], $headers, json_encode([
            'teamAId' => $sm2->getId(), 'teamBId' => $sm1->getId(), 'linkType' => 'BACK_TO_BACK', 'schedulePlanId' => $planA,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);

        // A foreign team is invisible → 422, no cross-club write.
        $this->client->request('POST', '/api/team_links', [], [], $headers, json_encode([
            'teamAId' => $sm1->getId(), 'teamBId' => $foreign->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $planA,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->em->getRepository(TeamLink::class)->findBy(['clubId' => $clubA->getId()]));

        // A team linked to itself is refused.
        $this->client->request('POST', '/api/team_links', [], [], $headers, json_encode([
            'teamAId' => $sm1->getId(), 'teamBId' => $sm1->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $planA,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    /**
     * Lot PASSERELLES PR-1 — le plafond se refuse à la SAISIE, jamais à la génération.
     * Sans lui, la 51ᵉ passerelle passerait ici et ferait 422-FAILED le solve (le bord
     * Pydantic `MAX_TEAM_LINKS` la refuse) : une panne loin de sa cause. Le miroir des
     * deux littéraux est gardé par TeamLinkPayloadParityTest::testWriteCapMirrorsTheEngineEdgeCap.
     */
    public function testTheFiftyFirstTeamLinkIsRefusedAtWriteTime(): void
    {
        [$clubA, $userA, $seasonA] = $this->createClubUser('cap');
        $planA = SeasonPlanOf::id(self::getContainer(), $seasonA->getId());
        $headers = $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'];

        // 11 équipes offrent 55 couples : on en persiste 50 directement (le rail API
        // n'est pas le sujet ici), la 51ᵉ passe par l'API et doit être refusée.
        $teams = [];
        for ($i = 0; $i < 11; ++$i) {
            $teams[] = $this->createTeam($clubA, $seasonA, 'Cap' . $i);
        }
        $seeded = 0;
        for ($a = 0; $a < 11 && $seeded < 50; ++$a) {
            for ($b = $a + 1; $b < 11 && $seeded < 50; ++$b) {
                [$low, $high] = strcasecmp($teams[$a]->getId(), $teams[$b]->getId()) <= 0
                    ? [$teams[$a], $teams[$b]] : [$teams[$b], $teams[$a]];
                $link = new TeamLink;
                $link->setClubId($clubA->getId());
                $link->setSeasonId($seasonA->getId());
                $link->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $seasonA->getId()));
                $link->setTeamAId($low->getId());
                $link->setTeamBId($high->getId());
                $link->setLinkType(TeamLinkType::NOT_SIMULTANEOUS);
                $this->em->persist($link);
                ++$seeded;
            }
        }
        $this->em->flush();

        // La 51ᵉ (le couple encore libre) est refusée avec un message NOMMÉ.
        $this->client->request('POST', '/api/team_links', [], [], $headers, json_encode([
            'teamAId' => $teams[9]->getId(), 'teamBId' => $teams[10]->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $planA,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('nombre maximal de passerelles', (string) $this->client->getResponse()->getContent());

        // Supprimer une passerelle rouvre la porte : le cap borne, il ne fige pas.
        $one = $this->em->getRepository(TeamLink::class)->findOneBy(['clubId' => $clubA->getId()]);
        self::assertInstanceOf(TeamLink::class, $one);
        $this->em->remove($one);
        $this->em->flush();
        $this->client->request('POST', '/api/team_links', [], [], $headers, json_encode([
            'teamAId' => $teams[9]->getId(), 'teamBId' => $teams[10]->getId(), 'linkType' => 'NOT_SIMULTANEOUS', 'schedulePlanId' => $planA,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
    }

    // ── Trajet adverse (P2-54 RMM-9 PR-3) : le trajet est CLUB-spécifique (siège) ──

    /**
     * NR axe §7.1 tenant isolation : l'appariement « libellé → gymnase » vit dans une table
     * TENANT (club-scoped, sans saison — amendement 2026-09-20). Club A ne lit/écrit jamais
     * l'`OpponentVenueLink` de club B. Falsifié dans les deux sens : chaque club voit SON lien
     * et RIEN de l'autre.
     */
    public function testOpponentVenueLinkIsTenantScopedAndDoesNotLeak(): void
    {
        [$clubA] = $this->createClubUser('a');
        [$clubB, $userB] = $this->createClubUser('b');

        // Un lien pour A, un pour B — MÊME code adverse et MÊME libellé : seule la frontière
        // tenant (RLS) les sépare.
        $this->seedLink($clubA, 'ORGSHARED', 'SALLE X', '166900001', OpponentVenueLinkSource::MANUAL);
        $this->seedLink($clubB, 'ORGSHARED', 'SALLE X', '166900002', OpponentVenueLinkSource::MANUAL);

        // Club A ne voit QUE son lien (ref …001), jamais celui de B.
        $this->scopeGucToClub($clubA->getId());
        $rowsA = $this->em->getRepository(OpponentVenueLink::class)->findBy(['opponentOrganismeCode' => 'ORGSHARED']);
        self::assertCount(1, $rowsA);
        self::assertSame($clubA->getId(), $rowsA[0]->getClubId());
        self::assertSame('166900001', $rowsA[0]->getVenueExternalRef());

        // Club B ne voit QUE …002.
        $this->scopeGucToClub($clubB->getId());
        $rowsB = $this->em->getRepository(OpponentVenueLink::class)->findBy(['opponentOrganismeCode' => 'ORGSHARED']);
        self::assertCount(1, $rowsB);
        self::assertSame('166900002', $rowsB[0]->getVenueExternalRef());

        // Le feed de B ne montre jamais les adversaires de A (B n'a aucune rencontre AWAY).
        $this->client->request('GET', '/api/opponents/travel', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        self::assertSame([], $this->responseData()['opponents'] ?? ['sentinel']);
    }

    public function testClubTravelCacheIsTenantScoped(): void
    {
        [$clubA] = $this->createClubUser('a');
        [$clubB] = $this->createClubUser('b');
        $cache = self::getContainer()->get(TravelTimeCache::class);

        // Même clé EXACTE (mêmes coordonnées, même profil) pour les deux clubs — seule la
        // frontière tenant (RLS) sépare leurs deux valeurs.
        $this->scopeGucToClub($clubA->getId());
        $cache->store($clubA->getId(), IgnRoutingClient::PROFILE_CAR, 45.5, 4.5, 46.0, 5.0, 42);
        $this->scopeGucToClub($clubB->getId());
        $cache->store($clubB->getId(), IgnRoutingClient::PROFILE_CAR, 45.5, 4.5, 46.0, 5.0, 99);

        // Club A ne voit QUE sa valeur (42) — jamais la ligne de B.
        $this->scopeGucToClub($clubA->getId());
        self::assertSame(42, $cache->lookup($clubA->getId(), IgnRoutingClient::PROFILE_CAR, 45.5, 4.5, 46.0, 5.0));
        $rowsA = $this->em->getRepository(ClubTravelCache::class)->findAll();
        self::assertCount(1, $rowsA, 'la RLS ne montre au club A que sa propre ligne de cache');
        self::assertSame($clubA->getId(), $rowsA[0]->getClubId());

        // Club B ne voit QUE 99.
        $this->scopeGucToClub($clubB->getId());
        self::assertSame(99, $cache->lookup($clubB->getId(), IgnRoutingClient::PROFILE_CAR, 45.5, 4.5, 46.0, 5.0));
    }

    /**
     * Les gestes d'appariement sont management-gated (SEC-07) : un membre non-management est
     * refusé (403), et un code d'adversaire inconnu (aucune rencontre AWAY) rend 422 sans écrire.
     */
    public function testOpponentVenueWritesAreManagementGated(): void
    {
        [$clubA, $userA] = $this->createClubUser('a');
        $editor = $this->createMember($clubA, 'member');

        // Un membre non-management ne peut pas apparier (403 gagne sur le 422).
        $this->client->request('POST', '/api/opponents/ORGX/venues', [], [], $this->authHeaders($editor) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueLabel' => 'Gymnase', 'fbiLabel' => 'SALLE X', 'latitude' => 45.7, 'longitude' => 4.9,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);

        // Un code sans rencontre AWAY du club cette saison → 422, aucune écriture.
        $this->client->request('POST', '/api/opponents/ORGX/venues', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueLabel' => 'Gymnase', 'fbiLabel' => 'SALLE X', 'latitude' => 45.7, 'longitude' => 4.9,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        $this->scopeGucToClub($clubA->getId());
        self::assertCount(0, $this->em->getRepository(OpponentVenueLink::class)->findBy(['opponentOrganismeCode' => 'ORGX']));
    }

    /**
     * NR axe §7.1 tenant isolation — un lien d'un club reste scopé TENANT : club B ne peut ni
     * lire ni ré-apparier/supprimer le lien de A. Un PUT/DELETE de B sur l'id du lien de A rend
     * 404 byte-identique (RLS : le lien de A est invisible à B). Falsifié : le lien de A intact.
     */
    public function testAForeignClubCannotReadOrRepointAnotherClubsLink(): void
    {
        [$clubA] = $this->createClubUser('teama');
        [$clubB, $userB] = $this->createClubUser('teamb');

        $link = $this->seedLink($clubA, 'ORGTEAM', 'SALLE A', '166900042', OpponentVenueLinkSource::MANUAL);

        // Club A voit son lien ; club B ne voit rien.
        $this->scopeGucToClub($clubA->getId());
        self::assertCount(1, $this->em->getRepository(OpponentVenueLink::class)->findBy(['opponentOrganismeCode' => 'ORGTEAM']));
        $this->scopeGucToClub($clubB->getId());
        self::assertCount(0, $this->em->getRepository(OpponentVenueLink::class)->findBy(['opponentOrganismeCode' => 'ORGTEAM']));

        // Club B tente de ré-apparier le lien de A → 404 (le lien de A est invisible, RLS).
        $this->client->request('PUT', '/api/opponents/venue-links/' . $link->getId(), [], [], $this->authHeaders($userB) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueLabel' => 'Gymnase pirate', 'latitude' => 45.7, 'longitude' => 4.9,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(404);

        // Le lien de A est intact.
        $this->scopeGucToClub($clubA->getId());
        $this->em->clear();
        $filters = $this->em->getFilters();
        foreach (['tenant_filter', 'season_filter'] as $filter) {
            if ($filters->isEnabled($filter)) {
                $filters->disable($filter);
            }
        }
        $survivor = $this->em->getRepository(OpponentVenueLink::class)->findOneBy(['opponentOrganismeCode' => 'ORGTEAM']);
        self::assertInstanceOf(OpponentVenueLink::class, $survivor);
        self::assertSame($clubA->getId(), $survivor->getClubId());
        self::assertSame('166900042', $survivor->getVenueExternalRef());
        self::assertSame('Gymnase A', $survivor->getVenueLabel());
    }

    /**
     * NR axe §7.1 tenant isolation — l'ORCHESTRATEUR `POST /api/opponents/refresh` lancé par B
     * (rattrapage des codes, auto-appariement des libellés, recalcul des trajets) n'écrit RIEN
     * chez A. Falsifié : le lien AUTO de A reste byte-identique après le refresh de B.
     */
    public function testRefreshOfBWritesNothingAtA(): void
    {
        [$clubA] = $this->createClubUser('autoa');
        [$clubB, $userB] = $this->createClubUser('autob');

        $this->seedLink($clubA, 'ORGAUTO', 'GYMNASE FEDERAL A', '166900777', OpponentVenueLinkSource::AUTO);

        $this->scopeGucToClub($clubB->getId());
        self::assertCount(0, $this->em->getRepository(OpponentVenueLink::class)->findBy(['opponentOrganismeCode' => 'ORGAUTO']));

        // Club B lance l'orchestrateur — B n'a aucune rencontre AWAY, les trois passes n'écrivent
        // rien, et le lien tenant de A est de toute façon inatteignable pour B.
        $this->client->request('POST', '/api/opponents/refresh', [], [], $this->authHeaders($userB) + ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);

        $this->scopeGucToClub($clubA->getId());
        $this->em->clear();
        $filters = $this->em->getFilters();
        foreach (['tenant_filter', 'season_filter'] as $filter) {
            if ($filters->isEnabled($filter)) {
                $filters->disable($filter);
            }
        }
        $survivor = $this->em->getRepository(OpponentVenueLink::class)->findOneBy(['opponentOrganismeCode' => 'ORGAUTO']);
        self::assertInstanceOf(OpponentVenueLink::class, $survivor);
        self::assertSame($clubA->getId(), $survivor->getClubId());
        self::assertSame(OpponentVenueLinkSource::AUTO, $survivor->getSource());
        self::assertSame('166900777', $survivor->getVenueExternalRef());
    }

    // ── Résolution des conflits (P4-207) : le statut vit dans une table TENANT ──

    /**
     * NR axe §7.1 tenant isolation : le statut de traitement d'un conflit vit dans
     * une table TENANT keyée sur l'empreinte. Club A pose un statut ; club B ne le
     * voit jamais dans son radar, et un PUT de B sur l'empreinte de A est refusé
     * (422 : absente du flux de B) — jamais une fuite ni un écrasement. Falsifié :
     * la ligne de A reste intacte en base après la tentative de B.
     */
    public function testConflictResolutionIsTenantScoped(): void
    {
        // Le radar tait les matchs passés (civil today) : on épingle l'horloge pour
        // que la rencontre du décor (2026-10-04) reste future quoi qu'il arrive.
        self::getContainer()->get(DevClockStore::class)->set(new DateTimeImmutable('2026-09-01 10:00:00'));

        [$clubA, $userA, $seasonA] = $this->createClubUser('cra');
        [$clubB, $userB, $seasonB] = $this->createClubUser('crb');
        $this->createAwayNoFootprintFixture($clubA, $seasonA);
        $this->createAwayNoFootprintFixture($clubB, $seasonB);

        // Club A stamps a status on its own conflict.
        $fingerprintA = $this->firstConflict($userA)['fingerprint'];
        self::assertIsString($fingerprintA);
        $this->putConflictResolution($userA, $fingerprintA, ['status' => 'DEROGATION_REQUESTED', 'note' => 'A seulement']);
        self::assertResponseStatusCodeSame(200);

        // A sees its resolution; B sees its OWN conflict (a distinct fingerprint) with
        // resolution null — never A's row.
        self::assertSame('DEROGATION_REQUESTED', $this->firstConflict($userA)['resolution']['status']);
        $conflictB = $this->firstConflict($userB);
        self::assertNull($conflictB['resolution'], 'club B ne voit jamais la résolution de A');
        self::assertNotSame($fingerprintA, $conflictB['fingerprint'], 'chaque club a sa propre empreinte (fixture distincte)');

        // B stamps A's fingerprint → 422 (absent from B's flow): no leak, no overwrite.
        $this->putConflictResolution($userB, $fingerprintA, ['status' => 'RESOLVED_INTERNALLY']);
        self::assertResponseStatusCodeSame(422);

        // A's row is untouched in the DB: still one row, club A, DEROGATION_REQUESTED.
        $this->em->clear();
        $this->scopeGucToClub($clubA->getId());
        $rows = $this->em->getRepository(ConflictResolution::class)->findBy(['fingerprint' => $fingerprintA]);
        self::assertCount(1, $rows);
        self::assertSame($clubA->getId(), $rows[0]->getClubId());
        self::assertSame(ConflictResolutionStatus::DEROGATION_REQUESTED, $rows[0]->getStatus());
        self::assertSame('A seulement', $rows[0]->getNote());
    }

    /**
     * NR axe §7.1 tenant isolation — « Envoyer aux coachs » e-maille des adresses TIERCES et tient
     * une mémoire par club (`conflict_mailing`). L'envoi de A n'atteint jamais un coach de B ; la
     * ligne de A est invisible à B (son GET n'a pas de « Envoyé le … », la RLS ne lui rend aucune
     * ligne de A, ni aucun reçu par conflit `conflict_mail_receipt`) ; l'aperçu de B (noms et
     * adresses, `mail-coaches/preview`) ne liste jamais un coach de A ; l'envoi de B ne part qu'à ses
     * coachs et sa mémoire ne contient jamais ceux de A.
     * Jumeau métier (envoi, mémoire, gardes) : {@see ConflictCoachMailApiTest}.
     */
    public function testConflictsMailedToCoachesNeverCrossClubs(): void
    {
        self::getContainer()->get(DevClockStore::class)->set(new DateTimeImmutable('2026-09-01 10:00:00'));
        [$clubA, $userA, $seasonA] = $this->createClubUser('mca');
        [$clubB, $userB, $seasonB] = $this->createClubUser('mcb');
        $coachA = $this->soloCoachInConflict($clubA, $seasonA, 'coach.a@club-a.test');
        $coachB = $this->soloCoachInConflict($clubB, $seasonB, 'coach.b@club-b.test');

        $this->client->enableProfiler();
        $this->client->request('POST', '/api/fixtures/conflicts/mail-coaches', [], [], $this->authHeaders($userA), '');
        self::assertResponseStatusCodeSame(200);
        $toA = array_map(static fn (RawMessage $m): string => $m->getTo()[0]->getAddress(), self::getMailerMessages());
        self::assertSame(['coach.a@club-a.test'], $toA, 'l\'envoi de A ne part qu\'aux coachs de A');

        $this->client->request('GET', '/api/fixtures/conflicts', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        $mailingB = $this->responseData()['coachMailing'] ?? null;
        self::assertIsArray($mailingB, 'le GET de B sert coachMailing');
        self::assertArrayHasKey('last', $mailingB);
        self::assertNull($mailingB['last'], 'B ne voit jamais l\'envoi de A');
        $this->scopeGucToClub($clubB->getId());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM conflict_mailing WHERE club_id = :a', ['a' => $clubA->getId()]), 'la RLS cache la ligne de A à B');

        // Reçus par conflit (quel conflit est parti à quel coach) : écrits pour A, invisibles à B.
        $this->scopeGucToClub($clubA->getId());
        self::assertGreaterThan(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM conflict_mail_receipt WHERE club_id = :a', ['a' => $clubA->getId()]), 'témoin : l\'envoi de A a écrit ses reçus');
        $this->scopeGucToClub($clubB->getId());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM conflict_mail_receipt WHERE club_id = :a', ['a' => $clubA->getId()]), 'la RLS cache les reçus de A à B');

        // L'aperçu de B (noms et adresses) ne liste que les coachs de B.
        $this->client->request('GET', '/api/fixtures/conflicts/mail-coaches/preview', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        $previewB = $this->responseData();
        self::assertSame([$coachB->getId()], array_column($previewB['recipients'] ?? [], 'coachId'), 'l\'aperçu de B ne liste que le coach de B');
        $rawPreviewB = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($coachA->getId(), $rawPreviewB);
        self::assertStringNotContainsString('coach.a@club-a.test', $rawPreviewB, 'l\'adresse d\'un coach de A n\'est jamais servie à B');

        $this->client->enableProfiler();
        $this->client->request('POST', '/api/fixtures/conflicts/mail-coaches', [], [], $this->authHeaders($userB), '');
        self::assertResponseStatusCodeSame(200);
        $toB = array_map(static fn (RawMessage $m): string => $m->getTo()[0]->getAddress(), self::getMailerMessages());
        self::assertSame(['coach.b@club-b.test'], $toB);

        $this->scopeGucToClub($clubB->getId());
        $memoryB = (string) $this->em->getConnection()->fetchOne('SELECT recipient_coach_ids FROM conflict_mailing WHERE club_id = :b', ['b' => $clubB->getId()]);
        self::assertStringContainsString($coachB->getId(), $memoryB);
        self::assertStringNotContainsString($coachA->getId(), $memoryB);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM conflict_mail_receipt WHERE coach_id = :a', ['a' => $coachA->getId()]), 'B ne lit ni n\'écrit jamais un reçu d\'un coach de A');
    }

    /**
     * The conflict-resolution writes are management-gated (SEC-07): a non-management
     * member is refused on PUT and on DELETE (403 wins, before any flow check).
     */
    public function testConflictResolutionWritesAreManagementGated(): void
    {
        [$clubA] = $this->createClubUser('crg');
        $editor = $this->createMember($clubA, 'member');
        // Well-formed fingerprint (passes the route requirement) — the 403 must fire
        // before any flow/existence check.
        $fingerprint = 'AWAY_NO_FOOTPRINT:11111111-1111-4111-8111-111111111111';

        $this->putConflictResolution($editor, $fingerprint, ['status' => 'DEROGATION_REQUESTED']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('DELETE', $this->conflictResolutionUrl($fingerprint), [], [], $this->authHeaders($editor));
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * NR axe §7.1 tenant isolation (lot N) — « erreur FBI » ouvre un NOUVEAU chemin d'écriture
     * vers le registre « à corriger dans FBI ». Un club qui déclare une erreur FBI en visant le
     * conflit d'un AUTRE club est refusé (422 : empreinte absente de son flux), et AUCUNE entrée
     * n'est créée — le chemin d'écriture se trouve derrière la validation tenant du flux.
     */
    public function testFbiErrorDeclarationCannotTargetAnotherClubsConflict(): void
    {
        self::getContainer()->get(DevClockStore::class)->set(new DateTimeImmutable('2026-09-01 10:00:00'));

        [$clubA, $userA, $seasonA] = $this->createClubUser('fea');
        [$clubB, $userB, $seasonB] = $this->createClubUser('feb');
        $fixtureAId = $this->createAwayNoFootprintFixture($clubA, $seasonA);
        $this->createAwayNoFootprintFixture($clubB, $seasonB);

        $fingerprintA = $this->firstConflict($userA)['fingerprint'];
        self::assertIsString($fingerprintA);

        // B déclare une erreur FBI en visant l'empreinte de A → 422 (absente du flux de B).
        $this->putConflictResolution($userB, $fingerprintA, [
            'status' => 'FBI_ERROR',
            'fbiCorrection' => ['fixtureId' => $fixtureAId, 'field' => 'venue'],
        ]);
        self::assertResponseStatusCodeSame(422);

        // Aucune entrée « à corriger dans FBI » n'a été créée, ni chez A ni chez B.
        $this->scopeGucToClub($clubA->getId());
        self::assertCount(0, $this->em->getRepository(FbiCorrection::class)->findBy(['fixtureId' => $fixtureAId]));
        $this->scopeGucToClub($clubB->getId());
        self::assertCount(0, $this->em->getRepository(FbiCorrection::class)->findAll());

        unset($clubB, $seasonB);
    }

    /**
     * NR axe §7.1 tenant isolation (lot N, point 4) — LA garde qui vérifie que la rencontre
     * désignée par une « erreur FBI » appartient bien AU CONFLIT. Le club B poste sur SON
     * PROPRE conflit de collision (valide, empreinte présente dans SON flux : la garde AMONT
     * est franchie), mais nomme dans le complément une rencontre qui n'est PAS un côté de ce
     * conflit → refus, aucune ligne créée.
     *
     * ⚠ Écrit pour être FALSIFIABLE (backend.md §défense en profondeur) : la cible du cas (1)
     * est une rencontre VISIBLE de B mais HORS du conflit — désactiver la SEULE garde
     * d'appartenance la laisse alors ouvrir une entrée (test rouge, preuve de chute faite).
     * Nommer une rencontre d'un AUTRE club (cas (2)) ne prouverait PAS cette garde : la
     * recherche de fixture tenant-filtrée la réduit déjà à null (« introuvable »), seconde
     * ceinture qui garderait le test vert la garde d'appartenance désactivée. Le cas existant
     * {@see self::testFbiErrorDeclarationCannotTargetAnotherClubsConflict} couvre, lui, la
     * garde AMONT (empreinte absente du flux). On vérifie tout de même ici la sécurité
     * cross-club (cas (2)), sans aucune fuite.
     */
    public function testFbiErrorComplementMustNameASideOfTheOwnConflict(): void
    {
        self::getContainer()->get(DevClockStore::class)->set(new DateTimeImmutable('2026-09-01 10:00:00'));

        [$clubA, , $seasonA] = $this->createClubUser('csa');
        [$clubB, $userB, $seasonB] = $this->createClubUser('csb');

        // B a un VRAI conflit de collision (empreinte dans SON flux) ...
        $this->createVenueOverlapConflict($clubB, $seasonB);
        // ... plus une rencontre VISIBLE de B hors du conflit (la cible qui isole la garde) ...
        $bystanderB = $this->createLoneHomeFixture($clubB, $seasonB);
        // ... et A a une rencontre à lui (cible cross-club du cas 2).
        $foreignA = $this->createLoneHomeFixture($clubA, $seasonA);

        $fingerprintB = $this->firstConflict($userB)['fingerprint'];
        self::assertIsString($fingerprintB);

        // (1) B nomme une rencontre à LUI HORS du conflit → la garde d'appartenance refuse.
        $this->putConflictResolution($userB, $fingerprintB, [
            'status' => 'FBI_ERROR',
            'fbiCorrection' => ['fixtureId' => $bystanderB, 'field' => 'venue'],
        ]);
        self::assertResponseStatusCodeSame(422);

        // (2) B nomme une rencontre du club A → refusé aussi.
        $this->putConflictResolution($userB, $fingerprintB, [
            'status' => 'FBI_ERROR',
            'fbiCorrection' => ['fixtureId' => $foreignA, 'field' => 'venue'],
        ]);
        self::assertResponseStatusCodeSame(422);

        // Aucune entrée « à corriger dans FBI » nulle part, ni chez A ni chez B.
        $this->scopeGucToClub($clubB->getId());
        self::assertCount(0, $this->em->getRepository(FbiCorrection::class)->findAll());
        $this->scopeGucToClub($clubA->getId());
        self::assertCount(0, $this->em->getRepository(FbiCorrection::class)->findAll());
    }

    /**
     * NR axe §7.1 tenant isolation — le registre « à corriger dans FBI » vit dans une
     * table TENANT. Club A ouvre une entrée ; club B ne la lit jamais (sa
     * `findOpenBySeason`/`findOpen` reste vide sur la MÊME rencontre+champ), et une
     * fermeture par B sur l'entrée de A est impossible (invisible sous le GUC de B).
     * Falsifié dans les deux sens : chaque club voit SA ligne et RIEN de l'autre.
     */
    public function testFbiCorrectionsAreTenantScoped(): void
    {
        [$clubA, , $seasonA] = $this->createClubUser('fca');
        [$clubB, , $seasonB] = $this->createClubUser('fcb');

        // Même rencontre (id) et même champ des deux côtés : SEULE la frontière tenant
        // les sépare — une fuite se verrait immédiatement.
        $fixtureId = '33333333-3333-4333-8333-333333333333';
        $this->seedFbiCorrection($clubA, $seasonA, $fixtureId, '15:00', '15:30');
        $this->seedFbiCorrection($clubB, $seasonB, $fixtureId, '18:00', '18:30');

        $repo = $this->em->getRepository(FbiCorrection::class);

        // Le registre de A voit SON entrée (app 15:00), jamais celle de B.
        $this->scopeGucToClub($clubA->getId());
        $openA = $repo->findOpenBySeason($seasonA->getId());
        self::assertCount(1, $openA);
        self::assertSame($clubA->getId(), $openA[0]->getClubId());
        self::assertSame('15:00', $openA[0]->getAppValue());
        self::assertInstanceOf(FbiCorrection::class, $repo->findOpen($fixtureId, FbiCorrectionField::KICKOFF));

        // Le registre de B voit SON entrée (app 18:00), jamais celle de A.
        $this->scopeGucToClub($clubB->getId());
        $openB = $repo->findOpenBySeason($seasonB->getId());
        self::assertCount(1, $openB);
        self::assertSame($clubB->getId(), $openB[0]->getClubId());
        self::assertSame('18:00', $openB[0]->getAppValue());

        // B ne « ferme » jamais l'entrée de A : sous le GUC de B, la ligne de A est
        // introuvable par son id (RLS), donc rien à fermer côté B.
        self::assertNull($repo->findOneBy(['id' => $openA[0]->getId()]));

        // La ligne de A reste OUVERTE en base sous le scope de A.
        $this->scopeGucToClub($clubA->getId());
        $this->em->clear();
        $survivor = $repo->findOneBy(['fixtureId' => $fixtureId, 'field' => FbiCorrectionField::KICKOFF]);
        self::assertInstanceOf(FbiCorrection::class, $survivor);
        self::assertTrue($survivor->isOpen());
        self::assertSame($clubA->getId(), $survivor->getClubId());
    }

    public function testFbiIngestionsAreScopedToTheClub(): void
    {
        [$clubA, , $seasonA] = $this->createClubUser('a');
        $this->scopeGucToClub($clubA->getId());
        $this->em->persist(new FbiIngestion($clubA->getId(), $seasonA->getId(), FbiIngestionSource::FBI_XLSX, new DateTimeImmutable, 3, 1, 0, 0));
        $this->em->flush();

        [$clubB, $userB] = $this->createClubUser('b');

        // Club B's freshness read (open to any member) sees nothing of club A's deposit.
        $this->client->request('GET', '/api/fbi-ingestions/latest', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertArrayHasKey('latest', $data);
        self::assertNull($data['latest']);

        // And the RLS-scoped repository confirms the boundary directly.
        $this->scopeGucToClub($clubB->getId());
        self::assertCount(0, $this->em->getRepository(FbiIngestion::class)->findBy(['clubId' => $clubA->getId()]));
    }

    public function testReviewEndpointsNeverTouchAForeignClubsFixtures(): void
    {
        [$clubA, $userA] = $this->createClubUser('rvA');
        [$clubB] = $this->createClubUser('rvB');
        $foreign = $this->createDeviatedFixture($clubB, 'Adversaire B');

        // Bulk/line review by fixtureIds: the foreign id is invisible → ignored.
        $this->client->request('POST', '/api/fixtures/review', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'fixtureIds' => [$foreign->getId()],
        ]));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->responseData()['reviewed']);

        // Per-deviation review on a foreign fixture: 404 (tenant), nothing written.
        $this->client->request('POST', '/api/fixtures/review/deviations', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
            'fixtureId' => $foreign->getId(),
            'field' => 'date',
            'choice' => 'take_source',
        ]));
        self::assertResponseStatusCodeSame(404);

        // Club B's fixture is untouched: still OUT_OF_SYNC with its écart, its
        // date never adopted. Read raw (bypassing the ORM identity map) under B's
        // scope, on the shared dama connection.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->scopeGucToClub($clubB->getId());
        $row = $em->getConnection()->fetchAssociative(
            'SELECT f.review_state, f.match_date, COALESCE(t.pending_deviations::text, \'[]\') AS pending_deviations FROM fixture f LEFT JOIN fixture_federal_tracking t ON t.fixture_id = f.id WHERE f.id = ?',
            [$foreign->getId()],
        );
        self::assertIsArray($row);
        self::assertSame('OUT_OF_SYNC', $row['review_state']);
        self::assertSame('2026-10-04', substr((string) $row['match_date'], 0, 10), 'take_source never fired cross-club');
        self::assertNotSame('[]', (string) $row['pending_deviations'], 'the écart is untouched');

        unset($clubA);
    }

    /**
     * Lot prod Matchs PR 2 — le geste « Tout marquer comme vu — extérieurs » (`{scope: "away"}`)
     * sélectionne les extérieurs sans aucun identifiant fourni par le client : il n'acquitte JAMAIS
     * ceux d'un autre club. Témoin : sous SON identité, le club B acquitte bien son extérieur (il
     * était éligible — le 0 du club A n'est pas vide par construction).
     */
    public function testAwayScopeNeverAcknowledgesAForeignClubsAways(): void
    {
        [, $userA] = $this->createClubUser('awA');
        [$clubB, $userB, $seasonB] = $this->createClubUser('awB');
        $foreignAway = $this->createAwayNoFootprintFixture($clubB, $seasonB);

        $this->client->request('POST', '/api/fixtures/review', [], [], $this->authHeaders($userA) + ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['scope' => 'away']));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->responseData()['reviewed'], 'aucun extérieur du club B n\'est vu par le club A');

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->scopeGucToClub($clubB->getId());
        $state = $em->getConnection()->fetchOne('SELECT review_state FROM fixture WHERE id = ?', [$foreignAway]);
        self::assertSame('NEW', $state, 'l\'extérieur du club B reste à voir');

        $this->client->request('POST', '/api/fixtures/review', [], [], $this->authHeaders($userB) + ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['scope' => 'away']));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->responseData()['reviewed'], 'témoin : le club B acquitte son propre extérieur');
    }

    /**
     * NR axe §7.1 tenant isolation (revue lot L) — la lecture « Déjà dans FBI » d'un
     * gestionnaire, qui ÉCRIT désormais (un championnat commencé passe seul ses domiciles
     * validables), ne lit ni n'écrit jamais les rencontres d'un AUTRE club. Ordre imposé par
     * l'écriture-à-la-lecture : A lit D'ABORD (0 validable, 0 balayé) ; la lecture brute prouve
     * que la rencontre ÉLIGIBLE de B est restée UNPLACED sans source ; PUIS B lit et la balaie
     * (`swept` 1) — témoin qu'elle était bien éligible, le 0 de A ne venant que du cloisonnement.
     */
    public function testLeagueValidationNeverReadsOrWritesAForeignClubsFixtures(): void
    {
        [$clubA, $userA] = $this->createClubUser('lva');
        [$clubB, $userB, $seasonB] = $this->createClubUser('lvb');
        $venueB = $this->createVenue($clubB, $seasonB, 'Gymnase B');

        // B : un domicile UNPLACED portant heure + gymnase, sans écart, dont le championnat
        // est ÉCHU (échéance de saisie passée) → validable « validé ligue » (lot O).
        $compB = $this->createCompetition($clubB, $seasonB, 'Championnat B');
        $compB->setEntryDeadline(new DateTimeImmutable('2020-09-10'));
        $foreign = $this->createFixture($clubB, 'Adversaire B');
        $this->scopeGucToClub($clubB->getId());
        $foreign->setCompetitionId($compB->getId());
        $foreign->setVenueId($venueB->getId());
        $foreign->setKickoffTime(new DateTimeImmutable('15:30'));
        $this->em->flush();
        $foreignId = $foreign->getId();

        // A lit D'ABORD : rien à valider, rien balayé (sa lecture gestionnaire écrit, mais
        // jamais hors de son club).
        $this->client->request('GET', '/api/fixtures/league-validation', [], [], $this->authHeaders($userA));
        self::assertResponseStatusCodeSame(200);
        $readByA = $this->responseData();
        self::assertSame(0, $readByA['totalValidatable'] ?? -1);
        self::assertSame(0, $readByA['swept'] ?? -1, 'la lecture de A ne balaie aucune rencontre de B');

        // La rencontre de B est intacte : toujours UNPLACED, aucune source de placement.
        // Lecture BRUTE sous le scope de B (la connexion dama partagée est scopée club).
        $this->scopeGucToClub($clubB->getId());
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $row = $connection->fetchAssociative('SELECT CASE WHEN t.state IN (\'SUBMITTED\', \'VALIDATED\') THEN t.state ELSE f.status END AS status, f.placement_source FROM fixture f LEFT JOIN fixture_federal_tracking t ON t.fixture_id = f.id WHERE f.id = ?', [$foreignId]);
        self::assertIsArray($row);
        self::assertSame('UNPLACED', $row['status'], 'la lecture de A ne valide jamais la rencontre de B');
        self::assertNull($row['placement_source'], 'aucune source de placement posée cross-club');

        // Témoin : sous SA propre identité, B la balaie bien — le 0 vu par A ne peut donc
        // venir que du cloisonnement, jamais de l'inéligibilité de la rencontre.
        $this->client->request('GET', '/api/fixtures/league-validation', [], [], $this->authHeaders($userB));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->responseData()['swept'] ?? -1, 'témoin : la rencontre de B était bien éligible');

        unset($clubA);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        // The conflict radar filters strictly past matches by the club's civil today
        // (DevAwareClock → DevClockStore, Redis, NOT rolled back by dama). Any test
        // that pins it must release it, whatever happened.
        self::getContainer()->get(DevClockStore::class)->set(null);
        parent::tearDown();
    }

    /** A placed HOME fixture carrying one open pending deviation (OUT_OF_SYNC). */
    private function createDeviatedFixture(Club $club, string $opponent): Fixture
    {
        $fixture = $this->createFixture($club, $opponent);
        $this->scopeGucToClub($club->getId());
        $fixture->setVenueId('22222222-2222-4222-8222-222222222222');
        $this->stageFixture($fixture, FixtureStatus::PLACED, new DateTimeImmutable, $this->em);
        new FederalFollowUp($this->em)->deviations($fixture)->put([
            'field' => 'date',
            'appValue' => '2026-10-04',
            'sourceValue' => '2026-10-11',
            'channel' => 'FBI_XLSX',
            'seenAt' => '2026-09-01T10:00:00+00:00',
            'autoApplied' => false,
        ]);
        $fixture->setReviewState(FixtureReviewState::OUT_OF_SYNC);
        $this->em->flush();

        return $fixture;
    }

    /** An OPEN « à corriger dans FBI » kickoff entry for the club+season. */
    private function seedFbiCorrection(Club $club, Season $season, string $fixtureId, string $appValue, string $fbiValue): void
    {
        $this->scopeGucToClub($club->getId());
        $row = (new FbiCorrection)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())
            ->setFixtureId($fixtureId)
            ->setField(FbiCorrectionField::KICKOFF)
            ->setAppValue($appValue)
            ->setFbiValue($fbiValue)
            ->setDecidedBy('44444444-4444-4444-8444-444444444444');
        $this->em->persist($row);
        $this->em->flush();
    }

    private function seedLink(Club $club, string $code, string $fbiLabel, string $venueRef, OpponentVenueLinkSource $source): OpponentVenueLink
    {
        $this->scopeGucToClub($club->getId());
        $normalizer = self::getContainer()->get(VenueLabelNormalizer::class);
        $link = (new OpponentVenueLink)
            ->setClubId($club->getId())
            ->setOpponentOrganismeCode($code)
            ->setFbiLabel($fbiLabel)
            ->setFbiLabelNorm($normalizer->normalize($fbiLabel))
            ->setVenueExternalRef($venueRef)
            ->setVenueLabel('Gymnase A')
            ->setLatitude(45.75)
            ->setLongitude(4.85)
            ->setSource($source);
        $this->em->persist($link);
        $this->em->flush();

        return $link;
    }

    private function createTeam(Club $club, Season $season, string $name): Team
    {
        $this->scopeGucToClub($club->getId());
        $sport = $this->em->getRepository(Sport::class)->findOneBy(['isActive' => true]);
        if (null === $sport) {
            $uid = uniqid('', true);
            $sport = new Sport;
            $sport->setName('Basket ' . $uid);
            $sport->setSlug('basket-' . $uid);
            $sport->setIsActive(true);
            $this->em->persist($sport);
        }
        $category = new SportCategory;
        $category->setClubId($club->getId());
        $category->setSportId($sport->getId());
        $category->setName('U13-' . uniqid('', true));
        $this->em->persist($category);

        $team = new Team;
        $team->setClubId($club->getId());
        $team->setSeasonId($season->getId());
        $team->setSportCategoryId($category->getId());
        $team->setPriorityTierId(3);
        $team->setName($name);
        $team->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        return $team;
    }

    private function createVenue(Club $club, Season $season, string $name): Venue
    {
        $this->scopeGucToClub($club->getId());
        $venue = $this->newVenue($club->getId(), $season->getId(), $name);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    private function createCoach(Club $club, Season $season, string $firstName): Coach
    {
        $this->scopeGucToClub($club->getId());
        $coach = $this->newCoach($club->getId(), $season->getId(), $firstName, 'Coach')->setIsActive(true);
        $this->em->persist($coach);
        $this->em->flush();

        return $coach;
    }

    private function createMember(Club $club, string $role): User
    {
        $hasher = self::getContainer()->get('security.user_password_hasher');
        $uid = uniqid($role, true);
        $user = new User;
        $user->setEmail($role . $uid . '@test.com');
        $user->setFirstName('N');
        $user->setLastName('Member');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);

        $this->scopeGucToClub($club->getId());
        $membership = new ClubUser;
        $membership->setClubId($club->getId());
        $membership->setUserId($user->getId());
        $membership->setRole($role);
        $membership->setIsActive(true);
        $this->em->persist($membership);
        $this->em->flush();

        return $user;
    }

    /**
     * @return array{0: Club, 1: User, 2: Season}
     */
    private function createClubUser(string $suffix): array
    {
        $uid = uniqid($suffix, true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Club match ' . $suffix);
        $club->setSlug('club-match-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode(strtoupper(substr(md5($uid), 0, 3)) . strtoupper(substr(md5($uid), 3, 10)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('match' . $uid . '@test.com');
        $user->setFirstName('Match');
        $user->setLastName('User');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $membership = new ClubUser;
        $membership->setClubId($club->getId());
        $membership->setUserId($user->getId());
        $membership->setRole('admin');
        $membership->setIsActive(true);
        $this->em->persist($membership);

        $season = $this->season($club, SeasonResolver::seasonYear(new DateTimeImmutable('today')));
        $this->em->flush();

        return [$club, $user, $season];
    }

    private function season(Club $club, int $startYear): Season
    {
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName((string) $startYear);
        $season->setStartDate(new DateTimeImmutable($startYear . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        // Matches require a settled season plan (cockpit state 3) — point the plan
        // at a version so these tests exercise the tenant boundary, not the guard.
        $this->settleSeasonPlan($season);

        return $season;
    }

    private function createFixture(Club $club, string $opponent): Fixture
    {
        $this->scopeGucToClub($club->getId());
        $season = $this->em->getRepository(Season::class)->findOneBy(['clubId' => $club->getId()]);
        $fixture = new Fixture;
        $fixture->setClubId($club->getId());
        $fixture->setSeasonId($season->getId());
        $fixture->setTeamId($teamId = $this->clubTeamId('11111111-1111-4111-8111-111111111111', $club->getId(), $season->getId()));
        $fixture->setCompetitionId($this->friendlyCompetitionIdFor($teamId, $club->getId(), $season->getId()));
        $fixture->setMatchDate(new DateTimeImmutable('2026-10-04'));
        $fixture->setHomeAway(FixtureHomeAway::HOME);
        $fixture->setOpponentLabel($opponent);
        $this->em->persist($fixture);
        $this->em->flush();

        return $fixture;
    }

    private function createHomeFixtureWithLabel(Club $club, Season $season, string $venueLabel, ?string $venueId = null): string
    {
        $this->scopeGucToClub($club->getId());
        $fixture = new Fixture;
        $fixture->setClubId($club->getId());
        $fixture->setSeasonId($season->getId());
        $fixture->setTeamId($teamId = $this->clubTeamId('11111111-1111-4111-8111-111111111111', $club->getId(), $season->getId()));
        $fixture->setCompetitionId($this->friendlyCompetitionIdFor($teamId, $club->getId(), $season->getId()));
        $fixture->setMatchDate(new DateTimeImmutable('2026-10-04'));
        $fixture->setHomeAway(FixtureHomeAway::HOME);
        $fixture->setOpponentLabel('Adversaire');
        $fixture->setFbiVenueLabel($venueLabel);
        if (null !== $venueId) {
            $fixture->setVenueId($venueId);
        }
        $this->em->persist($fixture);
        $this->em->flush();

        return $fixture->getId();
    }

    private function createCompetition(Club $club, Season $season, string $name): Competition
    {
        $this->scopeGucToClub($club->getId());

        // Un championnat de la fédération (lot 7, PR 6b) : ses matchs sont suivis, « validé ligue » compris.
        return $this->fbiCompetitionFor($this->clubTeamId('11111111-1111-4111-8111-111111111111', $club->getId(), $season->getId()), $name, CompetitionType::CHAMPIONSHIP);
    }

    /** Un engagement écrit en SQL brut, sous la RLS du club posé : seule la base peut alors refuser. */
    private function insertEngagement(Club $club, Season $season, string $competitionId, string $teamId): int|string
    {
        $this->scopeGucToClub($club->getId());

        return $this->em->getConnection()->executeStatement(
            'INSERT INTO engagement (id, version, created_at, updated_at, club_id, season_id, competition_id, team_id) VALUES (gen_random_uuid(), 1, now(), now(), ?, ?, ?, ?)',
            [$club->getId(), $season->getId(), $competitionId, $teamId],
        );
    }

    /** Une ligne de suivi fédéral « à saisir » écrite au nom du club, sous sa RLS, pour le match désigné. */
    private function insertTracking(Club $club, Fixture $fixture): int|string
    {
        $this->scopeGucToClub($club->getId());

        return $this->em->getConnection()->executeStatement(
            'INSERT INTO fixture_federal_tracking (fixture_id, club_id, season_id, version, created_at, updated_at, state, pending_deviations, fbi_echo, kept_venue_label)'
            . ' VALUES (?, ?, ?, 1, now(), now(), \'TO_ENTER\', \'[]\', NULL, NULL)',
            [$fixture->getId(), $club->getId(), $fixture->getSeasonId()],
        );
    }

    /** Le SQLSTATE du refus de la base, ou null si l'écriture passe ; rien ne reste (point de sauvegarde annulé). */
    private function sqlStateOf(callable $write): ?string
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $write();

            return null;
        } catch (DriverException $refusal) {
            return $refusal->getSQLState();
        } finally {
            $connection->rollBack();
        }
    }

    /**
     * Un export FBI au format réel (en-tête du fichier fédéral), écrit dans un fichier temporaire.
     *
     * @param list<list<string>> $rows
     */
    private function fbiFile(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Division', 'N° de match ', 'Equipe 1', 'Equipe 2', 'Date de rencontre', 'Heure', 'Salle'], ...$rows], null, 'A1');
        $path = tempnam(sys_get_temp_dir(), 'fbi') . '.xlsx';
        new Xlsx($spreadsheet)->save($path);

        return $path;
    }

    /** An AWAY fixture with no kickoff → exactly one AWAY_NO_FOOTPRINT conflict. */
    private function createAwayNoFootprintFixture(Club $club, Season $season): string
    {
        $this->scopeGucToClub($club->getId());
        $fixture = new Fixture;
        $fixture->setClubId($club->getId());
        $fixture->setSeasonId($season->getId());
        $fixture->setTeamId($teamId = $this->clubTeamId('11111111-1111-4111-8111-111111111111', $club->getId(), $season->getId()));
        $fixture->setCompetitionId($this->friendlyCompetitionIdFor($teamId, $club->getId(), $season->getId()));
        $fixture->setMatchDate(new DateTimeImmutable('2026-10-04'));
        $fixture->setHomeAway(FixtureHomeAway::AWAY);
        $fixture->setOpponentLabel('Adversaire sans empreinte');
        // No kickoff and no habit on the team's weekday → AWAY_NO_FOOTPRINT (severity 7).
        $this->em->persist($fixture);
        $this->em->flush();

        return $fixture->getId();
    }

    /**
     * Two HOME fixtures (distinct teams) on the SAME venue with overlapping windows →
     * exactly one VENUE_OVERLAP conflict (no coach → no person conflict). The family on
     * which « erreur FBI » is accepted.
     */
    private function createVenueOverlapConflict(Club $club, Season $season): void
    {
        $venue = $this->createVenue($club, $season, 'Gymnase collision');
        $this->persistHomeFixtureAtVenue($club, $season, '22222222-2222-4222-8222-222222222222', '16:00', $venue->getId());
        $this->persistHomeFixtureAtVenue($club, $season, '33333333-3333-4333-8333-333333333333', '16:30', $venue->getId());
        $this->em->flush();
    }

    /**
     * Un coach à adresse, principal de deux équipes qui reçoivent le 04/10 à 16:00 et 16:30 : un
     * MATCH_MATCH dont il est le seul destinataire (un e-mail — sous le plafond de test par club).
     */
    private function soloCoachInConflict(Club $club, Season $season, string $email): Coach
    {
        $coach = $this->createCoach($club, $season, 'Solo');
        $this->managedCoach($coach)->setEmail($email);
        $teams = [$this->createTeam($club, $season, 'U15'), $this->createTeam($club, $season, 'SM2')];
        $this->scopeGucToClub($club->getId());
        foreach ($teams as $i => $team) {
            $this->em->persist((new TeamCoach)->setClubId($club->getId())->setSeasonId($season->getId())
                ->setTeamId($team->getId())->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN));
            $fixture = new Fixture;
            $fixture->setClubId($club->getId());
            $fixture->setSeasonId($season->getId());
            $fixture->setTeamId($team->getId());
            $fixture->setCompetitionId($this->friendlyCompetitionIdFor($team->getId(), $club->getId(), $season->getId()));
            $fixture->setMatchDate(new DateTimeImmutable('2026-10-04'));
            $fixture->setHomeAway(FixtureHomeAway::HOME);
            $fixture->setOpponentLabel('Adversaire');
            $fixture->setKickoffTime(DateTimeImmutable::createFromFormat('!H:i', 0 === $i ? '16:00' : '16:30') ?: null);
            $this->em->persist($fixture);
        }
        $this->em->flush();

        return $coach;
    }

    /** A standalone HOME fixture VISIBLE to the club but part of NO conflict (own venue, off-peak). */
    private function createLoneHomeFixture(Club $club, Season $season): string
    {
        $venue = $this->createVenue($club, $season, 'Gymnase à part ' . uniqid('', true));
        $id = $this->persistHomeFixtureAtVenue($club, $season, '44444444-4444-4444-8444-444444444444', '09:00', $venue->getId());
        $this->em->flush();

        return $id;
    }

    private function persistHomeFixtureAtVenue(Club $club, Season $season, string $teamId, string $kickoff, string $venueId): string
    {
        $this->scopeGucToClub($club->getId());
        $teamId = $this->clubTeamId($teamId, $club->getId(), $season->getId());
        $fixture = new Fixture;
        $fixture->setClubId($club->getId());
        $fixture->setSeasonId($season->getId());
        $fixture->setTeamId($teamId);
        $fixture->setCompetitionId($this->friendlyCompetitionIdFor($teamId, $club->getId(), $season->getId()));
        $fixture->setMatchDate(new DateTimeImmutable('2026-10-04'));
        $fixture->setHomeAway(FixtureHomeAway::HOME);
        $fixture->setOpponentLabel('Adversaire');
        $fixture->setVenueId($venueId);
        $fixture->setKickoffTime(DateTimeImmutable::createFromFormat('!H:i', $kickoff) ?: null);
        $this->em->persist($fixture);

        return $fixture->getId();
    }

    /** @return array<string, mixed> the first conflict of the caller's radar */
    private function firstConflict(User $user): array
    {
        $this->client->request('GET', '/api/fixtures/conflicts', [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);
        $conflicts = $this->responseData()['conflicts'];
        self::assertIsArray($conflicts);
        self::assertNotEmpty($conflicts, 'le radar du club devrait porter au moins un conflit');

        /** @var array<string, mixed> $first */
        $first = $conflicts[0];

        return $first;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function putConflictResolution(User $user, string $fingerprint, array $body): void
    {
        $this->client->request('PUT', $this->conflictResolutionUrl($fingerprint), [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function conflictResolutionUrl(string $fingerprint): string
    {
        return '/api/fixtures/conflicts/' . $fingerprint . '/resolution';
    }

    /**
     * @return array{HTTP_AUTHORIZATION: string}
     */
    private function authHeaders(User $user): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }

    /** @return array<string, mixed> */
    private function responseData(): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $data;
    }
}
