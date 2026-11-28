/**
 * Le vocabulaire unique de l'intensité d'une règle : contrainte, règle de match, passerelle,
 * règle de bien-être, trajet entre gymnases. « Éteint » (`OFF`) n'existe que pour les réglages
 * de règle (bien-être, trajet) ; une contrainte, une règle de match ou une passerelle prend
 * `ActiveRuleIntensity`. Le serveur traduit `HARD` pour le moteur : l'écran ne voit jamais
 * le mot du moteur.
 *
 * ⚠ L'union est la JUMELLE de l'enum PHP `App\Enum\RuleIntensity` — gardée par
 * `TsUnionsMatchPhpEnumsTest` (CrossStack), dont la carte `MIRRORED` pointe ce fichier.
 */
export type RuleIntensity = "HARD" | "PREFERRED" | "OFF";

/** Les crans d'une règle qui s'applique : contrainte, règle de match, passerelle. */
export type ActiveRuleIntensity = Exclude<RuleIntensity, "OFF">;
