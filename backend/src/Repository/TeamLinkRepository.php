<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\TeamLink;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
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
     * Les passerelles de la structure d'une saison, telles qu'elles sont aujourd'hui, par identifiant. Lecture native :
     * la saison nommée, jamais celle de la requête (filtre de saison des lectures ORM) ; la RLS borne le club.
     *
     * @return list<TeamLink>
     */
    public function ofSeason(string $seasonId): array
    {
        $rsm = new ResultSetMappingBuilder($this->getEntityManager());
        $rsm->addRootEntityFromClassMetadata(TeamLink::class, 'l');

        /* @var list<TeamLink> */
        return $this->getEntityManager()
            ->createNativeQuery('SELECT ' . $rsm->generateSelectClause() . ' FROM team_link l WHERE l.season_id = :seasonId ORDER BY l.id', $rsm)
            ->setParameter('seasonId', $seasonId)
            ->getResult();
    }
}
