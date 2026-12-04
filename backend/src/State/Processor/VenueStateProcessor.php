<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\VenueResource;
use App\Deletion\DeletionImpactCounter;
use App\Deletion\StructureDeletionGate;
use App\Dto\VenueInput;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Entity\VenueTravelTime;
use App\Enum\TravelComputeScope;
use App\Message\ComputeTravelTimesMessage;
use App\Plans\PlanComposition;
use App\Service\ManagementAccessGuard;
use App\Service\SeasonAccessGuard;
use App\Service\SeasonResolver;
use App\Service\TravelComputeLock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends AbstractStateProcessor<Venue, VenueInput, VenueResource>
 */
class VenueStateProcessor extends AbstractStateProcessor
{
    private ?MessageBusInterface $messageBus = null;

    private ?TravelComputeLock $travelComputeLock = null;

    /**
     * Le club+saison dont la matrice de trajet doit être RE-CALCULÉE après le flush, posé par
     * {@see updateEntityFromInput} quand la position d'un gymnase a réellement changé (lot G) : la
     * position vit sur la ligne du gymnase de sa saison, seule cette saison est recalculée. Consommé et
     * remis à null par {@see afterPersist}. Jamais posé à la création (POST).
     *
     * @var array{0: string, 1: string}|null [club, saison]
     */
    private ?array $pendingTravelRecompute = null;

    public function __construct(
        EntityManagerInterface $entityManager,
        RequestStack $requestStack,
        SeasonResolver $seasonResolver,
        SeasonAccessGuard $seasonAccessGuard,
        ManagementAccessGuard $managementAccessGuard,
        private readonly PlanComposition $planComposition,
        private readonly StructureDeletionGate $deletionGate,
        private readonly DeletionImpactCounter $deletionImpactCounter,
    ) {
        parent::__construct($entityManager, $requestStack, $seasonResolver, $seasonAccessGuard, $managementAccessGuard);
    }

    #[Required]
    public function setTravelRecomputeDeps(MessageBusInterface $messageBus, TravelComputeLock $travelComputeLock): void
    {
        $this->messageBus = $messageBus;
        $this->travelComputeLock = $travelComputeLock;
    }

    /**
     * Lot 4, PR 3b — un gymnase créé reçoit sa ligne dans chaque plan de sa saison, planning de saison compris (lot 6,
     * PR 4), par la seule porte.
     *
     * @param VenueInput $input
     */
    protected function processPost(object $input, ?string $clubId, ?string $seasonId): object
    {
        $output = parent::processPost($input, $clubId, $seasonId);
        $resolvedSeasonId = $this->resolveSeasonId($clubId, $seasonId);
        if (null !== $resolvedSeasonId) {
            $this->planComposition->ensureLines($resolvedSeasonId);
        }

        return $output;
    }

    protected function getEntityClass(): string
    {
        return Venue::class;
    }

    /** Lot 6, PR 2 — la suppression tient les deux verrous du club, de la cascade à l'écriture ({@see StructureDeletionGate}). */
    protected function processDelete(array $uriVariables, ?string $clubId): void
    {
        $this->deletionGate->underClubLocks($clubId, fn () => parent::processDelete($uriVariables, $clubId));
    }

    /**
     * Lot 6, PR 2 — un gymnase qui accueille des matchs se supprime en confirmant l'annonce (jeton) : la cascade
     * dépointe tous ses matchs, qui redeviennent « à placer » (`FixtureVenueLossStep`).
     */
    protected function cascadeBeforeDelete(object $entity): void
    {
        if ($entity instanceof Venue) {
            $this->deletionGate->assertConfirmed($this->deletionImpactCounter->forVenue($entity));
            $this->cascadeDeleter?->purgeChildrenOfVenue($entity);
        }
    }

    /**
     * @param VenueInput $input
     */
    protected function createEntityFromInput(object $input): Venue
    {
        $entity = new Venue;
        $this->writePosition($entity, $input);
        if (null !== $input->name) {
            $entity->setName($input->name);
        }
        if (null !== $input->color) {
            $entity->setColor($input->color);
        }
        if (null !== $input->source) {
            $entity->setSource($input->source);
        }
        if (null !== $input->externalRef) {
            $entity->setExternalRef($input->externalRef);
        }
        if (null !== $input->canSplit) {
            $entity->setCanSplit($input->canSplit);
        }

        return $entity;
    }

