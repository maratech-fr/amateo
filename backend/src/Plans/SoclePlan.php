<?php

declare(strict_types=1);

namespace App\Plans;

use App\Enum\SchedulePlanType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

/**
 * Le socle a son plan (lot 4, PR 2) : chaque ligne de planning du socle — grille, occupations,
 * réservations, groupes mutualisés et leurs membres, règles de bien-être — porte l'identifiant du plan
 * de saison de sa saison. « Plan nul » ne veut plus rien dire en base ; une recherche à nul rendrait
 * une liste vide sans erreur (balayage `NoNullPlanBranchTest`, fil-piège en test).
 *
 * À l'API non plus (lot 6, PR 8c) : le planning visé, planning de saison compris, se nomme par son
 * identifiant ; nul ou absent, il est refusé ({@see self::PLAN_REQUIRED}).
 *
 * SQL brut : le plan d'une saison se lit hors du `season_filter` (la saison demandée n'est pas
 * forcément l'active) ; la RLS borne le club.
 */
final class SoclePlan
{
    /** Le refus (422) d'une route qui ne nomme pas le planning visé. */
    public const string PLAN_REQUIRED = 'Le planning visé est obligatoire.';

    /** @var array<string, bool> plan => est-ce un plan de saison ? (la nature d'un plan ne change jamais) */
    private array $isSeasonPlan = [];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {}

    /**
     * Le plan de saison d'une saison ; lève s'il manque (une saison naît avec lui).
     */
    public function idOf(string $seasonId): string
    {
        $id = $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM schedule_plan WHERE season_id = :sid AND type = :season',
            ['sid' => $seasonId, 'season' => SchedulePlanType::SEASON->value],
        );
        if (\is_string($id)) {
            return $id;
        }

        // Cas impossible (CLAUDE.md §6) : une saison naît avec son plan de saison, la conversion du lot 4
        // l'a donné aux anciennes. Jamais de repli : une lecture ne crée rien et ne verrouille rien.
        throw new LogicException(\sprintf('La saison %s n\'a pas de plan de saison.', $seasonId));
    }

    /** Ce plan est-il le plan de saison (le socle) ? Un plan inconnu ne l'est pas. */
    public function isSeasonPlan(string $planId): bool
    {
        return $this->isSeasonPlan[$planId] ??= SchedulePlanType::SEASON->value === $this->entityManager->getConnection()->fetchOne(
            'SELECT type FROM schedule_plan WHERE id = :pid',
            ['pid' => $planId],
        );
    }

}
