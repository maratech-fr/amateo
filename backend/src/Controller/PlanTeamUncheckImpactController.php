<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Audience;
use App\Access\ClubFunction;
use App\Access\Module;
use App\Entity\PlanTeam;
use App\Plans\TeamUncheck;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * Lot 6, PR 8d — l'annonce de « Décocher » une équipe d'un planning, calculée par le serveur ({@see TeamUncheck}) : ce
 * qui la concerne dans CE planning, ce qui en sera retiré, ce qui dormira, et le jeton que le décochage exige dès qu'une
 * ligne retire quelque chose. Lecture seule, lue par un Membre aussi. La ligne d'un autre club répond le même 404 qu'une
 * ligne inconnue (lue sous RLS et le filtre du club, puis vérifiée contre le club courant).
 */
#[ClubFunction(module: Module::PLANNING, audience: Audience::MEMBER)]
final class PlanTeamUncheckImpactController extends AbstractController
{
    use ResolvesCurrentClubTrait;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly TeamUncheck $teamUncheck,
    ) {}

    #[Route('/api/plan_teams/{id}/uncheck-impact', name: 'api_plan_team_uncheck_impact', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): JsonResponse
    {
        $line = $this->entityManager->find(PlanTeam::class, $id);
        $clubId = $this->resolveCurrentClubId($this->requestStack);
        if (!$line instanceof PlanTeam || null === $clubId || $line->getClubId() !== $clubId) {
            return $this->json(['error' => 'Ressource introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->teamUncheck->impact($line->getSchedulePlanId(), $line->getTeamId()));
    }
}
