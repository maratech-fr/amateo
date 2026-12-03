<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Coach;
use App\Entity\Reservation;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Team;
use App\Enum\LockLevel;
use App\Enum\TeamCoachRole;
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
 * « Charger » sur sa version en vigueur. Et le changement acquis se prend aussi en validant une version de travail non
 * régénérée : la fenêtre l'annonce tant que la version n'est pas alignée, la validation l'adopte sans déplacer de séance,
 * rien n'attend plus ; une copie née de « Retravailler » après le changement est déjà alignée (lot 12 : le coach inscrit
 * appartient au planning, sa référence = lignes `TEAM_COACH` de l'entrée figée ; cas de la règle :
 * `tests/Integration/Plans/SessionCoachesTest.php`).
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

    /** Eden, ancien coach principal des U13 dans le décor de (6) à (8). */
    private string $edenId = '';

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

    /**
     * (6) Valider une version de travail non régénérée, retravaillée AVANT un changement de coach, prend le changement :
     * rien n'attend plus, aucune séance n'a bougé, les séances des U13 sont tenues par Camille, la date du changement de
     * froid n'est plus posée (lot 12 : la structure ne date plus le froid).
     */
    public function testValidatingAWorkVersionNotRegeneratedTakesThePendingCoachChangeWithoutMovingASession(): void
    {
        [$u13, $camille, $inForce, $work] = $this->coachChangedAfterRework();
        $before = $this->placesOf($inForce->getId());
        self::assertSame([$this->edenId], $this->holdersOf($work, $u13), 'témoin : avant la validation, la copie nomme encore Eden');

        $this->client->request('POST', '/api/schedules/' . $work . '/validate', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], '{}');

        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'valider la version de travail — corps : ' . $this->client->getResponse()->getContent());
        $this->client->request('GET', '/api/schedule_plans/' . $this->soclePlanId . '/pending-changes', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken, 'HTTP_ACCEPT' => 'application/json']);
        $pending = $this->loadResponse();
        self::assertSame([false, false, []], [$pending['pending'] ?? null, $pending['hasWorkVersion'] ?? null, $pending['changes'] ?? null], 'rien n\'attend plus la validation — lu : ' . json_encode($pending));
        self::assertSame($before, $this->placesOf($work), 'aucune séance n\'a bougé (équipe, gymnase, jour, heure, durée, verrou)');
        self::assertSame([$camille->getId()], $this->holdersOf($work, $u13), 'les séances des U13 sont tenues par Camille');
        self::assertNull($this->loadScalar('SELECT cold_changed_at FROM schedule_plan WHERE id = ?', [$this->soclePlanId]), 'lot 12 : un changement de coach est de la structure, il ne date plus le froid (aucune doléance ne passe « reçue avant le changement »)');
    }

    /**
     * (7) La fenêtre de validation d'une version de travail pas encore alignée (retravaillée avant le changement de coach)
     * annonce le nouveau coach des U13 — et n'écrit rien.
     */
    public function testTheValidationImpactOfAWorkVersionNotAlignedAnnouncesTheNewCoach(): void
    {
        [$u13, $camille, , $work] = $this->coachChangedAfterRework();

        $coachChanges = $this->coachChangesAnnouncedFor($work);

        self::assertSame(
            [[$u13->getId(), $camille->getId()]],
            array_map(static fn (array $change): array => [$change['teamId'] ?? null, $change['coachId'] ?? null], $coachChanges),
            'la fenêtre annonce Camille, nouveau coach des U13 — lu : ' . json_encode($coachChanges),
        );
        self::assertSame([$this->edenId], $this->holdersOf($work, $u13), 'annoncer n\'écrit rien : la copie nomme encore Eden');
    }

    /**
     * (8) « Retravailler » après un changement de coach : la copie naît alignée — ses séances des U13 sont tenues par
     * Camille, sans bouger, l'en vigueur nomme toujours Eden — et sa fenêtre de validation n'annonce plus aucun changement
     * de coach.
     */
    public function testAReworkedCopyIsBornAlignedAndItsValidationAnnouncesNoCoachChange(): void
    {
        [$u13, $camille, $inForce, $work] = $this->reworkedAfterACoachChange();

        self::assertSame([$camille->getId()], $this->holdersOf($work, $u13), 'la copie née de « Retravailler » nomme Camille');
        self::assertSame($this->placesOf($inForce->getId()), $this->placesOf($work), 'aucune séance n\'a bougé');
        self::assertSame([$this->edenId], $this->holdersOf($inForce->getId(), $u13), 'l\'en vigueur reste telle quelle : Eden');
        self::assertSame([], $this->coachChangesAnnouncedFor($work), 'la copie est déjà alignée : rien à annoncer');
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

    /**
     * Le décor de (8) : en vigueur tenue par Eden ({@see self::inForceHeldByEden}) ; les U13 passent à Camille, sans
     * valider ; « Retravailler » fait naître la version de travail (non régénérée).
     *
     * @return array{Team, Coach, Schedule, string} U13, Camille, l'en vigueur, la version de travail
     */
    private function reworkedAfterACoachChange(): array
    {
        [$u13, $camille, $inForce] = $this->inForceHeldByEden();
        $this->setMainCoach($u13, $camille);

        return [$u13, $camille, $inForce, $this->rework($inForce)];
    }

    /**
     * Le décor de (6) et (7) : en vigueur tenue par Eden ({@see self::inForceHeldByEden}) ; « Retravailler » fait naître
     * la version de travail (non régénérée, sa référence nomme Eden) ; ENSUITE les U13 passent à Camille, sans valider —
     * la copie n'est pas alignée.
     *
     * @return array{Team, Coach, Schedule, string} U13, Camille, l'en vigueur, la version de travail
     */
    private function coachChangedAfterRework(): array
    {
        [$u13, $camille, $inForce] = $this->inForceHeldByEden();
        $work = $this->rework($inForce);
        $this->setMainCoach($u13, $camille);

        return [$u13, $camille, $inForce, $work];
    }

    /**
     * Les U13, tenus par Eden, ont une séance le lundi 18:00 au Gymnase Nord dans la version en vigueur (chargée) ; son
     * entrée figée porte, comme la génération, la ligne `TEAM_COACH` du lien Eden → U13 (sa référence, lot 12).
     *
     * @return array{Team, Coach, Schedule} U13, Camille, l'en vigueur
     */
    private function inForceHeldByEden(): array
    {
        $u13 = $this->loadTeam('U13');
        [$eden, $camille] = $this->twoCoaches();
        $this->edenId = $eden->getId();
        $this->setMainCoach($u13, $eden);
        $nord = $this->loadVenue('Gymnase Nord');
        $inForce = $this->loadVersionOf($this->soclePlanId);
        $this->em->persist((new ScheduleSlotTemplate)->setClubId($this->clubId)->setSeasonId($this->seasonId)->setScheduleId($inForce->getId())
            ->setTeamId($u13->getId())->setVenueId($nord->getId())->setCoachId($eden->getId())->setDayOfWeek(1)
            ->setStartTime(new DateTimeImmutable('18:00'))->setDurationMinutes(90)->setLockLevel(LockLevel::NONE));
        $this->em->flush();
        $this->choosePlanVersion($inForce);
        $this->makeLoaded($inForce);
        $link = (string) $this->loadScalar('SELECT id FROM team_coach WHERE team_id = ? AND role = \'MAIN\'', [$u13->getId()]);
        $this->em->getConnection()->executeStatement('UPDATE schedule SET snapshot_data = ? WHERE id = ?', [json_encode(['constraints' => [[
            'id' => 'team-coach:' . $link, 'teamId' => $u13->getId(), 'type' => 'TEAM_COACH', 'value' => $eden->getId(),
            'metadata' => ['coachId' => $eden->getId(), 'role' => TeamCoachRole::MAIN->value],
        ]]], \JSON_THROW_ON_ERROR), $inForce->getId()]);
        self::assertNotSame('[]', $this->loadScalar('SELECT snapshot_data FROM schedule WHERE id = ?', [$inForce->getId()]), 'décor : l\'en vigueur porte sa référence');

        return [$u13, $camille, $inForce];
    }

    /** Le geste « Retravailler » sur la version en vigueur ; rend l'identifiant de la copie née. */
    private function rework(Schedule $inForce): string
    {
        $this->client->request('POST', '/api/schedules/' . $inForce->getId() . '/rework', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], '{}');
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), 'décor : « Retravailler » — corps : ' . $this->client->getResponse()->getContent());

        return (string) ($this->loadResponse()['id'] ?? '');
    }

    /** @return list<string|null> les coachs inscrits sur les séances de l'équipe dans la version, sans doublon */
    private function holdersOf(string $versionId, Team $team): array
    {
        return array_values(array_unique(array_column(
            $this->em->getConnection()->fetchAllAssociative('SELECT coach_id FROM schedule_slot_template WHERE schedule_id = ? AND team_id = ? ORDER BY id', [$versionId, $team->getId()]),
            'coach_id',
        )));
    }

    /** @return list<array<string, mixed>> les changements de coach qu'annonce la fenêtre de validation de la version */
    private function coachChangesAnnouncedFor(string $versionId): array
    {
        $this->client->request('GET', '/api/schedules/' . $versionId . '/validate-impact', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->managerToken, 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $coachChanges = $this->loadResponse()['coachChanges'] ?? null;
        self::assertIsArray($coachChanges);

        return array_values($coachChanges);
    }

    /** @return list<array<string, mixed>> la place de chaque séance de la version, sans son identifiant ni son coach */
    private function placesOf(string $versionId): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT team_id, venue_id, day_of_week, start_time, duration_minutes, lock_level FROM schedule_slot_template WHERE schedule_id = ? ORDER BY team_id, day_of_week, start_time',
            [$versionId],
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
