<?php

declare(strict_types=1);

namespace App\State\Provider;

use ApiPlatform\Metadata\Operation;
use App\ApiResource\PlanTeamResource;
use App\Entity\PlanTeam;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Les cases des équipes d'un plan, planning de saison compris (lot 6, PR 4) : toutes ses lignes, lues par plan.
 *
 * @extends AbstractStateProvider<PlanTeam, PlanTeamResource>
 */
class PlanTeamStateProvider extends AbstractStateProvider
{
    use ReadsPlanLinesTrait;

    protected function getEntityClass(): string
    {
        return PlanTeam::class;
    }

    /**
     * @param PlanTeam $entity
     */
    protected function mapEntityToOutput(object $entity): PlanTeamResource
    {
        return PlanTeamResource::fromEntity($entity);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @throws UnprocessableEntityHttpException sans plan nommé
     *
     * @return array<int, PlanTeamResource>
     */
    protected function provideCollection(Operation $operation, array $context, ?string $clubId): array
    {
        return array_map($this->mapEntityToOutput(...), $this->linesOfRequestedPlan(PlanTeam::class, $clubId));
    }
}
