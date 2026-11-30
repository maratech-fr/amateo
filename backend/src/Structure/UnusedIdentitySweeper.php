<?php

declare(strict_types=1);

namespace App\Structure;

use Doctrine\ORM\EntityManagerInterface;

/**
 * Balaie les lieux du club que plus aucun gymnase ne désigne, dans aucune saison. Supprimer un gymnase garde
 * son lieu (« Charger » une version d'avant le ramène dessus) ; il part ici, après la purge de la saison :
 * remise à zéro et purge de rétention. L'effacement du club emporte tous ses lieux par le catalogue des
 * familles. L'identité d'un coach vit sur sa ligne de saison : elle part avec elle, rien à balayer.
 *
 * Joué sous le contexte de club de l'appelant (RLS), le club en clause explicite.
 */
final readonly class UnusedIdentitySweeper
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {}

    /** @return array{places: int} lignes supprimées */
    public function sweep(string $clubId): array
    {
        $places = $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM place p WHERE p.club_id = ? AND NOT EXISTS (SELECT 1 FROM venue v WHERE v.place_id = p.id AND v.club_id = p.club_id)',
            [$clubId],
        );

        return ['places' => (int) $places];
    }
}
