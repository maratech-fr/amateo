<?php

declare(strict_types=1);

namespace App\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use App\ApiResource\ConstraintPeriodOverrideResource;
use App\Entity\Constraint;
use App\Entity\SchedulePlan;
use App\Enum\SchedulePlanType;
use App\Plans\PlanComposition;
use App\Repository\ConstraintRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Les règles d'une période (chantier « bulle », PR 3b) : les copies que son plan porte, une ligne par copie, à sa coche.
 * Elles ne se lisent que par plan : la liste sans `schedulePlanId` répond 400. Une copie se lit sous les filtres du club
 * et de la saison : celle d'un autre club, ou d'une autre saison, est introuvable comme une copie qui n'existe pas. Un
 * plan non converti lève ({@see PlanComposition::assertRulesCopied}).
 *
 * @extends AbstractStateProvider<Constraint, ConstraintPeriodOverrideResource>
 */
class ConstraintPeriodOverrideStateProvider extends AbstractStateProvider
{
    use ReadsUuidQueryParamTrait;

    public function __construct(
        EntityManagerInterface $entityManager,
        RequestStack $requestStack,
        Pagination $pagination,
        private readonly ConstraintRepository $constraintRepository,
        private readonly PlanComposition $planComposition,
    ) {
        parent::__construct($entityManager, $requestStack, $pagination);
    }

    protected function getEntityClass(): string
    {
        return Constraint::class;
    }

    /**
     * @param Constraint $entity
     */
    protected function mapEntityToOutput(object $entity): ConstraintPeriodOverrideResource
    {
        return ConstraintPeriodOverrideResource::fromEntity($entity);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<int, ConstraintPeriodOverrideResource>
     */
    protected function provideCollection(Operation $operation, array $context, ?string $clubId): array
    {
        $request = $this->requestStack->getCurrentRequest();
        $schedulePlanId = $request instanceof Request ? $this->uuidQueryParam($request, 'schedulePlanId') : null;
        if (null === $schedulePlanId) {
            throw new BadRequestHttpException('Les règles d\'une période se lisent par plan : le paramètre "schedulePlanId" est requis.');
        }
        if (!$this->isPeriodPlan($schedulePlanId)) {
            return [];
        }
        $this->planComposition->assertRulesCopied($schedulePlanId);

        return array_map($this->mapEntityToOutput(...), $this->constraintRepository->permanentOfPlan($schedulePlanId));
    }

    /**
     * Une copie de règle d'un plan de période ; une règle du planning de saison n'en est pas une.
     *
     * @param array<string, mixed> $uriVariables
     */
    protected function provideItem(array $uriVariables, ?string $clubId): ?ConstraintPeriodOverrideResource
    {
        $id = $uriVariables['id'] ?? null;
        if (!\is_string($id) || '' === $id) {
            return null;
        }
        $copy = $this->constraintRepository->copyOfPeriod($id);
        if (!$copy instanceof Constraint || (null !== $clubId && $copy->getClubId() !== $clubId)) {
            return null;
        }

        return $this->mapEntityToOutput($copy);
    }

    /** Le plan existe-t-il dans le club (RLS), et est-ce un plan de période ? */
    private function isPeriodPlan(string $planId): bool
    {
        $plan = $this->entityManager->find(SchedulePlan::class, $planId);

        return $plan instanceof SchedulePlan && SchedulePlanType::SEASON !== $plan->getType();
    }
}
