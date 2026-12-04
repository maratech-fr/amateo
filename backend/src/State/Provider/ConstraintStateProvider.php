<?php

declare(strict_types=1);

namespace App\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use App\ApiResource\ConstraintResource;
use App\Entity\CalendarEntry;
use App\Entity\Constraint;
use App\Entity\SchedulePlan;
use App\Enum\SchedulePlanType;
use App\Plans\PlanComposition;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Sans `?schedulePlanId=`, la liste sert les règles du planning de saison, datées comprises. Avec lui (lot 6, PR 8b), les
 * règles du plan nommé, celles que sa génération lit : pour le planning de saison, ses règles permanentes ; pour une
 * période, ses copies et les règles datées que son entrée lit (les siennes et celles de sa mère). Un plan inconnu, d'un
 * autre club ou d'une autre saison répond 404, la même réponse.
 *
 * @extends AbstractStateProvider<Constraint, ConstraintResource>
 */
class ConstraintStateProvider extends AbstractStateProvider
{
    use ReadsUuidQueryParamTrait;

    public function __construct(
        EntityManagerInterface $entityManager,
        RequestStack $requestStack,
        Pagination $pagination,
        private readonly PlanComposition $planComposition,
    ) {
        parent::__construct($entityManager, $requestStack, $pagination);
    }

    protected function getEntityClass(): string
    {
        return Constraint::class;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<int, ConstraintResource>
     */
    protected function provideCollection(Operation $operation, array $context, ?string $clubId): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from($this->getEntityClass(), 'e')
            // Le plan de chaque règle, borné ci-dessous : au planning de saison, ou au plan nommé.
            ->innerJoin(SchedulePlan::class, 'p', Join::WITH, 'p.id = e.schedulePlanId')
            // UUID PK order → stable offset pagination (see AbstractStateProvider): an
            // unordered collection reshuffles rows between page requests and collectionAll
            // silently drops boundary rows.
            ->orderBy('e.id', 'ASC');

        $request = $this->requestStack->getCurrentRequest();
        $planId = $request instanceof Request ? $this->uuidQueryParam($request, 'schedulePlanId') : null;
        if (null !== $planId) {
            $this->boundToPlan($qb, $planId);
        } else {
            // Les règles du planning de saison, datées comprises (bulle, PR 3a).
            $qb->andWhere('p.type = :seasonPlan')->setParameter('seasonPlan', SchedulePlanType::SEASON);
        }

        // Les règles d'un plan forment un ensemble borné : servies en entier, comme toutes les lignes d'un parent.
        if (null === $planId && $this->pagination->isEnabled($operation, $context)) {
            $offset = $this->pagination->getOffset($operation, $context);
            $limit = $this->pagination->getLimit($operation, $context);
            $qb->setFirstResult($offset)
               ->setMaxResults($limit);
        }

        if ($request instanceof Request) {
            if ($request->query->has('scope')) {
                $qb->andWhere('e.scope = :scope')
                   ->setParameter('scope', $request->query->get('scope'));
            }
            if ($request->query->has('family')) {
                $qb->andWhere('e.family = :family')
                   ->setParameter('family', $request->query->get('family'));
            }
            if ($request->query->has('ruleType')) {
                $qb->andWhere('e.ruleType = :ruleType')
                   ->setParameter('ruleType', $request->query->get('ruleType'));
            }
            $calendarEntryId = $this->uuidQueryParam($request, 'calendarEntryId');
            if (null !== $calendarEntryId) {
                $qb->andWhere('e.calendarEntryId = :calendarEntryId')
                   ->setParameter('calendarEntryId', $calendarEntryId);
            }
            // permanent=1 → base-plan constraints only (dated/period ones excluded),
            // so the wizard's season Constraints step doesn't show period constraints.
            if ('1' === $request->query->get('permanent')) {
                $qb->andWhere('e.calendarEntryId IS NULL');
            }
        }

        $query = $qb->getQuery();
        $results = $query->getResult();

        return array_map([$this, 'mapEntityToOutput'], $results);
    }

    /**
     * @param Constraint $entity
     */
    protected function mapEntityToOutput(object $entity): ConstraintResource
    {
        return ConstraintResource::fromEntity($entity);
    }

    /**
     * Borne la liste aux règles que la génération du plan lit. Le plan se cherche sous les filtres du club et de la
     * saison : introuvable, il répond comme un plan inconnu.
     */
    private function boundToPlan(QueryBuilder $qb, string $planId): void
    {
        $plan = $this->entityManager->getRepository(SchedulePlan::class)->findOneBy(['id' => $planId]);
        if (!$plan instanceof SchedulePlan) {
            throw new NotFoundHttpException('Ressource introuvable.');
        }
        $ownRules = 'e.schedulePlanId = :plan AND e.calendarEntryId IS NULL';
        $qb->setParameter('plan', $planId);
        $entryId = $plan->getCalendarEntryId();
        if (SchedulePlanType::SEASON === $plan->getType() || null === $entryId) {
            $qb->andWhere($ownRules);

            return;
        }
        // Une période lit ses copies, puis les règles datées de son entrée et de sa mère : la même porte et la même
        // sélection que sa génération ({@see \App\Service\PeriodConstraintSelector::selectForPlan}).
        $this->planComposition->assertRulesCopied($planId);
        $entry = $this->entityManager->find(CalendarEntry::class, $entryId);
        if (!$entry instanceof CalendarEntry) {
            $qb->andWhere($ownRules);

            return;
        }
        $qb->andWhere(\sprintf('(%s) OR e.calendarEntryId IN (:datedSources)', $ownRules))
            ->setParameter('datedSources', $entry->datedConstraintSourceIds());
    }
}
