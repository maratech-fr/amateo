# language: fr
Fonctionnalité: Valider des modifications sans régénérer
  Un changement fait hors du planning, comme le coach principal d'une équipe, se fait
  valoir sur le planning en vigueur sans régénérer : aucune séance ne bouge, aucune
  version ne naît, les séances que tenait l'ancien coach principal sont tenues par le
  nouveau. Avant de confirmer, le système dit ce que le changement casse sur le
  planning en vigueur, sans bloquer ; aucun planning de période n'est supprimé. Dès le
  changement, les plannings générés où l'équipe joue sont à revoir ; valider le planning de
  saison n'éteint que sa propre marque.

  Dans le petit club, Eden entraîne les U13F1, réservés le lundi à 18:00 au Gymnase
  Nord ; les U13M1, tenus par Camille, sont réservés à la même heure au Gymnase Centre.

  Scénario: Valider ces modifications applique le nouveau coach principal sans déplacer aucune séance
    Le geste vaut aussi pour un planning de période validé, et un second changement de coach se fait valoir de même.
    « Retravailler » juste après le geste donne une copie à jour ; « Retravailler » sans le geste donne une copie
    qui tient déjà les séances par le nouveau coach, et « Régénérer » y reste offert.
    Étant donné un petit club dont le planning de saison est en vigueur, Eden coach principal des U13F1
    Et un planning de période à venir, avec sa version validée
    Et le coach principal des U13M1 confié à Eden, sans valider
    Alors le planning de saison et le planning de période à venir sont à revoir
    Quand je demande ce que change « Valider ces modifications »
    Alors l'annonce ne nomme aucun planning de période
    Quand je valide ces modifications
    Alors les séances du planning en vigueur sont à la même place, et aucune version n'est née
    Et les séances des U13M1 sont tenues par Eden, que les conflits du planning en vigueur comptent
    Et le planning de période à venir subsiste
    Et le planning de période à venir, où jouent les U13M1, est encore à revoir, pas le planning de saison
    Et rien n'attend plus la validation
    Quand je retravaille le planning de saison
    Alors la copie de travail est à jour
    Quand je retravaille le planning de période à venir
    Alors la copie de travail du planning de période à venir tient les séances des U13M1 par Eden, et « Régénérer » y est actif
    Quand je supprime la copie de travail du planning de période à venir
    Et je ne retravaille pas le planning de période à venir
    Alors les séances du planning de période à venir sont à la même place, celles des U13M1 tenues par Eden, et il n'est plus à revoir
    Quand le coach principal des U13M1 passe d'Eden à un coach libre
    Et je ne retravaille pas le planning de période à venir
    Alors les séances du planning de période à venir sont à la même place, celles des U13M1 tenues par le coach libre, et il n'est plus à revoir
    Quand je supprime la version de travail
    Et je retravaille le planning de saison
    Alors la copie de travail du planning de saison tient les séances des U13M1 par le coach libre, et « Régénérer » y est actif

  Plan du scénario: Le contrôle dit les incohérences avec le planning en vigueur, et laisse valider
    L'annonce dit aussi qui tiendra les séances d'une équipe dont le coach principal change, ou que plus personne ne les tient.
    Étant donné un petit club dont le planning de saison est en vigueur, Eden coach principal des U13F1
    Et <modification>, sans valider
    Quand je demande ce que change « Valider ces modifications »
    Alors le contrôle annonce <annonce>
    Et l'annonce <coach>
    Et la validation reste possible

    Exemples:
      | modification                                         | annonce                                                                            | coach                                                          |
      | le coach principal des U13M1 confié à un coach libre | aucune incohérence                                                                 | dit que les séances des U13M1 seront tenues par le coach libre |
      | le coach principal des U13M1 confié à Eden           | une incohérence sur la séance des U13M1 au même moment qu'Eden, qui nomme sa règle | dit que les séances des U13M1 seront tenues par Eden           |
      | le coach principal des U13M1 retiré                  | aucune incohérence                                                                 | dit que les U13M1 n'auront plus de coach principal             |
      | les U13M1 passés à 3 séances                         | 1 séance manquante pour les U13M1                                                  | ne nomme aucun changement de coach                             |

  Plan du scénario: Une version de travail se supprime ou se valide ; validée sans régénérer, elle prend la modification qui attend
    La structure décide, le planning suit : le planning de saison en vigueur ne se recharge pas pour annuler la
    modification. Supprimée, une version de travail rend la main à la précédente. Tant qu'une version de travail est
    ouverte, « Ne pas retravailler le planning » est refusé. La version née de « Retravailler » tient déjà les séances
    par le nouveau coach : la validation n'annonce aucun changement de coach, aucune séance ne bouge, plus rien n'attend.
    Étant donné un petit club dont le planning de saison est en vigueur, Eden coach principal des U13F1
    Et <modification>, sans valider
    Quand je tente de recharger le planning en vigueur
    Alors c'est refusé : le planning en vigueur ne se recharge pas, et la modification attend toujours
    Quand je retravaille le planning de saison
    Et je supprime la version de travail
    Alors le planning en vigueur est de nouveau la version chargée, et la modification attend toujours
    Quand je retravaille le planning de saison
    Et une nouvelle version est générée, puis supprimée
    Alors la version née de « Retravailler » est de nouveau la version chargée, et une version de travail est ouverte
    Et « Ne pas retravailler le planning » est refusé : une version de travail est ouverte
    Quand je demande ce que change la validation de la version de travail
    Alors la fenêtre de validation ne nomme aucun changement de coach : la version de travail tient déjà les séances des U13M1 par <coach>
    Quand je valide la version de travail
    Alors rien n'attend plus la validation, et le planning de saison n'est plus à revoir
    Et les séances de la version validée sont à la même place qu'au planning en vigueur, celles des U13M1 tenues par <coach>

    Exemples:
      | modification                                         | coach          |
      | le coach principal des U13M1 confié à un coach libre | le coach libre |
      | le coach principal des U13M1 retiré                  | personne       |
