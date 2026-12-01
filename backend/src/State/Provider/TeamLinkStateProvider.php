<?php

declare(strict_types=1);

namespace App\State\Provider;

use ApiPlatform\Metadata\Operation;
use App\ApiResource\TeamLinkResource;
use App\Entity\SchedulePlan;
use App\Entity\TeamLink;
use App\Enum\SchedulePlanType;
use Doctrine\ORM\Query\Expr\Join;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @extends AbstractStateProvider<TeamLink, TeamLinkResource>
 */
class TeamLinkStateProvider extends AbstractStateProvider
{
    use ReadsUuidQueryParamTrait;

    protected function getEntityClass(): string
    {
        return TeamLink::class;
    }

    /**
     * @param TeamLink $entity
     */
    protected function mapEntityToOutput(object $entity): TeamLinkResource
    {
        return TeamLinkResource::fromEntity($entity);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<int, TeamLinkResource>
     */
    protected function provideCollection(Operation $operation, array $context, ?string $clubId): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(TeamLink::class, 'e')
            // Le plan de chaque passerelle, borné ci-dessous : au planning de saison, ou au plan nommé.
            ->innerJoin(SchedulePlan::class, 'p', Join::WITH, 'p.id = e.schedulePlanId');

        $request = $this->requestStack->getCurrentRequest();
        $planId = $request instanceof Request ? $this->uuidQueryParam($request, 'schedulePlanId') : null;
        if (null !== $planId) {
            // Lot 6, PR 8b — les passerelles du plan nommé, celles que sa génération émet. Le plan se cherche sous les
            // filtres du club et de la saison : introuvable, il répond comme un plan inconnu.
            if (!$this->entityManager->getRepository(SchedulePlan::class)->findOneBy(['id' => $planId]) instanceof SchedulePlan) {
                throw new NotFoundHttpException('Ressource introuvable.');
            }
            $qb->andWhere('e.schedulePlanId = :plan')->setParameter('plan', $planId);
        } else {
            // Sans plan nommé : les passerelles du planning de saison (bulle, PR 3a).
            $qb->andWhere('p.type = :seasonPlan')->setParameter('seasonPlan', SchedulePlanType::SEASON);
        }

        if (null !== $clubId) {
            $qb->andWhere('e.clubId = :clubId')->setParameter('clubId', $clubId);
        }

        if ($request instanceof Request) {
            $seasonId = $this->uuidQueryParam($request, 'seasonId');
            if (null !== $seasonId) {
                $qb->andWhere('e.seasonId = :seasonId')->setParameter('seasonId', $seasonId);
            }
            // A link is symmetric: ?teamId= matches EITHER side.
            $teamId = $this->uuidQueryParam($request, 'teamId');
            if (null !== $teamId) {
                $qb->andWhere('e.teamAId = :teamId OR e.teamBId = :teamId')->setParameter('teamId', $teamId);
            }
        }

        // UUID PK tiebreaker for stable offset pagination (VenueTrainingSlot idiom).
        $qb->orderBy('e.createdAt', 'ASC')->addOrderBy('e.id', 'ASC');

        if ($this->pagination->isEnabled($operation, $context)) {
            $offset = $this->pagination->getOffset($operation, $context);
            $limit = $this->pagination->getLimit($operation, $context);
            $qb->setFirstResult($offset)->setMaxResults($limit);
        }

        return array_map([$this, 'mapEntityToOutput'], $qb->getQuery()->getResult());
    }
}
