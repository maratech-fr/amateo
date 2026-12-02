<?php

declare(strict_types=1);

namespace App\Plans;

use App\Entity\Schedule;
use App\Service\SchedulePlanProvisioner;

/**
 * Une version terminée peut-elle être chargée ? Maison unique du motif : le refus de `POST /api/schedules/{id}/load`
 * et la capacité `loadBlockedReason` disent le même texte, mot pour mot. Une version qui ne se charge pas reste
 * consultable.
 *
 * Deux motifs, jugés dans cet ordre : la version est celle en vigueur du plan de SAISON (ce qui a changé depuis sa
 * validation est acquis : la recharger l'annulerait) ; la version n'a pas de copie de son état (née avant le lot, ni
 * validée ni chargée). Un plan de période garde « Charger » sur sa version en vigueur.
 */
final class LoadFeasibility
{
    public const string NO_COPY_MESSAGE = 'Cette version a été générée avant que les versions gardent leurs réglages : elle ne peut pas être chargée.';

    public const string IN_FORCE_SEASON_MESSAGE = 'Le planning en vigueur ne se recharge pas, ce qui a changé depuis sa validation est acquis.';

    public function __construct(
        private readonly PlanStates $planStates,
        private readonly SchedulePlanProvisioner $schedulePlanProvisioner,
    ) {}

    public function blockedReason(Schedule $version): ?string
    {
        $id = $version->getId();

        return $this->blockedReasons(
            [$version],
            $this->planStates->has($id) ? [$id => true] : [],
            $this->schedulePlanProvisioner->chosenOfSeasonPlan($version->getSeasonId()) === $id ? [$id => true] : [],
        )[$id] ?? null;
    }

    /**
     * Le motif de chaque version du lot qui ne se charge pas ; une version absente de la carte se charge.
     *
     * @param list<Schedule>      $versions
     * @param array<string, true> $withCopy         ids des versions qui portent une copie
     * @param array<string, true> $inForceSeasonIds ids des versions en vigueur d'un plan de SAISON
     *
     * @return array<string, string> id de version => motif
     */
    public function blockedReasons(array $versions, array $withCopy, array $inForceSeasonIds = []): array
    {
        $reasons = [];
        foreach ($versions as $version) {
            if (isset($inForceSeasonIds[$version->getId()])) {
                $reasons[$version->getId()] = self::IN_FORCE_SEASON_MESSAGE;
            } elseif (!isset($withCopy[$version->getId()])) {
                $reasons[$version->getId()] = self::NO_COPY_MESSAGE;
            }
        }

        return $reasons;
    }
}
