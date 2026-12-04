<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\CoachWish;
use App\Entity\Constraint;
use App\Entity\PlanTeam;
use App\Entity\Schedule;
use App\Entity\SchedulePlan;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\EngineRequestComposer;
use App\Tests\ConfirmsStrongDeletionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Throwable;

/**
 * Promesse (chantier « Les plannings dans leur bulle », PR 3b, ligne 34 du plan, ADR-0008 décision 7) : « Garder ses
 * créneaux de saison » retient une PHOTO, prise à la création de la règle — les séances de l'équipe dans la version du
 * planning de saison en vigueur ce jour-là, une par (jour, heure), avec leur gymnase — et la génération d'une période
 * émet cette photo, plus jamais les séances du planning de saison relues au moment de générer.
 *
 * Forme figée de la photo, rangée par le serveur seul dans le réglage de la règle :
 * `{takenOn: 'AAAA-MM-JJ' (jour du club), seasonSlots: [{slotId, dayOfWeek, startTime: 'HH:MM:SS', venueId}]}`, dans
 * l'ordre des identifiants de séance. Émission : `socleReferenceAssignments[] = {teamId, dayOfWeek, startTime, venueId,
 * keep: true}`, liste vide = clé absente.
 *
 * Angle voulu (sensible : sémantique des contraintes) : la promesse de bout en bout est le scénario de
 * `features/voeux-des-coachs.feature` (ligne 33) ; l'émission par le vrai handler, régime « garder », est gardée par
 * `CrossStack/SocleReferencePayloadParityTest` ; ce test prouve les cas de la photo.
 *
 * Non bloquant (le plan le dit, §12).
 */
#[Group('integration')]
final class SeasonSlotPhotoTest extends WebTestCase
{
    use ConfirmsStrongDeletionTrait;
    use CreatesPeopleAndPlacesTrait;
    use ProvisionsPeriodPlanTrait;
    use TenantGucTrait;

    private const string SPORT_CATEGORY_ID = '11111111-1111-4111-8111-111111111111';

    private const string CONVERSION_COMMAND = 'app:plans:convert-period-rules';

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private User $user;

    private Season $season;

    private string $seasonPlanId;

    private string $venueNorth;

    private string $venueSouth;

    private string $u15;

    private string $u13;

