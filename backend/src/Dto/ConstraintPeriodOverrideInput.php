<?php

declare(strict_types=1);

namespace App\Dto;

use Symfony\Component\Serializer\Attribute\Groups;

/** La coche d'une copie de règle dans sa période (chantier « bulle », PR 3b) : la seule chose qui s'y publie. */
class ConstraintPeriodOverrideInput
{
    /** false = la règle ne s'applique pas pendant cette période. */
    #[Groups(['write'])]
    public bool $isActive = true;
}
