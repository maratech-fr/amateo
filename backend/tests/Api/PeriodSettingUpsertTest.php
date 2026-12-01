<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Constraint;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\ComposesPlanVenuesTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 4, PR 3a, ligne 23 du plan) : un réglage de période se publie comme une mise à jour. Chaque équipe a
 * déjà sa ligne dans le plan ; publier deux fois le réglage d'une équipe pour un plan la met à jour, avec le même code
 * de réponse, sans erreur — l'écran ne sait pas si une ligne « existe », il publie ce que le gestionnaire a réglé.
 * La liste rend une seule ligne pour le couple.
 *
 * Lot 4, PR 3b (ligne 28 du plan) : même règle pour le réglage d'un gymnase ; le republier sans changer son mode ne
 * rejoue pas l'effet de ce mode sur la grille de la période.
 *
 * Chantier « bulle », PR 3b (ligne 29 du plan) : la coche d'une règle se publie sur la copie que la période porte
 * (`PUT`) ; la publier deux fois répond pareil, et la liste sert une ligne par copie, au défaut compris.
 *
 * Lot 6, PR 8c : les routes d'exception parties, les réglages d'équipe et de gymnase d'une période s'écrivent par leur
 * ligne de plan (`PUT /api/plan_teams/{id}`, `PUT /api/plan_venues/{id}`) ; mêmes promesses, mêmes abus.
 */
#[Group('integration')]
final class PeriodSettingUpsertTest extends WebTestCase
{
    use ComposesPlanTeamsTrait;
    use ComposesPlanVenuesTrait;
    use CreatesPeopleAndPlacesTrait;
    use ProvisionsPeriodPlanTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private User $user;

    private Season $season;

    private string $holiday;

    private string $teamId;

    private string $venueId;

    private string $clubId;

    /**
     * Lot 6, PR 8c (la route d'exception partie, le réglage d'un gymnase de période s'écrit par sa ligne de plan,
     * `PUT /api/plan_venues/{id}`) : publier deux fois le réglage répond pareil, la ligne porte le dernier réglage, la
     * liste du plan sert une seule ligne pour le gymnase. Republier la fermeture levée (avec un masque de jours en plus)
     * ne revide pas la grille que le gestionnaire vient d'y saisir. Jumeau du contrat de route :
     * `PlanLinesApiTest::testClosureSettingsOnTheSeasonPlanAreRefused` (pose, une fois) ; ici, la republication.
     */
    public function testPublishingTheSameVenueSettingTwiceUpdatesIt(): void
    {
        $line = $this->lineIdOf('plan_venue', 'venue_id', $this->holiday, $this->venueId);

        $first = $this->putLine('plan_venues', $line, ['closureLifted' => true]);
        $handTyped = (new VenueTrainingSlot)->setClubId($this->clubId)->setSeasonId($this->season->getId())->setSchedulePlanId($this->holiday)
            ->setVenueId($this->venueId)->setDayOfWeek(3)->setStartTime(new DateTimeImmutable('10:00'))->setDurationMinutes(90)->setCapacity(1);
        $this->em->persist($handTyped);
        $this->em->flush();
        $second = $this->putLine('plan_venues', $line, ['closureLifted' => true, 'dayOverrides' => ['6' => 'CLOSED']]);

        self::assertSame($first, $second, 'la seconde publication répond comme la première, sans erreur');
        self::assertSame(['participates' => true, 'closureLifted' => true, 'dayOverrides' => [6 => 'CLOSED']], $this->venueLineRow($this->holiday, $this->venueId), 'la ligne porte le dernier réglage publié');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM venue_training_slot WHERE schedule_plan_id = ? AND venue_id = ?', [$this->holiday, $this->venueId]), 'la fermeture republiée ne revide pas la grille saisie à la main');

        $mine = array_values(array_filter($this->linesOf('plan_venues'), fn (array $m): bool => $this->venueId === ($m['venueId'] ?? null)));
        self::assertCount(1, $mine, 'une seule ligne pour le couple (plan, gymnase)');
        self::assertSame([true, ['6' => 'CLOSED']], [$mine[0]['closureLifted'] ?? null, $mine[0]['dayOverrides'] ?? null]);
    }

