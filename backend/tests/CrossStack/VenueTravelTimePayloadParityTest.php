<?php

declare(strict_types=1);

namespace App\Tests\CrossStack;

use App\Entity\Club;
use App\Entity\Coach;
use App\Entity\Place;
use App\Entity\Season;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueTravelRuleSetting;
use App\Enum\RuleIntensity;
use App\Enum\SeasonStatus;
use App\Plans\SoclePlan;
use App\Service\ScheduleConstraintBuilder;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * NR BLOQUANT — axes backend↔engine contract + pipeline de génération (§7.1). P2-53 RMM-8 PR-2.
 *
 * Ce que le club STOCKE (la matrice de trajet {venueAId, venueBId, drivingMinutes, walkingMinutes},
 * STRUCTURE de club+saison) doit être EXACTEMENT le bloc `venueTravelTimes` que le payload émet au
 * solveur, TRIÉ par couple. Et sa présence (≥1 ligne) — et ELLE SEULE — active la règle implicite
 * `travelTime` (PREFERRED + défaut 20) : « l'activation au premier geste sur la matrice », jamais
 * un changement silencieux chez un club qui n'a rien touché (opt-in P2-42).
 *
 * Falsifié dans les DEUX sens :
 *  - une ligne stockée DOIT apparaître, triée (un builder émettant [] échoue) ; le statut véhiculé
 *    d'un coach DOIT voyager ;
 *  - une ligne d'un AUTRE club/saison ne fuit PAS ; un club SANS matrice émet [] ET n'active PAS la
 *    règle ET son payload est par ailleurs identique à avant (l'anti-régression).
 *
 * Lot 3, PR 5 : la ligne vit au club entre deux LIEUX ; n'en part que le couple dont les deux lieux ont un
 * gymnase dans la saison demandée, nommé par ces gymnases. Jumeau : `Integration/EngineRequestReferenceTest`
 * (références 9 et 10, la demande entière à l'octet, couple rangé à l'envers d'une saison à l'autre).
 */
#[Group('phase1')]
#[Group('integration')]
final class VenueTravelTimePayloadParityTest extends KernelTestCase
{
    use CreatesPeopleAndPlacesTrait;
    use TenantGucTrait;

    private EntityManagerInterface $em;

    private ScheduleConstraintBuilder $builder;

    /** @var array<string, Venue> gymnases du décor par identifiant */
    private array $venues = [];

    /**
     * Sens 1 — le socle émet EXACTEMENT ses lignes stockées, TRIÉES par (venueAId, venueBId), et
     * active la règle `travelTime` (PREFERRED + défaut 20). Un builder émettant [] échoue.
     */
    public function testStoredMatrixIsEmittedSortedAndActivatesTheRule(): void
    {
        [$club, $season] = $this->seed();
        // Deux couples déposés dans le DÉSORDRE : le payload doit les trier (aaa.. avant bbb..).
        $vBbb = 'bbbbbbbb-0000-4000-8000-000000000001';
        $vAaa = 'aaaaaaaa-0000-4000-8000-000000000001';
        $vCcc = 'cccccccc-0000-4000-8000-000000000001';
        $this->travelTime($club, $season, $vBbb, $vCcc, 12, 40);
        $this->travelTime($club, $season, $vAaa, $vBbb, null, 25);
        $this->em->flush();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame(
            [
                ['venueAId' => $vAaa, 'venueBId' => $vBbb, 'drivingMinutes' => null, 'walkingMinutes' => 25],
                ['venueAId' => $vBbb, 'venueBId' => $vCcc, 'drivingMinutes' => 12, 'walkingMinutes' => 40],
            ],
            $payload['venueTravelTimes'],
            'le socle émet EXACTEMENT la matrice stockée, triée par couple, colonnes nulles comprises',
        );

        self::assertArrayHasKey('travelTime', $payload['implicitRules'], 'la présence de matrice active la règle');
        self::assertSame(
            ['intensity' => 'PREFERRED', 'defaultMinutes' => 20, 'toleranceMinutes' => 20],
            $payload['implicitRules']['travelTime'],
            'la règle naît PREFERRED avec le défaut 20 (l’écran PR-3 réglera le cran/seuil)',
        );
    }

    /**
     * PR-4 — le LEVIER Obligatoire : une intensité rangée `HARD` (un seul vocabulaire, lot 9 PR 2) est ÉMISE
     * `MANDATORY`, le mot que lit le moteur (`RuleIntensity::engineValue()`, demande inchangée ; le défaut 20 reste).
     * Falsification sens 1 : un builder qui garderait PREFERRED en dur échoue ; un builder qui émettrait la valeur
     * rangée telle quelle aussi.
     */
    public function testStoredHardIntensityIsEmittedMandatory(): void
    {
        [$club, $season] = $this->seed();
        $this->travelTime($club, $season, 'aaaaaaaa-0000-4000-8000-00000000000a', 'bbbbbbbb-0000-4000-8000-00000000000a', 10, 20);
        $this->travelRuleSetting($club, $season, RuleIntensity::HARD);
        $this->em->flush();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame(
            ['intensity' => 'MANDATORY', 'defaultMinutes' => 20, 'toleranceMinutes' => 20],
            $payload['implicitRules']['travelTime'],
            'l’intensité rangée HARD est émise MANDATORY (le levier Obligatoire), défaut 20 conservé',
        );
    }

    /**
     * PR-4 — falsification sens 2 : un réglage stocké PREFERRED (le défaut, explicitement posé)
     * émet bien PREFERRED. Un builder qui émettrait toujours MANDATORY dès qu'une ligne existe
     * échouerait ici. Combiné à `testClubWithoutMatrixEmitsEmptyBlockAndNoRule` (rien de stocké
     * ⇒ PREFERRED, payload par ailleurs inchangé), le levier est falsifié dans les DEUX sens.
     */
    public function testStoredPreferredIntensityIsEmitted(): void
    {
        [$club, $season] = $this->seed();
        $this->travelTime($club, $season, 'aaaaaaaa-0000-4000-8000-00000000000b', 'bbbbbbbb-0000-4000-8000-00000000000b', 10, 20);
        $this->travelRuleSetting($club, $season, RuleIntensity::PREFERRED);
        $this->em->flush();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame(
            ['intensity' => 'PREFERRED', 'defaultMinutes' => 20, 'toleranceMinutes' => 20],
            $payload['implicitRules']['travelTime'],
            'un réglage PREFERRED stocké émet PREFERRED (le builder LIT le réglage, ne devine pas)',
        );
    }

    /**
     * Décision fondateur 2026-09-30 — les DEUX réglages minutes stockés voyagent : `toleranceMinutes`
     * (battement toléré) et `defaultMinutes` (temps par défaut). Falsification : un builder qui
     * garderait 20 en dur échoue ici.
     */
    public function testStoredToleranceAndDefaultMinutesAreEmitted(): void
    {
        [$club, $season] = $this->seed();
        $this->travelTime($club, $season, 'aaaaaaaa-0000-4000-8000-00000000000c', 'bbbbbbbb-0000-4000-8000-00000000000c', 10, 20);
        $this->travelRuleSetting($club, $season, RuleIntensity::HARD, tolerance: 15, default: 30);
        $this->em->flush();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame(
            ['intensity' => 'MANDATORY', 'defaultMinutes' => 30, 'toleranceMinutes' => 15],
            $payload['implicitRules']['travelTime'],
            'le builder LIT le battement toléré et le temps par défaut stockés, il ne les devine pas',
        );
    }

    /**
     * Décision fondateur 2026-09-30 — cran OFF « Inactive » : la règle N'EST PAS émise ET la matrice
     * non plus (payload d'un club sans matrice), MÊME quand des lignes sont stockées (elles restent en
     * base). Falsification : un builder qui émettrait la matrice ou la règle malgré OFF échoue.
     */
    public function testOffIntensitySuppressesRuleAndMatrix(): void
    {
        [$club, $season] = $this->seed();
        $this->travelTime($club, $season, 'aaaaaaaa-0000-4000-8000-00000000000d', 'bbbbbbbb-0000-4000-8000-00000000000d', 10, 20);
        $this->travelRuleSetting($club, $season, RuleIntensity::OFF);
        $this->em->flush();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame([], $payload['venueTravelTimes'], 'OFF ⇒ la matrice n’est pas émise (payload d’un club sans matrice)');
        self::assertArrayNotHasKey('travelTime', $payload['implicitRules'], 'OFF ⇒ la règle n’est pas émise');
    }

    /**
     * Le statut véhiculé d'un coach VOYAGE dans le bloc `coaches` (champ `isVehicled`).
     */
    public function testCoachVehicledStatusIsEmitted(): void
    {
        [$club, $season] = $this->seed();
        $this->coach($club, $season, vehicled: true);
        $this->em->flush();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertArrayHasKey('isVehicled', $payload['coaches'][0]);
        self::assertTrue($payload['coaches'][0]['isVehicled'], 'un coach véhiculé émet isVehicled=true');
    }

    /**
     * Sens 2 — une ligne d'un AUTRE club/saison ne fuit pas dans le payload de ce club.
     */
    public function testMatrixOfAnotherClubDoesNotLeak(): void
    {
        [$club, $season] = $this->seed();
        [$other, $otherSeason] = $this->seed();
        $this->travelTime($other, $otherSeason, 'aaaaaaaa-0000-4000-8000-000000000009', 'bbbbbbbb-0000-4000-8000-000000000009', 10, 20);
        $this->em->flush();

        // Repositionne le GUC sur le club observé (le dernier seed l'avait porté sur `other`).
        $this->scopeGucToClub($club->getId());
        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame([], $payload['venueTravelTimes'], 'la matrice d’un autre club ne fuit pas');
        self::assertArrayNotHasKey('travelTime', $payload['implicitRules'], 'la règle reste inactive sans matrice PROPRE');
    }

    /**
     * Lot 3, PR 5 — le temps de trajet vit au club entre deux LIEUX, et survit à la suppression d'un gymnase : un temps
     * dont un lieu n'a pas de gymnase dans la saison demandée n'est pas émis et n'active pas la règle (la demande reste
     * celle d'avant, quand la suppression du gymnase emportait son barème). Témoin : le couple dont les deux lieux ont un
     * gymnase cette saison, posé sur le même décor dans une seconde saison, est émis.
     */
    public function testATravelTimeWhosePlaceHasNoVenueThisSeasonIsNotEmitted(): void
    {
        [$club, $season] = $this->seed();
        $a = $this->venueWithId($club, $season, 'aaaaaaaa-0000-4000-8000-00000000000e');
        $b = $this->venueWithId($club, $season, 'bbbbbbbb-0000-4000-8000-00000000000e');
        $this->em->flush();
        // Un lieu du club sans gymnase cette saison, mais avec un gymnase dans une autre saison du club.
        $otherSeason = (new Season)->setClubId($club->getId())->setName('2026-2027')
            ->setStartDate(new DateTimeImmutable('2026-09-01'))->setEndDate(new DateTimeImmutable('2027-06-30'))->setStatus(SeasonStatus::DRAFT);
        $this->em->persist($otherSeason);
        $elsewhere = $this->venueWithId($club, $otherSeason, 'cccccccc-0000-4000-8000-00000000000e');
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $otherSeason->getId());
        $this->travelTimeBetweenPlaces($club, $a->getPlaceId(), $elsewhere->getPlaceId(), 10, 20);

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame([], $payload['venueTravelTimes'], 'un temps dont un lieu n’a pas de gymnase dans la saison ne part pas au moteur');
        self::assertArrayNotHasKey('travelTime', $payload['implicitRules'], 'et il n’active pas la règle à lui seul');

        $this->travelTimeBetweenPlaces($club, $a->getPlaceId(), $b->getPlaceId(), 12, null);
        self::getContainer()->get('cache.schedule')->clear();
        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));
        self::assertSame(
            [['venueAId' => $a->getId(), 'venueBId' => $b->getId(), 'drivingMinutes' => 12, 'walkingMinutes' => null]],
            $payload['venueTravelTimes'],
            'témoin : le couple des deux gymnases de la saison est émis, seul',
        );
    }

    /**
     * Sens 2 — un club SANS matrice émet un bloc VIDE, N'active PAS la règle, et son payload est
     * par ailleurs INCHANGÉ (anti-régression : la fonctionnalité est silencieuse tant qu'on n'a
     * pas touché la matrice). Un builder qui activerait la règle par défaut échoue ici.
     */
    public function testClubWithoutMatrixEmitsEmptyBlockAndNoRule(): void
    {
        [$club, $season] = $this->seed();

        $payload = $this->builder->buildForPlan(self::getContainer()->get(SoclePlan::class)->idOf($season->getId()));

        self::assertSame([], $payload['venueTravelTimes'], 'aucune matrice ⇒ bloc vide (byte-identique côté moteur)');
        self::assertArrayNotHasKey(
            'travelTime',
            $payload['implicitRules'],
            'aucune matrice ⇒ règle INACTIVE : jamais un changement silencieux (opt-in)',
        );
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->builder = self::getContainer()->get(ScheduleConstraintBuilder::class);
    }

    /**
     * Un temps de trajet saisi à la main entre deux gymnases de la saison (créés au besoin, chacun sur son lieu) :
     * depuis le lot 3, PR 5, la ligne vit au club entre leurs deux LIEUX (`place_travel_time`), rangée plus petit
     * identifiant de lieu d'abord.
     */
    private function travelTime(Club $club, Season $season, string $vA, string $vB, ?int $driving, ?int $walking): void
    {
        $this->travelTimeBetweenPlaces($club, $this->venueWithId($club, $season, $vA)->getPlaceId(), $this->venueWithId($club, $season, $vB)->getPlaceId(), $driving, $walking);
    }

    private function travelTimeBetweenPlaces(Club $club, string $placeA, string $placeB, ?int $driving, ?int $walking): void
    {
        $this->em->flush();
        if (strcmp($placeA, $placeB) > 0) {
            [$placeA, $placeB] = [$placeB, $placeA];
        }
        $this->em->getConnection()->executeStatement(
            'INSERT INTO place_travel_time (id, version, created_at, updated_at, club_id, place_a_id, place_b_id, driving_minutes, walking_minutes, driving_source, walking_source)'
            . ' VALUES (?, 1, now(), now(), ?, ?, ?, ?, ?, ?, ?)',
            [$this->uuid(), $club->getId(), $placeA, $placeB, $driving, $walking, null === $driving ? null : 'MANUAL', null === $walking ? null : 'MANUAL'],
        );
    }

    /** Le gymnase de la saison à cet identifiant, créé sur un lieu neuf au premier appel. */
    private function venueWithId(Club $club, Season $season, string $id): Venue
    {
        if (!isset($this->venues[$id])) {
            $place = (new Place)->setClubId($club->getId());
            $this->em->persist($place);
            $this->venues[$id] = new Venue($place)->setId($id)->setClubId($club->getId())->setSeasonId($season->getId())->setName('Gymnase ' . substr($id, 0, 4))->setSource('manual');
            $this->em->persist($this->venues[$id]);
        }

        return $this->venues[$id];
    }

    private function travelRuleSetting(Club $club, Season $season, RuleIntensity $intensity, int $tolerance = 20, int $default = 20): VenueTravelRuleSetting
    {
        $setting = new VenueTravelRuleSetting;
        $setting->setClubId($club->getId());
        $setting->setSeasonId($season->getId());
        $setting->setIntensity($intensity);
        $setting->setToleranceMinutes($tolerance);
        $setting->setDefaultMinutes($default);
        $this->em->persist($setting);

        return $setting;
    }

    private function coach(Club $club, Season $season, bool $vehicled): Coach
    {
        $coach = $this->newCoach($club->getId(), $season->getId(), 'C', substr($this->uuid(), 0, 6));
        $coach->setIsActive(true)->setIsVehicled($vehicled);
        $this->em->persist($coach);

        return $coach;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @return array{0: Club, 1: Season}
     */
    private function seed(): array
    {
        $uid = uniqid('', true);
        $hasher = self::getContainer()->get('security.user_password_hasher');

        $club = new Club;
        $club->setName('Travel Parity Club');
        $club->setSlug('travel-parity-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $club->setFfbbClubCode('TVP' . strtoupper(substr(md5($uid), 0, 8)));
        $this->em->persist($club);

        $user = new User;
        $user->setEmail('travel-parity-' . $uid . '@test.com');
        $user->setFirstName('T');
        $user->setLastName('P');
        $user->setPasswordHash($hasher->hashPassword($user, 'pass'));
        $this->em->persist($user);
        $this->em->flush();

        $this->scopeGucToClub($club->getId());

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
