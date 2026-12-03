<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\RuleIntensity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/** L'écriture partielle de la case d'une passerelle dans un planning : un champ absent garde sa valeur. */
class PlanTeamLinkInput
{
    #[Groups(['write'])]
    public ?bool $participates = null;

    /** PREFERRED (préférée) ou HARD (obligatoire). */
    #[Assert\Choice(callback: [RuleIntensity::class, 'withoutOff'])]
    #[Groups(['write'])]
    public ?string $trainingIntensity = null;
}
