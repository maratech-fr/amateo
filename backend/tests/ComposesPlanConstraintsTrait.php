<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Constraint;
use App\Plans\PlanBirth;
use App\Plans\PlanComposition;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Assert;

/**
 * Les règles d'un plan de période vues d'un décor de test. Chantier « bulle », PR 3b (ADR-0008) : une période porte sa
 * COPIE de chaque règle permanente en vigueur à sa naissance ({@see PlanBirth}), à la coche du défaut de sa nature ;
 * `copied_from_id` nomme la règle d'origine. La « ligne » d'une règle dans un plan est désormais sa copie, sa coche
 * `is_active`.
 *
 * Un décor qui crée une contrainte à la main rejoue ce que ferait un créateur de l'application : il appelle la porte
 * des lignes. Les lectures et les écritures de décor passent par SQL sur les colonnes du contrat.
 */
trait ComposesPlanConstraintsTrait
{
    /** Pose les lignes qui manquent dans chaque plan de la saison, comme le fait chaque créateur de contrainte. */
    private function layRuleLines(string $seasonId): void
    {
        static::getContainer()->get(PlanComposition::class)->ensureLines($seasonId);
        static::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    /** La coche de la copie d'une règle dans un plan, relue en base, ou `null` si le plan n'en porte pas de copie. */
    private function ruleLineRow(string $planId, string $constraintId): ?bool
    {
        // `fetchOne` rend `false` pour une ligne absente ET pour `is_active = false` : la colonne vient en liste.
        $active = static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchFirstColumn(
            'SELECT is_active FROM "constraint" WHERE schedule_plan_id = ? AND copied_from_id = ?',
            [$planId, $constraintId],
        );

        return [] === $active ? null : (bool) $active[0];
    }

    /** Le décor coche ou décoche la copie d'une règle dans un plan, comme le gestionnaire ; la copie doit exister. */
    private function setRuleLine(string $planId, string $constraintId, bool $applies): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->flush();
        $updated = $em->getConnection()->executeStatement(
            'UPDATE "constraint" SET is_active = ? WHERE schedule_plan_id = ? AND copied_from_id = ?',
            [$applies ? 'true' : 'false', $planId, $constraintId],
        );
        Assert::assertSame(1, $updated, 'le plan porte la copie de la règle');
        $em->clear();
    }

    /**
     * La coche de la copie d'une règle dans un plan de période. Une règle créée après la naissance du plan n'y a pas de
     * copie : le décor la lui donne comme la conversion d'une base d'avant ({@see PlanBirth::copyRuleInto}), à la
     * coche donnée.
     */
    private function setRuleCopy(string $planId, string $constraintId, bool $isActive): Constraint
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->flush();
        $copy = $em->getRepository(Constraint::class)->findOneBy(['schedulePlanId' => $planId, 'copiedFromId' => $constraintId]);
        if (!$copy instanceof Constraint) {
            $source = $em->find(Constraint::class, $constraintId);
            Assert::assertInstanceOf(Constraint::class, $source, 'décor : la règle d\'origine existe');
            static::getContainer()->get(PlanBirth::class)->copyRuleInto($planId, $source, $isActive);
            $em->flush();
            $copy = $em->getRepository(Constraint::class)->findOneBy(['schedulePlanId' => $planId, 'copiedFromId' => $constraintId]);
            Assert::assertInstanceOf(Constraint::class, $copy, 'décor : la copie est posée');
        }
        $copy->setIsActive($isActive);

        return $copy;
    }

    /** Le nombre de copies d'une règle, tous plans confondus. */
    private function ruleLineCountOf(string $constraintId): int
    {
        return (int) static::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM "constraint" WHERE copied_from_id = ?',
            [$constraintId],
        );
    }
}
