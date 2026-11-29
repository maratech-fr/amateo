<?php

declare(strict_types=1);

namespace App\Deletion;

/**
 * Ce qu'une suppression VA faire, tel qu'on l'annonce au gestionnaire AVANT qu'il confirme.
 *
 * @phpstan-type ImpactLine array{key: string, count: int, one: string, many: string}
 *
 * @phpstan-import-type TouchedPlan from TouchedPlans
 */
final readonly class DeletionImpact
{
    /**
     * @param list<ImpactLine>  $lines familles touchées, comptes à zéro déjà écartés
     * @param list<TouchedPlan> $plans
     */
    public function __construct(
        /** Le serveur REFUSERA le geste (périmètre engagé) : l'écran ne doit pas l'offrir. */
        public bool $blocked,
        public ?string $reason,
        public array $lines,
        /**
         * Chantier « bulle », PR 2 — chaque planning touché ({@see TouchedPlans}), période terminée comprise : son nom,
         * ses séances de l'objet, ses autres lignes, « terminé ». Après la suppression, ceux qui ne sont pas terminés
         * diront « La structure du club a changé : ce planning est à revoir. ». Vide pour un créneau.
         */
        public array $plans,
        /**
         * P4-270 — les matchs DÉJÀ PLACÉS dans ce gymnase (statut PLACED/SUBMITTED/VALIDATED, donc
         * ceux qui portent une salle) qui, à sa disparition, REDEVIENNENT « à placer »
         * (`FixtureVenueLossMarker` : venueId null, statut UNPLACED, raison `venue_lost`). Le geste
         * n'est PAS refusé — un gymnase qui ferme, ça arrive, et le match reste récupérable — mais
         * c'est annoncé. `declaredFixtures` en est le SOUS-ENSEMBLE déjà déposé à la fédération.
         * Zéro hors suppression de gymnase.
         */
        public int $placedFixtures,
        /**
         * DOC-2 — les matchs DÉJÀ DÉCLARÉS à la fédération (`SUBMITTED`/`VALIDATED`) qui vont
         * perdre leur salle. Le geste n'est PAS refusé (un gymnase qui ferme, ça arrive, et le
         * match redevient « à placer » donc récupérable) : il est ANNONCÉ, parce qu'il faudra
         * le re-soumettre. Sous-ensemble de `placedFixtures`. Zéro hors suppression de gymnase.
         */
        public int $declaredFixtures,
    ) {}
}
