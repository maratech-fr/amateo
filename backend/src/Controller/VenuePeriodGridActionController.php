<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Audience;
use App\Access\ClubFunction;
use App\Access\Module;
use App\Plans\SoclePlan;
use App\Service\VenuePeriodGrid;
use App\Service\WriteTargetSeasonResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Les deux ACTIONS de grille d'un gymnase pour UNE période, sur la ligne du gymnase dans le plan
 * (`POST /api/plan_venues/{id}/reset-grid|clear-grid`, lot 6, PR 8c), servies par le même contrôleur car
 * elles ne diffèrent que par le geste final :
 *  - `reset-grid` : vider PUIS recopier le modèle de saison (« reprendre la grille du planning de saison ») ;
 *  - `clear-grid` : vider seulement (« partir d'une grille vierge »).
 *
 * Ce sont des ACTIONS, pas des états : elles agissent à chaque appel, quel que soit le réglage de la ligne (une
 * écriture de la ligne ne touche jamais la grille).
 *
 * DESTRUCTIF et assumé : vider ou reprendre emporte les créneaux du gymnase pour cette période, donc leurs réservations
 * et les verrous qu'elles avaient matérialisés. C'est l'UI qui l'annonce avant.
 *
 * La ligne se lit bornée au club : celle d'un autre club répond le même 404 qu'une ligne inconnue, AVANT le 422
 * du planning de saison (sinon le refus dirait que la ligne existe ailleurs).
 */
#[AsController]
#[ClubFunction(module: Module::PLANNING, audience: Audience::MANAGER)]
final class VenuePeriodGridActionController extends AbstractController implements SeasonScopedWriteInterface
{
    use ResolvesCurrentClubTrait;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly EntityManagerInterface $entityManager,
        private readonly SoclePlan $soclePlan,
        private readonly VenuePeriodGrid $venuePeriodGrid,
        private readonly WriteTargetSeasonResolver $writeTargetSeasonResolver,
    ) {}

    /** SEC-13 — la saison de la ligne visée (dans l'URL), résolue hors filtres. */
    public function writeTargetSeasonId(Request $request): ?string
    {
        $id = $request->attributes->get('id');

        return \is_string($id) ? $this->writeTargetSeasonResolver->ofPlanVenue($id) : null;
    }

    public function __invoke(string $id): JsonResponse
    {
        // SQL hors filtre de saison (la ligne d'une période de la saison suivante se vise sans en-tête de saison), le club
        // en clause explicite (et sous la RLS) : la ligne d'un autre club est introuvable.
        $line = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT schedule_plan_id, venue_id FROM plan_venue WHERE id = :id AND club_id = :club',
            ['id' => $id, 'club' => $this->resolveCurrentClubId($this->requestStack)],
        );
        if (false === $line) {
            return $this->json(['error' => 'Ressource introuvable.'], Response::HTTP_NOT_FOUND);
        }
        $planId = (string) $line['schedule_plan_id'];
        $venueId = (string) $line['venue_id'];

        // Invariant fondateur n°1 : le planning de saison n'est JAMAIS modifié par une période. Visées sur lui, ces
        // actions videraient la grille du club.
        if ($this->soclePlan->isSeasonPlan($planId)) {
            return $this->json(['error' => 'La grille se règle sur une période, pas sur le planning de la saison.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ('reset_plan_venue_grid' === $this->requestStack->getCurrentRequest()?->attributes->get('_route')) {
            $this->venuePeriodGrid->resetFromSeason($planId, $venueId);
        } else {
            $this->venuePeriodGrid->clearInTransaction($planId, $venueId);
        }

        return $this->json(['schedulePlanId' => $planId, 'venueId' => $venueId], Response::HTTP_OK);
    }
}
