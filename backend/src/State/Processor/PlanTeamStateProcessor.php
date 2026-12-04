<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\PlanTeamResource;
use App\Deletion\StructureDeletionGate;
use App\Dto\PlanTeamInput;
use App\Entity\PlanTeam;
use App\Entity\User;
use App\Enum\AuditAction;
use App\Exception\UncheckImpactToConfirmException;
use App\Plans\TeamUncheck;
use App\Service\ManagementAccessGuard;
use App\Service\SeasonAccessGuard;
use App\Service\SeasonResolver;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * La case d'une équipe dans un plan, planning de saison compris (lot 6, PR 4) : un PUT partiel écrit cette ligne, et
 * elle seule — aucune case n'en écrit une autre (ADR-0008). Écriture par l'ORM : le cache des demandes du club suit.
 * La ligne d'un autre club répond le même 404 qu'une ligne inconnue (lue sous le filtre du club) ; une saison archivée
 * refuse (409).
 *
 * Lot 6, PR 8d — décocher retire, dans CE plan, ce que l'annonce de `GET …/uncheck-impact` dit retirer
 * ({@see TeamUncheck}) : sous les verrous du club, dans la transaction de la case, et seulement sur le jeton de
 * l'annonce lue dès qu'il y a quelque chose à retirer (sinon 409 `impact_to_confirm`, rien n'est écrit).
 *
 * @extends AbstractStateProcessor<PlanTeam, PlanTeamInput, PlanTeamResource>
 */
class PlanTeamStateProcessor extends AbstractStateProcessor
{
    public function __construct(
        EntityManagerInterface $entityManager,
        RequestStack $requestStack,
        SeasonResolver $seasonResolver,
        SeasonAccessGuard $seasonAccessGuard,
        ManagementAccessGuard $managementAccessGuard,
        private readonly StructureDeletionGate $deletionGate,
        private readonly TeamUncheck $teamUncheck,
    ) {
        parent::__construct($entityManager, $requestStack, $seasonResolver, $seasonAccessGuard, $managementAccessGuard);
    }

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

        if (!$current instanceof PlanTeam || false !== $input->participates || !$current->isParticipating()) {
            return $this->putAndRecord($input, $uriVariables, $clubId, $seasonId, $before);
        }

        // Décocher : la ligne d'un autre club et la saison archivée refusent avant toute annonce ni verrou.
        if ($current->getClubId() !== $clubId) {
            throw new NotFoundHttpException('Ressource introuvable.');
        }
        $this->seasonAccessGuard->assertWritable($this->requestStack->getCurrentRequest(), $current->getSeasonId());

        // Une génération en vol réimporterait ce qui part, d'où les verrous du club.
        $output = null;
        $this->deletionGate->underClubLocks($clubId, function () use ($current, $input, $uriVariables, $clubId, $seasonId, $before, &$output): void {
            $planId = $current->getSchedulePlanId();
            $teamId = $current->getTeamId();
            $impact = $this->teamUncheck->impact($planId, $teamId);
            $confirm = $this->requestStack->getCurrentRequest()?->query->get('confirm');
            if (TeamUncheck::removesSomething($impact) && (!\is_string($confirm) || !hash_equals($impact['confirmToken'], $confirm))) {
                throw new UncheckImpactToConfirmException($impact);
            }
            $output = $this->entityManager->wrapInTransaction(function () use ($planId, $teamId, $input, $uriVariables, $clubId, $seasonId, $before): PlanTeamResource {
                $this->teamUncheck->apply($planId, $teamId, $clubId);

                return $this->putAndRecord($input, $uriVariables, $clubId, $seasonId, $before);
            });
        });
        if (!$output instanceof PlanTeamResource) {
            throw new LogicException('Le décochage n\'a rien rendu.');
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

    /**
     * @param PlanTeamInput                                                                $input
     * @param array<string, mixed>                                                         $uriVariables
     * @param array{participates: bool, sessionsPerWeek: int, maxSessionsPerDay: int}|null $before
     */
    private function putAndRecord(object $input, array $uriVariables, ?string $clubId, ?string $seasonId, ?array $before): PlanTeamResource
    {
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

    /** @return array{participates: bool, sessionsPerWeek: int, maxSessionsPerDay: int} */
    private function settingsOf(PlanTeamResource $line): array
    {
        return ['participates' => $line->participates, 'sessionsPerWeek' => $line->sessionsPerWeek, 'maxSessionsPerDay' => $line->maxSessionsPerDay];
    }
}
