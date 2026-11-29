<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TeamLink;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TeamLink>
 */
final class TeamLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeamLink::class);
    }

    /**
     * Les passerelles du plan nommé, par identifiant.
     *
     * @return list<TeamLink>
     */
    public function ofPlan(string $planId): array
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.schedulePlanId = :planId')
            ->setParameter('planId', $planId)
            ->orderBy('l.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
