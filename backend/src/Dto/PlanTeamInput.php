<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/** L'écriture partielle de la case d'une équipe dans un plan : un champ absent garde sa valeur. */
class PlanTeamInput
{
    #[Groups(['write'])]
    public ?bool $participates = null;

    #[Assert\Range(notInRangeMessage: 'Le nombre de séances par semaine doit être compris entre 1 et 7.', min: 1, max: 7)]
    #[Groups(['write'])]
    public ?int $sessionsPerWeek = null;

    #[Assert\Range(notInRangeMessage: 'Le nombre de séances par jour doit être compris entre 1 et 4.', min: 1, max: 4)]
    #[Groups(['write'])]
    public ?int $maxSessionsPerDay = null;
}
