# language: fr
Fonctionnalité: Préparer la saison suivante reprend la structure du club
  En fin de saison, le gestionnaire prépare la suivante d'un geste : il retrouve ses équipes,
  ses coachs et leurs affectations, ses gymnases et leurs créneaux, ses règles. Une règle qui
  nomme un gymnase nomme celui de la nouvelle saison, jamais l'ancien. Le geste ne se rejoue
  pas : la saison suivante existe déjà, on la désigne. Et la saison en cours n'est pas touchée.
  Le coach d'une saison porte son nom, son e-mail et son téléphone : la saison suivante les recopie,
  puis aucune saison ne touche plus l'autre. Corriger un coach dans une saison ne le corrige pas dans
  l'autre, et le retirer d'une saison ne le retire pas de l'autre.
  Le gymnase d'une saison porte son adresse et sa position, et le temps de trajet entre deux gymnases
  est celui de leur saison : la saison suivante les recopie, puis aucune saison ne touche plus l'autre.
  Corriger une adresse ou un temps de trajet dans une saison ne le corrige pas dans l'autre, et
  dissocier un gymnase de sa salle fédérale ne vide que le gymnase de sa saison.
  La saison suivante reprend aussi les réservations, les passerelles, les règles de bien-être, les
  séances de chaque équipe et les cases « participe » du planning de saison ; ni les groupes mutualisés ni l'entente ne la suivent. Elle part de la
  structure du jour (équipes, gymnases, coachs principaux, coachs-joueurs) et des réglages du planning de
  saison en vigueur : un réglage qui attend la validation ne la suit pas. Un club qui n'a jamais validé son
  planning de saison part de son état de travail.

  Scénario: La saison suivante reprend la structure, une seule fois, sans toucher la saison en cours
    Étant donné un petit club dont l'offre complète règle aussi la saison suivante
    Et nous sommes le 15 mai de la saison en cours
    Et une règle qui impose le « Gymnase Nord » à l'équipe « U13M1 »
    Et le « Gymnase Nord » est relié à sa salle fédérale, avec son adresse et sa position
    Et le trajet entre le « Gymnase Nord » et le « Gymnase Sud » est saisi à 12 minutes en voiture
    Et le trajet entre gymnases réglé sur « Obligatoire », battement 10 minutes, temps par défaut 15 minutes
    Et une réservation des « U13M1 » le lundi à 18:00 au « Gymnase Centre »
    Et une réservation libre « Mairie » le mardi à 18:00 au « Gymnase Nord »
    Et une passerelle entre les « SM1 » et les « U20M1 »
    Et la règle de bien-être « Les jeunes avant les grands » éteinte
    Et les « U13F1 » passés à 2 séances par semaine
    Et les « U17F1 » et les « U15F1 » mutualisés
    Et les « SM1 » en entente avec « Club voisin »
    Et « Loisir » et le « Gymnase Sud » décochés du planning de saison
    Et la coach « Mannon », sans équipe
    Et chaque coach du club joignable par mail et par téléphone
    Quand je prépare la saison suivante
    # Règles : les cinq règles semées à l'inscription du club, plus celle qui impose un gymnase.
    # Le planning de saison n'a jamais été validé : la saison suivante part de l'état de travail.
    Alors la saison suivante reprend la structure de la saison en cours :
      | ce qui est repris         | nombre |
      | équipes                   | 11     |
      | coachs                    | 5      |
      | affectations de coach     | 5      |
      | gymnases                  | 3      |
      | créneaux de gymnase       | 36     |
      | règles                    | 6      |
      | réservations              | 2      |
      | passerelles               | 1      |
    Et la règle de bien-être « Les jeunes avant les grands » reste éteinte dans la saison suivante
    Et les « U13F1 » ont 2 séances par semaine dans la saison suivante
    Et ni le groupe mutualisé ni l'entente ne suivent la saison suivante
    Et la grille reprise est celle du planning de saison de la saison suivante
    Et « Loisir » et le « Gymnase Sud » restent décochés dans le planning de saison de la saison suivante
    # Chaque saison a sa compétition d'office « Amicaux » : née à l'inscription du club, et à la préparation de la suivante.
    Et chaque saison du club a sa compétition « Amicaux », une seule
    Et la règle de la saison suivante impose le « Gymnase Nord » de la saison suivante, pas celui de la saison en cours
    Et la saison en cours a gardé toute sa structure
    # La règle de trajet suit la saison en entier : cran, battement et temps par défaut.
    Alors la saison suivante garde le trajet « Obligatoire »
    Et son battement est de 10 minutes, son temps par défaut de 15 minutes
    Quand je prépare la saison suivante une seconde fois
    Alors c'est refusé : « La saison suivante existe déjà. », et la saison suivante déjà préparée est désignée
    Et le club n'a que deux saisons
    # Chaque saison a sa ligne de coach, avec son nom, son e-mail et son téléphone : la saison suivante
    # les recopie, puis une correction ne vaut que dans la saison où on la fait, dans un sens comme dans l'autre.
    Et les 5 coachs de la saison suivante portent le nom, l'e-mail et le téléphone de ceux de la saison en cours
    Quand je corrige l'e-mail de « Camille » dans la saison suivante
    Alors « Camille » garde son ancien e-mail dans la saison en cours
    Quand je corrige le prénom de « Mannon » en « Manon » dans la saison suivante
    Alors « Mannon » garde son prénom dans la saison en cours
    Quand je corrige l'e-mail de « Dominique » dans la saison en cours
    Alors « Dominique » garde son ancien e-mail dans la saison suivante
    Quand je supprime le coach « Camille » de la saison suivante
    Alors « Camille » entraîne toujours ses équipes dans la saison en cours, avec son nom et son e-mail
    # L'adresse et la position d'un gymnase vivent sur sa ligne de la saison : la saison suivante les recopie,
    # puis une correction ne vaut que dans la saison où on la fait.
    Et les 3 gymnases de la saison suivante portent l'adresse et la position de ceux de la saison en cours
    Quand je corrige l'adresse du « Gymnase Nord » dans la saison suivante
    Alors le « Gymnase Nord » de la saison en cours garde son ancienne adresse
    # Le temps de trajet entre deux gymnases est celui de leur saison : recopié, puis indépendant.
    Et le temps de trajet Nord–Sud de la saison suivante vaut 12 minutes en voiture, comme en saison en cours
    Quand je le corrige à 15 minutes en voiture dans la saison suivante
    Alors il vaut toujours 12 minutes en voiture dans la saison en cours
    # Dissocier vide le gymnase de sa saison, sans rien créer : celui de l'autre saison garde tout.
    Quand je dissocie le « Gymnase Nord » de sa salle fédérale dans la saison suivante
    Alors le « Gymnase Nord » de la saison suivante n'a plus ni adresse, ni position, ni temps de trajet
    Et le « Gymnase Nord » de la saison en cours garde son adresse et ses temps de trajet

  Plan du scénario: La saison suivante part de la structure du jour et des réglages du planning en vigueur
    Un coach principal changé sans valider suit la saison suivante : la structure est celle du jour. Un réglage
    du planning qui attend la validation ne la suit pas.
    Étant donné un petit club dont l'offre complète règle aussi la saison suivante
    Et nous sommes le 15 mai de la saison en cours
    Et une réservation des « U13M1 » le lundi à 18:00 au « Gymnase Centre »
    Et le planning de saison <planning>
    Et les « U13F1 » passés à 2 séances par semaine
    Et une réservation des « U13F1 » le mercredi à 18:00 au « Gymnase Sud »
    Et le coach principal des « U13M1 » confié à « Dominique », sans valider
    Quand je prépare la saison suivante
    Alors la saison suivante porte <réservations>
    Et les « U13F1 » ont <séances> par semaine dans la saison suivante
    Et les « U13M1 » ont « Dominique » pour seul coach principal dans la saison suivante

    Exemples:
      | planning                | réservations   | séances   |
      | généré sans être validé | 2 réservations | 2 séances |
      | généré puis validé      | 1 réservation  | 1 séance  |
