<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\VenueTrainingSlotResource;
use App\Deletion\DeletionImpactCounter;
use App\Deletion\StructureDeletionGate;
use App\Dto\VenueTrainingSlotInput;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueTrainingSlot;
use App\Enum\AuditAction;
use App\Service\ManagementAccessGuard;
use App\Service\SeasonAccessGuard;
use App\Service\SeasonResolver;
use App\Service\VenueGridConflict;
use App\Service\VenueGridOverlap;
use App\Support\WeeklySlot;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @extends AbstractStateProcessor<VenueTrainingSlot, VenueTrainingSlotInput, VenueTrainingSlotResource>
 */
class VenueTrainingSlotStateProcessor extends AbstractStateProcessor
{
    use AssertsSchedulePlanExistsTrait;

    public function __construct(
        EntityManagerInterface $entityManager,
        RequestStack $requestStack,
        SeasonResolver $seasonResolver,
        SeasonAccessGuard $seasonAccessGuard,
        ManagementAccessGuard $managementAccessGuard,
        private readonly VenueGridOverlap $gridOverlap,
        private readonly StructureDeletionGate $deletionGate,
        private readonly DeletionImpactCounter $deletionImpactCounter,
    ) {
        parent::__construct($entityManager, $requestStack, $seasonResolver, $seasonAccessGuard, $managementAccessGuard);
    }

    protected function getEntityClass(): string
    {
        return VenueTrainingSlot::class;
    }

    /** Lot 6, Restes — la suppression tient les deux verrous du club, de la cascade à l'écriture ({@see StructureDeletionGate}). */
    protected function processDelete(array $uriVariables, ?string $clubId): void
    {
        $this->deletionGate->underClubLocks($clubId, fn () => parent::processDelete($uriVariables, $clubId));
    }

    /**
     * Lot 6, Restes — un créneau qui porte une séance verrouillée se supprime en confirmant l'annonce (jeton) : la cascade
     * la retire de toutes les versions de son plan, celle en vigueur comprise.
     */
    protected function cascadeBeforeDelete(object $entity): void
    {
        if ($entity instanceof VenueTrainingSlot) {
            $this->deletionGate->assertConfirmed($this->deletionImpactCounter->forSlot($entity));
            $this->cascadeDeleter?->purgeChildrenOfSlot($entity);
        }
    }

    /**
     * @param VenueTrainingSlotInput $input
     */

    /**
     * Le flush a lieu dans le socle : la violation de FK d'une suppression de plan
     * CONCURRENTE ne peut être rattrapée qu'ici, autour de l'appel parent.
     *
     * @param VenueTrainingSlotInput $input
     */
    protected function processPost(object $input, ?string $clubId, ?string $seasonId): object
    {
        /** @var VenueTrainingSlotResource $output */
        $output = $this->rejectingConcurrentPlanDeletion(fn (): object => parent::processPost($input, $clubId, $seasonId));

        // RGPD — création d'un créneau de grille : trace `grid.changed`, pas d'état antérieur.
        $this->recordGridChanged($clubId, $output, before: null);

        return $output;
    }

    /**
     * @param array<string, mixed>   $uriVariables
     * @param VenueTrainingSlotInput $input
     */
    protected function processPut(object $input, array $uriVariables, ?string $clubId, ?string $seasonId): object
    {
        // P4-44 — le triplet AVANT modification, capturé en valeurs (pas en référence :
        // l'entité gérée sera mutée par le parent, et un clone tardif rendrait le
        // nouveau triplet). Les réservations désignent leur créneau par ce triplet :
        // sans ce relevé, corriger un horaire les laissait sur un horaire mort — que
        // le moteur place quand même, en silence, sur le socle.
        $id = $uriVariables['id'] ?? null;
        $before = \is_string($id) ? $this->entityManager->getRepository(VenueTrainingSlot::class)->find($id) : null;
        $snapshot = $before instanceof VenueTrainingSlot
            ? (new VenueTrainingSlot)
                ->setClubId($before->getClubId())->setSeasonId($before->getSeasonId())
                ->setVenueId($before->getVenueId())->setDayOfWeek($before->getDayOfWeek())
                ->setStartTime($before->getStartTime())->setDurationMinutes($before->getDurationMinutes())
                ->setSchedulePlanId($before->getSchedulePlanId())
            : null;

        $output = $this->rejectingConcurrentPlanDeletion(fn (): object => parent::processPut($input, $uriVariables, $clubId, $seasonId));

        if ($snapshot instanceof VenueTrainingSlot) {
            // `$before` est l'entité GÉRÉE : le parent vient de la muter, elle porte donc
            // déjà le nouveau triplet. C'est bien (avant → après) qu'on passe.
            $this->cascadeDeleter?->moveChildrenOfSlot($snapshot, $before);
        }

        // RGPD — édition d'un créneau de grille : trace `grid.changed` avec le jour/heure
        // AVANT (relevé dans le snapshot pré-mutation) et APRÈS (la ressource de sortie).
        $this->recordGridChanged(
            $clubId,
            $output,
            before: $snapshot instanceof VenueTrainingSlot
                ? ['dayOfWeek' => $snapshot->getDayOfWeek(), 'startTime' => $snapshot->getStartTime()->format('H:i')]
                : null,
        );

        return $output;
    }

