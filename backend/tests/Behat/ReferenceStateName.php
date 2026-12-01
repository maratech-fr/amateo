<?php

declare(strict_types=1);

namespace App\Tests\Behat;

/** Les trois états de référence de Behat, chacun gardé dans sa base modèle. */
enum ReferenceStateName: string
{
    public function template(): string
    {
        return 'amateo_behat_ref_' . $this->value;
    }
    case SansClub = 'sans_club';
    case Nu = 'nu';
    case Valide = 'valide';
}
