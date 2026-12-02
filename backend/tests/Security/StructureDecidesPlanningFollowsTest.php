<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Coach;
use App\Entity\Reservation;
use App\Entity\Team;
use App\Enum\TeamLevel;
use App\Plans\LoadFeasibility;
use App\Tests\LoadsVersionDecorTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Promesse (NR des axes « cycle de vie du planning » et « périmètre engagé ») : la structure décide, le planning suit —
 * aucun « Charger » n'annule un changement de structure (coach principal, catégorie, rang, niveau d'une équipe,
 * « divisible » d'un gymnase) ; il ne remet que les réglages du planning (règles, réservations…).
 *
 * Abus nommés : recharger le planning de saison EN VIGUEUR pour annuler un changement de coach (refusé 409
 * `load_blocked`, et la capacité le dit avant le clic, mot pour mot) ; « Retravailler » puis « Charger » la version née
 * de « Retravailler » pour ramener l'ancien coach (accepté, le coach reste le nouveau). Un plan de période, lui, garde
 * « Charger » sur sa version en vigueur.
 *
 * Décor : {@see LoadsVersionDecorTrait} (copies prises par le vrai `PlanStates::capture`, geste par la route
 * `POST /api/schedules/{id}/load`, « Retravailler » par `POST /api/schedules/{id}/rework`). Angle jumeau, cité :
 * `features/charger-une-version-ramene-son-etat.feature` (le geste de bout en bout sur un club généré : coachs
 * principaux et coachs-joueurs d'aujourd'hui) et `features/chaque-planning-vit-dans-sa-bulle.feature` (l'en vigueur ne
 * se recharge pas, les modifications attendent toujours). Bloquant (step `Blocking suite` de `ci.yml`,
 * `docs/testing/blocking-tests.md`).
 */
