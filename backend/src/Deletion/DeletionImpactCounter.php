<?php

declare(strict_types=1);

namespace App\Deletion;

use App\Entity\Coach;
use App\Entity\Competition;
use App\Entity\FederalTracking;
use App\Entity\Fixture;
use App\Entity\Team;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\CompetitionSource;
use App\Enum\FederalState;
use App\Enum\PlacementStatus;
use App\Service\DisablesTenantFilters;
use App\Service\TeamEngagementGuard;
use Doctrine\ORM\EntityManagerInterface;

/**
 * P3-16 — compte ce qu'une suppression emporterait, **sans rien modifier**.
 *
 * ⚑ Il ne connaît AUCUNE liste à lui : il parcourt le plan de {@see CascadePlan}, celui-là
 * même qu'`EntityCascadeDeleter` exécute. C'est tout l'objet du lot : avant, l'écran comptait
 * depuis son cache react-query et annonçait 2 ou 3 familles quand la cascade en emportait
 * dix — un gestionnaire confirmait une destruction qu'on ne lui avait jamais montrée.
 *
 * Filtres Doctrine désactivés comme dans le deleter (ils aliasent le nom de table, invalide
 * pour le mot réservé `constraint`) : la borne club+saison explicite de chaque étape EST la
 * frontière, RLS la double en base.
 */
