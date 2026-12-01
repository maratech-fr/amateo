<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Constraint;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\LockLevel;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Tests\ComposesPlanVenuesTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CreatesReferencedStructureTrait;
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
 * Une période possède sa grille de gymnases (décision fondateur 2026-07-24) : à la naissance de son plan, elle reçoit une
 * COPIE de la grille de saison et ne lit ensuite que la sienne. Depuis le lot 6, PR 8c (ligne 37 du plan), ses gestes se
 * font sur la ligne du gymnase dans le plan :
 *  - `POST /api/plan_venues/{id}/clear-grid` (« Vider ») et `…/reset-grid` (« Reprendre la grille du planning de
 *    saison ») sont des ACTIONS bornées à un gymnase d'une période : elles agissent à chaque appel, sont idempotentes,
 *    emportent les réservations et les verrous HARD des créneaux qu'elles suppriment, jamais un placement SOFT, jamais un
 *    épinglage du planning de saison ; la copie reprise ne porte jamais le libellé de groupe de la saison ;
 *  - `PUT /api/plan_venues/{id}` (coche, fermeture levée, masque de jours) ne touche jamais la grille : décocher la
 *    garde, recocher rend réservations et verrous intacts, et un gymnase fermé par une indisponibilité reste réglable ;
 *  - la ligne d'un autre club répond comme une ligne inconnue, et rien ne bouge chez lui.
 * Le planning de saison n'est jamais modifié par une période (invariant fondateur n°1).
 *
 * Porté de l'ancien `VenuePeriodOverrideApiTest` (routes `/api/venue_period_overrides`, retirées). Jumeaux cités, même
 * niveau, sans doublon : « Vider » borné au gymnase et rejouable, {@see PlanLinesApiTest::testClearGridOnAPeriodLineEmptiesThatVenueOnly} ;
 * « Reprendre » borné au gymnase, {@see PlanLinesApiTest::testResetGridOnAPeriodLineTakesTheSeasonGridBack} ;
 * le 422 des gestes sur le planning de saison, {@see PlanLinesApiTest::testGridActionsOnTheSeasonPlanAreRefused} ;
 * le 403 d'un Membre, {@see MemberWriteSweepTest} ; la saison archivée, {@see SeasonReadonlyTest}.
 */
#[Group('phase1')]
#[Group('integration')]
final class PlanVenueGridApiTest extends WebTestCase
{
    use ComposesPlanVenuesTrait;
    use CreatesPeopleAndPlacesTrait;
    use CreatesReferencedStructureTrait;
    use ProvisionsPeriodPlanTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private string $token;

    /** Gymnase A : 2 créneaux de saison — c'est lui qu'on bascule. */
    private Venue $venueA;

    /** Gymnase B : 1 créneau de saison — témoin, il ne doit jamais bouger. */
    private Venue $venueB;

    private string $planId;

    private string $entryId;

    private ?Schedule $periodSchedule = null;

