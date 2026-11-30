<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Club;
use App\Entity\Schedule;
use App\Entity\ScheduleDiagnostic;
use App\Entity\ScheduleSlotTemplate;
use App\Entity\Season;
use App\Entity\SolverMetric;
use App\Enum\LockLevel;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Message\GenerateScheduleMessage;
use App\MessageHandler\GenerateScheduleHandler;
use App\Plans\PlanStates;
use App\Service\ClubGenerationLock;
use App\Service\DiagnosticMessageBuilder;
use App\Service\EngineClient;
use App\Service\OutputCreditLedger;
use App\Service\RequestIdContext;
use App\Service\ScheduleConstraintBuilder;
use App\Service\ScheduleDiagnosticsRecorder;
use App\Service\SchedulePlanProvisioner;
use App\Service\ScheduleProgressPublisher;
use App\Service\ScheduleResultImporter;
use App\Service\SolverMetricsMapper;
use App\Service\SolverMetricsRecorder;
use App\Service\TenantConnectionContext;
use App\Tests\CreatesReferencedStructureTrait;
use App\Tests\CrossStack\EngineFailureTypeMirrorTest;
use App\Tests\TenantGucTrait;
use DAMA\DoctrineTestBundle\PHPUnit\PHPUnitExtension;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * BCK-01 non-regression on the generation handler's failure semantics.
 */
#[Group('phase1')]
#[Group('integration')]
final class GenerateScheduleFailureTest extends KernelTestCase
{
    use CreatesReferencedStructureTrait;
    use TenantGucTrait;

    /** Le préfixe de slug du seul club dont la copie est refusée par le déclencheur de test. */
    private const string COPY_FAILS_SLUG = 'copie-impossible';

    public static function tearDownAfterClass(): void
    {
        self::dropTheTrigger();
        parent::tearDownAfterClass();
    }

    /**
     * Retire le déclencheur de test. `DROP TRIGGER` veut un verrou exclusif sur `schedule_state` : la transaction du
     * test (DAMA, ouverte jusqu'au début du test suivant) en tient un dès qu'elle a lu ou écrit la table, et le DROP
     * attendrait jusqu'au délai d'inactivité, qui tuerait la connexion de test et ferait tomber tous les tests suivants
     * du processus. On annule donc d'abord cette transaction, on retire, puis on en rouvre une pour DAMA. Le catalogue
     * se lit sans verrou sur la table : rien à faire si le déclencheur n'existe pas.
     */
    private static function dropTheTrigger(): void
    {
        $owner = self::ownerConnection();
        try {
            if (false === $owner->fetchOne('SELECT 1 FROM pg_trigger WHERE tgname = \'test_copy_fails\'') && false === $owner->fetchOne('SELECT 1 FROM pg_proc WHERE proname = \'test_copy_fails\'')) {
                return;
            }
            PHPUnitExtension::rollBack();
            try {
                if (false !== $owner->fetchOne('SELECT 1 FROM pg_trigger WHERE tgname = \'test_copy_fails\'')) {
                    $owner->executeStatement('DROP TRIGGER IF EXISTS test_copy_fails ON schedule_state');
                }
                $owner->executeStatement('DROP FUNCTION IF EXISTS test_copy_fails()');
            } finally {
                PHPUnitExtension::beginTransaction();
            }
        } finally {
            $owner->close();
        }
    }

    /** La connexion du propriétaire du schéma (poser un déclencheur exige d'être propriétaire de la table). */
    private static function ownerConnection(): Connection
    {
        $url = $_SERVER['DATABASE_ADMIN_URL'] ?? $_ENV['DATABASE_ADMIN_URL'] ?? getenv('DATABASE_ADMIN_URL');
        self::assertIsString($url, 'DATABASE_ADMIN_URL doit être posée');

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql'])->parse($url));
    }

