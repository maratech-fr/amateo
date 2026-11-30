<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Coach;
use App\Entity\Constraint;
use App\Entity\Schedule;
use App\Entity\SchedulePlan;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\TeamCoach;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\ConstraintFamily;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Enum\TeamCoachRole;
use App\Plans\PlanComposition;
use App\Service\SchedulePlanProvisioner;
use DateTimeImmutable;
use PHPUnit\Framework\Assert;

/**
 * Ce que le lot des personnes et des lieux déplace, posé sur le décor des demandes au moteur : les temps de trajet
 * entre gymnases, les statuts « salarié » et « véhiculé » des coachs, et un club à DEUX saisons. S'emploie AVEC
 * `EngineRequestDecorTrait` (il en lit les identifiants et `erConstraint`).
 *
 * Saison en cours (2025-2026, celle du décor de base) : un troisième gymnase, Est, et trois couples de trajet —
 * Nord–Sud saisi à la main, Nord–Est calculé, Sud–Est sans minutes ; Alix salariée et véhiculée, Bao ni l'un ni
 * l'autre.
 *
 * Saison suivante (2026-2027, brouillon) : construite À LA MAIN avec des identifiants fixes — le geste « Préparer la
 * saison suivante » tire les siens au hasard (`SeasonTransitionService`), une référence captée dessus ne se
 * rejouerait pas. Mêmes trois gymnases, mais Sud y a un identifiant PLUS PETIT que Nord : le couple Nord–Sud est
 * rangé à l'envers d'une saison à l'autre (« plus petit identifiant de gymnase d'abord »). Mêmes couples, minutes
 * différentes ; deux équipes, deux coachs (salarié véhiculé, non véhiculé), une règle de coach.
 *
 * Le temps de trajet vit dans sa saison, entre deux gymnases (`venue_travel_time`, lot 6 PR 7b) : chaque saison a
 * ses trois couples, Sud–Est sans minutes dans les deux. Les deux références restent celles captées sur le code d'avant.
 *
 * Consommé par `Integration/EngineRequestReferenceTest` (références 9 et 10) et
 * `Integration/Command/EngineRequestsRecordCommandTest`.
 */
trait EngineRequestTravelDecorTrait
{
    private const string ER_VENUE_EST = 'be0e0000-0000-4000-8000-000000000003';

    private const string ER_NEXT_SEASON = '5ea50000-0000-4000-8000-000000000002';
    private const string ER_NEXT_VENUE_SUD = 'be0e0000-0000-4000-8000-000000000021';
    private const string ER_NEXT_VENUE_NORD = 'be0e0000-0000-4000-8000-000000000022';
    private const string ER_NEXT_VENUE_EST = 'be0e0000-0000-4000-8000-000000000023';
    private const string ER_NEXT_TEAM_U13 = '7ea00000-0000-4000-8000-000000000021';
    private const string ER_NEXT_TEAM_SM1 = '7ea00000-0000-4000-8000-000000000022';
    private const string ER_NEXT_COACH_A = 'c0ac0000-0000-4000-8000-000000000021';
    private const string ER_NEXT_COACH_B = 'c0ac0000-0000-4000-8000-000000000022';
    private const string ER_NEXT_SOCLE_V1 = '5c4e0000-0000-4000-8000-000000000021';

    /** La saison en cours : le gymnase Est, ses créneaux, les trois couples de trajet, les statuts des coachs. */
    private function seedEngineRequestTravelOfCurrentSeason(): void
    {
        $em = $this->erEm();
        $em->persist(new Venue()->setId(self::ER_VENUE_EST)->setClubId(self::ER_CLUB)->setSeasonId(self::ER_SEASON)
            ->setName('Gymnase Est')->setCanSplit(false)->setSource('manual'));
        foreach ([[7, 2, '19:30'], [8, 5, '18:00']] as [$n, $day, $time]) {
            $em->persist((new VenueTrainingSlot)->setId(self::erId('a7a1', $n))->setClubId(self::ER_CLUB)->setSeasonId(self::ER_SEASON)
                ->setVenueId(self::ER_VENUE_EST)->setDayOfWeek($day)->setStartTime(new DateTimeImmutable($time))
                ->setDurationMinutes(90)->setCapacity(1)->setSchedulePlanId($this->erSeasonPlanId()));
        }

        foreach ([[self::ER_COACH_A, true, true], [self::ER_COACH_B, false, false]] as [$coachId, $employee, $vehicled]) {
            $coach = $em->getRepository(Coach::class)->find($coachId);
            Assert::assertInstanceOf(Coach::class, $coach);
            $coach->setIsEmployee($employee)->setIsVehicled($vehicled);
        }
        $em->flush();

        $this->erTravelTime(1, self::ER_SEASON, self::ER_VENUE_NORD, self::ER_VENUE_SUD, 12, 30, 'MANUAL');
        $this->erTravelTime(2, self::ER_SEASON, self::ER_VENUE_NORD, self::ER_VENUE_EST, 8, 20, 'AUTO');
        $this->erTravelTime(3, self::ER_SEASON, self::ER_VENUE_SUD, self::ER_VENUE_EST, null, null, null);
    }

