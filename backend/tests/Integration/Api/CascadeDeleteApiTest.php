<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Coach;
use App\Entity\CoachPlayerMembership;
use App\Entity\CoachWish;
use App\Entity\Competition;
use App\Entity\Constraint;
use App\Entity\Fixture;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\ScheduleDiagnostic;
use App\Entity\SchedulePlan;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\CompetitionType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\FixtureHomeAway;
use App\Enum\FixtureStatus;
use App\Enum\LockLevel;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleDiagnosticSeverity;
use App\Enum\SchedulePlanType;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\ComposesPlanConstraintsTrait;
use App\Tests\CreatesCompetitionsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\Security\StructureReferenceTenantIsolationTest;
use App\Tests\StagesFixturesTrait;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * §7.1 non-regression: deleting an interlinked entity must purge every logical
 * child in the SAME request (no ORM/DB cascade exists — everything is a plain
 * guid column). Guards the orphan-reservation defect: an orphan reservation is
 * invisible in the UI yet still feeds the solver as a HARD pre-placement on a
 * slot that no longer exists. Also guards tenant isolation (a cascade never
 * crosses a club).
 */
#[Group('phase1')]
final class CascadeDeleteApiTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use ComposesPlanConstraintsTrait;
    use CreatesCompetitionsTrait;
    use CreatesPeopleAndPlacesTrait;
    use CreatesReferencedStructureTrait;
    use StagesFixturesTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private string $seasonVersionId;

    private Season $season;

    private string $token;

    public function testDeletingTeamPurgesAllItsLinks(): void
    {
        $team = $this->persistTeam('SM1');
        $coach = $this->persistCoach();
        $teamCoachId = $this->persist((new TeamCoach)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setTeamId($team->getId())->setCoachId($coach->getId())
            ->setRole(TeamCoachRole::MAIN));
        $coachPlayerId = $this->persist((new CoachPlayerMembership)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setCoachId($coach->getId())->setTeamId($team->getId())->setIsActive(true));
        $reservationId = $this->persistReservation($team->getId(), '22222222-2222-4222-8222-222222222222', 2, '20:30');
        $templateId = $this->persistHardTemplate($team->getId(), '22222222-2222-4222-8222-222222222222', 2, '20:30');
        $constraintId = $this->persist((new Constraint)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setName('SM1 le mardi')->setScope(ConstraintScope::TEAM)->setScopeTargetId($team->getId())
            ->setFamily(ConstraintFamily::DAY)->setRuleType(RuleIntensity::HARD)->setConfig([]));
        // A period had disabled that TEAM-scoped constraint → the override must go
        // with the constraint when the team's cascade bulk-deletes it (else it orphans).
        $periodPlanId = $this->periodPlanId();
        $composition = self::getContainer()->get(PlanComposition::class);
        $composition->ensureLines($this->season->getId());
        $overrideId = $this->setRuleCopy($periodPlanId, $constraintId, false)->getId();
        $this->em->flush();
        // PAS de Fixture ici : depuis la garde du périmètre engagé, un SEUL match — même
        // UNPLACED — rend l'équipe indélébile (409). Ce test porte sur la cascade d'une
        // équipe ordinaire ; le cas « elle joue » est couvert par EngagedTeamGuardTest.
        // La Competition, elle, n'engage pas : c'est une inscription, pas une rencontre.
        $competitionId = $this->competitionFor($team->getId(), 'D2 Poule A', CompetitionType::CHAMPIONSHIP)->getId();
        $diagnosticId = $this->persist((new ScheduleDiagnostic)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setScheduleId($this->season->getId())
            ->setType('unplaced')->setSeverity(ScheduleDiagnosticSeverity::WARNING)->setTeamId($team->getId())
            ->setMessage('SM1 non placée')->setSuggestions([]));

        $this->client->request('DELETE', '/api/teams/' . $team->getId() . $this->confirmQuery('teams', $team->getId()), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Reservation::class)->find($reservationId), 'reservation orphaned');
        self::assertNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($templateId), 'HARD pin left for the solver');
        self::assertNull($this->em->getRepository(TeamCoach::class)->find($teamCoachId));
        self::assertNull($this->em->getRepository(CoachPlayerMembership::class)->find($coachPlayerId));
        self::assertNull($this->em->getRepository(Constraint::class)->find($constraintId));
        self::assertNull($this->em->getRepository(Constraint::class)->find($overrideId), 'period override of the deleted scoped constraint orphaned');
        self::assertNull($this->em->getRepository(Competition::class)->find($competitionId), 'competition orphaned');
        self::assertNull($this->em->getRepository(ScheduleDiagnostic::class)->find($diagnosticId), 'diagnostic dangling');
        // The coach itself is a peer, not a child — it survives the team delete.
        self::assertNotNull($this->em->getRepository(Coach::class)->find($coach->getId()));
    }

    public function testDeletingACoachDropsHisStaffLineThroughTheApi(): void
    {
        // Chemin API de DeletionImpactParityTest::testDeletingACoachRemovesHisStaffLineAndKeepsTheWish.
        $team = $this->persistTeam('U15');
        $coach = $this->persistCoach();
        $entryId = $this->persist((new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Pâques')
            ->setStartDate(new DateTimeImmutable('2026-04-06'))->setEndDate(new DateTimeImmutable('2026-04-19')));
        $wishId = $this->persist((new CoachWish)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setCalendarEntryId($entryId)->setWeekStart(new DateTimeImmutable('2026-04-06'))->setTeamId($team->getId())->setSlotsWanted(1)
            ->setStaffUnavailability([['coachId' => $coach->getId(), 'days' => [4]]]));

        $this->client->request('DELETE', '/api/coaches/' . $coach->getId(), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertSame([], $this->em->getRepository(CoachWish::class)->find($wishId)?->getStaffUnavailability());
    }

    /**
     * Un coach supprimé emporte ses reçus d'envoi de conflits (`conflict_mail_receipt`) — par la FK
     * SQL `ON DELETE CASCADE`, sans étape de `CascadePlan` (patron `coach_wish_token`) ; le reçu d'un
     * AUTRE coach reste. Sans ça, « tout coach ayant un reçu est en mémoire » serait faux et un
     * identifiant de coach supprimé survivrait dans une table de la saison.
     */
    public function testDeletingACoachDropsHisConflictMailReceiptsThroughTheApi(): void
    {
        $gone = $this->persistCoach();
        $kept = $this->persistCoach();
        $this->insertConflictMailReceipt($gone->getId(), 'MATCH_MATCH:' . $gone->getId());
        $this->insertConflictMailReceipt($gone->getId(), 'MATCH_COACH_UNAVAILABLE:' . $gone->getId());
        $this->insertConflictMailReceipt($kept->getId(), 'MATCH_MATCH:' . $kept->getId());
        self::assertSame(2, $this->conflictMailReceiptCount($gone->getId()), 'témoin : les deux reçus du coach sont posés');

        $this->client->request('DELETE', '/api/coaches/' . $gone->getId(), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertSame(0, $this->conflictMailReceiptCount($gone->getId()), 'les reçus du coach supprimé partent avec lui');
        self::assertSame(1, $this->conflictMailReceiptCount($kept->getId()), 'le reçu d\'un autre coach reste');
    }

    public function testDeletingAvailabilitySlotPurgesItsReservations(): void
    {
        $venueId = '22222222-2222-4222-8222-222222222222';
        $slot = $this->persist((new VenueTrainingSlot)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setVenueId($venueId)->setDayOfWeek(3)->setStartTime(new DateTimeImmutable('18:00'))
            ->setDurationMinutes(90)->setCapacity(1));
        $reservationId = $this->persistReservation('11111111-1111-4111-8111-111111111111', $venueId, 3, '18:00');
        $hardTemplateId = $this->persistHardTemplate('11111111-1111-4111-8111-111111111111', $venueId, 3, '18:00');
        // A SOFT solver placement at the SAME venue/day/time in a generated
        // schedule is a RESULT, not a pin — it must survive the slot delete.
        $softTemplateId = $this->persist((new ScheduleSlotTemplate)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setScheduleId($this->seasonVersionId())
            ->setTeamId('55555555-5555-4555-8555-555555555555')->setVenueId($venueId)->setDayOfWeek(3)
            ->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setLockLevel(LockLevel::SOFT));

        $this->client->request('DELETE', '/api/venue_training_slots/' . $slot . $this->confirmQuery('venue_training_slots', $slot), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Reservation::class)->find($reservationId), 'the orphan-reservation cause: slot gone, reservation must go too');
        self::assertNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($hardTemplateId), 'the reservation HARD pin goes with the slot');
        self::assertNotNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($softTemplateId), 'a SOFT solver placement is a result, not a pin — must survive');
    }

    public function testDeletingASeasonSlotLeavesThePinsOfAPeriodAlone(): void
    {
        // #8 — une période POSSÈDE sa grille : supprimer un créneau de saison ne supprime
        // PAS la copie qu'elle en détient. Emporter au passage le verrou que le
        // gestionnaire y avait posé la laissait avec un créneau toujours offert mais son
        // épinglage disparu, sans un mot. La borne de couche va donc dans les deux sens.
        $venueId = '22222222-2222-4222-8222-222222222222';
        $slot = $this->persist((new VenueTrainingSlot)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setVenueId($venueId)->setDayOfWeek(3)->setStartTime(new DateTimeImmutable('18:00'))
            ->setDurationMinutes(90)->setCapacity(1));
        $seasonPin = $this->persistHardTemplate('11111111-1111-4111-8111-111111111111', $venueId, 3, '18:00');

        $entry = new CalendarEntry;
        $entry->setClubId($this->club->getId());
        $entry->setSeasonId($this->season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::HOLIDAY);
        $entry->setTitle('Toussaint');
        $entry->setStartDate(new DateTimeImmutable('+1 month'));
        $entry->setEndDate(new DateTimeImmutable('+1 month +7 days'));
        $this->em->persist($entry);
        $this->em->flush();
        $periodVersion = new Schedule;
        $periodVersion->setClubId($this->club->getId());
        $periodVersion->setSeasonId($this->season->getId());
        $periodVersion->setName('Toussaint V1');
        $periodVersion->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($periodVersion, $entry->getId());
        $this->em->flush();
        $periodPin = $this->persist((new ScheduleSlotTemplate)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setScheduleId($periodVersion->getId())
            ->setTeamId('11111111-1111-4111-8111-111111111111')->setVenueId($venueId)->setDayOfWeek(3)
            ->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setLockLevel(LockLevel::HARD));

        $this->client->request('DELETE', '/api/venue_training_slots/' . $slot . $this->confirmQuery('venue_training_slots', $slot), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($seasonPin), 'le verrou de la COUCHE supprimée part avec son créneau');
        self::assertNotNull($this->em->getRepository(ScheduleSlotTemplate::class)->find($periodPin), 'celui de la période reste : sa grille, elle, n\'a pas bougé');
    }

    /**
     * Supprimer une équipe n'efface rien d'un autre club : la réservation d'un autre club, sur la même case, survit.
     *
     * Lot 6, PR 3 : l'ancien décor donnait à l'autre club une réservation portant l'identifiant de l'équipe de CE club —
     * un état que la base refuse désormais (clé composée `(team_id, club_id)`, prouvé par
     * {@see StructureReferenceTenantIsolationTest::testARowNeverDesignatesTheTeamOfAnotherClub}). Le
     * cas garde sa promesse sur un état possible : l'autre club a sa propre équipe et sa réservation, même jour, même
     * heure, et la cascade ne la touche pas.
     */
    public function testCascadeNeverCrossesClub(): void
    {
        $team = $this->persistTeam('Doomed');
        $ownReservation = $this->persistReservation($team->getId(), '22222222-2222-4222-8222-222222222222', 2, '20:30');

        [$otherClub, $otherSeason] = $this->createOtherClub();
        $this->scopeGucToClub($otherClub->getId());
        $otherReservation = $this->persist((new Reservation)
            ->setClubId($otherClub->getId())->setSeasonId($otherSeason->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $otherSeason->getId()))
            ->setTeamId($this->newTeamRowId($otherClub->getId(), $otherSeason->getId()))
            ->setVenueId($this->newVenueRowId($otherClub->getId(), $otherSeason->getId()))
            ->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('20:30'))->setDurationMinutes(120));

        $this->scopeGucToClub($this->club->getId());
        $this->client->request('DELETE', '/api/teams/' . $team->getId() . $this->confirmQuery('teams', $team->getId()), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Reservation::class)->find($ownReservation), 'témoin : la réservation de l\'équipe supprimée part avec elle');
        $this->scopeGucToClub($otherClub->getId());
        self::assertNotNull($this->em->getRepository(Reservation::class)->find($otherReservation), 'la réservation de l\'autre club, sur la même case, survit');
    }

    /**
     * CE TEST A CHANGÉ DE SENS (lot 6, PR 2 ; ADR-0008, décision 4) : un gymnase qui porte une rencontre se supprime en
     * confirmant l'annonce (jeton de `deletion-impact`). Par l'API, en une requête : le gymnase et son créneau partent, le
     * match reste, « à placer », sans salle. Chemin API de
     * `Integration/Service/DeletionImpactParityTest::testAVenueCarryingMatchesAnnouncesThemAllAndItsDeletionUnplacesThemAll`
     * (le détail de l'état du match et des comptes y vit) ; le refus sans jeton : `Api/StrongDeletionTest`.
     */
    public function testDeletingAVenueCarryingAMatchUnplacesItThroughTheApi(): void
    {
        $venue = $this->persistVenue('Gymnase Matéo');
        $slotId = $this->persist((new VenueTrainingSlot)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setVenueId($venue->getId())->setDayOfWeek(1)->setStartTime(new DateTimeImmutable('18:00'))
            ->setDurationMinutes(90)->setCapacity(1));
        $fixtureId = $this->persistHomeFixture($venue->getId(), FixtureStatus::PLACED);

        $this->client->request('GET', '/api/venues/' . $venue->getId() . '/deletion-impact', [], [], $this->headers());
        $token = json_decode((string) $this->client->getResponse()->getContent(), true)['confirmToken'] ?? null;
        self::assertIsString($token, 'l\'annonce sert le jeton de sa confirmation');
        $this->client->request('DELETE', '/api/venues/' . $venue->getId() . '?confirm=' . rawurlencode($token), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204, (string) $this->client->getResponse()->getContent());

        $this->em->clear();
        self::assertNull($this->em->getRepository(Venue::class)->find($venue->getId()), 'le gymnase est supprimé');
        self::assertNull($this->em->getRepository(VenueTrainingSlot::class)->find($slotId), 'son créneau part avec lui');
        $fixture = $this->em->getRepository(Fixture::class)->find($fixtureId);
        self::assertNotNull($fixture, 'le match survit à son gymnase');
        self::assertNull($fixture->getVenueId(), 'il ne garde pas la salle supprimée');
        self::assertSame(FixtureStatus::UNPLACED, $this->stageOfFixture($fixture, $this->em), 'il redevient « à placer »');
    }

    /**
     * Le pendant falsifiant : SANS aucune rencontre, le gymnase reste supprimable et sa cascade
     * (créneaux, réservations) part comme avant — la garde ne doit pas sur-bloquer un gymnase
     * vide de matchs.
     */
    public function testDeletingAMatchFreeVenueStillCascadesItsChildren(): void
    {
        $venue = $this->persistVenue('Gymnase vide');
        $slotId = $this->persist((new VenueTrainingSlot)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setVenueId($venue->getId())->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('19:00'))
            ->setDurationMinutes(90)->setCapacity(1));
        $reservationId = $this->persistReservation('11111111-1111-4111-8111-111111111111', $venue->getId(), 2, '19:00');

        $this->client->request('DELETE', '/api/venues/' . $venue->getId() . $this->confirmQuery('venues', $venue->getId()), [], [], $this->headers());
        self::assertResponseStatusCodeSame(204);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Venue::class)->find($venue->getId()), 'un gymnase sans match se supprime');
        self::assertNull($this->em->getRepository(VenueTrainingSlot::class)->find($slotId), 'son créneau part avec lui');
        self::assertNull($this->em->getRepository(Reservation::class)->find($reservationId), 'sa réservation part avec lui');
    }

    /**
     * Tenant : la garde ne touche pas au cloisonnement. Le gymnase d'un AUTRE club — même porteur
     * de matchs — est invisible (404, byte-identique à avant), AVANT que la garde ne s'exécute ;
     * rien n'est écrit chez l'autre club. Non-régression : vert avant comme après.
     */
    public function testDeletingAnotherClubsVenueIs404AndTouchesNothing(): void
    {
        [$otherClub, $otherSeason] = $this->createOtherClub();
        $this->scopeGucToClub($otherClub->getId());
        $venue = $this->newVenue($otherClub->getId(), $otherSeason->getId(), 'Chez B');
        $this->em->persist($venue);
        $this->em->flush();
        $fixtureId = $this->persistHomeFixture($venue->getId(), FixtureStatus::PLACED, $otherClub, $otherSeason);

        $this->scopeGucToClub($this->club->getId());
        $this->client->request('DELETE', '/api/venues/' . $venue->getId(), [], [], $this->headers());
        self::assertResponseStatusCodeSame(404);

        $this->em->clear();
        $this->scopeGucToClub($otherClub->getId());
        // La requête HTTP (en tant que CE club) a laissé les filtres Doctrine tenant/saison
        // scopés sur lui ; on les relâche pour LIRE chez l'autre club (RLS déjà re-scopée
        // ci-dessus) et prouver que rien n'y a été écrit.
        foreach (['tenant_filter', 'season_filter'] as $filter) {
            if ($this->em->getFilters()->isEnabled($filter)) {
                $this->em->getFilters()->disable($filter);
            }
        }
        self::assertNotNull($this->em->getRepository(Venue::class)->find($venue->getId()), 'le gymnase de l\'autre club survit');
        self::assertNotNull($this->em->getRepository(Fixture::class)->find($fixtureId), 'son match aussi');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get('security.user_password_hasher');
        $uid = uniqid('', true);

        $this->club = (new Club)->setName('Cascade ' . $uid)->setSlug('cascade-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);

        $user = (new User)->setEmail('cascade' . $uid . '@test.com')->setFirstName('C')->setLastName('D');
        $user->setPasswordHash($hasher->hashPassword($user, 'Password123!'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($user->getId())->setRole('admin')->setIsActive(true));
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        $this->em->flush();

        $this->token = $container->get(JWTTokenManagerInterface::class)->create($user);
    }

    /** @return array{0: Club, 1: Season} */
    private function createOtherClub(): array
    {
        $uid = uniqid('', true);
        $club = (new Club)->setName('Other ' . $uid)->setSlug('other-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($club);
        $this->em->flush();
        $this->scopeGucToClub($club->getId());
        $season = (new Season)->setClubId($club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);
        $this->em->flush();

        return [$club, $season];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => 'application/ld+json',
        ];
    }

    /** Lot 6, PR 2 — le jeton de l'annonce lue (`GET …/deletion-impact`), en `?confirm=` de la suppression. */
    private function confirmQuery(string $route, string $id): string
    {
        $this->client->request('GET', \sprintf('/api/%s/%s/deletion-impact', $route, $id), [], [], $this->headers());
        $token = json_decode((string) $this->client->getResponse()->getContent(), true)['confirmToken'] ?? '';

        return '?confirm=' . rawurlencode(\is_string($token) ? $token : '');
    }

    private function persistTeam(string $name): Team
    {
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId('33333333-3333-3333-3333-333333333333')->setPriorityTierId(1)
            ->setName($name)->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId(), [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        return $team;
    }

    private function persistCoach(): Coach
    {
        $coach = $this->newCoach($this->club->getId(), $this->season->getId(), 'Jean', 'Coach');
        $this->em->persist($coach);
        $this->em->flush();

        return $coach;
    }

    /** Pointage : un reçu d'envoi de conflits posé en SQL (colonnes du contrat de la table, plan D1). */
    private function insertConflictMailReceipt(string $coachId, string $fingerprint): void
    {
        $this->scopeGucToClub($this->club->getId());
        $this->em->getConnection()->executeStatement(
            'INSERT INTO conflict_mail_receipt (id, club_id, season_id, fingerprint, coach_id, content_digest, sent_at)
             VALUES (:id, :club, :season, :fingerprint, :coach, :digest, now())',
            [
                'id' => Uuid::v4()->toRfc4122(),
                'club' => $this->club->getId(),
                'season' => $this->season->getId(),
                'fingerprint' => $fingerprint,
                'coach' => $coachId,
                'digest' => sha1($fingerprint),
            ],
        );
    }

    private function conflictMailReceiptCount(string $coachId): int
    {
        $this->scopeGucToClub($this->club->getId());

        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM conflict_mail_receipt WHERE coach_id = :c', ['c' => $coachId]);
    }

    private function persistReservation(string $teamId, string $venueId, int $day, string $start): string
    {
        return $this->persist((new Reservation)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $this->season->getId()))
            ->setTeamId($teamId)->setVenueId($venueId)->setDayOfWeek($day)
            ->setStartTime(new DateTimeImmutable($start))->setDurationMinutes(120));
    }

    private function persistVenue(string $name): Venue
    {
        $venue = $this->newVenue($this->club->getId(), $this->season->getId(), $name);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    /** @return string the persisted fixture id */
    private function persistHomeFixture(string $venueId, FixtureStatus $status, ?Club $club = null, ?Season $season = null): string
    {
        $club ??= $this->club;
        $season ??= $this->season;

        return $this->persist($this->stageFixture((new Fixture)
            ->setClubId($club->getId())->setSeasonId($season->getId())
            ->setTeamId('11111111-1111-4111-8111-111111111111')->setCompetitionId($this->friendlyCompetitionIdFor('11111111-1111-4111-8111-111111111111', $club->getId(), $season->getId()))
            ->setMatchDate(new DateTimeImmutable('2026-01-10'))
            ->setHomeAway(FixtureHomeAway::HOME)->setOpponentLabel('Adversaire')
            ->setVenueId($venueId), $status, new DateTimeImmutable, $this->em));
    }

    /**
     * La version de SOCLE à laquelle appartiennent les verrous de ce test. Depuis #8 la
     * purge d'un créneau est bornée à la COUCHE du créneau (un créneau de saison
     * n'emporte que les verrous du planning principal) : un scheduleId inventé ne
     * relèverait d'aucune couche et le test ne prouverait plus rien.
     */
    private function seasonVersionId(): string
    {
        if (!isset($this->seasonVersionId)) {
            $schedule = new Schedule;
            $schedule->setClubId($this->club->getId());
            $schedule->setSeasonId($this->season->getId());
            $schedule->setName('Socle');
            $schedule->setStatus(ScheduleStatus::COMPLETED);
            $this->linkSeededSchedule($schedule);
            $this->em->flush();
            $this->seasonVersionId = $schedule->getId();
        }

        return $this->seasonVersionId;
    }

    private function persistHardTemplate(string $teamId, string $venueId, int $day, string $start): string
    {
        return $this->persist((new ScheduleSlotTemplate)
            ->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setScheduleId($this->seasonVersionId())
            ->setTeamId($teamId)->setVenueId($venueId)->setDayOfWeek($day)
            ->setStartTime(new DateTimeImmutable($start))->setDurationMinutes(120)->setLockLevel(LockLevel::HARD));
    }

    /** @return string the persisted entity id */
    private function persist(object $entity): string
    {
        $this->ensureReferencedStructureOf($entity);
        $this->em->persist($entity);
        $this->em->flush();

        return method_exists($entity, 'getId') ? (string) $entity->getId() : '';
    }

    /**
     * P4-34 — l'ancre d'un `*PeriodOverride` doit EXISTER (FK + garde 422 depuis
     * cette PR) : un uuid décoratif ne passe plus. On provisionne un vrai plan de
     * période, comme en production.
     */
    private function periodPlanId(): string
    {
        $plan = (new SchedulePlan)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setType(SchedulePlanType::HOLIDAY)->setName('Période de test')
            ->setStartDate(new DateTimeImmutable('2026-02-15'))->setEndDate(new DateTimeImmutable('2026-02-28'));
        $this->em->persist($plan);
        $this->em->flush();

        return $plan->getId();
    }
}
