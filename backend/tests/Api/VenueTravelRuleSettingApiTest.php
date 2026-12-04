<?php

declare(strict_types=1);

namespace App\Tests\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Season;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\SeasonStatus;
use App\Service\SeasonResolver;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\StoresTravelRuleTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * La porte API du levier d'intensité de la règle « Trajet entre gymnases » (P2-53 RMM-8 PR-4).
 *
 * SINGLETON par club+saison, identifiant fixe `travelTime` : GET résout (défauts PREFERRED /
 * tolérance 20 / défaut 20, `isDefault=true`), PUT upserte (cran OFF|PREFERRED|HARD + battement
 * toléré 0-60 + temps par défaut 1-120), une valeur inconnue ou hors bornes est refusée 422 — le mot du
 * moteur `MANDATORY` compris (lot 9, PR 2 : un seul vocabulaire, `HARD` traduit à l'émission). Les
 * gardes management (403) et saison archivée (409) sont portées par les blocages `ManagementRoleTest`
 * / `SeasonReadonlyTest` (idiome partagé des processors).
 *
 * Lot 9, PR 3 : la règle se range plan par plan (`schedulePlanId` dans le corps du PUT, en paramètre du GET). Tests
 * d'abus, bloquants (step `Blocking suite` de `ci.yml`, `docs/testing/blocking-tests.md`) : le plan d'un autre club,
 * un Membre, une saison archivée, des minutes hors bornes visant un plan de période. Ce que voit le gestionnaire, plan
 * par plan : `plan-de-periode-en-overlay.feature` (« Chaque plan a sa règle de trajet entre gymnases »).
 */
#[Group('phase1')]
#[Group('integration')]
final class VenueTravelRuleSettingApiTest extends WebTestCase
{
    use ProvisionsPeriodPlanTrait;
    use StoresTravelRuleTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /** @var array<string, string> le plan de saison du club de chaque utilisateur semé */
    private array $seasonPlans = [];

    public function testGetResolvesTheDefaultPreferredWhenNothingStored(): void
    {
        [$user] = $this->seed();

        $this->client->request('GET', '/api/venue_travel_rule_settings/travelTime?schedulePlanId=' . $this->planOf($user), [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(200);

        $body = $this->body();
        self::assertSame('PREFERRED', $body['intensity'], 'sans réglage : le défaut PREFERRED');
        self::assertSame(20, $body['toleranceMinutes'], 'défaut battement toléré 20');
        self::assertSame(20, $body['defaultMinutes'], 'défaut temps par défaut 20');
        self::assertTrue($body['isDefault']);
    }

    public function testOffIsAcceptedAndReflected(): void
    {
        [$user] = $this->seed();
        $auth = $this->authHeaders($user);

        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $this->planOf($user), 'intensity' => 'OFF'], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertSame('OFF', $this->body()['intensity'], 'OFF « Inactive » est un cran valide (décision fondateur 2026-09-30)');
    }

    public function testUpsertToleranceAndDefaultMinutes(): void
    {
        [$user] = $this->seed();
        $auth = $this->authHeaders($user);

        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $this->planOf($user), 'intensity' => 'PREFERRED', 'toleranceMinutes' => 5, 'defaultMinutes' => 45], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $body = $this->body();
        self::assertSame(5, $body['toleranceMinutes']);
        self::assertSame(45, $body['defaultMinutes']);

        $this->client->request('GET', '/api/venue_travel_rule_settings/travelTime?schedulePlanId=' . $this->planOf($user), [], [], $auth);
        $body = $this->body();
        self::assertSame(5, $body['toleranceMinutes'], 'le GET reflète le battement toléré stocké');
        self::assertSame(45, $body['defaultMinutes'], 'le GET reflète le temps par défaut stocké');
    }

    public function testOutOfBoundsToleranceOrDefaultIs422(): void
    {
        [$user] = $this->seed();
        $auth = $this->authHeaders($user);

        // Battement toléré 0-60, temps par défaut 1-120 : hors bornes ⇒ 422.
        foreach ([['toleranceMinutes' => 61], ['toleranceMinutes' => -1], ['defaultMinutes' => 0], ['defaultMinutes' => 121]] as $bad) {
            $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $this->planOf($user), 'intensity' => 'PREFERRED'] + $bad, \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(422, \sprintf('hors bornes : %s', json_encode($bad)));
        }
    }

    /** « Obligatoire » s'écrit `HARD` et se relit `HARD` (lot 9, PR 2, ligne 9 du plan ; jumeau passerelle : `RuleIntensityTest`). */
    public function testUpsertHardAndGetReflectsIt(): void
    {
        [$user] = $this->seed();
        $auth = $this->authHeaders($user);

        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $this->planOf($user), 'intensity' => 'HARD'], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        self::assertSame('HARD', $this->body()['intensity']);

        $this->client->request('GET', '/api/venue_travel_rule_settings/travelTime?schedulePlanId=' . $this->planOf($user), [], [], $auth);
        $body = $this->body();
        self::assertSame('HARD', $body['intensity'], 'le GET reflète le levier stocké');
        self::assertFalse($body['isDefault']);
    }

    public function testUpsertPreferredAfterHardReturnsToPreferred(): void
    {
        [$user] = $this->seed();
        $auth = $this->authHeaders($user);

        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $this->planOf($user), 'intensity' => 'HARD'], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        // Repasser à Préféré : le même singleton est mis à jour (pas une seconde ligne).
        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $this->planOf($user), 'intensity' => 'PREFERRED'], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/api/venue_travel_rule_settings/travelTime?schedulePlanId=' . $this->planOf($user), [], [], $auth);
        self::assertSame('PREFERRED', $this->body()['intensity']);
    }

    /**
     * Le mot du moteur `MANDATORY` n'est plus un cran de trajet (lot 9, PR 2, ligne 9 du plan : `HARD` seul dit
     * « Obligatoire ») : refusé 422, comme toute chaîne inconnue.
     */
    public function testTheEngineWordMandatoryIs422(): void
    {
        [$user] = $this->seed();

        foreach (['MANDATORY', 'nope', 'preferred'] as $bad) {
            $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $this->planOf($user), 'intensity' => $bad], \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(422, \sprintf('« %s » n’est pas une intensité de trajet valide', $bad));
        }
    }

    public function testAnUnknownRuleKeyIs404NeverAnAlias(): void
    {
        // Revue sécurité 2026-08-26 (F-1) : toute clé ≠ travelTime fait 404 — en
        // lecture ET en écriture. Sans la garde, « nonsense » aliasait le réglage
        // réel (écriture comprise) et l'OpenAPI mentait sur l'identifiant.
        [$user] = $this->seed();

        $this->client->request('GET', '/api/venue_travel_rule_settings/nonsense', [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(404, 'lecture sur clé inconnue → 404');

        $this->client->request('PUT', '/api/venue_travel_rule_settings/nonsense', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $this->planOf($user), 'intensity' => 'HARD'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(404, 'écriture sur clé inconnue → 404, jamais un alias');

        // Et le réglage réel n'a PAS bougé : toujours le défaut.
        $this->client->request('GET', '/api/venue_travel_rule_settings/travelTime?schedulePlanId=' . $this->planOf($user), [], [], $this->authHeaders($user));
        self::assertResponseIsSuccessful();
        self::assertSame('PREFERRED', $this->body()['intensity'], 'le PUT aliasé n\'a rien écrit');
    }

    /**
     * Lot 9, PR 3 (ligne 20 du plan), abus : le plan d'un autre club est refusé exactement comme un plan inconnu (422,
     * même corps : son existence ne se devine pas), et sa règle de trajet ne bouge pas ; lu par `?schedulePlanId=`, il
     * ne sert jamais la règle de l'autre club ; un identifiant mal formé en lecture rend 400.
     */
    public function testAPlanOfAnotherClubIsRefusedLikeAnUnknownPlan(): void
    {
        [$otherUser, $otherClub, $otherSeason] = $this->seed();
        $otherPlan = $this->christmasPlan($otherClub, $otherSeason);
        $this->storeTravelRule($this->em->getConnection(), $otherClub->getId(), $otherSeason->getId(), $otherPlan, 'HARD', 7, 33);
        [$user] = $this->seed();
        $auth = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];

        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth, json_encode(['schedulePlanId' => $otherPlan, 'intensity' => 'OFF'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'le plan d\'un autre club est refusé');
        $foreign = $this->errorBody();
        // Un plan inconnu : même refus, même corps.
        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth, json_encode(['schedulePlanId' => 'deadbeef-0000-4000-8000-000000000001', 'intensity' => 'OFF'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'un plan inconnu est refusé');
        self::assertSame($this->errorBody(), $foreign, 'même réponse pour le plan d\'un autre club et pour un plan inconnu');
        // Lot 6, PR 8c (contrat §5) : un plan vide (une chaîne vide passe `Assert\Uuid`) n'est plus un plan inconnu,
        // c'est un plan absent — 422 « Le planning visé est obligatoire. », jamais un 500.
        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth, json_encode(['schedulePlanId' => '', 'intensity' => 'OFF'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422, 'un plan vide est refusé');
        self::assertStringContainsString('Le planning visé est obligatoire.', (string) json_encode($this->errorBody(), \JSON_UNESCAPED_UNICODE), 'le refus d\'un plan vide nomme sa cause');

        $this->client->request('GET', '/api/venue_travel_rule_settings/travelTime?schedulePlanId=' . $otherPlan, [], [], $this->authHeaders($user));
        $read = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertFalse(
            200 === $this->client->getResponse()->getStatusCode() && \is_array($read) && 'HARD' === ($read['intensity'] ?? null) && 7 === ($read['toleranceMinutes'] ?? null) && 33 === ($read['defaultMinutes'] ?? null),
            'la règle de trajet d\'un autre club ne se lit jamais par son plan',
        );
        // La RLS et le filtre tenant cachent déjà la ligne : le 404 est ce que la garde du fournisseur ajoute (sans
        // elle, la lecture d'un plan invisible tomberait sur le « cas impossible » et répondrait 500).
        self::assertResponseStatusCodeSame(404, 'le plan d\'un autre club ne se lit pas : 404');
        $foreignRead = $this->errorBody();
        $this->client->request('GET', '/api/venue_travel_rule_settings/travelTime?schedulePlanId=deadbeef-0000-4000-8000-000000000001', [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(404, 'un plan inconnu ne se lit pas : 404');
        self::assertSame($this->errorBody(), $foreignRead, 'même réponse en lecture pour le plan d\'un autre club et pour un plan inconnu');

        $this->client->request('GET', '/api/venue_travel_rule_settings/travelTime?schedulePlanId=nope', [], [], $this->authHeaders($user));
        self::assertResponseStatusCodeSame(400, 'un identifiant de plan mal formé en lecture rend 400, jamais un 500');

        $this->scopeGucToClub($otherClub->getId());
        self::assertSame(['intensity' => 'HARD', 'toleranceMinutes' => 7, 'defaultMinutes' => 33], $this->storedTravelRule($this->em->getConnection(), $otherPlan), 'la règle de l\'autre club n\'a pas bougé');
        self::assertNotSame('', $otherUser->getId());
    }

    /** Lot 9, PR 3 (ligne 20 du plan), abus : un Membre ne règle pas le trajet d'un plan de période (403), qui ne bouge pas. */
    public function testAMemberCannotSetTheTravelRuleOfAPeriodPlan(): void
    {
        [, $club, $season] = $this->seed();
        $plan = $this->christmasPlan($club, $season);
        $before = $this->storedTravelRule($this->em->getConnection(), $plan);
        $member = $this->addUser($club, 'member');

        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $this->authHeaders($member) + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $plan, 'intensity' => 'HARD'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);

        $this->scopeGucToClub($club->getId());
        self::assertSame($before, $this->storedTravelRule($this->em->getConnection(), $plan), 'la règle des vacances n\'a pas bougé');
    }

    /**
     * Lot 9, PR 3 (ligne 20 du plan), abus : le plan de période d'une saison archivée ne se règle pas, qu'on y soit
     * (409) ou qu'on vise son plan depuis la saison en cours (refusé) ; sa règle ne bouge pas.
     */
    public function testThePeriodPlanOfAnArchivedSeasonIsNotWritable(): void
    {
        [$user, $club] = $this->seed();
        $year = SeasonResolver::seasonYear(new DateTimeImmutable('today')) - 1;
        $past = new Season;
        $past->setClubId($club->getId());
        $past->setName($year . '-' . ($year + 1));
        $past->setStartDate(new DateTimeImmutable($year . '-08-01'));
        $past->setEndDate(new DateTimeImmutable(($year + 1) . '-07-15'));
        $past->setStatus(SeasonStatus::ARCHIVED);
        $past->setTransitionData([]);
        $this->em->persist($past);
        $this->em->flush();
        $plan = $this->christmasPlan($club, $past);
        $before = $this->storedTravelRule($this->em->getConnection(), $plan);
        $auth = $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'];
        $body = json_encode(['schedulePlanId' => $plan, 'intensity' => 'HARD'], \JSON_THROW_ON_ERROR);

        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth + ['HTTP_X-Season-Id' => $past->getId()], $body);
        self::assertResponseStatusCodeSame(409, 'dans la saison archivée : 409');

        $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $auth, $body);
        self::assertContains($this->client->getResponse()->getStatusCode(), [409, 422], 'depuis la saison en cours, le plan d\'une saison archivée est refusé');

        $this->scopeGucToClub($club->getId());
        self::assertSame($before, $this->storedTravelRule($this->em->getConnection(), $plan), 'la règle du plan archivé n\'a pas bougé');
    }

    /** Lot 9, PR 3 (ligne 20 du plan) : les bornes valent aussi pour un plan de période (422), dont la règle ne bouge pas. */
    public function testOutOfBoundsMinutesAreRefusedForAPeriodPlanToo(): void
    {
        [$user, $club, $season] = $this->seed();
        $plan = $this->christmasPlan($club, $season);
        $before = $this->storedTravelRule($this->em->getConnection(), $plan);

        foreach ([['toleranceMinutes' => 61], ['defaultMinutes' => 0]] as $bad) {
            $this->client->request('PUT', '/api/venue_travel_rule_settings/travelTime', [], [], $this->authHeaders($user) + ['CONTENT_TYPE' => 'application/json'], json_encode(['schedulePlanId' => $plan, 'intensity' => 'HARD'] + $bad, \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(422, \sprintf('hors bornes pour un plan : %s', json_encode($bad)));
        }

        $this->scopeGucToClub($club->getId());
        self::assertSame($before, $this->storedTravelRule($this->em->getConnection(), $plan), 'la règle des vacances n\'a pas bougé');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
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

    private function addUser(Club $club, string $role): User
    {
        $uid = uniqid('', true);
        $user = new User;
        $user->setEmail('travel-rule-' . $role . '-' . $uid . '@test.com');
        $user->setFirstName('T');
        $user->setLastName('M');
        $user->setPasswordHash(self::getContainer()->get('security.user_password_hasher')->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($user->getId())->setRole($role)->setIsActive(true));
        $this->em->flush();

        return $user;
    }

    /** @return array<mixed> le corps d'une erreur, sans ce qui dit où le code l'a levée */
    private function errorBody(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        unset($body['trace'], $body['hydra:trace']);

        return $body;
    }

    /** @return array{0: User, 1: Club, 2: Season} */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Travel Rule API Club');
        $club->setSlug('travel-rule-api-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('TRA' . strtoupper(substr(md5($uid), 0, 10)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('travel-rule-api-' . $uid . '@test.com');
        $user->setFirstName('T');
        $user->setLastName('R');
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
        // Lot 9, PR 3 : la règle de trajet du planning de saison se range sur son plan, que la saison reçoit ici.
        $this->seasonPlans[$user->getId()] = SeasonPlanOf::id(self::getContainer(), $season->getId());

        return [$user, $club, $season];
    }

    private function planOf(User $user): string
    {
        return $this->seasonPlans[$user->getId()];
    }

    /** @return array{ruleKey: string, intensity: string, toleranceMinutes: int, defaultMinutes: int, isDefault: bool} */
    private function body(): array
    {
        /** @var array{ruleKey: string, intensity: string, toleranceMinutes: int, defaultMinutes: int, isDefault: bool} $data */
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $data;
    }

    /** @return array{HTTP_AUTHORIZATION: string} */
    private function authHeaders(User $user): array
    {
        $token = self::getContainer()->get(JWTTokenManagerInterface::class)->create($user);

        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }
}
