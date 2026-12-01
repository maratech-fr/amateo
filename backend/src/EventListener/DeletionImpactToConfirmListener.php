<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Exception\DeletionImpactToConfirmException;
use App\Exception\UncheckImpactToConfirmException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Lot 6, PR 2 (et PR 8d, le décochage d'une équipe) — rend le 409 STRUCTURÉ d'une suppression forte non confirmée : `{code: 'impact_to_confirm', error,
 * impact}`, l'annonce à jour (jeton compris) que la fenêtre relit. Un State Processor ne peut pas émettre un corps
 * sur-mesure (patron {@see ClosureWriteConflictListener}).
 *
 * Priority 256 : AVANT Sentry et l'ExceptionListener d'API Platform — un résultat métier attendu, pas une erreur.
 */
final class DeletionImpactToConfirmListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', 256]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $impact = match (true) {
            $exception instanceof DeletionImpactToConfirmException => $exception->impact->toArray(),
            $exception instanceof UncheckImpactToConfirmException => $exception->impact,
            default => null,
        };
        if (null === $impact) {
            return;
        }

        $event->setResponse(new JsonResponse([
            'code' => 'impact_to_confirm',
            'error' => $exception->getMessage(),
            'impact' => $impact,
        ], Response::HTTP_CONFLICT));
        $event->stopPropagation();
    }
}
