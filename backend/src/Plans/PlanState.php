<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\ImplicitRuleSetting;
use App\Structure\Family;

/**
 * La copie du froid d'un plan : famille (nom court) => id de ligne => champs froids ({@see Family::$cold}), valeurs
 * normalisées (heure `H:i:s`, date `Y-m-d`, énumération par sa valeur). Prise par {@see PlanStates::capture}, gardée
 * par version dans `schedule_state`. Rien de libre n'y entre : ni nom, ni contact, ni libellé.
 */
final readonly class PlanState
{
    /**
     * Les familles dont le compte se dit par une cible, pas par ligne : changer le coach principal d'une équipe retire
     * un lien et en ajoute un, c'est une équipe qui change.
     */
    private const array COUNTED_BY = ['TeamCoach' => 'teamId'];

    /** La famille qui range la règle de trajet ; sa ligne `travelTime` s'annonce sous {@see PlanChanges::TRAVEL_RULE}. */
    private const string TRAVEL_FAMILY = 'ImplicitRuleSetting';

    /** @param array<string, array<string, array<string, mixed>>> $families */
    public function __construct(private array $families) {}

    /**
     * La ligne aux clés triées, à toute profondeur : l'ordre des clés n'est pas une différence (une copie réécrite en
     * `jsonb` les réordonne). L'ordre d'une liste, lui, en est une : il est gardé.
     *
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function sortedKeys(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, \SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (\is_array($item)) {
                $value[$key] = self::sortedKeys($item);
            }
        }

        return $value;
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public function toArray(): array
    {
        return $this->families;
    }

    /**
     * Ce qui diffère d'ici à l'autre copie, famille par famille : une ligne présente d'un seul côté, ou dont un champ
     * froid diffère, compte une fois (le coach principal, une fois par équipe). Tout écart porte sur du froid : chaque
     * ligne supprimerait.
     */
    public function changesTo(self $other): PlanChanges
    {
        $theirs = $other->toArray();
        $families = array_unique([...array_keys($this->families), ...array_keys($theirs)]);
        sort($families);

        $lines = [];
        $rows = [];
        foreach ($families as $family) {
            $mine = $this->families[$family] ?? [];
            $their = $theirs[$family] ?? [];
            $counted = [];
            foreach (array_unique([...array_keys($mine), ...array_keys($their)]) as $rowId) {
                if (!isset($mine[$rowId], $their[$rowId]) || self::sortedKeys($mine[$rowId]) !== self::sortedKeys($their[$rowId])) {
                    $rows[$family][(string) $rowId] = [$mine[$rowId] ?? null, $their[$rowId] ?? null];
                    $by = self::COUNTED_BY[$family] ?? null;
                    $target = null === $by ? null : ($mine[$rowId][$by] ?? $their[$rowId][$by] ?? null);
                    // La règle de trajet, rangée parmi les réglages de règles (lot 9), s'annonce à part.
                    $line = self::TRAVEL_FAMILY === $family && ImplicitRuleSetting::TRAVEL_KEY === ($mine[$rowId]['ruleKey'] ?? $their[$rowId]['ruleKey'] ?? null)
                        ? PlanChanges::TRAVEL_RULE
                        : $family;
                    $counted[$line][\is_string($target) ? $target : (string) $rowId] = true;
                }
            }
            foreach ([$family, PlanChanges::TRAVEL_RULE] as $line) {
                if (isset($counted[$line])) {
                    $lines[] = ['family' => $line, 'count' => \count($counted[$line]), 'destroys' => true];
                }
            }
        }

        return new PlanChanges($lines, $rows);
    }
}
