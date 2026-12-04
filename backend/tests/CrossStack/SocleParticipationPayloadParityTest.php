<?php

declare(strict_types=1);

namespace App\Tests\CrossStack;

use App\Entity\Club;
use App\Entity\Constraint;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\SharedTrainingBlock;
use App\Entity\SharedTrainingBlockTeam;
use App\Entity\Team;
use App\Entity\TeamLink;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\LockLevel;
use App\Enum\LockOrigin;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamLinkType;
use App\Plans\PlanComposition;
use App\Service\ScheduleConstraintBuilder;
use App\Service\SchedulePlanProvisioner;
use App\Tests\ComposesPlanTeamsTrait;
use App\Tests\ComposesPlanVenuesTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\Integration\EngineRequestReferenceTest;
use App\Tests\Integration\Plans\SidelinedTeamPinsTest;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Promesse (lot 6, PR 4, ligne 18 du plan, axes *generation pipeline* et *constraint semantics*) : une équipe ou un
 * gymnase décoché du planning de saison sort de sa demande au moteur par les sept filtres de la demande d'une période —
 * l'équipe, les règles qui la visent ; le gymnase, ses créneaux, ses séances verrouillées, ses réservations, les règles
 * qui le nomment — et le groupe ou la passerelle perd l'équipe décochée ; les règles, séances et objets des autres
 * restent. Un cas par filtre, plus le groupe et la passerelle, chacun avec son témoin de ce qui reste. Lot 6, PR 8d :
 * la réservation et la séance verrouillée d'une équipe décochée ne partent pas non plus ; recochée, l'équipe repart avec
 * ses règles et ses passerelles à l'identique.
 *
 * Jumeaux, cités : la demande entière d'un socle où une équipe et un gymnase sont décochés, à l'octet
 * ({@see EngineRequestReferenceTest::testSocleWithATeamAndAVenueUnchecked}, référence 26, bloquante) ; les mêmes filtres
 * dans une période ({@see SidelinedTeamPinsTest}, `Integration/ScheduleConstraintBuilderOverlayTest`).
 *
 * Décor à l'EntityManager : SM1, U17F1, U15F1 ; le Gymnase Nord (lundi et mardi 18:00) et le Gymnase Sud (mercredi
 * et jeudi 18:00) au planning de saison. Chaque cas ajoute sa matière, décoche par la ligne du plan et lit la demande
 * composée pour le planning de saison (`buildForPlan`), cache du club purgé.
 */
#[Group('integration')]
final class SocleParticipationPayloadParityTest extends KernelTestCase
{
    use ComposesPlanTeamsTrait;
    use ComposesPlanVenuesTrait;
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private Club $club;

    private Season $season;

    private string $seasonPlanId;

    private Team $sm1;

    private Team $u17f;

    private Team $u15f;

    private Venue $nord;

    private Venue $sud;

    /** Filtre 1 : l'équipe décochée sort du roster ; les deux autres restent. */
    public function testAnUncheckedTeamLeavesTheRoster(): void
    {
        $this->uncheckTeam($this->u17f);

        $teams = array_column($this->listOf($this->build(), 'teams'), 'id');

        self::assertNotContains($this->u17f->getId(), $teams, 'U17F1, décochée, ne part pas au moteur');
        self::assertEqualsCanonicalizing([$this->sm1->getId(), $this->u15f->getId()], $teams, 'SM1 et U15F1 partent');
    }

    /** Filtre 2 : une règle qui vise l'équipe décochée ne part pas ; celle d'une autre équipe part. */
    public function testTheRulesAimedAtAnUncheckedTeamLeaveAndTheOthersStay(): void
    {
        $aimed = $this->rule(ConstraintScope::TEAM, $this->u17f->getId(), ConstraintFamily::TIME, ['minStartTime' => '18:00']);
        $other = $this->rule(ConstraintScope::TEAM, $this->sm1->getId(), ConstraintFamily::TIME, ['minStartTime' => '19:00']);
        $this->uncheckTeam($this->u17f);

        $rules = $this->listOf($this->build(), 'constraints');

        self::assertSame([], $this->rowsAiming($rules, $this->u17f->getId()), 'aucune règle ne vise U17F1, décochée');
        self::assertNotContains($aimed, array_column($rules, 'id'), 'la règle de U17F1 ne part pas');
        self::assertContains($other, array_column($rules, 'id'), 'la règle de SM1 part');
    }

    /** Filtre 3 : le gymnase décoché sort de la demande ; l'autre reste. */
    public function testAnUncheckedVenueLeavesTheRequest(): void
    {
        $this->uncheckVenue($this->sud);

        self::assertSame([$this->nord->getId()], array_column($this->listOf($this->build(), 'venues'), 'id'), 'seul le Gymnase Nord part au moteur');
    }

