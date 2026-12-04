<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\RuleIntensity;
use App\Enum\TeamLinkType;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

class TeamLinkInput
{
    #[Assert\NotBlank]
    #[Assert\Uuid]
    #[Groups(['write'])]
    public ?string $teamAId = null;

    #[Assert\NotBlank]
    #[Assert\Uuid]
    #[Groups(['write'])]
    public ?string $teamBId = null;

    #[Assert\NotBlank]
    #[Assert\Choice(callback: [TeamLinkType::class, 'values'])]
    #[Groups(['write'])]
    public ?string $linkType = null;

    /**
     * Intensité côté entraînement. Optionnel : absent ⇒ PREFERRED (rétro-compatible).
     * Pas de NotBlank — seule l'appartenance à l'enum est contrainte.
     */
    #[Assert\Choice(callback: [RuleIntensity::class, 'withoutOff'])]
    #[Groups(['write'])]
    public ?string $trainingIntensity = null;

    /** Jamais lu : une passerelle se crée dans la structure du club, pas dans un planning ; renseigné, refusé 422. */
    #[Assert\Uuid]
    #[Groups(['write'])]
    public ?string $schedulePlanId = null;
}
