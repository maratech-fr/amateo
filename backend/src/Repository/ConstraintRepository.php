<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Constraint;
use App\Entity\SchedulePlan;
use App\Enum\ConstraintFamily;
use App\Enum\SchedulePlanType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Constraint>
 */
final class ConstraintRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Constraint::class);
    }

    /**
     * Les règles du planning de saison de la saison, permanentes et datées (une règle datée est toujours rangée au
     * planning de saison, jamais copiée).
     *
     * @return list<Constraint>
     */
    public function findByClubSeason(string $clubId, string $seasonId): array
    {
        return $this->createQueryBuilder('c')
            ->innerJoin(SchedulePlan::class, 'p', Join::WITH, 'p.id = c.schedulePlanId AND p.type = :seasonPlan')
            ->andWhere('c.clubId = :clubId')
            ->andWhere('c.seasonId = :seasonId')
            ->setParameter('clubId', $clubId)
            ->setParameter('seasonId', $seasonId)
            ->setParameter('seasonPlan', SchedulePlanType::SEASON)
            ->getQuery()
            ->getResult();
    }

    /**
     * Permanent (non-dated) constraints of the SEASON plan only — the base plan. Dated constraints
     * (calendarEntryId set) belong to a CalendarEntry period and must NOT feed
     * base-plan generation. See specs/courantes/calendar-entry-modele-donnees.md §c.
     *
     * @return list<Constraint>
     */
    public function findPermanentByClubSeason(string $clubId, string $seasonId): array
    {
        return $this->createQueryBuilder('c')
            ->innerJoin(SchedulePlan::class, 'p', Join::WITH, 'p.id = c.schedulePlanId AND p.type = :seasonPlan')
            ->andWhere('c.clubId = :clubId')
            ->andWhere('c.seasonId = :seasonId')
            ->andWhere('c.calendarEntryId IS NULL')
            ->setParameter('clubId', $clubId)
            ->setParameter('seasonId', $seasonId)
            ->setParameter('seasonPlan', SchedulePlanType::SEASON)
            ->getQuery()
            ->getResult();
    }

    /**
     * Les règles permanentes du plan nommé, par identifiant.
     *
     * @return list<Constraint>
     */
    public function permanentOfPlan(string $planId): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.schedulePlanId = :planId')
            ->andWhere('c.calendarEntryId IS NULL')
            ->setParameter('planId', $planId)
            ->orderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Bulle, PR 3b — une copie de règle rangée dans un plan de période (jamais une règle du planning de saison, ni une
     * datée), par son identifiant ; null sinon. Lue sous les filtres du club et de la saison.
     */
    public function copyOfPeriod(string $id): ?Constraint
    {
        $copy = $this->createQueryBuilder('c')
            ->innerJoin(SchedulePlan::class, 'p', Join::WITH, 'p.id = c.schedulePlanId AND p.type <> :seasonPlan')
            ->andWhere('c.id = :id')
            ->andWhere('c.calendarEntryId IS NULL')
            ->setParameter('id', $id)
            ->setParameter('seasonPlan', SchedulePlanType::SEASON)
            ->getQuery()
            ->getOneOrNullResult();

        return $copy instanceof Constraint ? $copy : null;
    }

    /**
     * P2-38 — TOUTES les fermetures datées (`FACILITY`, portées par une entrée de calendrier)
     * du club+saison, quelle que soit l'entrée porteuse. C'est la source de la transversalité
     * des fermetures (service `PlanVenueClosures`) : une fermeture déclarée sur une entrée
     * s'applique à tout plan de période dont la fenêtre la recoupe. Le tri déterministe
     * (createdAt, id) fixe l'ordre des résumés quand plusieurs fermetures se recoupent.
     *
     * @return list<Constraint>
     */
    public function findDatedFacilityByClubSeason(string $clubId, string $seasonId): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.clubId = :clubId')
            ->andWhere('c.seasonId = :seasonId')
            ->andWhere('c.calendarEntryId IS NOT NULL')
            ->andWhere('c.family = :family')
            ->setParameter('clubId', $clubId)
            ->setParameter('seasonId', $seasonId)
            ->setParameter('family', ConstraintFamily::FACILITY)
            ->orderBy('c.createdAt', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
