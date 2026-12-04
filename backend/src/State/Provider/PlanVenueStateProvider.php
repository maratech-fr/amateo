<?php

declare(strict_types=1);

namespace App\State\Provider;

use ApiPlatform\Metadata\Operation;
use App\ApiResource\PlanVenueResource;
use App\Entity\PlanVenue;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Les cases des gymnases d'un plan, planning de saison compris (lot 6, PR 4) : toutes ses lignes, lues par plan.
 *
 * @extends AbstractStateProvider<PlanVenue, PlanVenueResource>
 */
class PlanVenueStateProvider extends AbstractStateProvider
{
    use ReadsPlanLinesTrait;

    protected function getEntityClass(): string
    {
        return PlanVenue::class;
    }

    /**
     * @param PlanVenue $entity
     */
    protected function mapEntityToOutput(object $entity): PlanVenueResource
    {
        return PlanVenueResource::fromEntity($entity);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws UnprocessableEntityHttpException sans plan nommé
     *
     * @return array<int, PlanVenueResource>
     */
    protected function provideCollection(Operation $operation, array $context, ?string $clubId): array
    {
        return array_map($this->mapEntityToOutput(...), $this->linesOfRequestedPlan(PlanVenue::class, $clubId));
    }
}
