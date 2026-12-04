<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueTravelTime;
use App\Enum\SeasonStatus;
use App\Enum\VenueTravelTimeSource;
use App\Repository\VenueTravelTimeRepository;
use App\Service\SeasonResolver;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Dissocier un gymnase de sa salle FFBB (`externalRef: ""`) le ramène à l'état d'un gymnase qu'on vient
 * de créer : seul le nom reste, numéro fédéral, adresse et GPS sont effacés. Une valeur fournie dans
 * le même PUT l'emporte, ce qui permet au toast « Annuler » d'une association de rendre la position
 * d'avant. Un PUT qui ne mentionne pas `externalRef` ne touche à rien.
 *
 * Décision fondateur : Dissocier efface aussi les temps de trajet du gymnase, saisies à la main
 * comprises, et ceux des autres couples restent. « Annuler » ou une nouvelle adresse les recalculent,
 * même si le gymnase portait les seules lignes du club ; un club sans matrice reste sans matrice.
 *
 * Le geste d'écran est prouvé par `frontend/src/features/wizard/steps/VenuesStep.ffbbAssociation.test.tsx`.
 */
#[Group('integration')]
final class VenueDetachFfbbApiTest extends WebTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private const array ANCHOR = ['externalRef' => '166900042', 'address' => '10 rue du Stade', 'latitude' => '45.7000000', 'longitude' => '4.8000000'];

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /**
     * Lot 6, PR 7b (ligne 46 du plan) : dissocier vide la ligne du gymnase, sans rien créer — le club garde un seul
     * gymnase, à son identifiant.
     */
    public function testEmptyExternalRefLeavesOnlyTheName(): void
    {
        [$user, $club] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);

        $this->put($user, $venueId, ['name' => 'Gymnase G', 'externalRef' => '']);

        $venue = $this->reload($club, $venueId);
        self::assertSame('Gymnase G', $venue->getName());
        self::assertNull($venue->getExternalRef());
        self::assertNull($this->managedVenue($venue)->getAddress());
        self::assertNull($this->managedVenue($venue)->getLatitude());
        self::assertNull($this->managedVenue($venue)->getLongitude());
        self::assertSame([$venueId], array_map(strval(...), $this->em->getConnection()->fetchFirstColumn('SELECT id FROM venue WHERE club_id = ?', [$club->getId()])), 'dissocier ne crée aucun gymnase : le club garde le sien, à son identifiant');
    }

    public function testValuesProvidedInTheSamePutWinOverTheClearing(): void
    {
        [$user, $club] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);

        $this->put($user, $venueId, ['name' => 'Gymnase G', 'externalRef' => '', 'address' => '2 rue Basse', 'latitude' => '45.1000000', 'longitude' => '4.1000000']);

        $venue = $this->reload($club, $venueId);
        self::assertNull($venue->getExternalRef());
        self::assertSame('2 rue Basse', $this->managedVenue($venue)->getAddress());
        self::assertSame('45.1000000', $this->managedVenue($venue)->getLatitude());
        self::assertSame('4.1000000', $this->managedVenue($venue)->getLongitude());
    }

    public function testUndoRestoresTheAnchorAfterADetach(): void
    {
        [$user, $club] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);

        $this->put($user, $venueId, ['name' => 'Gymnase G', 'externalRef' => '']);
        $this->put($user, $venueId, ['name' => 'Gymnase G'] + self::ANCHOR);

        $venue = $this->reload($club, $venueId);
        self::assertSame(self::ANCHOR['externalRef'], $venue->getExternalRef());
        self::assertSame(self::ANCHOR['address'], $this->managedVenue($venue)->getAddress());
        self::assertSame(self::ANCHOR['latitude'], $this->managedVenue($venue)->getLatitude());
        self::assertSame(self::ANCHOR['longitude'], $this->managedVenue($venue)->getLongitude());
    }

    public function testPutWithoutExternalRefKeepsTheAnchor(): void
    {
        [$user, $club] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);

        $this->put($user, $venueId, ['name' => 'Gymnase renommé']);

        $venue = $this->reload($club, $venueId);
        self::assertSame('Gymnase renommé', $venue->getName());
        self::assertSame(self::ANCHOR['externalRef'], $venue->getExternalRef());
        self::assertSame(self::ANCHOR['address'], $this->managedVenue($venue)->getAddress());
        self::assertSame(self::ANCHOR['latitude'], $this->managedVenue($venue)->getLatitude());
        self::assertSame(self::ANCHOR['longitude'], $this->managedVenue($venue)->getLongitude());
    }

    public function testDetachErasesOnlyTheTravelTimesOfThatVenueWithoutRecomputing(): void
    {
        [$user, $club, $season] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);
        $other = 'bbbbbbbb-0000-4000-8000-000000000001';
        $third = 'bbbbbbbb-0000-4000-8000-000000000002';
        $this->matrixRow($club, $season, $venueId, $other, VenueTravelTimeSource::AUTO);
        $this->matrixRow($club, $season, $venueId, $third, VenueTravelTimeSource::MANUAL);
        $this->matrixRow($club, $season, $other, $third, VenueTravelTimeSource::AUTO);
        $this->resetTransport();

        $this->put($user, $venueId, ['name' => 'Gymnase G', 'externalRef' => '']);

        self::assertCount(0, $this->dispatched(), 'rien à calculer vers une position vide');
        $this->scopeGucToClub($club->getId());
        $this->em->clear();
        self::assertSame([], $this->timesOf($venueId), 'plus aucun temps pour ce gymnase, saisie manuelle comprise');
        self::assertCount(1, $this->timesOf($other), 'le couple des deux autres gymnases garde son temps');
    }

    /**
     * Dissocier en fournissant une position dans le même PUT (le toast « Annuler » d'une association) garde les temps
     * de trajet du gymnase dans sa saison, minutes et origine comprises, saisie à la main comprise. Jumeau : {@see testDetachErasesOnlyTheTravelTimesOfThatVenueWithoutRecomputing}
     * (sans position, les temps ne suivent pas).
     */
    public function testDetachWithAPositionInTheSamePutKeepsTheTravelTimesOfThatVenue(): void
    {
        [$user, $club, $season] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);
        $other = 'bbbbbbbb-0000-4000-8000-000000000006';
        $this->matrixRow($club, $season, $venueId, $other, VenueTravelTimeSource::MANUAL);

        $this->put($user, $venueId, ['name' => 'Gymnase G', 'externalRef' => '', 'address' => '2 rue Basse', 'latitude' => '45.1000000', 'longitude' => '4.1000000']);

        $this->scopeGucToClub($club->getId());
        $this->em->clear();
        $times = $this->timesOf($venueId);
        self::assertCount(1, $times, 'le temps du gymnase reste');
        self::assertSame(
            [12, VenueTravelTimeSource::MANUAL, 40, VenueTravelTimeSource::MANUAL],
            [$times[0]->getDrivingMinutes(), $times[0]->getDrivingSource(), $times[0]->getWalkingMinutes(), $times[0]->getWalkingSource()],
            'minutes et origine intactes, la saisie à la main comprise',
        );
    }

    public function testRenamingKeepsTheTravelTimes(): void
    {
        [$user, $club, $season] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);
        $this->matrixRow($club, $season, $venueId, 'bbbbbbbb-0000-4000-8000-000000000003', VenueTravelTimeSource::AUTO);

        $this->put($user, $venueId, ['name' => 'Gymnase renommé']);

        $this->scopeGucToClub($club->getId());
        $this->em->clear();
        self::assertCount(1, $this->timesOf($venueId));
    }

    public function testUndoRecomputesEvenWhenTheVenueHeldTheOnlyMatrixRows(): void
    {
        [$user, $club, $season] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);
        $this->matrixRow($club, $season, $venueId, 'bbbbbbbb-0000-4000-8000-000000000004', VenueTravelTimeSource::AUTO);

        $this->put($user, $venueId, ['name' => 'Gymnase G', 'externalRef' => '']);
        $this->resetTransport();
        $this->put($user, $venueId, ['name' => 'Gymnase G'] + self::ANCHOR);

        self::assertCount(1, $this->dispatched(), 'Annuler recalcule les temps effacés');
    }

    public function testNewAddressAfterADetachRecomputes(): void
    {
        [$user, $club, $season] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);
        $this->matrixRow($club, $season, $venueId, 'bbbbbbbb-0000-4000-8000-000000000005', VenueTravelTimeSource::AUTO);

        $this->put($user, $venueId, ['name' => 'Gymnase G', 'externalRef' => '']);
        $this->resetTransport();
        $this->put($user, $venueId, ['name' => 'Gymnase G', 'address' => '2 rue Basse', 'latitude' => '45.1000000', 'longitude' => '4.1000000']);

        self::assertCount(1, $this->dispatched(), 'une nouvelle adresse recalcule les temps effacés');
    }

    public function testClubWithoutMatrixStaysWithoutMatrixAfterDetachAndUndo(): void
    {
        [$user] = $this->seed();
        $venueId = $this->createAnchoredVenue($user);

        $this->put($user, $venueId, ['name' => 'Gymnase G', 'externalRef' => '']);
        $this->resetTransport();
        $this->put($user, $venueId, ['name' => 'Gymnase G'] + self::ANCHOR);

        self::assertCount(0, $this->dispatched(), 'jamais de matrice née d\'un Annuler');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function createAnchoredVenue(User $user): string
    {
        $this->client->request('POST', '/api/venues', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode(['name' => 'Gymnase G', 'source' => 'manual'] + self::ANCHOR, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        /** @var array{id: string} $body */
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $body['id'];
    }

    /**
     * @param array<string, string> $payload
     */
    private function put(User $user, string $venueId, array $payload): void
    {
        $this->client->request('PUT', '/api/venues/' . $venueId, [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode(['source' => 'manual'] + $payload, \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    private function reload(Club $club, string $venueId): Venue
    {
        $this->scopeGucToClub($club->getId());
        $this->em->clear();
        $venue = $this->em->getRepository(Venue::class)->find($venueId);
        self::assertInstanceOf(Venue::class, $venue);

        return $venue;
    }

    private function matrixRow(Club $club, Season $season, string $venueA, string $venueB, VenueTravelTimeSource $source): void
    {
        $this->scopeGucToClub($club->getId());
        $row = VenueTravelTime::between($club->getId(), $season->getId(), $this->venueIdOf($club, $season, $venueA), $this->venueIdOf($club, $season, $venueB));
        $row->setDrivingMinutes(12)->setDrivingSource($source)->setWalkingMinutes(40)->setWalkingSource($source);
        $this->em->persist($row);
        $this->em->flush();
    }

    /** Le gymnase de la saison à cet identifiant, créé s'il n'existe pas encore. */
    private function venueIdOf(Club $club, Season $season, string $venueId): string
    {
        $venue = $this->em->find(Venue::class, $venueId);
        if (!$venue instanceof Venue) {
            $venue = new Venue()->setId($venueId)->setClubId($club->getId())->setSeasonId($season->getId())->setName('Gymnase ' . substr($venueId, 0, 8))->setSource('manual');
            $this->em->persist($venue);
            $this->em->flush();
        }

        return $venue->getId();
    }

    /**
     * Les temps que la saison du gymnase lui sert et qui portent encore un temps : effacer peut supprimer
     * la ligne ou la vider, seul compte qu'aucun temps ni aucune origine ne survive.
     *
     * @return list<VenueTravelTime>
     */
    private function timesOf(string $venueId): array
    {
        $venue = $this->em->find(Venue::class, $venueId);
        self::assertInstanceOf(Venue::class, $venue);
        $repository = $this->em->getRepository(VenueTravelTime::class);
        self::assertInstanceOf(VenueTravelTimeRepository::class, $repository);
        $rows = [];
        foreach ($repository->forSeason($venue->getClubId(), $venue->getSeasonId()) as $served) {
            if (\in_array($venueId, [$served['venueAId'], $served['venueBId']], true)) {
                $rows[] = $served['row'];
            }
        }

        return array_values(array_filter(
            $rows,
            static fn (VenueTravelTime $row): bool => null !== $row->getDrivingMinutes() || null !== $row->getWalkingMinutes() || $row->getDrivingSource() instanceof VenueTravelTimeSource || $row->getWalkingSource() instanceof VenueTravelTimeSource,
        ));
    }

    /** @return list<object> */
    private function dispatched(): array
    {
        $transport = self::getContainer()->get('messenger.transport.travel_in_memory');
        \assert($transport instanceof InMemoryTransport);

        return array_values(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()));
    }

    private function resetTransport(): void
    {
        $transport = self::getContainer()->get('messenger.transport.travel_in_memory');
        \assert($transport instanceof InMemoryTransport);
        $transport->reset();
    }

    /** @return array{0: User, 1: Club, 2: Season} */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Detach Club');
        $club->setSlug('detach-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('DTC' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('detach-' . $uid . '@test.com');
        $user->setFirstName('D');
        $user->setLastName('T');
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

        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName($year . '-' . ($year + 1));
        $season->setStartDate(new DateTimeImmutable($year . '-08-01'));
        $season->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();

        return [$user, $club, $season];
    }

    /** @return array{HTTP_AUTHORIZATION: string} */
    private function authHeaders(User $user): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }
}
