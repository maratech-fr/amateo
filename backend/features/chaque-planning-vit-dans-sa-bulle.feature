# language: fr
Fonctionnalité: Chaque planning vit dans sa bulle
  Un planning de période garde ce qu'il avait à sa naissance. Valider le planning de saison dit ce qui
  change, famille par famille, et ne supprime aucun planning de période : une règle ajoutée ensuite au
  planning de saison ne s'applique pas à une période déjà née, seulement à une période née après. Une
  équipe ou un gymnase créé après la naissance d'une période y arrive décoché, et la période est à
  revoir. Une doléance reçue avant la modification du planning de saison le dit. Le retravailler ne détruit rien : le planning validé
  reste en vigueur tant qu'une copie de travail n'est pas validée, et l'écran dit quand des
  modifications attendent la validation. Tant qu'aucun planning de saison n'a été validé, on ne peut pas
  générer un planning de période : il n'y a pas de base sur laquelle l'adapter. Chaque planning a ses cases
  « participe » : aucune n'en commande une autre. Dans une période, ses règles se modifient, s'éteignent et se
  suppriment pour elle seule ; une règle datée vaut pour son entrée et chacune de ses semaines. « Reprendre les règles
  du planning de saison » remet une période à l'état validé du planning de saison, règles et passerelles, sans toucher
  ses règles datées ni aucun autre planning.

  Plan du scénario: Valider une règle ajoutée au planning de saison ne supprime aucun planning de période et ne vaut que pour une période née ensuite
    Étant donné un petit club dont le planning de saison est en vigueur
    Et le planning <période>, préparé avec une version
    Et une collecte de doléances ouverte sur des vacances à venir
    Et la règle « pas le vendredi » pour tout le club ajoutée au planning de saison
    Quand <voie>
    Alors l'annonce dit que 1 règle change et ne nomme aucun planning de période
    Et le planning de période subsiste, avec sa version
    Et sa génération ignore « pas le vendredi »
    Et la doléance reçue porte la mention « réponse donnée avant la modification du planning de saison »
    Quand je crée une fermeture pour la semaine suivante
    Alors sa génération respecte « pas le vendredi »

    Exemples:
      | période                    | voie                        |
      | de vacances à venir        | je régénère puis je valide  |
      | de vacances à venir        | je valide ces modifications |
      | d'une fermeture commencée  | je régénère puis je valide  |

  Plan du scénario: Une règle modifiée, supprimée ou élargie dans le planning de saison ne touche pas une période née ; une période née ensuite prend le nouvel état
    La fermeture de février garde la copie de la règle prise à sa naissance. Une fermeture née après la validation prend la règle telle qu'elle est devenue.
    Étant donné un petit club dont le planning de saison est en vigueur
    Et « SM1 pas avant 20:30 » dans le planning de saison en vigueur et une fermeture de février créée
    Quand <geste> dans le planning de saison, puis je régénère et je valide
    Alors la génération de la fermeture de février respecte « SM1 pas avant 20:30 »
    Quand je crée une fermeture en avril
    Alors sa génération <verdict>

    Exemples:
      | geste                       | verdict                                           |
      | je passe la règle à 21:00   | respecte « SM1 pas avant 21:00 »                  |
      | je supprime la règle        | ne connaît pas « SM1 pas avant 20:30 »            |
      | je l'élargis à tout le club | applique « pas avant 20:30 » à toutes les équipes |

  Plan du scénario: Modifier, éteindre ou supprimer une règle dans une période ne touche ni le planning de saison ni une autre période, et la génération de la période en tient compte
    Dans des vacances, une règle d'équipe naît éteinte : je l'allume d'abord dans février et dans Pâques. Chaque geste part de la liste des règles du planning des vacances, celle que lit leur étape Contraintes.
    Étant donné un petit club dont le planning de saison est en vigueur
    Et « SM1 pas avant 20:30 » dans le planning de saison en vigueur, et les vacances de février et de Pâques créées, où je l'allume
    Quand <geste> dans les vacances de février
    Alors la génération des vacances de février <verdict>
    Et le planning de saison et les vacances de Pâques gardent « SM1 pas avant 20:30 », allumée

    Exemples:
      | geste                     | verdict                                 |
      | je passe la règle à 21:00 | respecte « SM1 pas avant 21:00 »        |
      | je supprime la règle      | ne connaît plus « SM1 pas avant 20:30 » |
      | je l'éteins               | ignore « SM1 pas avant 20:30 »          |

  Scénario: Une règle datée se modifie depuis une semaine de sa fermeture, et vaut pour la fermeture entière
    Une règle datée n'est pas copiée : chaque semaine de la fermeture la lit, marquée datée, et la modifier depuis l'une change celle de la fermeture.
    Étant donné un petit club dont le planning de saison est en vigueur
    Et une fermeture découpée en deux semaines, qui porte la règle datée « SM1 pas avant 20:30 »
    Quand depuis sa première semaine, je passe la règle datée à 21:00
    Alors la fermeture porte « SM1 pas avant 21:00 », et sa seconde semaine la lit ainsi
    Et la génération de sa seconde semaine respecte « SM1 pas avant 21:00 »

  Plan du scénario: Reprendre les règles du planning de saison dans une période remplace ses règles ; ses règles datées restent et aucun autre planning ne change
    Ce que février avait modifié, éteint ou supprimé revient tel que le planning de saison en vigueur le porte ; ce qu'il a validé depuis arrive.
    Chaque case de passerelle revient, case et intensité, à celle du planning de saison en vigueur, ou à sa case de travail
    pour une passerelle créée depuis la validation.
    Étant donné un petit club dont le planning de saison est en vigueur
    Et la passerelle « U17F1 ↔ U15F1 » créée dans la structure et cochée au planning de saison
    Et « SM1 pas avant 20:30 » dans le planning de saison en vigueur, et les vacances de février et de Pâques créées, où je l'allume
    Et la fermeture du « Gymnase Nord » datée sur les vacances de février
    Et <geste> dans les vacances de février
    Et dans les vacances de février, je décoche « U17F1 ↔ U15F1 » et la passe en obligatoire
    Et « U17M1 pas le mercredi » ajoutée depuis au planning de saison et validée
    Et la passerelle « U15M1 ↔ U13M1 » créée depuis, décochée au planning de saison et cochée dans les vacances de février
    Quand je reprends les règles du planning de saison dans les vacances de février
    Alors février porte « SM1 pas avant 20:30 » et « U17M1 pas le mercredi », allumées
    Et février porte « U17F1 ↔ U15F1 » cochée et préférée, et « U15M1 ↔ U13M1 » décochée
    Et sa fermeture du « Gymnase Nord » est toujours là
    Et les vacances de Pâques et le planning de saison n'ont pas changé
    Et la génération de février respecte les deux règles

    Exemples:
      | geste                     |
      | je passe la règle à 21:00 |
      | je supprime la règle      |
      | je l'éteins               |

  Plan du scénario: Une équipe ou un gymnase créé après la naissance d'une période y arrive décoché
    Même dans la grille des vacances, un gymnase décoché ne sert pas leur génération. Une période née ensuite le reçoit coché.
    Les vacances générées où il arrive décoché sont à revoir, le planning de saison aussi ; des vacances jamais générées ne le sont pas.
    Étant donné un petit club dont le planning de saison est en vigueur
    Et des vacances de février préparées avec une version, et des vacances de Pâques jamais générées
    Quand je crée <objet>
    Alors sa ligne est décochée dans les vacances de février
    Et les vacances de février affichent « La structure du club a changé : ce planning est à revoir. »
    Et le planning de saison affiche « à revoir »
    Et les vacances de Pâques, jamais générées, n'affichent pas « à revoir »
    Et leur génération ne lui donne aucune séance
    Quand je crée une fermeture pour la semaine suivante
    Alors sa ligne y est cochée

    Exemples:
      | objet                                                  |
      | l'équipe « Loisir 2 »                                  |
      | le gymnase « Est », ouvert dans la grille des vacances |

  Plan du scénario: Une case ne commande aucune autre : décocher puis valider dans le planning de saison ne touche aucune période, et l'inverse
    Les vacances de février, nées avant, gardent leur case et leur version, et ne sont pas à revoir ; décocher dans les vacances ne touche pas le planning de saison.
    Étant donné un petit club dont le planning de saison est en vigueur
    Et des vacances de février préparées avec une version, où <objet> est coché
    Quand je décoche <objet> du planning de saison et valide
    Alors sa case reste cochée dans les vacances de février
    Et les vacances de février subsistent, avec leur version
    Et les vacances de février n'affichent pas « à revoir »
    Quand je recoche <objet> du planning de saison et valide
    Alors les vacances de février n'affichent pas « à revoir »
    Quand je décoche <autre> des vacances de février
    Alors sa case reste cochée dans le planning de saison

    Exemples:
      | objet           | autre            |
      | « U17M1 »       | « SM1 »          |
      | « Gymnase Sud » | « Gymnase Nord » |

  Plan du scénario: Décocher une équipe annonce ce qui la concerne dans ce planning ; ses réservations et sa séance verrouillée y partent, ses règles, sa passerelle et son groupe y dorment puis reviennent ; rien ne bouge ailleurs
    Dans un groupe de deux, le groupe est en sommeil et seule sa réservation de groupe part.
    Étant donné un petit club dont le planning de saison est en vigueur
    Et « U17F1 » cochée dans le planning de saison et dans les vacances de février, avec dans chacun la règle « pas avant 19:30 », une passerelle avec « U15F1 » et un créneau réservé
    Et dans <planning>, <de plus>
    Alors décocher « U17F1 » dans <planning> annonce <annonce>
    Quand je décoche « U17F1 » dans <planning>
    Alors ses créneaux réservés et sa séance verrouillée y sont retirés, pas ceux des autres membres de son groupe
    Quand je génère <planning>
    Alors « U17F1 » n'y a aucune séance, et sa règle, sa passerelle et son groupe, gardés, ne partent pas au moteur
    Et <autre planning> garde « U17F1 » cochée, son créneau réservé, sa règle et sa passerelle
    Quand je recoche « U17F1 » dans <planning> et je régénère
    Alors « U17F1 » y respecte « pas avant 19:30 », sa passerelle et son groupe repartent au moteur, et elle n'a plus de créneau réservé

    # Prouvés plus bas, hors des Exemples (A12, durée de la suite) :
    # - au planning de saison : l'annonce et le retrait sur jeton, PlanLinesApiTest::testTheUncheckAnnouncementSaysWhatConcernsTheTeamInThisPlan
    #   et ::testUncheckingATeamThatLosesAReservationRequiresTheAnnouncementToken ; rien d'autre ne bouge, ::testUncheckingInTheSeasonPlanWritesThatLineOnly ;
    #   la demande sans elle ni ses règles et passerelle, puis recochée à l'identique, SocleParticipationPayloadParityTest::testAnUncheckedTeamLeavesTheRoster,
    #   ::testTheRulesAimedAtAnUncheckedTeamLeaveAndTheOthersStay, ::testALinkLosesTheUncheckedTeamAndTheOthersStay, ::testTheReservationsOfAnUncheckedTeamLeave,
    #   ::testARecheckedTeamSendsItsRulesAndLinksAsBefore ;
    # - aux vacances sans séance verrouillée : la première ligne, qui ajoute une séance verrouillée au même décor ; la demande sans
    #   sa réservation, SidelinedTeamPinsTest::testASidelinedTeamSendsNoReservedSession ;
    # - le groupe de trois (elle en sort, il continue) : PlanLinesApiTest::testInAGroupOfThreeSheLeavesTheGroupAndOnlyHerShareOfItsReservationGoes,
    #   SocleParticipationPayloadParityTest::testAGroupLosesTheUncheckedTeamAndKeepsTheOthers.
    Exemples:
      | planning                | de plus                                               | annonce                                                                                            | autre planning        |
      | les vacances de février | une séance verrouillée                                | 1 créneau réservé et 1 séance verrouillée retirés, 1 règle et 1 passerelle en sommeil              | le planning de saison |
      | les vacances de février | un groupe avec « U15F1 », réservé le mercredi à 19:30 | 1 créneau réservé et 1 réservation de groupe retirés, 1 règle, 1 passerelle et 1 groupe en sommeil | le planning de saison |

  Plan du scénario: Ni un nom, ni un verrou ne s'annoncent à la validation ; une séance déplacée s'annonce pour information
    Une séance déplacée figure dans la liste, sans être du froid ; un verrou et un nom n'y figurent pas. Déplacer
    demande une case libre : la grille du club de démonstration est pleine, ces gestes se jouent sur le petit club.
    Étant donné <club>
    Et un planning de période à venir et un planning de période déjà commencé
    Et je retravaille le planning de saison
    Quand je <geste> puis je valide la copie de travail
    Alors la liste annonce <liste>
    Et les plannings de période à venir sont gardés

    Exemples:
      | club                                                                     | geste                                         | liste             |
      | le club de démonstration, connecté, dont le planning de saison est en vigueur | renomme une équipe                            | rien              |
      | le club de démonstration, connecté, dont le planning de saison est en vigueur | renomme un groupe mutualisé                   | rien              |
      | le club de démonstration, connecté, dont le planning de saison est en vigueur | verrouille une séance sans la déplacer        | rien              |
      | un petit club dont le planning de saison est en vigueur                  | déplace une séance à la main                  | 1 séance déplacée |
      | un petit club dont le planning de saison est en vigueur                  | déplace une séance à la main et la verrouille | 1 séance déplacée |

  Scénario: Retravailler le planning de saison ne détruit rien
    Une copie de travail naît de la version en vigueur, chargée ; tant qu'elle n'est pas validée, rien d'autre ne change.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et un planning de période à venir et un planning de période déjà commencé
    Et une collecte de doléances ouverte sur des vacances à venir
    Quand je retravaille le planning de saison
    Alors les plannings de période subsistent et les matchs restent ouverts
    Et la collecte et ses doléances des vacances à venir subsistent
    Et le planning de saison en vigueur reste le même, et la copie de travail est la version chargée
    Et la copie de travail est à jour

  Scénario: Retravailler alors que des modifications attendent les garde
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et le coach principal d'une équipe est changé, sans valider
    Quand je retravaille le planning de saison
    Alors le changement de coach est toujours en attente

  Scénario: Une écriture de structure marque les plannings générés où l'objet est coché
    Un coach adjoint ne compte pas pour la structure ; changer le coach principal la change. Une période jamais générée n'est jamais à revoir.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et un planning de période à venir, jamais généré, et rien n'est à revoir
    Quand un coach adjoint est ajouté à une équipe
    Alors le planning de saison n'est pas à revoir
    Quand le coach principal d'une équipe est changé, sans valider
    Alors le planning de saison est à revoir
    Et le planning de période à venir, jamais généré, n'est pas à revoir

  Scénario: L'écran sait quand des modifications attendent la validation ; recharger le planning en vigueur ne les abandonne pas
    La structure décide, le planning suit : le planning de saison en vigueur ne se recharge pas pour annuler un changement de coach.
    Sur le petit club, généré par le moteur : ses séances sont tenues par leur coach principal.
    Étant donné un petit club dont le planning de saison est en vigueur
    Alors rien n'attend la validation
    Quand le coach principal d'une équipe est changé, sans valider
    Alors des modifications attendent la validation
    Quand je tente de recharger le planning en vigueur
    Alors c'est refusé : le planning en vigueur ne se recharge pas
    Et des modifications attendent la validation
    Quand je retravaille le planning de saison
    Alors des modifications attendent la validation, sur une copie de travail
    Quand je valide la copie de travail
    Alors rien n'attend la validation
    Et les séances de l'équipe y sont tenues par son nouveau coach principal, et le planning de saison n'est plus à revoir

  Scénario: Le planning de saison et les vacances ont chacun leur grille
    Les vacances naissent avec une copie de la grille du planning de saison en vigueur, même quand des modifications attendent ; ensuite chacun garde la sienne.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et un créneau ajouté à la grille du planning de saison, sans valider
    Et des vacances à venir, adaptées sur la grille du planning de saison
    Alors la grille des vacances est celle du planning de saison en vigueur, sans le créneau ajouté depuis
    Et modifier la grille du planning de saison ne change pas la grille des vacances

  Scénario: Sans planning de saison jamais validé, ouvrir un planning de période est refusé
    Étant donné un petit club neuf, dont le planning de saison n'a jamais été validé
    Quand je tente d'ouvrir le planning d'une période à venir
    Alors l'ouverture est refusée faute de planning de saison en vigueur
