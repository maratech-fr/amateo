<?php

declare(strict_types=1);

namespace App\State\Provider;

use ApiPlatform\Metadata\Operation;
use App\ApiResource\PlanTeamLinkResource;
use App\Entity\PlanTeamLink;
use App\Entity\SchedulePlan;
use App\Enum\SchedulePlanType;
use Doctrine\ORM\Query\Expr\Join;

/**
 * Les cases de passerelle d'un planning (lot 11) : celles du planning nommé (`?schedulePlanId=` ; mal formé 400, inconnu
 * ou d'un autre club 404), sinon celles du planning de saison.
 *
 * @extends AbstractStateProvider<PlanTeamLink, PlanTeamLinkResource>
 */
class PlanTeamLinkStateProvider extends AbstractStateProvider
{
    use ReadsPlanLinesTrait;

    protected function getEntityClass(): string
    {
        return PlanTeamLink::class;
    }

    /**
     * @param PlanTeamLink $entity
     */
    protected function mapEntityToOutput(object $entity): PlanTeamLinkResource
    {
        return PlanTeamLinkResource::fromEntity($entity);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<int, PlanTeamLinkResource>
     */
    protected function provideCollection(Operation $operation, array $context, ?string $clubId): array
    {
        if (null !== $this->requestStack->getCurrentRequest()?->query->get('schedulePlanId')) {
            return array_map($this->mapEntityToOutput(...), $this->linesOfRequestedPlan(PlanTeamLink::class, $clubId));
        }

        // Sans planning nommé : le planning de saison, borné à la saison de la requête par le filtre Doctrine.
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(PlanTeamLink::class, 'e')
            ->innerJoin(SchedulePlan::class, 'p', Join::WITH, 'p.id = e.schedulePlanId')
            ->andWhere('p.type = :seasonPlan')
            ->setParameter('seasonPlan', SchedulePlanType::SEASON)
            ->orderBy('e.id', 'ASC');
        if (null !== $clubId) {
            $qb->andWhere('e.clubId = :club')->setParameter('club', $clubId);
        }

        /** @var list<PlanTeamLink> $cases */
        $cases = $qb->getQuery()->getResult();

        return array_map($this->mapEntityToOutput(...), $cases);
    }
}
