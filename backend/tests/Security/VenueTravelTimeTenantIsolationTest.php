<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\User;
use App\Enum\SeasonStatus;
use App\Repository\VenueTravelTimeRepository;
use App\Service\SeasonResolver;
use App\Service\TenantConnectionContext;
use App\Tests\CreatesPeopleAndPlacesTrait;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * NR d'axe *tenant isolation*, test d'abus (lot 6, PR 7b, ligne 48 du plan) : le temps de trajet d'une saison relie
 * deux gymnases du MÊME club, et un autre club ne le lit, ne le modifie ni ne l'efface.
 *
 * Prouvé en SQL brut sur la connexion de l'application (`amateo_app`, sous RLS, aucune couche applicative) : les deux
 * clés étrangères COMPOSÉES `(venue_a_id, club_id)` et `(venue_b_id, club_id)` → `venue (id, club_id)` (règle de la
 * PR 3 du lot 6), et la RLS de `venue_travel_time`. Une clé simple laisserait passer un temps du club A pointant un
 * gymnase du club B : une vérification de clé étrangère ne voit pas la RLS. La porte de lecture du moteur et de l'API
 * (`VenueTravelTimeRepository::forSeason`) ne rend rien d'un autre club, même appelée avec ses identifiants. dama annule
 * chaque test (lignes et GUC). Seule exception, par la route : la saison (une saison archivée du même club), que la
 * base ne tient pas.
 *
 * Jumeaux cités : {@see RlsIsolationTest::testEveryClubIdTableIsUnderForcedRls} (RLS forcée sur toute table à
 * `club_id`), `Integration/ForeignKeyMatchesDeclarationTest` (la forme de chaque clé déclarée par `#[RefersTo]`),
 * `CrossStack/VenueTravelTimePayloadParityTest::testMatrixOfAnotherClubDoesNotLeak` (la demande au moteur). Remplace
 * les cas du lieu et du temps de trajet au club de l'ancien `PersonPlaceTenantIsolationTest` (devenu
 * {@see CoachIdentityTenantIsolationTest}).
 */
#[Group('phase1')]
#[Group('integration')]
final class VenueTravelTimeTenantIsolationTest extends WebTestCase
{
    use CreatesPeopleAndPlacesTrait;

    private KernelBrowser $client;

    private Connection $connection;

    private TenantConnectionContext $guc;

    private string $clubA;

    private string $clubB;

    private string $seasonA;

    private string $seasonB;

    /**
     * Un temps de trajet du club A ne désigne jamais un gymnase du club B, ni en première ni en seconde colonne : deux
     * gymnases du club A rangés de part et d'autre du gymnase étranger, le couple se range « plus petit identifiant
     * d'abord ». Témoin : un temps entre deux gymnases du club A passe.
     */
    public function testATravelTimeNeverLinksTheVenuesOfTwoClubs(): void
    {
        $venueB = $this->venue($this->clubB, $this->seasonB, '80000000-0000-4000-8000-' . $this->suffix());
        $lowA = $this->venue($this->clubA, $this->seasonA, '00000000-0000-4000-8000-' . $this->suffix());
        $highA = $this->venue($this->clubA, $this->seasonA, 'ffffffff-0000-4000-8000-' . $this->suffix());
        $this->guc->setClubId($this->clubA);

        self::assertSame('23503', $this->sqlStateOf(fn (): int => $this->insertTravelTime($this->clubA, $this->seasonA, $lowA, $venueB)), 'un temps du club A ne pointe jamais un gymnase du club B en seconde colonne (clé composée avec le club)');
        self::assertSame('23503', $this->sqlStateOf(fn (): int => $this->insertTravelTime($this->clubA, $this->seasonA, $venueB, $highA)), 'ni en première');
        self::assertNull($this->sqlStateOf(fn (): int => $this->insertTravelTime($this->clubA, $this->seasonA, $lowA, $highA)), 'témoin : un temps relie deux gymnases du club A');
    }

    /**
     * Le temps de trajet du club B est invisible au club A : ni en SQL brut sous RLS, ni par la porte de lecture des
     * temps d'une saison, même appelée avec le club et la saison du club B. Témoin : le club A lit le sien, par les deux.
     */
    public function testAClubNeverReadsTheTravelTimeOfAnotherClub(): void
    {
        [$travelA, $travelB] = $this->travelTimesOfBothClubs();
        $this->guc->setClubId($this->clubA);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM venue_travel_time WHERE id = ?', [$travelB]), 'le temps du club B est invisible au club A');
        self::assertSame([$travelA], $this->connection->fetchFirstColumn('SELECT id FROM venue_travel_time WHERE id IN (?, ?)', [$travelA, $travelB]), 'témoin : le club A lit son propre temps');
        $repository = self::getContainer()->get(VenueTravelTimeRepository::class);
        self::assertSame([], $repository->forSeason($this->clubB, $this->seasonB), 'la porte de lecture ne rend aucun temps d\'un autre club');
        self::assertCount(1, $repository->forSeason($this->clubA, $this->seasonA), 'témoin : elle rend celui du club du contexte');
    }