    /**
     * Mercure is best-effort: a valid COMPLETED solve must survive a publish
     * failure. Before the fix, a Mercure blip on the post-solve publish threw
     * out of generate() and the ~650 s solve was discarded (marked FAILED /
     * left frozen). The result is persisted before the publish, and the publish
     * is swallowed → the schedule must end COMPLETED.
     */
    public function testMercurePublishFailureDoesNotDiscardACompletedSolve(): void
    {
        [$em, $club, $schedule] = $this->seedScheduleReadyToGenerate('mercure-blip');
        $scheduleId = $schedule->getId();

        $engineResult = json_encode([
            'status' => 'completed',
            'score' => 0,
            'slots' => [],
            'diagnostics' => [],
        ], \JSON_THROW_ON_ERROR);

        $hub = $this->createMock(HubInterface::class);
        $hub->method('publish')->willReturnCallback(static function (Update $update): string {
            throw new RuntimeException('mercure unavailable');
        });

        $this->runHandler($em, $club->getId(), $scheduleId, new MockHttpClient(new MockResponse($engineResult, ['http_code' => 200])), $hub);

        $this->scopeGucToClub($club->getId());
        $em->clear();
        $reloaded = $em->getRepository(Schedule::class)->find($scheduleId);
        self::assertInstanceOf(Schedule::class, $reloaded);
        self::assertSame(
            ScheduleStatus::COMPLETED,
            $reloaded->getStatus(),
            'a persisted COMPLETED solve must survive a best-effort Mercure publish failure',
        );
        self::assertSame(1, $em->getRepository(SolverMetric::class)->count(['scheduleId' => $scheduleId]));

        // P5-10 — the handler stamped solveStartedAt at the GENERATING flush, and the
        // recorder copied both lifecycle instants + the payload size onto the metric row.
        self::assertNotNull($reloaded->getSolveStartedAt(), 'the handler stamps solveStartedAt at the GENERATING flush');
        $metric = $em->getRepository(SolverMetric::class)->findOneBy(['scheduleId' => $scheduleId]);
        self::assertInstanceOf(SolverMetric::class, $metric);
        self::assertNotNull($metric->getQueuedAt(), 'queuedAt copied from the schedule onto the metric');
        self::assertNotNull($metric->getSolveStartedAt(), 'solveStartedAt copied onto the metric');
        self::assertNotNull($metric->getPayloadBytes());
        self::assertGreaterThan(0, $metric->getPayloadBytes(), 'payload_bytes = strlen of the serialized snapshot');
    }

    /**
     * A genuine error inside generate() (here: the importer rejecting a malformed
     * solver slot) must leave a *clean* terminal FAILED — never a half-success.
     * In particular the season baseline must NOT be designated off a run that
     * failed, and a client-safe diagnostic must be recorded.
     */
    public function testUncaughtGenerationErrorLeavesCleanFailed(): void
    {
        [$em, $club, $schedule, $season] = $this->seedScheduleReadyToGenerate('gen-error');
        $scheduleId = $schedule->getId();
        $seasonId = $season->getId();

        // A HARD slot with an unparseable startTime → ScheduleResultImporter throws.
        $engineResult = json_encode([
            'status' => 'completed',
            'score' => 10,
            'slots' => [[
                'id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'teamId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                'venueId' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
                'dayOfWeek' => 1,
                'startTime' => 'not-a-time',
                'durationMinutes' => 60,
                'lockLevel' => 'HARD',
            ]],
            'diagnostics' => [],
        ], \JSON_THROW_ON_ERROR);

        $hub = $this->createMock(HubInterface::class);
        $hub->method('publish')->willReturn('id');

        $this->runHandler($em, $club->getId(), $scheduleId, new MockHttpClient(new MockResponse($engineResult, ['http_code' => 200])), $hub);

        $this->scopeGucToClub($club->getId());
        $em->clear();

        $reloaded = $em->getRepository(Schedule::class)->find($scheduleId);
        self::assertInstanceOf(Schedule::class, $reloaded);
        self::assertSame(ScheduleStatus::FAILED, $reloaded->getStatus(), 'a genuine generation error must leave the schedule FAILED, never frozen');

        $reloadedSeason = $em->getRepository(Season::class)->find($seasonId);
        self::assertInstanceOf(Season::class, $reloadedSeason);
        self::assertNull(
            $em->getConnection()->fetchOne('SELECT chosen_schedule_id FROM schedule_plan WHERE season_id = :sid AND type = \'SEASON\'', ['sid' => $seasonId]) ?: null,
            'a failed run must NOT be pointed at by the season plan',
        );

        $types = array_map(
            static fn (ScheduleDiagnostic $diagnostic): string => $diagnostic->getType(),
            $em->getRepository(ScheduleDiagnostic::class)->findBy(['scheduleId' => $scheduleId]),
        );
        self::assertContains('internal_error', $types, 'a failure diagnostic must be recorded');
        self::assertSame(1, $em->getRepository(SolverMetric::class)->count(['scheduleId' => $scheduleId]));
    }

