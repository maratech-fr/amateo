<?php

declare(strict_types=1);

namespace App\Tests\Integration\Api;

use App\Entity\Club;
use App\Entity\ClubUser;
use App\Entity\Schedule;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\Team;
use App\Entity\User;
use App\Entity\Venue;
use App\Enum\LockLevel;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Plans\PlanComposition;
use App\Service\ClubGenerationLock;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\CreatesPeopleAndPlacesTrait;
use App\Tests\CreatesPeriodPlanTrait;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\SeasonPlanOf;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * P4-320 (axe planning lifecycle, ADDITIF) — les gestes de GRILLE et de VERROU laissent
 * une trace d'audit RGPD (accountability, art. 5.2) : qui a touché quoi, quand, SANS PII.
 *
 * Ce que chaque cas protège, en une phrase (promesse) :
 *  1. poser/retirer un verrou (POST manual-edit/lock → ManualEditService::applyLock) écrit UNE
 *     ligne `lock.changed` avec acteur, club, l'id du créneau et les niveaux avant/après ;
 *  2. créer/éditer un créneau de grille (VenueTrainingSlotStateProcessor) ou régler la ligne d'un gymnase ou d'une
 *     équipe dans une période (`PUT /api/plan_venues/{id}`, `PUT /api/plan_teams/{id}`, lot 6 PR 8c) écrit
 *     `grid.changed` avec ids + jour/heures (ou réglage) avant/après ; vider ou reprendre la grille d'un gymnase de
 *     période (`POST /api/plan_venues/{id}/clear-grid|reset-grid`) écrit `grid.changed` qui nomme le geste ;
 *  3. (« Charger » écrit UN SEUL événement agrégé portant un compteur : depuis le lot conception 5 PR 3, la
 *     seule route de chargement, socle comme période, est prouvée par `Integration/Api/LoadVersionAuditTest`) ;
 *  4. supprimer un créneau de grille reste tracé par l'`entity.deleted` existant du
 *     choke-point AbstractStateProcessor::processDelete, SANS doublon `grid.changed` ;
 *  5. transversal : aucun nom ni e-mail ne voyage dans `details` (ids/niveaux/compteurs seuls).
 *
 * NIVEAU — PHPUnit intégration (API réelle) : chaque promesse TRAVERSE le serveur
 * (contrôleur/processeur → service → écriture AuditTrail), jsdom n'en voit rien, et ce n'est
 * pas un enchaînement métier de bout en bout (→ pas Behat, charte `tests-par-parcours.md` §2 :
 * « une seule règle serveur → PHPUnit »). Un test de service NU ne serait pas moins cher : le
 * foyer `applyLock` exige un acteur authentifié (Security), un créneau tenant-scopé persisté et
 * le GUC — le même coût que l'appel API, qui prouve EN PLUS que l'acteur remonte de bout en bout.
 *
 * CONTRAT imposé à l'implémentation (💊 NEO), valeurs d'enum FIGÉES :
 *   - AuditAction::LOCK_CHANGED = 'lock.changed', AuditAction::GRID_CHANGED = 'grid.changed' ;
 *   - lock.changed (foyer ManualEditService::applyLock) : entity_type 'ScheduleSlotTemplate',
 *     entity_id = id du créneau, acteur = utilisateur courant, club = clubId du créneau ;
 *     details = { "before": <LockLevel->value>, "after": <LockLevel->value> } ;
 *   - grid.changed (foyer VenueTrainingSlotStateProcessor POST/PUT) : entity_type
 *     'VenueTrainingSlot', entity_id = id du créneau ; details = { "venueId", "schedulePlanId"|null,
 *     "before": null|{"dayOfWeek":int,"startTime":"H:i"}, "after": {"dayOfWeek":int,"startTime":"H:i"} } ;
 *   - grid.changed (PUT d'une ligne de gymnase d'un plan de PÉRIODE) : entity_type 'PlanVenue', entity_id = id de
 *     la ligne ; details = { "venueId", "schedulePlanId", "before": {"participates","closureLifted",…},
 *     "after": {"participates","closureLifted",…} } ;
 *   - grid.changed (POST clear-grid / reset-grid d'une ligne de gymnase de période) : entity_type 'PlanVenue',
 *     entity_id = id de la ligne ; details = { "venueId", "schedulePlanId", "action": "clear-grid"|"reset-grid" } ;
 *   - grid.changed (PUT d'une ligne d'équipe d'un plan de PÉRIODE) : entity_type 'PlanTeam', entity_id = id de la
 *     ligne ; details = { "teamId", "schedulePlanId", "before": {"participates","sessionsPerWeek",…},
 *     "after": {…} } — jamais le nom de l'équipe ;
 *   - processDelete d'un VenueTrainingSlot : garder `entity.deleted` (choke-point existant), ne
 *     PAS émettre `grid.changed`.
 * Un écart MÉCANIQUE de nom de clé (ex. `after` → `to`) est adapté par 💊 NEO (option A), jamais
 * un ajout/retrait de cas.
 *
 * Piège Redis : aucun FLUSHALL ici (on ne touche pas Redis). APP_ENV=test explicite (CI/Makefile).
 */
#[Group('phase1')]
#[Group('integration')]
final class GridLockAuditTest extends WebTestCase
{
    use ChoosesPlanVersionTrait;
    use CreatesPeopleAndPlacesTrait;
    use CreatesPeriodPlanTrait;
    use CreatesReferencedStructureTrait;
    use TenantGucTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $em;

    private Club $club;

    private User $manager;

    private Season $season;

    private string $token;

    /**
     * Promesse 1 — poser un verrou HARD écrit `lock.changed` (acteur, club, créneau, NONE→HARD).
     */
    public function testApplyingAHardLockRecordsLockChangedWithLevelsAndActor(): void
    {
        $schedule = $this->createSchedule(ScheduleStatus::COMPLETED);
        $slot = $this->createSlot($schedule, dayOfWeek: 2, startHm: '18:00');

        $this->postLock($slot->getId(), 'HARD');
        self::assertResponseIsSuccessful();

        $rows = $this->auditRows('lock.changed');
        self::assertCount(1, $rows, 'poser un verrou trace UNE ligne lock.changed');
        self::assertSame($slot->getId(), $rows[0]['entity_id'], 'la ligne désigne le créneau touché');
        self::assertSame('ScheduleSlotTemplate', $rows[0]['entity_type']);
        self::assertSame($this->manager->getId(), $rows[0]['actor_user_id'], 'acteur tracé');
        self::assertSame($this->club->getId(), $rows[0]['club_id'], 'club tracé');

        $details = $this->details($rows[0]);
        self::assertSame('NONE', $details['before'] ?? null, 'niveau AVANT');
        self::assertSame('HARD', $details['after'] ?? null, 'niveau APRÈS');
    }

    /**
     * Promesse 1 — retirer un verrou (HARD→NONE) écrit `lock.changed` avec l'avant ET l'après.
     */
    public function testRemovingALockRecordsLockChangedWithHardThenNone(): void
    {
        $schedule = $this->createSchedule(ScheduleStatus::COMPLETED);
        $slot = $this->createSlot($schedule, dayOfWeek: 2, startHm: '18:00', lockLevel: LockLevel::HARD);

        $this->postLock($slot->getId(), 'NONE');
        self::assertResponseIsSuccessful();

        $rows = $this->auditRows('lock.changed');
        self::assertCount(1, $rows, 'retirer un verrou trace UNE ligne lock.changed');
        $details = $this->details($rows[0]);
        self::assertSame('HARD', $details['before'] ?? null, 'le niveau AVANT retrait est capturé');
        self::assertSame('NONE', $details['after'] ?? null, 'le niveau APRÈS retrait est capturé');
    }

    /**
     * Promesse 2 — créer un créneau de grille écrit `grid.changed` (ids + jour/heure, avant null).
     */
    public function testCreatingAGridSlotRecordsGridChangedWithTheNewDayAndTime(): void
    {
        $venue = $this->createVenue();
        $this->postSlot($venue->getId(), 1, '18:00', 90);
        self::assertResponseStatusCodeSame(201);
        $slotId = $this->decode()['id'];

        $rows = $this->auditRows('grid.changed');
        self::assertCount(1, $rows, 'créer un créneau trace UNE ligne grid.changed');
        self::assertSame($slotId, $rows[0]['entity_id']);
        self::assertSame('VenueTrainingSlot', $rows[0]['entity_type']);

        $details = $this->details($rows[0]);
        self::assertSame($venue->getId(), $details['venueId'] ?? null, 'id du gymnase tracé');
        self::assertArrayHasKey('before', $details);
        self::assertNull($details['before'], 'à la création, pas d\'état antérieur');
        self::assertSame(1, $details['after']['dayOfWeek'] ?? null, 'jour posé tracé');
        self::assertSame('18:00', $details['after']['startTime'] ?? null, 'heure posée tracée');
    }

    /**
     * Promesse 2 — éditer un créneau (jour/heure) écrit `grid.changed` avec AVANT et APRÈS.
     */
    public function testEditingAGridSlotRecordsGridChangedWithDayAndTimeBeforeAndAfter(): void
    {
        $venue = $this->createVenue();
        $this->postSlot($venue->getId(), 1, '18:00', 90);
        self::assertResponseStatusCodeSame(201);
        $slotId = $this->decode()['id'];

        $this->client->request('PUT', '/api/venue_training_slots/' . $slotId, [], [], $this->headers(), json_encode([
            'venueId' => $venue->getId(),
            'dayOfWeek' => 2,
            'startTime' => '20:00',
            'durationMinutes' => 90,
            'capacity' => 1,
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $rows = $this->auditRows('grid.changed');
        self::assertCount(2, $rows, 'création puis édition = deux traces grid.changed');

        // La ligne d'ÉDITION est celle dont l'état antérieur n'est pas nul — repérée par ce
        // critère (et non par l'ordre : occurred_at est à la seconde, POST et PUT la partagent).
        $editRow = null;
        foreach ($rows as $row) {
            $details = $this->details($row);
            if (null !== ($details['before'] ?? null)) {
                $editRow = $details;
            }
        }
        self::assertNotNull($editRow, 'une des deux traces porte l\'état avant édition');
        self::assertSame(1, $editRow['before']['dayOfWeek'] ?? null, 'jour AVANT');
        self::assertSame('18:00', $editRow['before']['startTime'] ?? null, 'heure AVANT');
        self::assertSame(2, $editRow['after']['dayOfWeek'] ?? null, 'jour APRÈS');
        self::assertSame('20:00', $editRow['after']['startTime'] ?? null, 'heure APRÈS');
    }

    /**
     * Promesse 2 (lot 6, PR 8c : la route d'exception partie, le réglage d'un gymnase de période s'écrit par sa ligne)
     * — lever la fermeture puis décocher le gymnase d'une période (`PUT /api/plan_venues/{id}`) écrit, à chaque
     * geste, UNE trace `grid.changed` sur la ligne, avec le réglage avant et après.
     */
    public function testSettingAndChangingAPeriodVenueLineRecordsGridChanged(): void
    {
        $venue = $this->createVenue();
        $planId = $this->createPeriodPlan($this->club->getId(), $this->season->getId());
        $line = $this->lineIdOf('plan_venue', 'venue_id', $planId, $venue->getId());

        $this->putLine('plan_venues', $line, ['closureLifted' => true]);
        $this->putLine('plan_venues', $line, ['participates' => false]);

        $rows = $this->auditRows('grid.changed');
        self::assertCount(2, $rows, 'lever la fermeture puis décocher = deux traces grid.changed');
        foreach ($rows as $row) {
            self::assertSame('PlanVenue', $row['entity_type']);
            self::assertSame($line, $row['entity_id'], 'la trace désigne la ligne du gymnase dans le plan');
            self::assertSame($this->manager->getId(), $row['actor_user_id'], 'acteur tracé');
            self::assertSame($venue->getId(), $this->details($row)['venueId'] ?? null, 'id du gymnase tracé');
            self::assertSame($planId, $this->details($row)['schedulePlanId'] ?? null, 'plan de période tracé');
        }

        // La trace du décochage porte le réglage antérieur (fermeture levée, coché) et le nouveau (décoché).
        $changeRow = null;
        foreach ($rows as $row) {
            $details = $this->details($row);
            if (false === ($details['after']['participates'] ?? null)) {
                $changeRow = $details;
            }
        }
        self::assertNotNull($changeRow, 'une des deux traces porte le décochage');
        self::assertSame(['participates' => true, 'closureLifted' => true], array_intersect_key($changeRow['before'] ?? [], array_flip(['participates', 'closureLifted'])), 'réglage AVANT');
        self::assertSame(['participates' => false, 'closureLifted' => true], array_intersect_key($changeRow['after'] ?? [], array_flip(['participates', 'closureLifted'])), 'réglage APRÈS');
    }

    /**
     * Promesse 4 — supprimer un créneau reste tracé par `entity.deleted`, SANS doublon `grid.changed`.
     */
    public function testDeletingAGridSlotStaysTrackedByEntityDeletedWithoutDuplicateGridChanged(): void
    {
        $venue = $this->createVenue();
        $this->postSlot($venue->getId(), 1, '18:00', 90);
        self::assertResponseStatusCodeSame(201);
        $slotId = $this->decode()['id'];

        $this->client->request('DELETE', '/api/venue_training_slots/' . $slotId, [], [], $this->headers());
        self::assertContains($this->client->getResponse()->getStatusCode(), [200, 204]);

        $deleted = $this->auditRowsFor('entity.deleted', $slotId);
        self::assertCount(1, $deleted, 'la suppression reste tracée par le choke-point entity.deleted');
        self::assertSame('VenueTrainingSlot', $deleted[0]['entity_type']);

        $gridForSlot = $this->auditRowsFor('grid.changed', $slotId);
        self::assertCount(1, $gridForSlot, 'une seule trace grid.changed — celle de la création (le DELETE n\'en ajoute pas)');
    }

    /**
     * Promesse 4 (lot 6, PR 8c : les gestes « Vider » et « Reprendre la grille du planning de saison » d'un gymnase de
     * période passent sur sa ligne, `POST /api/plan_venues/{id}/clear-grid` et `…/reset-grid` ; ils remplacent le mode
     * « vierge » et le retour au défaut, tracés avant le lot) : chaque geste écrit UNE trace `grid.changed` sur la ligne,
     * qui nomme le geste, avec l'acteur et le club, sans donnée personnelle.
     */
    public function testGridActionsOnAPeriodVenueLineAreTracked(): void
    {
        $venue = $this->createVenue();
        $planId = $this->createPeriodPlan($this->club->getId(), $this->season->getId());
        $line = $this->lineIdOf('plan_venue', 'venue_id', $planId, $venue->getId());

        foreach (['clear-grid', 'reset-grid'] as $action) {
            $this->client->request('POST', '/api/plan_venues/' . $line . '/' . $action, [], [], $this->headers(), '{}');
            self::assertResponseStatusCodeSame(200, $action . ' — ' . substr((string) $this->client->getResponse()->getContent(), 0, 300));
        }

        $rows = $this->auditRowsFor('grid.changed', $line);
        self::assertCount(2, $rows, 'vider puis reprendre = deux traces grid.changed sur la ligne');
        $actions = [];
        foreach ($rows as $row) {
            self::assertSame('PlanVenue', $row['entity_type']);
            self::assertSame($this->manager->getId(), $row['actor_user_id'], 'acteur tracé');
            self::assertSame($this->club->getId(), $row['club_id'], 'club tracé');
            $details = $this->details($row);
            self::assertSame([$venue->getId(), $planId], [$details['venueId'] ?? null, $details['schedulePlanId'] ?? null], 'gymnase et plan tracés');
            $actions[] = $details['action'] ?? null;
            $json = (string) $row['details'];
            foreach ([$this->manager->getFirstName(), $this->manager->getLastName(), explode('@', $this->manager->getEmail())[0]] as $personal) {
                self::assertStringNotContainsString($personal, $json, 'aucune donnée personnelle dans details');
            }
        }
        self::assertEqualsCanonicalizing(['clear-grid', 'reset-grid'], $actions, 'chaque trace nomme son geste');
    }

    /**
     * Jumeau du cas gymnase, pour le réglage d'équipe de période (lot 6, PR 8c : la route d'exception partie, il s'écrit
     * par la ligne de l'équipe dans le plan, `PUT /api/plan_teams/{id}` ; il remplace le retour au socle tracé avant le
     * lot) : décocher l'équipe et changer ses séances dans une période écrit UNE trace `grid.changed` sur la ligne, avec
     * le réglage avant et après, l'acteur et le club, sans donnée personnelle.
     */
    public function testSettingAPeriodTeamLineRecordsGridChanged(): void
    {
        // L'équipe existe AVANT la naissance du plan : sa ligne naît cochée (une équipe arrivée après naît décochée,
        // `PlanComposition::ensureLines`, ADR-0008) — le geste audité est bien le décochage.
        $this->scopeGucToClub($this->club->getId());
        $team = (new Team)->setClubId($this->club->getId())->setSeasonId($this->season->getId())->setSportCategoryId('33333333-3333-3333-3333-333333333333')
            ->setPriorityTierId(1)->setName('SM1')->setIsActive(true);
        $this->em->persist($team);
        $this->em->flush();
        self::getContainer()->get(PlanComposition::class)->ensureLines($this->season->getId());
        $this->em->flush();
        $planId = $this->createPeriodPlan($this->club->getId(), $this->season->getId());
        $line = $this->lineIdOf('plan_team', 'team_id', $planId, $team->getId());

        $this->putLine('plan_teams', $line, ['participates' => false, 'sessionsPerWeek' => 1]);

        $rows = $this->auditRowsFor('grid.changed', $line);
        self::assertCount(1, $rows, 'régler l\'équipe dans la période laisse UNE trace grid.changed sur sa ligne');
        self::assertSame('PlanTeam', $rows[0]['entity_type']);
        self::assertSame($this->manager->getId(), $rows[0]['actor_user_id'], 'acteur tracé');
        self::assertSame($this->club->getId(), $rows[0]['club_id'], 'club tracé');
        $details = $this->details($rows[0]);
        self::assertSame([$team->getId(), $planId], [$details['teamId'] ?? null, $details['schedulePlanId'] ?? null], 'équipe et plan tracés');
        self::assertTrue($details['before']['participates'] ?? null, 'cochée AVANT');
        self::assertSame([false, 1], [$details['after']['participates'] ?? null, $details['after']['sessionsPerWeek'] ?? null], 'décochée, une séance APRÈS');
        $json = (string) $rows[0]['details'];
        foreach ([$this->manager->getFirstName(), $this->manager->getLastName(), explode('@', $this->manager->getEmail())[0], 'SM1'] as $personal) {
            self::assertStringNotContainsString($personal, $json, 'aucun nom dans details');
        }
    }

    /**
     * Promesse 5 (transversal) — aucun nom ni e-mail ne voyage dans `details` : ids/niveaux seuls.
     */
    public function testAuditDetailsNeverCarryNamesOrEmails(): void
    {
        // Un geste de verrou ET un geste de grille, pour balayer les deux foyers d'un coup.
        $schedule = $this->createSchedule(ScheduleStatus::COMPLETED);
        $slot = $this->createSlot($schedule, dayOfWeek: 2, startHm: '18:00');
        $this->postLock($slot->getId(), 'HARD');
        self::assertResponseIsSuccessful();

        $venue = $this->createVenue();
        $this->postSlot($venue->getId(), 3, '19:00', 90);
        self::assertResponseStatusCodeSame(201);

        $this->scopeGucToClub($this->club->getId());
        $allDetails = $this->em->getConnection()->fetchFirstColumn(
            'SELECT details FROM audit_log WHERE club_id = :cid',
            ['cid' => $this->club->getId()],
        );
        $this->clearGuc();
        self::assertNotEmpty($allDetails, 'des traces ont bien été écrites (sinon le no-PII serait creux)');

        $emailLocalPart = explode('@', $this->manager->getEmail())[0];
        foreach ($allDetails as $details) {
            $json = (string) $details;
            self::assertStringNotContainsString($this->manager->getFirstName(), $json, 'pas de prénom dans details');
            self::assertStringNotContainsString($this->manager->getLastName(), $json, 'pas de nom dans details');
            self::assertStringNotContainsString($emailLocalPart, $json, 'pas d\'e-mail dans details');
        }
    }

    /** Un verrou posé pendant une génération est refusé (409 codé), rien écrit, rien tracé. */
    public function testLockingDuringAGenerationIsRefusedAndLeavesNoTrace(): void
    {
        $schedule = $this->createSchedule(ScheduleStatus::COMPLETED);
        $slot = $this->createSlot($schedule, dayOfWeek: 2, startHm: '18:00');
        $generationLock = self::getContainer()->get(ClubGenerationLock::class);
        $token = $generationLock->acquire($this->club->getId(), 60);
        self::assertNotNull($token, 'seed: le verrou de génération doit être acquis');

        try {
            $this->postLock($slot->getId(), 'HARD');
            self::assertResponseStatusCodeSame(409);
            self::assertSame('generation_in_progress', $this->decode()['code'] ?? null);
        } finally {
            $generationLock->release($this->club->getId(), $token);
        }

        self::assertSame([], $this->auditRows('lock.changed'), 'un refus ne laisse pas de trace');
        $this->em->clear();
        $this->scopeGucToClub($this->club->getId());
        self::assertSame(LockLevel::NONE, $this->em->getRepository(ScheduleSlotTemplate::class)->find($slot->getId())?->getLockLevel());
    }

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get('security.user_password_hasher');
        $uid = uniqid('', true);

        $this->club = (new Club)->setName('GLA ' . $uid)->setSlug('gla-' . $uid)
            ->setTimezone('Europe/Paris')->setLocale('fr')->setOnboardingCompleted(true);
        $this->em->persist($this->club);

        // Prénom/nom/e-mail DISTINCTS et non triviaux : le test no-PII les cherche dans `details`.
        $this->manager = (new User)->setEmail('gla-mgr-' . $uid . '@test.com')->setFirstName('Gerald')->setLastName('Lantier');
        $this->manager->setPasswordHash($hasher->hashPassword($this->manager, 'Password123!'));
        $this->em->persist($this->manager);
        $this->em->flush();

        $this->scopeGucToClub($this->club->getId());
        $this->em->persist((new ClubUser)->setClubId($this->club->getId())->setUserId($this->manager->getId())->setRole('admin')->setIsActive(true));
        $this->season = (new Season)->setClubId($this->club->getId())->setName('2025-2026')
            ->setStartDate(new DateTimeImmutable('2025-09-01'))->setEndDate(new DateTimeImmutable('2026-06-30'))->setStatus(SeasonStatus::ACTIVE);
        $this->em->persist($this->season);
        $this->em->flush();
        SeasonPlanOf::id(self::getContainer(), $this->season->getId());

        $this->token = $container->get(JWTTokenManagerInterface::class)->create($this->manager);
    }

    private function createSchedule(ScheduleStatus $status): Schedule
    {
        $schedule = (new Schedule)->setClubId($this->club->getId())->setSeasonId($this->season->getId())
            ->setName('Plan')->setStatus($status);
        // lot D : schedule_plan_id NOT NULL — linkSeededSchedule résout le plan SEASON, le pose,
        // persiste et numérote (plan AVANT persist).
        $this->linkSeededSchedule($schedule);
        $this->em->flush();

        return $schedule;
    }

    private function createSlot(
        Schedule $schedule,
        int $dayOfWeek,
        string $startHm,
        string $venueId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
        LockLevel $lockLevel = LockLevel::NONE,
    ): ScheduleSlotTemplate {
        $this->scopeGucToClub($this->club->getId());
        $startTime = DateTimeImmutable::createFromFormat('!H:i', $startHm);
        self::assertInstanceOf(DateTimeImmutable::class, $startTime);
        $slot = (new ScheduleSlotTemplate)
            ->setClubId($schedule->getClubId())
            ->setSeasonId($schedule->getSeasonId())
            ->setScheduleId($schedule->getId())
            ->setTeamId('44444444-4444-4444-8444-444444444444')
            ->setVenueId($venueId)
            ->setDayOfWeek($dayOfWeek)
            ->setStartTime($startTime)
            ->setDurationMinutes(90)
            ->setLockLevel($lockLevel);
        $this->ensureReferencedStructureOf($slot);
        $this->em->persist($slot);
        $this->em->flush();

        return $slot;
    }

    private function createVenue(): Venue
    {
        $this->scopeGucToClub($this->club->getId());
        $venue = $this->newVenue($this->club->getId(), $this->season->getId(), 'Venue ' . uniqid())->setIsActive(true)->setCanSplit(false);
        $this->em->persist($venue);
        $this->em->flush();

        return $venue;
    }

    private function postLock(string $slotId, string $lockLevel): void
    {
        $this->client->request('POST', "/api/schedule-slots/{$slotId}/manual-edit/lock", [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->token,
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['lockLevel' => $lockLevel], \JSON_THROW_ON_ERROR));
    }

    private function postSlot(string $venueId, int $day, string $start, int $duration): void
    {
        $this->client->request('POST', '/api/venue_training_slots', [], [], $this->headers(), json_encode([
            'schedulePlanId' => SeasonPlanOf::id(self::getContainer(), $this->season->getId()),
            'venueId' => $venueId,
            'dayOfWeek' => $day,
            'startTime' => $start,
            'durationMinutes' => $duration,
            'capacity' => 1,
        ], \JSON_THROW_ON_ERROR));
    }

    /** L'id de la ligne d'un objet (équipe, gymnase) dans un plan, lu en SQL sous le contexte du club. */
    private function lineIdOf(string $table, string $column, string $planId, string $objectId): string
    {
        $this->scopeGucToClub($this->club->getId());
        $id = $this->em->getConnection()->fetchOne(\sprintf('SELECT id FROM %s WHERE schedule_plan_id = ? AND %s = ?', $table, $column), [$planId, $objectId]);
        $this->clearGuc();
        self::assertIsString($id, \sprintf('la ligne %s existe dans le plan de période', $table));

        return $id;
    }

    /** @param array<string, mixed> $body */
    private function putLine(string $route, string $lineId, array $body): void
    {
        $this->client->request('PUT', '/api/' . $route . '/' . $lineId, [], [], $this->headers(), json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(200, substr((string) $this->client->getResponse()->getContent(), 0, 300));
    }

    /**
     * Les lignes d'audit du club pour une action donnée, lues sous le GUC tenant (dama : l'écriture
     * de la connexion default reste dans la transaction de test, visible sous le bon GUC).
     *
     * @return list<array<string, mixed>>
     */
    private function auditRows(string $action): array
    {
        $this->scopeGucToClub($this->club->getId());
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT * FROM audit_log WHERE club_id = :cid AND action = :action',
            ['cid' => $this->club->getId(), 'action' => $action],
        );
        $this->clearGuc();

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function auditRowsFor(string $action, string $entityId): array
    {
        $this->scopeGucToClub($this->club->getId());
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT * FROM audit_log WHERE club_id = :cid AND action = :action AND entity_id = :eid',
            ['cid' => $this->club->getId(), 'action' => $action, 'eid' => $entityId],
        );
        $this->clearGuc();

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function details(array $row): array
    {
        $decoded = json_decode((string) $row['details'], true, flags: \JSON_THROW_ON_ERROR);

        return \is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed> */
    private function decode(): array
    {
        $decoded = json_decode($this->client->getResponse()->getContent() ?: '{}', true, flags: \JSON_THROW_ON_ERROR);

        return \is_array($decoded) ? $decoded : [];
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
