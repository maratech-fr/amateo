# language: fr
Fonctionnalité: Ce que le gestionnaire saisit, le planning le respecte
  Une contrainte saisie n'est pas décorative : le solveur l'honore. Si le
  gestionnaire interdit à une équipe de s'entraîner avant une heure donnée, aucune
  de ses séances n'est placée avant cette heure. Et quand une contrainte est
  impossible à satisfaire, la génération le DIT — elle échoue avec un diagnostic
  nommé, sans jamais produire un planning bricolé qui la contournerait en silence.

  # « Une contrainte d'équipe honorée » (SM1 pas avant 20h30) est désormais prouvée, sur un décor
  # léger et dans un enchaînement complet, par `la-boucle-de-travail-du-gestionnaire.feature`
  # (contrainte + réservation + verrou + régénération). Reste ici la promesse JUMELLE qu'elle ne
  # porte pas : l'impossible NOMMÉ (le solveur ne bricole jamais un planning qui contourne).

  Plan du scénario: La règle d'une équipe reste honorée quand le planning de saison en décoche une autre
    L'équipe décochée sort de la demande au moteur avec sa passerelle ; la règle des autres part et le solveur l'honore.
    Sur un petit club réaliste (palier 60 s).
    Étant donné un petit club dont le planning de saison est en vigueur
    Et « SM1 pas avant 20:30 », obligatoire, et une passerelle entre <décochée> et « U15F1 »
    Et je décoche <décochée> du planning de saison
    Quand je génère le planning de saison du petit club
    Alors aucune séance de « SM1 » ne commence avant 20:30
    Et <décochée> ne part pas au moteur, ni sa passerelle

    Exemples:
      | décochée  |
      | « U17F1 » |

  Scénario: Une contrainte impossible fait échouer la génération avec un diagnostic
    Étant donné le club de démonstration, connecté, dont le planning de saison est rouvert
    Et un entraînement mutualisé qu'aucun créneau ne peut accueillir
    Quand je génère le planning de saison
    Alors la génération échoue avec un diagnostic nommé, sans planning produit

  Scénario: Un groupe sans coach disponible est refusé avant le moteur, motif nommé
    Étant donné le club de démonstration, connecté, dont le planning de saison est rouvert
    Et un entraînement mutualisé dont aucun coach n'est jamais disponible
    Quand je tente de générer le planning de saison
    Alors la génération est refusée sans partir au moteur, et le motif nomme le groupe