    /**
     * P4-340 (axe pipeline de génération) — un refus de CONTRAT du moteur (HTTP 422 Pydantic, un
     * champ du payload hors contrat) laisse un échec terminal LISIBLE, jamais l'opaque « Schedule
     * generation failed. » ni l'exception brute. Le diagnostic est de type `engine_rejected`, NOMME
     * le(s) champ(s) en cause (le `loc` Pydantic, débarrassé de `body`) et NE FAIT FUIR AUCUNE
     * cuisine interne : ni la valeur d'input refusée, ni le message anglais de Pydantic, ni l'URL
     * du moteur. Le texte final reste ajustable — on fige seulement le champ, les fuites interdites,
     * et l'absence de « relancez » (un refus de contrat ne se corrige pas en réessayant — c'est
     * aussi pourquoi `engine_rejected` est exclu de SERVICE_FAILURE_TYPES, cf.
     * {@see EngineFailureTypeMirrorTest}).
     *
     * Le 422 est simulé au niveau HTTP (MockResponse status 422) pour prouver la DÉTECTION dans
     * `EngineClient::solve()` — et non un `status:"failed"` renvoyé dans le corps.
     */
    public function testEngineContractRefusalProducesALeakFreeFrenchDiagnostic(): void
    {
        [$em, $club, $schedule] = $this->seedScheduleReadyToGenerate('engine-422');
        $scheduleId = $schedule->getId();

        // Corps d'erreur Pydantic typique d'un `intensity:"OFF"` refusé par le contrat moteur.
        $pydanticError = json_encode([
            'detail' => [[
                'type' => 'literal_error',
                'loc' => ['body', 'implicitRules', 'maxConsecutiveDays', 'intensity'],
                'msg' => 'Input should be \'HARD\' or \'PREFERRED\'',
                'input' => 'OFF',
                'ctx' => ['expected' => '\'HARD\' or \'PREFERRED\''],
            ]],
        ], \JSON_THROW_ON_ERROR);

        $hub = $this->createMock(HubInterface::class);
        $hub->method('publish')->willReturn('id');

        $this->runHandler($em, $club->getId(), $scheduleId, new MockHttpClient(new MockResponse($pydanticError, ['http_code' => 422])), $hub);

        $this->scopeGucToClub($club->getId());
        $em->clear();

        $reloaded = $em->getRepository(Schedule::class)->find($scheduleId);
        self::assertInstanceOf(Schedule::class, $reloaded);
        self::assertSame(ScheduleStatus::FAILED, $reloaded->getStatus(), 'un refus de contrat moteur laisse un échec terminal, jamais un gel GENERATING');

        $rejected = null;
        foreach ($em->getRepository(ScheduleDiagnostic::class)->findBy(['scheduleId' => $scheduleId]) as $diagnostic) {
            if ('engine_rejected' === $diagnostic->getType()) {
                $rejected = $diagnostic;
            }
        }
        self::assertInstanceOf(ScheduleDiagnostic::class, $rejected, 'un 422 de contrat doit produire un diagnostic engine_rejected (ni engine_failed opaque, ni engine_error brut)');

        $message = $rejected->getMessage();
        self::assertStringContainsString('implicitRules.maxConsecutiveDays.intensity', $message, 'le diagnostic NOMME le champ en cause (loc Pydantic sans « body »)');
        self::assertStringNotContainsString('OFF', $message, 'la valeur d\'input refusée ne doit jamais fuir à l\'écran');
        self::assertStringNotContainsString('Input should be', $message, 'le message anglais de Pydantic ne doit pas fuir');
        self::assertStringNotContainsString('engine:8000', $message, 'l\'URL interne du moteur ne doit pas fuir');
        self::assertStringNotContainsString('http://engine', $message, 'l\'URL interne du moteur ne doit pas fuir');
        self::assertStringNotContainsStringIgnoringCase('relancez', $message, 'un refus de contrat ne se corrige pas en réessayant — pas de « relancez »');
    }

