<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\PlanTeamResource;
use App\Dto\PlanTeamInput;
use App\Entity\PlanTeam;
use LogicException;

/**
 * La case d'une équipe dans un plan, planning de saison compris (lot 6, PR 4) : un PUT partiel écrit cette ligne, et
 * elle seule — aucune case n'en écrit une autre (ADR-0008). Écriture par l'ORM : le cache des demandes du club suit.
 * La ligne d'un autre club répond le même 404 qu'une ligne inconnue (lue sous le filtre du club) ; une saison archivée
 * refuse (409).
 *
 * @extends AbstractStateProcessor<PlanTeam, PlanTeamInput, PlanTeamResource>
 */
class PlanTeamStateProcessor extends AbstractStateProcessor
{
    protected function getEntityClass(): string
    {
        return PlanTeam::class;
    }

    /**
     * @param PlanTeamInput $input
     */
    protected function createEntityFromInput(object $input): PlanTeam
    {
        throw new LogicException('Une case d\'équipe naît avec son plan ou son équipe, jamais par l\'API.');
    }

    /**
     * @param PlanTeam      $entity
     * @param PlanTeamInput $input
     */
    protected function updateEntityFromInput(object $entity, object $input): void
    {
        $this->seasonAccessGuard->assertWritable($this->requestStack->getCurrentRequest(), $entity->getSeasonId());
        if (null !== $input->participates) {
            $entity->setParticipating($input->participates);
        }
        if (null !== $input->sessionsPerWeek) {
            $entity->setSessionsPerWeek($input->sessionsPerWeek);
        }
        if (null !== $input->maxSessionsPerDay) {
            $entity->setMaxSessionsPerDay($input->maxSessionsPerDay);
        }
    }

    /**
     * @param PlanTeam $entity
     */
    protected function mapEntityToOutput(object $entity): PlanTeamResource
    {
        return PlanTeamResource::fromEntity($entity);
    }
}
