# language: fr
Fonctionnalité: Un petit club réaliste se bâtit et se génère par l'API
  La maison du décor des parcours : un club jetable de 11 équipes et 3 gymnases, bâti
  entièrement par l'API comme le ferait un vrai gestionnaire, tient le palier solveur de
  60 secondes (bien plus léger que le club de démonstration complet). Ce smoke prouve que
  la fondation génère et valide son planning de saison ; les enchaînements s'appuient dessus.

  Scénario: Un petit club bâti par l'API génère et valide son planning de saison
    Étant donné un petit club réaliste bâti par l'API : 11 équipes, 3 gymnases, un coach sur deux équipes
    Quand je génère et valide le planning de saison du petit club
    Alors la génération aboutit et le socle du petit club est en vigueur

  Scénario: Un petit club repris de l'état de référence est celui qui a été sauvegardé, et rien de plus
    Étant donné un petit club bâti par l'API puis sauvegardé comme état de référence
    Quand un petit club est repris de l'état de référence
    Alors il porte 11 équipes, 3 gymnases de 12 créneaux et Camille sur SM1 et U13M1
    Quand je supprime l'équipe Loisir puis qu'un petit club est repris
    Alors il a de nouveau ses 11 équipes
    Quand son planning de saison est généré, validé, puis sauvegardé à son tour
    Et qu'un petit club puis son planning de saison sont repris de l'état de référence
    Alors ce planning est en vigueur et chaque équipe y a son nombre de séances
    Et une fois le scénario fini, aucun petit club ne reste en base