    /** Le club A ne modifie ni n'efface jamais le temps de trajet du club B : zéro ligne touchée, le temps du club B intact. */
    public function testAClubNeverModifiesOrErasesTheTravelTimeOfAnotherClub(): void
    {
        [$travelA, $travelB] = $this->travelTimesOfBothClubs();
        $this->guc->setClubId($this->clubA);

        self::assertSame(0, $this->connection->executeStatement('UPDATE venue_travel_time SET driving_minutes = 1 WHERE id = ?', [$travelB]), 'UPDATE d\'un temps d\'un autre club : zéro ligne');
        self::assertSame(0, $this->connection->executeStatement('DELETE FROM venue_travel_time WHERE id = ?', [$travelB]), 'DELETE d\'un temps d\'un autre club : zéro ligne');
        self::assertSame(1, $this->connection->executeStatement('UPDATE venue_travel_time SET driving_minutes = 13 WHERE id = ?', [$travelA]), 'témoin : le club A corrige son propre temps');

        $this->guc->setClubId($this->clubB);
        self::assertSame(12, (int) $this->connection->fetchOne('SELECT driving_minutes FROM venue_travel_time WHERE id = ?', [$travelB]), 'le temps du club B est intact');
    }

    /**
     * Lot 6, Restes A1 — un temps de trajet saisi dans la saison en cours ne relie jamais un gymnase d'une saison
     * archivée du même club : le gymnase est inconnu sous le filtre de saison → 422 nommé, rien d'écrit, dans un sens
     * comme dans l'autre. La base ne le tient pas (la clé composée porte le club, pas la saison) : seule la route le
     * tient. Témoin : les deux gymnases de la saison en cours se relient. Jumeau cité, la saison suivante, hors gate :
     * `Api/VenueTravelTimeApiTest::testVenuesOfTwoSeasonsAreRefused`.
     */
    public function testATravelTimeNeverLinksAVenueOfAnArchivedSeason(): void
    {
        [$clubId, $manager, $current, $archived] = $this->managerWithTwoSeasons();
        $here = $this->venue($clubId, $current, $this->uuid());
        $alsoHere = $this->venue($clubId, $current, $this->uuid());
        $past = $this->venue($clubId, $archived, $this->uuid());
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($manager);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json', 'HTTP_X-Season-Id' => $current];

        foreach ([[$here, $past], [$past, $here]] as [$venueA, $venueB]) {
            $this->client->request('POST', '/api/venue_travel_times', [], [], $headers, json_encode(['venueAId' => $venueA, 'venueBId' => $venueB, 'drivingMinutes' => 10], \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(422, 'un gymnase d\'une saison archivée est inconnu de la saison en cours');
            self::assertStringContainsString('Gymnase inconnu pour ce club.', (string) json_encode(json_decode((string) $this->client->getResponse()->getContent(), true), \JSON_UNESCAPED_UNICODE));
        }
        $this->guc->setClubId($clubId);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM venue_travel_time WHERE club_id = ?', [$clubId]), 'rien n\'est écrit');
        $this->guc->clear();

        $this->client->request('POST', '/api/venue_travel_times', [], [], $headers, json_encode(['venueAId' => $here, 'venueBId' => $alsoHere, 'drivingMinutes' => 10], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'témoin : deux gymnases de la saison en cours se relient');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->guc = self::getContainer()->get(TenantConnectionContext::class);

        $this->clubA = $this->insertClub('A');
        $this->clubB = $this->insertClub('B');
        $this->seasonA = $this->uuid();
        $this->seasonB = $this->uuid();
    }

    private function insertClub(string $tag): string
    {
        $id = $this->uuid();
        // `club` n'a pas de colonne club_id : hors RLS.
        $this->connection->executeStatement(
            'INSERT INTO club (id, version, created_at, updated_at, name, slug, timezone, locale, onboarding_completed, generation_count_season) VALUES (?, 1, now(), now(), ?, ?, \'Europe/Paris\', \'fr\', true, 0)',
            [$id, 'Trajets ' . $tag . ' ' . $id, 'trajets-' . $id],
        );

        return $id;
    }

    /**
     * Dans chaque club, deux gymnases de sa saison et le temps de trajet qui les relie (12 minutes en voiture, saisi à
     * la main), chacun posé sous le contexte de son club.
     *
     * @return array{0: string, 1: string} [temps du club A, temps du club B]
     */
    private function travelTimesOfBothClubs(): array
    {
        $travels = [];
        foreach ([[$this->clubA, $this->seasonA], [$this->clubB, $this->seasonB]] as [$clubId, $seasonId]) {
            $first = $this->venue($clubId, $seasonId, $this->uuid());
            $second = $this->venue($clubId, $seasonId, $this->uuid());
            $this->guc->setClubId($clubId);
            $id = $this->uuid();
            $this->insertTravelTime($clubId, $seasonId, $first, $second, $id);
            $travels[] = $id;
        }
        $this->guc->clear();

        return [$travels[0], $travels[1]];
    }

    /** Un gymnase de la saison à l'identifiant choisi (le rang du couple en dépend), posé sous le contexte de son club comme l'application le crée. */
    private function venue(string $clubId, string $seasonId, string $id): string
    {
        $this->guc->setClubId($clubId);
        $this->newVenue($clubId, $seasonId, 'Gymnase ' . substr($id, 0, 8), $id);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->guc->clear();

        return $id;
    }

    /** Un temps de trajet de la saison entre deux gymnases, couple rangé « plus petit identifiant de gymnase d'abord » comme en base. */
    private function insertTravelTime(string $clubId, string $seasonId, string $venueA, string $venueB, ?string $id = null): int
    {
        if (strcmp($venueA, $venueB) > 0) {
            [$venueA, $venueB] = [$venueB, $venueA];
        }

        return $this->connection->executeStatement(
            'INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, driving_source) VALUES (?, 1, now(), now(), ?, ?, ?, ?, 12, \'MANUAL\')',
            [$id ?? $this->uuid(), $clubId, $seasonId, $venueA, $venueB],
        );
    }

    /**
     * Un club complet comme l'application le connaît (code FFBB, accueil fini), son gestionnaire, sa saison en cours et
     * la saison d'avant, archivée.
     *
     * @return array{0: string, 1: User, 2: string, 3: string} [club, gestionnaire, saison en cours, saison archivée]
     */
    private function managerWithTwoSeasons(): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = uniqid('trajet', true);
        $club = new Club;
        $club->setName('Trajets ' . $uid);
        $club->setSlug('trajets-' . md5($uid));
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode(strtoupper(substr(md5($uid), 0, 3)) . strtoupper(substr(md5($uid), 3, 10)));
        $em->persist($club);
        $manager = new User;
        $manager->setEmail($uid . '@test.com');
        $manager->setFirstName('Trajet');
        $manager->setLastName('Gestionnaire');
        $manager->setPasswordHash('x');
        $em->persist($manager);
        $em->flush();

        $this->guc->setClubId($club->getId());
        $membership = new ClubUser;
        $membership->setClubId($club->getId());
        $membership->setUserId($manager->getId());
        $membership->setRole('admin');
        $membership->setIsActive(true);
        $em->persist($membership);
        $seasons = [];
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        foreach ([$year, $year - 1] as $startYear) {
            $season = new Season;
            $season->setClubId($club->getId());
            $season->setName((string) $startYear);
            $season->setStartDate(new DateTimeImmutable($startYear . '-08-01'));
            $season->setEndDate(new DateTimeImmutable(($startYear + 1) . '-07-15'));
            $season->setStatus(SeasonStatus::ACTIVE);
            $season->setTransitionData([]);
            $em->persist($season);
            $seasons[] = $season;
        }
        $em->flush();
        $this->guc->clear();

        return [$club->getId(), $manager, $seasons[0]->getId(), $seasons[1]->getId()];
    }

    /** SQLSTATE du refus d'une écriture jouée dans un point de sauvegarde annulé, ou null si elle passe. */
    private function sqlStateOf(callable $write): ?string
    {
        $this->connection->beginTransaction();
        try {
            $write();

            return null;
        } catch (DriverException $refusal) {
            return $refusal->getSQLState();
        } finally {
            $this->connection->rollBack();
        }
    }

    /** Douze chiffres hexadécimaux tirés au hasard : la fin d'un identifiant dont le début fixe le rang. */
    private function suffix(): string
    {
        return bin2hex(random_bytes(6));
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