    /** Filtre 4 : les créneaux du gymnase décoché ne partent pas ; ceux de l'autre gymnase partent. */
    public function testTheSlotsOfAnUncheckedVenueLeave(): void
    {
        $this->uncheckVenue($this->sud);

        $slots = [];
        foreach ($this->listOf($this->build(), 'venues') as $venue) {
            $slots[(string) $venue['id']] = \is_array($venue['trainingSlots'] ?? null) ? \count($venue['trainingSlots']) : 0;
        }

        self::assertArrayNotHasKey($this->sud->getId(), $slots, 'aucun créneau du Gymnase Sud ne part');
        self::assertGreaterThan(0, $slots[$this->nord->getId()] ?? 0, 'les créneaux du Gymnase Nord partent');
    }

    /** Filtre 5 : une séance verrouillée de la version chargée dans le gymnase décoché ne part pas ; l'autre part. */
    public function testTheLockedSessionsOfAnUncheckedVenueLeave(): void
    {
        $this->loadedVersionLocking([[$this->sm1, $this->sud, 4], [$this->sm1, $this->nord, 2]]);
        $this->uncheckVenue($this->sud);

        $pins = $this->pins($this->build());

        self::assertContains($this->pin($this->sm1, $this->nord, 2), $pins, 'témoin : la séance verrouillée au Gymnase Nord part');
        self::assertNotContains($this->pin($this->sm1, $this->sud, 4), $pins, 'la séance verrouillée au Gymnase Sud, décoché, ne part pas');
    }

    /** Filtre 6 : une réservation dans le gymnase décoché ne part pas ; celle de l'autre gymnase part. */
    public function testTheReservationsOfAnUncheckedVenueLeave(): void
    {
        $this->reservation($this->sm1, $this->sud, 3);
        $this->reservation($this->u15f, $this->nord, 1);
        $this->uncheckVenue($this->sud);

        $pins = $this->pins($this->build());

        self::assertContains($this->pin($this->u15f, $this->nord, 1), $pins, 'témoin : la réservation au Gymnase Nord part');
        self::assertNotContains($this->pin($this->sm1, $this->sud, 3), $pins, 'la réservation au Gymnase Sud, décoché, ne part pas');
    }

    /** Filtre 7 : une règle qui nomme le gymnase décoché ne part pas ; celle qui nomme l'autre gymnase part. */
    public function testTheRulesNamingAnUncheckedVenueLeave(): void
    {
        $naming = $this->rule(ConstraintScope::TEAM, $this->sm1->getId(), ConstraintFamily::FACILITY, ['forbiddenVenueId' => $this->sud->getId()]);
        $other = $this->rule(ConstraintScope::TEAM, $this->u15f->getId(), ConstraintFamily::FACILITY, ['preferredVenueId' => $this->nord->getId()]);
        $this->uncheckVenue($this->sud);

        $rules = $this->listOf($this->build(), 'constraints');

        self::assertNotContains($naming, array_column($rules, 'id'), 'la règle qui nomme le Gymnase Sud, décoché, ne part pas');
        self::assertSame([], array_values(array_filter($rules, fn (array $row): bool => \in_array($this->sud->getId(), \is_array($row['config'] ?? null) ? $row['config'] : [], true) || $this->sud->getId() === ($row['scopeTargetId'] ?? null))), 'aucune règle ne nomme ni ne vise le Gymnase Sud');
        self::assertContains($other, array_column($rules, 'id'), 'la règle qui nomme le Gymnase Nord part');
    }

    /** Un groupe de trois perd l'équipe décochée et continue avec les deux autres. */
    public function testAGroupLosesTheUncheckedTeamAndKeepsTheOthers(): void
    {
        $block = $this->group([$this->sm1, $this->u15f, $this->u17f]);
        $this->uncheckTeam($this->u17f);

        $blocks = [];
        foreach ($this->listOf($this->build(), 'sharedBlocks') as $row) {
            $blocks[(string) $row['id']] = $row['teamIds'] ?? null;
        }

        self::assertArrayHasKey($block, $blocks, 'le groupe part : il garde deux membres cochés');
        self::assertEqualsCanonicalizing([$this->sm1->getId(), $this->u15f->getId()], $blocks[$block], 'le groupe perd U17F1, décochée, et garde SM1 et U15F1');
    }

    /** Une passerelle qui nomme l'équipe décochée ne part pas ; celle des deux autres part. */
    public function testALinkLosesTheUncheckedTeamAndTheOthersStay(): void
    {
        $this->link($this->u17f, $this->u15f);
        $kept = $this->link($this->sm1, $this->u15f);
        $this->uncheckTeam($this->u17f);

        $links = $this->listOf($this->build(), 'teamLinks');

        self::assertSame([], array_values(array_filter($links, fn (array $row): bool => \in_array($this->u17f->getId(), [$row['teamAId'] ?? null, $row['teamBId'] ?? null], true))), 'aucune passerelle ne nomme U17F1, décochée');
        self::assertSame([$kept], array_column($links, 'id'), 'la passerelle SM1 – U15F1 part');
    }

