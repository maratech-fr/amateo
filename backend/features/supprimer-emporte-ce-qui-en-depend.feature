# language: fr
Fonctionnalité: Supprimer emporte ce qui en dépend, et rien d'autre
  Quand le gestionnaire supprime une équipe, un gymnase ou un coach, tout ce qui ne vit que par
  lui part avec lui : ses séances, ses réservations, les règles qui le visent ou le nomment, ses
  liens ; la fenêtre de suppression l'annonce avant qu'il confirme. Le reste
  du club demeure tel quel ; l'adresse d'un gymnase et ses temps de trajet de la saison partent avec
  lui. Et la remise à zéro de la saison efface toute la structure, mais garde
  le club, son gestionnaire et la saison elle-même. Supprimer ne supprime aucun planning : avant,
  la fenêtre liste chaque planning touché, terminés compris ; après, le planning de saison et les
  plannings en cours ou à venir disent « La structure du club a changé : ce planning est à revoir. »,
  jusqu'à « Ne pas retravailler » ou une régénération réussie. Une suppression qui emporte quelque chose ne passe
  qu'en confirmant ce que la fenêtre a annoncé ; sans confirmation, rien n'est écrit. Une équipe qui
  joue en compétition se supprime ainsi, ses matchs et son engagement avec elle ; un gymnase qui
  accueille des matchs aussi : ils redeviennent « à placer », aucun ne disparaît.

  Scénario: Une équipe engagée en compétition se supprime en confirmant, ses matchs et son engagement avec elle
    Étant donné « SM1 » engagée en championnat avec 3 matchs, dont 1 placé
    Alors la suppression de « SM1 » annonce 3 matchs et 1 engagement en compétition
    Quand je supprime « SM1 » sans confirmer
    Alors c'est refusé et « SM1 » garde ses 3 matchs
    Quand je supprime « SM1 » en confirmant
    Alors « SM1 », ses matchs et son engagement n'existent plus
    # La fédération connaît toujours ces matchs : le même fichier ne les recrée pas, il dit que leur division n'a plus d'équipe.
    Quand je réimporte le même fichier FBI
    Alors l'import annonce la division de « SM1 » sans correspondance, et ne recrée aucun de ses matchs

  Plan du scénario: Un gymnase qui accueille des matchs se supprime en confirmant, et ses matchs redeviennent « à placer »
    Joué ou non, déjà saisi dans FBI ou non : aucun match ne disparaît, aucun ne garde la salle supprimée.
    Étant donné au « Gymnase Nord » un match <état> et 2 séances dans le planning de saison
    Alors la suppression du « Gymnase Nord » annonce le planning de saison et <annonce>
    Quand je supprime le « Gymnase Nord » en confirmant
    Alors ce match est « à placer », sans gymnase, à sa date et son heure
    Et son suivi dans FBI est « à saisir »
    Et le planning de saison affiche « La structure du club a changé : ce planning est à revoir. »
    Quand je réimporte le même fichier FBI
    Alors aucun écart de salle n'est levé pour ce match

    Exemples:
      | état                        | annonce                  |
      | placé, à venir              | 1 match à placer         |
      | saisi dans FBI, à venir     | 1 match à re-soumettre   |
      | joué et validé par la ligue | 1 match dont 1 déjà joué |

  Plan du scénario: Supprimer un objet de la structure annonce chaque planning touché, puis les plannings en cours sont à revoir
    Une période terminée est listée, jamais marquée. « Ne pas retravailler » éteint le message ; une régénération réussie aussi.
    Étant donné un petit club dont le planning de saison est en vigueur, avec des vacances de Noël terminées et des vacances de février en cours, chacune avec sa version
    Et <objet>
    Alors sa suppression annonce le planning de saison, les vacances de février et les vacances de Noël terminées, chacun avec ses séances
    # Un planning touché sans séance dit pourquoi il l'est : les règles de l'objet qu'il perd.
    Et les vacances de février y sont annoncées avec <règles> de l'objet
    Quand je le supprime
    Alors le planning de saison et les vacances de février affichent « La structure du club a changé : ce planning est à revoir. »
    Et les vacances de Noël ne l'affichent pas
    Quand je dis « Ne pas retravailler » sur le planning de saison
    Alors le planning de saison ne l'affiche plus
    Quand je régénère les vacances de février
    Alors les vacances de février ne l'affichent plus

    Exemples:
      | objet                                                                                | règles       |
      | le « Gymnase Nord », sans match                                                      | aucune règle |
      | l'équipe « SM1 »                                                                     | aucune règle |
      | le coach « Camille », qui tient des séances                                          | aucune règle |
      | un coach sans séance, dont l'indisponibilité est cochée dans les vacances de février | 1 règle      |

  Plan du scénario: Un jeton de suppression ne confirme que ce qui a été annoncé
    Remplacer ce dont l'objet dépend par autant, entre l'annonce et la confirmation, périme le jeton : l'annonce a changé.
    Étant donné un petit club inscrit, sans planning généré
    Et <objet>
    Et j'ai lu l'annonce de sa suppression
    Quand <remplacement>
    Et je le supprime avec le jeton de l'annonce lue
    Alors c'est refusé avec l'annonce à jour, et il existe toujours
    Quand je le supprime
    Alors il n'existe plus

    Exemples:
      | objet                                                                         | remplacement                                                    |
      | l'équipe « U13M1 », qui a une réservation au « Gymnase Nord » le mardi à 18:00 | sa réservation est remplacée par une autre le jeudi à 19:00     |
      | le « Gymnase Nord », où « U13M1 » a une réservation le mardi à 18:00           | cette réservation est remplacée par une autre le jeudi à 19:00  |
      | le coach « Eden », qui entraîne « U13M1 »                                     | son lien avec « U13M1 » est remplacé par un lien avec « U15M1 » |

  Plan du scénario: Un créneau qui porte une séance verrouillée se supprime en confirmant, et la séance quitte toutes les versions de son planning
    Une réservation générée est devenue une séance verrouillée. L'annonce la nomme ; sans confirmation, rien n'est écrit.
    Étant donné un petit club où « U15M1 » a une réservation au « Gymnase Nord » le mardi à 18:00, et dont le planning de saison généré est en vigueur
    Et <créneau>
    Alors la suppression de ce créneau annonce la séance verrouillée « U15M1, mardi 18:00 », à confirmer
    Quand je supprime ce créneau sans confirmer
    Alors c'est refusé, et le créneau et sa séance verrouillée sont toujours là
    Quand je le supprime
    Alors le créneau n'existe plus, et aucune version de son planning ne porte la séance verrouillée de « U15M1 » le mardi à 18:00

    Exemples:
      | créneau                                                                                                     |
      | le créneau du mardi 18:00 au « Gymnase Nord » du planning de saison, que je retravaille                     |
      | le créneau du mardi 18:00 au « Gymnase Nord » dans la grille des vacances de février, transcrites du socle |

  Scénario: Le jeton d'un créneau ne confirme que les séances verrouillées annoncées
    La même séance verrouillée, dans deux versions, s'annonce une fois. Qu'une version la perde entre l'annonce et la
    confirmation laisse l'annonce identique, et périme pourtant le jeton.
    Étant donné un petit club où « U15M1 » a une réservation au « Gymnase Nord » le mardi à 18:00, et dont le planning de saison généré est en vigueur
    Et le créneau du mardi 18:00 au « Gymnase Nord » du planning de saison, que je retravaille
    Et j'ai lu l'annonce de sa suppression
    Quand la séance verrouillée de « U15M1 » est déverrouillée dans la version de travail
    Et je le supprime avec le jeton de l'annonce lue
    Alors c'est refusé avec l'annonce à jour, et il existe toujours
    Quand je le supprime
    Alors il n'existe plus

  Scénario: Un créneau réservé mais jamais généré se supprime sans confirmation à taper
    Étant donné un petit club inscrit, sans planning généré
    Et « U15M1 » a une réservation au « Gymnase Nord » le mardi à 18:00
    Alors la suppression du créneau du mardi 18:00 au « Gymnase Nord » annonce 1 réservation d'équipe, sans séance verrouillée
    Quand je supprime ce créneau sans confirmer
    Alors le créneau n'existe plus, ni la réservation de « U15M1 »

  Scénario: Vider ou reprendre la grille d'un gymnase de période nomme les séances verrouillées qui partent
    La grille d'une période se lit hors du planning de saison ; celle du planning de saison ne se vide ni ne se reprend.
    Étant donné un petit club où « U15M1 » a une réservation au « Gymnase Nord » le mardi à 18:00, et dont le planning de saison généré est en vigueur
    Et un « Gymnase Est » ajouté depuis, avec un créneau le mardi à 18:00
    Et les vacances de février, transcrites du socle
    Alors l'annonce de la grille du « Gymnase Nord » dans les vacances de février nomme chacune de ses séances verrouillées, dont « U15M1, mardi 18:00 »
    Et l'annonce de la grille du « Gymnase Est » dans les vacances de février ne nomme aucune séance
    Et l'annonce de la grille du « Gymnase Nord » dans le planning de saison est refusée : la grille se règle sur une période

  Scénario: Supprimer une équipe, un coach, puis un gymnase ; puis remettre la saison à zéro
    Étant donné un petit club de trois équipes sans compétition, deux gymnases et deux coachs, dont le planning de saison est généré
    Et l'équipe « U13M1 » a une réservation au « Gymnase Nord » et une règle à elle
    Et l'équipe « U15M1 » a une réservation au « Gymnase Sud »
    Et le « Gymnase Nord » a une règle à lui
    Et le coach « Camille », qui entraîne « U13M1 » et « U15M1 », a une indisponibilité
    Et l'équipe « U15M1 » a une règle qui lui impose le « Gymnase Nord »
    Et le trajet entre le « Gymnase Nord » et le « Gymnase Sud » est saisi à 12 minutes en voiture
    Et l'équipe « U13M1 » est engagée dans « Championnat U13 », sans aucun match
    Et l'équipe « SM1 » est engagée dans « Championnat SM1 », sans aucun match
    # Seul un match d'une compétition non amicale engage : un amical posé à la main laisse l'équipe supprimable.
    Et l'équipe « U13M1 » a un amical posé à la main, rangé dans « Amicaux »
    # La confirmation annonce le match ; l'engagement dans « Amicaux » n'est pas un engagement en compétition.
    Et la suppression de l'équipe « U13M1 » annonce 1 match et 1 engagement en compétition
    Quand je supprime l'équipe « U13M1 »
    Alors l'équipe « U13M1 » n'a plus ni séance, ni réservation, ni règle, ni lien de coach
    # Une équipe sans match d'une compétition non amicale se supprime : son engagement part, et sa compétition, vidée et sans match, avec lui.
    Et sa compétition « Championnat U13 », vidée, a disparu avec son engagement
    Et l'amical de « U13M1 » est parti avec elle, et son engagement dans « Amicaux » aussi
    # « Amicaux » est la compétition d'office de la saison : vidée, elle reste.
    Et « Amicaux » reste la compétition des amicaux de la saison
    Et « SM1 » reste engagée dans « Championnat SM1 »
    Et « Camille » entraîne toujours « U15M1 », et les séances des autres équipes sont intactes
    Quand je supprime le coach « Camille »
    Alors « Camille » n'a plus ni lien d'équipe, ni indisponibilité
    Et l'équipe « U15M1 » garde ses séances, sans coach nommé
    # Le nom, l'e-mail et le téléphone d'un coach vivent sur sa ligne de la saison : ils partent avec elle.
    # Les versions déjà générées gardent son nom dans leur demande figée ; seul l'effacement le retire.
    Et plus aucune ligne de la saison ne porte le nom, l'e-mail ni le téléphone de « Camille »
    Et la suppression du « Gymnase Nord » annonce 1 contrainte qui nomme ce gymnase
    # Le temps de trajet entre deux gymnases est celui de leur saison : supprimer l'un l'annonce et l'emporte.
    Et la suppression du « Gymnase Nord » annonce 1 barème de trajet
    Quand je supprime le gymnase « Gymnase Nord »
    Alors le « Gymnase Nord » n'a plus ni créneau, ni séance, ni règle
    Et plus aucune règle ne nomme le « Gymnase Nord »
    Et le « Gymnase Sud » garde ses créneaux et ses séances
    # L'adresse du gymnase est sur sa ligne de la saison : elle part avec lui, comme ses temps de trajet.
    Et le « Gymnase Nord » n'a plus ni adresse ni temps de trajet
    # Une période emporte tout ce que son planning porte : la grille copiée à sa naissance, ses réservations,
    # ses groupes mutualisés et leurs membres, ses règles de bien-être. La grille du planning de saison reste.
    Quand j'adapte la fermeture « Travaux », avec une réservation et un groupe mutualisé à elle
    Et je supprime la fermeture « Travaux »
    Alors la fermeture « Travaux » n'a plus ni planning, ni créneau, ni réservation, ni groupe, ni règle de bien-être
    # Chaque période porte ses copies des règles du planning de saison : elles partent avec elle, les règles du planning de saison restent.
    Et la fermeture « Travaux » a emporté ses copies de règles, et les règles du planning de saison restent
    Et le « Gymnase Sud » garde ses créneaux et ses séances
    Quand je remets la saison à zéro
    Alors la saison n'a plus ni équipe, ni coach, ni gymnase, ni créneau, ni règle, ni réservation, ni séance
    Et la saison n'a plus ni adresse de gymnase ni temps de trajet
    Et le club existe toujours, avec sa saison, et j'en suis toujours le gestionnaire
