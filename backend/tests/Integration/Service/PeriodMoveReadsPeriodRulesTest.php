<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\Constraint;
use App\Entity\PriorityTier;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Sport;
use App\Entity\SportCategory;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Plans\SoclePlan;
use App\Service\ClubGenerationLock;
use App\Service\EngineClient;
use App\Service\MoveSlotService;
use App\Service\PeriodConstraintSelector;
use App\Service\RequestIdContext;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SchedulePlanProvisioner;
use App\Service\ScheduleProgressPublisher;
use App\Service\TeamCaseOccupancyGuard;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\HubInterface;

/**
 * Promesse (chantier « bulle », PR 3b, ligne 27 du plan) : déplacer une séance dans une période juge l'indisponibilité
 * d'un coach sur les règles de LA PÉRIODE (ses copies), jamais sur celles du planning de saison : le coach qui tient la
 * séance déplacée est celui que les règles de la période laissent libre.
 *
 * Décor : les U13 ont deux coachs principaux, Alice puis Bruno ; Alice est indisponible le jeudi dans une règle. La
 * séance des U13 d'une fermeture passe du mardi au jeudi 20:00 (verdict du moteur moqué, « oui »). Jumeau, cité :
 * `Security/SlotMoveVerdictTest::testAMoveStoresTheCoachImposedAtTheDestination` (le même calcul au planning de saison).
 */
