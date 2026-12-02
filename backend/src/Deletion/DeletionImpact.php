<?php

declare(strict_types=1);

namespace App\Deletion;

/**
 * Ce qu'une suppression VA faire, tel qu'on l'annonce au gestionnaire AVANT qu'il confirme.
 *
 * @phpstan-type ImpactLine array{key: string, count: int, one: string, many: string}
 * @phpstan-type LockedSession array{teamName: string, dayOfWeek: int, startTime: string}
 *
 * @phpstan-import-type TouchedPlan from TouchedPlans
 */
final readonly class DeletionImpact
{
    /**
     * @param list<ImpactLine>    $lines          familles touchées, comptes à zéro déjà écartés
     * @param list<TouchedPlan>   $plans
     * @param list<LockedSession> $lockedSessions
     */
    public function __construct(
        /** Le serveur REFUSERA le geste : l'écran ne doit pas l'offrir. Depuis le lot 6 (PR 2), aucune suppression d'équipe, de gymnase ou de coach n'est refusée d'office : toujours faux. */
        public bool $blocked,
        public ?string $reason,
        public array $lines,
        /**
         * Chantier « bulle », PR 2 — chaque planning touché ({@see TouchedPlans}), période terminée comprise : son nom,
         * ses séances de l'objet, ses autres lignes dont ses règles perdues (`rules`), « terminé ». Après la suppression, ceux qui ne sont pas terminés
         * diront « La structure du club a changé : ce planning est à revoir. ». Vide pour un créneau.
         */
        public array $plans,
        /**
         * Les matchs qui désignent ce gymnase, quel que soit leur stade (importé non placé compris) : à sa disparition
         * ils redeviennent tous « à placer » ({@see FixtureVenueLossStep}). Le même compte que la ligne `venue_fixture`.
         * Zéro hors suppression de gymnase.
         */
        public int $placedFixtures,
        /** Parmi eux, ceux DÉJÀ DÉCLARÉS à la fédération (saisis ou validés) : à re-soumettre. Zéro hors gymnase. */
        public int $declaredFixtures,
        /** Parmi eux, ceux dont la date est passée au jour du club. Zéro hors gymnase. */
        public int $playedFixtures = 0,
        /**
         * Lot 6, PR 2 — la suppression emporte quelque chose (une ligne, un planning touché ou un match) : elle ne passe
         * qu'avec {@see self::$confirmToken}.
         */
        public bool $strong = false,
        /**
         * L'empreinte de CETTE annonce, pour CET objet : elle change dès que l'annonce change (un match arrive, une séance
         * part, une réservation remplacée par une autre). Renvoyée par `DELETE …?confirm=`, elle prouve que la liste confirmée
         * est celle qui part.
         */
        public string $confirmToken = '',
        /**
         * Lot 6, Restes — un créneau seulement : ses séances verrouillées (« U15, mardi 18:00 »), une fois chacune quel
         * que soit le nombre de versions qui la portent. Vide ailleurs.
         */
        public array $lockedSessions = [],
    ) {}

    /**
     * La forme servie par `GET …/deletion-impact`, et rendue avec le refus `impact_to_confirm`.
     *
     * @return array{blocked: bool, reason: ?string, lines: list<ImpactLine>, plans: list<TouchedPlan>, placedFixtures: int, declaredFixtures: int, playedFixtures: int, strong: bool, confirmToken: string, lockedSessions: list<LockedSession>}
     */
    public function toArray(): array
    {
        return [
            'blocked' => $this->blocked,
            'reason' => $this->reason,
            'lines' => $this->lines,
            'plans' => $this->plans,
            'placedFixtures' => $this->placedFixtures,
            'declaredFixtures' => $this->declaredFixtures,
            'playedFixtures' => $this->playedFixtures,
            'strong' => $this->strong,
            'confirmToken' => $this->confirmToken,
            'lockedSessions' => $this->lockedSessions,
        ];
    }
}
