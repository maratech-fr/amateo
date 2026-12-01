<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\PlanTeamResource;
use App\Dto\PlanTeamInput;
use App\Entity\PlanTeam;
use App\Entity\User;
use App\Enum\AuditAction;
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
     * RGPD — le réglage d'une équipe dans une PÉRIODE laisse UNE trace `grid.changed` sur la ligne, avec le réglage avant
     * (relevé en valeurs avant que le parent ne mute l'entité) et après ; ids et réglages seuls, jamais le nom.
     *
     * @param PlanTeamInput        $input
     * @param array<string, mixed> $uriVariables
     */
    protected function processPut(object $input, array $uriVariables, ?string $clubId, ?string $seasonId): object
    {
        $id = $uriVariables['id'] ?? null;
        $current = \is_string($id) ? $this->entityManager->find(PlanTeam::class, $id) : null;
        $before = $current instanceof PlanTeam ? $this->settingsOf(PlanTeamResource::fromEntity($current)) : null;

        $output = parent::processPut($input, $uriVariables, $clubId, $seasonId);

        if (null !== $before && !$this->soclePlanService()->isSeasonPlan($output->schedulePlanId)) {
            $actor = $this->actorSecurity?->getUser();
            $this->auditTrail?->record(
                AuditAction::GRID_CHANGED,
                $actor instanceof User ? $actor->getId() : null,
                $clubId,
                'PlanTeam',
                $output->id,
                ['teamId' => $output->teamId, 'schedulePlanId' => $output->schedulePlanId, 'before' => $before, 'after' => $this->settingsOf($output)],
            );
        }

        return $output;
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

    /** @return array{participates: bool, sessionsPerWeek: int, maxSessionsPerDay: int} */
    private function settingsOf(PlanTeamResource $line): array
    {
        return ['participates' => $line->participates, 'sessionsPerWeek' => $line->sessionsPerWeek, 'maxSessionsPerDay' => $line->maxSessionsPerDay];
    }
}