    /**
     * P4-358 (hygiène, point sensible : pipeline de génération) — une exception du moteur NON
     * traduite (ni timeout de transport, ni refus de contrat 422) tombe dans la branche générique
     * `engine_error`. PROMESSE : le message de CE diagnostic ne porte jamais l'URL/hôte interne du
     * solveur ni le message brut de l'exception — il est réécrit comme ses voisins `engine_timeout`
     * / `engine_rejected` (un libellé stable, la substance technique restant dans les logs serveur).
     * C'est ce message qui remonte dans `auto.generationFailure.firstError` d'un signalement
     * (P4-355), donc lisible par le support — d'où l'exigence d'hygiène à la SOURCE.
     *
     * Décor réaliste du leak : le moteur (ou un proxy devant lui) répond 200 avec un corps NON-JSON
     * (p. ex. une page d'erreur HTML). `EngineClient::solve()` appelle `toArray(false)`, qui lève
     * une `JsonException` dont Symfony APPOSE l'URL appelée — `… for "http://engine:8000/generate".`
     * — portant l'hôte/port interne. Cette exception n'est NI un `TransportExceptionInterface` (→
     * engine_timeout) NI un `EngineRequestRejectedException` (→ engine_rejected) : elle atteint bien
     * la branche générique.
     *
     * Falsifiable : tant que le handler recopie `$exception->getMessage()` brut, le diagnostic porte
     * `engine:8000` → ROUGE. Une fois le message réécrit (sans URL ni détail d'infra) → VERT.
     */
    public function testEngineErrorDiagnosticDoesNotLeakTheInternalEngineUrl(): void
    {
        [$em, $club, $schedule] = $this->seedScheduleReadyToGenerate('engine-error-leak');
        $scheduleId = $schedule->getId();

        // 200 + corps NON-JSON : toArray(false) lève une JsonException portant l'URL du moteur.
        $hub = $this->createMock(HubInterface::class);
        $hub->method('publish')->willReturn('id');

        $this->runHandler(
            $em,
            $club->getId(),
            $scheduleId,
            new MockHttpClient(new MockResponse('<html><body>502 Bad Gateway</body></html>', ['http_code' => 200])),
            $hub,
        );

        $this->scopeGucToClub($club->getId());
        $em->clear();

        $reloaded = $em->getRepository(Schedule::class)->find($scheduleId);
        self::assertInstanceOf(Schedule::class, $reloaded);
        self::assertSame(ScheduleStatus::FAILED, $reloaded->getStatus(), 'une exception moteur non traduite laisse un échec terminal');

        $engineError = null;
        foreach ($em->getRepository(ScheduleDiagnostic::class)->findBy(['scheduleId' => $scheduleId]) as $diagnostic) {
            if ('engine_error' === $diagnostic->getType()) {
                $engineError = $diagnostic;
            }
        }
        self::assertInstanceOf(ScheduleDiagnostic::class, $engineError, 'une exception moteur non traduite produit un diagnostic engine_error');

        $message = $engineError->getMessage();
        self::assertStringNotContainsString('engine:8000', $message, 'l\'hôte/port interne du moteur ne doit jamais fuir dans le diagnostic');
        self::assertStringNotContainsString('http://engine', $message, 'l\'URL interne du moteur ne doit jamais fuir dans le diagnostic');
        self::assertStringNotContainsString('for "http', $message, 'le message brut de l\'exception (qui porte l\'URL appelée) ne doit pas être recopié tel quel');
        self::assertNotSame('', trim($message), 'le diagnostic porte tout de même un libellé stable');
    }

