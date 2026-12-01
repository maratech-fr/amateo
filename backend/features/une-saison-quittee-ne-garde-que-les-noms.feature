# language: fr
Fonctionnalité: Une saison quittée ne garde que les noms
  Trente jours après le début de la saison suivante, la tâche de nuit efface les téléphones et les
  e-mails des coachs de la saison quittée, l'adresse et la position de ses gymnases. Les noms
  restent, avec les séances, les plannings et les temps de trajet : l'ancien planning s'affiche
  encore. La saison en cours garde tout. Avant les trente jours, rien n'est effacé ; le support peut
  passer outre ce délai, ou compter sans rien écrire. La saison quittée ne se dit vidée qu'une fois
  l'effacement fait.
  Exemple : la saison 2027-2028 commence le 15 juillet 2027 ; le 14 août à 03:00, dans 2026-2027,
  Paul garde son nom et perd son 06 et son e-mail, le Gymnase Nord garde son nom et perd son adresse
  et sa position.

  Plan du scénario: Trente jours après le début de la saison suivante, la saison quittée ne garde que les noms
    Étant donné un petit club dont l'offre complète règle aussi la saison suivante
    Et le coach « Paul » des « U15F1 », avec un téléphone et un e-mail
    Et le « Gymnase Nord » avec son adresse et sa position
    Et le trajet entre le « Gymnase Nord » et le « Gymnase Sud » saisi à 12 minutes en voiture
    Et le planning de saison généré et validé
    Et la saison suivante préparée le 15 mai de la saison en cours
    Quand la saison suivante a commencé depuis <jours> jours et que <passage>
    Alors dans la saison quittée « Paul » et le « Gymnase Nord » portent toujours leur nom
    Et dans la saison quittée « Paul » <contacts> et le « Gymnase Nord » <adresse>
    Et dans la saison suivante « Paul » a son téléphone et son e-mail, le « Gymnase Nord » son adresse et sa position
    Et le planning de la saison quittée nomme toujours « Paul » sur ses séances
    Et le temps de trajet Nord–Sud de la saison quittée vaut toujours 12 minutes en voiture
    Et la saison quittée <annonce> que ses contacts ne sont plus conservés

    Exemples:
      | jours | passage                                       | contacts                          | adresse                          | annonce       |
      | 10    | la tâche de nuit passe                        | garde son téléphone et son e-mail | garde son adresse et sa position | n'annonce pas |
      | 30    | la tâche de nuit passe                        | n'a plus ni téléphone ni e-mail   | n'a plus ni adresse ni position  | annonce       |
      | 10    | le support passe la purge sans délai de grâce | n'a plus ni téléphone ni e-mail   | n'a plus ni adresse ni position  | annonce       |
      | 30    | le support passe la purge à blanc             | garde son téléphone et son e-mail | garde son adresse et sa position | n'annonce pas |
