<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ImplicitRuleKey;
use App\Enum\SeasonStatus;
use App\Repository\ImplicitRuleSettingRepository;
use App\Service\ImplicitRuleResolver;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SeasonResolver;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StoresTravelRuleTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (lot 9, PR 3, ligne 17 du plan) : la règle de trajet est rangée parmi les réglages de bien-être (la ligne
 * `travelTime` de `implicit_rule_setting`, hors de `ImplicitRuleKey`), et ces réglages ne la voient jamais : ni la liste
 * servie, ni leur route, ni le Récap, ni la naissance d'un plan. Chaque plan de période lit sa propre ligne de trajet,
 * jamais celle de la saison (décision du fondateur, 2026-11-28 : chaque planning dans sa bulle). Le bloc de bien-être envoyé au moteur reste à ses clés : `CrossStack/ImplicitRulePayloadParityTest`, vert sans
 * modification. Ce qu'émet la ligne de trajet : `CrossStack/VenueTravelTimePayloadParityTest`.
 */
#[Group('integration')]
final class TravelRuleStorageTest extends WebTestCase
{
    use ProvisionsPeriodPlanTrait;
    use StoresTravelRuleTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** La liste des réglages de bien-être, du planning de saison comme d'un plan de période, ne sert pas la ligne de trajet. */
    public function testTheServedWellbeingListNeverCarriesTheTravelLine(): void
    {
        [$user, $club, $season, $seasonPlan] = $this->seed();
        $christmas = $this->christmasPlan($club, $season);
        $this->storeTravelRule($this->em->getConnection(), $club->getId(), $season->getId(), $seasonPlan, 'HARD', 10, 15);
        $this->storeTravelRule($this->em->getConnection(), $club->getId(), $season->getId(), $christmas, 'OFF');

        foreach (['/api/implicit_rule_settings?schedulePlanId=' . $seasonPlan => 'planning de saison', '/api/implicit_rule_settings?schedulePlanId=' . $christmas => 'vacances'] as $uri => $plan) {
            $this->client->request('GET', $uri, [], [], $this->authHeaders($user));
            self::assertResponseIsSuccessful(\sprintf('la liste de bien-être (%s) se lit', $plan));
            self::assertSame($this->wellbeingKeys(), $this->servedRuleKeys(), \sprintf('la liste de bien-être (%s) sert ses règles, jamais la ligne de trajet', $plan));
        }
    }

