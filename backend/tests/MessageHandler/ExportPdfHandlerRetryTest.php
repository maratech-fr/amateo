<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Club;
use App\Entity\Schedule;
use App\Entity\Season;
use App\Enum\ScheduleStatus;
use App\Enum\SeasonStatus;
use App\Message\ExportPdfMessage;
use App\MessageHandler\ExportPdfHandler;
use App\Service\OutputCreditLedger;
use App\Service\PdfGenerator;
use App\Service\TenantConnectionContext;
use App\Tests\ChoosesPlanVersionTrait;
use App\Tests\Double\RecordingLogger;
use App\Tests\TenantGucTrait;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LogLevel;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Throwable;

/**
 * Promesse : quand le rendu du PDF rate une première fois parce que l'échange avec le worker a
 * échoué (injoignable, délai d'inactivité de 30 s), l'export aboutit quand même ; il n'est déclaré
 * en échec que si le second essai rate aussi — et chaque échec se lit en clair dans le journal.
 *
 * Règle de réessai : seul un échec dont la chaîne de causes porte une exception du client HTTP
 * (`Symfony\Contracts\HttpClient\Exception\ExceptionInterface`, que `PdfGenerator` enveloppe en
 * « PDF worker unreachable: … ») est réessayé, une fois. Une erreur sans cause HTTP (données du
 * planning, HTML, erreur rendue par le worker) n'est pas réessayée : un second rendu identique
 * ne changerait rien.
 *
 * Niveau : intégration du handler avec un générateur double. Un rendu qui rate UNE fois n'est pas
 * provocable par l'API réelle ; la zone reste prouvée de bout en bout par
 * `backend/features/l-export-du-planning.feature`. Construction du handler : patron de
 * `ExportPdfHandlerRlsTest`.
 */
#[Group('integration')]
final class ExportPdfHandlerRetryTest extends KernelTestCase
{
    use ChoosesPlanVersionTrait;
    use TenantGucTrait;

    private const string CLUB_NAME = 'Club Réessai Export';
    private const string SCHEDULE_NAME = 'Planning réessai export';
    private const string TIMEOUT_MESSAGE = 'PDF worker unreachable: Idle timeout reached for "http://pdf-worker:3000/generate".';

    /** @var list<array<string, mixed>> */
    private array $published = [];

    public function testATransientRenderFailureIsRetriedOnceAndTheExportCompletes(): void
    {
        [$clubId, $scheduleId] = $this->seedSchedule();
        $logger = new RecordingLogger;
        $calls = 0;
        $generator = $this->generatorAnswering([$this->transientFailure(), ['pending' => 'retry-tmp.pdf', 'filename' => 'retry.pdf', 'url' => '/exports/retry.pdf']], $calls);

        $this->handler($generator, $logger)(new ExportPdfMessage(scheduleId: $scheduleId, clubId: $clubId));

        self::assertSame(2, $calls, 'un rendu raté sur un échec du worker est réessayé une fois');
        $reloaded = $this->reload($clubId, $scheduleId);
        self::assertSame('completed', $reloaded->getPdfExportStatus());
        self::assertSame('/exports/retry.pdf', $reloaded->getPdfExportUrl());
        self::assertSame(
            [['pdfExportStatus' => 'completed', 'pdfExportUrl' => '/exports/retry.pdf']],
            $this->published,
            'une seule publication Mercure, celle du succès : aucun échec intermédiaire annoncé',
        );

        $warnings = $this->recordsAt($logger, LogLevel::WARNING);
        self::assertCount(1, $warnings, 'le premier échec est journalisé en avertissement, pas caché');
        self::assertSame(self::TIMEOUT_MESSAGE, $warnings[0]['context']['error'] ?? null, 'le message de l\'exception figure en clair (chaîne) dans le contexte');
        self::assertSame([], $this->recordsAt($logger, LogLevel::ERROR), 'un export abouti ne journalise aucune erreur');
        $this->assertNoPersonalData($logger, $clubId, $scheduleId);
    }

    public function testTwoTransientFailuresMarkTheExportFailedAfterExactlyTwoAttempts(): void
    {
        [$clubId, $scheduleId] = $this->seedSchedule();
        $logger = new RecordingLogger;
        $calls = 0;
        $generator = $this->generatorAnswering([$this->transientFailure(), $this->transientFailure(), ['pending' => 'never-tmp.pdf', 'filename' => 'never.pdf', 'url' => '/exports/never.pdf']], $calls);

        $this->handler($generator, $logger)(new ExportPdfMessage(scheduleId: $scheduleId, clubId: $clubId));

        self::assertSame(2, $calls, 'deux essais exactement, jamais un troisième');
        $reloaded = $this->reload($clubId, $scheduleId);
        self::assertSame('failed', $reloaded->getPdfExportStatus());
        self::assertNull($reloaded->getPdfExportUrl());
        self::assertSame([['pdfExportStatus' => 'failed', 'pdfExportUrl' => null]], $this->published);

        $errors = $this->recordsAt($logger, LogLevel::ERROR);
        self::assertCount(1, $errors);
        self::assertSame('PDF export failed', $errors[0]['message']);
        self::assertSame(self::TIMEOUT_MESSAGE, $errors[0]['context']['error'] ?? null, 'le message de l\'exception figure en clair (chaîne) : la sortie console replie l\'objet');
        self::assertInstanceOf(Throwable::class, $errors[0]['context']['exception'] ?? null, 'l\'objet exception reste joint (trace)');
        self::assertCount(1, $this->recordsAt($logger, LogLevel::WARNING), 'le premier des deux échecs est journalisé lui aussi');
        $this->assertNoPersonalData($logger, $clubId, $scheduleId);
    }

