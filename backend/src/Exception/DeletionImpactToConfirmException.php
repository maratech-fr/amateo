<?php

declare(strict_types=1);

namespace App\Exception;

use App\Deletion\DeletionImpact;
use RuntimeException;

/**
 * Lot 6, PR 2 — une suppression forte demandée sans le jeton de l'annonce, ou avec un jeton périmé : rien n'est écrit,
 * la réponse 409 `impact_to_confirm` rend l'annonce à jour, à relire avant de confirmer (rendue par
 * `DeletionImpactToConfirmListener`).
 */
final class DeletionImpactToConfirmException extends RuntimeException
{
    public function __construct(public readonly DeletionImpact $impact)
    {
        parent::__construct('Ce que cette suppression emporte a changé : relisez la liste avant de confirmer.');
    }
}