    /** La route d'une règle de bien-être ne lit, n'écrit ni ne réinitialise la ligne de trajet : 404, et la ligne ne bouge pas. */
    public function testTheWellbeingRouteNeverReachesTheTravelLine(): void
    {
        [$user, $club, $season, $seasonPlan] = $this->seed();
        $this->storeTravelRule($this->em->getConnection(), $club->getId(), $season->getId(), $seasonPlan, 'HARD', 10, 15);
        $auth = $this->authHeaders($user);

        $this->client->request('GET', '/api/implicit_rule_settings/travelTime?schedulePlanId=' . $seasonPlan, [], [], $auth);
        self::assertResponseStatusCodeSame(404, 'lecture par la route de bien-être');
        $this->client->request('PUT', '/api/implicit_rule_settings/travelTime', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $seasonPlan, 'intensity' => 'OFF'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(404, 'écriture par la route de bien-être');
        $this->client->request('DELETE', '/api/implicit_rule_settings/travelTime?schedulePlanId=' . $seasonPlan, [], [], $auth);
        self::assertResponseStatusCodeSame(404, 'réinitialisation par la route de bien-être');

        $this->scopeGucToClub($club->getId());
        self::assertSame(['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15], $this->storedTravelRule($this->em->getConnection(), $seasonPlan), 'la ligne de trajet n\'a pas bougé');
    }

    /** Le Récap n'annonce pas un trajet « Ignorée » parmi les règles de bien-être éteintes, et le bloc résolu garde ses clés. */
    public function testTheRecapNeverAnnouncesTheTravelRule(): void
    {
        [, $club, $season, $seasonPlan] = $this->seed();
        $this->storeTravelRule($this->em->getConnection(), $club->getId(), $season->getId(), $seasonPlan, 'OFF');
        $resolver = self::getContainer()->get(ImplicitRuleResolver::class);

        self::assertNotContains('travelTime', $resolver->ignoredRuleKeys($club->getId(), $season->getId(), $seasonPlan), 'le Récap n\'annonce pas le trajet éteint');
        self::assertSame([], array_diff(array_keys($resolver->resolveForPlan($club->getId(), $season->getId(), $seasonPlan)), ImplicitRuleKey::values()), 'le bloc résolu ne porte que des règles de bien-être');
    }

    /**
     * Décision du fondateur (2026-11-28) : chaque planning vit dans sa bulle, rien ne se lit en direct dans la saison.
     * Un plan de période lit sa propre ligne de trajet, jamais celle du planning de saison ; il en porte toujours une
     * (la migration et la naissance la posent) : son absence est un cas impossible, qui lève, jamais un repli sur la
     * saison.
     */
    public function testAPeriodPlanReadsOnlyItsOwnTravelLineAndItsAbsenceRaises(): void
    {
        [, $club, $season, $seasonPlan] = $this->seed();
        $christmas = $this->christmasPlan($club, $season);
        $connection = $this->em->getConnection();
        $this->storeTravelRule($connection, $club->getId(), $season->getId(), $seasonPlan, 'HARD', 10, 15);
        $this->storeTravelRule($connection, $club->getId(), $season->getId(), $christmas, 'PREFERRED');
        $builder = self::getContainer()->get(ScheduleConstraintBuilder::class);

        self::assertSame(['defaultMinutes' => 20, 'intensity' => 'PREFERRED', 'toleranceMinutes' => 20], $builder->travelRuleOf($christmas), 'les vacances lisent leur ligne, pas celle du planning de saison');

        $connection->executeStatement('DELETE FROM implicit_rule_setting WHERE schedule_plan_id = ? AND rule_key = \'travelTime\'', [$christmas]);
        $this->em->clear();
        $this->expectException(LogicException::class);
        $builder->travelRuleOf($christmas);
    }

    /**
     * Bulle, PR 3b (ligne 31, ADR-0008) : un plan de période sans ligne de bien-être lève à la lecture de ses règles, il ne
     * suit plus le planning de saison ; le planning de saison sans ligne garde ses défauts. Témoin : avec ses lignes, les
     * vacances lisent les leurs.
     */
    public function testAPeriodPlanWithoutWellbeingLinesRaisesInsteadOfFollowingTheSeason(): void
    {
        [, $club, $season, $seasonPlan] = $this->seed();
        $christmas = $this->christmasPlan($club, $season);
        $resolver = self::getContainer()->get(ImplicitRuleResolver::class);
        self::assertNotSame([], $resolver->resolveForPlan($club->getId(), $season->getId(), $christmas), 'témoin : les vacances nées lisent leurs lignes de bien-être');
        $connection = $this->em->getConnection();
        $connection->executeStatement('DELETE FROM implicit_rule_setting WHERE schedule_plan_id IN (?, ?) AND rule_key <> \'travelTime\'', [$christmas, $seasonPlan]);
        $this->em->clear();
        self::assertNotSame([], $resolver->resolveForPlan($club->getId(), $season->getId(), $seasonPlan), 'le planning de saison sans ligne garde ses défauts');

        $this->expectException(LogicException::class);
        $resolver->resolveForPlan($club->getId(), $season->getId(), $christmas);
    }

    /**
     * Un plan né reçoit ses lignes de bien-être, toutes, et une ligne de trajet aux valeurs du planning de saison ; un
     * plan qui ne porte que sa ligne de trajet reçoit quand même ses lignes de bien-être à leur matérialisation.
     */
    public function testABornPlanGetsAllItsWellbeingLinesAndOneTravelLineAtTheSeasonValues(): void
    {
        [, $club, $season, $seasonPlan] = $this->seed();
        $this->storeTravelRule($this->em->getConnection(), $club->getId(), $season->getId(), $seasonPlan, 'HARD', 10, 15);

        $christmas = $this->christmasPlan($club, $season);

        $connection = $this->em->getConnection();
        self::assertSame(\count(ImplicitRuleKey::cases()), $this->wellbeingLineCount($christmas), 'le plan né porte toutes ses lignes de bien-être');
        self::assertSame(['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15], $this->storedTravelRule($connection, $christmas), 'le plan né porte la règle de trajet du planning de saison');

        $connection->executeStatement('DELETE FROM implicit_rule_setting WHERE schedule_plan_id = ? AND rule_key <> \'travelTime\'', [$christmas]);
        self::getContainer()->get(ImplicitRuleSettingRepository::class)->materializeForPlan($club->getId(), $season->getId(), $christmas);
        self::assertSame(\count(ImplicitRuleKey::cases()), $this->wellbeingLineCount($christmas), 'la ligne de trajet ne compte pas pour une ligne de bien-être : elles sont matérialisées');
        self::assertSame(['intensity' => 'HARD', 'toleranceMinutes' => 10, 'defaultMinutes' => 15], $this->storedTravelRule($connection, $christmas), 'la ligne de trajet reste seule et intacte');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return list<string> les clés de bien-être, triées */
    private function wellbeingKeys(): array
    {
        $keys = ImplicitRuleKey::values();
        sort($keys);

        return $keys;
    }

    private function wellbeingLineCount(string $planId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM implicit_rule_setting WHERE schedule_plan_id = ? AND rule_key <> \'travelTime\'', [$planId]);
    }

    /** @return list<string> les clés de la liste servie, triées */
    private function servedRuleKeys(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $keys = array_map(static fn (array $rule): string => (string) $rule['ruleKey'], $data['member'] ?? []);
        sort($keys);

        return $keys;
    }

    /** Des vacances de Noël de la saison et leur plan, né comme en production (`provisionPeriodPlan`). */
    private function christmasPlan(Club $club, Season $season): string
    {
        $this->scopeGucToClub($club->getId());
        $year = (int) $season->getStartDate()->format('Y');
        $entry = new CalendarEntry;
        $entry->setClubId($club->getId());
        $entry->setSeasonId($season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::HOLIDAY);
        $entry->setTitle('Vacances de Noël');
        $entry->setStartDate(new DateTimeImmutable($year . '-12-21'));
        $entry->setEndDate(new DateTimeImmutable($year . '-12-27'));
        $this->em->persist($entry);

        return $this->planIdOf($entry);
    }

    /** @return array{0: User, 1: Club, 2: Season, 3: string} le gestionnaire, son club, la saison en cours et son plan de saison */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('Trajet rangé ' . $uid)->setSlug('trajet-range-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')
            ->setOnboardingCompleted(true)->setFfbbClubCode('TRS' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);
        $user = new User;
        $user->setEmail('trajet-range-' . $uid . '@test.com');
        $user->setFirstName('T');
        $user->setLastName('R');
        $user->setPasswordHash(self::getContainer()->get('security.user_password_hasher')->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));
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

        return [$user, $club, $season, SeasonPlanOf::id(self::getContainer(), $season->getId())];
    }

    /** @return array{HTTP_AUTHORIZATION: string} */
    private function authHeaders(User $user): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($user)];
    }
}