    /** Lot 6, PR 8d : une séance verrouillée de l'équipe décochée ne part pas ; celle d'une équipe cochée part. */
    public function testTheLockedSessionsOfAnUncheckedTeamLeave(): void
    {
        $this->loadedVersionLocking([[$this->u17f, $this->nord, 1], [$this->sm1, $this->nord, 2]]);
        $this->uncheckTeam($this->u17f);

        $pins = $this->pins($this->build());

        self::assertContains($this->pin($this->sm1, $this->nord, 2), $pins, 'témoin : la séance verrouillée de SM1 part');
        self::assertNotContains($this->pin($this->u17f, $this->nord, 1), $pins, 'la séance verrouillée de U17F1, décochée, ne part pas');
    }

    /** Lot 6, PR 8d : une réservation de l'équipe décochée ne part pas ; celle d'une équipe cochée part. */
    public function testTheReservationsOfAnUncheckedTeamLeave(): void
    {
        $this->reservation($this->u17f, $this->sud, 3);
        $this->reservation($this->u15f, $this->nord, 1);
        $this->uncheckTeam($this->u17f);

        $pins = $this->pins($this->build());

        self::assertContains($this->pin($this->u15f, $this->nord, 1), $pins, 'témoin : la réservation de U15F1 part');
        self::assertNotContains($this->pin($this->u17f, $this->sud, 3), $pins, 'la réservation de U17F1, décochée, ne part pas');
    }

    /**
     * Lot 6, PR 8d : décochée puis recochée, l'équipe repart avec ses règles et ses passerelles telles qu'avant (elles
     * dormaient, rien ne les a écrites) ; la demande les sérialise à l'identique.
     */
    public function testARecheckedTeamSendsItsRulesAndLinksAsBefore(): void
    {
        $this->rule(ConstraintScope::TEAM, $this->u17f->getId(), ConstraintFamily::TIME, ['minStartTime' => '18:00']);
        $this->link($this->u17f, $this->u15f);
        $before = $this->build();
        self::assertNotSame([], $this->rowsAiming($this->listOf($before, 'constraints'), $this->u17f->getId()), 'témoin : la règle de U17F1 part avant le geste');

        $this->uncheckTeam($this->u17f);
        $this->teamLine($this->seasonPlanId, $this->u17f->getId())->setParticipating(true);
        $this->em->flush();
        $after = $this->build();

        self::assertSame($this->listOf($before, 'constraints'), $this->listOf($after, 'constraints'), 'les règles repartent telles qu\'avant');
        self::assertSame($this->listOf($before, 'teamLinks'), $this->listOf($after, 'teamLinks'), 'les passerelles repartent telles qu\'avant');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $uid = uniqid('', true);
        $this->club = (new Club)->setName('Coches ' . $uid)->setSlug('coches-' . str_replace('.', '', $uid))->setTimezone('Europe/Paris')
            ->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);
        $this->em->flush();
        $this->scopeGucToClub($this->club->getId());
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        $this->em->flush();
        $this->seasonPlanId = SeasonPlanOf::id(self::getContainer(), $this->season->getId());
        $this->ensureProductionPriorityTiers();

