<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\SeasonStatus;
use App\Service\SeasonResolver;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * P2-53 RMM-8 (PR-1) — CRUD du barème de trajet entre deux gymnases : le couple est
 * NORMALISÉ (venueAId < venueBId), UNIQUE, une valeur saisie pose MANUAL, la lecture
 * est ouverte au Membre, et les refus de saisie sont NOMMÉS (422 gymnase
 * étranger/identique/hors bornes, doublon de paire). Lot 6, PR 7b : la valeur vit dans sa saison, entre deux
 * gymnases ; chaque saison ne sert que les siennes, et une saison archivée ne l'écrit pas.
 */
#[Group('integration')]
final class VenueTravelTimeApiTest extends WebTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    public function testCreatesNormalizesTheCoupleAndPosesManualSource(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $a = $this->createVenue($club, $season, 'Coubertin');
        $b = $this->createVenue($club, $season, 'Debarros');
        // On envoie le couple À L'ENVERS (le plus grand id en A) : le processor doit normaliser.
        [$hi, $lo] = strcasecmp($a->getId(), $b->getId()) > 0 ? [$a->getId(), $b->getId()] : [$b->getId(), $a->getId()];

        $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueAId' => $hi, 'venueBId' => $lo, 'drivingMinutes' => 15,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $data = $this->responseData();

        self::assertSame($lo, $data['venueAId'], 'venueAId < venueBId (normalisé)');
        self::assertSame($hi, $data['venueBId']);
        self::assertSame(15, $data['drivingMinutes']);
        self::assertSame('MANUAL', $data['drivingSource'], 'une valeur saisie ICI pose MANUAL');
        self::assertNull($data['walkingMinutes'], 'le mode non saisi reste null');
        self::assertNull($data['walkingSource']);
    }

    public function testDuplicateCoupleIsRefused(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $a = $this->createVenue($club, $season, 'Coubertin');
        $b = $this->createVenue($club, $season, 'Debarros');
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/venue_travel_times', [], [], $headers, json_encode(['venueAId' => $a->getId(), 'venueBId' => $b->getId(), 'drivingMinutes' => 12], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        // Même couple dans l'AUTRE sens → 422 (le doublon normalisé).
        $this->client->request('POST', '/api/venue_travel_times', [], [], $headers, json_encode(['venueAId' => $b->getId(), 'venueBId' => $a->getId(), 'drivingMinutes' => 20], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testIdenticalVenuesAreRefused(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $a = $this->createVenue($club, $season, 'Coubertin');

        $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueAId' => $a->getId(), 'venueBId' => $a->getId(), 'drivingMinutes' => 10,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
    }

    public function testForeignVenueIsRefused(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $a = $this->createVenue($club, $season, 'Coubertin');
        [$clubB, , $seasonB] = $this->createClubUser('b');
        $foreign = $this->createVenue($clubB, $seasonB, 'Étranger');

        $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueAId' => $a->getId(), 'venueBId' => $foreign->getId(), 'drivingMinutes' => 10,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'un gymnase d\'un autre club est invisible → 422');
    }

    /**
     * Lot 6, PR 7b : un temps de trajet relie deux gymnases de la MÊME saison ; un couple dont l'un est le gymnase d'une
     * autre saison du club est refusé (422), quelle que soit la saison demandée, et rien n'est écrit.
     */
    public function testVenuesOfTwoSeasonsAreRefused(): void
    {
        [$club, $user, $current] = $this->createClubUser('a');
        $next = $this->addSeason($club, 1);
        $a = $this->createVenue($club, $current, 'Coubertin');
        $nextB = $this->createVenue($club, $next, 'Debarros');

        foreach ([$current, $next] as $season) {
            $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json', 'HTTP_X-Season-Id' => $season->getId()], json_encode([
                'venueAId' => $a->getId(), 'venueBId' => $nextB->getId(), 'drivingMinutes' => 10,
            ], \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(422, \sprintf('deux gymnases de deux saisons ne se relient pas (saison demandée : %s)', $season->getName()));
        }
        $this->scopeGucToClub($club->getId());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM venue_travel_time WHERE club_id = ?', [$club->getId()]), 'rien n\'est écrit');
    }

    public function testOutOfBoundsMinutesAreRefused(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $a = $this->createVenue($club, $season, 'Coubertin');
        $b = $this->createVenue($club, $season, 'Debarros');
        $headers = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/venue_travel_times', [], [], $headers, json_encode(['venueAId' => $a->getId(), 'venueBId' => $b->getId(), 'drivingMinutes' => 0], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, '0 minute est hors bornes (1..240)');

        $this->client->request('POST', '/api/venue_travel_times', [], [], $headers, json_encode(['venueAId' => $a->getId(), 'venueBId' => $b->getId(), 'walkingMinutes' => 999], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, '999 minutes est hors bornes (1..240)');
    }

    public function testReadIsOpenToANonManagementMember(): void
    {
        [$club, $user, $season] = $this->createClubUser('a');
        $a = $this->createVenue($club, $season, 'Coubertin');
        $b = $this->createVenue($club, $season, 'Debarros');
        $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode([
            'venueAId' => $a->getId(), 'venueBId' => $b->getId(), 'drivingMinutes' => 15,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        $member = $this->createMember($club, 'member');
        $this->client->request('GET', '/api/venue_travel_times', [], [], $this->authHeaders($member));
        self::assertResponseIsSuccessful();
        $rows = $this->responseData()['member'] ?? [];
        self::assertCount(1, $rows, 'la lecture reste ouverte au Membre non-management');
    }

    /**
     * Lot 6, PR 7b : un temps de trajet vit dans sa saison, entre deux gymnases de cette saison ; chaque saison ne sert
     * que les siens. Nord–Sud saisi à 15 minutes dans la saison en cours n'est pas servi dans la saison suivante ; saisi
     * à 20 là, il y est une ligne à lui, et la saison en cours garde 15.
     */
    public function testEachSeasonServesOnlyItsOwnTravelTimes(): void
    {
        [$club, $user, $current] = $this->createClubUser('a');
        $next = $this->addSeason($club, 1);
        $nord = $this->createVenue($club, $current, 'Nord');
        $sud = $this->createVenue($club, $current, 'Sud');
        $nextNord = $this->createVenue($club, $next, 'Nord');
        $nextSud = $this->createVenue($club, $next, 'Sud');
        $json = ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + $json + ['HTTP_X-Season-Id' => $current->getId()], json_encode(['venueAId' => $nord->getId(), 'venueBId' => $sud->getId(), 'drivingMinutes' => 15], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $created = $this->responseData();
        self::assertSame([], $this->servedIn($user, $next), 'la saison suivante ne sert pas le temps de la saison en cours');

        $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + $json + ['HTTP_X-Season-Id' => $next->getId()], json_encode(['venueAId' => $nextNord->getId(), 'venueBId' => $nextSud->getId(), 'drivingMinutes' => 20], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'la saison suivante saisit son propre Nord–Sud');
        $nextRows = $this->servedIn($user, $next);
        self::assertCount(1, $nextRows);
        self::assertNotSame($created['id'] ?? null, $nextRows[0]['id'] ?? null, 'une ligne à elle');
        self::assertSame(20, $nextRows[0]['drivingMinutes'] ?? null);
        $currentRows = $this->servedIn($user, $current);
        self::assertCount(1, $currentRows);
        self::assertSame([$created['id'] ?? null, 15], [$currentRows[0]['id'] ?? null, $currentRows[0]['drivingMinutes'] ?? null], 'la saison en cours garde sa ligne, à 15 minutes');
    }

    /**
     * Lot 3, PR 5 (abus) : un temps de trajet ne s'écrit jamais depuis une saison archivée, ni en création ni en
     * correction. Lot 6, PR 7b : le temps corrigé est celui de la saison archivée elle-même (posé par pointage : sa
     * création y est refusée). Témoin : la même création depuis la saison en cours passe.
     */
    public function testATravelTimeIsNeverWrittenFromAnArchivedSeason(): void
    {
        [$club, $user, $current] = $this->createClubUser('a');
        $past = $this->addSeason($club, -1);
        $a = $this->createVenue($club, $current, 'Coubertin');
        $b = $this->createVenue($club, $current, 'Debarros');
        $pastA = $this->createVenue($club, $past, 'Coubertin');
        $pastB = $this->createVenue($club, $past, 'Debarros');
        $json = ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + $json + ['HTTP_X-Season-Id' => $past->getId()], json_encode(['venueAId' => $pastA->getId(), 'venueBId' => $pastB->getId(), 'drivingMinutes' => 10], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(409, 'créer un temps de trajet depuis une saison archivée est refusé');

        $this->client->request('POST', '/api/venue_travel_times', [], [], $this->authHeaders($user) + $json + ['HTTP_X-Season-Id' => $current->getId()], json_encode(['venueAId' => $a->getId(), 'venueBId' => $b->getId(), 'drivingMinutes' => 12], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, 'témoin : la même création depuis la saison en cours passe');

        $this->scopeGucToClub($club->getId());
        $pastId = $this->uuid();
        [$lo, $hi] = strcmp($pastA->getId(), $pastB->getId()) > 0 ? [$pastB->getId(), $pastA->getId()] : [$pastA->getId(), $pastB->getId()];
        $this->em->getConnection()->executeStatement(
            'INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, driving_source) VALUES (?, 1, now(), now(), ?, ?, ?, ?, 12, \'MANUAL\')',
            [$pastId, $club->getId(), $past->getId(), $lo, $hi],
        );
        $this->client->request('PUT', '/api/venue_travel_times/' . $pastId, [], [], $this->authHeaders($user) + $json + ['HTTP_X-Season-Id' => $past->getId()], json_encode(['venueAId' => $lo, 'venueBId' => $hi, 'drivingMinutes' => 40], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(409, 'corriger un temps de trajet depuis une saison archivée est refusé');

        $this->client->request('GET', '/api/venue_travel_times/' . $pastId, [], [], $this->authHeaders($user) + ['HTTP_X-Season-Id' => $past->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame(12, $this->responseData()['drivingMinutes'] ?? null, 'la valeur n\'a pas bougé');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** Une saison de plus du club, décalée de `$offset` ans de la saison en cours (−1 : archivée, +1 : la suivante). */
    private function addSeason(Club $club, int $offset): Season
    {
        $this->scopeGucToClub($club->getId());
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today')) + $offset;
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName((string) $year);
        $season->setStartDate(new DateTimeImmutable($year . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'));
        $season->setStatus($offset > 0 ? SeasonStatus::DRAFT : SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();

        return $season;
    }

    /**
     * Les temps de trajet que la fenêtre des trajets lit dans une saison (`X-Season-Id`).
     *
     * @return list<array<string, mixed>>
     */
    private function servedIn(User $user, Season $season): array
    {
        $this->client->request('GET', '/api/venue_travel_times', [], [], $this->authHeaders($user) + ['HTTP_X-Season-Id' => $season->getId()]);
        self::assertResponseIsSuccessful();
        $rows = $this->responseData()['member'] ?? [];
        self::assertIsArray($rows);

        return array_values(array_filter($rows, 'is_array'));
    }

    private function createVenue(Club $club, Season $season, string $name): Venue
    {
        $this->scopeGucToClub($club->getId());
        $venue = $this->newVenue($club->getId(), $season->getId(), $name);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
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
        $club->setName('Club trajet ' . $suffix);
        $club->setSlug('club-trajet-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode(strtoupper(substr(md5($uid), 0, 3)) . strtoupper(substr(md5($uid), 3, 10)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('trajet' . $uid . '@test.com');
        $user->setFirstName('Trajet');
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

        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName((string) SeasonResolver::seasonYear(new DateTimeImmutable('today')));
        $season->setStartDate(new DateTimeImmutable(SeasonResolver::seasonYear(new DateTimeImmutable('today')) . '-08-01'));
        $season->setEndDate(new DateTimeImmutable((SeasonResolver::seasonYear(new DateTimeImmutable('today')) + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();

        return [$club, $user, $season];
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
