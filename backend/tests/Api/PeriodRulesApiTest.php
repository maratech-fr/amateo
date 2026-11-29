<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ClubRole;
use App\Enum\SeasonStatus;
use App\Service\SeasonResolver;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StartsFreshBrowserSession;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (chantier « bulle », PR 3b, ligne 29 du plan, abus) : la route des règles d'une période ne laisse qu'un
 * gestionnaire du club, sur une saison ouverte, cocher ou décocher une copie de son plan ; elle ne crée ni ne supprime
 * rien, ne liste que par plan, et la copie d'un autre club est aussi introuvable qu'une copie qui n'existe pas.
 *
 * Contrat : `GET /api/constraint_period_overrides?schedulePlanId=<uuid>` sert une ligne par copie du plan
 * (`id` = la copie, `constraintId` = l'identifiant émis, celui de la règle de saison d'origine) ; `PUT …/{id}
 * {isActive}` ; `POST` et `DELETE` 405 ; la liste sans plan 400.
 */
#[Group('integration')]
final class PeriodRulesApiTest extends WebTestCase
{
    use ComposesPlanTeamsTrait;
    use ProvisionsPeriodPlanTrait;
    use StartsFreshBrowserSession;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** @var array{clubId: string, manager: User, member: User, season: Season, holiday: string, ruleId: string, copyId: string} */
    private array $mine;

    /** La copie d'un autre club répond 404, au corps près celui d'une copie qui n'existe pas ; elle ne bouge pas. */
    public function testAnotherClubsCopyIsAsUnknownAsAMissingOne(): void
    {
        $theirs = $this->clubWithAHolidayCopy('Autre');
        $this->scopeGucToClub($this->mine['clubId']);

        $this->put($this->mine['manager'], $this->mine['season'], '00000000-0000-4000-8000-00000000c0de', false);
        self::assertResponseStatusCodeSame(404);
        $unknown = $this->bodyWithoutTrace();

        $this->put($this->mine['manager'], $this->mine['season'], $theirs['copyId'], false);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($unknown, $this->bodyWithoutTrace(), 'la copie d\'un autre club et une copie inconnue répondent à l\'identique');

        $this->scopeGucToClub($theirs['clubId']);
        self::assertTrue($this->copyIsActive($theirs['copyId']), 'la copie de l\'autre club garde sa coche');
    }