    protected function createEntityFromInput(object $input): VenueTrainingSlot
    {
        $entity = new VenueTrainingSlot;
        // La grille du planning nommé, planning de saison compris — posé à la création seulement : un créneau ne
        // migre jamais d'un planning à l'autre.
        $planId = $this->requiredPlan($input->schedulePlanId);
        $this->assertSchedulePlanExists($this->entityManager, $planId);
        $entity->setSchedulePlanId($planId);
        if (null !== $input->venueId) {
            $entity->setVenueId($input->venueId);
        }
        if (null !== $input->dayOfWeek) {
            $entity->setDayOfWeek($input->dayOfWeek);
        }
        if (null !== $input->startTime) {
            $entity->setStartTime(new DateTimeImmutable($input->startTime));
        }
        if (null !== $input->durationMinutes) {
            $entity->setDurationMinutes($input->durationMinutes);
        }
        if (null !== $input->capacity) {
            $entity->setCapacity($input->capacity);
        }
        // Posé inconditionnellement (contrairement aux autres champs en « null = ne pas toucher ») :
        // l'ABSENCE de libellé EST un état voulu — « ce créneau n'est plus un groupe ». Le triplet
        // du PUT décrit l'état final. Normalisé (trim, chaîne vide → null) une seule fois ici.
        $entity->setGroupLabel($this->normalizeGroupLabel($input->groupLabel));

        $this->validateEndsWithinDay($entity);
        $this->validateCapacityForVenue($entity);
        $this->validateGroupLabelBelongsToSeason($entity);
        $this->validateGroupLabel($entity);
        $this->validateNoOverlap($entity);

        return $entity;
    }

    /**
     * @param VenueTrainingSlot      $entity
     * @param VenueTrainingSlotInput $input
     */
    protected function updateEntityFromInput(object $entity, object $input): void
    {
        if (null !== $input->venueId) {
            $entity->setVenueId($input->venueId);
        }
        if (null !== $input->dayOfWeek) {
            $entity->setDayOfWeek($input->dayOfWeek);
        }
        if (null !== $input->startTime) {
            $entity->setStartTime(new DateTimeImmutable($input->startTime));
        }
        if (null !== $input->durationMinutes) {
            $entity->setDurationMinutes($input->durationMinutes);
        }
        if (null !== $input->capacity) {
            $entity->setCapacity($input->capacity);
        }
        // Voir createEntityFromInput : posé inconditionnellement, l'absence de libellé est un
        // état voulu. Normalisation (trim, vide → null) au même endroit.
        $entity->setGroupLabel($this->normalizeGroupLabel($input->groupLabel));

        $this->validateEndsWithinDay($entity);
        $this->validateCapacityForVenue($entity);
        $this->validateGroupLabelBelongsToSeason($entity);
        $this->validateGroupLabel($entity);
        $this->validateNoOverlap($entity);
    }

    /**
     * @param VenueTrainingSlot $entity
     */
    protected function mapEntityToOutput(object $entity): VenueTrainingSlotResource
    {
        return VenueTrainingSlotResource::fromEntity($entity);
    }

    /**
     * RGPD — écrit UNE ligne `grid.changed` pour un créneau de grille (création ou édition). Details
     * sans PII : id du gymnase, planning du créneau, jour/heure avant/après.
     *
     * @param array{dayOfWeek: int, startTime: string}|null $before
     */
    private function recordGridChanged(?string $clubId, VenueTrainingSlotResource $output, ?array $before): void
    {
        $actor = $this->actorSecurity?->getUser();
        $this->auditTrail?->record(
            AuditAction::GRID_CHANGED,
            $actor instanceof User ? $actor->getId() : null,
            $clubId,
            'VenueTrainingSlot',
            $output->id,
            [
                'venueId' => $output->venueId,
                'schedulePlanId' => $output->schedulePlanId,
                'before' => $before,
                'after' => ['dayOfWeek' => $output->dayOfWeek, 'startTime' => $output->startTime->format('H:i')],
            ],
        );
    }

