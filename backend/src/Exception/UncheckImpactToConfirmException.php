<?php

declare(strict_types=1);

namespace App\Exception;

use App\Plans\TeamUncheck;
use RuntimeException;

/**
 * Lot 6, PR 8d — décocher une équipe à qui quelque chose est retiré, sans le jeton de l'annonce ou avec un jeton périmé :
 * rien n'est écrit, la réponse 409 `impact_to_confirm` rend l'annonce à jour (rendue par
 * `DeletionImpactToConfirmListener`, même corps que la suppression forte).
 *
 * @phpstan-import-type UncheckImpact from TeamUncheck
 */
final class UncheckImpactToConfirmException extends RuntimeException
{
    /** @param UncheckImpact $impact */
    public function __construct(public readonly array $impact)
    {
        parent::__construct('Ce que décocher cette équipe retire a changé : relisez la liste avant de confirmer.');
    }
}
