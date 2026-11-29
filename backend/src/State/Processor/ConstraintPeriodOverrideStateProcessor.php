<?php

declare(strict_types=1);

namespace App\State\Processor;

use App\ApiResource\ConstraintPeriodOverrideResource;
use App\Dto\ConstraintPeriodOverrideInput;
use App\Entity\Constraint;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * La coche d'une copie de règle dans sa période (chantier « bulle », PR 3b, ADR-0008) : `PUT {isActive}` sur la copie,
 * que le fournisseur n'a servie que si elle est rangée dans un plan de période du club et de la saison de la requête
 * (sinon 404, la même réponse qu'une copie inconnue). Elle ne change que la coche ; le planning de saison n'est jamais
 * touché. La route ne crée ni ne supprime rien.
 *
 * @extends AbstractStateProcessor<Constraint, ConstraintPeriodOverrideInput, ConstraintPeriodOverrideResource>
 */
class ConstraintPeriodOverrideStateProcessor extends AbstractStateProcessor
{
    protected function getEntityClass(): string
    {
        return Constraint::class;
    }

    protected function createEntityFromInput(object $input): Constraint
    {
        throw new LogicException('La route des règles d\'une période ne crée rien : une copie naît avec son plan.');
    }

    /**
     * @param Constraint                    $entity
     * @param ConstraintPeriodOverrideInput $input
     */
    protected function updateEntityFromInput(object $entity, object $input): void
    {
        // Défense en profondeur : le fournisseur ne sert qu'une copie de période ; une règle du planning de saison ne se
        // coche jamais par ici.
        if (!$this->entityManager->getRepository(Constraint::class)->copyOfPeriod($entity->getId()) instanceof Constraint) {
            throw new NotFoundHttpException('Ressource introuvable.');
        }
        $entity->setIsActive($input->isActive);
    }

    /**
     * @param Constraint $entity
     */
    protected function mapEntityToOutput(object $entity): ConstraintPeriodOverrideResource
    {
        return ConstraintPeriodOverrideResource::fromEntity($entity);
    }
}
