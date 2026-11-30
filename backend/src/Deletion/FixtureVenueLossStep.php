<?php

declare(strict_types=1);

namespace App\Deletion;

use App\Entity\Fixture;
use App\Service\FixtureVenueLossMarker;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lot 6, PR 2 (ADR-0008, décision 4) — le gymnase supprimé emporte la salle de TOUS ses matchs : chaque match qui le
 * désigne, quel que soit son stade (placé, saisi, validé, joué, importé non placé), redevient « à placer » par
 * {@see FixtureVenueLossMarker::markWith} — salle vidée, raison `venue_lost`, date et heure gardées, suivi fédéral « à
 * saisir ». Aucun match ne disparaît, aucun ne garde la salle supprimée (un match à domicile placé sans salle est un état
 * refusé). Même bascule que la validation d'un planning.
 */
final readonly class FixtureVenueLossStep implements CascadeStep
{
    /** La clé de la ligne d'annonce ; son compte est aussi `DeletionImpact::$placedFixtures`. */
    public const string KEY = 'venue_fixture';

    public function __construct(private ImpactLabel $label) {}

    public function label(): ImpactLabel
    {
        return $this->label;
    }

    public function count(EntityManagerInterface $entityManager, DeletionTarget $target): int
    {
        return \count($this->fixtureIdsOnVenue($entityManager, $target));
    }

    public function execute(EntityManagerInterface $entityManager, DeletionTarget $target): void
    {
        FixtureVenueLossMarker::markWith($entityManager, $this->fixtureIdsOnVenue($entityManager, $target));
    }

    /** @return list<string> */
    private function fixtureIdsOnVenue(EntityManagerInterface $entityManager, DeletionTarget $target): array
    {
        /** @var list<string> $ids */
        $ids = $entityManager->createQueryBuilder()
            ->select('f.id')
            ->from(Fixture::class, 'f')
            ->where('f.venueId = :venueId')
            ->andWhere('f.clubId = :clubId')
            ->andWhere('f.seasonId = :seasonId')
            ->setParameter('venueId', $target->id)
            ->setParameter('clubId', $target->clubId)
            ->setParameter('seasonId', $target->seasonId)
            ->getQuery()
            ->getSingleColumnResult();

        return $ids;
    }
}
