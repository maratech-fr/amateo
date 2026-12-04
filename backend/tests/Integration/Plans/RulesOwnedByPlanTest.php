<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\SchedulePlan;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SeasonStatus;
use App\Service\DefaultConstraintSeeder;
use App\Service\SeasonResolver;
use App\Service\SeasonTransitionService;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\Support\SubscribesClub;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (chantier « Les plannings dans leur bulle », PR 3a, ligne 17 du plan) : toute règle créée est rangée dans
 * le planning de saison de sa saison — règle datée comprise, et sans que l'appelant de l'API puisse choisir le plan.
 * Lot 11 : la passerelle vit dans la structure de sa saison, et sa case dans le planning de saison. Les créateurs éprouvés : les règles semées à la naissance d'un club
 * (`DefaultConstraintSeeder`), l'écriture par l'API (`/api/constraints`, `/api/team_links`), et « Préparer la saison
 * suivante » (`SeasonTransitionService`), qui range ses copies dans le planning de saison de la saison nouvelle.
 *
 * Que toute ligne porte un plan : la colonne est obligatoire (chaîne de migration,
 * `Integration/Migration/Lot4MigrationChainTest::testTheConversionGivesEveryRuleAndLinkItsSeasonPlan`). Le transfert
 * d'une doléance, qui écrit une règle datée : `Integration/Api/CoachWishTransferTest::testTransferConvertsSelectedWishIntoOverrideAndDatedConstraint`.
 * Que l'API refuse le plan d'un autre club : `Security/PlanCompositionTenantIsolationTest`.
 */