    /** Un Membre ne coche ni ne décoche une copie : 403, rien n'est écrit. */
    public function testAMemberCannotTickACopy(): void
    {
        $this->put($this->mine['member'], $this->mine['season'], $this->mine['copyId'], false);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->copyIsActive($this->mine['copyId']), 'la copie garde sa coche');
    }

    /**
     * Une copie d'une saison passée ne se décoche pas : 409, rien n'est écrit. La lecture seule se lit sur les dates : la
     * saison du décor devient passée dès que le club porte la saison qui contient aujourd'hui.
     */
    public function testACopyOfAnArchivedSeasonCannotBeTicked(): void
    {
        $this->releaseRequestFilters();
        $this->scopeGucToClub($this->mine['clubId']);
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today'));
        $this->em->persist((new Season)->setClubId($this->mine['clubId'])->setName($year . '-' . ($year + 1))
            ->setStartDate(new DateTimeImmutable($year . '-08-01'))->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]));
        $this->em->flush();

        $this->put($this->mine['manager'], $this->mine['season'], $this->mine['copyId'], false);
        self::assertResponseStatusCodeSame(409);
        self::assertTrue($this->copyIsActive($this->mine['copyId']), 'la copie garde sa coche');
    }

    /** Publier une coche ne crée rien : `POST` 405, aucune règle de plus dans la période. */
    public function testPostIsNotAllowed(): void
    {
        $before = $this->rulesOfPlan($this->mine['holiday']);
        $this->request($this->mine['manager'], $this->mine['season'], 'POST', '/api/constraint_period_overrides', ['schedulePlanId' => $this->mine['holiday'], 'constraintId' => $this->mine['ruleId'], 'isActive' => false]);
        self::assertResponseStatusCodeSame(405);
        self::assertSame($before, $this->rulesOfPlan($this->mine['holiday']));
    }

    /** Retirer une coche ne supprime rien : `DELETE` 405, la copie reste. */
    public function testDeleteIsNotAllowed(): void
    {
        $this->request($this->mine['manager'], $this->mine['season'], 'DELETE', '/api/constraint_period_overrides/' . $this->mine['copyId']);
        self::assertResponseStatusCodeSame(405);
        self::assertTrue($this->copyIsActive($this->mine['copyId']), 'la copie reste, avec sa coche');
    }

    /** Les règles d'une période se lisent par plan : la liste sans `schedulePlanId` répond 400. */
    public function testTheListWithoutAPlanIsRefused(): void
    {
        $this->request($this->mine['manager'], $this->mine['season'], 'GET', '/api/constraint_period_overrides');
        self::assertResponseStatusCodeSame(400);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->mine = $this->clubWithAHolidayCopy('Mien');
    }

    /**
     * Un club, un gestionnaire, un Membre, une saison et son planning de saison, une règle de tout le club créée par le
     * geste du gestionnaire, puis des vacances nées après elle : leur copie de la règle est lue par la route.
     *
     * @return array{clubId: string, manager: User, member: User, season: Season, holiday: string, ruleId: string, copyId: string}
     */
    private function clubWithAHolidayCopy(string $label): array
    {
        $this->releaseRequestFilters();
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');
        $club = (new Club)->setName('Règles de période ' . $label . ' ' . $uid)->setSlug('regles-periode-' . mb_strtolower($label) . '-' . str_replace('.', '', $uid))->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);
        $manager = (new User)->setEmail('regles-g-' . $uid . '@test.com')->setFirstName('G')->setLastName('Estion');
        $manager->setPasswordHash($hasher->hashPassword($manager, 'pass'));
        $member = (new User)->setEmail('regles-m-' . $uid . '@test.com')->setFirstName('M')->setLastName('Embre');
        $member->setPasswordHash($hasher->hashPassword($member, 'pass'));
        $this->em->persist($manager);
        $this->em->persist($member);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($manager->getId())->setRole('admin')->setIsActive(true));
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($member->getId())->setRole(ClubRole::MEMBER->value)->setIsActive(true));
        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());
        $team = (new Team)->setClubId($club->getId())->setSeasonId($season->getId())->setSportCategoryId('33333333-3333-3333-3333-333333333333')
            ->setPriorityTierId(1)->setName('SM1')->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        $this->setSocleTeam($season->getId(), $team->getId(), 2);

        $this->request($manager, $season, 'POST', '/api/constraints', [
            'name' => 'Toutes les équipes · pas le dimanche', 'scope' => 'CLUB', 'family' => 'DAY', 'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [7]], 'isActive' => true,
        ]);
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $ruleId = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['id'] ?? null;
        self::assertIsString($ruleId);
        $this->releaseRequestFilters();
        $this->scopeGucToClub($club->getId());

        $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Février')
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-02-22'));
        $this->em->persist($entry);
        $holiday = $this->planIdOf($entry);

        $this->request($manager, $season, 'GET', '/api/constraint_period_overrides?schedulePlanId=' . $holiday);
        self::assertResponseIsSuccessful();
        $members = json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [];
        self::assertIsArray($members);
        $copies = array_values(array_filter($members, static fn (mixed $m): bool => \is_array($m) && $ruleId === ($m['constraintId'] ?? null)));
        self::assertCount(1, $copies, 'décor : les vacances nées après la règle en portent une copie, servie par la route');
        $copyId = $copies[0]['id'] ?? null;
        self::assertIsString($copyId);
        self::assertNotSame($ruleId, $copyId, 'décor : la copie a son propre identifiant, la règle d\'origine reste celle du planning de saison');
        self::assertTrue($copies[0]['isActive'] ?? null, 'décor : une règle de tout le club est cochée dans des vacances');

        return ['clubId' => $club->getId(), 'manager' => $manager, 'member' => $member, 'season' => $season, 'holiday' => $holiday, 'ruleId' => $ruleId, 'copyId' => $copyId];
    }

    /**
     * Une requête précédente laisse le filtre de locataire et le filtre de saison actifs sur le gestionnaire d'entités
     * du conteneur courant : on le reprend et on les coupe pour écrire le décor d'un autre club ou d'une autre saison (la RLS reste la garde).
     */
    private function releaseRequestFilters(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        foreach (['tenant_filter', 'season_filter'] as $filter) {
            if ($this->em->getFilters()->isEnabled($filter)) {
                $this->em->getFilters()->disable($filter);
            }
        }
    }

    /**
     * Le corps de la dernière réponse, sans la pile d'appel qu'ajoute l'environnement de test (elle porte la ligne du
     * test appelant, jamais servie en production).
     *
     * @return array<mixed>
     */
    private function bodyWithoutTrace(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        unset($body['trace']);

        return $body;
    }

    private function put(User $user, Season $season, string $copyId, bool $isActive): void
    {
        $this->request($user, $season, 'PUT', '/api/constraint_period_overrides/' . $copyId, ['isActive' => $isActive]);
    }

    /** @param array<string, mixed>|null $body */
    private function request(User $user, Season $season, string $method, string $url, ?array $body = null): void
    {
        $this->startFreshBrowserSession($this->client);
        $this->client->request($method, $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($user),
            'HTTP_X-Season-Id' => $season->getId(),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ], null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /** La coche de la copie, relue en base. */
    private function copyIsActive(string $copyId): bool
    {
        $value = $this->em->getConnection()->fetchOne('SELECT is_active FROM "constraint" WHERE id = ?', [$copyId]);
        self::assertNotFalse($value, 'la copie existe toujours');

        return (bool) $value;
    }

    /** @return list<string> les règles rangées dans le plan, par identifiant */
    private function rulesOfPlan(string $planId): array
    {
        /** @var list<string> $ids */
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM "constraint" WHERE schedule_plan_id = ? ORDER BY id', [$planId]);

        return $ids;
    }
}