    /**
     * La saison suivante, à la main, et une version brouillon de son socle. Rend la version.
     */
    private function seedEngineRequestNextSeason(): Schedule
    {
        $em = $this->erEm();
        $season = (new Season)->setId(self::ER_NEXT_SEASON)->setClubId(self::ER_CLUB)->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-08-01'))->setEndDate(new DateTimeImmutable('2027-07-15'))
            ->setStatus(SeasonStatus::DRAFT)->setTransitionData([]);
        $em->persist($season);
        $em->flush();
        $provisioner = static::getContainer()->get(SchedulePlanProvisioner::class);
        $nextSeasonPlanId = $provisioner->ensureSeasonPlan($season)->getId();
        $em->flush();

        foreach ([
            [self::ER_NEXT_VENUE_SUD, 'Gymnase Sud', false],
            [self::ER_NEXT_VENUE_NORD, 'Gymnase Nord', true],
            [self::ER_NEXT_VENUE_EST, 'Gymnase Est', false],
        ] as [$venueId, $name, $canSplit]) {
            $em->persist(new Venue()->setId($venueId)->setClubId(self::ER_CLUB)->setSeasonId(self::ER_NEXT_SEASON)
                ->setName($name)->setCanSplit($canSplit)->setSource('manual'));
        }
        foreach ([
            [21, self::ER_NEXT_VENUE_SUD, 2, '18:00', 1],
            [22, self::ER_NEXT_VENUE_NORD, 1, '18:00', 2],
            [23, self::ER_NEXT_VENUE_NORD, 3, '19:30', 2],
            [24, self::ER_NEXT_VENUE_EST, 4, '18:00', 1],
        ] as [$n, $venueId, $day, $time, $capacity]) {
            $em->persist((new VenueTrainingSlot)->setId(self::erId('a7a1', $n))->setClubId(self::ER_CLUB)->setSeasonId(self::ER_NEXT_SEASON)
                ->setVenueId($venueId)->setDayOfWeek($day)->setStartTime(new DateTimeImmutable($time))
                ->setDurationMinutes(90)->setCapacity($capacity)->setSchedulePlanId($nextSeasonPlanId));
        }
        foreach ([[self::ER_NEXT_TEAM_U13, 'U13 F', 3], [self::ER_NEXT_TEAM_SM1, 'SM1', 1]] as [$teamId, $name, $tier]) {
            $em->persist((new Team)->setId($teamId)->setClubId(self::ER_CLUB)->setSeasonId(self::ER_NEXT_SEASON)
                ->setSportCategoryId(self::ER_CATEGORY)->setPriorityTierId($tier)->setName($name)->setIsActive(true));
        }
        $em->persist(new Coach()->setFirstName('Alix')->setLastName('Entraîneur')->setId(self::ER_NEXT_COACH_A)->setClubId(self::ER_CLUB)->setSeasonId(self::ER_NEXT_SEASON)
            ->setIsEmployee(true)->setIsVehicled(true));
        $em->persist(new Coach()->setFirstName('Bao')->setLastName('Entraîneur')->setId(self::ER_NEXT_COACH_B)->setClubId(self::ER_CLUB)->setSeasonId(self::ER_NEXT_SEASON)
            ->setIsEmployee(false)->setIsVehicled(false));
        $em->flush();
        // Chaque équipe a sa ligne dans le plan de saison : 2 séances, 1 par jour.
        static::getContainer()->get(PlanComposition::class)->ensureLines(self::ER_NEXT_SEASON);
        foreach ([[21, self::ER_NEXT_TEAM_U13, self::ER_NEXT_COACH_A], [22, self::ER_NEXT_TEAM_SM1, self::ER_NEXT_COACH_B]] as [$n, $teamId, $coachId]) {
            $em->persist((new TeamCoach)->setId(self::erId('7c0a', $n))->setClubId(self::ER_CLUB)->setSeasonId(self::ER_NEXT_SEASON)
                ->setTeamId($teamId)->setCoachId($coachId)->setRole(TeamCoachRole::MAIN));
        }
        $em->persist((new Constraint)->setId(self::erId('c057', 21))->setClubId(self::ER_CLUB)->setSeasonId(self::ER_NEXT_SEASON)->setSchedulePlanId($nextSeasonPlanId)
            ->setName('Contrainte 21')->setScope(ConstraintScope::COACH)->setScopeTargetId(self::ER_NEXT_COACH_B)
            ->setFamily(ConstraintFamily::COACH_AVAILABILITY)->setRuleType(RuleIntensity::HARD)->setConfig(['unavailableDays' => [3]]));

        $em->flush();
        // Les couples de cette saison : Nord–Sud part au moteur Sud d'abord (gymnases 21 < 22).
        $this->erTravelTime(21, self::ER_NEXT_SEASON, self::ER_NEXT_VENUE_NORD, self::ER_NEXT_VENUE_SUD, 15, 35, 'MANUAL');
        $this->erTravelTime(22, self::ER_NEXT_SEASON, self::ER_NEXT_VENUE_NORD, self::ER_NEXT_VENUE_EST, 9, 22, 'AUTO');
        $this->erTravelTime(23, self::ER_NEXT_SEASON, self::ER_NEXT_VENUE_SUD, self::ER_NEXT_VENUE_EST, null, null, null);

        $planId = $provisioner->ensureSeasonPlanId(self::ER_NEXT_SEASON);
        Assert::assertIsString($planId);
        $plan = $em->getRepository(SchedulePlan::class)->find($planId);
        Assert::assertInstanceOf(SchedulePlan::class, $plan);
        $schedule = (new Schedule)->setId(self::ER_NEXT_SOCLE_V1)->setClubId(self::ER_CLUB)->setSeasonId(self::ER_NEXT_SEASON)
            ->setName('Version 21')->setStatus(ScheduleStatus::DRAFT)->setSchedulePlanId($planId);
        $em->persist($schedule);
        $provisioner->linkSchedule($schedule);
        $em->flush();

        return $schedule;
    }