#[Group('integration')]
final class RulesOwnedByPlanTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use SubscribesClub;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private User $user;

    private Season $season;

    /** @var list<string> deux équipes de la saison */
    private array $teams = [];

    /**
     * Une règle semée, une règle permanente et une règle datée écrites par l'API, puis leurs copies dans la saison
     * suivante : chacune porte le planning de saison de sa saison.
     */
    public function testEveryCreatorStoresARuleInTheSeasonPlanOfItsSeason(): void
    {
        $seed = new ReflectionMethod(DefaultConstraintSeeder::class, 'seed');
        self::assertSame([Club::class, Season::class, SchedulePlan::class], array_map(
            static fn (ReflectionParameter $p): string => $p->getType() instanceof ReflectionNamedType ? $p->getType()->getName() : (string) $p->getType(),
            $seed->getParameters(),
        ), 'DefaultConstraintSeeder::seed(Club $club, Season $season, SchedulePlan $seasonPlan) : le semeur reçoit le planning de saison');

        $this->scopeGucToClub($this->club->getId());
        $seasonPlan = $this->em->getRepository(SchedulePlan::class)->find(SeasonPlanOf::id(self::getContainer(), $this->season->getId()));
        self::assertInstanceOf(SchedulePlan::class, $seasonPlan);
        self::getContainer()->get(DefaultConstraintSeeder::class)->seed($this->club, $this->season, $seasonPlan);
        $this->em->flush();

        $this->post('/api/constraints', ['name' => 'Toutes les équipes · pas le vendredi', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD', 'config' => ['forbiddenDays' => [5]], 'isActive' => true]);
        $this->post('/api/constraints', ['name' => 'Fermeture du Nord', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD', 'config' => ['forbiddenDays' => [3]], 'isActive' => true, 'calendarEntryId' => $this->periodEntry()]);

        $next = $this->transition();

        $rows = $this->rowsOf('"constraint"');
        self::assertSame(7, \count(array_filter($rows, fn (array $r): bool => $r['season_id'] === $this->season->getId())), 'témoin : cinq règles semées, une permanente et une datée dans la saison');
        self::assertNotSame([], array_filter($rows, static fn (array $r): bool => $r['season_id'] === $next), 'témoin : la saison suivante a reçu ses copies');
        self::assertSame([], array_values(array_filter($rows, static fn (array $r): bool => $r['schedule_plan_id'] !== $r['season_plan'])), 'chaque règle porte le planning de saison de sa saison, datée comprise');
    }

    /**
     * Lot 11 (T1, T2) : une passerelle écrite par l'API, sans plan, vit dans la structure de sa saison ; le planning de
     * saison en reçoit sa case. « Préparer la saison suivante » recopie la passerelle et sa case : chaque case porte le
     * planning de saison de sa saison, jamais celui de l'autre.
     */
    public function testALinkLivesInItsSeasonAndItsCaseInTheSeasonPlanOfItsSeason(): void
    {
        $this->scopeGucToClub($this->club->getId());
        $this->post('/api/team_links', ['teamAId' => $this->teams[0], 'teamBId' => $this->teams[1], 'linkType' => 'NOT_SIMULTANEOUS']);

        $next = $this->transition();

        $links = $this->em->getConnection()->fetchFirstColumn('SELECT season_id FROM team_link WHERE club_id = ? ORDER BY season_id', [$this->club->getId()]);
        self::assertEqualsCanonicalizing([$this->season->getId(), $next], $links, 'une passerelle dans la structure de chaque saison');
        $cases = $this->rowsOf('plan_team_link');
        self::assertCount(1, array_filter($cases, fn (array $r): bool => $r['season_id'] === $this->season->getId()), 'la case du planning de saison');
        self::assertCount(1, array_filter($cases, static fn (array $r): bool => $r['season_id'] === $next), 'sa copie dans la saison suivante');
        self::assertSame([], array_values(array_filter($cases, static fn (array $r): bool => $r['schedule_plan_id'] !== $r['season_plan'])), 'chaque case porte le planning de saison de sa saison');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = uniqid('', true);
        $this->club = (new Club)->setName('Règles rangées ' . $uid)->setSlug('regles-rangees-' . $uid)->setTimezone('Europe/Paris')
            ->setLocale('fr')->setOnboardingCompleted(true)->setFfbbClubCode('RGL' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($this->club);
        $this->user = (new User)->setEmail('regles-rangees-' . $uid . '@test.com')->setFirstName('G')->setLastName('Estionnaire');
        $this->user->setPasswordHash(self::getContainer()->get('security.user_password_hasher')->hashPassword($this->user, 'pass'));
        $this->em->persist($this->user);
        $this->em->flush();
        // « Préparer la saison suivante » exige la saison suivante réglée.
        $this->subscribeClub($this->club->getId(), SeasonResolver::seasonYear(new DateTimeImmutable('today')) + 1, 'beta');

        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($this->user->getId())->setRole('admin')->setIsActive(true));
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $this->season = (new Season)->setClubId($this->club->getId())->setName((string) $year)
            ->setStartDate(new DateTimeImmutable($year . '-08-01'))->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($this->season);
        $this->em->flush();
        $this->provisionSeasonPlan($this->season);
        foreach (['SM1', 'SM2'] as $name) {
            $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setName($name)
                ->setSportCategoryId('33333333-3333-3333-3333-333333333333')->setPriorityTierId(1)->setIsActive(true);
            $this->em->persist($team);
            $this->em->flush();
            $this->teams[] = $team->getId();
        }
        $this->clearGuc();
    }

    /** @param array<string, mixed> $body */
    private function post(string $route, array $body): void
    {
        $this->client->request('POST', $route, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user),
            'HTTP_X-Season-Id' => $this->season->getId(),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ], json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
    }

    /** Une période de vacances de la saison, à laquelle une règle datée se rattache ; rend son identifiant. */
    private function periodEntry(): string
    {
        $this->scopeGucToClub($this->club->getId());
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::CLOSURE)->setTitle('Travaux au Nord')
            ->setStartDate(new DateTimeImmutable(($year + 1) . '-02-09'))->setEndDate(new DateTimeImmutable(($year + 1) . '-02-13'));
        $this->em->persist($entry);
        $this->em->flush();
        $this->clearGuc();

        return $entry->getId();
    }

    /** « Préparer la saison suivante », le 15 mai de la saison en cours ; rend la saison nouvelle. */
    private function transition(): string
    {
        $this->scopeGucToClub($this->club->getId());
        $this->em->clear();
        $season = $this->em->getRepository(Season::class)->find($this->season->getId());
        self::assertInstanceOf(Season::class, $season);
        $inWindow = new DateTimeImmutable(\sprintf('%d-05-15', SeasonResolver::seasonYear(new DateTimeImmutable('today')) + 1));

        return self::getContainer()->get(SeasonTransitionService::class)->transition($season, $inWindow)->getId();
    }

    /**
     * Les lignes du club dans la table, avec le planning de saison de leur saison.
     *
     * @return list<array{season_id: string, schedule_plan_id: ?string, season_plan: ?string}>
     */
    private function rowsOf(string $table): array
    {
        $this->scopeGucToClub($this->club->getId());

        /** @var list<array{season_id: string, schedule_plan_id: ?string, season_plan: ?string}> $rows */
        $rows = $this->em->getConnection()->fetchAllAssociative(\sprintf(
            'SELECT r.season_id, r.schedule_plan_id, p.id AS season_plan FROM %s r'
            . ' LEFT JOIN schedule_plan p ON p.season_id = r.season_id AND p.type = \'SEASON\' WHERE r.club_id = ? ORDER BY r.id',
            $table,
        ), [$this->club->getId()]);

        return $rows;
    }
}
