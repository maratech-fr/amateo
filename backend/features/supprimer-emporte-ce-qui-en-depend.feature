# language: fr
Fonctionnalité: Supprimer emporte ce qui en dépend, et rien d'autre
  Quand le gestionnaire supprime une équipe, un gymnase ou un coach, tout ce qui ne vit que par
  lui part avec lui : ses séances, ses réservations, les règles qui le visent ou le nomment, ses
  liens ; la fenêtre de suppression l'annonce avant qu'il confirme. Le reste
  du club demeure tel quel ; le temps de trajet entre deux lieux du club ne dépend pas du gymnase
  d'une saison. Et la remise à zéro de la saison efface toute la structure, mais garde
  le club, son gestionnaire et la saison elle-même. Supprimer ne supprime aucun planning : avant,
  la fenêtre liste chaque planning touché, terminés compris ; après, le planning de saison et les
  plannings en cours ou à venir disent « La structure du club a changé : ce planning est à revoir. »,
  jusqu'à « J'ai vu » ou une régénération réussie. Une suppression qui emporte quelque chose ne passe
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
    Une période terminée est listée, jamais marquée. « J'ai vu » éteint le message ; une régénération réussie aussi.
    Étant donné un petit club dont le planning de saison est en vigueur, avec des vacances de Noël terminées et des vacances de février en cours, chacune avec sa version
    Et <objet>
    Alors sa suppression annonce le planning de saison, les vacances de février et les vacances de Noël terminées, chacun avec ses séances
    Quand je le supprime
    Alors le planning de saison et les vacances de février affichent « La structure du club a changé : ce planning est à revoir. »
    Et les vacances de Noël ne l'affichent pas
    Quand je dis « J'ai vu » sur le planning de saison
    Alors le planning de saison ne l'affiche plus
    Quand je régénère les vacances de février
    Alors les vacances de février ne l'affichent plus

    Exemples:
      | objet                                                                                |
      | le « Gymnase Nord », sans match                                                      |
      | l'équipe « SM1 »                                                                     |
      | le coach « Camille », qui tient des séances                                          |
      | un coach sans séance, dont l'indisponibilité est cochée dans les vacances de février |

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
    # Le temps de trajet est celui des lieux, au club : supprimer le gymnase d'une saison ne l'annonce pas et ne l'emporte pas.
    Et la suppression du « Gymnase Nord » n'annonce aucun barème de trajet
    Quand je supprime le gymnase « Gymnase Nord »
    Alors le « Gymnase Nord » n'a plus ni créneau, ni séance, ni règle
    Et plus aucune règle ne nomme le « Gymnase Nord »
    Et le « Gymnase Sud » garde ses créneaux et ses séances
    # Le lieu du gymnase reste au club jusqu'à la purge de la saison : « Charger » une version d'avant le ramène avec son adresse.
    Et le lieu du « Gymnase Nord » existe toujours dans le club, avec son temps de trajet jusqu'au « Gymnase Sud »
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
    Et le club n'a plus aucun lieu, ni temps de trajet
    Et le club existe toujours, avec sa saison, et j'en suis toujours le gestionnaire