final readonly class DeletionImpactCounter
{
    use DisablesTenantFilters;

    /**
     * Le match `e` est saisi ou validé dans FBI : sa ligne de suivi le dit et sa compétition est de source FBI — le
     * même stade que `FederalFollowUp::stageOf`, en DQL.
     */
    private const string ENTERED_IN_FBI = 'EXISTS (SELECT 1 FROM ' . FederalTracking::class . ' t, ' . Competition::class . ' c'
        . ' WHERE t.fixtureId = e.id AND c.id = e.competitionId AND c.source = :fbi AND t.state IN (:entered))';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TeamEngagementGuard $teamEngagementGuard,
        private TouchedPlans $touchedPlans,
    ) {}

    public function forTeam(Team $team): DeletionImpact
    {
        $target = new DeletionTarget($team->getId(), $team->getClubId(), $team->getSeasonId());
        // Le périmètre engagé refuse la suppression AVANT tout cascade
        // (`TeamStateProcessor::cascadeBeforeDelete`) : on l'annonce plutôt que de laisser
        // l'écran proposer un geste qui rendra 409.
        $engaged = $this->teamEngagementGuard->isEngaged($team->getId());

        return $this->build(
            CascadePlan::forTeam(),
            $target,
            blocked: $engaged,
            reason: $engaged ? 'Cette équipe joue en compétition : ses matchs sont engagés auprès de la fédération. Elle ne peut plus être supprimée.' : null,
            kind: 'team',
            placedFixtures: 0,
            declaredFixtures: 0,
        );
    }

    public function forVenue(Venue $venue): DeletionImpact
    {
        $target = new DeletionTarget($venue->getId(), $venue->getClubId(), $venue->getSeasonId());
        // PR4 « fermetures à la source » (décision fondateur 2026-10-22) — un gymnase qui porte au
        // moins un match est INDÉLÉBILE (le serveur le refusera, `VenueStateProcessor`) : on
        // l'annonce ici, même raison lisible, pour que l'écran grise le bouton plutôt que d'offrir
        // un geste qui finira en 422.
        $placedFixtures = $this->placedFixturesOnVenue($target);
        $blocked = $placedFixtures > 0;

        return $this->build(
            CascadePlan::forVenue(),
            $target,
            blocked: $blocked,
            reason: $blocked ? 'Ce gymnase accueille des matchs : le supprimer les laisserait sans salle. Retirez-les d\'abord, puis supprimez le gymnase.' : null,
            kind: 'venue',
            placedFixtures: $placedFixtures,
            declaredFixtures: $this->declaredFixturesOnVenue($target),
        );
    }

    public function forCoach(Coach $coach): DeletionImpact
    {
        $target = new DeletionTarget($coach->getId(), $coach->getClubId(), $coach->getSeasonId());

        return $this->build(
            CascadePlan::forCoach(),
            $target,
            blocked: false,
            reason: null,
            // Une séance ne meurt pas avec son coach, elle le perd (`ClearFieldStep`) : ses
            // plannings sont touchés quand même.
            kind: 'coach',
            placedFixtures: 0,
            declaredFixtures: 0,
        );
    }

    /**
     * Le CRÉNEAU de disponibilité. Deux différences avec les trois entités saison-scopées :
     * sa cible porte le triplet et la couche (ses enfants ne citent jamais son id), et il n'a
     * ni séance « en vigueur » propre ni match — le verrou HARD qu'il emporte est déjà une
     * ligne d'impact à part entière, la nommer deux fois n'aiderait personne.
     */
    public function forSlot(VenueTrainingSlot $slot): DeletionImpact
    {
        $this->disableTenantFilters($this->entityManager);
        $target = SlotDeletionTarget::of($slot);

        /** @var list<array{key: string, count: int, one: string, many: string}> $lines */
        $lines = [];
        foreach (CascadePlan::forSlot() as $step) {
            $label = $step->label();
            if (null === $label) {
                continue;
            }
            $count = $step->count($this->entityManager, $target);
            if (0 === $count) {
                continue;
            }
            $lines[] = ['key' => $label->key, 'count' => $count, 'one' => $label->one, 'many' => $label->many];
        }

        return new DeletionImpact(blocked: false, reason: null, lines: $lines, plans: [], placedFixtures: 0, declaredFixtures: 0);
    }

    /**
     * @param list<CascadeStep>      $steps
     * @param 'team'|'venue'|'coach' $kind
     */
    private function build(array $steps, DeletionTarget $target, bool $blocked, ?string $reason, string $kind, int $placedFixtures, int $declaredFixtures): DeletionImpact
    {
        $this->disableTenantFilters($this->entityManager);

        /** @var list<array{key: string, count: int, one: string, many: string}> $lines */
        $lines = [];
        foreach ($steps as $step) {
            $label = $step->label();
            if (null === $label) {
                continue; // étape délibérément silencieuse (cf. CascadeStep::label)
            }
            $count = $step->count($this->entityManager, $target);
            if (0 === $count) {
                continue; // ne jamais annoncer un dégât qui n'existe pas
            }
            $lines[] = ['key' => $label->key, 'count' => $count, 'one' => $label->one, 'many' => $label->many];
        }

        return new DeletionImpact($blocked, $reason, $lines, $this->touchedPlans->of($steps, $target, $kind), $placedFixtures, $declaredFixtures);
    }

    /**
     * P4-270 — les matchs DÉJÀ PLACÉS dans ce gymnase (stade placé, saisi ou validé : ceux
     * qui portent une salle). Depuis PR4 « fermetures à la source » un seul suffit à RENDRE LE
     * GYMNASE INDÉLÉBILE ({@see self::forVenue} : `blocked`), un match à domicile sans salle étant
     * rendu impossible. Sur-ensemble de `declaredFixtures`. Même patron que
     * {@see self::declaredFixturesOnVenue} : borne club+saison explicite, filtres Doctrine
     * désactivés dans ce compteur (RLS double en base).
     */
    private function placedFixturesOnVenue(DeletionTarget $target): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(Fixture::class, 'e')
            ->where('e.venueId = :venueId')
            ->andWhere('e.clubId = :clubId')
            ->andWhere('e.seasonId = :seasonId')
            ->andWhere('(e.placement = :placed OR ' . self::ENTERED_IN_FBI . ')')
            ->setParameter('venueId', $target->id)
            ->setParameter('clubId', $target->clubId)
            ->setParameter('seasonId', $target->seasonId)
            ->setParameter('placed', PlacementStatus::PLACED)
            ->setParameter('entered', [FederalState::SUBMITTED, FederalState::VALIDATED])
            ->setParameter('fbi', CompetitionSource::FBI)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** DOC-2 — les matchs déjà déposés à la fédération qui perdront cette salle. */
    private function declaredFixturesOnVenue(DeletionTarget $target): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(Fixture::class, 'e')
            ->where('e.venueId = :venueId')
            ->andWhere('e.clubId = :clubId')
            ->andWhere('e.seasonId = :seasonId')
            ->andWhere(self::ENTERED_IN_FBI)
            ->setParameter('venueId', $target->id)
            ->setParameter('clubId', $target->clubId)
            ->setParameter('seasonId', $target->seasonId)
            ->setParameter('entered', [FederalState::SUBMITTED, FederalState::VALIDATED])
            ->setParameter('fbi', CompetitionSource::FBI)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
