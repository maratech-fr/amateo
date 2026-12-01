<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\Entity\SchedulePlan;
use App\Plans\SoclePlan;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Refuse une ancre `schedulePlanId` qui ne désigne aucun plan (P4-30).
 *
 * Avant la FK, une ancre inventée créait une ligne ORPHELINE en silence :
 * jamais lue, jamais nettoyée. Depuis
 * la FK, la même requête remonterait une
 * `ForeignKeyConstraintViolationException` — donc un **500** sur une saisie
 * simplement invalide. Ni l'un ni l'autre n'est acceptable : c'est un 422.
 *
 * Le planning visé se nomme toujours, planning de saison compris (lot 6, PR 8c) : {@see requiredPlan} refuse un plan
 * nul, puis l'ancre se vérifie ici. `findOneBy`, jamais `find` : un plan déjà en mémoire serait rendu sans passer
 * par le filtre du club.
 *
 * Le filtre tenant scope déjà la lecture au club courant : un plan d'un AUTRE
 * club est donc introuvable ici et se solde par le même 422, sans révéler qu'il
 * existe ailleurs.
 */
trait AssertsSchedulePlanExistsTrait
{
    /**
     * Le filet de la COURSE, complément indispensable du contrôle ci-dessous.
     *
     * `assertSchedulePlanExists` est un check-then-insert : entre son SELECT et le
     * flush, une autre requête peut supprimer le plan (suppression de période, ou
     * `OverlayManager::deletePeriodPlanForEntry(force: true)` déclenché par une
     * validation/réouverture du plan de saison). La FK remonterait alors une
     * `ForeignKeyConstraintViolationException` que personne n'attrape → 500 opaque,
     * là où avant la FK la ligne s'écrivait simplement.
     *
     * On ne prend PAS de verrou : le résultat utile est le même 422 que si le plan
     * avait déjà disparu au moment du contrôle, et sérialiser toute écriture ancrée
     * sur le verrou de cycle de vie des plans coûterait plus que le cas ne le vaut.
     *
     * @template T
     *
     * @param callable(): T $write
     *
     * @return T
     */
    private function rejectingConcurrentPlanDeletion(callable $write): mixed
    {
        try {
            return $write();
        } catch (ForeignKeyConstraintViolationException $e) {
            throw new UnprocessableEntityHttpException('Ce planning n\'existe plus — rechargez la page.', $e);
        }
    }

    /**
     * Le planning qu'une écriture nomme, planning de saison compris (lot 6, PR 8c) : nul ou absent, 422 « Le planning
     * visé est obligatoire. » ; rien n'est écrit. Son existence dans le club se contrôle ensuite ({@see assertSchedulePlanExists}).
     */
    private function requiredPlan(?string $requested): string
    {
        if (null === $requested || '' === $requested) {
            throw new UnprocessableEntityHttpException(SoclePlan::PLAN_REQUIRED);
        }

        return $requested;
    }

    private function assertSchedulePlanExists(EntityManagerInterface $entityManager, string $schedulePlanId): void
    {
        // PRÉSENT-MAIS-VIDE. `Assert\Uuid` laisse passer la chaîne
        // vide (le validateur Symfony sort immédiatement dessus), et `find('')`
        // enverrait `WHERE id = ''` contre une PK `uuid` native → 22P02, soit
        // exactement le 500 que ce garde existe pour supprimer.
        if ('' === $schedulePlanId) {
            throw new UnprocessableEntityHttpException('Ce planning n\'existe plus — rechargez la page.');
        }

        if (!$entityManager->getRepository(SchedulePlan::class)->findOneBy(['id' => $schedulePlanId]) instanceof SchedulePlan) {
            throw new UnprocessableEntityHttpException('Ce planning n\'existe plus — rechargez la page.');
        }
    }
}
