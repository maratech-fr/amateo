# language: fr
Fonctionnalité: Une personne à deux endroits en même temps est signalée
  Compléter son modèle après génération — lier un coach déclaré tard, un joueur — peut laisser une
  séance DÉJÀ placée sans personne pour la tenir. L'application le voit sur la version affichée
  (en vigueur, de travail ou de période) et le DIT, sans rien régénérer : le seul coach dans deux gymnases différents = conflit ; le même
  gymnase = mutualisation voulue, donc rien.

  Plan du scénario: Deux gymnases différents au même moment : la personne est signalée sur la version qui le porte
    Chaque version se juge sur ses propres séances : le chevauchement de la version en vigueur ne s'affiche pas
    sur une version de travail qui l'a défait, et celui d'une version de période s'y voit même quand la version
    en vigueur n'en a pas.
    Étant donné le club de démonstration, connecté, avec son planning de saison en vigueur
    Quand <les séances placées>
    Alors le radar de la version <version regardée> <verdict>

    Exemples:
      | les séances placées                                                                                                           | version regardée | verdict                                                      |
      | je place deux séances qui se chevauchent dans deux gymnases différents, coachées par la même personne                        | en vigueur       | signale que cette personne est à deux endroits en même temps |
      | la version en vigueur les fait se chevaucher et une version de travail déplace la seconde au mercredi                        | de travail       | ne signale aucun conflit pour cette personne                 |
      | la version en vigueur les tient à des jours différents et une version de la période des vacances les fait se chevaucher      | de période       | signale que cette personne est à deux endroits en même temps |

  Scénario: Le même gymnase au même moment : mutualisation, rien n'est signalé
    Étant donné le club de démonstration, connecté, avec son planning de saison en vigueur
    Quand je place deux séances qui se chevauchent dans le même gymnase, coachées par la même personne
    Alors le radar ne signale aucun conflit pour cette personne

  Scénario: Un retard toléré ouvert par un adjoint est un relais, pas un conflit (chantier H)
    Deux séances se chevauchent dans deux gymnases pour la même personne, mais la séance rejointe en
    retard TOLÈRE ce retard et a un adjoint disponible qui l'ouvre : le radar l'inscrit comme un
    RELAIS, hors du compte des conflits — la personne arrive en retard, l'adjoint tient le début.
    Étant donné le club de démonstration, connecté, avec son planning de saison en vigueur
    Quand je place deux séances qui se chevauchent dans deux gymnases, dont la seconde tolère le retard et a un adjoint disponible
    Alors le radar ne compte aucun conflit pour cette personne, mais inscrit un relais

  Scénario: Une séance dont aucun coach n'est disponible au début est signalée sur la version affichée
    Étant donné le club de démonstration, connecté, avec son planning de saison en vigueur
    Quand je consulte une version de travail où une séance tombe quand son seul coach est indisponible
    Alors l'absence est signalée sur cette version, et la version en vigueur ne dit rien
