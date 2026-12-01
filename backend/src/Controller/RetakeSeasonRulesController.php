<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Audience;
use App\Access\ClubFunction;
use App\Access\Module;
use App\Deletion\StructureDeletionGate;
use App\Entity\SchedulePlan;
use App\Enum\SchedulePlanType;
use App\Plans\PlanBirth;
use App\Service\SchedulePlanProvisioner;
use App\Service\WriteTargetSeasonResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * « Reprendre les règles du planning de saison » (lot 6, PR 8b) : les règles et les passerelles d'un plan de période
 * redeviennent celles du planning de saison en vigueur ({@see PlanBirth::retakeSeasonRules}) ; ses règles datées
 * restent, aucun autre planning ne change.
 *
 * Plan inconnu ou d'un autre club : le même 404 (le plan se cherche sous les filtres du club et de la saison). Planning
 * de saison : 422. Une génération ou un placement de matchs du club en cours : 409 `generation_in_progress`, rien
 * d'écrit (les verrous du club pris puis rendus, jamais ceux d'un autre). L'écriture tient les verrous des fenêtres du
 * club puis celui de la période, dans une seule transaction.
 */
#[AsController]
#[ClubFunction(module: Module::PLANNING, audience: Audience::MANAGER)]
final class RetakeSeasonRulesController extends AbstractController implements SeasonScopedWriteInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SchedulePlanProvisioner $schedulePlanProvisioner,
        private readonly StructureDeletionGate $clubLocks,
        private readonly WriteTargetSeasonResolver $writeTargetSeasonResolver,
        private readonly PlanBirth $planBirth,
    ) {}

    // SEC-13 — la cible est le plan nommé dans l'URL ; sa saison gouverne le garde « archivée ».
    public function writeTargetSeasonId(Request $request): ?string
    {
        $id = $request->attributes->get('id');

        return \is_string($id) ? $this->writeTargetSeasonResolver->ofSchedulePlan($id) : null;
    }

    #[Route('/api/schedule_plans/{id}/retake-season-rules', name: 'api_schedule_plan_retake_season_rules', methods: ['POST'])]
    public function __invoke(string $id): JsonResponse
    {
        try {
            $plan = $this->entityManager->getRepository(SchedulePlan::class)->findOneBy(['id' => $id]);
        } catch (Throwable) {
            $plan = null;
        }
        if (!$plan instanceof SchedulePlan) {
            return $this->json(['error' => 'Plan introuvable.'], Response::HTTP_NOT_FOUND);
        }
        if (SchedulePlanType::SEASON === $plan->getType()) {
            return $this->json(['error' => 'Le planning de saison ne reprend pas ses propres règles : ce geste vaut pour une période.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $retaken = ['rules' => 0, 'links' => 0];
        $this->clubLocks->underClubLocks((string) $plan->getClubId(), function () use ($plan, &$retaken): void {
            $retaken = $this->entityManager->wrapInTransaction(function () use ($plan): array {
                $this->schedulePlanProvisioner->lockClubWindows((string) $plan->getClubId(), $plan->getSeasonId());
                $entryId = $plan->getCalendarEntryId();
                if (\is_string($entryId)) {
                    $this->schedulePlanProvisioner->lockPlanScope($entryId);
                }
                $retaken = $this->planBirth->retakeSeasonRules($plan->getId());
                $this->entityManager->flush();

                return $retaken;
            });
        });

        return $this->json($retaken, Response::HTTP_OK);
    }
}
