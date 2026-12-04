<?php

declare(strict_types=1);

namespace App\Tests\Integration\Plans;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\Venue;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\LockLevel;
use App\Enum\LockOrigin;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\ScheduleConstraintBuilder;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Promesse (lot 6, PR 8d, ligne 54 du plan, réécrit depuis la PR 1) : dans la demande au moteur d'une période, une équipe
 * décochée n'envoie ni la séance de sa réservation ni sa séance verrouillée ; un gymnase décoché perd les siennes. La
 * demande filtre d'elle-même : le décor décoche par l'entité, sans le geste qui retire les lignes (`PUT /api/plan_teams`,
 * prouvé par `features/chaque-planning-vit-dans-sa-bulle.feature`, scénario « Décocher une équipe… »).
 *
 * Jumeaux, cités : l'équipe décochée sort du roster (`Integration/ScheduleConstraintBuilderOverlayTest::
 * testOverlayExcludesDeactivatedTeam`) ; le gymnase décoché sort du payload, créneaux et règles (`::
 * testDisabledVenueLeavesThePayloadEntirely`) — aucun des deux ne lit les séances épinglées, que ce test relève.
 * Le geste de bout en bout (Wizard d'une période puis génération) : `frontend/tests/e2e/wizard-plan.spec.ts`.
 */
#[Group('integration')]
final class SidelinedTeamPinsTest extends KernelTestCase
{
    use ComposesPlanTeamsTrait;
    use ProvisionsPeriodPlanTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private Team $stays;

    private Team $sidelined;

    private Venue $mainGym;

    private Venue $cityGym;

    private string $planId;

    private int $versions = 0;

    /**
     * Une équipe décochée de la période n'envoie pas au moteur la séance de sa réservation, même si la ligne est restée
     * en base (la demande filtre, quel que soit le geste qui a décoché) ; témoin : la réservation d'une équipe cochée part.
     */
    public function testASidelinedTeamSendsNoReservedSession(): void
    {
        $this->reservation($this->sidelined, $this->mainGym, 2, '18:00');
        $this->reservation($this->stays, $this->mainGym, 3, '18:00');
        $this->teamLine($this->planId, $this->sidelined->getId())->setParticipating(false);
        $this->em->flush();

        $payload = $this->buildRegeneration();
        $pins = $this->pins($payload);

        self::assertNotContains($this->sidelined->getId(), $this->teamIds($payload), 'témoin : l\'équipe est bien décochée de la période');
        self::assertContains($this->pin($this->stays, $this->mainGym, 3, '18:00'), $pins, 'témoin : la réservation d\'une équipe cochée part au moteur');
        self::assertNotContains($this->pin($this->sidelined, $this->mainGym, 2, '18:00'), $pins, 'l\'équipe décochée n\'envoie pas la séance de sa réservation');
    }

    /**
     * Une équipe décochée de la période n'envoie pas au moteur, avec « Régénérer », sa séance verrouillée ; témoin : la
     * séance verrouillée d'une équipe cochée part.
     */
    public function testASidelinedTeamSendsNoLockedSession(): void
    {
        $this->completedVersionLocking($this->sidelined, $this->mainGym, 4, '19:00', $this->stays, 1, '19:00');
        $this->teamLine($this->planId, $this->sidelined->getId())->setParticipating(false);
        $this->em->flush();

        $payload = $this->buildRegeneration();
        $pins = $this->pins($payload);

        self::assertNotContains($this->sidelined->getId(), $this->teamIds($payload), 'témoin : l\'équipe est bien décochée de la période');
        self::assertContains($this->pin($this->stays, $this->mainGym, 1, '19:00'), $pins, 'témoin : la séance verrouillée d\'une équipe cochée part au moteur');
        self::assertNotContains($this->pin($this->sidelined, $this->mainGym, 4, '19:00'), $pins, 'l\'équipe décochée n\'envoie pas sa séance verrouillée');
    }

    /** Un gymnase décoché de la période perd, dans la demande, la séance réservée et la séance verrouillée qu'il porte. */
    public function testAnUncheckedVenueLosesItsReservedAndLockedSessions(): void
    {
        $this->reservation($this->stays, $this->cityGym, 1, '18:00');
        $this->reservation($this->stays, $this->mainGym, 3, '18:00');
        $this->completedVersionLocking($this->stays, $this->cityGym, 5, '20:00');
        self::getContainer()->get(PlanComposition::class)->venuesOf($this->planId)[$this->cityGym->getId()]->setParticipating(false);
        $this->em->flush();

        $pins = $this->pins($this->buildRegeneration());

        self::assertContains($this->pin($this->stays, $this->mainGym, 3, '18:00'), $pins, 'témoin : la réservation dans un gymnase coché part au moteur');
        self::assertNotContains($this->pin($this->stays, $this->cityGym, 1, '18:00'), $pins, 'le gymnase décoché perd la séance de sa réservation');
        self::assertNotContains($this->pin($this->stays, $this->cityGym, 5, '20:00'), $pins, 'le gymnase décoché perd sa séance verrouillée');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = uniqid('', true);
        $this->club = (new Club)->setName('Décochés ' . $uid)->setSlug('decoches-' . $uid)->setTimezone('Europe/Paris')
            ->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $this->ensureProductionPriorityTiers();

        $this->stays = $this->team('SM1', 1);
        $this->sidelined = $this->team('SF1', 1);
        $this->mainGym = $this->venue('Gymnase principal');
        $this->cityGym = $this->venue('Gymnase de la mairie');

        // Des vacances, nées du geste : les deux équipes (rang S) et les deux gymnases y naissent cochés.
        $entry = (new CalendarEntry)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setKind(CalendarEntryKind::PERIOD)->setPeriodType(CalendarEntryPeriodType::HOLIDAY)->setTitle('Vacances de Noël')
            ->setStartDate(new DateTimeImmutable('2025-12-22'))->setEndDate(new DateTimeImmutable('2025-12-26'));
        $this->em->persist($entry);
        $this->planId = $this->planIdOf($entry);
    }

    private function team(string $name, int $tier): Team
    {
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId('33333333-3333-3333-3333-333333333333')->setPriorityTierId($tier)->setName($name)->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        $this->setSocleTeam($this->season->getId(), $team->getId(), 2);

        return $team;
    }

    private function venue(string $name): Venue
    {
        $venue = new Venue;
        $venue->setClubId($this->club->getId());
        $venue->setSeasonId($this->season->getId());
        $venue->setName($name);
        $venue->setCanSplit(false);
        $venue->setSource('manual');
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    /** Une réservation d'équipe posée dans la période (sa grille, son plan). */
    private function reservation(Team $team, Venue $venue, int $day, string $start): void
    {
        $this->em->persist((new Reservation)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId($this->planId)->setTeamId($team->getId())->setVenueId($venue->getId())
            ->setDayOfWeek($day)->setStartTime(new DateTimeImmutable($start))->setDurationMinutes(90));
        $this->em->flush();
    }

    /**
     * Une version aboutie de la période, où le gestionnaire a verrouillé une séance (geste de la boucle de travail) ; une
     * seconde séance verrouillée, d'une autre équipe, quand le cas veut un témoin.
     */
    private function completedVersionLocking(Team $team, Venue $venue, int $day, string $start, ?Team $witness = null, int $witnessDay = 1, string $witnessStart = '19:00'): void
    {
        $version = $this->version(ScheduleStatus::COMPLETED);
        $this->persistLock($version, $team, $venue, $day, $start);
        if ($witness instanceof Team) {
            $this->persistLock($version, $witness, $venue, $witnessDay, $witnessStart);
        }
        $this->em->flush();
    }

    private function persistLock(Schedule $version, Team $team, Venue $venue, int $day, string $start): void
    {
        $this->em->persist((new ScheduleSlotTemplate)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setScheduleId($version->getId())->setTeamId($team->getId())->setVenueId($venue->getId())
            ->setDayOfWeek($day)->setStartTime(new DateTimeImmutable($start))->setDurationMinutes(90)
            ->setLockLevel(LockLevel::HARD)->setLockOrigin(LockOrigin::MANUAL));
    }

    private function version(ScheduleStatus $status): Schedule
    {
        $schedule = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setName('Vacances de Noël')->setStatus($status)->setSchedulePlanId($this->planId)->setVersionNumber(++$this->versions);
        $this->em->persist($schedule);
        $this->em->flush();

        return $schedule;
    }

    /**
     * La demande que « Régénérer » envoie : une version neuve du plan, qui reprend les verrous de la version aboutie.
     *
     * @return array<string, mixed>
     */
    private function buildRegeneration(): array
    {
        $next = $this->version(ScheduleStatus::DRAFT);

        return self::getContainer()->get(ScheduleConstraintBuilder::class)->buildForPlan($this->planId, $next->getSolverSeed(), $next->getId());
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function teamIds(array $payload): array
    {
        /** @var list<array{id: string}> $teams */
        $teams = $payload['teams'];

        return array_map(static fn (array $team): string => $team['id'], $teams);
    }

    /**
     * Les séances épinglées de la demande, par placement (équipe, gymnase, jour, heure).
     *
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function pins(array $payload): array
    {
        /** @var list<array{teamId: string, venueId: string, dayOfWeek: int, startTime: string}> $slots */
        $slots = $payload['slotTemplates'];

        return array_map(static fn (array $slot): string => \sprintf('%s|%s|%d|%s', $slot['teamId'], $slot['venueId'], $slot['dayOfWeek'], substr($slot['startTime'], 0, 5)), $slots);
    }

    private function pin(Team $team, Venue $venue, int $day, string $start): string
    {
        return \sprintf('%s|%s|%d|%s', $team->getId(), $venue->getId(), $day, $start);
    }
}
