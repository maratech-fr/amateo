<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\PlanTeamLinkResource;
use App\Dto\PlanTeamLinkInput;
use App\Entity\PlanTeamLink;
use App\Enum\RuleIntensity;
use LogicException;

/**
 * La case d'une passerelle dans un planning, planning de saison compris (lot 11) : un PUT partiel écrit sa coche et son
 * intensité, et cette ligne seule. Écriture par l'ORM : le cache des demandes du club suit. La case d'un autre club
 * répond le même 404 qu'une case inconnue (lue sous le filtre du club) ; une saison archivée refuse (409).
 *
 * @extends AbstractStateProcessor<PlanTeamLink, PlanTeamLinkInput, PlanTeamLinkResource>
 */
class PlanTeamLinkStateProcessor extends AbstractStateProcessor
{
    protected function getEntityClass(): string
    {
        return PlanTeamLink::class;
    }

    /**
     * @param PlanTeamLinkInput $input
     */
    protected function createEntityFromInput(object $input): PlanTeamLink
    {
        throw new LogicException('Une case de passerelle naît avec son planning ou sa passerelle, jamais par l\'API.');
    }

    /**
     * @param PlanTeamLink      $entity
     * @param PlanTeamLinkInput $input
     */
    protected function updateEntityFromInput(object $entity, object $input): void
    {
        $this->seasonAccessGuard->assertWritable($this->requestStack->getCurrentRequest(), $entity->getSeasonId());
        if (null !== $input->participates) {
            $entity->setParticipating($input->participates);
        }
        if (null !== $input->trainingIntensity) {
            $entity->setTrainingIntensity(RuleIntensity::from($input->trainingIntensity));
        }
    }

    /**
     * @param PlanTeamLink $entity
     */
    protected function mapEntityToOutput(object $entity): PlanTeamLinkResource
    {
        return PlanTeamLinkResource::fromEntity($entity);
    }
}