    /**
     * Le bloc des temps de trajet d'une demande, `[[gymnase A, gymnase B, voiture, vélo], …]`. Témoin positif : une
     * référence figée sur une demande sans trajets ne prouverait rien de l'ordre des couples.
     *
     * @param array<string, mixed> $body
     *
     * @return list<array{0: mixed, 1: mixed, 2: mixed, 3: mixed}>
     */
    private function travelRows(array $body): array
    {
        Assert::assertIsArray($body['venueTravelTimes'] ?? null, 'la demande porte ses temps de trajet');

        return array_map(static function (mixed $row): array {
            Assert::assertIsArray($row);

            return [$row['venueAId'] ?? null, $row['venueBId'] ?? null, $row['drivingMinutes'] ?? null, $row['walkingMinutes'] ?? null];
        }, array_values($body['venueTravelTimes']));
    }

    /**
     * Un temps de trajet de la saison entre deux gymnases (table `venue_travel_time`), couple rangé « plus petit
     * identifiant de gymnase d'abord » comme en base. Écrit en SQL sur la connexion du décor (RLS du club posée).
     */
    private function erTravelTime(int $n, string $seasonId, string $venueA, string $venueB, ?int $driving, ?int $walking, ?string $source): void
    {
        if (strcmp($venueA, $venueB) > 0) {
            [$venueA, $venueB] = [$venueB, $venueA];
        }
        $this->erEm()->getConnection()->executeStatement(
            'INSERT INTO venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, walking_minutes, driving_source, walking_source)'
            . ' VALUES (?, 1, now(), now(), ?, ?, ?, ?, ?, ?, ?, ?)',
            [self::erId('7a7e', $n), self::ER_CLUB, $seasonId, $venueA, $venueB, $driving, $walking, null === $driving ? null : $source, null === $walking ? null : $source],
        );
    }
}
