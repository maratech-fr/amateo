# language: fr
Fonctionnalité: Le placement des matchs honore les fenêtres d'accès et nomme l'impossible
  Quand le club place ses matchs, le solveur pose chaque rencontre à domicile
  dans une fenêtre d'accès de son gymnase, se laisse attirer sur le créneau
  idéal de l'équipe quand il en existe un, et NOMME la rencontre qu'il ne peut
  pas placer plutôt que de la laisser disparaître en silence. C'est le signal
  « demande ta dérogation tôt » rendu visible au gestionnaire.

  Scénario: Le samedi tombe dans sa fenêtre et sur son créneau idéal, le dimanche reste sans créneau
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et un créneau idéal le samedi à 15h30 sur ce gymnase pour la première équipe
    Et un match à domicile le samedi et un autre le dimanche
    Et plus aucune fenêtre d'accès le dimanche dans tout le club
    Quand je lance le placement des matchs
    Alors le match du samedi est placé par le solveur entre 14h00 et 16h15
    Et le match du samedi atterrit sur son créneau idéal, sur le gymnase à 15h30
    Et le match du dimanche reste sans créneau, faute de fenêtre d'accès ce jour-là

  Scénario: Une ouverture datée suffit à poser un match un mercredi, à la main comme en automatique
    Le gestionnaire ne veut pas ouvrir tous les mercredis pour une coupe : il ouvre ce gymnase, ce
    jour-là, de telle heure à telle heure. Le refus d'avant devient une pose de la coupe à la main (une
    coupe n'est jamais confiée au solveur), et le solveur lit la même ouverture pour le match de
    championnat remis ce jour-là.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et une coupe de la première équipe et un match de championnat remis de la seconde, à domicile le même mercredi, et aucune autre fenêtre d'accès le mercredi
    Alors poser la coupe à la main ce mercredi à 18h00 est refusé, faute d'accès ce jour-là
    Quand j'ouvre ce gymnase ce mercredi de 18h00 à 22h00 pour une coupe
    Alors poser la coupe à la main ce mercredi à 18h00 est accepté
    Quand je lance le placement des matchs
    Alors le match de championnat du mercredi est posé par le solveur dans ce gymnase, à 19h45 dans l'ouverture

  Scénario: Deux domiciles à deux heures d'écart tiennent dans le même gymnase
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et le club n'offre aucune autre fenêtre d'accès le samedi
    Et deux matchs à domicile le même samedi, un par équipe
    Quand je lance le placement des matchs
    Alors les deux matchs du samedi sont posés par le solveur dans ce gymnase

  Scénario: Un match extérieur ne repousse plus le domicile du coach partagé — le solveur place, le radar signale
    Le placement automatique IGNORE désormais l'empreinte personne d'un match EXTÉRIEUR (« c'est la
    vie ; on gère après ») : le domicile du coach partagé se pose librement, sans être décalé par
    l'extérieur. C'est le radar de conflits qui signale ensuite le chevauchement de personne, à gérer
    à la main.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une large fenêtre d'accès le samedi de 14h00 à 23h30 sur ce gymnase
    Et un entraîneur qui partage les deux équipes
    Et un match extérieur de la seconde équipe le samedi à 14h00, à long trajet aller-retour
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Alors le match à domicile est placé par le solveur, sans être bloqué par l'extérieur
    Et le radar signale le conflit de personne entre le domicile et l'extérieur du coach partagé

  Scénario: Le second coach tient l'entraînement, l'autre match se pose sur son créneau
    La seconde équipe s'entraîne le samedi avec deux coachs. L'un a un match à placer sur ce créneau,
    l'autre non : ce dernier tient la séance, et le match reste sur son créneau idéal.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et un créneau idéal le samedi à 15h30 sur ce gymnase pour la première équipe
    Et un entraîneur qui partage les deux équipes
    Et la seconde équipe a un second coach principal et un entraînement du samedi à 15h00, coach stocké l'entraîneur partagé
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Alors le match du samedi atterrit sur son créneau idéal, sur le gymnase à 15h30

  Scénario: Placer un seul week-end ne déplace pas un match déjà posé sur un autre week-end
    « Placer ce week-end » ne résout QUE la semaine affichée : un match déjà posé par le solveur
    sur un AUTRE week-end est une ancre — sa salle reste protégée, son coup d'envoi ne bouge pas.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et un match à domicile à placer le week-end prochain
    Et un match déjà posé par le solveur sur un autre week-end, à 20h00
    Quand je lance le placement du seul week-end prochain
    Alors le match du week-end prochain est placé par le solveur
    Et le match de l'autre week-end n'a pas bougé, toujours à 20h00 et posé par le solveur

  Scénario: Une règle du club « pas après 21h » écarte le créneau idéal trop tardif
    Une règle de match du club est HONORÉE par le solveur : le créneau idéal de l'équipe
    (samedi 21h30) viole la règle « pas après 21h », il est donc écarté et le match se pose
    sur un créneau conforme, sans être laissé sans créneau (aucun repli sur l'idéal).
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une large fenêtre d'accès le samedi de 14h00 à 23h30 sur ce gymnase
    Et le club n'offre aucune autre fenêtre d'accès le samedi
    Et un créneau idéal le samedi à 21h30 sur ce gymnase pour la première équipe
    Et une règle du club « pas après 21h » le samedi
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Alors le match du samedi est placé par le solveur, au plus tard à 21h00

  Scénario: Une règle du club incompatible avec la seule fenêtre laisse le match sans créneau, nommé
    Avec une seule fenêtre d'accès tardive (20h00-23h00), une règle « pas après 18h »
    vide le domaine pourtant licite : le match reste sans créneau avec un motif NOMMÉ — le
    gestionnaire sait que c'est SA règle, pas un gymnase fermé ni la ligue.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès tardive le samedi de 20h00 à 23h00 sur ce gymnase
    Et le club n'offre aucune autre fenêtre d'accès le samedi
    Et une règle du club « pas après 18h » le samedi
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Alors le match du samedi reste sans créneau, faute d'une règle du club

  Scénario: Une équipe interdite d'un gymnase voit son match posé ailleurs
    Une interdiction de gymnase (règle d'équipe) est HONORÉE par le solveur : le gymnase
    jetable est retiré du domaine de l'équipe, et le match se pose sur un AUTRE gymnase
    du club (les gymnases du seed gardent leurs fenêtres du samedi), jamais sur l'interdit.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et une interdiction du gymnase jetable pour la première équipe
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Alors le match du samedi est placé par le solveur, hors du gymnase interdit

  Scénario: Le seul gymnase ouvert est interdit à l'équipe : le match reste sans créneau, nommé
    Le SEUL gymnase ouvert le samedi est interdit à l'équipe : un créneau licite existait
    pourtant, mais le match reste sans créneau avec un motif NOMMÉ — le gestionnaire sait
    que c'est SON interdiction, pas un gymnase fermé, pas la ligue, pas une règle horaire du club.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une large fenêtre d'accès le samedi de 14h00 à 23h30 sur ce gymnase
    Et le club n'offre aucune autre fenêtre d'accès le samedi
    Et une interdiction du gymnase jetable pour la première équipe
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Alors le match du samedi reste sans créneau, faute d'un gymnase interdit

  Scénario: Une indisponibilité de coach écarte le créneau idéal qui tombe dans sa plage
    Une indisponibilité d'entraîneur est une PRÉFÉRENCE : le placement l'évite quand il le peut.
    Le coach de l'équipe est indisponible le samedi de 14h00 à 16h00, et son créneau idéal (15h30)
    tombe dans la plage — le match se pose donc ailleurs, plus tard que 16h00, sans jamais devenir
    impossible (une indisponibilité pèse, elle ne bloque pas).
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une large fenêtre d'accès le samedi de 14h00 à 23h30 sur ce gymnase
    Et le club n'offre aucune autre fenêtre d'accès le samedi
    Et un créneau idéal le samedi à 15h30 sur ce gymnase pour la première équipe
    Et un entraîneur de la première équipe
    Et une indisponibilité de cet entraîneur le samedi de 14h00 à 16h00
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Alors le match du samedi est placé par le solveur, après 16h00

  Scénario: Un match posé à la main finissant après minuit n'empêche pas de placer les autres
    La ligue peut autoriser un match tard le soir qui se termine après minuit ; le gestionnaire
    l'a posé à la main. Cette ancre ne doit PAS rendre tout le gymnase infaisable ce jour-là :
    « Placer la semaine » pose normalement les autres matchs du même gymnase (ENG-48).
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et le club n'offre aucune autre fenêtre d'accès le samedi
    Et un match posé à la main le samedi à 23h00 sur ce gymnase, finissant après minuit
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Alors l'autre match du samedi est placé par le solveur malgré l'ancre de nuit

  Scénario: Une deuxième demande du même club pendant un placement en cours est refusée
    Le placement automatique tient un verrou par club le temps du run : une seconde
    demande lancée pendant qu'un placement est déjà en cours ne double pas le travail,
    elle est refusée par un conflit avec un message métier. Le gestionnaire comprend
    qu'il doit patienter, pas que l'application est cassée.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance un placement puis, aussitôt, un second pour le même club
    Alors la seconde demande est refusée par un conflit, avec un message métier

  Scénario: Un placement laissé en cours par un worker mort est déclaré échoué, un placement vivant est laissé tranquille
    Un worker tué en plein solve laisse son placement « en cours » pour toujours : l'écran
    bloque le bouton et rien ne bouge. L'opérateur lance le rattrapage, worker vivant : tant
    que le verrou du club tient (le budget du run n'est pas écoulé), le placement peut encore
    aboutir et n'est pas touché ; une fois le verrou disparu, il est déclaré échoué avec un
    message qui dit quoi faire, et le gestionnaire peut relancer.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et un match à domicile de la première équipe le samedi à placer
    Quand je lance le placement des matchs
    Et ce placement est laissé en cours depuis vingt minutes
    Et un verrou de placement encore tenu pour ce club
    Quand l'opérateur lance le rattrapage des placements figés
    Alors le dernier placement est toujours en cours
    Quand le verrou de placement de ce club est rendu
    Et l'opérateur lance le rattrapage des placements figés
    Alors le dernier placement est déclaré échoué avec le message « Le placement automatique a été interrompu. Il pourra être relancé une fois le calcul interrompu terminé. »

  Scénario: Un amical n'est jamais proposé au solveur et se place à la main hors créneau
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et un amical à domicile le samedi sur ce gymnase, sans créneau posé
    # Lot 7, PR 4a : un match créé sans compétition est rangé dans « Amicaux », la compétition d'office de la saison.
    Et cet amical est rangé dans « Amicaux », la compétition des amicaux de la saison
    Quand je lance le placement des matchs
    Alors l'amical n'est jamais proposé au solveur et reste sans créneau
    Et je peux le placer à la main hors de la fenêtre d'accès match

  Scénario: Une compétition « Amical PNF » importée naît amicale : jamais proposée au solveur, posée à la main hors créneau
    Le premier mot « Amical » d'une division fait naître une compétition amicale. Son domicile non
    placé ne part pas au solveur ; le gestionnaire le pose à la main, hors du créneau de match, en
    renvoyant la compétition du match comme le fait l'écran.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Quand je dépose un fichier FBI où la division « Amical PNF » porte un domicile de la première équipe le samedi dans ce gymnase, sans heure
    Alors la compétition « Amical PNF » est rangée en amical
    Quand je lance le placement des matchs
    Alors le domicile « Amical PNF » n'est jamais proposé au solveur et reste sans créneau
    Et je peux poser le domicile « Amical PNF » à la main à 20h00, hors de la fenêtre d'accès match, en renvoyant sa compétition

  Scénario: Un match créé à la main passe d'un championnat à « Amicaux » et revient, tant que sa compétition ne vient pas de FBI
    Un match d'une compétition créée par le club change librement de compétition, vers « Amicaux » comme
    retour. Quand la fédération reprend la compétition, ses matchs viennent de FBI : le gestionnaire les pose
    et les marque « saisi », il ne les sort plus de leur compétition.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et un match à domicile de la première équipe le samedi, créé à la main dans son championnat « Championnat jetable »
    Quand je range ce match dans « Amicaux »
    Alors ce match est un amical de « Amicaux »
    Quand je le remets dans « Championnat jetable »
    Alors ce match est de nouveau un match de championnat
    Quand la fédération reprend « Championnat jetable »
    Et je le pose à la main le samedi à 15h00 sur ce gymnase, puis le marque « saisi »
    Alors le ranger dans « Amicaux » est refusé : « Ce match vient de FBI : son équipe, sa compétition, sa date, son adversaire et son côté ne se modifient pas ici. »
    Et ce match est toujours un match de championnat

  Scénario: « Placer » ne propose jamais une coupe : la coupe à placer attend la main, celle déjà posée par le système ne bouge pas
    Une coupe n'a pas de fenêtre de ligue et le solveur ne sait pas choisir son jour : le gestionnaire la
    place à la main. Le placement automatique ne la reçoit jamais à placer, ni non placée, ni déjà posée
    par le système, qui reste où elle est. Le championnat du même samedi, lui, est placé.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et deux équipes et un gymnase jetables
    Et une fenêtre d'accès le samedi de 14h00 à 18h00 sur ce gymnase
    Et une coupe à domicile de la première équipe le samedi, sans créneau posé
    Et un match de championnat à domicile de la seconde équipe le samedi à placer
    Et une coupe de la seconde équipe déjà posée par le solveur sur un autre samedi dans ce gymnase, à 20h00
    Quand je lance le placement des matchs
    Alors la coupe sans créneau n'est jamais proposée au solveur et reste sans créneau
    Et la coupe déjà posée par le solveur n'a pas bougé, toujours à 20h00 dans ce gymnase
    Et le match de championnat du samedi est placé par le solveur