    /** @return iterable<string, array{bool}> */
    public static function nothingToKeep(): iterable
    {
        yield 'équipe sans séance dans le planning de saison en vigueur' => [true];
        yield 'aucun planning de saison en vigueur le jour de la prise' => [false];
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function writesThatKeepThePhoto(): iterable
    {
        yield 'renommer, même équipe renvoyée' => [[['name' => 'U15 : garder le mardi']]];
        yield 'éteindre puis rallumer' => [[['isActive' => false], ['isActive' => true]]];
    }

    /**
     * Prise au transfert d'une doléance, la photo vaut les séances de la version EN VIGUEUR du jour : une séance
     * déplacée dans une version de travail non validée n'y est pas ; la génération de la période l'émet.
     */
    public function testTheTransferTakesTheSessionsOfTheVersionInForceThatDay(): void
    {
        [$v1Slots] = $this->version(1, [['u15', 'north', 2, '18:00:00']]);
        $this->pointSeasonPlanAt($v1Slots['version']);
        $this->version(2, [['u15', 'north', 4, '18:00:00']]); // version de travail, non validée

        $ruleId = $this->transferKeepWish($this->holiday());

        self::assertEquals(
            ['takenOn' => $this->clubToday(), 'seasonSlots' => [['slotId' => $v1Slots[0], 'dayOfWeek' => 2, 'startTime' => '18:00:00', 'venueId' => $this->venueNorth]]],
            $this->configOf($ruleId),
            'la photo retient le mardi 18:00 de la version en vigueur, pas le jeudi de la version de travail',
        );
    }

    /** Le même horaire porté par deux gymnases n'entre qu'une fois dans la photo : la séance de plus petit identifiant. */
    public function testTheSameTimeInTwoVenuesIsKeptOnce(): void
    {
        [$slots] = $this->version(1, [['u15', 'north', 2, '18:00:00'], ['u15', 'south', 2, '18:00:00']]);
        $this->pointSeasonPlanAt($slots['version']);
        $entry = $this->closure();

        $ruleId = $this->postKeepRule($entry, $this->u15);

        $first = strcmp($slots[0], $slots[1]) < 0 ? 0 : 1;
        self::assertEquals(
            [['slotId' => $slots[$first], 'dayOfWeek' => 2, 'startTime' => '18:00:00', 'venueId' => 0 === $first ? $this->venueNorth : $this->venueSouth]],
            $this->configOf($ruleId)['seasonSlots'] ?? null,
            'un créneau de saison = une entrée, la première dans l\'ordre des identifiants de séance',
        );
    }

    /**
     * Rien à garder : une équipe sans séance dans la version en vigueur, ou aucun planning de saison en vigueur le jour de
     * la prise, reçoit une photo vide ; la règle se crée et la génération de la période n'émet rien.
     */
    #[DataProvider('nothingToKeep')]
    public function testNothingToKeepGivesAnEmptyPhotoAndEmitsNothing(bool $seasonPlanInForce): void
    {
        [$slots] = $this->version(1, [['u13', 'north', 3, '19:00:00']]); // l'équipe U15 n'a aucune séance
        if ($seasonPlanInForce) {
            $this->pointSeasonPlanAt($slots['version']);
        }
        $entry = $this->closure();

        $ruleId = $this->postKeepRule($entry, $this->u15);

        self::assertEquals(['takenOn' => $this->clubToday(), 'seasonSlots' => []], $this->configOf($ruleId), 'photo vide : rien à garder');
        self::assertArrayNotHasKey('socleReferenceAssignments', $this->requestOf($entry), 'une photo vide n\'émet rien au moteur');
    }

    /**
     * Créée par l'API, datée, la règle prend aussi sa photo ; la lecture de la règle la sert, et la génération de la
     * période l'émet avec son gymnase et `keep`.
     */
    public function testARuleCreatedByTheApiDatedTakesItsPhotoAndTheGenerationEmitsIt(): void
    {
        [$slots] = $this->version(1, [['u15', 'north', 2, '18:00:00'], ['u15', 'south', 4, '19:30:00']]);
        $this->pointSeasonPlanAt($slots['version']);
        $entry = $this->closure();

        $ruleId = $this->postKeepRule($entry, $this->u15);

        $expected = [
            ['slotId' => $slots[0], 'dayOfWeek' => 2, 'startTime' => '18:00:00', 'venueId' => $this->venueNorth],
            ['slotId' => $slots[1], 'dayOfWeek' => 4, 'startTime' => '19:30:00', 'venueId' => $this->venueSouth],
        ];
        usort($expected, static fn (array $a, array $b): int => strcmp($a['slotId'], $b['slotId']));
        self::assertEquals(['takenOn' => $this->clubToday(), 'seasonSlots' => $expected], $this->configOf($ruleId));

        $this->client->request('GET', '/api/constraints/' . $ruleId, [], [], $this->bearer());
        self::assertResponseIsSuccessful();
        $served = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertEquals(['takenOn' => $this->clubToday(), 'seasonSlots' => $expected], \is_array($served) ? ($served['config'] ?? null) : null, 'la lecture sert la photo');

        // Le planning de saison change ensuite : la génération émet la photo, pas le nouvel état.
        [$later] = $this->version(2, [['u15', 'north', 5, '20:00:00']]);
        $this->pointSeasonPlanAt($later['version']);
        self::assertSame(
            array_map(fn (array $slot): array => ['teamId' => $this->u15, 'dayOfWeek' => $slot['dayOfWeek'], 'startTime' => $slot['startTime'], 'venueId' => $slot['venueId'], 'keep' => true], $expected),
            $this->requestOf($entry)['socleReferenceAssignments'] ?? null,
            'la demande émet la photo, triée sur l\'identifiant de séance',
        );
    }

    /** Un réglage envoyé par un script est ignoré : seule la photo du serveur est rangée. */
    public function testAConfigSentByAScriptIsIgnored(): void
    {
        [$slots] = $this->version(1, [['u15', 'north', 2, '18:00:00']]);
        $this->pointSeasonPlanAt($slots['version']);
        $entry = $this->closure();

        $ruleId = $this->postKeepRule($entry, $this->u15, [
            'takenOn' => '2020-01-01',
            'seasonSlots' => [['slotId' => 'zzz', 'dayOfWeek' => 7, 'startTime' => '08:00:00', 'venueId' => $this->venueSouth]],
        ]);

        self::assertEquals(
            ['takenOn' => $this->clubToday(), 'seasonSlots' => [['slotId' => $slots[0], 'dayOfWeek' => 2, 'startTime' => '18:00:00', 'venueId' => $this->venueNorth]]],
            $this->configOf($ruleId),
            'le réglage forgé n\'entre pas : la photo est celle du serveur',
        );
    }

    /** Changer l'équipe visée reprend la photo, sur la version en vigueur du jour de l'écriture. */
    public function testChangingTheTargetTeamRetakesThePhoto(): void
    {
        [$v1] = $this->version(1, [['u15', 'north', 2, '18:00:00'], ['u13', 'north', 3, '17:00:00']]);
        $this->pointSeasonPlanAt($v1['version']);
        $entry = $this->closure();
        $ruleId = $this->postKeepRule($entry, $this->u15);

        [$v2] = $this->version(2, [['u15', 'north', 2, '18:00:00'], ['u13', 'south', 5, '17:30:00']]);
        $this->pointSeasonPlanAt($v2['version']);

        $this->putKeepRule($ruleId, $entry, ['scopeTargetId' => $this->u13]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        self::assertEquals(
            ['takenOn' => $this->clubToday(), 'seasonSlots' => [['slotId' => $v2[1], 'dayOfWeek' => 5, 'startTime' => '17:30:00', 'venueId' => $this->venueSouth]]],
            $this->configOf($ruleId),
            'la photo est reprise pour la nouvelle équipe, sur la version en vigueur ce jour-là',
        );
    }

    /**
     * Renommer la règle (même équipe renvoyée), ou l'éteindre puis la rallumer, garde la photo : ni ses créneaux ni sa
     * date ne bougent, même si le planning de saison a changé depuis.
     *
     * @param list<array<string, mixed>> $writes
     */
    #[DataProvider('writesThatKeepThePhoto')]
    public function testAWriteThatKeepsTheTargetKeepsThePhoto(array $writes): void
    {
        [$v1] = $this->version(1, [['u15', 'north', 2, '18:00:00']]);
        $this->pointSeasonPlanAt($v1['version']);
        $entry = $this->closure();
        $ruleId = $this->postKeepRule($entry, $this->u15);
        $before = $this->configOf($ruleId);
        self::assertArrayHasKey('seasonSlots', $before, 'témoin : la photo est prise à la création');
        $this->em->getConnection()->executeStatement(
            'UPDATE "constraint" SET config = jsonb_set(config::jsonb, \'{takenOn}\', \'"2025-12-10"\')::json WHERE id = ?',
            [$ruleId],
        ); // pointage : la photo date d'un autre jour que celui de l'écriture

        [$v2] = $this->version(2, [['u15', 'north', 4, '18:00:00']]);
        $this->pointSeasonPlanAt($v2['version']);

        foreach ($writes as $write) {
            $this->putKeepRule($ruleId, $entry, $write + ['scopeTargetId' => $this->u15]);
            self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        }

        self::assertEquals(
            ['takenOn' => '2025-12-10', 'seasonSlots' => $before['seasonSlots']],
            $this->configOf($ruleId),
            'la même équipe renvoyée ne reprend pas la photo',
        );
    }

    /**
     * Le gymnase d'une entrée de la photo est supprimé : la règle et sa photo restent, cette entrée n'est plus émise, les
     * autres le sont, et la demande se construit.
     */
    public function testADeletedVenueOfThePhotoIsNotEmittedAndTheRequestBuilds(): void
    {
        [$slots] = $this->version(1, [['u15', 'north', 2, '18:00:00'], ['u15', 'south', 4, '19:30:00']]);
        $this->pointSeasonPlanAt($slots['version']);
        $entry = $this->closure();
        $ruleId = $this->postKeepRule($entry, $this->u15);

        $this->client->request('DELETE', '/api/venues/' . $this->venueNorth . $this->confirmQueryFor($this->client, 'venues', $this->venueNorth, $this->bearer()), [], [], $this->bearer());
        self::assertResponseStatusCodeSame(204, (string) $this->client->getResponse()->getContent());

        $photo = $this->configOf($ruleId)['seasonSlots'] ?? null;
        self::assertIsArray($photo, 'la règle survit à la suppression du gymnase qu\'elle nomme');
        self::assertContains($this->venueNorth, array_column($photo, 'venueId'), 'le gymnase supprimé reste nommé dans la photo');
        self::assertSame(
            [['teamId' => $this->u15, 'dayOfWeek' => 4, 'startTime' => '19:30:00', 'venueId' => $this->venueSouth, 'keep' => true]],
            $this->requestOf($entry)['socleReferenceAssignments'] ?? null,
            'seule l\'entrée dont le gymnase existe encore part au moteur',
        );
    }

    /** Une équipe écartée de la période : sa photo n'émet rien. */
    public function testATeamLeftOutOfThePeriodEmitsNothing(): void
    {
        [$slots] = $this->version(1, [['u15', 'north', 2, '18:00:00']]);
        $this->pointSeasonPlanAt($slots['version']);
        $entry = $this->closure();
        $ruleId = $this->postKeepRule($entry, $this->u15);
        self::assertNotSame([], $this->configOf($ruleId)['seasonSlots'] ?? [], 'témoin : la photo a un créneau à garder');

        $line = $this->em->getRepository(PlanTeam::class)->findOneBy(['schedulePlanId' => $this->planIdOf($entry), 'teamId' => $this->u15]);
        self::assertInstanceOf(PlanTeam::class, $line);
        $line->setParticipating(false);
        $this->em->flush();

        $request = $this->requestOf($entry);
        self::assertNotContains($this->u15, array_column($request['teams'] ?? [], 'id'), 'témoin : U15 est écartée de la période');
        self::assertArrayNotHasKey('socleReferenceAssignments', $request, 'une équipe hors de la demande n\'est jamais référencée');
    }

    /** Une règle « garder ses créneaux » sans photo (base non convertie) : la demande lève en nommant la commande. */
    public function testARuleWithoutPhotoFailsTheRequestNamingTheCommand(): void
    {
        [$slots] = $this->version(1, [['u15', 'north', 2, '18:00:00']]);
        $this->pointSeasonPlanAt($slots['version']);
        $entry = $this->closure();
        $this->em->persist(
            (new Constraint)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId($this->seasonPlanId)
                ->setCalendarEntryId($entry->getId())->setName('Garder les créneaux de saison')->setScope(ConstraintScope::TEAM)
                ->setScopeTargetId($this->u15)->setFamily(ConstraintFamily::SEASON_SLOTS)->setRuleType(RuleIntensity::PREFERRED)->setConfig([]),
        );
        $this->em->flush();

        $failure = null;
        try {
            $this->requestOf($entry);
        } catch (Throwable $raised) {
            $failure = $raised;
        }
        self::assertInstanceOf(Throwable::class, $failure, 'une règle sans photo ne doit pas partir en silence au moteur');
        self::assertStringContainsString(self::CONVERSION_COMMAND, $failure->getMessage(), 'le message nomme la commande de conversion');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get('security.user_password_hasher');
        $uid = uniqid('', true);

        $this->club = (new Club)->setName('Photo ' . $uid)->setSlug('photo-' . $uid)->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);
        $this->user = (new User)->setEmail('photo' . $uid . '@test.com')->setFirstName('P')->setLastName('H');
        $this->user->setPasswordHash($hasher->hashPassword($this->user, 'Password123!'));
        $this->em->persist($this->user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($this->user->getId())->setRole('admin')->setIsActive(true));
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        $this->em->flush();
        $this->seasonPlanId = SeasonPlanOf::id($container, $this->season->getId());

        $north = $this->newVenue($this->club->getId(), $this->season->getId(), 'Gymnase Nord')->setCanSplit(false);
        $south = $this->newVenue($this->club->getId(), $this->season->getId(), 'Gymnase Sud')->setCanSplit(false);
        $this->em->flush();
        $this->venueNorth = $north->getId();
        $this->venueSouth = $south->getId();
        $this->u15 = $this->team('U15', 1);
        $this->u13 = $this->team('U13', 2);
    }

    private function team(string $name, int $tierId): string
    {
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId(self::SPORT_CATEGORY_ID)->setPriorityTierId($tierId)->setName($name);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->season->getId());
        $this->em->flush();

        return $team->getId();
    }