#[Group('integration')]
final class PeriodMoveReadsPeriodRulesTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private const string ACCEPT = '{"valid":true,"violations":[],"metrics":{"solver_version":"cp-sat","nb_variables":0,"nb_constraints":0,"wall_time_ms":0}}';

    private EntityManagerInterface $em;

    /** L'indisponibilité d'Alice, ajoutée au planning de saison après la naissance de la fermeture, n'y joue pas : Alice tient la séance. */
    public function testAnUnavailabilityAddedInTheSeasonAfterThePeriodsBirthDoesNotApplyInIt(): void
    {
        $ctx = $this->seed();
        $slot = $this->closureSessionOnTuesday($ctx);
        $this->unavailableOnThursday($ctx, $ctx['alice']);

        $this->moveToThursday($slot, $ctx);

        self::assertSame($ctx['alice'], $this->storedCoachOf($slot, $ctx), 'la règle de saison née après la fermeture n\'est pas une règle de la fermeture : Alice reste libre le jeudi');
    }

    /** L'indisponibilité d'Alice, copiée dans la fermeture à sa naissance, y joue même supprimée depuis en saison : Bruno tient la séance. */
    public function testAnUnavailabilityCopiedInThePeriodAppliesEvenOnceRemovedFromTheSeason(): void
    {
        $ctx = $this->seed();
        $rule = $this->unavailableOnThursday($ctx, $ctx['alice']);
        $slot = $this->closureSessionOnTuesday($ctx);
        $this->em->remove($rule);
        $this->em->flush();

        $this->moveToThursday($slot, $ctx);

        self::assertSame($ctx['bruno'], $this->storedCoachOf($slot, $ctx), 'la copie de la règle dans la fermeture rend Alice indisponible le jeudi');
    }

    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * Club, saison, deux gymnases, la grille de saison au jeudi 20:00 du second (copiée par la fermeture à sa naissance),
     * l'équipe U13 et ses deux coachs principaux.
     *
     * @return array{clubId: string, seasonId: string, teamId: string, venue1: string, venue2: string, alice: string, bruno: string}
     */
    private function seed(): array
    {
        $suffix = bin2hex(random_bytes(4));
        $club = (new Club)->setName('Club ' . $suffix)->setSlug('pmr-' . $suffix)->setTimezone('Europe/Paris')->setLocale('fr');
        $this->em->persist($club);
        $this->em->flush();
        $clubId = $club->getId();
        $this->scopeGucToClub($clubId);
        $season = (new Season)->setClubId($clubId)->setName('2026-2027')->setStartDate(new DateTimeImmutable('2026-09-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $season->setTransitionData([]);
        $this->em->persist($season);
        $this->em->flush();
        $seasonId = $season->getId();

        $venueIds = [];
        foreach (['Gymnase Un', 'Gymnase Deux'] as $name) {
            $venue = $this->newVenue($clubId, $seasonId, $name);
            $this->em->persist($venue);
            $this->em->flush();
            $venueIds[] = $venue->getId();
        }
        foreach ([[$venueIds[0], 2, '18:00'], [$venueIds[1], 4, '20:00']] as [$venueId, $day, $time]) {
            $this->em->persist((new VenueTrainingSlot)->setClubId($clubId)->setSeasonId($seasonId)->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $seasonId))
                ->setVenueId($venueId)->setDayOfWeek($day)->setStartTime(DateTimeImmutable::createFromFormat('!H:i', $time))->setDurationMinutes(90)->setCapacity(1));
        }
        $this->em->flush();

        $sport = (new Sport)->setName('Basketball')->setSlug('bball-' . $suffix)->setIsActive(true);
        $this->em->persist($sport);
        $this->em->flush();
        $category = (new SportCategory)->setClubId($clubId)->setSportId($sport->getId())->setName('U13')->setIsCustom(false)->setSortOrder(0);
        $this->em->persist($category);
        $this->em->flush();
        $tier = $this->em->getRepository(PriorityTier::class)->find(1);
        if (!$tier instanceof PriorityTier) {
            $tier = (new PriorityTier)->setId(1)->setLabel('S')->setName('Senior')->setColor('#FF0000')->setOrToolsWeight(100)->setDefaultMinSessions(2);
            $this->em->persist($tier);
            $this->em->flush();
        }
        $team = (new Team)->setClubId($clubId)->setSeasonId($seasonId)->setSportCategoryId($category->getId())->setPriorityTierId($tier->getId())->setName('U13');
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($seasonId, [$team->getId() => ['sessionsPerWeek' => 2]]);
        $this->em->flush();

        $coaches = [];
        foreach (['Alice', 'Bruno'] as $firstName) {
            $coach = $this->newCoach($clubId, $seasonId, $firstName, 'Test');
            $this->em->persist($coach);
            $this->em->flush();
            $this->em->persist((new TeamCoach)->setClubId($clubId)->setSeasonId($seasonId)->setTeamId($team->getId())->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN));
            $this->em->flush();
            $coaches[] = $coach->getId();
        }

        return ['clubId' => $clubId, 'seasonId' => $seasonId, 'teamId' => $team->getId(), 'venue1' => $venueIds[0], 'venue2' => $venueIds[1], 'alice' => $coaches[0], 'bruno' => $coaches[1]];
    }

    /**
     * Une fermeture du club et son plan, nés maintenant ; une version terminée de la fermeture, non choisie, où les U13
     * s'entraînent le mardi à 18:00 au premier gymnase, séance tenue par Bruno.
     *
     * @param array{clubId: string, seasonId: string, teamId: string, venue1: string, venue2: string, alice: string, bruno: string} $ctx
     */
    private function closureSessionOnTuesday(array $ctx): ScheduleSlotTemplate
    {
        $entry = (new CalendarEntry)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::CLOSURE)->setTitle('Fermeture de février')
            ->setStartDate(new DateTimeImmutable('2027-02-08'))->setEndDate(new DateTimeImmutable('2027-02-14'));
        $this->em->persist($entry);
        $this->em->flush();
        // L'entrée figée de la génération connaît les deux coachs principaux des U13, Alice puis Bruno (la référence
        // que lit le déplacement, lot 12).
        $reference = [];
        foreach ([$ctx['alice'], $ctx['bruno']] as $coachId) {
            $link = $this->em->getRepository(TeamCoach::class)->findOneBy(['teamId' => $ctx['teamId'], 'coachId' => $coachId]);
            self::assertInstanceOf(TeamCoach::class, $link);
            $reference[] = ['id' => 'team-coach:' . $link->getId(), 'teamId' => $ctx['teamId'], 'type' => 'TEAM_COACH', 'value' => $coachId,
                'metadata' => ['coachId' => $coachId, 'role' => TeamCoachRole::MAIN->value]];
        }
        $schedule = (new Schedule)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setName('Fermeture')->setStatus(ScheduleStatus::COMPLETED)->setScore(80)
            ->setSnapshotData(['constraints' => $reference]);
        $this->linkSeededSchedule($schedule, $entry->getId());
        $this->em->flush();
        $slot = (new ScheduleSlotTemplate)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setScheduleId($schedule->getId())
            ->setTeamId($ctx['teamId'])->setVenueId($ctx['venue1'])->setDayOfWeek(2)
            ->setStartTime(DateTimeImmutable::createFromFormat('!H:i', '18:00'))->setDurationMinutes(90)->setCoachId($ctx['bruno']);
        $this->em->persist($slot);
        $this->em->flush();

        return $slot;
    }

    /**
     * La règle « indisponible le jeudi » du coach, rangée au planning de saison.
     *
     * @param array{clubId: string, seasonId: string, teamId: string, venue1: string, venue2: string, alice: string, bruno: string} $ctx
     */
    private function unavailableOnThursday(array $ctx, string $coachId): Constraint
    {
        $rule = (new Constraint)->setClubId($ctx['clubId'])->setSeasonId($ctx['seasonId'])->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $ctx['seasonId']))
            ->setName('Indisponible le jeudi')->setScope(ConstraintScope::COACH)->setScopeTargetId($coachId)
            ->setFamily(ConstraintFamily::COACH_AVAILABILITY)->setRuleType(RuleIntensity::HARD)->setConfig(['unavailableDays' => [4]])->setIsActive(true);
        $this->em->persist($rule);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($ctx['seasonId']);
        $this->em->flush();

        return $rule;
    }

    /** @param array{clubId: string, seasonId: string, teamId: string, venue1: string, venue2: string, alice: string, bruno: string} $ctx */
    private function moveToThursday(ScheduleSlotTemplate $slot, array $ctx): void
    {
        $this->service()->move($slot, 4, new DateTimeImmutable('20:00'), $ctx['venue2']);
    }

    /** @param array{clubId: string, seasonId: string, teamId: string, venue1: string, venue2: string, alice: string, bruno: string} $ctx */
    private function storedCoachOf(ScheduleSlotTemplate $slot, array $ctx): ?string
    {
        $this->em->clear();
        $this->scopeGucToClub($ctx['clubId']);
        $reloaded = $this->em->getRepository(ScheduleSlotTemplate::class)->find($slot->getId());
        self::assertInstanceOf(ScheduleSlotTemplate::class, $reloaded);
        self::assertSame(4, $reloaded->getDayOfWeek(), 'témoin : la séance a été déplacée au jeudi');

        return $reloaded->getCoachId();
    }

    private function service(): MoveSlotService
    {
        $container = self::getContainer();
        $hub = $this->createMock(HubInterface::class);
        $hub->method('publish')->willReturn('id');

        return new MoveSlotService(
            $this->em,
            $container->get(ClubGenerationLock::class),
            $container->get(ScheduleConstraintBuilder::class),
            $container->get(SchedulePlanProvisioner::class),
            new EngineClient(new MockHttpClient(new MockResponse(self::ACCEPT, ['http_code' => 200])), new RequestIdContext),
            new ScheduleProgressPublisher($hub),
            new NullLogger,
            new TeamCaseOccupancyGuard($this->em),
            $container->get(PeriodConstraintSelector::class),
            $container->get(SoclePlan::class),
        );
    }
}