    /**
     * @param Venue      $entity
     * @param VenueInput $input
     */
    protected function updateEntityFromInput(object $entity, object $input): void
    {
        // Lu AVANT toute mutation : c'est l'état d'origine du gymnase qui dit si on est sur une
        // transition « divisible » true→false (celle qui peut rendre des créneaux incohérents).
        $wasSplit = $entity->getCanSplit();
        // Lot G — la POSITION d'origine, pour détecter un vrai changement de coordonnées après coup.
        $oldLatitude = $entity->getLatitude();
        $oldLongitude = $entity->getLongitude();
        // Dissocier de la salle FFBB (`externalRef` vide) ramène le gymnase à l'état d'un gymnase qu'on
        // vient de créer : seul le nom reste. Seule la ligne de sa saison est vidée : le gymnase des autres
        // saisons garde son adresse. Une valeur fournie dans le même PUT l'emporte, juste après.
        if ('' === $input->externalRef) {
            $entity->setAddress(null);
            $entity->setLatitude(null);
            $entity->setLongitude(null);
        }
        if (null !== $input->name) {
            $entity->setName($input->name);
        }
        if (null !== $input->color) {
            $entity->setColor($input->color);
        }
        $this->writePosition($entity, $input);

        // Lot G — la position a-t-elle RÉELLEMENT changé ? (Nom/couleur/autre champ seul ⇒ non.) On
        // ne re-calcule que vers une position complète (les deux coordonnées posées). Le club+saison
        // est mémorisé ; le dispatch (sous garde matrice + verrou) part APRÈS le flush, dans
        // `afterPersist`.
        $newLatitude = $entity->getLatitude();
        $newLongitude = $entity->getLongitude();
        $coordsChanged = $oldLatitude !== $newLatitude || $oldLongitude !== $newLongitude;
        if ($coordsChanged && null !== $newLatitude && null !== $newLongitude) {
            $this->pendingTravelRecompute = [$entity->getClubId(), $entity->getSeasonId()];
        }
        // Une dissociation qui laisse le gymnase sans position efface ses temps de trajet dans sa saison,
        // saisies à la main comprises. Une position fournie dans le même PUT suit le chemin ci-dessus.
        if ('' === $input->externalRef && (null === $newLatitude || null === $newLongitude)) {
            $this->blankTravelTimesOf($entity);
        }
        if (null !== $input->source) {
            $entity->setSource($input->source);
        }
        if (null !== $input->externalRef) {
            $entity->setExternalRef('' === $input->externalRef ? null : $input->externalRef);
        }
        // canSplit was silently dropped on update → toggling "terrain divisible"
        // never persisted, so the per-slot capacity control never appeared and the
        // solver never split the court. A false value must persist (uncheck), so
        // guard on `null !==`, not truthiness.
        if (null !== $input->canSplit) {
            if ($wasSplit && false === $input->canSplit) {
                // La transition « divisible → non divisible » ne peut pas laisser derrière elle
                // des créneaux qui accueillent encore 2 équipes ou plus (incohérent). Refus (422)
                // sans confirmation, cascade avec.
                $this->guardSplitTransition($entity, $input->confirmSplitCascade);
            }
            $entity->setCanSplit($input->canSplit);
        }
    }

    /**
     * @param Venue $entity
     */
    protected function mapEntityToOutput(object $entity): VenueResource
    {
        return VenueResource::fromEntity($entity);
    }

    /**
     * Lot G — après le flush d'un PUT qui a DÉPLACÉ un gymnase (coordonnées changées, posé par
     * {@see updateEntityFromInput}), on relance le calcul ASYNCHRONE de la matrice de trajet de sa
     * saison — mais SEULEMENT si le club a DÉJÀ au moins une ligne de matrice pour cette saison (opt-in
     * respecté : jamais faire naître une matrice sur un simple déplacement). Les AUTO du couple impliquant ce
     * gymnase sont recalculés (nouvelles coordonnées ⇒ MISS du cache — indexé par coordonnées —, donc
     * appel IGN), les MANUAL préservés (garanti par l'autofill), les autres couples retombant sur le
     * cache. Un calcul déjà en cours ⇒ pas de redispatch (le handler échouerait sur le verrou tenu,
     * patron du contrôleur d'autofill). Aucune matrice / autre club / coordonnées inchangées ⇒ rien.
     */
    protected function afterPersist(object $entity): void
    {
        $pending = $this->pendingTravelRecompute;
        $this->pendingTravelRecompute = null;
        if (null === $pending || !$this->messageBus instanceof MessageBusInterface || !$this->travelComputeLock instanceof TravelComputeLock) {
            return;
        }
        [$clubId, $seasonId] = $pending;
        if ([] === $this->entityManager->getRepository(VenueTravelTime::class)->forSeason($clubId, $seasonId)) {
            return; // opt-in : pas de matrice ⇒ on n'en crée pas une sur un déplacement.
        }
        if ($this->travelComputeLock->isHeld($clubId)) {
            return;
        }
        $this->messageBus->dispatch(new ComputeTravelTimesMessage($clubId, $seasonId, TravelComputeScope::VENUE_MATRIX));
    }

