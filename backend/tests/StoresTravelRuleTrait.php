<?php

declare(strict_types=1);

namespace App\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;

/**
 * La règle de trajet d'un plan écrite en base comme le lot 9 (PR 3) la range : la ligne `travelTime` de
 * `implicit_rule_setting`, hors de `ImplicitRuleKey`, cran dans `intensity`, battement et temps par défaut dans `params`
 * (`{toleranceMinutes, defaultMinutes}`, clé absente = 20). SQL direct : un décor n'a pas à passer par l'entité, et la
 * clé de rangement n'est pas un cas de l'énumération que l'ORM hydrate.
 */
trait StoresTravelRuleTrait
{
    /** Pose (ou remplace) la règle de trajet du plan ; rend l'identifiant de la ligne. */
    private function storeTravelRule(Connection $connection, string $clubId, string $seasonId, string $planId, string $intensity, int $toleranceMinutes = 20, int $defaultMinutes = 20): string
    {
        $connection->executeStatement(
            'DELETE FROM implicit_rule_setting WHERE schedule_plan_id = ? AND rule_key = \'travelTime\'',
            [$planId],
        );
        $id = (string) $connection->fetchOne('SELECT gen_random_uuid()::text');
        $connection->executeStatement(
            'INSERT INTO implicit_rule_setting (id, version, created_at, updated_at, club_id, season_id, schedule_plan_id, rule_key, intensity, params)'
            . ' VALUES (?, 1, now(), now(), ?, ?, ?, \'travelTime\', ?, ?)',
            [$id, $clubId, $seasonId, $planId, $intensity, json_encode(['toleranceMinutes' => $toleranceMinutes, 'defaultMinutes' => $defaultMinutes], \JSON_THROW_ON_ERROR)],
        );

        return $id;
    }

    /**
     * La règle de trajet rangée sur le plan, valeurs résolues (clé absente = 20) ; null si le plan n'en porte aucune.
     *
     * @return array{intensity: string, toleranceMinutes: int, defaultMinutes: int}|null
     */
    private function storedTravelRule(Connection $connection, string $planId): ?array
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT intensity, params FROM implicit_rule_setting WHERE schedule_plan_id = ? AND rule_key = \'travelTime\'',
            [$planId],
        );
        if ([] === $rows) {
            return null;
        }
        Assert::assertCount(1, $rows, \sprintf('le plan %s porte une seule ligne de trajet', $planId));
        $params = null === $rows[0]['params'] ? [] : json_decode((string) $rows[0]['params'], true, 512, \JSON_THROW_ON_ERROR);
        Assert::assertIsArray($params);

        return [
            'intensity' => (string) $rows[0]['intensity'],
            'toleranceMinutes' => (int) ($params['toleranceMinutes'] ?? 20),
            'defaultMinutes' => (int) ($params['defaultMinutes'] ?? 20),
        ];
    }
}
