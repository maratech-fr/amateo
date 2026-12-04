<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Schedule;
use App\Mercure\ClubTopicUpdate;
use App\Mercure\MercureTopic;
use App\Message\ExportPdfMessage;
use App\Service\OutputCreditLedger;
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
        private OutputCreditLedger $creditLedger,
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

        // Redélivrance d'une demande déjà livrée (worker tué ou exception entre le commit et
        // l'acquittement) : ni rendu ni crédit, l'écran reçoit le fichier livré. Le statut seul ne
        // le dit pas — une NOUVELLE demande trouve elle aussi le planning « prêt ».
        $requestId = $message->getRequestId();
        if (null !== $requestId && $requestId === $schedule->getPdfExportRequestId()) {
            $this->publishProgress($schedule);

            return;
        }

        $schedule->setPdfExportStatus('generating');
        $this->entityManager->flush();

        try {
            $rendered = $this->renderRetryingOnce($schedule, $message, $clubId);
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
            $this->entityManager->flush();
            $this->publishProgress($schedule);

            return;
        }

        $this->deliver($schedule, $clubId, $rendered, $requestId);
        $this->entityManager->flush();
        $this->publishProgress($schedule);
    }

    /**
     * A render that fails because the exchange with pdf-worker failed (unreachable, 30 s idle
     * timeout) is retried once. Any other failure is deterministic: a second identical render
     * would change nothing, so it is rethrown at once.
     *
     * @return array{pending: string, filename: string, url: string}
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

    /** @return array{pending: string, filename: string, url: string} */
    private function render(Schedule $schedule, ExportPdfMessage $message): array
    {
        return $this->pdfGenerator->renderPending($schedule, $message->getVenueId(), $message->getShowCoaches(), $message->getShowOccupancies());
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

    /**
     * Livre le rendu : crédit STRICT (jamais au-delà du pool), renommage vers le nom final, statut
     * « prêt » et URL, dans UNE transaction — le fichier final n'est remplacé qu'après un crédit
     * pris. Pool vidé entre la demande et la livraison : le rendu temporaire est jeté, le fichier
     * final et l'URL déjà livrés restent ; le statut revient à « prêt » s'il existe une URL livrée,
     * à « échec » sinon. Sûr tant qu'un seul consommateur traite la file (lecture de l'URL sans
     * verrou, un seul rendu d'un même nom final à la fois). L'identifiant de la demande est posé
     * avec l'URL : c'est lui que la garde de redélivrance relit.
     *
     * @param array{pending: string, filename: string, url: string} $rendered
     */
    private function deliver(Schedule $schedule, string $clubId, array $rendered, ?string $requestId): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            if (!$this->creditLedger->settle($clubId, $schedule->getSeasonId(), true)) {
                $connection->rollBack();
                $this->pdfGenerator->discard($rendered['pending']);
                $schedule->setPdfExportStatus(null !== $schedule->getPdfExportUrl() ? 'completed' : 'failed');

                return;
            }

            $this->pdfGenerator->deliver($rendered['pending'], $rendered['filename']);
            $schedule->setPdfExportStatus('completed');
            $schedule->setPdfExportUrl($rendered['url']);
            $schedule->setPdfExportRequestId($requestId);
            $this->entityManager->flush();
            $connection->commit();
        } catch (Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->pdfGenerator->discard($rendered['pending']);
            if (!$this->entityManager->isOpen()) {
                throw $exception;
            }
            $schedule->setPdfExportStatus('failed');
            $schedule->setPdfExportUrl(null);
        }
    }

    private function findSchedule(string $scheduleId): ?Schedule
    {
        $schedule = $this->entityManager->getRepository(Schedule::class)->find($scheduleId);

        return $schedule instanceof Schedule ? $schedule : null;
    }

    /**
     * Publication de fin, APRÈS le commit : best-effort. Une panne Mercure qui sortirait du
     * handler ferait rejouer le message par Messenger (nouveau rendu, nouveau crédit) ; le statut
     * en base fait foi, l'écran converge au sondage.
     */
    private function publishProgress(Schedule $schedule): void
    {
        $topic = MercureTopic::for($schedule->getClubId(), $schedule->getId());
        if (MercureTopic::isEmpty($topic)) {
            throw new LogicException('Schedule Mercure topic cannot be empty.');
        }

        try {
            $this->hub->publish(ClubTopicUpdate::private($topic, json_encode([
                'pdfExportStatus' => $schedule->getPdfExportStatus(),
                'pdfExportUrl' => $schedule->getPdfExportUrl(),
            ], \JSON_THROW_ON_ERROR)));
        } catch (Throwable $exception) {
            $this->logger->warning('Mercure PDF export publish failed (best-effort)', [
                'scheduleId' => $schedule->getId(),
                'exception' => $exception,
            ]);
        }
    }
}