    /**
     * Geste 2 (greffe de convergence) — le corps RÉELLEMENT envoyé au moteur est
     * reconstituable depuis la base : il vaut `Schedule::engineInput()` (snapshot + greffe)
     * rechargé. Ici en RÉGÉNÉRATION : une V1 COMPLETED du même plan porte un placement, greffé
     * en `previousAssignments` APRÈS le hash de snapshot. La greffe est persistée dans
     * `payload_graft`, jamais recalculée. Falsification : retirer `setPayloadGraft` dans le
     * handler → la greffe relue serait vide et la parité tomberait.
     */
    public function testEngineBodyEqualsPersistedEngineInputInRegeneration(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $uid = uniqid('', true);
        $club = new Club;
        $club->setName('Graft Club');
        $club->setSlug('graft-parity-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $em->persist($club);
        $em->flush();

        $this->scopeGucToClub($club->getId());
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $em->persist($season);
        $em->flush();

        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $planId = $provisioner->ensureSeasonPlanId($season->getId());

        // La version SOURCE (V1 COMPLETED du plan) et son placement : repli de
        // `resolvePreviousAssignmentSlots` sur la dernière COMPLETED → greffe non vide.
        $source = new Schedule;
        $source->setClubId($club->getId());
        $source->setSeasonId($season->getId());
        $source->setName('Source V1');
        $source->setStatus(ScheduleStatus::COMPLETED);
        $source->setSchedulePlanId($planId);
        $source->setVersionNumber(1);
        $em->persist($source);
        $em->flush();

        $placement = new ScheduleSlotTemplate;
        $placement->setClubId($club->getId());
        $placement->setSeasonId($season->getId());
        $placement->setScheduleId($source->getId());
        $placement->setTeamId('11111111-1111-4111-8111-111111111111');
        $placement->setVenueId('22222222-2222-4222-8222-222222222222');
        $placement->setDayOfWeek(2);
        $placement->setStartTime(new DateTimeImmutable('18:00'));
        $placement->setDurationMinutes(90);
        $placement->setLockLevel(LockLevel::NONE);
        $this->ensureReferencedStructureOf($placement, withPlanLines: true);
        $em->persist($placement);

        // La V2 à régénérer.
        $target = new Schedule;
        $target->setClubId($club->getId());
        $target->setSeasonId($season->getId());
        $target->setName('Cible V2');
        $target->setStatus(ScheduleStatus::PENDING);
        $target->setSchedulePlanId($planId);
        $target->setVersionNumber(2);
        $target->setQueuedAt(new DateTimeImmutable('2026-08-13 09:00:00'));
        $em->persist($target);
        $em->flush();
        $targetId = $target->getId();
        $em->clear();
        $this->clearGuc();

        $body = $this->runHandlerCapturingBody($em, $club->getId(), $targetId);

        self::assertArrayHasKey('previousAssignments', $body, 'la régénération greffe le placement précédent');

        $this->scopeGucToClub($club->getId());
        $em->clear();
        $reloaded = $em->getRepository(Schedule::class)->find($targetId);
        self::assertInstanceOf(Schedule::class, $reloaded);
        self::assertSame(ScheduleStatus::COMPLETED, $reloaded->getStatus());
        $graft = $reloaded->getPayloadGraft();
        self::assertIsArray($graft, 'la greffe est persistée (non-null quand la source existe)');
        self::assertArrayHasKey('previousAssignments', $graft, 'la greffe persistée porte previousAssignments, PAS le snapshot');
        self::assertArrayNotHasKey('previousAssignments', $reloaded->getSnapshotData(), 'la greffe n\'entre jamais dans le snapshot gelé');
        self::assertEquals($body, $reloaded->engineInput(), 'le corps moteur == engineInput() (snapshot + greffe) rechargé');
    }

    /**
     * Lot 5, PR 2 (ligne 6 du plan, axe *generation pipeline*) — écrire la copie du froid d'une version est BLOQUANT :
     * si elle ne s'écrit pas, la génération échoue, sans crédit, au message générique, et la version ne garde ni statut
     * « terminée » ni copie. Avant le lot, l'écriture de la photo était avalée (`GenerateScheduleHandler.php:388-396`).
     *
     * La panne est une vraie erreur de PostgreSQL : un déclencheur posé par le propriétaire sur `schedule_state` refuse
     * toute écriture d'une copie pour un club dont le slug commence par {@see self::COPY_FAILS_SLUG} (ce club seul ;
     * retiré en fin de classe). Une écriture en « insérer ou mettre à jour » est refusée de même.
     */
    public function testAGenerationWhoseCopyCannotBeWrittenFailsWithoutCredit(): void
    {
        self::ownerConnection()->executeStatement(
            'CREATE OR REPLACE FUNCTION test_copy_fails() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN'
            . ' IF EXISTS (SELECT 1 FROM club WHERE id = NEW.club_id AND slug LIKE \'' . self::COPY_FAILS_SLUG . '%\') THEN'
            . ' RAISE EXCEPTION \'copie impossible (simulée)\'; END IF; RETURN NEW; END $$;'
            . ' DROP TRIGGER IF EXISTS test_copy_fails ON schedule_state;'
            . ' CREATE TRIGGER test_copy_fails BEFORE INSERT OR UPDATE ON schedule_state FOR EACH ROW EXECUTE FUNCTION test_copy_fails();',
        );
        try {
            $this->assertACopyFailureFailsTheGenerationWithoutCredit();
        } finally {
            self::dropTheTrigger();
        }
    }

    private function assertACopyFailureFailsTheGenerationWithoutCredit(): void
    {
        [$em, $club, $schedule] = $this->seedScheduleReadyToGenerate(self::COPY_FAILS_SLUG);
        $scheduleId = $schedule->getId();
        $hub = $this->createMock(HubInterface::class);
        $hub->method('publish')->willReturn('id');
        $completed = json_encode(['status' => 'completed', 'score' => 0, 'slots' => [], 'diagnostics' => []], \JSON_THROW_ON_ERROR);

        $this->runHandler($em, $club->getId(), $scheduleId, new MockHttpClient(new MockResponse($completed, ['http_code' => 200])), $hub);

        $this->scopeGucToClub($club->getId());
        $em->clear();
        $reloaded = $em->getRepository(Schedule::class)->find($scheduleId);
        self::assertInstanceOf(Schedule::class, $reloaded);
        self::assertSame(ScheduleStatus::FAILED, $reloaded->getStatus(), 'sans sa copie, une version n\'est jamais « terminée »');
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT output_credits_used FROM club WHERE id = ?', [$club->getId()]), 'aucun crédit pris');
        self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM schedule_state WHERE schedule_id = ?', [$scheduleId]), 'aucune copie ne reste');
        $types = array_map(
            static fn (ScheduleDiagnostic $diagnostic): string => $diagnostic->getType(),
            $em->getRepository(ScheduleDiagnostic::class)->findBy(['scheduleId' => $scheduleId]),
        );
        self::assertContains('internal_error', $types, 'l\'échec porte le diagnostic générique');
        foreach ($em->getRepository(ScheduleDiagnostic::class)->findBy(['scheduleId' => $scheduleId]) as $diagnostic) {
            self::assertStringNotContainsString('simulée', $diagnostic->getMessage(), 'le détail SQL ne fuit jamais dans le diagnostic');
        }
    }

    /** @return array<string, mixed> le corps RÉELLEMENT envoyé au moteur (décodé) */
    private function runHandlerCapturingBody(EntityManagerInterface $em, string $clubId, string $scheduleId): array
    {
        $container = self::getContainer();
        $hub = $this->createMock(HubInterface::class);
        $hub->method('publish')->willReturn('id');

        $engineResult = json_encode(['status' => 'completed', 'score' => 0, 'slots' => [], 'diagnostics' => []], \JSON_THROW_ON_ERROR);

        $sent = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($engineResult, &$sent): MockResponse {
            $sent = json_decode((string) ($options['body'] ?? '{}'), true, 512, \JSON_THROW_ON_ERROR);

            return new MockResponse($engineResult, ['http_code' => 200]);
        });

        $handler = new GenerateScheduleHandler(
            $em,
            $container->get(ScheduleConstraintBuilder::class),
            $container->get(ScheduleResultImporter::class),
            new EngineClient($client, new RequestIdContext),
            new ScheduleProgressPublisher($hub),
            new ScheduleDiagnosticsRecorder($em, $container->get(DiagnosticMessageBuilder::class)),
            new SolverMetricsMapper,
            $container->get(ClubGenerationLock::class),
            $container->get(TenantConnectionContext::class),
            $container->get(SchedulePlanProvisioner::class),
            $container->get(OutputCreditLedger::class),
            $container->get(PlanStates::class),
            null,
            null,
            $container->get(SolverMetricsRecorder::class),
        );

        $handler(new GenerateScheduleMessage(scheduleId: $scheduleId, clubId: $clubId));

        return $sent;
    }