#[Group('phase1')]
#[Group('integration')]
final class StructureDecidesPlanningFollowsTest extends WebTestCase
{
    use LoadsVersionDecorTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    /**
     * (1) Le planning de saison en vigueur ne se recharge pas : sa capacité le dit avant le clic, qu'une version de
     * travail soit chargée ou non, et le refus du geste porte le même motif ; le coach changé reste changé.
     */
    public function testTheSeasonPlanInForceDoesNotReloadAndItsCapabilitySaysSoBeforeTheClick(): void
    {
        $u13 = $this->loadTeam('U13');
        [$eden, $camille] = $this->twoCoaches();
        $this->setMainCoach($u13, $eden);
        $inForce = $this->loadVersionOf($this->soclePlanId);
        $this->choosePlanVersion($inForce);
        $this->makeLoaded($inForce);
        $this->setMainCoach($u13, $camille);

        $alone = $this->capabilitiesOf($inForce->getId());
        self::assertFalse($alone['canLoad'] ?? null, 'sans version de travail : « Charger » n\'est pas offert');
        self::assertIsString($alone['loadBlockedReason'] ?? null, 'sans version de travail : la capacité dit pourquoi');
        self::assertSame(LoadFeasibility::IN_FORCE_SEASON_MESSAGE, $alone['loadBlockedReason']);

        $work = $this->loadVersionOf($this->soclePlanId);
        $this->makeLoaded($work);
        $capabilities = $this->capabilitiesOf($inForce->getId());
        $this->loadVersion($inForce->getId());

        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'recharger l\'en vigueur est refusé — corps : ' . $this->client->getResponse()->getContent());
        $refusal = $this->loadResponse();
        self::assertSame('load_blocked', $refusal['code'] ?? null);
        self::assertSame(LoadFeasibility::IN_FORCE_SEASON_MESSAGE, $refusal['error'] ?? null);
        self::assertFalse($capabilities['canLoad'] ?? null, 'avec une version de travail : « Charger » n\'est pas offert');
        self::assertSame($refusal['error'], $capabilities['loadBlockedReason'] ?? null, 'capacité affichée = motif du refus, mot pour mot');
        self::assertSame($camille->getId(), $this->mainCoachOf($u13), 'le coach changé reste changé');
        self::assertSame($work->getId(), $this->loadedOf($this->soclePlanId), 'l\'étoile ne bouge pas');
    }

    /**
     * (2) Les U13 passent d'Eden à Camille ; « Retravailler » fait naître la v1 (copie d'Eden), une génération la v2 ;
     * « Charger » la v1 est accepté et le coach principal des U13 reste Camille.
     */
    public function testReworkThenLoadingTheReworkedVersionKeepsTheNewMainCoach(): void
    {
        $u13 = $this->loadTeam('U13');
        [$eden, $camille] = $this->twoCoaches();
        $this->setMainCoach($u13, $eden);
        $inForce = $this->loadVersionOf($this->soclePlanId);
        $this->choosePlanVersion($inForce);
        $this->makeLoaded($inForce);
        $this->setMainCoach($u13, $camille);

        $this->client->request('POST', '/api/schedules/' . $inForce->getId() . '/rework', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], '{}');
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), 'décor : « Retravailler » — corps : ' . $this->client->getResponse()->getContent());
        $v1 = (string) ($this->loadResponse()['id'] ?? '');
        $v2 = $this->loadVersionOf($this->soclePlanId);
        $this->makeLoaded($v2);

        $this->loadVersion($v1);

        $this->assertLoadAccepted('charger la version née de « Retravailler »');
        self::assertSame($v1, $this->loadedOf($this->soclePlanId), 'témoin : l\'étoile passe sur la v1');
        self::assertSame($camille->getId(), $this->mainCoachOf($u13), 'le coach principal des U13 reste Camille');
    }

    /**
     * (3) Catégorie, rang et niveau d'une équipe et « divisible » d'un gymnase changés depuis la v1 restent ceux
     * d'aujourd'hui ; une règle changée et une réservation retirée depuis la v1 reviennent (les réglages du planning).
     */
    public function testLoadingPutsBackThePlanSettingsButNeverTheStructure(): void
    {
        $sm1 = $this->loadTeam('SM1', 'Seniors', tier: 1, level: TeamLevel::DEPARTEMENTAL);
        $nord = $this->loadVenue('Gymnase Nord', canSplit: false);
        $rule = $this->loadTeamRule($sm1, '19:00');
        $this->scopeGucToClub($this->clubId);
        $reservation = (new Reservation)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setSchedulePlanId($this->soclePlanId)
            ->setTeamId($sm1->getId())->setVenueId($nord->getId())->setDayOfWeek(2)->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90);
        $this->em->persist($reservation);
        $this->em->flush();
        $v1 = $this->loadVersionOf($this->soclePlanId);

        $conn = $this->em->getConnection();
        $conn->executeStatement(
            'UPDATE team SET priority_tier_id = 2, sport_category_id = ?, level = ? WHERE id = ?',
            [$this->categoryIds['U17'], TeamLevel::REGIONAL->value, $sm1->getId()],
        );
        $conn->executeStatement('UPDATE venue SET can_split = true WHERE id = ?', [$nord->getId()]);
        $conn->executeStatement('UPDATE "constraint" SET config = ? WHERE id = ?', ['{"minStartTime":"20:00"}', $rule->getId()]);
        $conn->executeStatement('DELETE FROM reservation WHERE id = ?', [$reservation->getId()]);
        $v2 = $this->loadVersionOf($this->soclePlanId);
        $this->makeLoaded($v2);

        $this->loadVersion($v1->getId());

        $this->assertLoadAccepted('charger la v1');
        self::assertSame(
            [2, $this->categoryIds['U17'], TeamLevel::REGIONAL->value],
            array_values((array) $this->em->getConnection()->fetchAssociative('SELECT priority_tier_id, sport_category_id, level FROM team WHERE id = ?', [$sm1->getId()])),
            'rang, catégorie et niveau restent ceux d\'aujourd\'hui',
        );
        self::assertTrue((bool) $this->loadScalar('SELECT can_split FROM venue WHERE id = ?', [$nord->getId()]), '« divisible » reste celui d\'aujourd\'hui');
        self::assertSame(['minStartTime' => '19:00'], json_decode((string) $this->loadScalar('SELECT config FROM "constraint" WHERE id = ?', [$rule->getId()]), true), 'la règle revient à la v1');
        self::assertSame(1, (int) $this->loadScalar('SELECT COUNT(*) FROM reservation WHERE schedule_plan_id = ? AND team_id = ? AND venue_id = ?', [$this->soclePlanId, $sm1->getId(), $nord->getId()]), 'la réservation de la v1 revient');
    }

    /**
     * (4) Périmètre engagé : une équipe dont le niveau a changé depuis la v1, puis engagée en compétition — « Charger » la
     * v1 est accepté et son niveau ne bouge pas.
     */
    public function testLoadingAnOlderVersionNeverChangesTheLevelOfAnEngagedTeam(): void
    {
        $sm1 = $this->loadTeam('SM1', level: TeamLevel::DEPARTEMENTAL);
        $v1 = $this->loadVersionOf($this->soclePlanId);
        $this->em->getConnection()->executeStatement('UPDATE team SET level = ? WHERE id = ?', [TeamLevel::REGIONAL->value, $sm1->getId()]);
        $this->engageTeam($sm1);
        $v2 = $this->loadVersionOf($this->soclePlanId);
        $this->makeLoaded($v2);

        $this->loadVersion($v1->getId());

        $this->assertLoadAccepted('charger une version d\'avant le changement de niveau d\'une équipe engagée');
        self::assertSame($v1->getId(), $this->loadedOf($this->soclePlanId), 'l\'étoile passe sur la v1');
        self::assertSame(TeamLevel::REGIONAL->value, $this->loadScalar('SELECT level FROM team WHERE id = ?', [$sm1->getId()]), 'le niveau sous lequel elle est inscrite ne bouge pas');
    }

    /** (5) Un plan de période charge encore sa version en vigueur, et sa capacité l'offre. */
    public function testAPeriodPlanStillLoadsItsVersionInForce(): void
    {
        $this->loadTeam('SM1');
        $noel = $this->loadPeriodPlan('Vacances de Noël', '2026-12-19', '2027-01-03');
        $inForce = $this->loadVersionOf($noel);
        $this->choosePlanVersion($inForce);
        $work = $this->loadVersionOf($noel);
        $this->makeLoaded($work);

        $capabilities = $this->capabilitiesOf($inForce->getId());
        $this->loadVersion($inForce->getId());

        self::assertTrue($capabilities['canLoad'] ?? null, 'la capacité offre « Charger » sur la version en vigueur d\'une période');
        $this->assertLoadAccepted('charger la version en vigueur d\'une période');
        self::assertSame($inForce->getId(), $this->loadedOf($noel), 'l\'étoile passe sur la version en vigueur');
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->seedLoadClub('structure-decide');
    }

    /** @return array{Coach, Coach} Eden et Camille, coachs de la saison */
    private function twoCoaches(): array
    {
        $this->scopeGucToClub($this->clubId);
        $eden = $this->newCoach($this->clubId, $this->seasonId, 'Eden', 'Martin');
        $camille = $this->newCoach($this->clubId, $this->seasonId, 'Camille', 'Bernard');
        $this->em->flush();

        return [$eden, $camille];
    }

    /** Le geste de structure : l'équipe change de coach principal (l'ancien lien part, le nouveau est posé). */
    private function setMainCoach(Team $team, Coach $coach): void
    {
        $this->scopeGucToClub($this->clubId);
        $conn = $this->em->getConnection();
        $conn->executeStatement('DELETE FROM team_coach WHERE team_id = ? AND role = \'MAIN\'', [$team->getId()]);
        $conn->executeStatement(
            'INSERT INTO team_coach (id, created_at, updated_at, club_id, season_id, team_id, coach_id, role) VALUES (gen_random_uuid(), now(), now(), ?, ?, ?, ?, \'MAIN\')',
            [$this->clubId, $this->seasonId, $team->getId(), $coach->getId()],
        );
    }

    private function mainCoachOf(Team $team): string
    {
        return (string) $this->loadScalar('SELECT string_agg(coach_id::text, \',\') FROM team_coach WHERE team_id = ? AND role = \'MAIN\'', [$team->getId()]);
    }

    /** @return array<string, mixed> les capacités de la version telles que l'API les sert */
    private function capabilitiesOf(string $versionId): array
    {
        $this->client->request('GET', '/api/schedules/' . $versionId, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken, 'HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseIsSuccessful();
        $capabilities = $this->loadResponse()['capabilities'] ?? null;
        self::assertIsArray($capabilities, 'la version porte ses capacités');

        return $capabilities;
    }
}
