# language: fr
Fonctionnalité: Charger une version ramène son état
  Le gestionnaire a généré une première version de son planning de saison, puis il a retravaillé ses
  réglages et généré une seconde version. « Charger » la première remet les réglages du planning tels
  qu'ils étaient à sa génération, et son planning s'affiche. La structure (équipes, gymnases, coachs) reste
  celle d'aujourd'hui : rien n'est créé ni supprimé, et ce qui vit hors du planning ne change pas. Sur un petit club
  réaliste (palier 60 s).

  Scénario: Charger la version 1 remet la grille, les réservations, les règles, les séances par équipe et les cases du planning
    Étant donné un planning de saison en version 2
    Et « U17F1 » et le « Gymnase Sud » décochés du planning de saison après la version 2
    Et le créneau réservé de « U17F1 » est parti du planning de saison
    Quand je charge la version 1
    Alors la grille, les réservations et les règles sont celles de la version 1
    Et chaque équipe a les séances de la version 1
    Et « U17F1 » et le « Gymnase Sud » sont de nouveau cochés dans le planning de saison

  Scénario: Charger la version 1 remet les réglages du planning de saison, jamais la structure ni ce qui vit hors du planning
    La structure décide, le planning suit : les passerelles, les coachs principaux et les coachs-joueurs restent ceux d'aujourd'hui.
    Étant donné un planning de saison généré avec une passerelle cochée, une règle, un groupe mutualisé, une règle de bien-être, une règle de trajet, un coach principal et un coach-joueur
    Et une version 2 générée après avoir changé chacun d'eux
    Et une durée de match modifiée, une catégorie créée, une équipe renommée, un adjoint ajouté et un groupe renommé après la version 1
    Quand je charge la version 1
    Alors les règles, les groupes mutualisés, le bien-être et la règle de trajet sont ceux de la version 1
    Et la passerelle supprimée depuis n'est pas revenue
    Et les coachs principaux et les coachs-joueurs sont ceux d'aujourd'hui
    Et la durée de match, les catégories, les noms, les adjoints et les libellés sont inchangés
    Et aucune équipe, aucun gymnase, aucun coach ni aucune catégorie n'est créé ni supprimé
    Et les séances de la version 1 retrouvent ce qui les tient :
      | séance                |
      | réservée              |
      | libre                 |
      | d'un groupe mutualisé |

  Plan du scénario: Un coach supprimé n'est pas ramené par « Charger », ni son nom, ni son e-mail, ni son téléphone
    Le coach d'une saison porte son identité sur sa ligne : supprimé, il part avec elle, et une version d'avant ne le recrée pas.
    Étant donné un petit club dont « Camille », joignable par mail et par téléphone, entraîne « SM1 » et « U13M1 »
    Et <planning> a une version où « Camille » entraîne
    Quand je supprime le coach « Camille » puis charge la version d'avant de <planning>
    Alors « Camille » n'existe pas et « SM1 » et « U13M1 » n'ont pas de coach principal

    Exemples:
      | planning                |
      | le planning de saison   |
      | les vacances de février |

  Scénario: « Charger » n'annonce des réglages perdus que s'il y en a, au planning de saison comme aux vacances
    La fenêtre de « Charger » ne dit « les réglages modifiés depuis la génération seront perdus » que si un réglage du
    planning a changé depuis la version chargée. La structure du club (coach principal, équipe créée) ne se perd pas :
    elle est lue du jour. Une équipe créée depuis naît décochée dans les vacances : rien à perdre tant qu'on ne la coche
    pas. Chaque planning est dans sa bulle : une règle changée au planning de saison ne touche pas les vacances.
    Étant donné un petit club dont la règle « SM1 pas avant 19h00 » est au planning de saison validé et aux vacances de février transcrites
    Alors « Charger » n'annonce aucun réglage perdu au planning de saison
    Et « Charger » n'annonce aucun réglage perdu aux vacances de février
    Quand je confie les « SM1 » à « Alex » comme coach principal
    Alors « Charger » n'annonce aucun réglage perdu au planning de saison
    Et « Charger » n'annonce aucun réglage perdu aux vacances de février
    Quand je passe la règle de « SM1 » à 19h30 au planning de saison
    Alors « Charger » annonce des réglages perdus au planning de saison
    Et « Charger » n'annonce aucun réglage perdu aux vacances de février
    Quand je crée l'équipe « U9M1 », qui naît décochée aux vacances de février
    Alors « Charger » n'annonce aucun réglage perdu aux vacances de février
    Quand je coche « U9M1 » aux vacances de février
    Alors « Charger » annonce des réglages perdus aux vacances de février
    Quand je décoche « U9M1 » aux vacances de février
    Alors « Charger » n'annonce aucun réglage perdu aux vacances de février
    Quand je passe la règle de « SM1 » à 19h30 aux vacances de février
    Alors « Charger » annonce des réglages perdus aux vacances de février
