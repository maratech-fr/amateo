<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Constraint;
use App\Entity\Fixture;
use App\Entity\OpponentVenueLink;
use App\Entity\PublicHoliday;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueMatchWindow;
use App\Enum\CalendarEntryKind;
use App\Enum\CompetitionType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\FixtureHomeAway;
use App\Enum\FixtureStatus;
use App\Enum\OpponentVenueLinkSource;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Matches\FederalFollowUp;
use App\Service\Basketball\VenueLabelNormalizer;
use App\Service\Geo\IgnRoutingClient;
use App\Service\Geo\TravelTimeCache;
use App\Service\SeasonResolver;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesCompetitionsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StagesFixturesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Fixture CRUD surface (spec gestion-matchs palier A): friendly (no
 * competition), home placement (venue + kickoff), and DTO validation.
 */
#[Group('phase1')]
#[Group('integration')]
final class FixtureApiTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use StagesFixturesTrait;
    use TenantGucTrait;

    private const TEAM_ID = '11111111-1111-4111-8111-111111111111';

    private const VENUE_ID = '22222222-2222-4222-8222-222222222222';

    // ── Ouverture datée d'un gymnase ─────────────────────────────────────────────────────────
    private const string HOLIDAY_WEDNESDAY = '2026-11-11';

    private const string ORDINARY_WEDNESDAY = '2026-11-18';

    private const string ORDINARY_SATURDAY = '2026-11-21';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private User $user;

    /**
     * A2 : témoins de l'autre sens, un vrai changement de position ou de nature repasse par la garde.
     * Verts aujourd'hui (la garde tourne à chaque PUT) ; ils rougiraient si NEO coupait la garde trop large.
     *
     * @return array<string, array{0: array<string, string>}>
     */
    public static function placementChanges(): array
    {
        return [
            'heure' => [['kickoffTime' => '17:00']],
            'date' => [['matchDate' => '2026-11-14']],
        ];
    }

    /**
     * Lot 7, PR 4a : à la création, une compétition absente, nulle ou vide range le match dans « Amicaux », la
     * compétition d'office de la saison (créée à la demande si elle manque), servi de nature amicale ; deux amicaux
     * de la même équipe partagent la même « Amicaux » et un seul engagement.
     *
     * @param array<string, mixed> $competition
     */
    #[TestWith([[]], 'absente')]
    #[TestWith([['competitionId' => null]], 'nulle')]
    #[TestWith([['competitionId' => '']], 'vide')]
    public function testCreatesAFriendlyWithNoCompetition(array $competition): void
    {
        $data = $this->post([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-01',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Amical voisin',
        ] + $competition);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('UNPLACED', $data['status']);
        self::assertNull($data['kickoffTime'] ?? null);
        $amicaux = $this->em->getConnection()->fetchOne('SELECT id FROM competition WHERE season_id = ? AND default_friendly AND name = \'Amicaux\'', [$this->season->getId()]);
        self::assertIsString($amicaux, 'la saison a sa compétition d\'office « Amicaux »');
        self::assertSame($amicaux, $data['competitionId'] ?? null, 'le match est rangé dans « Amicaux »');
        self::assertSame('FRIENDLY', $data['competitionType'] ?? null, 'et servi de nature amicale');

        $second = $this->post(['teamId' => self::TEAM_ID, 'matchDate' => '2026-11-08', 'homeAway' => 'AWAY', 'opponentLabel' => 'Second amical'] + $competition);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($amicaux, $second['competitionId'] ?? null, 'le second amical rejoint la même « Amicaux »');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM engagement WHERE competition_id = ? AND team_id = ?', [$amicaux, self::TEAM_ID]), 'un seul engagement de l\'équipe dans « Amicaux »');
    }

    /**
     * Lot 7, PR 4a (C55) : en modification, une compétition absente ou nulle ne veut rien dire — un match de
     * championnat modifié sans renvoyer sa compétition reste dans son championnat, jamais rangé dans « Amicaux ».
     */
    #[TestWith([false], 'absente')]
    #[TestWith([true], 'nulle')]
    public function testAPutWithoutCompetitionLeavesAChampionshipMatchInItsChampionship(bool $sendsNull): void
    {
        $competitionId = $this->createCompetition();
        $created = $this->post(['teamId' => self::TEAM_ID, 'competitionId' => $competitionId, 'matchDate' => '2026-11-01', 'homeAway' => 'AWAY', 'opponentLabel' => 'Adversaire']);
        self::assertResponseStatusCodeSame(201);
        $body = ['teamId' => self::TEAM_ID, 'matchDate' => '2026-11-01', 'homeAway' => 'AWAY', 'opponentLabel' => 'Adversaire renommé'];
        if ($sendsNull) {
            $body['competitionId'] = null;
        }

        $this->putFixture((string) $created['id'], $body);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($competitionId, $this->responseData()['competitionId'] ?? null, 'le match reste dans son championnat');
        self::assertSame('CHAMPIONSHIP', $this->responseData()['competitionType'] ?? null);
        self::assertSame('Adversaire renommé', $this->responseData()['opponentLabel'] ?? null, 'témoin : la modification est passée');
    }

    public function testAManualCreationIsTreatedAndExposesTheReviewFields(): void
    {
        // PR-3a — a hand-entered rencontre is a manager gesture → REVIEWED, and
        // the resource serves reviewState/reviewedAt/pendingDeviations/ffbbRencontreId.
        $data = $this->post([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-01',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Amical voisin',
        ]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('REVIEWED', $data['reviewState']);
        self::assertNotNull($data['reviewedAt'] ?? null);
        self::assertSame([], $data['pendingDeviations']);
        self::assertNull($data['ffbbRencontreId'] ?? null);
    }

    public function testPuttingStatusPlacedTreatsTheFixtureAndCannotWriteReviewState(): void
    {
        $created = $this->post([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-08',
            'homeAway' => 'HOME',
            'opponentLabel' => 'À placer',
        ]);
        // A forged reviewState in the PUT body is ignored (FixtureInput has no such
        // field); the D6 rule alone drives it — placing treats the fixture.
        $this->persistVenue(); // un domicile se pose dans un gymnase du club
        $this->putFixture($created['id'], [
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-08',
            'homeAway' => 'HOME',
            'opponentLabel' => 'À placer',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => '16:30',
            'status' => 'PLACED',
            'reviewState' => 'NEW',
        ]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('REVIEWED', $this->responseData()['reviewState'], 'placing treats it (D6), the echoed reviewState is ignored');
    }

    public function testPlacesAHomeFixtureWithVenueAndKickoff(): void
    {
        $created = $this->post([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-08',
            'homeAway' => 'HOME',
            'opponentLabel' => 'À placer',
        ]);

        // PUT = full replace → resend the required identity fields plus the placement.
        $this->persistVenue(); // un domicile se pose dans un gymnase du club
        $this->client->request('PUT', '/api/fixtures/' . $created['id'], [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-08',
            'homeAway' => 'HOME',
            'opponentLabel' => 'À placer',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => '16:30',
            'status' => 'PLACED',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(200);
        $data = $this->responseData();
        self::assertSame('16:30', $data['kickoffTime']);
        self::assertSame('PLACED', $data['status']);
        self::assertSame(self::VENUE_ID, $data['venueId']);
    }

    public function testHandBackToSolverOnUntouchedPlacementEcho(): void
    {
        $placed = $this->createPlaced('2026-11-15');
        $this->putFixture($placed['id'], $placed + ['placementSource' => 'SOLVER']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('SOLVER', $this->responseData()['placementSource']);
    }

    public function testHandBackRejectedWhenPlacementChangesInTheSamePut(): void
    {
        $placed = $this->createPlaced('2026-11-22');
        $this->putFixture($placed['id'], ['kickoffTime' => '18:00', 'placementSource' => 'SOLVER'] + $placed);
        self::assertResponseStatusCodeSame(422);
    }

    public function testHandBackRejectedWhenTheMatchLeavesPlaced(): void
    {
        $placed = $this->createPlaced('2026-11-29');
        $this->putFixture($placed['id'], ['status' => 'UNPLACED', 'placementSource' => 'SOLVER'] + $placed);
        self::assertResponseStatusCodeSame(422);
    }

    public function testEchoPutWithoutSourceStampsManual(): void
    {
        $placed = $this->createPlaced('2026-12-06');
        $this->putFixture($placed['id'], $placed);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('MANUAL', $this->responseData()['placementSource']);
    }

    public function testUnplacingClearsThePlacementSource(): void
    {
        $placed = $this->createPlaced('2026-12-13');
        $this->putFixture($placed['id'], ['status' => 'UNPLACED', 'venueId' => '', 'kickoffTime' => ''] + $placed);
        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->responseData()['placementSource'] ?? null);
    }

    /**
     * PR4 « fermetures à la source » (décision fondateur 2026-10-22) — un match à domicile
     * PLACÉ sans gymnase est un état IMPOSSIBLE : vider `venueId` d'un domicile
     * PLACED/SUBMITTED/VALIDATED SANS le repasser « à placer » dans le MÊME geste est refusé
     * (422 nommé), zéro écriture. Le dé-placement légitime (statut UNPLACED + salle vidée
     * ensemble) reste vert : {@see self::testUnplacingClearsThePlacementSource} — son jumeau,
     * ici on prouve le trou qu'il laissait ouvert (statut INCHANGÉ).
     */
    public function testClearingVenueOfAPlacedHomeFixtureWithoutUnplacingIsRefused(): void
    {
        $placed = $this->createPlaced('2027-01-10'); // HOME + salle + statut PLACED
        // venueId vidé, mais le statut reste PLACED (le geste ne repasse PAS « à placer »).
        $this->putFixture($placed['id'], ['venueId' => ''] + $placed);
        self::assertResponseStatusCodeSame(422, (string) $this->client->getResponse()->getContent());

        // Zéro écriture : le match garde sa salle ET son statut.
        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        $reloaded = $this->em->getRepository(Fixture::class)->find($placed['id']);
        self::assertNotNull($reloaded);
        self::assertSame(self::VENUE_ID, $reloaded->getVenueId(), 'la salle n\'a pas été vidée');
        self::assertSame(FixtureStatus::PLACED, $this->stageOfFixture($reloaded, $this->em), 'le statut n\'a pas bougé');
    }

    public function testCreatingWithSolverSourceIsRejected(): void
    {
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-12-20',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Faux solveur',
            'placementSource' => 'SOLVER',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    /**
     * BCK-27 — un libellé d'adversaire plus long que la colonne (VARCHAR(180)) doit
     * être refusé en 422 PARLANT (violations non vides), jamais franchir jusqu'au 500
     * SQL. La borne DTO (Assert\Length) est la maison unique de ce refus.
     */
    public function testRejectsOverlongOpponentLabel(): void
    {
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-01',
            'homeAway' => 'HOME',
            'opponentLabel' => str_repeat('A', 181), // colonne opponent_label = VARCHAR(180)
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, (string) $this->client->getResponse()->getContent());
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertNotEmpty($data['violations'] ?? [], 'un 422 muet (violations vides) afficherait « An error occurred »');
    }

    public function testRejectsMalformedKickoffTime(): void
    {
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-01',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Bad time',
            'kickoffTime' => '25h',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testRejectsUnknownHomeAway(): void
    {
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-01',
            'homeAway' => 'NEUTRAL',
            'opponentLabel' => 'Bad side',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testRejectsNonUuidTeamId(): void
    {
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => 'not-a-uuid',
            'matchDate' => '2026-11-01',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Bad id',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testRejectsCompetitionOutsideScope(): void
    {
        // A well-formed but out-of-scope competition id (tenant/season filter hides
        // it → the processor cannot resolve it) must be rejected, not silently kept.
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'competitionId' => '33333333-3333-4333-8333-333333333333',
            'matchDate' => '2026-11-01',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Ghost competition',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testRefusesPlacementOnAVenueClosedByTheCalendarEvenForAFriendly(): void
    {
        // P4-300 D4 — une FERMETURE du calendrier (`venue_closed`) couvrant la date du match
        // refuse TOUTE pose, amical compris (aucune compétition ici). Le message nomme la
        // fermeture (« fermée … »), jamais un 422 muet.
        $this->persistVenue();
        $this->persistClosure('2026-11-01', '2026-11-30', 'Gymnase en travaux');
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-07',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Voisin',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => '16:30',
            'status' => 'PLACED',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('fermée', (string) $this->client->getResponse()->getContent());
    }

    public function testRefusesCompetitionPlacementWhenNoMatchWindowThatDay(): void
    {
        // D2 rule 2 — the club declares match access, but on Monday, while the match
        // is a Saturday (2026-11-07). A competition match then has no slot that day.
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->persistMatchWindow(1, '18:00', '22:00');
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'competitionId' => $competitionId,
            'matchDate' => '2026-11-07',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => '16:30',
            'status' => 'PLACED',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Gymnase Matéo n\'a pas d\'accès match le samedi 7 novembre. Choisissez un autre gymnase, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());
    }

    public function testRefusesCompetitionPlacementWhenKickoffOutsideMatchWindow(): void
    {
        // D2 rule 2 — a Saturday access window exists but the kickoff (20:00) sits
        // outside it. Exercised through the PUT (update) path.
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->persistMatchWindow(6, '14:00', '18:00');
        $created = $this->post([
            'teamId' => self::TEAM_ID,
            'competitionId' => $competitionId,
            'matchDate' => '2026-11-07',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire',
        ]);
        $this->putFixture($created['id'], [
            'teamId' => self::TEAM_ID,
            'competitionId' => $competitionId,
            'matchDate' => '2026-11-07',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => '20:00',
            'status' => 'PLACED',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Coup d\'envoi hors des accès match de Gymnase Matéo le samedi 7 novembre (14:00 – 18:00). Choisissez une heure dans ces plages, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());
    }

    public function testAnOpeningLetsACompetitionMatchLandOnThatDate(): void
    {
        // Promesse centrale : refus sans ouverture, pose acceptée avec. Ligne samedi = club adopté.
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->persistMatchWindow(6, '14:00', '18:00');
        $body = $this->competitionBody($competitionId, self::ORDINARY_WEDNESDAY, '19:00');

        $this->post($body);
        self::assertResponseStatusCodeSame(422);

        $this->persistOpening(self::ORDINARY_WEDNESDAY, '18:00', '22:00');
        $this->post($body);
        self::assertResponseStatusCodeSame(201);
    }

    public function testAnOpeningDoesNotOpenAnotherHourNorAnotherDate(): void
    {
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->persistMatchWindow(6, '14:00', '18:00');
        $this->persistOpening(self::ORDINARY_WEDNESDAY, '18:00', '22:00');

        $this->post($this->competitionBody($competitionId, self::ORDINARY_WEDNESDAY, '16:00'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Coup d\'envoi hors des accès match de Gymnase Matéo le mercredi 18 novembre (18:00 – 22:00). Choisissez une heure dans ces plages, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());

        $this->post($this->competitionBody($competitionId, '2026-11-25', '19:00'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Gymnase Matéo n\'a pas d\'accès match le mercredi 25 novembre. Choisissez un autre gymnase, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());
    }

    /** Le premier du mois s'écrit « 1er » dans les deux refus d'accès match, comme dans le PDF et l'e-mail. Le 01/12/2026 est un mardi. */
    public function testTheAccessRefusalsWriteTheFirstOfTheMonthAsPremier(): void
    {
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->persistMatchWindow(6, '14:00', '18:00');

        $this->post($this->competitionBody($competitionId, '2026-12-01', '19:00'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Gymnase Matéo n\'a pas d\'accès match le mardi 1er décembre. Choisissez un autre gymnase, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());

        $this->persistMatchWindow(2, '18:00', '22:00');
        $this->post($this->competitionBody($competitionId, '2026-12-01', '16:00'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Coup d\'envoi hors des accès match de Gymnase Matéo le mardi 1er décembre (18:00 – 22:00). Choisissez une heure dans ces plages, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());
    }

    public function testAnOpeningNeverLiftsACalendarClosure(): void
    {
        // Une fermeture du calendrier reste refusée malgré une ouverture, et son message reste le sien
        // (l'indisponibilité séparée a disparu : une fermeture est désormais le seul fait saisi).
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->persistOpening('2026-11-25', '18:00', '22:00');
        $this->persistClosure('2026-11-25', '2026-11-25', 'Fermeture mairie');
        $this->post($this->competitionBody($competitionId, '2026-11-25', '19:00'));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('fermée', (string) $this->client->getResponse()->getContent());
    }

    public function testAClubWithOnlyAnOpeningKeepsAnOrdinarySaturdayFree(): void
    {
        // D1bis/A3 : une ouverture ne fait pas basculer tout le club en « accès obligatoire ».
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->persistOpening(self::HOLIDAY_WEDNESDAY, '14:00', '20:00');

        $this->post($this->competitionBody($competitionId, self::ORDINARY_SATURDAY, '15:00'));
        self::assertResponseStatusCodeSame(201);
    }

    public function testAMatchDatedOutsideTheSeasonFindsItsOpening(): void
    {
        // A4 : rien n'interdit ce match sur `Fixture` : la ligne hors bornes doit lui donner une issue.
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->persistMatchWindow(6, '14:00', '18:00');
        $outside = $this->season->getEndDate()->modify('+10 days')->format('Y-m-d');
        $this->persistOpening($outside, '09:00', '22:00');

        $this->post($this->competitionBody($competitionId, $outside, '15:00'));
        self::assertResponseStatusCodeSame(201);
    }

    public function testTheHolidayLineAloneAllowsAPlacementOnAHoliday(): void
    {
        // D3 : la pose lit enfin le férié comme le radar et le moteur (422 sur le seul jour de semaine jusqu'ici).
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->seedHoliday(self::HOLIDAY_WEDNESDAY);
        $this->persistHolidayLine('14:00', '20:00');

        $this->post($this->competitionBody($competitionId, self::HOLIDAY_WEDNESDAY, '15:00'));
        self::assertResponseStatusCodeSame(201);
    }

    public function testTheWeekdayLineDoesNotAllowAPlacementOnAHoliday(): void
    {
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->seedHoliday(self::HOLIDAY_WEDNESDAY);
        $this->persistMatchWindow(3, '14:00', '20:00');

        $this->post($this->competitionBody($competitionId, self::HOLIDAY_WEDNESDAY, '15:00'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Gymnase Matéo n\'a pas d\'accès match le mercredi 11 novembre, jour férié. Choisissez un autre gymnase, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());
    }

    public function testAnOpeningAddsToTheHolidayLineAtPlacement(): void
    {
        // D2 : « Jours fériés 10:00-12:00 » + ouverture 14:00-20:00 → 11:00 ok, 15:00 ok, 13:00 refusé.
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->seedHoliday(self::HOLIDAY_WEDNESDAY);
        $this->persistHolidayLine('10:00', '12:00');
        $this->persistOpening(self::HOLIDAY_WEDNESDAY, '14:00', '20:00');

        $this->post($this->competitionBody($competitionId, self::HOLIDAY_WEDNESDAY, '11:00'));
        self::assertResponseStatusCodeSame(201);
        $this->post($this->competitionBody($competitionId, self::HOLIDAY_WEDNESDAY, '15:00'));
        self::assertResponseStatusCodeSame(201);
        $this->post($this->competitionBody($competitionId, self::HOLIDAY_WEDNESDAY, '13:00'));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Coup d\'envoi hors des accès match de Gymnase Matéo le mercredi 11 novembre (10:00 – 12:00, 14:00 – 20:00). Choisissez une heure dans ces plages, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());
    }

    public function testFollowUpGesturesOnAMatchOutOfAccessAreNotRefused(): void
    {
        // A2 : « Marquer saisi », « Corriger », « Verrouiller », « Rendre au système » sont des PUT d'écho :
        // ils ne posent rien et ne doivent plus buter sur la garde d'accès (cul-de-sac des 422 d'aujourd'hui).
        [$id, $body] = $this->placedOutOfAccess();
        $this->turnFederal((string) $body['competitionId']);

        foreach ([
            'Marquer saisi' => ['status' => 'SUBMITTED'],
            'Corriger' => ['status' => 'PLACED'],
            'Verrouiller' => [],
            'Rendre au système' => ['placementSource' => 'SOLVER'],
        ] as $gesture => $change) {
            $this->putFixture($id, $change + $body);
            self::assertResponseStatusCodeSame(200, $gesture . ' doit passer : ' . $this->client->getResponse()->getContent());
        }
    }

    public function testCorrectingAValidatedMatchOutOfAccessIsNotRefused(): void
    {
        // D3bis : un match VALIDATED à l'import garde toujours la sortie « Corriger ».
        [$id, $body] = $this->placedOutOfAccess();
        $this->turnFederal((string) $body['competitionId']);
        $fixture = $this->em->find(Fixture::class, $id);
        self::assertInstanceOf(Fixture::class, $fixture);
        $this->stageFixture($fixture, FixtureStatus::VALIDATED, new DateTimeImmutable, $this->em);
        $this->em->flush();

        $this->putFixture($id, $body);
        self::assertResponseStatusCodeSame(200);
    }

    /** @param array<string, string> $change */
    #[DataProvider('placementChanges')]
    public function testAChangedPlacementIsGuardedAgain(array $change): void
    {
        [$id, $body] = $this->placedOutOfAccess();

        $this->putFixture($id, $change + $body);
        self::assertResponseStatusCodeSame(422);
    }

    public function testMovingToAnotherVenueIsGuardedAgain(): void
    {
        [$id, $body] = $this->placedOutOfAccess();
        $other = $this->newVenue($this->club->getId(), $this->season->getId(), 'Gymnase Autre');
        $this->em->persist($other);
        $this->em->flush();

        $this->putFixture($id, ['venueId' => $other->getId()] + $body);
        self::assertResponseStatusCodeSame(422);
    }

    /**
     * Une coupe reste un vrai match pour le gymnase (lot 7, PR 4b) : sortie de la fenêtre de ligue et du système, elle
     * ne sort pas des accès match. Posée un samedi où le gymnase n'ouvre qu'un lundi, elle est refusée comme un
     * championnat, avec le même message. Angle voisin : {@see testChangingTheCompetitionIsGuardedAgain} (le refus
     * rejoué quand un match posé change vers une coupe) ; jumeau de bout en bout :
     * `features/placement-des-matchs.feature`, scénario de l'ouverture datée (la coupe du mercredi refusée sans
     * ouverture).
     */
    public function testACupPlacedOutOfMatchAccessIsRefusedLikeAnyCompetitionMatch(): void
    {
        $this->persistVenue();
        $cup = $this->competitionFor(self::TEAM_ID, 'Coupe du Rhône', CompetitionType::CUP);
        $this->persistMatchWindow(1, '18:00', '22:00');

        $this->post($this->competitionBody($cup->getId(), '2026-11-07', '16:30'));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Gymnase Matéo n\'a pas d\'accès match le samedi 7 novembre. Choisissez un autre gymnase, ou ouvrez-le ce jour-là depuis le panneau du match.', $this->firstViolation());
    }

    /**
     * La pose à la main d'une coupe hors de 08:00-21:00 n'est pas refusée (lot 7, PR 4b) : le radar la signale
     * (« coupe hors horaires », `ConflictRadarLeagueWindowTest`), le gestionnaire assume. Seuls les accès match du
     * gymnase refusent, ici ouverts jusqu'à 23:00.
     */
    public function testACupPlacedByHandAfterNinePmInsideMatchAccessIsAccepted(): void
    {
        $this->persistVenue();
        $cup = $this->competitionFor(self::TEAM_ID, 'Coupe du Rhône', CompetitionType::CUP);
        $this->persistMatchWindow(6, '18:00', '23:00');

        $created = $this->post($this->competitionBody($cup->getId(), '2026-11-07', '21:30'));

        self::assertResponseStatusCodeSame(201);
        self::assertSame('PLACED', $created['status'] ?? null);
    }

    public function testChangingTheCompetitionIsGuardedAgain(): void
    {
        [$id, $body] = $this->placedOutOfAccess();

        $coupe = $this->competitionFor(self::TEAM_ID, 'Coupe', CompetitionType::CUP);

        $this->putFixture($id, ['competitionId' => $coupe->getId()] + $body);
        self::assertResponseStatusCodeSame(422);
    }

    public function testComingBackHomeIsGuardedAgain(): void
    {
        [$id, $body] = $this->placedOutOfAccess();
        $fixture = $this->em->find(Fixture::class, $id);
        self::assertInstanceOf(Fixture::class, $fixture);
        $fixture->setHomeAway(FixtureHomeAway::AWAY);
        $this->em->flush();

        $this->putFixture($id, ['homeAway' => 'HOME'] + $body);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAnUnplacedMatchBecomingPlacedIsGuardedAgainWithoutAnyOtherChange(): void
    {
        // UNPLACED importé avec son gymnase et son heure : la pose ne change que le statut.
        [$id, $body] = $this->placedOutOfAccess();
        $fixture = $this->em->find(Fixture::class, $id);
        self::assertInstanceOf(Fixture::class, $fixture);
        $this->stageFixture($fixture, FixtureStatus::UNPLACED, new DateTimeImmutable, $this->em);
        $this->em->flush();

        $this->putFixture($id, $body);
        self::assertResponseStatusCodeSame(422);
    }

    public function testMarkingSubmittedInAClosedVenueStaysRefused(): void
    {
        // A2 : les étapes indisponibilité et fermeture restent à chaque PUT, seule l'étape accès s'allège.
        [$id, $body] = $this->placedOutOfAccess();
        $this->turnFederal((string) $body['competitionId']);
        $this->persistClosure('2026-11-07', '2026-11-07', 'Fermeture mairie');

        $this->putFixture($id, ['status' => 'SUBMITTED'] + $body);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('fermée', (string) $this->client->getResponse()->getContent());
    }

    public function testAllowsFriendlyPlacementOutsideMatchWindow(): void
    {
        // D2 rule 2 — a FRIENDLY (no competition) is free off any match slot: the
        // kickoff (20:00) is outside the only Saturday window, yet the placement holds.
        $this->persistVenue();
        $this->persistMatchWindow(6, '14:00', '18:00');
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'matchDate' => '2026-11-07',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Amical voisin',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => '20:00',
            'status' => 'PLACED',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
    }

    public function testAllowsCompetitionPlacementWhenClubDeclaresNoMatchWindow(): void
    {
        // D2 rule 2 — a club that has NOT adopted match windows has nothing to
        // enforce: a competition placement with no window at all is allowed.
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'teamId' => self::TEAM_ID,
            'competitionId' => $competitionId,
            'matchDate' => '2026-11-07',
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => '16:30',
            'status' => 'PLACED',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Le trajet d'une rencontre EXTÉRIEURE est DÉRIVÉ de la rencontre (champ additif
     * `awayTravel`), calculé EN BATCH par le provider de collection. Preuve de toute la PR :
     * deux rencontres du MÊME club adverse dans DEUX salles différentes portent DEUX trajets
     * différents. Repli « gymnase supposé » marqué ; domicile → null.
     */
    public function testAwayTravelIsDerivedFromEachFixtureVenue(): void
    {
        // Siège du club localisé (sans quoi aucun trajet ne se calcule).
        $this->scopeGucToClub($this->club->getId());
        $this->club->setLatitude(45.70)->setLongitude(4.90);
        $this->em->flush();

        // ADV1 : deux salles distinctes → deux liens → deux trajets (le cœur de la PR).
        $a = $this->seedAway('ARA0069AAA', 'ASVEL - 1', 'SALLE ALPHA');
        $b = $this->seedAway('ARA0069AAA', 'ASVEL - 2', 'SALLE BRAVO');
        $this->seedLink('ARA0069AAA', 'SALLE ALPHA', 'Gymnase Alpha', 45.80, 5.00);
        $this->seedLink('ARA0069AAA', 'SALLE BRAVO', 'Gymnase Bravo', 45.90, 5.10);
        $this->seedCache(45.80, 5.00, 25);
        $this->seedCache(45.90, 5.10, 40);

        // ADV2 : une salle appariée (deux rencontres) + une salle orpheline → repli « gymnase
        // le plus fréquent » (Gymnase Charlie), marqué approché.
        $this->seedAway('ARA0069BBB', 'BC - 1', 'SALLE CHARLIE');
        $this->seedAway('ARA0069BBB', 'BC - 2', 'SALLE CHARLIE');
        $orphan = $this->seedAway('ARA0069BBB', 'BC - 3', 'SALLE INCONNUE');
        $this->seedLink('ARA0069BBB', 'SALLE CHARLIE', 'Gymnase Charlie', 46.00, 5.20);
        $this->seedCache(46.00, 5.20, 55);

        // Un domicile → awayTravel null.
        $home = $this->seedHome('ARA0069AAA', 'ASVEL - 1');

        $this->client->request('GET', '/api/fixtures', [], [], $this->authHeaders());
        self::assertResponseStatusCodeSame(200);
        $byId = [];
        foreach ($this->responseData()['member'] ?? [] as $row) {
            $byId[$row['id']] = $row;
        }

        // Deux trajets DIFFÉRENTS pour deux salles du même adversaire.
        self::assertSame('linked', $byId[$a]['awayTravel']['basis']);
        self::assertSame(25, $byId[$a]['awayTravel']['oneWayMinutes']);
        self::assertSame('Gymnase Alpha', $byId[$a]['awayTravel']['venueLabel']);
        self::assertFalse($byId[$a]['awayTravel']['approximated']);
        self::assertSame(40, $byId[$b]['awayTravel']['oneWayMinutes'], 'la 2ᵉ salle porte SON propre trajet');

        // Repli « gymnase supposé » approché.
        self::assertSame('most_frequent', $byId[$orphan]['awayTravel']['basis']);
        self::assertSame('Gymnase Charlie', $byId[$orphan]['awayTravel']['venueLabel']);
        self::assertSame(55, $byId[$orphan]['awayTravel']['oneWayMinutes']);
        self::assertTrue($byId[$orphan]['awayTravel']['approximated']);

        // Domicile : aucun trajet adverse (champ omis à la sérialisation quand null).
        self::assertNull($byId[$home]['awayTravel'] ?? null);
    }

    /**
     * Abus (lot 7, PR 3b, ligne 10 du plan) : un match ne se pose jamais dans la compétition d'une autre équipe du
     * club — 422 au texte du plan (réécrit à la PR 4a : le recours est « Amicaux »), aucun match écrit ; témoin : la
     * même demande pour l'équipe engagée passe. Rejoué à la PR 4a : le refus vaut pour une compétition non amicale.
     */
    public function testAMatchIsRefusedInACompetitionWhereItsTeamIsNotEngaged(): void
    {
        $u13 = $this->persistTeam('U13 F');
        $u15 = $this->persistTeam('U15 M');
        $championnat = $this->competitionFor($u15, 'Championnat U15');
        $body = ['competitionId' => $championnat->getId(), 'matchDate' => '2026-11-01', 'homeAway' => 'AWAY', 'opponentLabel' => 'Adversaire'];

        $this->post(['teamId' => $u13] + $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('L\'équipe U13 F n\'est pas engagée dans « Championnat U15 ». Choisissez une de ses compétitions, ou « Amicaux ».', $this->firstViolation());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture WHERE team_id = ?', [$u13]), 'aucun match n\'est écrit');

        $this->post(['teamId' => $u15] + $body);
        self::assertResponseStatusCodeSame(201, 'témoin : l\'équipe engagée pose son match dans sa compétition');
    }

    /**
     * Abus (lot 7, PR 3b, ligne 10 du plan) : changer l'équipe d'un match en gardant sa compétition — qu'elle soit
     * renvoyée (l'écran la renvoie à chaque geste, C54) ou absente (elle reste alors celle du match, C55) — est
     * refusé 422, jamais un 500 de la clé vers l'engagement ; le match garde son équipe.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testChangingTheTeamWhileKeepingTheCompetitionIsRefused(bool $echoesTheCompetition): void
    {
        $u13 = $this->persistTeam('U13 F');
        $u15 = $this->persistTeam('U15 M');
        $championnat = $this->competitionFor($u15, 'Championnat U15');
        $body = ['competitionId' => $championnat->getId(), 'matchDate' => '2026-11-01', 'homeAway' => 'AWAY', 'opponentLabel' => 'Adversaire'];
        $created = $this->post(['teamId' => $u15] + $body);
        self::assertResponseStatusCodeSame(201);
        $id = (string) $created['id'];
        if (!$echoesTheCompetition) {
            unset($body['competitionId']);
        }

        $this->putFixture($id, ['teamId' => $u13] + $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('L\'équipe U13 F n\'est pas engagée dans « Championnat U15 ». Choisissez une de ses compétitions, ou « Amicaux ».', $this->firstViolation());
        self::assertSame($u15, $this->em->getConnection()->fetchOne('SELECT team_id FROM fixture WHERE id = ?', [$id]), 'le match garde son équipe');
    }

    /**
     * Abus (lot 7, PR 6b, ligne 33 du plan) : un match que la fédération ne suit pas — un amical posé à la main, rangé
     * dans « Amicaux » — s'arrête à « Placé » : « saisi » et « validé » sont refusés 422 au texte du plan, le match
     * reste servi « Placé » et non suivi. Témoin : le même geste sur un match d'un championnat FBI passe, servi suivi.
     */
    #[TestWith(['SUBMITTED'])]
    #[TestWith(['VALIDATED'])]
    public function testAMatchNotTrackedByTheFederationStopsAtPlaced(string $stage): void
    {
        $placed = $this->createPlaced('2026-12-13');
        $this->putFixture($placed['id'], ['status' => $stage] + $placed);

        self::assertResponseStatusCodeSame(422, \sprintf('« %s » sur un match non suivi', $stage));
        self::assertSame('Ce match n\'est pas suivi par la fédération : il s\'arrête à « Placé ».', $this->firstViolation());
        $this->client->request('GET', '/api/fixtures/' . $placed['id'], [], [], $this->authHeaders());
        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'PLACED', 'fbiTracked' => false], array_intersect_key($this->responseData(), ['status' => true, 'fbiTracked' => true]), 'le match reste « Placé », non suivi');

        $this->scopeGucToClub($this->club->getId());
        $championnat = $this->competitionFor(self::TEAM_ID, 'Championnat FBI');
        $away = ['teamId' => self::TEAM_ID, 'competitionId' => $championnat->getId(), 'matchDate' => '2026-12-12', 'homeAway' => 'AWAY', 'opponentLabel' => 'Adversaire', 'kickoffTime' => '15:00'];
        $created = $this->post($away);
        self::assertResponseStatusCodeSame(201);
        $this->turnFederal($championnat->getId());
        $this->client->request('GET', '/api/fixtures/' . $created['id'], [], [], $this->authHeaders());
        self::assertTrue($this->responseData()['fbiTracked'] ?? null, 'témoin : un match d\'une compétition FBI est servi suivi');
        $this->putFixture((string) $created['id'], ['status' => $stage] + $away);
        self::assertResponseStatusCodeSame(200, 'témoin : le même geste sur un match suivi passe : ' . $this->client->getResponse()->getContent());
        self::assertSame($stage, $this->responseData()['status'] ?? null);
    }

    /**
     * Lot 7, PR 6b : la porte elle-même n'écrit jamais « saisi » ni « validé » sur un match non suivi. Chaque appelant
     * garde en amont (le refus 422 ci-dessus, `FriendlyAutoValidator`, `LeagueValidationOutlook`) : seul ce test atteint
     * la porte. Sans elle, un écrivain qui oublierait sa garde poserait un suivi fantôme, servi dès que la compétition
     * deviendrait FBI. Témoin : la même écriture sur un match suivi pose sa ligne.
     */
    public function testTheDoorWritesNoEnteredStateOnAnUntrackedMatch(): void
    {
        $placed = $this->createPlaced('2026-12-13');
        $this->scopeGucToClub($this->club->getId());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $followUp = self::getContainer()->get(FederalFollowUp::class);
        $fixture = $em->find(Fixture::class, $placed['id']);
        self::assertInstanceOf(Fixture::class, $fixture);
        self::assertFalse($followUp->isTracked($fixture), 'témoin : l\'amical posé à la main n\'est pas suivi');

        $followUp->markSubmitted($fixture, new DateTimeImmutable);
        $followUp->markValidated($fixture, new DateTimeImmutable);
        $em->flush();

        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM fixture_federal_tracking WHERE fixture_id = ?', [$placed['id']]), 'aucune ligne de suivi écrite');
        self::assertSame(FixtureStatus::PLACED, $followUp->stageOf($fixture), 'il reste « Placé »');

        $championnat = $this->competitionFor(self::TEAM_ID, 'Championnat FBI');
        $tracked = $this->post(['teamId' => self::TEAM_ID, 'competitionId' => $championnat->getId(), 'matchDate' => '2026-12-12', 'homeAway' => 'AWAY', 'opponentLabel' => 'Adversaire', 'kickoffTime' => '15:00']);
        self::assertResponseStatusCodeSame(201);
        $this->turnFederal($championnat->getId());
        $this->scopeGucToClub($this->club->getId());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $followUp = self::getContainer()->get(FederalFollowUp::class);
        // La compétition en mémoire date d'avant la reprise par la fédération : relue en base.
        $em->clear();
        $trackedFixture = $em->find(Fixture::class, (string) $tracked['id']);
        self::assertInstanceOf(Fixture::class, $trackedFixture);
        $followUp->markValidated($trackedFixture, new DateTimeImmutable);
        $em->flush();
        self::assertSame(['VALIDATED'], $em->getConnection()->fetchFirstColumn('SELECT state FROM fixture_federal_tracking WHERE fixture_id = ?', [(string) $tracked['id']]), 'témoin : sur un match suivi, la porte écrit');
    }

    /**
     * Abus : un match d'une compétition FBI ne quitte jamais sa compétition pour une compétition hors FBI (créée par
     * `POST /api/competitions`, servie de source `MANUAL`), qu'il soit déjà saisi ou encore à saisir — 422 « Ce match
     * vient de FBI… », le match reste dans sa compétition et à son stade. Renvoyer sa propre compétition passe (la
     * garde compare la valeur). Avant la tranche A2, le match encore à saisir passait : il ne passe plus. Second angle
     * voulu (test d'abus) du plan de scénario de `features/un-match-federal-vient-de-fbi.feature` (« la compétition »),
     * qui le joue de bout en bout sur un match à placer.
     */
    public function testAFederalMatchNeverLeavesItsCompetitionEnteredOrNot(): void
    {
        $this->scopeGucToClub($this->club->getId());
        $championnat = $this->competitionFor(self::TEAM_ID, 'Championnat FBI');
        $away = ['teamId' => self::TEAM_ID, 'competitionId' => $championnat->getId(), 'matchDate' => '2026-12-12', 'homeAway' => 'AWAY', 'opponentLabel' => 'Adversaire', 'kickoffTime' => '15:00'];
        $second = ['matchDate' => '2026-12-19', 'opponentLabel' => 'Second adversaire'] + $away;
        $entered = (string) $this->post($away)['id'];
        self::assertResponseStatusCodeSame(201);
        $toEnter = (string) $this->post($second)['id'];
        self::assertResponseStatusCodeSame(201);
        $this->turnFederal($championnat->getId());
        $this->putFixture($entered, ['status' => 'SUBMITTED'] + $away);
        self::assertResponseStatusCodeSame(200, 'témoin : le match est saisi dans FBI');
        $this->putFixture($entered, ['status' => 'SUBMITTED'] + $away);
        self::assertResponseStatusCodeSame(200, 'renvoyer sa propre compétition n\'est jamais refusé');

        $this->client->request('POST', '/api/competitions', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode(['name' => 'Tournoi du club', 'competitionType' => 'CHAMPIONSHIP', 'teamId' => self::TEAM_ID], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $manual = $this->responseData();
        self::assertSame('MANUAL', $manual['source'] ?? null, 'une compétition créée à la main est servie hors FBI');

        foreach ([
            'saisi, compétition seule' => [$entered, ['competitionId' => (string) $manual['id']] + $away, 'SUBMITTED'],
            'saisi, avec son stade' => [$entered, ['status' => 'SUBMITTED', 'competitionId' => (string) $manual['id']] + $away, 'SUBMITTED'],
            'encore à saisir' => [$toEnter, ['competitionId' => (string) $manual['id']] + $second, 'UNPLACED'],
        ] as $case => [$id, $body, $stage]) {
            $this->putFixture($id, $body);
            self::assertResponseStatusCodeSame(422, $case . ' : ' . $this->client->getResponse()->getContent());
            self::assertSame('Ce match vient de FBI : son équipe, sa compétition, sa date, son adversaire et son côté ne se modifient pas ici.', $this->firstViolation(), $case);
            $this->client->request('GET', '/api/fixtures/' . $id, [], [], $this->authHeaders());
            self::assertSame(['competitionId' => $championnat->getId(), 'status' => $stage, 'fbiTracked' => true], array_intersect_key($this->responseData(), ['competitionId' => true, 'status' => true, 'fbiTracked' => true]), $case . ' : le match reste dans sa compétition, à son stade, suivi');
        }

        $this->client->request('GET', '/api/competitions', [], [], $this->authHeaders());
        self::assertResponseIsSuccessful();
        $list = $this->responseData();
        $sources = array_column(\is_array($list['member'] ?? null) ? $list['member'] : $list, 'source', 'id');
        self::assertSame('FBI', $sources[$championnat->getId()] ?? null, 'la liste des compétitions sert la source FBI');
        self::assertSame('MANUAL', $sources[(string) $manual['id']] ?? null, 'et la source MANUAL');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->user = $this->createClubUser();
    }

    /** Une équipe du club et de la saison du test, nommée : le texte du refus la nomme. */
    private function persistTeam(string $name, ?string $id = null): string
    {
        $this->scopeGucToClub($this->club->getId());
        $sport = $this->em->getRepository(Sport::class)->findOneBy(['isActive' => true]);
        if (null === $sport) {
            $uid = uniqid('', true);
            $sport = (new Sport)->setName('Basket ' . $uid)->setSlug('basket-' . $uid)->setIsActive(true);
            $this->em->persist($sport);
        }
        $category = (new SportCategory)->setClubId($this->club->getId())->setSportId($sport->getId())->setName($name . ' ' . uniqid('', true));
        $this->em->persist($category);
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSportCategoryId($category->getId())
            ->setPriorityTierId(3)->setName($name)->setIsActive(true);
        if (null !== $id) {
            $team->setId($id);
        }
        $this->em->persist($team);
        $this->em->flush();

        return $team->getId();
    }

    /**
     * Un match de compétition posé le samedi 7 nov. à 16:30 AVANT que le club n'adopte une ligne qui
     * ne le couvre pas : l'état réel d'un match importé validé, ou d'une fenêtre déplacée après la pose.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function placedOutOfAccess(): array
    {
        $this->persistVenue();
        $competitionId = $this->createCompetition();
        $body = $this->competitionBody($competitionId, '2026-11-07', '16:30');
        $created = $this->post($body);
        self::assertResponseStatusCodeSame(201);
        $this->persistMatchWindow(1, '18:00', '22:00');

        return [(string) $created['id'], $body];
    }

    /** @return array<string, mixed> */
    private function competitionBody(string $competitionId, string $date, string $kickoff): array
    {
        return [
            'teamId' => self::TEAM_ID,
            'competitionId' => $competitionId,
            'matchDate' => $date,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Adversaire',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => $kickoff,
            'status' => 'PLACED',
        ];
    }

    private function firstViolation(): string
    {
        $violations = $this->responseData()['violations'] ?? [];
        self::assertIsArray($violations);
        self::assertIsArray($violations[0] ?? null, 'le 422 porte une violation, jamais muet');

        return (string) $violations[0]['message'];
    }

    private function persistOpening(string $date, string $start, string $end): void
    {
        $window = new VenueMatchWindow;
        $window->setClubId($this->club->getId());
        $window->setSeasonId($this->season->getId());
        $window->setVenueId(self::VENUE_ID);
        $window->setOpeningDate(new DateTimeImmutable($date));
        $window->setStartTime(new DateTimeImmutable($start));
        $window->setEndTime(new DateTimeImmutable($end));
        $this->em->persist($window);
        $this->em->flush();
    }

    private function persistHolidayLine(string $start, string $end): void
    {
        $window = new VenueMatchWindow;
        $window->setClubId($this->club->getId());
        $window->setSeasonId($this->season->getId());
        $window->setVenueId(self::VENUE_ID);
        $window->setAppliesOnPublicHolidays(true);
        $window->setStartTime(new DateTimeImmutable($start));
        $window->setEndTime(new DateTimeImmutable($end));
        $this->em->persist($window);
        $this->em->flush();
    }

    private function seedHoliday(string $date): void
    {
        $repository = $this->em->getRepository(PublicHoliday::class);
        if (null !== $repository->findOneBy(['zone' => PublicHoliday::NATIONAL, 'date' => new DateTimeImmutable($date)])) {
            return;
        }
        $holiday = new PublicHoliday;
        $holiday->setZone(PublicHoliday::NATIONAL);
        $holiday->setDate(new DateTimeImmutable($date));
        $holiday->setLabel('11 novembre');
        $this->em->persist($holiday);
        $this->em->flush();
    }

    /** @return array<string, mixed> the full-replace body of a freshly PLACED fixture */
    private function createPlaced(string $date): array
    {
        $created = $this->post([
            'teamId' => self::TEAM_ID,
            'matchDate' => $date,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Boucle manuelle',
        ]);
        $this->persistVenue(); // un domicile se pose dans un gymnase du club
        $body = [
            'teamId' => self::TEAM_ID,
            'matchDate' => $date,
            'homeAway' => 'HOME',
            'opponentLabel' => 'Boucle manuelle',
            'venueId' => self::VENUE_ID,
            'kickoffTime' => '16:30',
            'status' => 'PLACED',
        ];
        $this->putFixture($created['id'], $body);
        self::assertResponseStatusCodeSame(200);

        return ['id' => $created['id']] + $body;
    }

    /** @param array<string, mixed> $body */
    private function putFixture(string $id, array $body): void
    {
        unset($body['id']);
        $this->client->request('PUT', '/api/fixtures/' . $id, [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function seedAway(string $code, string $opponentLabel, string $fbiVenueLabel): string
    {
        return $this->seedFixture($code, $opponentLabel, $fbiVenueLabel, FixtureHomeAway::AWAY);
    }

    private function seedHome(string $code, string $opponentLabel): string
    {
        return $this->seedFixture($code, $opponentLabel, null, FixtureHomeAway::HOME);
    }

    private function seedFixture(string $code, string $opponentLabel, ?string $fbiVenueLabel, FixtureHomeAway $homeAway): string
    {
        $this->scopeGucToClub($this->club->getId());
        $fixture = new Fixture;
        $fixture->setClubId($this->club->getId());
        $fixture->setSeasonId($this->season->getId());
        $fixture->setTeamId(self::TEAM_ID);
        $fixture->setCompetitionId($this->friendlyCompetitionIdFor(self::TEAM_ID, $this->club->getId(), $this->season->getId()));
        $fixture->setMatchDate(new DateTimeImmutable('+10 days'));
        $fixture->setHomeAway($homeAway);
        $fixture->setOpponentLabel($opponentLabel);
        $fixture->setOpponentOrganismeCode($code);
        $fixture->setFbiVenueLabel($fbiVenueLabel);
        $this->em->persist($fixture);
        $this->em->flush();

        return $fixture->getId();
    }

    private function seedLink(string $code, string $fbiLabel, string $venueLabel, float $lat, float $lon): void
    {
        $this->scopeGucToClub($this->club->getId());
        $normalizer = self::getContainer()->get(VenueLabelNormalizer::class);
        $link = (new OpponentVenueLink)
            ->setClubId($this->club->getId())
            ->setOpponentOrganismeCode($code)
            ->setFbiLabel($fbiLabel)
            ->setFbiLabelNorm($normalizer->normalize($fbiLabel))
            ->setVenueLabel($venueLabel)
            ->setLatitude($lat)
            ->setLongitude($lon)
            ->setSource(OpponentVenueLinkSource::AUTO);
        $this->em->persist($link);
        $this->em->flush();
    }

    private function seedCache(float $destLat, float $destLon, int $minutes): void
    {
        self::getContainer()->get(TravelTimeCache::class)->store($this->club->getId(), IgnRoutingClient::PROFILE_CAR, 45.70, 4.90, $destLat, $destLon, $minutes);
    }

    private function post(array $body): array
    {
        $this->client->request('POST', '/api/fixtures', [], [], $this->authHeaders() + ['CONTENT_TYPE' => 'application/json'], json_encode($body, \JSON_THROW_ON_ERROR));

        return $this->responseData();
    }

    private function createClubUser(): User
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Club fixture');
        $club->setSlug('club-fixture-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('ARA' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('fixture' . $uid . '@test.com');
        $user->setFirstName('Fix');
        $user->setLastName('Ture');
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

        $season = new Season;
        $season->setClubId($club->getId());
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $season->setName((string) $year);
        $season->setStartDate(new DateTimeImmutable($year . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        // Matches need a settled season plan (cockpit state 3); point the plan at a
        // version so this API test targets fixture behaviour, not the socle guard.
        $this->settleSeasonPlan($season);
        $this->club = $club;
        $this->season = $season;
        // Un match désigne une équipe du club (lot 7, PR 4a) : l'équipe du décor existe.
        $this->persistTeam('Équipe du décor', self::TEAM_ID);

        return $user;
    }

    private function persistVenue(): void
    {
        if (null !== $this->em->find(Venue::class, self::VENUE_ID)) {
            return;
        }
        $venue = new Venue;
        $venue->setId(self::VENUE_ID);
        $venue->setClubId($this->club->getId());
        $venue->setSeasonId($this->season->getId());
        $venue->setName('Gymnase Matéo');
        $venue->setSource('manual');
        $this->em->persist($venue);
        $this->em->flush();
    }

    private function persistMatchWindow(int $dayOfWeek, string $start, string $end): void
    {
        $window = new VenueMatchWindow;
        $window->setClubId($this->club->getId());
        $window->setSeasonId($this->season->getId());
        $window->setVenueId(self::VENUE_ID);
        $window->setDayOfWeek($dayOfWeek);
        $window->setStartTime(new DateTimeImmutable($start));
        $window->setEndTime(new DateTimeImmutable($end));
        $this->em->persist($window);
        $this->em->flush();
    }

    private function persistClosure(string $start, string $end, string $title): void
    {
        // P4-300 — une fermeture `venue_closed` portée par une entrée de calendrier (période),
        // comme en production : son id borne le repli legacy, le `config` porte les dates.
        $entry = new CalendarEntry;
        $entry->setClubId($this->club->getId());
        $entry->setSeasonId($this->season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setTitle('Fermeture gymnase');
        $entry->setStartDate(new DateTimeImmutable($start));
        $entry->setEndDate(new DateTimeImmutable($end));
        $this->em->persist($entry);
        $this->em->flush();

        $closure = new Constraint;
        $closure->setClubId($this->club->getId());
        $closure->setSeasonId($this->season->getId());
        $closure->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()));
        $closure->setFamily(ConstraintFamily::FACILITY);
        $closure->setScope(ConstraintScope::FACILITY);
        $closure->setScopeTargetId(self::VENUE_ID);
        $closure->setRuleType(RuleIntensity::HARD);
        $closure->setName($title);
        $closure->setCalendarEntryId($entry->getId());
        $closure->setConfig(['type' => 'venue_closed', 'startDate' => $start, 'endDate' => $end]);
        $this->em->persist($closure);
        $this->em->flush();
    }

    private function createCompetition(): string
    {
        // Un championnat créé par le club (source MANUAL) : ses matchs se créent à la main et passent les accès
        // match comme tout match de compétition. Un match FBI ne se crée plus par l'API : {@see self::turnFederal}.
        $this->scopeGucToClub($this->club->getId());
        $competition = $this->competitionFor(self::TEAM_ID, 'Championnat', CompetitionType::CHAMPIONSHIP);

        return $competition->getId();
    }

    /**
     * La fédération reprend la compétition après la création de ses matchs : le décor d'un match FBI, qui ne se crée
     * plus à la main (« Les matchs de cette compétition viennent de FBI »). Même geste que `fbiCompetitionFor`.
     */
    private function turnFederal(string $competitionId): void
    {
        $this->scopeGucToClub($this->club->getId());
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(1, $connection->executeStatement('UPDATE competition SET source = \'FBI\' WHERE id = ?', [$competitionId]), 'décor : la compétition devient FBI');
    }

    /**
     * @return array{HTTP_AUTHORIZATION: string}
     */
    private function authHeaders(): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user);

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
