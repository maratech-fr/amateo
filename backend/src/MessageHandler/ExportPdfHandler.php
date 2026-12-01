<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Schedule;
use App\Mercure\ClubTopicUpdate;
use App\Mercure\MercureTopic;
use App\Message\ExportPdfMessage;
use App\Service\PdfGenerator;
use App\Service\TenantConnectionContext;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Throwable;

#[AsMessageHandler]
final readonly class ExportPdfHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PdfGenerator $pdfGenerator,
        private HubInterface $hub,
        private TenantConnectionContext $tenantConnectionContext,
        private LoggerInterface $logger,
    ) {}

    public function __invoke(ExportPdfMessage $message): void
    {
        $clubId = $message->getClubId();
        if (null === $clubId) {
            // Legacy payload queued before clubId existed: without it the
            // schedule is invisible under RLS. Notify failure on a best-effort
            // basis is impossible (no topic without clubId) — drop explicitly.
            return;
        }

        // RLS: no HTTP request in the worker → no GUC set by the listener. Scope
        // the connection to the message's club before any query, clear after.
        $this->tenantConnectionContext->setClubId($clubId);

        try {
            $this->export($message, $clubId);
        } finally {
            $this->tenantConnectionContext->clear();
        }
    }

    private function export(ExportPdfMessage $message, string $clubId): void
    {
        $schedule = $this->findSchedule($message->getScheduleId());
        if (!$schedule instanceof Schedule) {
            // Under RLS an invisible schedule (deleted, or claimed by another
            // club) must not leave the frontend spinning on pdfExportStatus —
            // publish a failure on the requesting club's topic.
            $this->hub->publish(ClubTopicUpdate::private(
                MercureTopic::for($clubId, $message->getScheduleId()),
                json_encode(['pdfExportStatus' => 'failed', 'pdfExportUrl' => null], \JSON_THROW_ON_ERROR),
            ));

            return;
        }

        $schedule->setPdfExportStatus('generating');
        $this->entityManager->flush();

        try {
            $result = $this->renderRetryingOnce($schedule, $message, $clubId);
            $schedule->setPdfExportStatus('completed');
            $schedule->setPdfExportUrl($result['pdf']);
        } catch (Throwable $e) {
            // Without this line a failed export leaves no trace: which timeout
            // fired (HTTP to pdf-worker, browser launch, page load) is in $e.
            // `error` carries the message as a string: console output folds the object.
            $this->logger->error('PDF export failed', [
                'scheduleId' => $schedule->getId(),
                'clubId' => $clubId,
                'error' => $e->getMessage(),
                'exception' => $e,
            ]);
            $schedule->setPdfExportStatus('failed');
            $schedule->setPdfExportUrl(null);
        }

        $this->entityManager->flush();
        $this->publishProgress($schedule);
    }

    /**
     * A render that fails because the exchange with pdf-worker failed (unreachable, 30 s idle
     * timeout) is retried once. Any other failure is deterministic: a second identical render
     * would change nothing, so it is rethrown at once.
     *
     * @return array{pdf: string}
     */
    private function renderRetryingOnce(Schedule $schedule, ExportPdfMessage $message, string $clubId): array
    {
        try {
            return $this->render($schedule, $message);
        } catch (Throwable $e) {
            if (!$this->isHttpClientFailure($e)) {
                throw $e;
            }
            $this->logger->warning('PDF export attempt failed, retrying once', [
                'scheduleId' => $schedule->getId(),
                'clubId' => $clubId,
                'error' => $e->getMessage(),
                'attempt' => 1,
            ]);
        }

        return $this->render($schedule, $message);
    }

    /** @return array{pdf: string} */
    private function render(Schedule $schedule, ExportPdfMessage $message): array
    {
        return $this->pdfGenerator->generate($schedule, $message->getVenueId(), $message->getShowCoaches(), $message->getShowOccupancies());
    }

    /** True when an HTTP client exception (pdf-worker unreachable, idle timeout) is in the cause chain. */
    private function isHttpClientFailure(Throwable $e): bool
    {
        for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof HttpClientExceptionInterface) {
                return true;
            }
        }

        return false;
    }

    private function findSchedule(string $scheduleId): ?Schedule
    {
        $schedule = $this->entityManager->getRepository(Schedule::class)->find($scheduleId);

        return $schedule instanceof Schedule ? $schedule : null;
    }

    private function publishProgress(Schedule $schedule): void
    {
        $topic = MercureTopic::for($schedule->getClubId(), $schedule->getId());
        if (MercureTopic::isEmpty($topic)) {
            throw new LogicException('Schedule Mercure topic cannot be empty.');
        }

        $this->hub->publish(ClubTopicUpdate::private($topic, json_encode([
            'pdfExportStatus' => $schedule->getPdfExportStatus(),
            'pdfExportUrl' => $schedule->getPdfExportUrl(),
        ], \JSON_THROW_ON_ERROR)));
    }
}
