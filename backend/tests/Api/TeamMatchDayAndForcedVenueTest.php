<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\PriorityTier;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\MatchWeek;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Plans\SoclePlan;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SeasonResolver;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CrossStack\HabitPayloadParityTest;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 9, PR 6, lignes 42 et 43 du plan) : le jour de match d'une équipe n'a qu'un porteur, son habitude de
 * match ; le gymnase imposé n'en a qu'un, la règle « impose ce gymnase ». Un `matchDay` ou un `forcedVenueId` envoyé à
 * l'API des équipes est ignoré (jamais refusé, limite 13), jamais servi en retour, et n'atteint jamais le moteur :
 * `teams[].forcedVenueId` part toujours nul, `teams[].matchDay` est le jour de l'habitude, nul sans habitude.
 *
 * NR des axes *sens des contraintes* et *contrat avec le moteur* : bloquant (step `Blocking suite` de `ci.yml`,
 * `docs/testing/blocking-tests.md`). Jumeau, cité : {@see HabitPayloadParityTest} (le jour de
 * l'habitude, posé en base, part au moteur) ; ici l'angle est l'entrée par l'API, celle qu'un script emprunte.
 */
#[Group('phase1')]
#[Group('integration')]
final class TeamMatchDayAndForcedVenueTest extends WebTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /**
     * Créée avec un jour de match et un gymnase imposé, une équipe sans habitude ne les sert pas et part au moteur sans
     * jour de match ni gymnase imposé ; son habitude du samedi posée ensuite, elle part le samedi.
     */
    public function testTheMatchDayComesOnlyFromTheHabitAndTheForcedVenueNeverReachesTheEngine(): void
    {
        [$user, $season, $category, $venue] = $this->seed();

        $this->send($user, 'POST', '/api/teams', ['name' => 'SM1', 'sportCategoryId' => $category, 'priorityTierId' => 1, 'matchDay' => 3, 'forcedVenueId' => $venue->getId()]);

        self::assertResponseStatusCodeSame(201, 'les deux champs envoyés sont ignorés, pas refusés');
        $served = $this->body();
        self::assertArrayNotHasKey('matchDay', $served, 'le jour de match n\'est plus servi');
        self::assertArrayNotHasKey('forcedVenueId', $served, 'le gymnase imposé n\'est plus servi');
        $teamId = $served['id'] ?? null;
        self::assertIsString($teamId);
        self::assertSame(['matchDay' => null, 'forcedVenueId' => null], $this->sentToTheEngine($season, $teamId), 'sans habitude, ni jour de match ni gymnase imposé ne part au moteur');

        // L'habitude se pose par l'API, comme le gestionnaire : la requête purge à sa fin la demande mise en cache
        // par la première lecture (`CacheInvalidationListener`, sur `kernel.terminate`).
        $this->send($user, 'POST', '/api/team_match_habits', ['teamId' => $teamId, 'dayOfWeek' => 6, 'kickoffTime' => '20:00', 'week' => MatchWeek::A->value]);
        self::assertResponseStatusCodeSame(201, 'l\'habitude du samedi est posée');

        self::assertSame(['matchDay' => 6, 'forcedVenueId' => null], $this->sentToTheEngine($season, $teamId), 'le jour de match est celui de l\'habitude, le 3 envoyé ne compte pas');
    }

    /** Modifiée avec un jour hors de la semaine, l'équipe est enregistrée : le champ est ignoré, il ne se valide plus. */
    public function testAMatchDaySentOnUpdateIsIgnoredEvenOutsideTheWeek(): void
    {
        [$user, $season, $category] = $this->seed();
        $team = (new Team)->setClubId($season->getClubId())->setSeasonId($season->getId())->setName('U15 M')->setSportCategoryId($category)->setPriorityTierId(1);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($season->getId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();
        $teamId = $team->getId();

        $this->send($user, 'PUT', '/api/teams/' . $teamId, ['name' => 'U15 M renommée', 'sportCategoryId' => $category, 'priorityTierId' => 1, 'matchDay' => 99]);

        self::assertResponseIsSuccessful('un jour de match envoyé n\'est plus lu, donc plus refusé');
        $served = $this->body();
        self::assertSame('U15 M renommée', $served['name'] ?? null, 'le reste de la modification est écrit');
        self::assertArrayNotHasKey('matchDay', $served, 'le jour de match n\'est plus servi');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return array{matchDay: mixed, forcedVenueId: mixed} les deux clés de l'équipe dans la demande du planning de saison */
    private function sentToTheEngine(Season $season, string $teamId): array
    {
        $this->scopeGucToClub($season->getClubId());
        $this->em->clear();
        $payload = self::getContainer()->get(ScheduleConstraintBuilder::class)->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));
        $teams = $payload['teams'] ?? [];
        self::assertIsArray($teams);
        foreach ($teams as $row) {
            if (\is_array($row) && ($row['id'] ?? null) === $teamId) {
                self::assertArrayHasKey('forcedVenueId', $row, 'la clé reste dans la demande jusqu\'au prochain changement de contrat');

                return ['matchDay' => $row['matchDay'] ?? null, 'forcedVenueId' => $row['forcedVenueId']];
            }
        }
        self::fail('l\'équipe n\'est pas dans la demande : ' . $teamId);
    }

    /** @param array<string, mixed> $body */
    private function send(User $user, string $method, string $route, array $body): void
    {
        // Jeton Bearer à chaque requête : le client se rejoue plusieurs fois dans un même cas.
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
        $this->client->request($method, $route, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json'], json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /** @return array<mixed> */
    private function body(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /** @return array{0: User, 1: Season, 2: string, 3: Venue} un gestionnaire, la saison en cours, une catégorie, un gymnase */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Team Fields Club');
        $club->setSlug('team-fields-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('TFD' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);

        $sport = new Sport;
        $sport->setName('Basketball');
        $sport->setSlug('bball-' . $uid);
        $sport->setIsActive(true);
        $this->em->persist($sport);

        $user = new User;
        $user->setEmail('team-fields-' . $uid . '@test.com');
        $user->setFirstName('T');
        $user->setLastName('F');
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

        $category = new SportCategory;
        $category->setClubId($club->getId());
        $category->setSportId($sport->getId());
        $category->setName('Senior');
        $category->setIsCustom(false);
        $category->setSortOrder(0);
        $this->em->persist($category);

        if (!$this->em->getRepository(PriorityTier::class)->find(1) instanceof PriorityTier) {
            $this->em->persist((new PriorityTier)->setId(1)->setLabel('S')->setName('Senior')->setColor('#FF0000')->setOrToolsWeight(100)->setDefaultMinSessions(2));
        }

        $venue = $this->newVenue($club->getId(), $season->getId(), 'Gymnase Nord');
        $this->em->persist($venue);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());

        return [$user, $season, $category->getId(), $venue];
    }
}
