<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\PlanVenueResource;
use App\Controller\VenuePeriodGridActionController;
use App\Dto\PlanVenueInput;
use App\Entity\PlanVenue;
use LogicException;

/**
 * La case d'un gymnase dans un plan, planning de saison compris (lot 6, PR 4) : un PUT partiel écrit cette ligne, et
 * elle seule — aucune case n'en écrit une autre (ADR-0008). La fermeture levée et le masque de jours sont des réglages
 * de période : sur le planning de saison, 422. Écriture par l'ORM : le cache des demandes du club suit. La ligne d'un
 * autre club répond le même 404 qu'une ligne inconnue (lue sous le filtre du club) ; une saison archivée refuse (409).
 *
 * Ce PUT ne touche pas la grille de la période : les gestes qui la vident ou la reprennent sont les actions
 * `reset-grid` et `clear-grid` de la ligne ({@see VenuePeriodGridActionController}).
 *
 * @extends AbstractStateProcessor<PlanVenue, PlanVenueInput, PlanVenueResource>
 */
class PlanVenueStateProcessor extends AbstractStateProcessor
{
    protected function getEntityClass(): string
    {
        return PlanVenue::class;
    }

    /**
     * @param PlanVenueInput $input
     */
    protected function createEntityFromInput(object $input): PlanVenue
    {
        throw new LogicException('Une case de gymnase naît avec son plan ou son gymnase, jamais par l\'API.');
    }

    /**
     * @param PlanVenue      $entity
     * @param PlanVenueInput $input
     */
    protected function updateEntityFromInput(object $entity, object $input): void
    {
        $this->seasonAccessGuard->assertWritable($this->requestStack->getCurrentRequest(), $entity->getSeasonId());
        if ((null !== $input->closureLifted || $input->sentDayOverrides()) && $this->soclePlanService()->isSeasonPlan($entity->getSchedulePlanId())) {
            $this->refuse('La fermeture et le masque de jours se règlent dans un planning de période, pas dans le planning de saison.');
        }
        if (null !== $input->participates) {
            $entity->setParticipating($input->participates);
        }
        if (null !== $input->closureLifted) {
            $entity->setClosureLifted($input->closureLifted);
        }
        if ($input->sentDayOverrides()) {
            $mask = $input->getDayOverrides();
            $normalized = [];
            foreach ($mask ?? [] as $day => $state) {
                $normalized[(int) $day] = (string) $state;
            }
            $entity->setDayOverrides([] === $normalized ? null : $normalized);
        }
    }

    /**
     * @param PlanVenue $entity
     */
    protected function mapEntityToOutput(object $entity): PlanVenueResource
    {
        return PlanVenueResource::fromEntity($entity);
    }
}