    /**
     * @return array{0: EntityManagerInterface, 1: Club, 2: Schedule, 3: Season}
     */
    private function seedScheduleReadyToGenerate(string $slugPrefix): array
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $uid = uniqid('', true);
        $club = new Club;
        $club->setName('BCK01 Club');
        $club->setSlug($slugPrefix . '-' . $uid);
        $club->setTimezone('Europe/Paris');
        $club->setLocale('fr');
        $club->setOnboardingCompleted(true);
        $em->persist($club);
        $em->flush();

        $this->scopeGucToClub($club->getId());
        $season = new Season;
        $season->setClubId($club->getId());
        $season->setName('2025-2026');
        $season->setStartDate(new DateTimeImmutable('2025-09-01'));
        $season->setEndDate(new DateTimeImmutable('2026-06-30'));
        $season->setStatus(SeasonStatus::ACTIVE);
        $em->persist($season);
        $em->flush();

        $schedule = new Schedule;
        $schedule->setClubId($club->getId());
        $schedule->setSeasonId($season->getId());
        $schedule->setName('BCK01 schedule');
        $schedule->setStatus(ScheduleStatus::PENDING);
        // P5-10 — le dispatch (contrôleur) pose queuedAt ; on le simule ici pour prouver
        // qu'il est recopié sur la métrique. solveStartedAt, lui, est posé PAR le handler.
        $schedule->setQueuedAt(new DateTimeImmutable('2026-08-13 09:00:00'));
        // Prod links every version at creation (POST → linkSchedule) ; sans plan, le site
        // « socle ? » du handler lèverait dès le build (periodEntryIdOf) et transformerait ce
        // COMPLETED en FAILED. C4 : linkSchedule numérote — la version porte d'abord son plan.
        // Lot D : schedule_plan_id est NOT NULL — le plan est posé AVANT le persist/flush.
        $provisioner = self::getContainer()->get(SchedulePlanProvisioner::class);
        $schedule->setSchedulePlanId($provisioner->ensureSeasonPlanId($season->getId()));
        $em->persist($schedule);
        $em->flush();
        $provisioner->linkSchedule($schedule);
        $em->flush();
        $em->clear();

        // Worker context: no GUC when the handler starts.
        $this->clearGuc();

        return [$em, $club, $schedule, $season];
    }

    private function runHandler(
        EntityManagerInterface $em,
        string $clubId,
        string $scheduleId,
        MockHttpClient $httpClient,
        HubInterface $hub,
    ): void {
        $container = self::getContainer();
        $handler = new GenerateScheduleHandler(
            $em,
            $container->get(ScheduleConstraintBuilder::class),
            $container->get(ScheduleResultImporter::class),
            new EngineClient($httpClient, new RequestIdContext),
            new ScheduleProgressPublisher($hub),
            new ScheduleDiagnosticsRecorder($em, $container->get(DiagnosticMessageBuilder::class)),
            new SolverMetricsMapper,
            $container->get(ClubGenerationLock::class),
            $container->get(TenantConnectionContext::class),
            $container->get(SchedulePlanProvisioner::class),
            $container->get(OutputCreditLedger::class),
            $container->get(PlanStates::class),
            null,
            null,
            $container->get(SolverMetricsRecorder::class),
        );

        $handler(new GenerateScheduleMessage(scheduleId: $scheduleId, clubId: $clubId));
    }
}
