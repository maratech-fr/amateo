<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\User;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\LockLevel;
use App\Enum\LockOrigin;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Plans\PlanStates;
use App\Service\SchedulePlanProvisioner;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * planning-versions (overlay versions) non-regression: a period's overlay
 * follows the SAME version lifecycle as a season plan — validating one version
 * archives its siblings OF THE SAME PERIOD and makes it the active overlay, while
 * leaving other periods' overlays, season plans and the season baseline/socle
 * untouched; an in-flight sibling blocks validation; "reopen" no longer exists
 * (404), a validated period stays in force.
 */
#[Group('phase1')]
#[Group('integration')]
final class OverlayVersionsTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesReferencedStructureTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private KernelBrowser $client;

    private JWTTokenManagerInterface $jwt;

    /** @return iterable<string, array{string}> */
    public static function scopes(): iterable
    {
        yield 'saison' => ['saison'];
        yield 'période' => ['période'];
    }

    public function testValidatingOverlayVersionDeletesSiblingsAndSetsActive(): void
    {
        [$user, $club, $season, $baseline] = $this->seed('OVV1');
        $entry = $this->period($club, $season, 'P1');
        $otherEntry = $this->period($club, $season, 'P2');

        $v1 = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
        $v2 = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
        $this->choosePlanVersion($v1); // V1 validée (active) au départ — lot D-b : « active » = pointeur du plan
        $otherOverlay = $this->overlay($club, $season, $otherEntry, ScheduleStatus::COMPLETED);
        $this->choosePlanVersion($otherOverlay);
        // A SEASON plan version must not be touched by an overlay validation.
        $seasonPlan = $this->seasonPlan($club, $season, ScheduleStatus::COMPLETED);
        $this->em->flush();

        $this->post($user, $club, "/api/schedules/{$v2->getId()}/validate");
        self::assertResponseStatusCodeSame(200);

        $this->em->clear();
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        // The period's plan points at V2, which becomes the active overlay; V1 —
        // the version it no longer points at — is deleted (inv. 1).
        self::assertNull($this->em->getRepository(Schedule::class)->find($v1->getId()), 'the unchosen sibling version is deleted');
        self::assertSame($v2->getId(), $provisioner->chosenOfPeriodPlan($entry->getId()), 'la version validée devient la version active de la période');
        // The OTHER period's overlay is untouched — each period owns its own plan.
        self::assertNotNull($this->em->getRepository(Schedule::class)->find($otherOverlay->getId()));
        self::assertSame($otherOverlay->getId(), $provisioner->chosenOfPeriodPlan($otherEntry->getId()));
        // The season plan is untouched, and its pointer did NOT move.
        self::assertNotNull($this->em->getRepository(Schedule::class)->find($seasonPlan->getId()));
        self::assertSame($baseline->getId(), $this->chosenPlanVersion($season), 'validating an overlay must not move the season plan pointer');
    }

    public function testCreatingAVersionKeepsTheValidatedOverlayActive(): void
    {
        [$user, $club, $season] = $this->seed('OVV4');
        $entry = $this->period($club, $season, 'P');
        $v1 = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
        $this->choosePlanVersion($v1); // V1 validée = active
        $this->em->flush();

        // Creating a new version must NOT un-validate the good V1 (it stays shown
        // while the new draft solves; validating V2 flips the pointer later). lot D-b :
        // « active » = plan.chosenScheduleId, que la création ne touche jamais.
        $this->client->request('POST', '/api/schedules', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->jwt->create($user),
            'CONTENT_TYPE' => 'application/ld+json',
        ], json_encode(['name' => 'V2', 'status' => 'DRAFT', 'schedulePlanId' => self::getContainer()->get(SchedulePlanProvisioner::class)->periodPlanId($entry->getId())], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $v2 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['id'];
        self::assertNotSame($v1->getId(), $v2);

        $this->em->clear();
        self::assertSame($v1->getId(), self::getContainer()->get(SchedulePlanProvisioner::class)->chosenOfPeriodPlan($entry->getId()), 'la version validée reste active pendant que le nouveau brouillon se résout');
    }

    public function testInFlightSiblingOverlayBlocksValidation(): void
    {
        [$user, $club, $season] = $this->seed('OVV2');
        $entry = $this->period($club, $season, 'P');
        $v1 = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
        $this->overlay($club, $season, $entry, ScheduleStatus::GENERATING); // sibling still solving
        $this->em->flush();

        $this->post($user, $club, "/api/schedules/{$v1->getId()}/validate");
        self::assertResponseStatusCodeSame(409, 'a sibling overlay still generating blocks validation');
    }

    /**
     * Lot 6, PR 9, ligne 40 du plan : « Rouvrir » n'existe plus — aucun geste ne vide le pointeur d'une période validée
     * (elle se retravaille : `Security/LoadedVersionIsTheOnlyEditableTest`). L'ancienne route répond 404 et ne touche ni
     * au plan de la période ni à celui de la saison. Jumeau saison : `Security/SeasonPlanInForceTest::testReopenNoLongerExists`.
     */
    public function testReopenNoLongerExistsAndAValidatedPeriodStaysInForce(): void
    {
        [$user, $club, $season, $baseline] = $this->seed('OVV3');
        $entry = $this->period($club, $season, 'P');
        $chosen = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
        $this->em->flush();
        $this->choosePlanVersion($chosen);

        $this->post($user, $club, "/api/schedules/{$chosen->getId()}/reopen");
        self::assertResponseStatusCodeSame(404);

        $this->em->clear();
        self::assertSame($chosen->getId(), self::getContainer()->get(SchedulePlanProvisioner::class)->chosenOfPeriodPlan($entry->getId()), 'la période validée reste en vigueur');
        self::assertSame($baseline->getId(), $this->chosenPlanVersion($season), 'le plan de la saison n\'est pas touché');
    }

    /**
     * Lot 6, PR 9 : seule la version EN VIGUEUR se retravaille, en saison comme en période — « Retravailler » une autre
     * version du plan répond 409, sans copie de travail ni pointeur déplacé. Garde le cas que portait l'ancien
     * `ReopenScheduleTest` (version non pointée → 409). Le geste réussi : `Security/LoadedVersionIsTheOnlyEditableTest`
     * (après « Retravailler », la version en vigueur reste refusée, la copie se modifie) et
     * `features/plan-de-periode-en-overlay.feature` (période retravaillée, régénérée, validée).
     */
    #[DataProvider('scopes')]
    public function testReworkingAVersionThatIsNotInForceIsRefused(string $scope): void
    {
        [$user, $club, $season, $baseline] = $this->seed('OVVRW' . strtoupper(substr($scope, 0, 1)));
        $entry = null;
        if ('saison' === $scope) {
            $inForce = $baseline;
            $other = $this->seasonPlan($club, $season, ScheduleStatus::COMPLETED);
        } else {
            $entry = $this->period($club, $season, 'P');
            $inForce = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
            $other = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
        }
        $this->em->flush();
        if ($entry instanceof CalendarEntry) {
            $this->choosePlanVersion($inForce);
        }
        $planId = $inForce->getSchedulePlanId();
        self::assertIsString($planId);
        // L'autre version porte sa copie d'état, comme toute version générée : sans le refus, « Retravailler » irait au
        // bout (201, une copie de plus) — le test rougit alors sur ses effets, jamais sur une copie d'état absente (500).
        $states = self::getContainer()->get(PlanStates::class);
        $states->store($other, $states->capture($planId));
        $versionsBefore = \count($this->em->getRepository(Schedule::class)->findBy(['schedulePlanId' => $planId]));

        $this->post($user, $club, "/api/schedules/{$other->getId()}/rework");
        $response = $this->client->getResponse();

        $this->em->clear();
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $chosen = $entry instanceof CalendarEntry ? $provisioner->chosenOfPeriodPlan($entry->getId()) : $this->chosenPlanVersion($season);
        self::assertSame($inForce->getId(), $chosen, 'la version en vigueur ne bouge pas');
        self::assertCount($versionsBefore, $this->em->getRepository(Schedule::class)->findBy(['schedulePlanId' => $planId]), 'aucune copie de travail n\'est créée');
        self::assertSame(409, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * V1 (provider) — la collection `/api/schedules` expose `isLockSource` et `hardLockCount` EN
     * BATCH : la version SOURCE du plan (dernière COMPLETED) porte `isLockSource:true` et le compte
     * de ses verrous HARD ; une version antérieure, `false` et 0. Et rien ne fuit d'un AUTRE club :
     * le lot est tenant-filtré, aucune version d'un autre club n'apparaît ni ne gonfle un compte.
     */
    public function testCollectionExposesLockSourceAndHardLockCountBatchedWithoutCrossClubLeak(): void
    {
        [$user, $club, $season] = $this->seed('OVVLOCK');
        $entry = $this->period($club, $season, 'P');
        $older = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
        $source = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED); // créée après → source
        // La SOURCE porte 2 verrous HARD + 1 créneau NONE (résultat de solve, non compté).
        $this->hardLock($source, 'aaaaaaaa-0000-4000-8000-000000000001', 1, '18:00', LockLevel::HARD);
        $this->hardLock($source, 'aaaaaaaa-0000-4000-8000-000000000002', 2, '19:00', LockLevel::HARD);
        $this->hardLock($source, 'aaaaaaaa-0000-4000-8000-000000000003', 3, '20:00', LockLevel::NONE);
        $this->em->flush();

        // Un AUTRE club, avec sa propre version verrouillée : elle ne doit jamais apparaître ni
        // compter dans la réponse du club courant.
        [, $otherClub, $otherSeason] = $this->seed('OVVLEAK');
        $otherEntry = $this->period($otherClub, $otherSeason, 'PX');
        $otherVersion = $this->overlay($otherClub, $otherSeason, $otherEntry, ScheduleStatus::COMPLETED);
        $this->hardLock($otherVersion, 'bbbbbbbb-0000-4000-8000-000000000001', 1, '18:00', LockLevel::HARD);
        $this->em->flush();

        // GET en tant que club courant.
        $this->scopeGucToClub($club->getId());
        $this->client->request('GET', '/api/schedules?seasonId=' . $season->getId(), [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->jwt->create($user),
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
        self::assertResponseStatusCodeSame(200);

        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $members = $body['member'] ?? $body['hydra:member'] ?? $body;
        self::assertIsArray($members);
        $byId = [];
        foreach ($members as $row) {
            self::assertIsArray($row);
            $byId[(string) $row['id']] = $row;
        }

        self::assertArrayHasKey($source->getId(), $byId, 'la version source du club courant est servie');
        self::assertArrayHasKey($older->getId(), $byId);
        self::assertArrayNotHasKey($otherVersion->getId(), $byId, 'aucune version d’un autre club ne fuit dans la collection');

        self::assertTrue($byId[$source->getId()]['isLockSource'], 'la dernière COMPLETED du plan est la source des verrous');
        self::assertSame(2, $byId[$source->getId()]['hardLockCount'], 'hardLockCount compte les seuls verrous HARD (le NONE ne compte pas)');
        self::assertFalse($byId[$older->getId()]['isLockSource'], 'une version antérieure n’est pas la source');
        self::assertSame(0, $byId[$older->getId()]['hardLockCount']);
    }

    /** hardLockCount annonce les verrous du gestionnaire : une réservation réimportée ne compte pas. */
    public function testHardLockCountLeavesReservationsOut(): void
    {
        [$user, $club, $season] = $this->seed('OVVRES');
        $entry = $this->period($club, $season, 'P');
        $version = $this->overlay($club, $season, $entry, ScheduleStatus::COMPLETED);
        $this->hardLock($version, 'aaaaaaaa-0000-4000-8000-000000000001', 1, '18:00', LockLevel::HARD);
        $this->ensureTeamRow('aaaaaaaa-0000-4000-8000-000000000002', $club->getId(), $season->getId());
        $this->ensureVenueRow('aaaaaaaa-0000-4000-8000-00000000000f', $club->getId(), $season->getId());
        $this->em->persist((new ScheduleSlotTemplate)->setClubId($club->getId())->setSeasonId($season->getId())->setScheduleId($version->getId())
            ->setTeamId('aaaaaaaa-0000-4000-8000-000000000002')->setVenueId('aaaaaaaa-0000-4000-8000-00000000000f')->setDayOfWeek(2)
            ->setStartTime(new DateTimeImmutable('19:00'))->setDurationMinutes(90)->setLockLevel(LockLevel::HARD)->setLockOrigin(LockOrigin::RESERVATION));
        $this->em->flush();

        $this->scopeGucToClub($club->getId());
        $this->client->request('GET', '/api/schedules/' . $version->getId(), [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->jwt->create($user),
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseIsSuccessful();
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(1, $body['hardLockCount'] ?? null);
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->jwt = $container->get(JWTTokenManagerInterface::class);
    }

    private function post(User $user, Club $club, string $url): void
    {
        $this->client->request('POST', $url, [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->jwt->create($user),
        ]);
    }

    private function overlay(Club $club, Season $season, CalendarEntry $entry, ScheduleStatus $status): Schedule
    {
        $schedule = (new Schedule)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())
            ->setName('Overlay ' . $status->value)
            ->setStatus($status);
        // lot D : schedule_plan_id NOT NULL — la version ne doit pas être persistée avant
        // d'avoir son plan. linkSeededSchedule pose le plan (né du geste) PUIS persiste.
        // Prod lie de même chaque overlay ; sans plan, la validation (periodEntryIdOf) lèverait.
        $this->linkSeededSchedule($schedule, $entry->getId());

        return $schedule;
    }

    private function hardLock(Schedule $schedule, string $teamId, int $day, string $start, LockLevel $lock): void
    {
        $slot = (new ScheduleSlotTemplate)
            ->setClubId($schedule->getClubId())
            ->setSeasonId($schedule->getSeasonId())
            ->setScheduleId($schedule->getId())
            ->setTeamId($teamId)
            ->setVenueId($this->clubVenueId('cccccccc-0000-4000-8000-00000000000c', $schedule->getClubId(), $schedule->getSeasonId()))
            ->setDayOfWeek($day)
            ->setStartTime(new DateTimeImmutable($start))
            ->setDurationMinutes(90)
            ->setLockLevel($lock);
        $this->ensureReferencedStructureOf($slot);
        $this->em->persist($slot);
    }

    private function seasonPlan(Club $club, Season $season, ScheduleStatus $status): Schedule
    {
        $schedule = (new Schedule)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())
            ->setName('Plan saison')
            ->setStatus($status);
        // lot D : linkSeededSchedule pose le plan SEASON puis persiste (pas de persist/flush avant).
        $this->linkSeededSchedule($schedule);

        return $schedule;
    }

    private function period(Club $club, Season $season, string $title): CalendarEntry
    {
        $entry = new CalendarEntry;
        $entry->setClubId($club->getId());
        $entry->setSeasonId($season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::CLOSURE);
        $entry->setTitle($title);
        $entry->setStartDate(new DateTimeImmutable('2026-05-04'));
        $entry->setEndDate(new DateTimeImmutable('2026-05-10'));
        $this->em->persist($entry);
        // ADR-0002 lot C: une période a TOUJOURS son plan — en prod le geste (POST
        // /api/calendar_entries) le crée. L'entrée est fabriquée à la main ici, on
        // rejoue donc le geste (flush d'abord: provisionPeriodPlan relit la ligne).
        $this->em->flush();
        self::getContainer()->get(SchedulePlanProvisioner::class)->provisionPeriodPlan($entry->getId());

        return $entry;
    }

    /**
     * @return array{0: User, 1: Club, 2: Season, 3: Schedule}
     */
    private function seed(string $tag): array
    {
        $uid = uniqid('', true);
        $container = self::getContainer();
        $hasher = $container->get('security.user_password_hasher');

        $club = (new Club)->setName('Club ' . $tag)->setSlug('club-' . $tag . '-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true)
            ->setFfbbClubCode($tag . strtoupper(substr(md5($uid), 0, 8)));
        $this->em->persist($club);

        $user = (new User)->setEmail('u-' . $tag . '-' . $uid . '@test.com')->setFirstName('O')->setLastName('V');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));

        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();

        // Le socle : la version que le plan SEASON pointe. Les plans secondaires
        // (overlays de période) ne sont autorisés qu'au-dessus d'un socle pointé (inv. 13).
        $baseline = (new Schedule)->setClubId($club->getId())->setSeasonId($season->getId())->setName('Baseline')->setStatus(ScheduleStatus::COMPLETED);
        // lot D : choosePlanVersion lie (plan AVANT persist) puis pointe — pas de persist/flush avant.
        $this->choosePlanVersion($baseline);

        return [$user, $club, $season, $baseline];
    }
}
