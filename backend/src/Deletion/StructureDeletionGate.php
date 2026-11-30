<?php

declare(strict_types=1);

namespace App\Deletion;

use App\Exception\DeletionImpactToConfirmException;
use App\Exception\ScheduleGenerationInProgressException;
use App\Service\ClubGenerationLock;
use App\Service\MatchPlacementLock;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Lot 6, PR 2 (la suppression forte) — les deux portes de la suppression d'une équipe, d'un gymnase ou d'un coach, pour
 * les trois processeurs :
 *
 *  - {@see self::underClubLocks} : forte ou non, la suppression prend le verrou de génération PUIS celui de placement
 *    du club, les tient pendant la cascade et jusqu'après l'écriture, et les rend après, succès comme échec — jamais
 *    celui d'un autre (patron `Structure/PersonEraser::erase`). Un verrou déjà tenu : 409 `generation_in_progress`,
 *    rien n'est écrit ;
 *  - {@see self::assertConfirmed} : une suppression forte ne passe qu'avec le jeton de l'annonce (`?confirm=`) ; sans
 *    lui, ou périmé, 409 `impact_to_confirm` avec l'annonce à jour, rien n'est écrit.
 */
final readonly class StructureDeletionGate
{
    /** Assez pour une cascade ; un processus mort ne bloque pas le club au-delà. */
    private const int LOCK_TTL_SECONDS = 600;

    private const string BUSY = 'Une génération ou un placement de matchs est en cours : réessayez dans quelques minutes.';

    public function __construct(
        private ClubGenerationLock $generationLock,
        private MatchPlacementLock $placementLock,
        private RequestStack $requestStack,
    ) {}

    /**
     * @param callable(): void $deletion la suppression entière : cascade, retrait, écriture
     *
     * @throws ScheduleGenerationInProgressException une génération ou un placement tient un verrou du club
     */
    public function underClubLocks(?string $clubId, callable $deletion): void
    {
        if (null === $clubId) {
            // Hors contexte de club, la suppression échoue plus loin (introuvable) : aucun verrou à prendre.
            $deletion();

            return;
        }

        $generationToken = $this->generationLock->acquire($clubId, self::LOCK_TTL_SECONDS);
        if (null === $generationToken) {
            throw new ScheduleGenerationInProgressException(self::BUSY);
        }

        $placementToken = null;

        try {
            $placementToken = $this->placementLock->acquire($clubId, self::LOCK_TTL_SECONDS);
            if (null === $placementToken) {
                throw new ScheduleGenerationInProgressException(self::BUSY);
            }

            $deletion();
        } finally {
            if (null !== $placementToken) {
                $this->placementLock->release($clubId, $placementToken);
            }
            $this->generationLock->release($clubId, $generationToken);
        }
    }

    /** @throws DeletionImpactToConfirmException la suppression est forte et le jeton de son annonce manque ou a changé */
    public function assertConfirmed(DeletionImpact $impact): void
    {
        if (!$impact->strong) {
            return;
        }

        $confirm = $this->requestStack->getCurrentRequest()?->query->get('confirm');
        if (!\is_string($confirm) || !hash_equals($impact->confirmToken, $confirm)) {
            throw new DeletionImpactToConfirmException($impact);
        }
    }
}