    /**
     * Vider emporte la réservation et le verrou HARD qu'elle a matérialisé (sinon `OrphanPinGuard` refuserait ensuite la
     * génération) ; un placement SOFT à la même case est un résultat de solve et survit.
     */
    public function testClearGridCarriesTheReservationsAndHardLocksButNotTheSoftPlacements(): void
    {
        [$reservationId, $hardId] = $this->pinTheFirstPeriodSlotOf($this->venueA);
        $soft = $this->slotTemplate($this->periodSlots($this->venueA)[0], LockLevel::SOFT, '22222222-2222-4222-8222-222222222222');
        $this->ensureReferencedStructureOf($soft);
        $this->em->persist($soft);
        $this->em->flush();
        $softId = $soft->getId();

        $this->grid('clear-grid', $this->lineOf($this->venueA));
        self::assertSame(200, $this->httpStatus(), $this->excerpt());

        $this->em->clear();
        self::assertNull($this->em->getRepository(Reservation::class)->find($reservationId), 'la réservation du créneau supprimé part avec lui');
        self::assertNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($hardId), 'le verrou HARD matérialisé part avec le créneau');
        self::assertNotNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($softId), 'un placement SOFT survit');
    }

    /** Vider la grille d'une période ne touche jamais la réservation du planning de saison au même horaire. */
    public function testClearGridSparesTheSeasonPins(): void
    {
        $slot = $this->periodSlots($this->venueA)[0];
        $seasonPin = (new Reservation)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setTeamId('22222222-2222-4222-8222-222222222222')
            ->setVenueId($this->venueA->getId())
            ->setDayOfWeek($slot->getDayOfWeek())->setStartTime($slot->getStartTime())->setDurationMinutes(90);
        $this->ensureReferencedStructureOf($seasonPin);
        $this->em->persist($seasonPin);
        $this->em->flush();
        $seasonPinId = $seasonPin->getId();

        $this->grid('clear-grid', $this->lineOf($this->venueA));
        self::assertSame(200, $this->httpStatus(), $this->excerpt());

        $this->em->clear();
        self::assertSame(0, $this->countPeriodSlots($this->venueA), 'témoin : la grille de la période est vidée');
        self::assertNotNull($this->em->getRepository(Reservation::class)->find($seasonPinId), 'la réservation du planning de saison survit');
    }

    /** Rejouer « Reprendre » (double-clic, nouvel essai réseau) redonne la même grille, sans créneau en double. */
    public function testResetGridIsIdempotentAndNeverDuplicates(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->grid('reset-grid', $this->lineOf($this->venueA));
            self::assertSame(200, $this->httpStatus(), $this->excerpt());
        }

        self::assertSame($this->seasonSlotKeys($this->venueA), $this->periodSlotKeys($this->venueA));
    }

    /** Le libellé de groupe appartient au planning de saison : la grille reprise ne le porte jamais, la saison le garde. */
    public function testResetGridCopiesTheSeasonGridWithoutItsGroupLabel(): void
    {
        $labelled = $this->seasonSlot($this->venueA, 6, '21:00');
        $labelled->setCapacity(2)->setGroupLabel('CEC3');
        $this->em->flush();

        $this->grid('reset-grid', $this->lineOf($this->venueA));
        self::assertSame(200, $this->httpStatus(), $this->excerpt());

        $this->em->clear();
        $copies = $this->periodSlots($this->venueA);
        self::assertContains('6@21:00', $this->keys($copies), 'témoin : le créneau nommé est repris');
        foreach ($copies as $copy) {
            self::assertNull($copy->getGroupLabel(), 'un créneau repris dans la période ne porte jamais le libellé de saison');
        }
        $seasonal = $this->em->getRepository(VenueTrainingSlot::class)->findBy([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $this->season->getId()), 'venueId' => $this->venueA->getId(), 'dayOfWeek' => 6,
        ]);
        self::assertSame(['CEC3'], array_map(static fn (VenueTrainingSlot $s): ?string => $s->getGroupLabel(), $seasonal), 'le libellé reste dans la grille de saison');
    }

    /** « Reprendre » détruit : la réservation du gymnase et son verrou HARD partent avec ses créneaux, jamais orphelins. */
    public function testResetGridCarriesTheReservationsAndPinsOfTheVenue(): void
    {
        [$reservationId, $hardId] = $this->pinTheFirstPeriodSlotOf($this->venueA);

        $this->grid('reset-grid', $this->lineOf($this->venueA));
        self::assertSame(200, $this->httpStatus(), $this->excerpt());

        $this->em->clear();
        self::assertNull($this->em->getRepository(Reservation::class)->find($reservationId), 'la réservation part avec le créneau repris');
        self::assertNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($hardId), 'et le verrou HARD qu\'elle avait matérialisé');
    }

    /** Décocher un gymnase d'une période garde sa grille (elle reste visible), le recocher rend réservations et verrous intacts. */
    public function testUncheckingThenRecheckingAPeriodVenueKeepsItsGridAndPins(): void
    {
        [$reservationId, $hardId] = $this->pinTheFirstPeriodSlotOf($this->venueA);
        $before = $this->periodSlotKeys($this->venueA);

        $this->put($this->lineOf($this->venueA), ['participates' => false]);
        self::assertSame(200, $this->httpStatus(), $this->excerpt());
        self::assertSame($before, $this->periodSlotKeys($this->venueA), 'décocher ne détruit pas la grille');
        $this->put($this->lineOf($this->venueA), ['participates' => true]);
        self::assertSame(200, $this->httpStatus(), $this->excerpt());

        $this->em->clear();
        self::assertSame($before, $this->periodSlotKeys($this->venueA), 'recocher rend la grille telle quelle');
        self::assertNotNull($this->em->getRepository(Reservation::class)->find($reservationId), 'la réservation survit');
        self::assertNotNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($hardId), 'le verrou HARD aussi');
        self::assertSame(3, $this->countSeasonSlots(), 'le planning de saison reste intact');
    }

    /**
     * L'indisponibilité est informative (décision fondateur 2026-08-18) : un gymnase fermé sur toute la fenêtre de la
     * période se décoche, se rouvre (fermeture levée) et revient au défaut.
     */
    public function testAFullyClosedVenueStaysSettable(): void
    {
        $this->closeVenueForWholeWindow($this->venueA, 'Fermeture de fin d\'année');
        $line = $this->lineOf($this->venueA);

        foreach ([['participates' => false], ['participates' => true, 'closureLifted' => true], ['participates' => true, 'closureLifted' => false, 'dayOverrides' => null]] as $body) {
            $this->put($line, $body);
            self::assertSame(200, $this->httpStatus(), json_encode($body, \JSON_THROW_ON_ERROR) . ' — ' . $this->excerpt());
        }
        self::assertSame(['participates' => true, 'closureLifted' => false, 'dayOverrides' => null], $this->venueLineRow($this->planId, $this->venueA->getId()), 'la ligne revient au défaut');
    }

    /** Le masque de jours se pose sans mode et ne vide ni ne recopie rien ; une clé hors 1..7 ou une valeur hors OPEN|CLOSED : 422. */
    public function testADayMaskLeavesTheGridAloneAndRefusesAnInvalidMask(): void
    {
        $this->put($this->lineOf($this->venueA), ['dayOverrides' => ['6' => 'CLOSED', '3' => 'OPEN']]);
        self::assertSame(200, $this->httpStatus(), $this->excerpt());
        self::assertSame(['3' => 'OPEN', '6' => 'CLOSED'], $this->venueLineRow($this->planId, $this->venueA->getId())['dayOverrides'] ?? null);
        self::assertSame(2, $this->countPeriodSlots($this->venueA), 'le masque n\'agit pas sur la grille');

        foreach ([['8' => 'OPEN'], ['2' => 'MAYBE']] as $mask) {
            $this->put($this->lineOf($this->venueA), ['dayOverrides' => $mask]);
            self::assertSame(422, $this->httpStatus(), json_encode($mask, \JSON_THROW_ON_ERROR) . ' est refusé');
        }
        self::assertSame(['3' => 'OPEN', '6' => 'CLOSED'], $this->venueLineRow($this->planId, $this->venueA->getId())['dayOverrides'] ?? null, 'rien n\'est écrit');
    }

    /** Ré-enregistrer le même réglage ne rejoue rien sur la grille : le créneau ressaisi à la main après « Vider » survit. */
    public function testReSavingTheSameSettingLeavesTheHandTypedGridAlone(): void
    {
        $this->grid('clear-grid', $this->lineOf($this->venueA));
        self::assertSame(200, $this->httpStatus(), $this->excerpt());
        $manual = (new VenueTrainingSlot)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId($this->planId)->setVenueId($this->venueA->getId())
            ->setDayOfWeek(4)->setStartTime(new DateTimeImmutable('20:30'))
            ->setDurationMinutes(60)->setCapacity(1);
        $this->ensureReferencedStructureOf($manual);
        $this->em->persist($manual);
        $this->em->flush();

        for ($i = 0; $i < 2; ++$i) {
            $this->put($this->lineOf($this->venueA), ['closureLifted' => true]);
            self::assertSame(200, $this->httpStatus(), $this->excerpt());
        }

        self::assertSame(1, $this->countPeriodSlots($this->venueA), 'le créneau ressaisi à la main survit au ré-enregistrement');
    }

    /**
     * Isolation entre clubs : un autre club ne lit pas les lignes de la période (refusé comme un plan inconnu, jamais une
     * liste vide), et ses gestes de grille sur la ligne reçoivent la même réponse qu'une ligne inconnue sans rien toucher ;
     * témoin, le même geste par le club lui-même passe (la route existe : le 404 n'est pas une route absente).
     */
    public function testAnotherClubNeitherReadsTheLinesNorTouchesTheGrid(): void
    {
        $intruder = $this->seedIntruderClub();
        $line = $this->lineOf($this->venueA);
        $unknown = '00000000-0000-4000-8000-0000000000d9';

        $this->client->request('GET', '/api/plan_venues?schedulePlanId=' . $this->planId, [], [], $intruder);
        $foreign = $this->answerWithoutTrace();
        $this->client->request('GET', '/api/plan_venues?schedulePlanId=' . $unknown, [], [], $intruder);
        self::assertContains($foreign[0], [404, 422], 'les lignes d\'un autre club ne se lisent pas, jamais une liste vide');
        self::assertSame($this->answerWithoutTrace(), $foreign, 'même réponse qu\'un plan inconnu');

        foreach (['clear-grid', 'reset-grid'] as $action) {
            $this->grid($action, $line, $intruder);
            $foreign = $this->answerWithoutTrace();
            $this->grid($action, $unknown, $intruder);
            self::assertSame(404, $foreign[0], $action . ' : la ligne d\'un autre club est introuvable');
            self::assertSame($this->answerWithoutTrace(), $foreign, $action . ' : même réponse qu\'une ligne inconnue');
        }
        // Compté en SQL sous le contexte du club : le filtre Doctrine reste posé sur le club intrus par sa dernière
        // requête, un comptage ORM rendrait zéro sans que rien n'ait été effacé.
        $this->scopeGucToClub($this->club->getId());
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM venue_training_slot WHERE schedule_plan_id = ? AND venue_id = ?', [$this->planId, $this->venueA->getId()]), 'la grille du club n\'a pas bougé');

        $this->grid('clear-grid', $line);
        self::assertSame(200, $this->httpStatus(), 'témoin : le club lui-même vide sa grille par la même route — ' . $this->excerpt());
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get('security.user_password_hasher');
        $uid = uniqid('', true);

        $this->club = (new Club)->setName('VPO ' . $uid)->setSlug('vpo-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);
        $user = (new User)->setEmail('vpo' . $uid . '@test.com')->setFirstName('V')->setLastName('P');
        $user->setPasswordHash($hasher->hashPassword($user, 'Password123!'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        $this->em->flush();

        $this->venueA = $this->venue('Gymnase A');
        $this->venueB = $this->venue('Gymnase B');
        // La grille de SAISON (schedule_plan_id IS NULL) — le modèle que la période copie.
        $this->seasonSlot($this->venueA, 2, '18:00');
        $this->seasonSlot($this->venueA, 4, '20:00');
        $this->seasonSlot($this->venueB, 3, '19:00');
        $this->em->flush();

        // La période et son plan naissent du geste ; la naissance copie la grille.
        $entry = $this->period('Vacances', '2025-12-22', '2025-12-28');
        $this->entryId = $entry->getId();
        $this->planId = $this->planIdOf($entry);

        $this->periodSchedule = null;
        $this->token = $container->get(JWTTokenManagerInterface::class)->create($user);
    }

    private function seedIntruderClub(): array
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('VPO Intrus ' . $uid)->setSlug('vpo-intrus-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);
        $user = (new User)->setEmail('vpo-intrus' . $uid . '@test.com')->setFirstName('I')->setLastName('N');
        $user->setPasswordHash(self::getContainer()->get('security.user_password_hasher')->hashPassword($user, 'Password123!'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());
        $this->em->persist((new ClubUser)->setClubId($club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));
        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();

        return [
            'HTTP_X-Season-Id' => $season->getId(),
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(JWTTokenManagerInterface::class)->create($user),
            'CONTENT_TYPE' => 'application/ld+json',
        ];
    }

    private function venue(string $name): Venue
    {
        $venue = $this->newVenue($this->club->getId(), $this->season->getId(), $name)->setIsActive(true);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    /** Ferme le gymnase sur TOUTE la fenêtre de la période (indisponibilité totale, D1). */
    private function closeVenueForWholeWindow(Venue $venue, string $title): void
    {
        $this->closeVenue($venue, $title, '2025-12-22', '2025-12-28');
    }

    /** Une fermeture datée `venue_closed` sur ce gymnase, rattachée à l'entrée de la période. */
    private function closeVenue(Venue $venue, string $title, string $startDate, string $endDate): void
    {
        $constraint = (new Constraint)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setName($title)
            ->setScope(ConstraintScope::FACILITY)->setScopeTargetId($venue->getId())
            ->setFamily(ConstraintFamily::FACILITY)->setRuleType(RuleIntensity::HARD)
            ->setCalendarEntryId($this->entryId);
        $constraint->setConfig(['type' => 'venue_closed', 'startDate' => $startDate, 'endDate' => $endDate]);
        $this->em->persist($constraint);
        $this->em->flush();
        $this->em->clear();
    }

    private function seasonSlot(Venue $venue, int $dayOfWeek, string $startTime): VenueTrainingSlot
    {
        $slot = (new VenueTrainingSlot)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setVenueId($venue->getId())->setDayOfWeek($dayOfWeek)
            ->setStartTime(new DateTimeImmutable($startTime))->setDurationMinutes(90)->setCapacity(1);
        $this->ensureReferencedStructureOf($slot);
        $this->em->persist($slot);

        return $slot;
    }

    private function period(string $title, string $start, string $end): CalendarEntry
    {
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle($title)
            ->setStartDate(new DateTimeImmutable($start))->setEndDate(new DateTimeImmutable($end));
        $this->em->persist($entry);
        $this->em->flush();

        return $entry;
    }

    /**
     * Un verrou appartient toujours à une VERSION, et une version à un plan : la cascade
     * ne touche que les versions du plan concerné (sinon vider une période emporterait les
     * verrous du planning principal). La fixture doit donc porter une vraie version de
     * CETTE période — un scheduleId fictif ne modélisait rien de réel.
     */
    private function periodSchedule(): Schedule
    {
        if (!$this->periodSchedule instanceof Schedule) {
            $this->periodSchedule = (new Schedule)
                ->setClubId($this->club->getId())
                ->setSeasonId($this->season->getId())
                ->setSchedulePlanId($this->planId)
                ->setName('V1 période');
            $this->periodSchedule->setStatus(ScheduleStatus::COMPLETED);
            $this->em->persist($this->periodSchedule);
            $this->em->flush();
        }

        return $this->periodSchedule;
    }

    private function slotTemplate(VenueTrainingSlot $slot, LockLevel $lockLevel, string $teamId = '11111111-1111-4111-8111-111111111111'): ScheduleSlotTemplate
    {
        return (new ScheduleSlotTemplate)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setScheduleId($this->periodSchedule()->getId())
            ->setTeamId($teamId)
            ->setVenueId($slot->getVenueId())
            ->setDayOfWeek($slot->getDayOfWeek())->setStartTime($slot->getStartTime())->setDurationMinutes(90)
            ->setLockLevel($lockLevel);
    }

    /** @return list<VenueTrainingSlot> */
    private function periodSlots(Venue $venue): array
    {
        return $this->em->getRepository(VenueTrainingSlot::class)
            ->findBy(['schedulePlanId' => $this->planId, 'venueId' => $venue->getId()]);
    }

    private function countPeriodSlots(Venue $venue): int
    {
        $this->em->clear();

        return \count($this->periodSlots($venue));
    }

    private function countSeasonSlots(): int
    {
        $this->em->clear();

        return \count($this->em->getRepository(VenueTrainingSlot::class)->findBy(['schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $this->season->getId())]));
    }

    /** @return list<string> */
    private function seasonSlotKeys(Venue $venue): array
    {
        $this->em->clear();

        return $this->keys($this->em->getRepository(VenueTrainingSlot::class)
            ->findBy(['schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $this->season->getId()), 'venueId' => $venue->getId()]));
    }

    /** @return list<string> */
    private function periodSlotKeys(Venue $venue): array
    {
        $this->em->clear();

        return $this->keys($this->periodSlots($venue));
    }

    /**
     * @param list<VenueTrainingSlot> $slots
     *
     * @return list<string>
     */
    private function keys(array $slots): array
    {
        $keys = array_map(
            static fn (VenueTrainingSlot $slot): string => $slot->getDayOfWeek() . '@' . $slot->getStartTime()->format('H:i'),
            $slots,
        );
        sort($keys);

        return $keys;
    }

    /** La ligne d'un gymnase dans le plan de la période (pointage). */
    private function lineOf(Venue $venue): string
    {
        $this->scopeGucToClub($this->club->getId());
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM plan_venue WHERE schedule_plan_id = ? AND venue_id = ?', [$this->planId, $venue->getId()]);
        self::assertIsString($id, 'le gymnase a sa ligne dans le plan de la période');

        return $id;
    }

    /**
     * Un geste de grille (`clear-grid`, `reset-grid`) sur une ligne.
     *
     * @param array<string, string>|null $headers
     */
    private function grid(string $action, string $lineId, ?array $headers = null): void
    {
        $this->client->request('POST', '/api/plan_venues/' . $lineId . '/' . $action, [], [], $headers ?? $this->headers(), '{}');
    }

    /** @param array<string, mixed> $body */
    private function put(string $lineId, array $body): void
    {
        $this->client->request('PUT', '/api/plan_venues/' . $lineId, [], [], $this->headers(), json_encode($body, \JSON_THROW_ON_ERROR));
    }

    /**
     * Le premier créneau de la période du gymnase porte une réservation et le verrou HARD qu'elle a matérialisé.
     *
     * @return array{0: string, 1: string} réservation, verrou
     */
    private function pinTheFirstPeriodSlotOf(Venue $venue): array
    {
        $slot = $this->periodSlots($venue)[0];
        $reservation = (new Reservation)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId($this->planId)
            ->setTeamId('11111111-1111-4111-8111-111111111111')
            ->setVenueId($venue->getId())
            ->setDayOfWeek($slot->getDayOfWeek())->setStartTime($slot->getStartTime())->setDurationMinutes(90);
        $hard = $this->slotTemplate($slot, LockLevel::HARD);
        $this->ensureReferencedStructureOf($reservation);
        $this->em->persist($reservation);
        $this->ensureReferencedStructureOf($hard);
        $this->em->persist($hard);
        $this->em->flush();

        return [$reservation->getId(), $hard->getId()];
    }

    private function httpStatus(): int
    {
        return $this->client->getResponse()->getStatusCode();
    }

    /** Le début de la dernière réponse, pour un message d'échec lisible. */
    private function excerpt(): string
    {
        return substr(strip_tags((string) $this->client->getResponse()->getContent()), 0, 300);
    }

    /**
     * Statut et corps de la dernière réponse, sans la pile d'appels que l'environnement de test ajoute aux erreurs.
     *
     * @return array{0: int, 1: mixed}
     */
    private function answerWithoutTrace(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        if (\is_array($body)) {
            unset($body['trace']);
        }

        return [$this->httpStatus(), $body];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'HTTP_X-Season-Id' => $this->season->getId(),
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => 'application/ld+json',
        ];
    }
}