    /**
     * Adresse et position d'un PUT ou d'un POST, posées sur la ligne du gymnase (null = inchangé). Une
     * adresse vide efface l'adresse (saisie manuelle des coordonnées, lot E : « Position saisie à la main »
     * sans adresse) ; sinon on pose l'adresse fournie.
     */
    private function writePosition(Venue $venue, VenueInput $input): void
    {
        if (null !== $input->latitude) {
            $venue->setLatitude($input->latitude);
        }
        if (null !== $input->longitude) {
            $venue->setLongitude($input->longitude);
        }
        if (null !== $input->address) {
            $venue->setAddress('' === trim($input->address) ? null : $input->address);
        }
    }

    /**
     * Vide les temps de trajet du gymnase dans sa saison sans les supprimer : {@see afterPersist} ne
     * recalcule que si la saison a au moins une ligne (opt-in), et « Annuler » ou une nouvelle adresse
     * doivent recalculer même quand ce gymnase portait les seules lignes de la saison. L'autofill remplit
     * une ligne vidée comme une colonne jamais renseignée (`VenueTravelTimeAutofillService::autofill`).
     */
    private function blankTravelTimesOf(Venue $venue): void
    {
        $repository = $this->entityManager->getRepository(VenueTravelTime::class);
        foreach ($repository->forSeason($venue->getClubId(), $venue->getSeasonId()) as $served) {
            if ($venue->getId() === $served['venueAId'] || $venue->getId() === $served['venueBId']) {
                $served['row']->setDrivingMinutes(null)->setDrivingSource(null)->setWalkingMinutes(null)->setWalkingSource(null);
            }
        }
    }

    /**
     * v2 cohérence canSplit — la garde INVERSE (poser capacité ≥ 2 sur un gymnase non divisible)
     * existe déjà côté créneau (VenueTrainingSlotStateProcessor::validateCapacityForVenue). Ici on
     * ferme le sens retour : rendre le gymnase indivisible alors que des créneaux y portent encore
     * une capacité ≥ 2. Toutes couches confondues (saison ET période : `findBy` par venueId ne
     * filtre pas sur `schedulePlanId`).
     *   - sans confirmation → 422, en NOMMANT les créneaux visés (jour + heure, aucun identifiant
     *     interne — cf. `PublicTextIsFreeOfInternalIdentifiersTest`) ;
     *   - avec confirmation (`VenueInput::confirmSplitCascade`) → cascade atomique déléguée à
     *     `EntityCascadeDeleter` : chaque créneau retombe à 1, perd son libellé, et voit ses
     *     réservations (+ verrous HARD matérialisés) vidées. Le planning se dira à régénérer : le
     *     seul write du gymnase déplace l'empreinte de structure (club+saison).
     */
    private function guardSplitTransition(Venue $venue, bool $confirmed): void
    {
        $overCapacity = array_values(array_filter(
            $this->entityManager->getRepository(VenueTrainingSlot::class)->findBy(['venueId' => $venue->getId()]),
            static fn (VenueTrainingSlot $slot): bool => $slot->getCapacity() >= 2,
        ));

        if ([] === $overCapacity) {
            return; // aucun créneau incohérent : décocher « divisible » passe librement
        }

        if (!$confirmed) {
            // `refuse()` construit une VRAIE liste de violations (le normaliseur d'ApiPlatform
            // reconstruit `detail`/`violations` DEPUIS elle — un message-chaîne nu y ressortirait
            // vide, et le toast du front, qui lit `detail`, n'afficherait rien).
            $this->refuse($this->splitCascadeMessage($venue, $overCapacity));
        }

        $this->cascadeDeleter?->clampSplitSlotsAndClearPins($overCapacity);
    }

    /**
     * @param list<VenueTrainingSlot> $overCapacity
     */
    private function splitCascadeMessage(Venue $venue, array $overCapacity): string
    {
        $days = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];
        $creneaux = implode(', ', array_map(
            static fn (VenueTrainingSlot $slot): string => ($days[$slot->getDayOfWeek()] ?? 'jour ' . $slot->getDayOfWeek()) . ' ' . $slot->getStartTime()->format('H:i'),
            $overCapacity,
        ));

        return \sprintf(
            'Le gymnase « %s » ne peut pas devenir indivisible : des créneaux y accueillent encore 2 équipes ou plus (%s). Confirmez pour les ramener à 1 équipe et vider leurs réservations, ou laissez « terrain divisible » coché.',
            $venue->getName(),
            $creneaux,
        );
    }
}
