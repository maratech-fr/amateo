# language: fr
Fonctionnalité: Effacer une personne efface tout ce qui vient d'elle
  Une coach demande l'effacement de ses données. Aucun écran ne le permet : le support le fait par
  une commande, dans le club, en désignant chacune de ses lignes de coach, une par saison. Chaque
  ligne désignée quitte sa saison ; ses séances restent, sans coach, et la collecte ouverte passe au
  coach suivant. Plus rien dans la base ne porte son nom, son mail, son téléphone ni le commentaire de
  sa doléance : les plannings déjà générés, les signalements et la boîte d'un club de démonstration
  gardent leur contenu, avec « Personne supprimée » à la place de son nom. Une ligne du même nom que
  le support n'a pas désignée n'est jamais effacée : elle peut être celle d'une homonyme ; la commande
  la nomme par son identifiant.

  Plan du scénario: Le support efface une coach de deux saisons dont le planning est généré, la doléance commentée et le planning signalé
    Étant donné un petit club dont la coach « Camille Durand », joignable par mail et par téléphone, entraîne seule « U13M1 » et partage « U15M1 » avec « Dominique »
    Et « Camille Durand » est indisponible le vendredi, et le planning de saison est généré
    Et une collecte de doléances est envoyée pour des vacances à venir, et « Camille Durand » y répond avec un commentaire
    Et « Camille Durand » coach de la saison en cours et de la saison suivante préparée
    Et le club est <régime> quand le récapitulatif de la collecte part
    Et je signale le planning généré
    Quand le support efface « Camille Durand » en désignant ses deux lignes
    Alors plus aucune colonne de la base ne contient son nom, son mail, son téléphone ni son commentaire
    Et aucune copie d'une version ne garde l'identifiant de son rôle
    Et ses séances restent, sans coach
    Et la collecte ouverte désigne le coach suivant

    Exemples:
      | régime                                      |
      | réel                                        |
      | passé en démonstration sous horloge simulée |

  Scénario: Le support ne désigne que la ligne de la saison en cours : la commande nomme l'autre et ne l'efface pas
    Étant donné un petit club dont la coach « Camille Durand », joignable par mail et par téléphone, entraîne seule « U13M1 » et partage « U15M1 » avec « Dominique »
    Et « Camille Durand » coach de la saison en cours et de la saison suivante préparée
    Quand le support efface « Camille Durand » en ne désignant que sa ligne de la saison en cours
    Alors la commande nomme sa ligne de la saison suivante, sans l'effacer
    Et « Camille Durand » n'a plus de ligne dans la saison en cours
    Et dans la saison suivante, « Camille Durand » garde son nom, son mail et son téléphone
