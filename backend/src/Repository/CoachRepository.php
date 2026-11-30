<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Coach;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Coach>
 */
final class CoachRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Coach::class);
    }

    /**
     * Les adresses (telles que saisies) des coachs du club qui en ont une, toutes saisons, bornées par le club en
     * clause explicite, sous RLS.
     *
     * @return list<string>
     */
    public function emailsOfClub(string $clubId): array
    {
        /** @var list<mixed> $emails */
        $emails = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT email FROM coach WHERE club_id = ? AND email IS NOT NULL',
            [$clubId],
        );

        return array_values(array_filter($emails, \is_string(...)));
    }
}
