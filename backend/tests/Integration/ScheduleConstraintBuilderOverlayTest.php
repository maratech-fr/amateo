<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\CalendarEntry;
use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Coach;
use App\Entity\CoachWish;
use App\Entity\Constraint;
use App\Entity\PlanTeam;
use App\Entity\PlanVenue;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CalendarEntryKind;
use App\Enum\CalendarEntryPeriodType;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\Gender;
use App\Enum\LockLevel;
use App\Enum\LockOrigin;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Enum\VenuePeriodMode;
use App\Plans\PlanComposition;
use App\Plans\SoclePlan;
use App\Service\CoachWishTransferService;
use App\Service\PeriodConstraintSelector;
use App\Service\ScheduleConstraintBuilder;
use App\Tests\ComposesPlanConstraintsTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\CrossStack\CoachWishUnavailabilityGateTest;
use App\Tests\ProvisionsPeriodPlanTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Constraint semantics (NR): a closure overlay expands each closed venue into
 * per-team FACILITY HARD forbiddenVenueId constraints (the shape the engine
 * honors), reuses permanent + dated constraints, and never writes the base
 * schedule-input cache.
 */
#[Group('phase1')]
#[Group('integration')]
final class ScheduleConstraintBuilderOverlayTest extends KernelTestCase
{
    use ComposesPlanConstraintsTrait;
    use CreatesPeopleAndPlacesTrait;
    use CreatesReferencedStructureTrait;
    use ProvisionsPeriodPlanTrait;

    use TenantGucTrait;

    private const VENUE_CLOSED = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const VENUE_OPEN = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private EntityManagerInterface $em;

    private ScheduleConstraintBuilder $builder;

    public function testClosureOverlayRemovesTheClosedVenueSlots(): void
    {
        // P2-5 5b : un gymnase fermé sur TOUTE la fenêtre (closure Mon→Sun, config
        // sans dates → fallback tous-jours) perd TOUS ses créneaux du payload — plus
        // de forbiddenVenueId (l'engine ne le voit pas ; il ne peut simplement pas
        // l'utiliser, faute de créneau). Le forbid tous-jours est supprimé.
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $this->team($club, $season, 'U13');
        $this->permanentConstraint($club, $season);
        $entry = $this->closurePeriod($club, $season);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym fermé');
        $this->datedClosedVenueConstraint($club, $season, $entry);
        $this->venueSlot($club, $season, self::VENUE_CLOSED, null, 1); // lundi
        $this->venueSlot($club, $season, self::VENUE_CLOSED, null, 4); // jeudi
        $this->em->flush();

        $payload = $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId());

        // Plus AUCUN forbiddenVenueId (mécanisme supprimé).
        $forbidden = array_filter($payload['constraints'], static fn (array $c): bool => isset($c['config']['forbiddenVenueId']));
        self::assertCount(0, $forbidden, 'le forbid tous-jours est remplacé par le retrait de créneaux');
        // Fenêtre entière fermée → le gym n'a plus aucun créneau.
        self::assertSame([], $this->closedVenueWeekdays($schedule, $entry), 'un gym fermé toute la semaine perd tous ses créneaux');

