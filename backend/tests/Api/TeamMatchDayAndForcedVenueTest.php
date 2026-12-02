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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse : un champ envoyé que l'API ne lit pas est REFUSÉ, jamais ignoré en silence. `matchDay`, `forcedVenueId` et
 * `schedulePlanId`, envoyés en création ou en modification à l'API des équipes, des règles de match ou des habitudes de
 * match, valent un 422 qui nomme le champ, et rien n'est écrit. Le jour de match d'une équipe n'a qu'un porteur, son
 * habitude de match : `teams[].matchDay` est le jour de l'habitude, nul sans habitude ; `teams[].forcedVenueId` part nul.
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

    /** @return iterable<string, array{string, string, string, string}> */
    public static function unreadFields(): iterable
    {
        $messages = [
            'matchDay' => 'Le champ matchDay n\'est plus lu : le jour de match vient de l\'habitude de match de l\'équipe.',
            'forcedVenueId' => 'Le champ forcedVenueId n\'est plus lu : le gymnase imposé se pose par une règle.',
            'schedulePlanId' => 'Le champ schedulePlanId n\'est pas lu par cette API.',
        ];
        foreach (['teams', 'match_constraints', 'team_match_habits'] as $api) {
            foreach (['POST', 'PUT'] as $method) {
                foreach ($messages as $field => $message) {
                    yield \sprintf('%s %s %s', $method, $api, $field) => [$api, $method, $field, $message];
                }
            }
        }
    }

    /**
     * Une équipe sans habitude part au moteur sans jour de match ni gymnase imposé ; son habitude du samedi posée
     * ensuite, elle part le samedi.
     */
    public function testTheMatchDayComesOnlyFromTheHabitAndTheForcedVenueNeverReachesTheEngine(): void
    {
        [$user, $season, $category] = $this->seed();

        $this->send($user, 'POST', '/api/teams', ['name' => 'SM1', 'sportCategoryId' => $category, 'priorityTierId' => 1]);

        self::assertResponseStatusCodeSame(201, 'l\'équipe est créée');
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

        self::assertSame(['matchDay' => 6, 'forcedVenueId' => null], $this->sentToTheEngine($season, $teamId), 'le jour de match est celui de l\'habitude');
    }

    /**
     * Un champ que l'API ne lit pas, envoyé en création ou en modification, est refusé par un 422 qui le nomme ; rien
     * n'est écrit (aucune ligne créée, la ligne modifiée intacte). Un PUT renvoie l'objet avec UNE valeur changée : sans
     * le refus, elle serait écrite.
     */
    #[DataProvider('unreadFields')]
    public function testAnUnreadFieldIsRefusedAndNothingIsWritten(string $api, string $method, string $field, string $message): void
    {
        [$user, $season, $category, $venue] = $this->seed();
        $team = (new Team)->setClubId($season->getClubId())->setSeasonId($season->getId())->setName('U15 M')->setSportCategoryId($category)->setPriorityTierId(1);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($season->getId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        [$table, $created, $modified] = match ($api) {
            'teams' => ['team', ['name' => 'U17 M', 'sportCategoryId' => $category, 'priorityTierId' => 1], ['name' => 'U17 M renommée', 'sportCategoryId' => $category, 'priorityTierId' => 1]],
            'match_constraints' => ['match_constraint', ['ruleType' => 'HARD', 'daysOfWeek' => [6], 'kickoffMax' => '21:00'], ['ruleType' => 'HARD', 'daysOfWeek' => [6], 'kickoffMax' => '20:00']],
            'team_match_habits' => ['team_match_habit', ['teamId' => $team->getId(), 'dayOfWeek' => 7, 'kickoffTime' => '17:30', 'week' => MatchWeek::A->value], ['teamId' => $team->getId(), 'dayOfWeek' => 7, 'kickoffTime' => '10:30', 'week' => MatchWeek::A->value]],
            default => self::fail('API inconnue : ' . $api),
        };
        $value = match ($field) {
            'matchDay' => 3,
            'forcedVenueId' => $venue->getId(),
            default => SeasonPlanOf::id(self::getContainer(), $season->getId()),
        };

        $route = '/api/' . $api;
        $rowId = null;
        if ('PUT' === $method) {
            $this->send($user, 'POST', $route, $created);
            self::assertResponseStatusCodeSame(201, 'l\'objet à modifier naît sans le champ');
            $rowId = $this->body()['id'] ?? null;
            self::assertIsString($rowId);
            $route .= '/' . $rowId;
        }
        $before = $this->rowsOf($season->getClubId(), $table, $rowId);

        $this->send($user, $method, $route, ('PUT' === $method ? $modified : $created) + [$field => $value]);

        self::assertResponseStatusCodeSame(422, \sprintf('%s %s avec %s : le champ non lu est refusé, jamais ignoré', $method, $api, $field));
        self::assertSame($message, $this->body()['violations'][0]['message'] ?? null, 'le refus nomme le champ');
        self::assertSame($before, $this->rowsOf($season->getClubId(), $table, $rowId), 'rien n\'est écrit');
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

    /**
     * L'état écrit à comparer : la ligne entière quand un identifiant est donné (PUT), sinon toutes les lignes du club
     * dans la table (POST : aucune ne doit naître).
     */
    private function rowsOf(string $clubId, string $table, ?string $id): string
    {
        $this->scopeGucToClub($clubId);
        $connection = $this->em->getConnection();
        $rows = null === $id
            ? $connection->fetchOne(\sprintf('SELECT COALESCE(string_agg(row_to_json(t)::text, \'|\' ORDER BY t.id), \'\') FROM %s t WHERE t.club_id = ?', $table), [$clubId])
            : $connection->fetchOne(\sprintf('SELECT row_to_json(t)::text FROM %s t WHERE t.id = ?', $table), [$id]);
        self::assertIsString($rows, 'la lecture de ' . $table . ' rend une ligne');

        return $rows;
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