    /**
     * Abus : un réglage de gymnase publié sous la saison de la requête ne touche jamais le plan d'une AUTRE saison du
     * club (ici la saison passée, en lecture seule) : refusé, et la ligne de l'autre saison garde sa saison et ses
     * valeurs. Sans cela, la publication écrirait dans une saison en lecture seule et réécrirait la saison de la ligne
     * avec celle de la requête : la ligne sortirait de sa saison (la porte et la lecture d'un plan comptent par saison).
     * Lot 6, PR 8c : le geste passe par la ligne de plan (`PUT /api/plan_venues/{id}`) ; témoin, la même écriture sur la
     * ligne de la saison en cours réussit — le refus n'est pas celui d'une route absente.
     */
    public function testAVenueSettingNeverReachesThePlanOfAnotherSeason(): void
    {
        $past = (new Season)->setClubId($this->clubId)->setName('2024-2025')
            ->setStartDate(new DateTimeImmutable('2024-09-01'))->setEndDate(new DateTimeImmutable('2025-06-30'))
            ->setStatus(SeasonStatus::ARCHIVED)->setTransitionData([]);
        $this->em->persist($past);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $past->getId());
        $pastVenue = $this->newVenue($this->clubId, $past->getId(), 'Gymnase Nord');
        $this->em->flush();
        $entry = (new CalendarEntry)->setClubId($this->clubId)->setSeasonId($past->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Noël passé')
            ->setStartDate(new DateTimeImmutable('2024-12-23'))->setEndDate(new DateTimeImmutable('2024-12-29'));
        $this->em->persist($entry);
        $pastHoliday = $this->planIdOf($entry);
        $before = $this->em->getConnection()->fetchAssociative('SELECT * FROM plan_venue WHERE schedule_plan_id = ? AND venue_id = ?', [$pastHoliday, $pastVenue->getId()]);
        self::assertIsArray($before, 'témoin : le gymnase de la saison passée a sa ligne dans ses vacances');
        self::assertSame($past->getId(), $before['season_id']);

        self::assertSame(200, $this->putLine('plan_venues', $this->lineIdOf('plan_venue', 'venue_id', $this->holiday, $this->venueId), ['participates' => false]), 'témoin : la ligne de la saison en cours se décoche');

        // La requête porte la saison en cours (`X-Season-Id`), l'identifiant vise la ligne de la saison passée.
        $this->client->request('PUT', '/api/plan_venues/' . $before['id'], [], [], $this->headers(), json_encode(['participates' => false], \JSON_THROW_ON_ERROR));

        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 409, 422], 'le plan d\'une autre saison est refusé : ' . $this->client->getResponse()->getContent());
        self::assertSame($before, $this->em->getConnection()->fetchAssociative('SELECT * FROM plan_venue WHERE schedule_plan_id = ? AND venue_id = ?', [$pastHoliday, $pastVenue->getId()]), 'la ligne de la saison passée n\'a pas bougé, sa saison comprise');
    }

    /**
     * Abus, jumeau du cas gymnase pour le réglage d'équipe (lot 4, PR 3a) : publié sous la saison de la requête, il ne
     * touche jamais le plan d'une AUTRE saison du club (la saison passée, en lecture seule) : refusé, et la ligne de
     * l'autre saison garde sa saison et ses valeurs. Lot 6, PR 8c : par la ligne de plan (`PUT /api/plan_teams/{id}`),
     * même témoin que le cas gymnase.
     */
    public function testATeamSettingNeverReachesThePlanOfAnotherSeason(): void
    {
        $past = (new Season)->setClubId($this->clubId)->setName('2024-2025')
            ->setStartDate(new DateTimeImmutable('2024-09-01'))->setEndDate(new DateTimeImmutable('2025-06-30'))
            ->setStatus(SeasonStatus::ARCHIVED)->setTransitionData([]);
        $this->em->persist($past);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $past->getId());
        $pastTeam = (new Team)->setClubId($this->clubId)->setSeasonId($past->getId())->setSportCategoryId('33333333-3333-3333-3333-333333333333')
            ->setPriorityTierId(1)->setName('SM1')->setIsActive(true);
        $this->em->persist($pastTeam);
        $this->em->flush();
        $entry = (new CalendarEntry)->setClubId($this->clubId)->setSeasonId($past->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Noël passé')
            ->setStartDate(new DateTimeImmutable('2024-12-23'))->setEndDate(new DateTimeImmutable('2024-12-29'));
        $this->em->persist($entry);
        $pastHoliday = $this->planIdOf($entry);
        $this->layTeamLines($past->getId());
        $before = $this->em->getConnection()->fetchAssociative('SELECT * FROM plan_team WHERE schedule_plan_id = ? AND team_id = ?', [$pastHoliday, $pastTeam->getId()]);
        self::assertIsArray($before, 'témoin : l\'équipe de la saison passée a sa ligne dans ses vacances');
        self::assertSame($past->getId(), $before['season_id']);

        self::assertSame(200, $this->putLine('plan_teams', $this->lineIdOf('plan_team', 'team_id', $this->holiday, $this->teamId), ['participates' => false, 'sessionsPerWeek' => 1]), 'témoin : la ligne de la saison en cours se règle');

        // La requête porte la saison en cours (`X-Season-Id`), l'identifiant vise la ligne de la saison passée.
        $this->client->request('PUT', '/api/plan_teams/' . $before['id'], [], [], $this->headers(), json_encode(['participates' => false, 'sessionsPerWeek' => 1], \JSON_THROW_ON_ERROR));

        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 409, 422], 'le plan d\'une autre saison est refusé : ' . $this->client->getResponse()->getContent());
        self::assertSame($before, $this->em->getConnection()->fetchAssociative('SELECT * FROM plan_team WHERE schedule_plan_id = ? AND team_id = ?', [$pastHoliday, $pastTeam->getId()]), 'la ligne de la saison passée n\'a pas bougé, sa saison comprise');
    }

    /**
     * Chantier « bulle », PR 3b (ligne 29 du plan) : les vacances nées après la règle de club en portent une copie,
     * servie par la liste à sa coche (la nature la coche), même au défaut. La coche se publie par `PUT` sur la copie :
     * publier deux fois la même décoche répond pareil, la liste sert toujours une seule ligne pour la copie, et la
     * règle du planning de saison ne bouge pas.
     */
    public function testPublishingTheSameRuleSettingTwiceUpdatesIt(): void
    {
        $ruleId = $this->clubRule();
        $this->holidayBornNow();
        $mine = $this->listedRuleSettings($ruleId);
        self::assertCount(1, $mine, 'la copie de la règle est servie, même au défaut de la nature');
        self::assertTrue($mine[0]['isActive'] ?? null, 'une règle de tout le club est cochée dans des vacances');
        $copyId = $mine[0]['id'] ?? null;
        self::assertIsString($copyId);
        self::assertNotSame($ruleId, $copyId, 'la ligne servie est la copie du plan, pas la règle de saison');

        $first = $this->putRuleSetting($copyId, false);
        $second = $this->putRuleSetting($copyId, false);

        self::assertSame($first, $second, 'la seconde publication répond comme la première, sans erreur');
        $mine = $this->listedRuleSettings($ruleId);
        self::assertCount(1, $mine, 'une seule ligne pour la copie');
        self::assertSame([$copyId, false], [$mine[0]['id'] ?? null, $mine[0]['isActive'] ?? null]);

        $this->putRuleSetting($copyId, true);
        $mine = $this->listedRuleSettings($ruleId);
        self::assertSame([$copyId, true], [$mine[0]['id'] ?? null, $mine[0]['isActive'] ?? null], 'recochée, la copie reste servie');
        self::assertTrue((bool) $this->em->getConnection()->fetchOne('SELECT is_active FROM "constraint" WHERE id = ?', [$ruleId]), 'la règle du planning de saison ne bouge pas');
    }

    /**
     * Abus, jumeau des cas équipe et gymnase pour la coche d'une règle (chantier « bulle », PR 3b) : publiée sous la
     * saison de la requête, la coche d'une copie ne touche jamais le plan d'une AUTRE saison du club (la saison passée,
     * en lecture seule) : refusée, et la copie de l'autre saison garde sa saison et sa coche.
     */
    public function testARuleSettingNeverReachesThePlanOfAnotherSeason(): void
    {
        $past = (new Season)->setClubId($this->clubId)->setName('2024-2025')
            ->setStartDate(new DateTimeImmutable('2024-09-01'))->setEndDate(new DateTimeImmutable('2025-06-30'))
            ->setStatus(SeasonStatus::ARCHIVED)->setTransitionData([]);
        $this->em->persist($past);
        $this->em->flush();
        $pastRule = (new Constraint)->setClubId($this->clubId)->setSeasonId($past->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $past->getId()))->setName('Pas le dimanche')
            ->setScope(ConstraintScope::CLUB)->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig(['forbiddenDays' => [7]]);
        $this->em->persist($pastRule);
        $entry = (new CalendarEntry)->setClubId($this->clubId)->setSeasonId($past->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Noël passé')
            ->setStartDate(new DateTimeImmutable('2024-12-23'))->setEndDate(new DateTimeImmutable('2024-12-29'));
        $this->em->persist($entry);
        $pastHoliday = $this->planIdOf($entry);
        $before = $this->em->getConnection()->fetchAssociative('SELECT * FROM "constraint" WHERE schedule_plan_id = ?', [$pastHoliday]);
        self::assertIsArray($before, 'témoin : les vacances de la saison passée portent la copie de sa règle');
        self::assertSame($past->getId(), $before['season_id']);

        // La requête porte la saison en cours (`X-Season-Id`), l'identifiant vise la copie de la saison passée.
        $this->client->request('PUT', '/api/constraints/' . $before['id'], [], [], $this->headers(), json_encode(['isActive' => false], \JSON_THROW_ON_ERROR));

        self::assertContains($this->client->getResponse()->getStatusCode(), [404, 409, 422], 'la copie d\'une autre saison est refusée : ' . $this->client->getResponse()->getContent());
        self::assertSame($before, $this->em->getConnection()->fetchAssociative('SELECT * FROM "constraint" WHERE id = ?', [$before['id']]), 'la copie de la saison passée n\'a pas bougé, sa saison comprise');
    }

    /**
     * Lot 6, PR 8c (le réglage d'une équipe de période s'écrit par sa ligne, `PUT /api/plan_teams/{id}`) : deux
     * publications successives, chacune d'un seul champ, répondent pareil et se cumulent — la seconde n'efface pas les
     * séances par semaine que la première a réglées ; la liste du plan sert une seule ligne pour l'équipe. Le
     * contrat aller-retour d'une publication complète : `PlanLinesApiTest::testAPeriodTeamLineRoundTripsItsSettingsWithinBounds`.
     */
    public function testPublishingTheSameTeamSettingTwiceUpdatesIt(): void
    {
        $line = $this->lineIdOf('plan_team', 'team_id', $this->holiday, $this->teamId);

        $first = $this->putLine('plan_teams', $line, ['sessionsPerWeek' => 1]);
        $second = $this->putLine('plan_teams', $line, ['maxSessionsPerDay' => 2]);

        self::assertSame($first, $second, 'la seconde publication répond comme la première, sans erreur');
        self::assertSame(['participates' => true, 'sessionsPerWeek' => 1, 'maxSessionsPerDay' => 2, 'source' => null], $this->lineRow($this->holiday, $this->teamId), 'la ligne porte les deux réglages publiés');

        $mine = array_values(array_filter($this->linesOf('plan_teams'), fn (array $m): bool => $this->teamId === ($m['teamId'] ?? null)));
        self::assertCount(1, $mine, 'une seule ligne pour le couple (plan, équipe)');
        self::assertSame([1, 2], [$mine[0]['sessionsPerWeek'] ?? null, $mine[0]['maxSessionsPerDay'] ?? null]);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');
        $club = (new Club)->setName('Publication ' . $uid)->setSlug('publication-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);
        $this->user = (new User)->setEmail('publication' . $uid . '@test.com')->setFirstName('P')->setLastName('Ublication');
        $this->user->setPasswordHash($hasher->hashPassword($this->user, 'pass'));
        $this->em->persist($this->user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($this->user->getId())->setRole('admin')->setIsActive(true));
        $this->season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))
            ->setStatus(SeasonStatus::ACTIVE)->setTransitionData([]);
        $this->em->persist($this->season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $team = (new Team)->setClubId($club->getId())->setSeasonId($this->season->getId())->setSportCategoryId('33333333-3333-3333-3333-333333333333')
            ->setPriorityTierId(1)->setName('SM1')->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        $this->teamId = $team->getId();
        $this->setSocleTeam($this->season->getId(), $this->teamId, 2);
        $this->clubId = $club->getId();
        $venue = $this->newVenue($club->getId(), $this->season->getId(), 'Gymnase Nord');
        $this->em->flush();
        $this->venueId = $venue->getId();
        $entry = (new CalendarEntry)->setClubId($club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Noël')
            ->setStartDate(new DateTimeImmutable('2025-12-22'))->setEndDate(new DateTimeImmutable('2025-12-28'));
        $this->em->persist($entry);
        $this->holiday = $this->planIdOf($entry);
        $this->layTeamLines($this->season->getId());
    }

    /** Des vacances nées maintenant (février), après les règles déjà créées : elles deviennent le plan visé par le test. */
    private function holidayBornNow(): void
    {
        $entry = (new CalendarEntry)->setClubId($this->clubId)->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Février')
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-02-22'));
        $this->em->persist($entry);
        $this->holiday = $this->planIdOf($entry);
    }

    /** Une règle de saison de tout le club, créée par le geste du gestionnaire ; rend son identifiant. */
    private function clubRule(): string
    {
        $this->client->request('POST', '/api/constraints', [], [], $this->headers(), json_encode([
            'name' => 'Toutes les équipes · pas le dimanche',
            'scope' => 'CLUB',
            'family' => 'DAY',
            'ruleType' => 'HARD',
            'config' => ['forbiddenDays' => [7]],
            'isActive' => true,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $id = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /** @return list<array<string, mixed>> les réglages de règle des vacances listés pour cette règle */
    private function listedRuleSettings(string $ruleId): array
    {
        $this->client->request('GET', '/api/constraints?schedulePlanId=' . $this->holiday, [], [], $this->headers());
        self::assertResponseIsSuccessful();
        $members = json_decode((string) $this->client->getResponse()->getContent(), true)['member'] ?? [];
        self::assertIsArray($members);

        return array_values(array_filter($members, static fn (mixed $m): bool => \is_array($m) && $ruleId === ($m['copiedFromId'] ?? null)));
    }

    /** @return int le code de réponse de la coche publiée sur la copie */
    private function putRuleSetting(string $copyId, bool $isActive): int
    {
        $this->client->request('GET', '/api/constraints/' . $copyId, [], [], $this->headers());
        $copy = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($copy);
        $this->client->request('PUT', '/api/constraints/' . $copyId, [], [], $this->headers(), json_encode([
            ...array_intersect_key($copy, array_flip(['name', 'scope', 'scopeTargetId', 'family', 'ruleType', 'config'])),
            'isActive' => $isActive,
        ], \JSON_THROW_ON_ERROR));
        $code = $this->client->getResponse()->getStatusCode();
        self::assertSame(200, $code, 'la coche publiée sur la copie réussit : ' . $this->client->getResponse()->getContent());

        return $code;
    }

    /** L'identifiant de la ligne d'un objet dans un plan, tel qu'en base. */
    private function lineIdOf(string $table, string $column, string $planId, string $objectId): string
    {
        $id = $this->em->getConnection()->fetchOne(\sprintf('SELECT id FROM %s WHERE schedule_plan_id = ? AND %s = ?', $table, $column), [$planId, $objectId]);
        self::assertIsString($id, \sprintf('décor : %s a sa ligne dans le plan', $objectId));

        return $id;
    }

    /**
     * Le réglage publié sur une ligne de plan ; il doit réussir.
     *
     * @param array<string, mixed> $body
     *
     * @return int le code de réponse
     */
    private function putLine(string $route, string $lineId, array $body): int
    {
        $this->client->request('PUT', '/api/' . $route . '/' . $lineId, [], [], [...$this->headers(), 'CONTENT_TYPE' => 'application/ld+json'], json_encode($body, \JSON_THROW_ON_ERROR));
        $code = $this->client->getResponse()->getStatusCode();
        self::assertSame(200, $code, 'la publication réussit : ' . substr((string) $this->client->getResponse()->getContent(), 0, 300));

        return $code;
    }

    /**
     * Les lignes des vacances, lues par la route du plan.
     *
     * @return list<array<string, mixed>>
     */
    private function linesOf(string $route): array
    {
        $this->client->request('GET', '/api/' . $route . '?schedulePlanId=' . $this->holiday, [], [], $this->headers());
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($json);
        $rows = \is_array($json['member'] ?? null) ? $json['member'] : $json;

        return array_values(array_filter($rows, \is_array(...)));
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user),
            'HTTP_X-Season-Id' => $this->season->getId(),
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ];
    }
}
