<?php

declare(strict_types=1);

namespace App\State\Provider;

/**
 * Les lignes d'un plan (`plan_team`, `plan_venue`), lues par le plan que la requête nomme (`?schedulePlanId=`,
 * obligatoire, {@see ReadsRequestedPlanTrait}), bornées au club.
 *
 * @phpstan-require-extends AbstractStateProvider
 */
trait ReadsPlanLinesTrait
{
    /**
     * @template T of object
     *
     * @param class-string<T> $lineClass
     *
     * @return list<T>
     */
    private function linesOfRequestedPlan(string $lineClass, ?string $clubId): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from($lineClass, 'e')
            ->andWhere('e.schedulePlanId = :plan')
            ->setParameter('plan', $this->requestedPlanOfRead())
            ->orderBy('e.id', 'ASC');
        if (null !== $clubId) {
            $qb->andWhere('e.clubId = :club')->setParameter('club', $clubId);
        }

        /** @var list<T> $lines */
        $lines = $qb->getQuery()->getResult();

        return $lines;
    }
}
