<?php

declare(strict_types=1);

namespace App\State\Provider;

use App\Entity\SchedulePlan;
use App\Plans\SoclePlan;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Le planning qu'une lecture nomme (`?schedulePlanId=`), planning de saison compris (lot 6, PR 8c) : absent ou vide,
 * 422 « Le planning visé est obligatoire. » ; mal formé, 400 ; inconnu ou d'un autre club, 404. Le plan se cherche sous
 * les filtres Doctrine du club et de la saison : un plan d'ailleurs répond comme un plan inconnu, jamais une liste vide.
 */
trait ReadsRequestedPlanTrait
{
    private function requestedPlan(?Request $request, EntityManagerInterface $entityManager): string
    {
        $planId = $request?->query->get('schedulePlanId');
        if (null === $planId || '' === $planId) {
            throw new UnprocessableEntityHttpException(SoclePlan::PLAN_REQUIRED);
        }
        if (!Uuid::isValid((string) $planId)) {
            throw new BadRequestHttpException('Le paramètre "schedulePlanId" doit être un UUID.');
        }
        if (!$entityManager->getRepository(SchedulePlan::class)->findOneBy(['id' => $planId]) instanceof SchedulePlan) {
            throw new NotFoundHttpException('Ressource introuvable.');
        }

        return $planId;
    }
}
