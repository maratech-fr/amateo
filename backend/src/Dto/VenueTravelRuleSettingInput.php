<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\RuleIntensity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Corps d'un upsert du levier de trajet (PUT). Trois réglages : l'intensité — OFF (Inactive),
 * PREFERRED (préférence souple) ou HARD (obligatoire) — validée sur
 * {@see RuleIntensity::values()} (aucune liste en dur, `EnumChoicesAreDerivedTest`) ; le
 * battement toléré (0-60 min) et le temps par défaut d'un couple sans temps (1-120 min). La règle visée est celle du
 * plan nommé (`schedulePlanId`), sinon celle du planning de saison.
 */
class VenueTravelRuleSettingInput
{
    /**
     * Le plan dont on règle la règle de trajet : NULL = le planning de saison, un UUID = un plan de période. Un plan
     * inconnu ou d'un autre club est refusé en 422, même réponse.
     */
    #[Assert\Uuid]
    #[Groups(['write'])]
    public ?string $schedulePlanId = null;

    #[Assert\NotBlank]
    #[Assert\Choice(callback: [RuleIntensity::class, 'values'])]
    #[Groups(['write'])]
    public ?string $intensity = null;

    /** Battement toléré, retranché du barème pour l'écart exigé. Défaut 20 côté serveur si absent. */
    #[Assert\Type('integer')]
    #[Assert\Range(min: 0, max: 60)]
    #[Groups(['write'])]
    public ?int $toleranceMinutes = null;

    /** Barème d'un couple de gymnases sans temps saisi. Défaut 20 côté serveur si absent. */
    #[Assert\Type('integer')]
    #[Assert\Range(min: 1, max: 120)]
    #[Groups(['write'])]
    public ?int $defaultMinutes = null;
}