        // Closure additive : la permanente reste.
        $names = array_map(static fn (array $c): string => $c['name'] ?? '', $payload['constraints']);
        self::assertContains('Contrainte permanente', $names);
    }

    public function testWeekClosureRemovesSlotsOnClosedDaysOnly(): void
    {
        // P2-5 5b — LE cœur : fermeture datée jeudi→dimanche sur une semaine pleine
        // lun→dim. Le gym GARDE ses créneaux lun/mar/mer (ouvert), PERD jeu/ven/sam/dim.
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        // Semaine Mon 2026-05-04 → Sun 2026-05-10 ; incident Thu 05-07 → Sun 05-10.
        // Entrée SANS la datée auto de closurePeriod (elle serait sans dates = tous-jours).
        // #8 : la grille de la période est une COPIE du modèle de saison, faite à la
        // naissance du plan — les créneaux de saison doivent donc exister AVANT.
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym fermé jeu-dim');
        foreach ([1, 2, 3, 4, 5, 6, 7] as $day) {
            $this->venueSlot($club, $season, self::VENUE_CLOSED, null, $day);
        }
        $this->em->flush();
        $entry = $this->bareClosurePeriod($club, $season, '2026-05-04', '2026-05-10');
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->datedClosedVenueConstraintDated($club, $season, $entry, '2026-05-07', '2026-05-10');
        $this->em->flush();

        $kept = $this->closedVenueWeekdays($schedule, $entry);
        sort($kept);
        self::assertSame([1, 2, 3], $kept, 'le gym reste ouvert lun-mer (hors incident), fermé jeu-dim');
    }

    /**
     * P2-38 (axe constraint semantics) — LE TEST DU LOT : une fermeture portée par l'entrée A
     * retire les créneaux du PAYLOAD d'un plan de l'entrée B dont la fenêtre recoupe ses dates.
     * Le défaut réel (terrain BCCL) : « Matéo en travaux » sur la période racine ne fermait pas
     * le gymnase pendant la semaine de reprise — le solveur y plaçait des séances en silence.
     */
    public function testAClosureCarriedByAnotherEntryRemovesThisPlansSlots(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym en travaux');
        // Grille de SAISON lun→dim, copiée à la naissance du plan B.
        foreach ([1, 2, 3, 4, 5, 6, 7] as $day) {
            $this->venueSlot($club, $season, self::VENUE_CLOSED, null, $day);
        }
        $this->em->flush();

        // Plan B : la semaine de reprise (lun 2026-05-04 → dim 2026-05-10).
        $entryB = $this->bareClosurePeriod($club, $season, '2026-05-04', '2026-05-10');
        $schedule = $this->overlaySchedule($club, $season, $entryB);

        // Entrée A : une AUTRE période (la racine), qui PORTE la fermeture jeu→dim 05-07→05-10.
        $entryA = $this->bareClosurePeriod($club, $season, '2026-05-01', '2026-05-31');
        $this->datedClosedVenueConstraintDated($club, $season, $entryA, '2026-05-07', '2026-05-10');
        $this->em->flush();

        $kept = $this->closedVenueWeekdays($schedule, $entryB);
        sort($kept);
        self::assertSame([1, 2, 3], $kept, 'la fermeture d’une AUTRE entrée retire les créneaux du plan aux bons jours (jeu-dim), garde lun-mer');

        // R5 — la fermeture transversale n'entre PAS dans la sélection de période (le sélecteur
        // ne charge que les datées de l'entrée du plan) : elle retire des créneaux SANS ajouter
        // le moindre warning au gate. Les trois sources de warning de sélection sont vides.
        $selection = self::getContainer()->get(PeriodConstraintSelector::class)
            ->selectForPlan($this->planIdOf($entryB));
        self::assertSame([], $selection->droppedForDisabledVenue, 'aucun warning « gymnase fermé » (R5)');
        self::assertSame([], $selection->partiallyAppliedForDisabledVenue, 'aucun warning « appliquée partiellement » (R5)');
        self::assertSame([], $selection->droppedForInertTag, 'aucun warning « tag inerte » (R5)');
    }

    /**
     * P2-38 — falsification : une fermeture d'une autre entrée ENTIÈREMENT hors de la fenêtre du
     * plan ne retire AUCUN créneau (la transversalité est bornée par le recoupement des dates).
     */
    public function testAClosureOutsideThisPlansWindowLeavesTheSlotsIntact(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym lointain');
        foreach ([1, 2, 3, 4, 5, 6, 7] as $day) {
            $this->venueSlot($club, $season, self::VENUE_CLOSED, null, $day);
        }
        $this->em->flush();

        $entryB = $this->bareClosurePeriod($club, $season, '2026-05-04', '2026-05-10');
        $schedule = $this->overlaySchedule($club, $season, $entryB);

        // Fermeture d'une autre entrée, en JUIN : hors de la fenêtre de mai de B.
        $entryA = $this->bareClosurePeriod($club, $season, '2026-06-01', '2026-06-30');
        $this->datedClosedVenueConstraintDated($club, $season, $entryA, '2026-06-10', '2026-06-20');
        $this->em->flush();

        $kept = $this->closedVenueWeekdays($schedule, $entryB);
        sort($kept);
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $kept, 'une fermeture hors fenêtre ne retire aucun créneau');
    }

    public function testHolidayOverlayRemovesTheClosedVenueSlots(): void
    {
        // Même mécanisme côté reprise (holiday) : le gym fermé perd ses créneaux.
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $this->permanentConstraint($club, $season);
        $entry = $this->holidayPeriod($club, $season);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym fermé');
        $this->datedClosedVenueConstraint($club, $season, $entry);
        $this->venueSlot($club, $season, self::VENUE_CLOSED, null, 2);
        $this->em->flush();

        $names = array_map(static fn (array $c): string => $c['name'] ?? '', $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['constraints']);
        self::assertContains('Contrainte permanente', $names, 'a CLUB permanent is inherited in a reprise');
        self::assertSame([], $this->closedVenueWeekdays($schedule, $entry), 'le gym fermé n’a plus de créneau côté reprise');
    }

    public function testOverlayBuildDoesNotWriteBaseCache(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $entry = $this->closurePeriod($club, $season);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        /** @var CacheItemPoolInterface&CacheInterface $pool */
        $pool = self::getContainer()->get('cache.schedule');
        $pool->invalidateTags([ScheduleConstraintBuilder::cacheTag($club->getId())]);

        $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId());

        self::assertFalse(
            $pool->getItem(ScheduleConstraintBuilder::cacheKey($club->getId(), $season->getId(), null))->isHit(),
            'overlay build must not populate the base schedule-input cache',
        );
    }

    public function testBaseBuildExcludesOverlaySlots(): void
    {
        [$club, $season] = $this->seed();
        // A base schedule with one slot, and an overlay schedule with one slot.
        $base = $this->overlaySchedule($club, $season, null, 'baaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $entry = $this->closurePeriod($club, $season);
        $overlay = $this->overlaySchedule($club, $season, $entry, 'ceeeeeee-eeee-4eee-8eee-eeeeeeeeeeee');
        $baseVenue = '10000000-0000-4000-8000-000000000001';
        $overlayVenue = '20000000-0000-4000-8000-000000000002';
        $this->slot($base, $baseVenue);
        $this->slot($overlay, $overlayVenue);
        // Le payload de saison reprend la version chargée : une version terminée.
        $base->setStatus(ScheduleStatus::COMPLETED);
        $this->em->flush();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        $venues = array_map(static fn (array $s): string => $s['venueId'], $payload['slotTemplates']);
        self::assertContains($baseVenue, $venues, 'base slots feed the base build');
        self::assertNotContains($overlayVenue, $venues, 'overlay slots must NOT leak into the base build');
    }

    public function testOverlayExcludesDeactivatedTeam(): void
    {
        [$club, $season] = $this->seed();
        $teamA = $this->team($club, $season, 'U11');
        $teamB = $this->team($club, $season, 'U13');
        $entry = $this->holidayPeriod($club, $season);
        $this->teamOverride($club, $season, $entry, $teamB, false, null); // B off for the period
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        $ids = array_map(static fn (array $t): string => $t['id'], $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['teams']);

        self::assertContains($teamA->getId(), $ids, 'an active team is placed');
        self::assertNotContains($teamB->getId(), $ids, 'a team deactivated for the period gets no sessions');
    }

    public function testOverlayHonorsSessionsPerWeekOverride(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season, 'U11'); // seasonal sessionsPerWeek defaults to 2
        $entry = $this->holidayPeriod($club, $season);
        $this->teamOverride($club, $season, $entry, $team, true, 1); // reduced to 1 for the period
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        $teams = $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['teams'];
        $serialized = array_values(array_filter($teams, static fn (array $t): bool => $t['id'] === $team->getId()))[0];

        self::assertSame(1, $serialized['sessionsPerWeek'], 'the period override replaces the seasonal volume');
    }

    public function testOverlaySlotsAreAdditiveAndBaseExcludesPeriodSlots(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $entry = $this->holidayPeriod($club, $season);
        $seasonalVenue = $this->venue($club, $season, '10000000-0000-4000-8000-000000000011', 'Gym socle');
        $cityVenue = $this->venue($club, $season, '20000000-0000-4000-8000-000000000022', 'Gym mairie');
        $this->venueSlot($club, $season, $seasonalVenue->getId(), null); // seasonal
        $this->venueSlot($club, $season, $cityVenue->getId(), $this->planIdOf($entry)); // prêté à CE plan
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        // Overlay build: seasonal ∪ period (additive).
        $overlayVenues = $this->venuesBySlotCount($this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['venues']);
        self::assertSame(1, $overlayVenues[$seasonalVenue->getId()], 'seasonal slot kept in the overlay');
        self::assertSame(1, $overlayVenues[$cityVenue->getId()], 'the city-lent period slot is added');

        // Base build: the period slot must NOT leak in.
        $baseVenues = $this->venuesBySlotCount($this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()))['venues']);
        self::assertSame(1, $baseVenues[$seasonalVenue->getId()], 'seasonal slot feeds the base');
        self::assertSame(0, $baseVenues[$cityVenue->getId()], 'period slot never leaks into the base plan');
    }

    public function testSessionOverrideDoesNotLeakIntoASubsequentBaseBuild(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season, 'U11'); // seasonal sessionsPerWeek = 2
        $entry = $this->holidayPeriod($club, $season);
        $this->teamOverride($club, $season, $entry, $team, true, 1);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        // Overlay build sets the session-override map on the shared builder instance…
        $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId());
        // …a later base build on the SAME instance must NOT inherit it.
        $baseTeams = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()))['teams'];
        $serialized = array_values(array_filter($baseTeams, static fn (array $t): bool => $t['id'] === $team->getId()))[0];

        self::assertSame(2, $serialized['sessionsPerWeek'], 'the base plan keeps the seasonal volume — no override leak');
    }

    /**
     * NR #8 (fondateur 2026-07-24) — UNE PÉRIODE POSSÈDE SA GRILLE : à la naissance du
     * plan, les créneaux de saison sont COPIÉS. La période ne lit ensuite QUE les siens —
     * un créneau de saison ajouté APRÈS n'y entre pas, et la saison n'est jamais modifiée.
     */
    public function testPeriodGridIsACopyTakenAtPlanBirth(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $venue = $this->venue($club, $season, '10000000-0000-4000-8000-0000000000f1', 'Gym Barros');
        $this->venueSlot($club, $season, $venue->getId(), null, 2); // saison, AVANT la période
        $this->em->flush();

        $entry = $this->holidayPeriod($club, $season); // ← naissance du plan : copie
        $schedule = $this->overlaySchedule($club, $season, $entry);
        // Un créneau de saison ajouté APRÈS coup : la période ne le voit pas.
        $this->venueSlot($club, $season, $venue->getId(), null, 4);
        $this->em->flush();

        $counts = $this->venuesBySlotCount($this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['venues']);
        self::assertSame(1, $counts[$venue->getId()], 'la période porte la copie prise à sa naissance, et rien d’autre');

        // Le planning principal garde ses deux créneaux : la copie ne lui a rien pris.
        $base = $this->venuesBySlotCount($this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()))['venues']);
        self::assertSame(2, $base[$venue->getId()], 'le planning principal n’est jamais modifié');
    }

    /**
     * NR #8 — gymnase DÉSACTIVÉ : il sort entièrement du payload (créneaux, gymnase,
     * verrous, réservations) et aucune contrainte ne peut plus le nommer — un id fantôme
     * rendrait le solve INFEASIBLE. Rien n'est détruit pour autant.
     */
    public function testDisabledVenueLeavesThePayloadEntirely(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $kept = $this->venue($club, $season, '10000000-0000-4000-8000-0000000000a1', 'Gym gardé');
        $off = $this->venue($club, $season, '10000000-0000-4000-8000-0000000000a2', 'Gym désactivé');
        $this->venueSlot($club, $season, $kept->getId(), null, 1);
        $this->venueSlot($club, $season, $off->getId(), null, 2);
        $this->em->flush();

        $entry = $this->holidayPeriod($club, $season);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $facility = new Constraint;
        $facility->setClubId($club->getId());
        $facility->setSeasonId($season->getId());
        $facility->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $facility->setName('Gym désactivé interdit');
        $facility->setScope(ConstraintScope::FACILITY);
        $facility->setFamily(ConstraintFamily::FACILITY);
        $facility->setRuleType(RuleIntensity::HARD);
        $facility->setScopeTargetId($off->getId());
        $facility->setCalendarEntryId($entry->getId());
        $this->ensureReferencedStructureOf($facility, withPlanLines: true);
        $this->em->persist($facility);
        $this->venueMode($club, $season, $entry, $off->getId(), VenuePeriodMode::DISABLED);
        $this->em->flush();

        $payload = $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId());
        $venueIds = array_map(static fn (array $v): string => $v['id'], $payload['venues']);

        self::assertContains($kept->getId(), $venueIds, 'un gymnase normal reste dans le payload');
        self::assertNotContains($off->getId(), $venueIds, 'le gymnase désactivé sort du payload');
        foreach ($payload['constraints'] as $row) {
            if (\is_array($row)) {
                self::assertNotSame($off->getId(), $row['scopeTargetId'] ?? null, 'aucune contrainte ne nomme un gymnase absent du payload');
            }
        }

        // Rien n'a été détruit : les créneaux de la période existent toujours en base.
        $this->em->clear();
        self::assertCount(
            1,
            $this->em->getRepository(VenueTrainingSlot::class)->findBy(['schedulePlanId' => $this->planIdOf($entry), 'venueId' => $off->getId()]),
            'désactiver n’est pas supprimer — les créneaux de la période survivent',
        );
    }

    /**
     * NR indispo informative (§7.1 constraint semantics) — un gymnase DÉSACTIVÉ court-circuite
     * son masque : il sort entièrement du payload, un masque OPEN ne le ressuscite pas (dormant).
     */
    public function testDisabledVenueShortCircuitsItsMask(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym désactivé');
        foreach ([1, 2, 3, 4, 5, 6, 7] as $day) {
            $this->venueSlot($club, $season, self::VENUE_CLOSED, null, $day);
        }
        $this->em->flush();
        $entry = $this->holidayPeriod($club, $season);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        // DÉSACTIVÉ + masque {lundi: OPEN} : le masque est DORMANT, le gymnase reste hors payload.
        $this->venueOverride($club, $season, $entry, self::VENUE_CLOSED, VenuePeriodMode::DISABLED, [1 => 'OPEN']);
        $this->em->flush();

        $venueIds = array_map(static fn (array $v): string => $v['id'], $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['venues']);
        self::assertNotContains(self::VENUE_CLOSED, $venueIds, 'un gymnase désactivé sort du payload — son masque OPEN ne le ressuscite pas');
    }

    /**
     * NR indispo informative — BLANK compose avec le masque : l'incident redevient informatif
     * (jour fermé rouvert), le masque CLOSED ferme son jour. Incident jeudi + BLANK + masque
     * {samedi: CLOSED} → le gymnase garde tous ses jours SAUF le samedi (le jeudi revient).
     */
    public function testBlankComposesWithTheMask(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym BLANK + masque');
        foreach ([1, 2, 3, 4, 5, 6, 7] as $day) {
            $this->venueSlot($club, $season, self::VENUE_CLOSED, null, $day);
        }
        $this->em->flush();
        $entry = $this->bareClosurePeriod($club, $season, '2026-05-04', '2026-05-10');
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->datedClosedVenueConstraintDated($club, $season, $entry, '2026-05-07', '2026-05-07'); // incident jeudi
        $this->venueOverride($club, $season, $entry, self::VENUE_CLOSED, VenuePeriodMode::BLANK, [6 => 'CLOSED']);
        $this->em->flush();

        $kept = $this->closedVenueWeekdays($schedule, $entry);
        sort($kept);
        self::assertSame([1, 2, 3, 4, 5, 7], $kept, 'BLANK rouvre le jeudi (incident informatif), le masque ferme le samedi');
    }

    /**
     * NR indispo informative — construire le payload NE MODIFIE PAS le masque d'un gymnase
     * désactivé : il reste DORMANT et STOCKÉ, prêt à revenir à la réactivation.
     */
    public function testDisabledVenueMaskStaysStoredAfterBuild(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym dormant');
        $this->venueSlot($club, $season, self::VENUE_CLOSED, null, 2);
        $this->em->flush();
        $entry = $this->holidayPeriod($club, $season);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $override = $this->venueOverride($club, $season, $entry, self::VENUE_CLOSED, VenuePeriodMode::DISABLED, [6 => 'CLOSED']);
        $this->em->flush();
        $overrideId = $override->getId();

        $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId());

        $this->em->clear();
        self::assertSame([6 => 'CLOSED'], $this->em->getRepository(PlanVenue::class)->find($overrideId)?->getDayOverrides(), 'le masque dormant survit intact à un build (lecture seule)');
    }

    public function testOverlayDropsConstraintDisabledForPeriod(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $permanent = $this->permanentConstraint($club, $season);
        $entry = $this->closurePeriod($club, $season);
        $this->constraintOverride($club, $season, $entry, $permanent, false); // disabled for this period
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        // Base plan still carries the permanent constraint (sparse diff — base untouched)…
        $baseNames = array_map(static fn (array $c): string => $c['name'] ?? '', $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()))['constraints']);
        self::assertContains('Contrainte permanente', $baseNames, 'the base plan keeps the constraint');

        // …but the overlay drops the constraint the manager disabled for the period.
        $overlayNames = array_map(static fn (array $c): string => $c['name'] ?? '', $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['constraints']);
        self::assertNotContains('Contrainte permanente', $overlayNames, 'a constraint disabled for the period is not honored in the overlay');
    }

    public function testOverlayKeepsConstraintWithActiveOverride(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'U11');
        $permanent = $this->permanentConstraint($club, $season);
        $entry = $this->closurePeriod($club, $season);
        $this->constraintOverride($club, $season, $entry, $permanent, true); // explicit active = no-op
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        $overlayNames = array_map(static fn (array $c): string => $c['name'] ?? '', $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['constraints']);
        self::assertContains('Contrainte permanente', $overlayNames, 'only isActive=false drops the constraint');
    }

    public function testRepriseDisablesTeamCoachFacilityPermanentsByDefault(): void
    {
        // PR C (décision fondateur 2026-10-10) : en vacances, seules les permanentes de portée
        // CLUB sont héritées par défaut. ÉQUIPE, COACH et GYMNASE sont OFF — même pour une équipe
        // qui reprend. (Avant PR C, une TEAM d'équipe active ÉTAIT gardée.)
        [$club, $season] = $this->seed();
        $active = $this->team($club, $season, 'SM1'); // reprend (Fanion, actif)
        $paused = $this->team($club, $season, 'U11'); // en pause pour la période
        $this->permanentScoped($club, $season, ConstraintScope::CLUB, null, 'Club perm');
        $this->permanentScoped($club, $season, ConstraintScope::TEAM, $active->getId(), 'Team active perm');
        $this->permanentScoped($club, $season, ConstraintScope::TEAM, $paused->getId(), 'Team paused perm');
        $this->permanentScoped($club, $season, ConstraintScope::COACH, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'Coach perm');
        $this->permanentScoped($club, $season, ConstraintScope::FACILITY, 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'Facility perm');
        // Le plan des vacances naît après les règles : leurs lignes sont au défaut de sa nature.
        $entry = $this->holidayPeriod($club, $season);
        $this->teamOverride($club, $season, $entry, $paused, false, null);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        $names = array_map(static fn (array $c): string => $c['name'] ?? '', $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['constraints']);
        self::assertContains('Club perm', $names, 'CLUB reste hérité par défaut en vacances');
        self::assertNotContains('Team active perm', $names, 'une contrainte d\'ÉQUIPE est OFF par défaut en vacances, même si l\'équipe reprend (PR C)');
        self::assertNotContains('Team paused perm', $names, 'une contrainte d\'équipe en pause reste hors payload de toute façon');
        self::assertNotContains('Coach perm', $names, 'une contrainte COACH est OFF par défaut en vacances (PR C)');
        self::assertNotContains('Facility perm', $names, 'une contrainte GYMNASE est OFF par défaut en vacances (inchangé)');
    }

    /**
     * Variante PÉRIODE de {@see CoachWishUnavailabilityGateTest} : ce que le
     * transfert d'une doléance écrit part bien dans le payload du plan de période, alors qu'une
     * contrainte COACH ou TEAM PERMANENTE y est coupée par défaut en vacances.
     */
    public function testATransferredWishReachesThePeriodPayload(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season, 'U15');
        $coach = $this->newCoach($club->getId(), $season->getId(), 'Karim', 'Benali');
        $this->em->persist($coach);
        $this->em->flush();
        $this->em->persist((new TeamCoach)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setTeamId($team->getId())->setCoachId($coach->getId())->setRole(TeamCoachRole::MAIN));
        $entry = $this->holidayPeriod($club, $season);
        $this->em->flush();
        $planId = $this->planIdOf($entry);
        $wish = (new CoachWish)->setClubId($club->getId())->setSeasonId($season->getId())
            ->setCalendarEntryId($entry->getId())->setWeekStart(new DateTimeImmutable('2026-05-04'))
            ->setTeamId($team->getId())->setCoachId($coach->getId())->setSlotsWanted(1)
            ->setUnavailableDays([5])->setStaffUnavailability([['coachId' => $coach->getId(), 'days' => [4]]]);
        $this->ensureReferencedStructureOf($wish, withPlanLines: true);
        $this->em->persist($wish);
        $this->em->flush();

        self::getContainer()->get(CoachWishTransferService::class)->transfer($club->getId(), $season->getId(), [$wish->getId()]);

        $byName = array_column($this->builder->buildForPlan($planId)['constraints'], null, 'name');
        self::assertSame(['unavailableDays' => [4]], $byName['Indisponibilité de Karim Benali (doléances U15)']['config'] ?? null);
        self::assertSame(['forbiddenDays' => [5]], $byName['Jours interdits U15 (doléances)']['config'] ?? null);
    }

    public function testRepriseOverrideDeviatesFromDefault(): void
    {
        // Un override explicite dévie du défaut dans les DEUX sens : il retire un CLUB gardé, et il
        // ramène une TEAM/COACH/GYMNASE désactivée par défaut. Les « ramène » prouvent aussi que le
        // « NotContains par défaut » du test ci-dessus n'est pas creux : kept, ces noms APPARAISSENT.
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season, 'SM1');
        $entry = $this->holidayPeriod($club, $season);
        $clubC = $this->permanentScoped($club, $season, ConstraintScope::CLUB, null, 'Club perm');
        $teamC = $this->permanentScoped($club, $season, ConstraintScope::TEAM, $team->getId(), 'Team perm');
        $coachC = $this->permanentScoped($club, $season, ConstraintScope::COACH, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'Coach perm');
        $facilityC = $this->permanentScoped($club, $season, ConstraintScope::FACILITY, 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'Facility perm');
        $this->constraintOverride($club, $season, $entry, $clubC, false); // drop a CLUB kept by default
        $this->constraintOverride($club, $season, $entry, $teamC, true); // bring back a TEAM off by default
        $this->constraintOverride($club, $season, $entry, $coachC, true); // bring back a COACH off by default
        $this->constraintOverride($club, $season, $entry, $facilityC, true); // keep a FACILITY dropped by default
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        $names = array_map(static fn (array $c): string => $c['name'] ?? '', $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['constraints']);
        self::assertNotContains('Club perm', $names, 'an explicit isActive=false drops a CLUB kept by default');
        self::assertContains('Team perm', $names, 'an explicit isActive=true brings back a TEAM off by default (PR C)');
        self::assertContains('Coach perm', $names, 'an explicit isActive=true brings back a COACH off by default (PR C)');
        self::assertContains('Facility perm', $names, 'an explicit isActive=true keeps a FACILITY dropped by default');
    }

    public function testRepriseDropsTeamConstraintForPausedTeamEvenIfKept(): void
    {
        [$club, $season] = $this->seed();
        $paused = $this->team($club, $season, 'U11');
        $entry = $this->holidayPeriod($club, $season);
        $this->teamOverride($club, $season, $entry, $paused, false, null); // en pause
        $c = $this->permanentScoped($club, $season, ConstraintScope::TEAM, $paused->getId(), 'Paused team perm');
        $this->constraintOverride($club, $season, $entry, $c, true); // le gestionnaire la GARDE explicitement
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        $names = array_map(static fn (array $c): string => $c['name'] ?? '', $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['constraints']);
        self::assertNotContains('Paused team perm', $names, 'a TEAM constraint targeting a paused team never ships (no ghost teamId), even if explicitly kept');
    }

    /**
     * V1 (NR, axes constraint semantics + planning lifecycle) — LES VERROUS D'UNE PÉRIODE SURVIVENT
     * À « RÉGÉNÉRER ». Une version NUE n'a aucun slotTemplate propre : le builder GREFFE les HARD de
     * la version SOURCE du plan, en forme CANONIQUE (id dérivé du PLACEMENT, suggestion à null), pour
     * que le hash de structure reste stable d'une génération à l'autre. Un créneau repassé NONE (un
     * RÉSULTAT de solve, plus un verrou) ne revient PAS.
     */
    public function testPeriodHardLocksAreInheritedInCanonicalFormAndNoneIsNot(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season, 'SM1');
        $this->venue($club, $season, self::VENUE_OPEN, 'Gym actif'); // avant la naissance du plan : coché
        $entry = $this->closurePeriod($club, $season);
        $planId = $this->planIdOf($entry);

        // Version SOURCE : COMPLETED, un verrou HARD (MANUAL) + un créneau NONE (résultat de solve).
        $source = $this->overlaySchedule($club, $season, $entry);
        $source->setStatus(ScheduleStatus::COMPLETED);
        $this->lockedSlot($source, $team->getId(), self::VENUE_OPEN, 2, '18:00', LockLevel::HARD, LockOrigin::MANUAL);
        $this->lockedSlot($source, $team->getId(), self::VENUE_OPEN, 2, '19:00', LockLevel::NONE, null);
        $this->em->flush();

        // Build PRÉ-GÉNÉRATION (scheduleId null = la version nue n'a rien de propre) : le HARD de la
        // source est hérité, le NONE non.
        $slots = $this->builder->buildForPlan($planId)['slotTemplates'];

        self::assertCount(1, $slots, 'seul le verrou HARD de la source est hérité (le NONE ne revient pas)');
        self::assertSame(LockLevel::HARD->value, $slots[0]['lockLevel']);
        self::assertSame(
            $team->getId() . ':' . self::VENUE_OPEN . ':2:18:00',
            $slots[0]['id'],
            'id CANONIQUE dérivé du placement (team:venue:jour:HH:MM), jamais l’id de ligne scopé par version',
        );
        self::assertSame('18:00:00', $slots[0]['startTime']);
        self::assertNull($slots[0]['pendingConstraintSuggestion'], 'forme canonique : suggestion à null');
    }

    /**
     * V1 (NR) — dédup par PLACEMENT, le propre gagnant. Un verrou HARD hérité qui coïncide avec une
     * RÉSERVATION du plan (déjà dans le payload) ne double pas : la réservation gagne.
     */
    public function testInheritedHardLockIsDedupedByPlacement(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season, 'SM1');
        $this->venue($club, $season, self::VENUE_OPEN, 'Gym actif'); // avant la naissance du plan : coché
        $entry = $this->closurePeriod($club, $season);
        $planId = $this->planIdOf($entry);

        $source = $this->overlaySchedule($club, $season, $entry);
        $source->setStatus(ScheduleStatus::COMPLETED);
        $this->lockedSlot($source, $team->getId(), self::VENUE_OPEN, 2, '18:00', LockLevel::HARD, LockOrigin::MANUAL);
        $this->planReservation($club, $season, $planId, $team->getId(), self::VENUE_OPEN, 2, '18:00');
        $this->em->flush();

        $slots = $this->builder->buildForPlan($planId)['slotTemplates'];

        $atPlacement = array_values(array_filter(
            $slots,
            static fn (array $s): bool => self::VENUE_OPEN === $s['venueId'] && 2 === $s['dayOfWeek'] && '18:00:00' === $s['startTime'],
        ));
        self::assertCount(1, $atPlacement, 'un seul créneau au placement partagé : la réservation gagne, le HARD hérité ne double pas');
    }

    /**
     * P2-9ter NR-2, réécrit au lot 4 PR 5 — avant toute génération, la demande d'un plan de période est celle de sa
     * version, verrous de version mis à part : c'est ce qui rend le récap calculable sans version.
     *
     * La moitié « le chemin scalaire égale `buildForOverlay` » est retirée : `buildForOverlay` et `buildForPeriodPlan`
     * n'existent plus, `buildForPlan` est le seul chemin (deux appels identiques ne prouvaient plus rien). Filet de la
     * promesse « une seule source de la demande » : `Integration/EngineRequestReferenceTest` (références 12 et 13,
     * périodes, générées par le handler réel et comparées à l'octet).
     */
    public function testBeforeGenerationOnlyTheVersionLocksDistinguishThePeriodRequest(): void
    {
        [$club, $season] = $this->seed();
        $active = $this->team($club, $season, 'SM1');
        $paused = $this->team($club, $season, 'U11');
        $this->permanentConstraint($club, $season);
        $this->venue($club, $season, self::VENUE_CLOSED, 'Gym désactivé');
        $this->venue($club, $season, self::VENUE_OPEN, 'Gym actif');
        // Le plan de la fermeture naît après la règle et les gymnases : leurs lignes sont au défaut de sa nature.
        $entry = $this->closurePeriod($club, $season);
        $this->teamOverride($club, $season, $entry, $paused, false, null);
        $this->venueMode($club, $season, $entry, self::VENUE_CLOSED, VenuePeriodMode::DISABLED);
        $this->venueSlot($club, $season, self::VENUE_CLOSED, null, 2);
        // Un gymnase ACTIF, pour y poser le verrou de version. ⚠ Le poser sur
        // VENUE_CLOSED (désactivé juste au-dessus) le ferait filtrer par
        // `disabledVenueIds` : les deux `slotTemplates` seraient vides et la comparaison
        // serait satisfaite POUR UNE AUTRE RAISON.
        $this->venueSlot($club, $season, self::VENUE_OPEN, null, 2);
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->slot($schedule, self::VENUE_OPEN);
        // L'équipe du verrou naît avec lui, après la naissance du plan : sa ligne de période est décochée, et une équipe
        // décochée ne part pas au moteur (lot 6 PR 8d). On la coche, sinon le verrou tomberait pour une autre raison.
        $lockTeamLine = $this->em->getRepository(PlanTeam::class)->findOneBy(['schedulePlanId' => $this->planIdOf($entry), 'teamId' => '99999999-9999-4999-8999-999999999999']);
        self::assertInstanceOf(PlanTeam::class, $lockTeamLine, 'l\'équipe du verrou a sa ligne dans le plan de période');
        $this->em->persist($lockTeamLine->setParticipating(true));
        $this->em->flush();

        $withVersion = $this->builder->buildForPlan($this->planIdOf($entry), $schedule->getSolverSeed(), $schedule->getId());
        self::assertNotSame([], $withVersion['teams'] ?? [], 'garde : le seed doit produire un payload non vide');
        self::assertContains($active->getId(), array_map(static fn (array $t): string => $t['id'], $withVersion['teams']));

        // Avant génération : aucun `Schedule`, donc aucun ScheduleSlotTemplate — et TOUT
        // le reste du payload est identique. C'est ce qui rend le récap calculable.
        $preGeneration = $this->builder->buildForPlan($this->planIdOf($entry), $schedule->getSolverSeed());
        // Garde réelle : le verrou DOIT survivre au filtre gymnases quand on passe un
        // scheduleId. C'est CETTE assertion qui a du mordant — la poser sur un gymnase
        // désactivé (première version de ce test) donnait deux tableaux vides et une
        // comparaison satisfaite pour une tout autre raison.
        self::assertCount(1, $withVersion['slotTemplates'] ?? [], 'le verrou de version doit survivre au filtre gymnases');
        // Celle-ci DOCUMENTE le mode pré-génération sans pouvoir tomber : `scheduleId`
        // étant NOT NULL sur l'entité, la requête rendrait `[]` même sans court-circuit.
        self::assertSame([], $preGeneration['slotTemplates'] ?? null, 'pas de version ⇒ pas de verrou de version');

        unset($withVersion['slotTemplates'], $preGeneration['slotTemplates']);
        self::assertSame($withVersion, $preGeneration, 'seuls les slotTemplates distinguent le mode pré-génération');
    }

    /**
     * P2-9ter NR-3 — le cache du payload est scopé PAR SAISON.
     *
     * La clé ne portait que le `clubId` alors que `buildForPlan` reçoit un
     * `seasonId` : un club à deux saisons se voyait resservir le payload de l'autre.
     */
    public function testCacheIsScopedPerSeason(): void
    {
        [$club, $seasonA] = $this->seed();
        $this->team($club, $seasonA, 'SM1');
        $this->em->flush();

        $seasonB = new Season;
        $seasonB->setClubId($club->getId());
        $seasonB->setName('2026-2027');
        $seasonB->setStartDate(new DateTimeImmutable('2026-09-01'));
        $seasonB->setEndDate(new DateTimeImmutable('2027-06-30'));
        $seasonB->setStatus(SeasonStatus::ACTIVE);
        $this->ensureReferencedStructureOf($seasonB, withPlanLines: true);
        $this->em->persist($seasonB);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $seasonB->getId());
        $this->team($club, $seasonB, 'U11');
        $this->team($club, $seasonB, 'U13');
        $this->em->flush();

        $pool = self::getContainer()->get('cache.schedule');
        $pool->invalidateTags([ScheduleConstraintBuilder::cacheTag($club->getId())]);
        $pool->invalidateTags([ScheduleConstraintBuilder::cacheTag($club->getId())]);

        $payloadA = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($seasonA->getId()));
        $payloadB = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($seasonB->getId()));

        self::assertSame($seasonA->getId(), $payloadA['seasonId'] ?? null);
        self::assertSame($seasonB->getId(), $payloadB['seasonId'] ?? null, 'la 2e saison ne doit pas resservir le payload de la 1re');
        self::assertCount(1, $payloadA['teams'] ?? [], 'saison A : une équipe');
        self::assertCount(2, $payloadB['teams'] ?? [], 'saison B : deux équipes');

        // Le BUILDER doit taguer ce qu'il écrit — sinon `CacheInvalidationListener`, qui
        // ne purge plus que par tag, ne pourrait plus rien invalider et tous les tests
        // resteraient verts. NR-4 pose les tags à la main : lui ne garde que le listener.
        self::assertTrue($pool->hasItem(ScheduleConstraintBuilder::cacheKey($club->getId(), $seasonA->getId(), null)), 'garde : le build doit avoir peuplé le cache');
        $pool->invalidateTags([ScheduleConstraintBuilder::cacheTag($club->getId())]);
        self::assertFalse(
            $pool->hasItem(ScheduleConstraintBuilder::cacheKey($club->getId(), $seasonA->getId(), null)),
            'les entrées écrites par le builder doivent porter le tag du club',
        );
        self::assertFalse(
            $pool->hasItem(ScheduleConstraintBuilder::cacheKey($club->getId(), $seasonB->getId(), null)),
            'toutes les saisons du club partent avec le tag',
        );
    }

    public function testRepriseDropsTagExpandedRowForPausedTeam(): void
    {
        [$club, $season] = $this->seed();
        $active = $this->team($club, $season, 'SM1');
        $paused = $this->team($club, $season, 'U11');
        // A club-wide constraint targeting a tag BOTH teams carry → expands per-team. The tag is
        // derived from the teams (FEMININE), never written by hand. Created before the plan of the
        // holidays is born, so its line is at the nature's default (a CLUB rule applies).
        $active->setGender(Gender::F);
        $paused->setGender(Gender::F);
        $c = new Constraint;
        $c->setClubId($club->getId());
        $c->setSeasonId($season->getId());
        $c->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $c->setName('Tag rule');
        $c->setScope(ConstraintScope::CLUB);
        $c->setFamily(ConstraintFamily::TIME);
        $c->setRuleType(RuleIntensity::HARD);
        $c->setConfig(['targetTag' => 'FEMININE']);
        $this->ensureReferencedStructureOf($c, withPlanLines: true);
        $this->em->persist($c);
        $this->em->flush();
        $entry = $this->holidayPeriod($club, $season);
        $this->teamOverride($club, $season, $entry, $paused, false, null); // en pause
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        $rows = $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['constraints'];
        $targets = array_map(static fn (array $r): string => $r['scopeTargetId'] ?? '', $rows);
        self::assertContains($active->getId(), $targets, 'the tag rule ships for the active team');
        self::assertNotContains($paused->getId(), $targets, 'the tag-expanded row for a paused team is dropped (no ghost teamId)');
    }

    public function testClosureKeepsFacilityPermanentByDefault(): void
    {
        [$club, $season] = $this->seed();
        $this->team($club, $season, 'SM1');
        $entry = $this->closurePeriod($club, $season);
        $this->permanentScoped($club, $season, ConstraintScope::FACILITY, 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'Facility perm');
        $schedule = $this->overlaySchedule($club, $season, $entry);
        $this->em->flush();

        // Fermeture unchanged: the smart default is reprise-only; closure keeps all permanents.
        $names = array_map(static fn (array $c): string => $c['name'] ?? '', $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId())['constraints']);
        self::assertContains('Facility perm', $names, 'a closure keeps all permanent constraints by default (B3+F2 unchanged)');
    }

    /**
     * P2-59 (axes constraint semantics + planning lifecycle) — LE TEST DU LOT : le modèle
     * FAIT/GENÈSE au payload.
     *
     * Une GENÈSE pendue à l'entrée-ENFANT A (calendar_entry_id = A) part dans le payload du plan
     * de A et SEULEMENT lui — la semaine sœur B ne la voit jamais (plans indépendants). Un FAIT
     * de la MÈRE (calendar_entry_id = la mère) est hérité par les DEUX plans-enfants. Une entrée
     * RACINE reste inchangée : elle ne lit que ses propres datées (byte-identique à l'ancien
     * modèle).
     *
     * Falsifiable : sous l'ancien modèle (une datée d'enfant vit sur la mère), la genèse de A
     * serait attachée à la mère et fuiterait donc vers B — l'assertion « B ne voit pas la genèse
     * de A » tombe ROUGE.
     */
    public function testGenesisShipsToItsOwnPlanOnlyWhileAMotherFactIsInheritedByEverySister(): void
    {
        [$club, $season] = $this->seed();
        $team = $this->team($club, $season, 'SM1');

        // Mère (racine holiday) — porte un FAIT ; deux semaines sœurs A et B nées d'elle.
        $mother = $this->holidayPeriod($club, $season); // 2026-05-04 → 2026-05-10
        $this->em->flush();
        $entryA = $this->childHolidayWeek($club, $season, $mother, '2026-05-04', '2026-05-10');
        $entryB = $this->childHolidayWeek($club, $season, $mother, '2026-05-11', '2026-05-17');
        $this->em->flush();

        $this->datedClubTimeConstraint($club, $season, $entryA, 'Genèse semaine A');
        $this->datedClubTimeConstraint($club, $season, $mother, 'Fait de la mère');
        $this->em->flush();

        $namesA = $this->payloadConstraintNames($this->builder->buildForPlan($this->planIdOf($entryA)));
        $namesB = $this->payloadConstraintNames($this->builder->buildForPlan($this->planIdOf($entryB)));
        $namesMother = $this->payloadConstraintNames($this->builder->buildForPlan($this->planIdOf($mother)));

        // Plan de A : sa genèse + le fait de la mère.
        self::assertContains('Genèse semaine A', $namesA, 'la genèse pendue à A part dans le payload de A');
        self::assertContains('Fait de la mère', $namesA, 'le fait de la mère est hérité par le plan de A');

        // Plan de B (sœur) : le fait de la mère, JAMAIS la genèse de A.
        self::assertContains('Fait de la mère', $namesB, 'le fait de la mère est hérité par le plan de B');
        self::assertNotContains('Genèse semaine A', $namesB, 'une sœur ne voit jamais la genèse d’une autre semaine');

        // Racine (la mère) : inchangée — elle ne lit que SES propres datées (byte-identique).
        self::assertContains('Fait de la mère', $namesMother, 'une racine lit ses propres datées');
        self::assertNotContains('Genèse semaine A', $namesMother, 'une racine ne lit pas les genèses de ses enfants');
        self::assertNotSame('', $team->getId(), 'garde : l’équipe existe (le club/saison est peuplé)');
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->builder = self::getContainer()->get(ScheduleConstraintBuilder::class);
    }

    /** Une semaine-enfant (holiday) née d'une mère — parentEntryId posé. */
    private function childHolidayWeek(Club $club, Season $season, CalendarEntry $mother, string $start, string $end): CalendarEntry
    {
        $entry = new CalendarEntry;
        $entry->setClubId($club->getId());
        $entry->setSeasonId($season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::HOLIDAY);
        $entry->setTitle('Semaine ' . $start);
        $entry->setStartDate(new DateTimeImmutable($start));
        $entry->setEndDate(new DateTimeImmutable($end));
        $entry->setParentEntryId($mother->getId());
        $this->em->persist($entry);

        return $entry;
    }

    /** Une contrainte DATÉE (CLUB/TIME/HARD) pendue à une entrée — genèse (enfant) ou fait (mère). */
    private function datedClubTimeConstraint(Club $club, Season $season, CalendarEntry $entry, string $name): void
    {
        $c = new Constraint;
        $c->setClubId($club->getId());
        $c->setSeasonId($season->getId());
        $c->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $c->setCalendarEntryId($entry->getId());
        $c->setName($name);
        $c->setScope(ConstraintScope::CLUB);
        $c->setFamily(ConstraintFamily::TIME);
        $c->setRuleType(RuleIntensity::HARD);
        $c->setConfig(['minStartTime' => '20:00']);
        $this->ensureReferencedStructureOf($c, withPlanLines: true);
        $this->em->persist($c);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function payloadConstraintNames(array $payload): array
    {
        /** @var list<array<string, mixed>> $constraints */
        $constraints = $payload['constraints'] ?? [];

        return array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), $constraints);
    }

    /**
     * @param list<array{id: string, trainingSlots: list<mixed>}> $venues
     *
     * @return array<string, int> venueId → number of training slots in the payload
     */
    private function venuesBySlotCount(array $venues): array
    {
        $counts = [];
        foreach ($venues as $venue) {
            $counts[$venue['id']] = \count($venue['trainingSlots']);
        }

        return $counts;
    }

    private function holidayPeriod(Club $club, Season $season): CalendarEntry
    {
        $entry = new CalendarEntry;
        $entry->setClubId($club->getId());
        $entry->setSeasonId($season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::HOLIDAY);
        $entry->setTitle('Reprise');
        $entry->setStartDate(new DateTimeImmutable('2026-05-04'));
        $entry->setEndDate(new DateTimeImmutable('2026-05-10'));
        $this->em->persist($entry);

        return $entry;
    }

    private function teamOverride(Club $club, Season $season, CalendarEntry $entry, Team $team, bool $isActive, ?int $sessions): void
    {
        $o = self::getContainer()->get(PlanComposition::class)->lineOf($this->planIdOf($entry), $team->getId());
        $o->setParticipating($isActive);
        $o->setSessionsPerWeek($sessions ?? self::getContainer()->get(PlanComposition::class)->socleLinesOf([$team->getId()])[$team->getId()]->getSessionsPerWeek());
    }

    private function venue(Club $club, Season $season, string $id, string $name): Venue
    {
        $venue = new Venue;
        $venue->setId($id);
        $venue->setClubId($club->getId());
        $venue->setSeasonId($season->getId());
        $venue->setName($name);
        $venue->setCanSplit(false);
        $venue->setSource('manual');
        $this->em->persist($venue);

        return $venue;
    }

    /** $schedulePlanId : null = créneau saisonnier (base) ; set = prêté à ce plan (lot C3). */
    /** #8 — mode d'un gymnase POUR la période (sparse : pas de ligne = hériter). */
    private function venueMode(Club $club, Season $season, CalendarEntry $entry, string $venueId, VenuePeriodMode $mode): void
    {
        $this->venueOverride($club, $season, $entry, $venueId, $mode, null);
    }

    /**
     * #8 + indispo informative — un réglage de période avec mode ET/OU masque jour tri-état.
     *
     * @param array<int, string>|null $dayOverrides
     */
    private function venueOverride(Club $club, Season $season, CalendarEntry $entry, string $venueId, ?VenuePeriodMode $mode, ?array $dayOverrides): PlanVenue
    {
        unset($club);
        // Lot 4, PR 3b : la ligne du gymnase dans le plan de période, posée par la porte.
        $planId = $this->planIdOf($entry);
        $composition = self::getContainer()->get(PlanComposition::class);
        $composition->ensureLines($season->getId());

        return $composition->venuesOf($planId)[$venueId]
            ->setParticipating(VenuePeriodMode::DISABLED !== $mode)->setClosureLifted(VenuePeriodMode::BLANK === $mode)->setDayOverrides($dayOverrides);
    }

    private function venueSlot(Club $club, Season $season, string $venueId, ?string $schedulePlanId, int $dayOfWeek = 1): void
    {
        $slot = new VenueTrainingSlot;
        $slot->setClubId($club->getId());
        $slot->setSeasonId($season->getId());
        $slot->setVenueId($venueId);
        $slot->setDayOfWeek($dayOfWeek);
        $slot->setStartTime(new DateTimeImmutable('18:00'));
        $slot->setDurationMinutes(90);
        $slot->setCapacity(1);
        $slot->setSchedulePlanId($schedulePlanId ?? SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $this->ensureReferencedStructureOf($slot, withPlanLines: true);
        $this->em->persist($slot);
    }

    /** Créneaux (jours ISO) du gymnase VENUE_CLOSED effectivement présents dans le payload overlay. */
    private function closedVenueWeekdays(Schedule $schedule, CalendarEntry $entry): array
    {
        $payload = $this->builder->buildForPlan($schedule->getSchedulePlanId(), $schedule->getSolverSeed(), $schedule->getId());
        foreach ($payload['venues'] as $venue) {
            if (self::VENUE_CLOSED === $venue['id']) {
                return array_map(static fn (array $s): int => $s['dayOfWeek'], $venue['trainingSlots']);
            }
        }

        return [];
    }

    private function datedClosedVenueConstraint(Club $club, Season $season, CalendarEntry $entry): Constraint
    {
        $constraint = new Constraint;
        $constraint->setClubId($club->getId());
        $constraint->setSeasonId($season->getId());
        $constraint->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $constraint->setCalendarEntryId($entry->getId());
        $constraint->setScope(ConstraintScope::FACILITY);
        $constraint->setScopeTargetId(self::VENUE_CLOSED);
        $constraint->setFamily(ConstraintFamily::FACILITY);
        $constraint->setRuleType(RuleIntensity::HARD);
        $constraint->setName('Salle fermée');
        $constraint->setConfig(['type' => 'venue_closed']);
        $this->ensureReferencedStructureOf($constraint, withPlanLines: true);
        $this->em->persist($constraint);

        return $constraint;
    }

    /** Closure SANS contrainte datée auto — pour piloter la fenêtre datée à la main (5b). */
    private function bareClosurePeriod(Club $club, Season $season, string $start, string $end): CalendarEntry
    {
        $entry = new CalendarEntry;
        $entry->setClubId($club->getId());
        $entry->setSeasonId($season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::CLOSURE);
        $entry->setTitle('Gym fermé (fenêtre pilotée)');
        $entry->setStartDate(new DateTimeImmutable($start));
        $entry->setEndDate(new DateTimeImmutable($end));
        $this->em->persist($entry);

        return $entry;
    }

    /** venue_closed AVEC dates (l'incident réel) — pour la granularité jour 5b. */
    private function datedClosedVenueConstraintDated(Club $club, Season $season, CalendarEntry $entry, string $start, string $end): void
    {
        $constraint = new Constraint;
        $constraint->setClubId($club->getId());
        $constraint->setSeasonId($season->getId());
        $constraint->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $constraint->setCalendarEntryId($entry->getId());
        $constraint->setScope(ConstraintScope::FACILITY);
        $constraint->setScopeTargetId(self::VENUE_CLOSED);
        $constraint->setFamily(ConstraintFamily::FACILITY);
        $constraint->setRuleType(RuleIntensity::HARD);
        $constraint->setName('Salle fermée');
        $constraint->setConfig(['type' => 'venue_closed', 'startDate' => $start, 'endDate' => $end]);
        $this->ensureReferencedStructureOf($constraint, withPlanLines: true);
        $this->em->persist($constraint);
    }

    private function slot(Schedule $schedule, string $venueId): void
    {
        $slot = new ScheduleSlotTemplate;
        $slot->setClubId($schedule->getClubId());
        $slot->setSeasonId($schedule->getSeasonId());
        $slot->setScheduleId($schedule->getId());
        $slot->setTeamId('99999999-9999-4999-8999-999999999999');
        $slot->setVenueId($venueId);
        $slot->setDayOfWeek(1);
        $slot->setStartTime(new DateTimeImmutable('18:00'));
        $slot->setDurationMinutes(90);
        $this->ensureReferencedStructureOf($slot, withPlanLines: true);
        $this->em->persist($slot);
    }

    /** Un créneau de version au placement/verrou EXPLICITE — pour une version SOURCE qui porte des verrous hérités (V1). */
    private function lockedSlot(Schedule $schedule, string $teamId, string $venueId, int $day, string $start, LockLevel $lock, ?LockOrigin $origin): void
    {
        $slot = (new ScheduleSlotTemplate)
            ->setClubId($schedule->getClubId())
            ->setSeasonId($schedule->getSeasonId())
            ->setScheduleId($schedule->getId())
            ->setTeamId($teamId)
            ->setVenueId($venueId)
            ->setDayOfWeek($day)
            ->setStartTime(new DateTimeImmutable($start))
            ->setDurationMinutes(90)
            ->setLockLevel($lock)
            ->setLockOrigin($origin);
        $this->ensureReferencedStructureOf($slot, withPlanLines: true);
        $this->em->persist($slot);
    }

    /** Une réservation d'ÉQUIPE ancrée au plan — pour exercer la dédup placement de l'héritage (V1). */
    private function planReservation(Club $club, Season $season, string $planId, string $teamId, string $venueId, int $day, string $start): void
    {
        $reservation = (new Reservation)
            ->setClubId($club->getId())
            ->setSeasonId($season->getId())
            ->setSchedulePlanId($planId)
            ->setTeamId($teamId)
            ->setVenueId($venueId)
            ->setDayOfWeek($day)
            ->setStartTime(new DateTimeImmutable($start))
            ->setDurationMinutes(90);
        $this->ensureReferencedStructureOf($reservation, withPlanLines: true);
        $this->em->persist($reservation);
    }

    private function team(Club $club, Season $season, string $name): Team
    {
        $team = new Team;
        $team->setClubId($club->getId());
        $team->setSeasonId($season->getId());
        $team->setName($name);
        $team->setSportCategoryId('cccccccc-cccc-4ccc-8ccc-cccccccccccc');
        $team->setPriorityTierId(1);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($team->getSeasonId());

        return $team;
    }

    private function permanentConstraint(Club $club, Season $season): Constraint
    {
        $c = new Constraint;
        $c->setClubId($club->getId());
        $c->setSeasonId($season->getId());
        $c->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $c->setName('Contrainte permanente');
        $c->setScope(ConstraintScope::CLUB);
        $c->setFamily(ConstraintFamily::TIME);
        $c->setRuleType(RuleIntensity::HARD);
        $this->ensureReferencedStructureOf($c, withPlanLines: true);
        $this->em->persist($c);
        self::getContainer()->get(PlanComposition::class)->ensureLines($season->getId());

        return $c;
    }

    private function constraintOverride(Club $club, Season $season, CalendarEntry $entry, Constraint $constraint, bool $isActive): void
    {
        unset($club);
        $planId = $this->planIdOf($entry);
        $composition = self::getContainer()->get(PlanComposition::class);
        $composition->ensureLines($season->getId());
        $this->setRuleCopy($planId, $constraint->getId(), $isActive);
    }

    private function permanentScoped(Club $club, Season $season, ConstraintScope $scope, ?string $targetId, string $name): Constraint
    {
        $c = new Constraint;
        $c->setClubId($club->getId());
        $c->setSeasonId($season->getId());
        $c->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $c->setName($name);
        $c->setScope($scope);
        $c->setScopeTargetId($targetId);
        $c->setFamily(ConstraintScope::FACILITY === $scope ? ConstraintFamily::FACILITY : ConstraintFamily::TIME);
        $c->setRuleType(RuleIntensity::HARD);
        $c->setConfig([]);
        $this->ensureReferencedStructureOf($c, withPlanLines: true);
        $this->em->persist($c);
        self::getContainer()->get(PlanComposition::class)->ensureLines($season->getId());

        return $c;
    }

    private function closurePeriod(Club $club, Season $season): CalendarEntry
    {
        $entry = new CalendarEntry;
        $entry->setClubId($club->getId());
        $entry->setSeasonId($season->getId());
        $entry->setKind(CalendarEntryKind::PERIOD);
        $entry->setPeriodType(CalendarEntryPeriodType::CLOSURE);
        $entry->setTitle('Gym fermé');
        $entry->setStartDate(new DateTimeImmutable('2026-05-04'));
        $entry->setEndDate(new DateTimeImmutable('2026-05-10'));
        $this->em->persist($entry);

        $dated = new Constraint;
        $dated->setClubId($club->getId());
        $dated->setSeasonId($season->getId());
        $dated->setSchedulePlanId(SeasonPlanOf::id(self::getContainer(), $season->getId()));
        $dated->setName('Salle fermée');
        $dated->setScope(ConstraintScope::FACILITY);
        $dated->setScopeTargetId(self::VENUE_CLOSED);
        $dated->setFamily(ConstraintFamily::FACILITY);
        $dated->setRuleType(RuleIntensity::HARD);
        $dated->setCalendarEntryId($entry->getId());
        $this->ensureReferencedStructureOf($dated, withPlanLines: true);
        $this->em->persist($dated);

        return $entry;
    }

    private function overlaySchedule(Club $club, Season $season, ?CalendarEntry $entry, ?string $id = null): Schedule
    {
        $schedule = new Schedule;
        if (null !== $id) {
            $schedule->setId($id);
        }
        $schedule->setClubId($club->getId());
        $schedule->setSeasonId($season->getId());
        $schedule->setName('Overlay');
        $schedule->setStatus(ScheduleStatus::DRAFT);
        // ⚠ Graine NON DÉFAUT, délibérément. `Schedule::$solverSeed` vaut 42, exactement
        // la valeur par défaut de `buildForPlan` : avec elle, un adaptateur qui
        // OUBLIERAIT de passer la graine produirait le même payload et le test de parité
        // resterait vert. 4242 rend cet oubli visible.
        $schedule->setSolverSeed(4242);
        // Toute version est liée à son plan en prod (linkSchedule, au POST) : un overlay au
        // plan de sa période, une version de BASE au plan SEASON (le socle). buildForPlan
        // l'exige (C2) et findBaseSlotTemplates ne prend QUE les versions du plan SEASON (C4).
        $schedule->setSchedulePlanId($entry instanceof CalendarEntry ? $this->planIdOf($entry) : $this->seasonPlanIdOf($season));
        $this->em->persist($schedule);

        return $schedule;
    }

    /**
     * @return array{0: Club, 1: Season}
     */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('OVB Club');
        $club->setSlug('ovb-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('OVB' . strtoupper(substr(md5($uid), 0, 8)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('ovb-' . $uid . '@test.com');
        $user->setFirstName('O');
        $user->setLastName('B');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);

        $this->em->flush();

        $this->scopeGucToClub($club->getId());

        $cu = new ClubUser;
        $cu->setClubId($club->getId());
        $cu->setUserId($user->getId());
        $cu->setRole('admin');
        $cu->setIsActive(true);
        $this->em->persist($cu);

        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($season);

        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $season->getId());

        return [$club, $season];
    }
}
