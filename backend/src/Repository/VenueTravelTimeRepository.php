<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\VenueTravelTime;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<VenueTravelTime>
 */
final class VenueTravelTimeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, VenueTravelTime::class);
    }

    /**
     * Les temps de trajet d'une saison, club et saison en clause explicite (et RLS), triés par couple de gymnases
     * (`venueAId < venueBId`, rangé en base).
     *
     * @return list<array{row: VenueTravelTime, venueAId: string, venueBId: string}>
     */
    public function forSeason(string $clubId, string $seasonId): array
    {
        /** @var list<VenueTravelTime> $rows */
        $rows = $this->createQueryBuilder('t')
            ->where('t.clubId = :c')
            ->andWhere('t.seasonId = :s')
            ->setParameter('c', $clubId)
            ->setParameter('s', $seasonId)
            ->orderBy('t.venueAId', 'ASC')
            ->addOrderBy('t.venueBId', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(
            static fn (VenueTravelTime $row): array => ['row' => $row, 'venueAId' => $row->getVenueAId(), 'venueBId' => $row->getVenueBId()],
            $rows,
        );
    }
}
