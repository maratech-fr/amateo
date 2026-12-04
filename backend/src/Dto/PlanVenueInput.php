<?php

declare(strict_types=1);

namespace App\Dto;

use App\Enum\VenueDayState;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * L'écriture partielle de la case d'un gymnase dans un plan : un champ absent garde sa valeur. Le masque de jours
 * distingue « absent » (garder) de `null` (effacer) : seul un masque envoyé est écrit ({@see self::sentDayOverrides}).
 */
class PlanVenueInput
{
    #[Groups(['write'])]
    public ?bool $participates = null;

    #[Groups(['write'])]
    public ?bool $closureLifted = null;

    /**
     * Masque SPARSE envoyé : jour ISO (1..7) → OPEN|CLOSED ; entrée brute, validée par {@see self::validateMask}.
     *
     * @var array<array-key, mixed>|null
     */
    private ?array $dayOverrides = null;

    private bool $dayOverridesSent = false;

    /** @return array<array-key, mixed>|null */
    public function getDayOverrides(): ?array
    {
        return $this->dayOverrides;
    }

    /** @param array<array-key, mixed>|null $dayOverrides */
    #[Groups(['write'])]
    public function setDayOverrides(?array $dayOverrides): void
    {
        $this->dayOverrides = $dayOverrides;
        $this->dayOverridesSent = true;
    }

    /** Vrai si le corps porte la clé `dayOverrides` (même nulle). */
    public function sentDayOverrides(): bool
    {
        return $this->dayOverridesSent;
    }

    /** Le masque n'accepte que des clés jour ISO 1..7 et des valeurs OPEN|CLOSED. */
    #[Assert\Callback]
    public function validateMask(ExecutionContextInterface $context): void
    {
        foreach ($this->dayOverrides ?? [] as $day => $state) {
            $dayInt = filter_var($day, \FILTER_VALIDATE_INT);
            if (false === $dayInt || $dayInt < 1 || $dayInt > 7) {
                $context->buildViolation('Masque de jours invalide : les clés doivent être des jours ISO de 1 (lundi) à 7 (dimanche).')
                    ->atPath('dayOverrides')
                    ->addViolation();

                continue;
            }
            if (!\is_string($state) || !\in_array($state, VenueDayState::values(), true)) {
                $context->buildViolation('Masque de jours invalide : chaque jour doit valoir OPEN ou CLOSED.')
                    ->atPath('dayOverrides')
                    ->addViolation();
            }
        }
    }
}
