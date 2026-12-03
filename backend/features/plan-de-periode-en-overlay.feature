# language: fr
Fonctionnalité: Un plan de période se génère en overlay, sur sa propre grille
  Le cockpit adapte une période (fermeture, vacances) : le geste fait naître un
  plan de période, on en génère une version en overlay — sur la grille PROPRE de
  la période, jamais l'union avec la saison — et la génération aboutit. Le
  remplissage d'un trou honore les blocs partagés recopiés du socle : un membre
  libéré recolle sur la case de son partenaire épinglé.

  Scénario: Le remplissage recolle un membre de bloc libéré sur la case de son partenaire épinglé
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et une nouvelle période de fermeture dont le plan recopie les blocs partagés du socle
    Et une transcription depuis le socle qui verrouille ces séances, aboutie en une première version
    Et je libère un membre d'un bloc partagé en supprimant sa séance transcrite
    Quand je lance le remplissage de la période
    Alors le remplissage aboutit et le membre libéré partage de nouveau la case de son partenaire épinglé

  Scénario: Un remplissage honore un jour imposé déjà couvert par une séance épinglée du socle
    Le remplissage épingle en dur les séances de la version source : une séance épinglée le jour
    imposé SATISFAIT « au moins une séance ce jour-là » (ALIGN-16), sans quoi le jour imposé
    viderait le modèle et le remplissage échouerait. Il aboutit, l'équipe gardant sa séance ce jour.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et une nouvelle période de fermeture dont le plan recopie les blocs partagés du socle
    Et une transcription depuis le socle qui verrouille ces séances, aboutie en une première version
    Et je libère un membre d'un bloc partagé en supprimant sa séance transcrite
    Et une règle « au moins une séance » sur le jour d'une séance épinglée du socle
    Quand je lance le remplissage de la période
    Alors le remplissage aboutit et l'équipe au jour imposé garde sa séance ce jour-là

  Scénario: Une fermeture obtient son planning sur sa propre grille, occupations comprises ; la prolonger ne demande pas de le refaire
    Prolonger une fermeture sans faire entrer ni sortir de contrainte datée ne change rien à ce que
    le système placerait : le planning ne se signale pas à régénérer.
    La grille de la période est sa copie de celle de la saison, occupations comprises : la modifier ne touche pas la saison.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et une période de fermeture à venir
    Et l'occupation « École » posée dans la grille de saison
    Quand j'ouvre son plan de période puis je génère une version en overlay
    Alors la génération overlay aboutit avec le statut « COMPLETED »
    Quand je prolonge la fermeture de deux semaines
    Alors la période porte les nouvelles dates, son plan aussi, la version existe toujours et le planning n'est pas signalé à régénérer
    Et le plan de période porte sa copie de l'occupation « École »
    Quand je déplace celle de la période au vendredi
    Alors celle de la saison n'a pas bougé
    Quand je reprends la grille du planning de saison pour ce gymnase
    Alors la période porte de nouveau l'occupation de la saison

  Plan du scénario: Une règle de saison ajoutée après la naissance d'une période n'apparaît pas dans la période
    Le plan de la période est né avant la règle : ni sa liste de règles ni sa demande au moteur ne la connaissent, même
    posée pour tout le club. Pour l'y appliquer, on la saisit dans la période.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et <période>
    Quand j'ajoute la règle de saison « pas le vendredi » <portée>
    Alors « pas le vendredi » n'est pas dans les règles de la période
    Et sa génération l'ignore

    Exemples:
      | période                  | portée                        |
      | une fermeture déjà créée | pour une équipe de la période |
      | des vacances déjà créées | pour une équipe de la période |
      | des vacances déjà créées | pour tout le club             |

  Scénario: Une fermeture née après qu'une règle est éteinte dans la saison la porte décochée, et je peux l'y cocher pour elle seule
    Cochée dans la fermeture, la règle s'y applique ; dans le planning de saison, elle reste éteinte.
    Étant donné un petit club réaliste dont le planning de saison est en vigueur, et des vacances à venir
    Et la règle « SM1 pas avant 20:30 » éteinte dans le planning de saison
    Quand je crée une fermeture du Gymnase Nord
    Alors cette règle y est décochée
    Quand je la coche pour cette fermeture
    Alors la génération de la fermeture respecte « SM1 pas avant 20:30 »
    Et la règle reste éteinte dans le planning de saison

  Plan du scénario: Chaque plan a sa règle de trajet entre gymnases ; des vacances naissent avec celle du planning de saison en vigueur
    La règle de trajet se règle plan par plan : la régler dans des vacances ne touche pas le planning de saison, la
    régler dans le planning de saison ne touche pas des vacances déjà créées. Des vacances créées ensuite reçoivent la
    règle du planning de saison en vigueur, comme ses règles de bien-être : une modification qui attend la validation
    ne les suit pas.
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et un temps de trajet saisi entre deux gymnases du club
    Quand <premier geste>
    Et <second geste>
    Alors le trajet est « <noël> » pour les vacances de Noël
    Et il est « <saison> » pour le planning de saison

    Exemples:
      | premier geste                                                                       | second geste                                                                        | noël        | saison      |
      | je crée les vacances de Noël                                                        | je règle le trajet entre gymnases sur « Obligatoire » depuis les vacances de Noël   | Obligatoire | Souhaitée   |
      | je crée les vacances de Noël                                                        | je règle le trajet entre gymnases sur « Obligatoire » depuis le planning de saison  | Souhaitée   | Obligatoire |
      | je règle le trajet entre gymnases sur « Obligatoire » depuis le planning de saison  | je crée les vacances de Noël                                                        | Souhaitée   | Obligatoire |

  Plan du scénario: J'écarte une équipe des vacances, je lui donne une séance, puis je lui rends ses réglages de saison
    Chaque génération des vacances suit le réglage du moment : écartée, l'équipe n'y joue pas ; une séance, elle en a une ;
    ses réglages de saison rendus, elle retrouve ses deux séances, groupe mutualisé compris.
    Étant donné un petit club réaliste dont le planning de saison est en vigueur, et des vacances à venir
    Et <situation>
    Quand j'écarte les <équipe> des vacances
    Alors les <équipe> ont <écartée> séance dans le planning des vacances
    Quand je donne 1 séance aux <équipe> pour les vacances
    Alors les <équipe> ont 1 séance dans le planning des vacances
    Quand je rends aux <équipe> leurs réglages de saison
    Alors les <équipe> ont leurs 2 séances dans le planning des vacances

    Exemples:
      | équipe | situation                                                               | écartée |
      | U17M1  | les U17M1 n'ont rien de particulier dans les vacances                   | 0       |
      | SM1    | les SM1 s'entraînent en groupe mutualisé avec les SF1 dans les vacances | 0       |

  Scénario: Un plan de vacances garde les séances qu'il avait à sa création quand celles du planning de saison changent
    Décision du fondateur (2026-11-22) : tant que le gestionnaire ne les change pas dans le plan de vacances, ses
    séances ne suivent plus le planning de saison ; l'équipe y apparaît alors avec un réglage propre.
    Étant donné un petit club réaliste dont le planning de saison est en vigueur, et des vacances à venir
    Quand les SM1 passent à 3 séances dans le planning de saison
    Alors les SM1 ont toujours 2 séances dans le planning des vacances
    Et les SM1 y figurent parmi les équipes au réglage propre, avec 2 séances

  Scénario: Générer les vacances suit la structure du jour, sans rien valider ; « Charger » n'annonce des réglages perdus que s'il y en a
    Un coach principal changé dans la structure part au moteur pour les vacances sans que le planning de saison soit
    validé ; la version des vacances générée avant le changement ne dit plus la structure du jour, elle est périmée.
    La fenêtre de « Charger » ne dit « les réglages modifiés depuis la génération seront perdus » que si un réglage du
    planning a changé depuis la version chargée. La structure du club (coach principal, équipe créée) ne se perd pas :
    elle est lue du jour. Une équipe créée depuis naît décochée dans les vacances : rien à perdre tant qu'on ne la coche
    pas. Chaque planning est dans sa bulle : une règle changée au planning de saison ne touche pas les vacances.
    Étant donné un petit club réaliste dont la règle « SM1 pas avant 19h00 » est au planning de saison en vigueur, et des vacances à venir
    Et une version des vacances déjà générée, à jour
    Alors « Charger » n'annonce aucun réglage perdu au planning de saison
    Et « Charger » n'annonce aucun réglage perdu aux vacances
    Quand le coach principal des U17M1 est confié à Dominique, sans valider
    Alors cette version des vacances est signalée périmée
    Et « Charger » n'annonce aucun réglage perdu au planning de saison
    Et « Charger » n'annonce aucun réglage perdu aux vacances
    Et la génération des vacances confie toutes les séances des U17M1 à Dominique
    Quand je passe la règle de « SM1 » à 19h30 au planning de saison
    Alors « Charger » annonce des réglages perdus au planning de saison
    Et « Charger » n'annonce aucun réglage perdu aux vacances
    Quand je crée l'équipe « U9M1 », qui naît décochée aux vacances
    Alors « Charger » n'annonce aucun réglage perdu aux vacances
    Quand je coche « U9M1 » aux vacances
    Alors « Charger » annonce des réglages perdus aux vacances
    Quand je décoche « U9M1 » aux vacances
    Alors « Charger » n'annonce aucun réglage perdu aux vacances
    Quand je passe la règle de « SM1 » à 19h30 aux vacances
    Alors « Charger » annonce des réglages perdus aux vacances

  Scénario: Je mets un gymnase hors service pour les vacances, puis je le remets en service avec sa grille
    Hors service, le gymnase ne sert pas la génération des vacances et garde sa grille ; remis en service, il la
    retrouve telle quelle et ne figure plus parmi les réglages des vacances.
    Étant donné un petit club réaliste dont le planning de saison est en vigueur, et des vacances à venir
    Quand je mets le Gymnase Nord hors service pour les vacances
    Alors aucune séance des vacances ne se tient au Gymnase Nord
    Quand je remets le Gymnase Nord en service pour les vacances
    Alors le Gymnase Nord a retrouvé sa grille des vacances et ne figure plus parmi les réglages des vacances

  Scénario: Charger une version des vacances remet ses équipes écartées, ses séances propres, sa grille et ses verrous
    « Charger » vaut pour une période comme pour la saison : les réglages du plan des vacances reviennent à ceux de
    la version, et la prochaine régénération repart de ses verrous.
    Étant donné un petit club réaliste dont le planning de saison est en vigueur, et des vacances à venir
    Et une version 1 des vacances où les SF1 sont écartées, les U17M1 ont 1 séance, le Gymnase Sud est hors service et deux séances sont verrouillées
    Et une version 2 des vacances générée après avoir rendu aux SF1 et aux U17M1 leurs réglages de saison, remis le Gymnase Sud en service et retiré un créneau du Gymnase Nord
    Quand je charge la version 1 des vacances
    Alors les équipes, la grille et les gymnases des vacances sont ceux de la version 1
    Et les verrous de la version 1 sont ceux d'où repartira la prochaine régénération

  Scénario: Je re-date l'incident découpé : l'aperçu m'annonce ce qui change, je confirme
    Étant donné le club de démonstration, connecté, dont le planning de saison est en vigueur
    Et une fermeture à venir découpée en trois semaines-segments, chacune avec son plan
    Quand je demande l'aperçu du re-datage qui la raccourcit d'une semaine, puis je confirme
    Alors l'aperçu annonçait plusieurs changements, la mère porte les nouvelles dates et ses semaines sont ré-appariées

  Scénario: Une fermeture déclarée pendant un plan validé le signale périmé ; retravaillé, il reste en vigueur jusqu'à la validation de sa régénération
    « Enregistrer une fermeture vaut geste » : déclarer la fermeture d'un gymnase un jour où un plan
    de période validé y avait une séance verrouillée retire ce verrou, et seulement lui ; le plan se
    signale périmé. Le gestionnaire le retravaille : sa version validée reste celle que lisent les
    matchs pendant le travail. Régénéré pour de vrai, il ne place aucune séance à ce gymnase ce
    jour-là, la séance verrouillée d'un autre jour revient à sa case ; validé, il remplace l'ancien.
    Étant donné un petit club réaliste avec un plan de période VALIDÉ dont deux séances sont verrouillées en dur sur deux jours différents
    Quand je déclare la fermeture du gymnase de la première séance verrouillée, le jour de cette séance
    Alors le verrou de ce jour-là est retiré, celui de l'autre jour est intact, et le plan de période est signalé périmé
    Quand je retravaille le planning de la période
    Alors sa version validée reste en vigueur
    Quand je régénère puis valide le planning de la période
    Alors la régénération aboutit sans aucune séance à ce gymnase ce jour-là, et la séance verrouillée de l'autre jour revient verrouillée à la même case
    Et la nouvelle version est en vigueur et l'ancienne a disparu