    /**
     * Une version terminée du planning de saison et ses séances ; rend les identifiants de séance dans l'ordre donné, et
     * la version sous la clé `version`.
     *
     * @param list<array{string, string, int, string}> $sessions [équipe, gymnase, jour, heure]
     *
     * @return array{0: array<int|string, string>}
     */
    private function version(int $number, array $sessions): array
    {
        $schedule = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId($this->seasonPlanId)->setName('V' . $number)->setStatus(ScheduleStatus::COMPLETED)->setVersionNumber($number);
        $this->em->persist($schedule);
        $this->em->flush();

        $ids = ['version' => $schedule->getId()];
        foreach ($sessions as $i => [$team, $venue, $day, $time]) {
            $slot = (new ScheduleSlotTemplate)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setScheduleId($schedule->getId())->setTeamId('u15' === $team ? $this->u15 : $this->u13)
                ->setVenueId('north' === $venue ? $this->venueNorth : $this->venueSouth)
                ->setDayOfWeek($day)->setStartTime(new DateTimeImmutable($time))->setDurationMinutes(90);
            $this->em->persist($slot);
            $this->em->flush();
            $ids[$i] = $slot->getId();
        }

        return [$ids];
    }

    /** Le planning de saison en vigueur : sa version choisie (le geste « Valider » en production). */
    private function pointSeasonPlanAt(string $scheduleId): void
    {
        $plan = $this->em->getRepository(SchedulePlan::class)->find($this->seasonPlanId);
        self::assertInstanceOf(SchedulePlan::class, $plan);
        $plan->setChosenScheduleId($scheduleId);
        $this->em->flush();
        SeasonPlanOf::keepTheSeasonInForce(self::getContainer(), $this->season->getId());
    }

