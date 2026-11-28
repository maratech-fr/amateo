<?php

declare(strict_types=1);

namespace App\Enum;

/**
 * Le vocabulaire unique de l'intensité d'une règle : contrainte, règle de match, passerelle, règle de bien-être,
 * trajet entre gymnases. Chaque écriture accepte son sous-ensemble : « éteint » (`OFF`) n'existe que pour les
 * réglages de règle (bien-être, trajet), jamais pour une contrainte, une règle de match ou une passerelle
 * ({@see self::withoutOff()}). Les cinq colonnes sont fermées par un CHECK (migration Version20261207120000).
 *
 * `HARD` : la règle est une contrainte dure. `PREFERRED` : le solveur la respecte quand il peut, la transgresse
 * quand il doit, et le dit (diagnostic `implicit_rule_not_honored` pour le bien-être).
 *
 * Le moteur lit `MANDATORY` pour un trajet ou une passerelle obligatoire : seule {@see self::engineValue()} traduit,
 * à l'émission et dans l'empreinte d'une version.
 */
enum RuleIntensity: string
{
    use HasValues;

    /**
     * Les crans d'une règle qui s'applique : contrainte, règle de match, passerelle.
     *
     * @return list<string>
     */
    public static function withoutOff(): array
    {
        return [self::HARD->value, self::PREFERRED->value];
    }

    /** Le mot que lit le moteur pour le trajet et les passerelles : `HARD` y part `MANDATORY`, le reste tel quel. */
    public function engineValue(): string
    {
        return self::HARD === $this ? 'MANDATORY' : $this->value;
    }

    case HARD = 'HARD';
    case PREFERRED = 'PREFERRED';
    /**
     * « Ignorée » : la règle n'est pas appliquée et ne bloque jamais. Une règle opt-in à OFF est
     * OMISE du bloc `implicitRules` du payload (le moteur lit son absence comme « inactive ») ;
     * une règle historique à OFF y part en `OFF` EXPLICITE (contrat 1.11), son absence valant
     * HARD au moteur. Un trajet à OFF n'est pas émis, sa matrice non plus.
     */
    case OFF = 'OFF';
}
