<?php

declare(strict_types=1);

namespace App\State\Provider;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Les lignes d'un plan (`plan_team`, `plan_venue`), lues par le plan que la requête nomme (`?schedulePlanId=`,
 * obligatoire : 400 sans lui), bornées au club ; un plan d'un autre club ne rend aucune ligne.
 *
 * @phpstan-require-extends AbstractStateProvider
 */
trait ReadsPlanLinesTrait
{
    use ReadsUuidQueryParamTrait;

    /**
     * @template T of object
     *
     * @param class-string<T> $lineClass
     *
     * @return list<T>
     */
    private function linesOfRequestedPlan(string $lineClass, ?string $clubId): array
    {
        $request = $this->requestStack->getCurrentRequest();
        $planId = $request instanceof Request ? $this->uuidQueryParam($request, 'schedulePlanId') : null;
        if (null === $planId) {
            throw new BadRequestHttpException('Le paramètre "schedulePlanId" est obligatoire : les cases se lisent par planning.');
        }

        $qb = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from($lineClass, 'e')
            ->andWhere('e.schedulePlanId = :plan')
            ->setParameter('plan', $planId)
            ->orderBy('e.id', 'ASC');
        if (null !== $clubId) {
            $qb->andWhere('e.clubId = :club')->setParameter('club', $clubId);
        }

        /** @var list<T> $lines */
        $lines = $qb->getQuery()->getResult();

        return $lines;
    }
}