    /**
     * Un créneau doit finir dans SA journée (P4-61).
     *
     * `VenueTrainingSlotInput` ne porte qu'un `Range(min: 15)` sur la durée : aucune borne de
     * fin de journée. `22:45 + 150 min` était donc accepté, persisté, et ressortait
     * **« 25:15 »** partout où une fin d'horaire s'affiche — `_format_time` côté engine fait
     * un `divmod` sans modulo 24 h, et ne s'en plaint pas.
     *
     * Le geste est fermé côté front depuis P4-37 (`slotPlacementError`), mais un import, un
     * script ou un appel direct passait toujours : l'invariant n'était gardé nulle part où il
     * doit l'être. C'est ce que ferme cette méthode.
     *
     * ⚠ La borne est **minuit**, pas la fin de la grille de saisie : un créneau du soir
     * (22:00–23:30) est légitime et doit rester acceptable. Même règle que le front.
     *
     * ⚠ On ne pose délibérément **aucune durée maximale** : elle serait arbitraire (2h30 est
     * ce que la liste OFFRE, pas ce que le métier interdit) et rendrait l'API plus stricte
     * que la réalité — un stage, un tournoi. La borne de journée suffit à fermer le trou.
     */
    private function validateEndsWithinDay(VenueTrainingSlot $entity): void
    {
        // `minutesOf` plutôt qu'un second calcul : `validateNoOverlap` lit déjà l'heure de
        // début par ce chemin, et deux façons de convertir la même valeur finissent par
        // diverger — c'est le motif de duplication que P4-37 a soldé côté front.
        if ($this->minutesOf($entity) + $entity->getDurationMinutes() > WeeklySlot::MINUTES_PER_DAY) {
            $this->refuse('Un créneau doit se terminer dans sa journée : celui-ci déborderait après minuit.');
        }
    }

    private function validateCapacityForVenue(VenueTrainingSlot $entity): void
    {
        if ($entity->getCapacity() <= 1) {
            return;
        }

        $venue = $this->entityManager->find(Venue::class, $entity->getVenueId());

        if ($venue instanceof Venue && false === $venue->getCanSplit()) {
            $this->refuse('Un créneau ne peut accueillir 2 équipes ou plus que si le gymnase est déclaré divisible : cochez « terrain divisible » dans l\'étape Gymnases, ou laissez la capacité à 1.');
        }
    }

    /**
     * Le libellé de groupe (« CEC3 ») appartient au planning de SAISON : c'est là qu'une
     * mutualisation se nomme, et la période hérite de son modèle sans libellé propre (la copie
     * l'émet NULL, PlanBirth::copy). Un créneau d'un plan de
     * période (c'est la nature du plan qui le dit, lot 4) ne peut donc pas en porter un — ni à la
     * création ni à l'édition. On refuse plutôt que d'accepter un libellé que l'écran et l'export
     * montreraient pour une période sans que personne l'ait voulu. Vérifié AVANT la garde de
     * capacité (validateGroupLabel) pour que le motif renvoyé soit bien celui-ci.
     */
    private function validateGroupLabelBelongsToSeason(VenueTrainingSlot $entity): void
    {
        if (null !== $entity->getGroupLabel() && !$this->soclePlanService()->isSeasonPlan($entity->getSchedulePlanId())) {
            $this->refuse('Le libellé de groupe appartient au planning de saison.');
        }
    }

    /**
     * Un libellé de groupe (« CEC3 ») NOMME une mutualisation : deux équipes sur le même créneau.
     * Le poser sur un créneau qui n'accueille qu'une équipe (capacité < 2) n'a pas de sens —
     * il n'y a personne avec qui fusionner. On refuse plutôt que d'accepter un état incohérent.
     * Même patron que validateCapacityForVenue (garde métier, 422 au processeur).
     */
    private function validateGroupLabel(VenueTrainingSlot $entity): void
    {
        if (null !== $entity->getGroupLabel() && $entity->getCapacity() < 2) {
            $this->refuse('Un libellé de groupe suppose au moins deux équipes sur le créneau : augmentez la capacité à 2 ou retirez le libellé.');
        }
    }

    /** Trim, et la chaîne vide (ou blanche) devient null : « pas de libellé » a une seule forme en base. */
    private function normalizeGroupLabel(?string $label): ?string
    {
        if (null === $label) {
            return null;
        }

        $trimmed = trim($label);

        return '' === $trimmed ? null : $trimmed;
    }

    /**
     * Two slots of the SAME gym may never share any time on the same weekday —
     * divisibility is a within-slot capacity, not a licence to stack slots — and a slot
     * never shares time with an occupancy of the same gym either. The wizard guards this
     * client-side too; this is the server backstop. Replayed on EVERY edit, even of the
     * capacity alone: a slot already covered by an occupancy (born of a copy) is refused.
     *
     * Deux créneaux de PLANS DIFFÉRENTS ne sont jamais servis ensemble, donc ne peuvent
     * pas se télescoper — y compris un créneau de saison face à la COPIE qu'une période
     * en détient (#8) : la règle ne compare que la MÊME couche (`VenueGridOverlap`).
     */
    private function validateNoOverlap(VenueTrainingSlot $entity): void
    {
        $conflict = $this->gridOverlap->firstConflict(
            $entity->getVenueId(),
            $entity->getDayOfWeek(),
            $this->minutesOf($entity),
            $entity->getDurationMinutes(),
            $entity->getSchedulePlanId(),
            exceptSlotId: $entity->getId(),
        );
        if ($conflict instanceof VenueGridConflict) {
            $this->refuse($conflict->message(VenueGridConflict::SLOT));
        }
    }

    private function minutesOf(VenueTrainingSlot $slot): int
    {
        return WeeklySlot::minutesOf($slot->getStartTime());
    }
}