        $this->sm1 = $this->team('SM1', 1);
        $this->u17f = $this->team('U17F1', 3);
        $this->u15f = $this->team('U15F1', 3);
        $this->nord = $this->venue('Gymnase Nord', [1, 2]);
        $this->sud = $this->venue('Gymnase Sud', [3, 4]);
        $this->layVenueLines($this->season->getId());
    }

    private function team(string $name, int $tier): Team
    {
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSportCategoryId('33333333-3333-3333-3333-333333333333')->setPriorityTierId($tier)->setName($name);
        $this->em->persist($team);
        $this->em->flush();
        $this->setSocleTeam($this->season->getId(), $team->getId(), 2);

        return $team;
    }

    /** @param list<int> $days un créneau à 18:00 ces jours-là, au planning de saison */
    private function venue(string $name, array $days): Venue
    {
        $venue = $this->newVenue($this->club->getId(), $this->season->getId(), $name)->setCanSplit(false);
        $this->em->flush();
        foreach ($days as $day) {
            $this->em->persist((new VenueTrainingSlot)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId($this->seasonPlanId)
                ->setVenueId($venue->getId())->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setCapacity(1));
        }
        $this->em->flush();

        return $venue;
    }

    /** Le geste de la case : l'équipe ne participe plus au planning de saison (sa ligne du plan). */
    private function uncheckTeam(Team $team): void
    {
        $this->teamLine($this->seasonPlanId, $team->getId())->setParticipating(false);
        $this->em->flush();
    }

    /** Le geste de la case : le gymnase ne participe plus au planning de saison (sa ligne du plan). */
    private function uncheckVenue(Venue $venue): void
    {
        $this->venueLine($this->seasonPlanId, $venue->getId())->setParticipating(false);
        $this->em->flush();
    }

    /** @param array<string, mixed> $config */
    private function rule(ConstraintScope $scope, string $targetId, ConstraintFamily $family, array $config): string
    {
        $rule = (new Constraint)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId($this->seasonPlanId)
            ->setName('Règle ' . $family->value)->setScope($scope)->setScopeTargetId($targetId)->setFamily($family)
            ->setRuleType(RuleIntensity::PREFERRED)->setConfig($config)->setIsActive(true);
        $this->em->persist($rule);
        $this->em->flush();

        return $rule->getId();
    }

    private function reservation(Team $team, Venue $venue, int $day): void
    {
        $this->em->persist((new Reservation)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setSchedulePlanId($this->seasonPlanId)->setTeamId($team->getId())->setVenueId($venue->getId())
            ->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90));
        $this->em->flush();
    }

    /**
     * Une version aboutie du planning de saison, chargée, où le gestionnaire a verrouillé ces séances (18:00).
     *
     * @param list<array{0: Team, 1: Venue, 2: int}> $locks
     */
    private function loadedVersionLocking(array $locks): void
    {
        $version = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setName('Planning de saison')->setStatus(ScheduleStatus::COMPLETED)->setSchedulePlanId($this->seasonPlanId);
        $this->em->persist($version);
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $provisioner->linkSchedule($version);
        $this->em->flush();
        foreach ($locks as [$team, $venue, $day]) {
            $this->em->persist((new ScheduleSlotTemplate)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setScheduleId($version->getId())->setTeamId($team->getId())->setVenueId($venue->getId())
                ->setDayOfWeek($day)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)
                ->setLockLevel(LockLevel::HARD)->setLockOrigin(LockOrigin::MANUAL));
        }
        $this->em->flush();
        $provisioner->pointLockSource($this->seasonPlanId, $version->getId());
    }

    /** @param list<Team> $teams */
    private function group(array $teams): string
    {
        $block = (new SharedTrainingBlock)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSchedulePlanId($this->seasonPlanId)->setCommonSessions(1);
        $this->em->persist($block);
        $this->em->flush();
        foreach ($teams as $team) {
            $this->em->persist((new SharedTrainingBlockTeam)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
                ->setSchedulePlanId($this->seasonPlanId)->setBlockId($block->getId())->setTeamId($team->getId()));
        }
        $this->em->flush();

        return $block->getId();
    }

    private function link(Team $a, Team $b): string
    {
        $link = (new TeamLink)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setTeamAId($a->getId())->setTeamBId($b->getId())->setLinkType(TeamLinkType::NOT_SIMULTANEOUS);
        $this->em->persist($link);
        $this->em->flush();
        // Lot 11 : la case de la passerelle dans chaque plan de la saison.
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->season->getId());

        return $link->getId();
    }

    /**
     * La demande du planning de saison, telle que la génération la compose (cache du club purgé avant).
     *
     * @return array<string, mixed>
     */
    private function build(): array
    {
        $cache = self::getContainer()->get('cache.schedule');
        self::assertInstanceOf(TagAwareCacheInterface::class, $cache);
        $cache->invalidateTags([ScheduleConstraintBuilder::cacheTag($this->club->getId())]);

        return self::getContainer()->get(ScheduleConstraintBuilder::class)->buildForPlan($this->seasonPlanId);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<array<string, mixed>>
     */
    private function listOf(array $payload, string $key): array
    {
        return array_values(array_filter(\is_array($payload[$key] ?? null) ? $payload[$key] : [], \is_array(...)));
    }

    /**
     * Les règles sérialisées qui visent cette équipe.
     *
     * @param list<array<string, mixed>> $rules
     *
     * @return list<array<string, mixed>>
     */
    private function rowsAiming(array $rules, string $teamId): array
    {
        return array_values(array_filter($rules, static fn (array $row): bool => $teamId === ($row['scopeTargetId'] ?? null)));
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
        return array_map(
            static fn (array $slot): string => \sprintf('%s|%s|%d|%s', $slot['teamId'] ?? '', $slot['venueId'] ?? '', $slot['dayOfWeek'] ?? 0, substr((string) ($slot['startTime'] ?? ''), 0, 5)),
            $this->listOf($payload, 'slotTemplates'),
        );
    }

    private function pin(Team $team, Venue $venue, int $day): string
    {
        return \sprintf('%s|%s|%d|18:00', $team->getId(), $venue->getId(), $day);
    }
}