    private function closure(): CalendarEntry
    {
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::CLOSURE)->setTitle('Fermeture de mai')
            ->setStartDate(new DateTimeImmutable('2026-05-04'))->setEndDate(new DateTimeImmutable('2026-05-10'));
        $this->em->persist($entry);
        $this->planIdOf($entry);

        return $entry;
    }

    /** Des vacances de février et leur plan, nés du geste. */
    private function holiday(): CalendarEntry
    {
        $mother = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances de février')
            ->setStartDate(new DateTimeImmutable('2026-02-16'))->setEndDate(new DateTimeImmutable('2026-03-01'));
        $this->em->persist($mother);

        $this->planIdOf($mother);

        return $mother;
    }

    /** Le geste « Transférer au planning » d'une doléance qui demande à garder ses créneaux ; rend la règle créée. */
    private function transferKeepWish(CalendarEntry $mother): string
    {
        $coach = $this->newCoach($this->club->getId(), $this->season->getId(), 'Lou', 'Martin');
        $this->em->flush();
        $wish = (new CoachWish)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setCalendarEntryId($mother->getId())->setWeekStart(new DateTimeImmutable('2026-02-16'))
            ->setTeamId($this->u15)->setCoachId($coach->getId())->setSlotsWanted(2)->setKeepSeasonSlots(true);
        $this->em->persist($wish);
        $this->em->flush();

        $this->client->request('POST', '/api/coach-wishes/transfer', [], [], $this->bearer(), json_encode(['wishIds' => [$wish->getId()]], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        $ruleId = $this->em->getConnection()->fetchOne(
            'SELECT id FROM "constraint" WHERE source_occurrence_id = ? AND family = ?',
            [$wish->getId(), ConstraintFamily::SEASON_SLOTS->value],
        );
        self::assertIsString($ruleId, 'le transfert crée la règle « garder ses créneaux »');

        return $ruleId;
    }

    /**
     * POST /api/constraints d'une règle « garder ses créneaux », datée sur l'entrée ; rend son identifiant.
     *
     * @param array<string, mixed>|null $config
     */
    private function postKeepRule(CalendarEntry $entry, string $teamId, ?array $config = null): string
    {
        $body = [
            'name' => 'Garder les créneaux de saison',
            'scope' => 'TEAM',
            'scopeTargetId' => $teamId,
            'family' => 'SEASON_SLOTS',
            'ruleType' => 'PREFERRED',
            'calendarEntryId' => $entry->getId(),
        ];
        if (null !== $config) {
            $body['config'] = $config;
        }
        $this->client->request('POST', '/api/constraints', [], [], $this->bearer(), json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $id = json_decode((string) $this->client->getResponse()->getContent(), true)['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /**
     * PUT /api/constraints/{id} d'une règle « garder ses créneaux » (le DTO exige nom, portée, famille, intensité) ;
     * l'entrée datée est renvoyée telle quelle.
     *
     * @param array<string, mixed> $changes
     */
    private function putKeepRule(string $ruleId, CalendarEntry $entry, array $changes): void
    {
        $this->client->request('PUT', '/api/constraints/' . $ruleId, [], [], $this->bearer(), json_encode($changes + [
            'name' => 'Garder les créneaux de saison',
            'scope' => 'TEAM',
            'family' => 'SEASON_SLOTS',
            'ruleType' => 'PREFERRED',
            'calendarEntryId' => $entry->getId(),
        ], \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> le réglage rangé, lu en base */
    private function configOf(string $ruleId): array
    {
        $this->scopeGucToClub($this->club->getId());
        $raw = $this->em->getConnection()->fetchOne('SELECT config FROM "constraint" WHERE id = ?', [$ruleId]);
        self::assertIsString($raw, 'la règle existe');
        $config = json_decode($raw, true);
        self::assertIsArray($config);

        return $config;
    }

    /**
     * La demande au moteur d'une génération pleine de la période (une version en attente de son plan), composée comme le
     * handler la compose.
     *
     * @return array<string, mixed>
     */
    private function requestOf(CalendarEntry $entry): array
    {
        $this->scopeGucToClub($this->club->getId());
        $target = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId($this->planIdOf($entry))->setName('Période')->setStatus(ScheduleStatus::PENDING)->setVersionNumber(1);
        $this->em->persist($target);
        $this->em->flush();
        $this->em->clear();
        $pool = self::getContainer()->get('cache.schedule');
        if ($pool instanceof CacheItemPoolInterface) {
            $pool->clear();
        }
        $this->scopeGucToClub($this->club->getId());
        $reloaded = $this->em->getRepository(Schedule::class)->find($target->getId());
        self::assertInstanceOf(Schedule::class, $reloaded);

        return self::getContainer()->get(EngineRequestComposer::class)->compose($reloaded, null, null)->input;
    }

    private function clubToday(): string
    {
        return self::getContainer()->get(ClockInterface::class)->now()->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d');
    }

    /** @return array<string, string> */
    private function bearer(): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user),
            'HTTP_X-Season-Id' => $this->season->getId(),
            'CONTENT_TYPE' => 'application/ld+json',
        ];
    }
}
