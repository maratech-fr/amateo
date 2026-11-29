<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\MatchConstraint;
use App\Enum\ConstraintScope;
use App\Enum\RuleIntensity;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Les trois lectures par sorte de règle de match (règle de coup d'envoi, interdiction de
 * gymnase, indisponibilité de coach), partagées par le placement, le radar et l'alerte de
 * cohérence. Écrites sur l'entité, jamais en SQL brut : les filtres Doctrine club+saison
 * s'appliquent, d'où l'absence d'argument.
 *
 * @extends ServiceEntityRepository<MatchConstraint>
 */
final class MatchConstraintRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MatchConstraint::class);
    }

    /**
     * The club's CLUB-scoped match rules for a (club, season), ordered for a
     * stable display. Explicit clubId/seasonId so it works in a non-HTTP context
     * (seed, transition) as well as behind the Doctrine tenant/season filters.
     *
     * @return list<MatchConstraint>
     */
    public function findClubScopedForClubSeason(string $clubId, string $seasonId): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.clubId = :clubId')
            ->andWhere('r.seasonId = :seasonId')
            ->andWhere('r.scope = :scope')
            ->setParameter('clubId', $clubId)
            ->setParameter('seasonId', $seasonId)
            ->setParameter('scope', ConstraintScope::CLUB)
            ->orderBy('r.ruleType', 'ASC')
            ->addOrderBy('r.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Les règles de coup d'envoi du club (HARD et PREFERRED), triées par identifiant.
     *
     * @return list<array{id: string, ruleType: string, daysOfWeek: list<int>, kickoffMin: ?string, kickoffMax: ?string}>
     */
    public function kickoffRules(): array
    {
        return array_map(static fn (MatchConstraint $rule): array => [
            'id' => $rule->getId(),
            'ruleType' => $rule->getRuleType()->value,
            'daysOfWeek' => $rule->getDaysOfWeek(),
            'kickoffMin' => $rule->getKickoffMin()?->format('H:i'),
            'kickoffMax' => $rule->getKickoffMax()?->format('H:i'),
        ], $this->ofScope(ConstraintScope::CLUB));
    }

    /**
     * Équipe → gymnases interdits, chaque liste dédoublonnée et triée. Seule une interdiction
     * stricte portant une équipe et un gymnase compte ; une équipe sans interdiction est absente.
     *
     * @return array<string, list<string>>
     */
    public function forbiddenVenuesByTeam(): array
    {
        $venueSetByTeam = [];
        foreach ($this->ofScope(ConstraintScope::TEAM) as $ban) {
            $teamId = $ban->getScopeTargetId();
            $venueId = $ban->getVenueId();
            if (RuleIntensity::HARD !== $ban->getRuleType() || null === $teamId || null === $venueId) {
                continue;
            }
            $venueSetByTeam[$teamId][$venueId] = true;
        }

        return array_map(static function (array $venueSet): array {
            $venueIds = array_map(strval(...), array_keys($venueSet));
            sort($venueIds);

            return $venueIds;
        }, $venueSetByTeam);
    }

    /**
     * Les indisponibilités de match des coachs, triées par identifiant ; une ligne sans coach
     * ne porte rien d'exploitable et n'est pas rendue.
     *
     * @return list<array{coachId: string, daysOfWeek: list<int>, kickoffMin: ?string, kickoffMax: ?string}>
     */
    public function coachUnavailabilities(): array
    {
        $rows = [];
        foreach ($this->ofScope(ConstraintScope::COACH) as $unavailability) {
            $coachId = $unavailability->getScopeTargetId();
            if (null === $coachId) {
                continue;
            }
            $rows[] = [
                'coachId' => $coachId,
                'daysOfWeek' => $unavailability->getDaysOfWeek(),
                'kickoffMin' => $unavailability->getKickoffMin()?->format('H:i'),
                'kickoffMax' => $unavailability->getKickoffMax()?->format('H:i'),
            ];
        }

        return $rows;
    }

    /**
     * @return list<MatchConstraint>
     */
    private function ofScope(ConstraintScope $scope): array
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.scope = :scope')
            ->setParameter('scope', $scope)
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
