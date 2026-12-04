# language: fr
Fonctionnalité: Un match fédéral vient de FBI ; le gestionnaire le pose, il ne le réécrit pas
  Les matchs d'une compétition qui vient de FBI arrivent par l'import : leur équipe, leur compétition,
  leur date, leur adversaire et leur côté sont ceux de la fédération. Le gestionnaire les pose, les
  déplace, les verrouille, les marque « saisi » et les supprime ; il ne les crée ni ne les réécrit à la
  main. Seuls les amicaux, et les matchs des compétitions créées par le club, se créent à la main.
  Le gymnase d'un match est un gymnase du club, de la saison, et seulement pour un match à domicile.

  Contexte:
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables, avec une fenêtre d'accès le samedi de 14h00 à 18h00
    Et un championnat « Championnat fédéral » de la première équipe, qui vient de FBI, avec un match à domicile le samedi

  Scénario: Un match d'une compétition FBI ne se crée pas à la main ; un amical et un match d'une compétition du club, si
    Quand je crée à la main un match à domicile de la première équipe dans « Championnat fédéral »
    Alors c'est refusé : « Les matchs de cette compétition viennent de FBI : ils ne se créent pas à la main. »
    Et les matchs des équipes jetables n'ont pas changé
    Quand je crée à la main un amical à domicile de la première équipe
    Alors le match est créé
    Quand je crée à la main un match à domicile de la première équipe dans sa coupe « Tournoi du club », créée par le club
    Alors le match est créé
    Quand je fais entrer l'amical dans « Championnat fédéral »
    Alors c'est refusé : « Les matchs de cette compétition viennent de FBI : ils ne se créent pas à la main. »
    Et les matchs des équipes jetables n'ont pas changé

  Plan du scénario: Sur un match FBI, <valeur> ne se modifie pas à la main
    Quand je change <valeur> du match fédéral, en renvoyant le reste du match comme l'écran
    Alors c'est refusé : « Ce match vient de FBI : son équipe, sa compétition, sa date, son adversaire et son côté ne se modifient pas ici. »
    Et les matchs des équipes jetables n'ont pas changé

    Exemples:
      | valeur          |
      | l'équipe        |
      | la compétition  |
      | la date         |
      | l'adversaire    |
      | le côté         |

  Scénario: Un match FBI se pose, se déplace, se rend au système, se verrouille, se marque « saisi » et se supprime
    Quand je pose le match fédéral le samedi à 15h00 sur le gymnase jetable
    Et je le déplace à 16h30
    Et je le rends au système
    Et je le verrouille
    Et je le marque « saisi »
    Et je le supprime
    Alors le match fédéral n'existe plus

  Plan du scénario: Le gymnase d'un match est un gymnase du club et de la saison, et seulement à domicile
    Quand <geste>
    Alors c'est refusé : « <message> »
    Et les matchs des équipes jetables n'ont pas changé

    Exemples:
      | geste                                                                                     | message                                            |
      | je crée un amical à l'extérieur de la première équipe sur le gymnase jetable              | Un match à l'extérieur n'a pas de gymnase du club. |
      | je passe à l'extérieur un amical à domicile de la première équipe, en gardant son gymnase | Un match à l'extérieur n'a pas de gymnase du club. |
      | je crée un amical à domicile de la première équipe sur un gymnase qui n'existe pas        | Gymnase inconnu pour ce club.                      |
      | je crée un amical à domicile de la première équipe sur un gymnase d'une saison archivée   | Gymnase inconnu pour ce club.                      |

  Scénario: Un match ancien qui porte déjà un gymnase hors règle change d'heure sans refus
    La règle du gymnase se juge quand le côté ou le gymnase change : un match écrit avant elle reste
    modifiable sur ses autres valeurs.
    Étant donné un amical à l'extérieur de la première équipe qui porte le gymnase jetable, écrit avant la règle
    Quand je change son heure à 17h00, en renvoyant le reste du match comme l'écran
    Alors la modification est acceptée