    public function testARenderThatSucceedsFirstTimeIsCalledOnceAndLogsNoWarning(): void
    {
        [$clubId, $scheduleId] = $this->seedSchedule();
        $logger = new RecordingLogger;
        $calls = 0;
        $generator = $this->generatorAnswering([['pending' => 'first-tmp.pdf', 'filename' => 'first.pdf', 'url' => '/exports/first.pdf']], $calls);

        $this->handler($generator, $logger)(new ExportPdfMessage(scheduleId: $scheduleId, clubId: $clubId));

        self::assertSame(1, $calls);
        self::assertSame('completed', $this->reload($clubId, $scheduleId)->getPdfExportStatus());
        self::assertSame([], $this->recordsAt($logger, LogLevel::WARNING));
        self::assertSame([], $this->recordsAt($logger, LogLevel::ERROR));
    }

    /**
     * Une erreur sans cause HTTP (ici telle que la rend le worker, ou une donnée de planning
     * illisible) est déterministe : un second rendu coûterait autant sans rien changer.
     */
    public function testAFailureWithoutHttpCauseIsNotRetried(): void
    {
        [$clubId, $scheduleId] = $this->seedSchedule();
        $logger = new RecordingLogger;
        $calls = 0;
        $generator = $this->generatorAnswering([new RuntimeException('Worker generation failed.'), ['pending' => 'never-tmp.pdf', 'filename' => 'never.pdf', 'url' => '/exports/never.pdf']], $calls);

        $this->handler($generator, $logger)(new ExportPdfMessage(scheduleId: $scheduleId, clubId: $clubId));

        self::assertSame(1, $calls, 'une erreur déterministe n\'est pas réessayée');
        self::assertSame('failed', $this->reload($clubId, $scheduleId)->getPdfExportStatus());
        $errors = $this->recordsAt($logger, LogLevel::ERROR);
        self::assertCount(1, $errors);
        self::assertSame('Worker generation failed.', $errors[0]['context']['error'] ?? null);
    }

    private function transientFailure(): RuntimeException
    {
        // Ce que `PdfGenerator::renderPending` lève quand le client HTTP abandonne (délai d'inactivité).
        return new RuntimeException(self::TIMEOUT_MESSAGE, 0, new TransportException('Idle timeout reached for "http://pdf-worker:3000/generate".'));
    }

    /**
     * Générateur double qui rejoue `$answers` dans l'ordre : une exception est levée, un tableau
     * est rendu. `$calls` compte les appels.
     *
     * @param list<Throwable|array{pending: string, filename: string, url: string}> $answers
     */
    private function generatorAnswering(array $answers, int &$calls): PdfGenerator
    {
        $generator = $this->createMock(PdfGenerator::class);
        $generator->method('renderPending')->willReturnCallback(static function () use (&$answers, &$calls): array {
            ++$calls;
            $answer = array_shift($answers);
            if ($answer instanceof Throwable) {
                throw $answer;
            }
            if (null === $answer) {
                self::fail('générateur appelé plus de fois que prévu');
            }

            return $answer;
        });

        return $generator;
    }

    private function handler(PdfGenerator $generator, RecordingLogger $logger): ExportPdfHandler
    {
        $this->published = [];
        $hub = $this->createMock(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $data = json_decode($update->getData(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            $this->published[] = $data;

            return 'id';
        });
        $container = self::getContainer();

        return new ExportPdfHandler(
            $container->get(EntityManagerInterface::class),
            $generator,
            $hub,
            $container->get(TenantConnectionContext::class),
            $container->get(OutputCreditLedger::class),
            $logger,
        );
    }

    /** @return array{0: string, 1: string} [clubId, scheduleId] */
    private function seedSchedule(): array
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $club = new Club;
        $club->setName(self::CLUB_NAME);
        $club->setSlug('retry-export-' . uniqid('', true));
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
        $schedule->setName(self::SCHEDULE_NAME);
        $schedule->setStatus(ScheduleStatus::COMPLETED);
        $this->linkSeededSchedule($schedule);
        $em->flush();
        $ids = [$club->getId(), $schedule->getId()];
        $em->clear();
        $this->clearGuc();

        return $ids;
    }

    private function reload(string $clubId, string $scheduleId): Schedule
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->scopeGucToClub($clubId);
        $em->clear();
        $schedule = $em->getRepository(Schedule::class)->find($scheduleId);
        self::assertInstanceOf(Schedule::class, $schedule);

        return $schedule;
    }

    /** @return list<array{level: mixed, message: string, context: array<string, mixed>}> */
    private function recordsAt(RecordingLogger $logger, string $level): array
    {
        return array_values(array_filter($logger->records, static fn (array $r): bool => $level === $r['level']));
    }

    /**
     * Les journaux ne portent que des identifiants techniques et la cause : ni nom de club, ni nom
     * de planning, ni aucune autre donnée saisie par le club.
     */
    private function assertNoPersonalData(RecordingLogger $logger, string $clubId, string $scheduleId): void
    {
        $allowedKeys = ['scheduleId', 'clubId', 'exception', 'error', 'attempt'];
        foreach ($logger->records as $record) {
            self::assertSame([], array_diff(array_keys($record['context']), $allowedKeys), 'clés de contexte hors liste : ' . implode(', ', array_keys($record['context'])));
            self::assertSame($scheduleId, $record['context']['scheduleId'] ?? null);
            self::assertSame($clubId, $record['context']['clubId'] ?? null);
            foreach ([$record['message'], ...array_filter($record['context'], is_scalar(...))] as $text) {
                self::assertStringNotContainsString(self::CLUB_NAME, (string) $text);
                self::assertStringNotContainsString(self::SCHEDULE_NAME, (string) $text);
            }
        }
    }
}
