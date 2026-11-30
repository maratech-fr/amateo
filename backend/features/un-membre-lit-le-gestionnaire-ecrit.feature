# language: fr
Fonctionnalité: Un membre lit, le gestionnaire écrit
  Un membre du club sans rôle de gestion (un coach, un bénévole) consulte le planning en vigueur
  et les matchs, et repart avec le planning en tableur pour le gymnase. Il lit le téléphone et
  l'e-mail des coachs, que seul le gestionnaire saisit. Il ne modifie rien : chaque geste
  d'écriture lui est refusé avec son motif, ce que prouve
  `un-club-ne-voit-jamais-un-autre-club.feature` (scénario du membre sans rôle de gestion).

  Scénario: Un membre consulte le planning, les matchs et les contacts des coachs, et exporte le planning
    Étant donné le club de démonstration, son planning de saison en vigueur, et l'un de ses membres sans rôle de gestion
    Quand ce membre consulte les plannings du club
    Alors il y trouve le planning en vigueur, avec ses séances
    Quand ce membre consulte les matchs du club
    Alors la liste des matchs lui est servie
    Quand ce membre exporte le planning en vigueur en tableur
    Alors il repart avec un classeur Excel non vide
    Quand le gestionnaire saisit le téléphone et l'e-mail du coach « Paul »
    Alors ce membre lit le téléphone et l'e-mail de « Paul »
    Et sa tentative de les modifier est refusée : « Cette action est réservée aux gestionnaires. »
    Et le téléphone et l'e-mail de « Paul » n'ont pas changé
    Quand le gestionnaire modifie « Paul » sans envoyer ses contacts
    Alors le téléphone et l'e-mail de « Paul » n'ont pas changé
    Quand le gestionnaire vide le téléphone de « Paul », puis son e-mail
    Alors « Paul » n'a plus ni téléphone ni e-mail
