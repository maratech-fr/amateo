<?php

declare(strict_types=1);

namespace App\State\Provider;

use ApiPlatform\Metadata\Operation;
use App\ApiResource\VenueTrainingSlotResource;
use App\Entity\VenueTrainingSlot;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\HttpFoundation\Request;

/**
 * @extends AbstractStateProvider<VenueTrainingSlot, VenueTrainingSlotResource>
 */
class VenueTrainingSlotStateProvider extends AbstractStateProvider
{
    use ReadsUuidQueryParamTrait;

    protected function getEntityClass(): string
    {
        return VenueTrainingSlot::class;
    }

    /**
     * @param VenueTrainingSlot $entity
     */
    protected function mapEntityToOutput(object $entity): VenueTrainingSlotResource
    {
        return VenueTrainingSlotResource::fromEntity($entity);
    }

    /**
     * Un identifiant de chemin mal formé (non UUID) répond le même 404 qu'un créneau inconnu, jamais le 500 du refus de
     * Postgres (22P02) : la lecture de l'annonce et le DELETE du créneau disent la même chose. Limité au créneau ; les
     * autres ressources gardent le comportement commun.
     *
     * @param array<string, mixed> $uriVariables
     */
    protected function provideItem(array $uriVariables, ?string $clubId): ?VenueTrainingSlotResource
    {
        try {
            return parent::provideItem($uriVariables, $clubId);
        } catch (DriverException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<int, VenueTrainingSlotResource>
     */
    protected function provideCollection(Operation $operation, array $context, ?string $clubId): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(VenueTrainingSlot::class, 'e');

        if (null !== $clubId) {
            $qb->andWhere('e.clubId = :clubId')->setParameter('clubId', $clubId);
        }

        $request = $this->requestStack->getCurrentRequest();
        if ($request instanceof Request) {
            $venueId = $this->uuidQueryParam($request, 'venueId');
            if (null !== $venueId) {
                $qb->andWhere('e.venueId = :venueId')->setParameter('venueId', $venueId);
            }

            $seasonId = $this->uuidQueryParam($request, 'seasonId');
            if (null !== $seasonId) {
                $qb->andWhere('e.seasonId = :seasonId')->setParameter('seasonId', $seasonId);
            }

            // La grille d'un seul planning, planning de saison compris : l'écran de saison ne montre jamais les copies
            // d'une période.
            $qb->andWhere('e.schedulePlanId = :schedulePlanId')->setParameter('schedulePlanId', $this->requestedPlanOfRead());
        }

        // Deterministic total order: dayOfWeek/startTime are not unique, so add the
        // UUID PK as a tiebreaker — without it, offset pagination is unstable (rows
        // in the same dayOfWeek reshuffle between page requests), and collectionAll's
        // dedupe drops the reshuffled rows straddling a page boundary entirely.
        $qb->orderBy('e.dayOfWeek', 'ASC')->addOrderBy('e.startTime', 'ASC')->addOrderBy('e.id', 'ASC');

        if ($this->pagination->isEnabled($operation, $context)) {
            $offset = $this->pagination->getOffset($operation, $context);
            $limit = $this->pagination->getLimit($operation, $context);
            $qb->setFirstResult($offset)->setMaxResults($limit);
        }

        return array_map([$this, 'mapEntityToOutput'], $qb->getQuery()->getResult());
    }
}
