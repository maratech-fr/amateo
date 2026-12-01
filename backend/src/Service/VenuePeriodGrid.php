<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\VenueOccupancy;
use App\Entity\VenueTrainingSlot;
use App\Plans\PlanBirth;
use Doctrine\ORM\EntityManagerInterface;

/**
 * La grille d'UN gymnase POUR UNE période — le seul endroit qui la vide ou la reprend.
 *
 * Une période possède sa grille (#8) : ses créneaux sont une copie du modèle de saison
 * faite à la naissance du plan. Deux gestes la refont, et tous deux DÉTRUISENT (les
 * réservations et les verrous du gymnase partent avec ses créneaux) : « vider » et
 * « reprendre la grille du planning principal ».
 *
 * Foyer unique et volontaire : ces gestes ne sont appelés que par les deux actions de
 * grille (`clear-grid`, `reset-grid`) ; l'écriture de la ligne de période ne touche jamais la
 * grille. Deux des défauts du round 4 de revue de #8 venaient
 * exactement de logiques destructrices écrites à deux endroits — l'une avait la borne
 * de couche, l'autre pas.
 *
 * ⚠️ Ce service ne touche JAMAIS aux créneaux de saison : il ne travaille que sur des
 * lignes portant `schedulePlanId`, jamais sur celles où il est nul (invariant fondateur
 * n°1 — le planning principal n'est jamais modifié par une période).
 */
final class VenuePeriodGrid
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EntityCascadeDeleter $cascadeDeleter,
        private readonly SchedulePlanProvisioner $schedulePlanProvisioner,
        private readonly PlanBirth $planBirth,
    ) {}

    /**
     * Vide la grille d'un gymnase pour cette période. Les réservations du créneau et les
     * verrous HARD qu'elles ont matérialisés partent avec lui : un `remove()` nu les
     * laisserait orphelins, et OrphanPinGuard refuserait ensuite toute génération.
     */
    public function clear(string $schedulePlanId, string $venueId): void
    {
        // Le plan nommé porte sa saison, qui n'est pas forcément celle que la requête a posée sur le `season_filter`
        // (une période de la saison suivante, sans en-tête de saison) : il épinglerait la lecture à cette autre saison et
        // « vider » ne viderait rien. Le filtre de club et la RLS restent posés ; le filtre de saison est rallumé à la
        // sortie avec sa saison (`suspend` garde ses paramètres, `enable` en créerait un vierge), pour que la suite de la
        // requête reste bornée à sa saison.
        $filters = $this->entityManager->getFilters();
        $suspended = $filters->isEnabled('season_filter');
        if ($suspended) {
            $filters->suspend('season_filter');
        }
        try {
            $slots = $this->entityManager->getRepository(VenueTrainingSlot::class)
                ->findBy(['schedulePlanId' => $schedulePlanId, 'venueId' => $venueId]);
            foreach ($slots as $slot) {
                $this->cascadeDeleter->purgeChildrenOfSlot($slot);
                $this->entityManager->remove($slot);
            }
            // Les occupations du gymnase pour cette période suivent ses créneaux.
            $occupancies = $this->entityManager->getRepository(VenueOccupancy::class)
                ->findBy(['schedulePlanId' => $schedulePlanId, 'venueId' => $venueId]);
            foreach ($occupancies as $occupancy) {
                $this->entityManager->remove($occupancy);
            }
            $this->entityManager->flush();
        } finally {
            if ($suspended) {
                $filters->restore('season_filter');
            }
        }
    }

    /**
     * « Vider la grille » comme ACTION autonome (endpoint clear-grid) : même effet que
     * clear(), mais dans sa propre transaction. Idempotent — vider une grille déjà vide
     * ne fait rien et ne lève pas.
     */
    public function clearInTransaction(string $schedulePlanId, string $venueId): void
    {
        $this->entityManager->wrapInTransaction(function () use ($schedulePlanId, $venueId): void {
            $this->clear($schedulePlanId, $venueId);
        });
    }

    /**
     * Reprend la grille du planning principal pour ce gymnase : on vide, puis on RECOPIE.
     * L'ordre importe — recopier avant de vider supprimerait la copie fraîche.
     *
     * Idempotent : rejouer la reprise redonne la même grille, jamais des doublons.
     */
    public function resetFromSeason(string $schedulePlanId, string $venueId): void
    {
        $this->entityManager->wrapInTransaction(function () use ($schedulePlanId, $venueId): void {
            $this->clear($schedulePlanId, $venueId);
            $context = $this->schedulePlanProvisioner->fetchPlanContext($schedulePlanId);
            $soclePlanId = null === $context ? null : $this->schedulePlanProvisioner->seasonPlanPayload($context['seasonId'])['id'] ?? null;
            if (null === $soclePlanId) {
                return; // plan disparu, ou saison sans plan de saison : aucune grille à reprendre
            }
            // La copie de naissance, bornée à ce gymnase : sa grille et ses occupations.
            $this->planBirth->copy($soclePlanId, $schedulePlanId, $venueId);
        });
    }
}
