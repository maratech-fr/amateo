# Refonte de l'interface — règles, intentions et maquette des écrans

> Détail de la ligne P4-526 de [`roadmap.md`](roadmap.md) (direction artistique, volet application).
> **Ce fichier dit ce qui est VOULU, pas ce qui est livré.** Une maquette de tous les écrans existe ;
> aucun code n'a été écrit. Les écrans se construiront depuis le code existant, la maquette et ce
> fichier. Ce qui est livré vit dans `specs/courantes/` et `frontend/docs/` ; une partie livrée quitte
> ce fichier (§4.5).
>
> Les citations `fichier:ligne` de ce fichier ont été relues dans le code au moment de l'écriture.

## 1. Où est la maquette

- **Artefact** (canvas de design, privé) : <https://claude.ai/artifact/KgkBcD5827FhePGcuPwjgc>, titre
  « Refonte des écrans ».
- **Copie locale durable** : `captures/refonte/` à la racine du dépôt. Le dossier est exclu de git
  (`.gitignore`, ligne `/captures/`) : il n'existe que sur le poste du fondateur. Il contient un fichier
  `.dc.html` par planche et `canvas.json` (positions et ordre des planches). Si l'artefact disparaît,
  cette copie fait foi ; si la copie disparaît, l'artefact fait foi.
- La maquette s'ouvre en **thème sombre** par défaut ; une bascule clair/sombre suffit, il n'y a pas de
  planche sombre en double.
- **Comment la lire** : elle montre la disposition, la hiérarchie et les gestes. Les textes, chiffres et
  noms sont des exemples (club fictif « BC Les Tilleuls »). Elle n'est pas une spécification de données :
  là où elle et le code divergent sur une donnée, le code dit ce qui existe, ce fichier dit ce qui est
  voulu.

Les planches, par rangée (nom du fichier sans `.dc.html`, puis titre) :

- **Accueil, planning, club** : `Main` Accueil · `Planning` Planning · Grille · `Club` Club ·
  `Doleances` Doléances des coachs · `Vides` Écrans vides · `Accueil-Indisponibilite` Accueil · Déclarer
  une indisponibilité · `Accueil-Jour` Accueil · Un jour du calendrier · `Planning-Equipes` Planning · Par
  équipe · `Planning-Autres` Planning · Autres plannings · `Structure` Structure du club ·
  `Structure-Fenetres` Structure du club · Fenêtres · `Doleances-Suite` Doléances · Envoi, réglages,
  saisie · `Planning-Fenetres` Planning · Fenêtres · `Structure-Ajouts` Structure et club · Ajouts ·
  `Transverse` Transverse · Signalement, écrans vides.
- **Wizard d'un plan** : `Wizard` Wizard 1 · Participants · `Wizard-Liens` Wizard 1 · Liens d'une équipe ·
  `Wizard-2-Creneaux` · `Wizard-3-Regles` · `Wizard-4-Recap` · `Wizard-5-Generation` · `Import-IA` Import du
  parc avec un assistant.
- **Matchs** : `Matchs` Calendrier · `Matchs-Import` · `Matchs-Conflits` · `Matchs-Reglages` ·
  `Matchs-Recap` · `Matchs-Semaine-Type` · `Matchs-Fenetres`.
- **Compte** : `Avant-Connexion` Avant la connexion · `Compte-Saison` Nouveautés et saison ·
  `Offre-Demo` Offre et démonstration · `Profil`.

**Hors périmètre de la maquette, par choix du fondateur** : la console superadmin et la boîte aux lettres.

## 2. Intentions

- **Le constat** : l'application paraît « très SaaS », trop blanche, trop chargée en texte. Le but est
  plus de lisibilité pour une exploitation plus simple au quotidien. Toutes les fonctions et la
  lisibilité sont gardées ; le reste peut être repris. Il ne s'agit pas de refaire à l'identique mais
  d'améliorer.
- **Deux modules principaux** : Planning et Matchs. Tout le reste est secondaire et rangé.
- **« Si je ne vois pas la tuile, elle n'existe pas »** et **« rien sous le pli »**.
- **Une maquette se dessine pour un grand club** : plus de 140 adversaires, 50 contraintes, 40 équipes,
  11 gymnases, 48 versions d'un planning. Toute liste tient à ce volume.
- **Desktop d'abord** : sous la tablette, hors périmètre (seule exception, la vitrine, qui est hors app).
- **Exigences plus anciennes conservées** : thème clair/sombre ; accent tiré du club.
- **Articulation avec l'identité visuelle déjà livrée** (point à trancher, §4.3) :
  `specs/courantes/identite-visuelle-produit.md` pose la base (surfaces, encre) comme celle du produit,
  l'accent seul variant par club, et un club ne teinte pas les surfaces neutres (décision fermée de
  `etat-des-lieux.md` §2). La maquette met la couleur du club dans le **bandeau du haut** et **teinte les
  gris** : le bandeau est un usage de l'accent, mais des gris teintés par la couleur du club vont plus
  loin que la décision fermée. Ce fichier ne tranche pas.

## 3. Règles d'interface

Les dates sont celles des décisions du fondateur.

### 3.1 Couleur du club (décision fondateur 30/11)

Le club a trois couleurs définies et choisit celle qui lui plaît. Si son choix est peu lisible, c'est au
club de s'ajuster : **pas de correction automatique de lisibilité**. En thème sombre, la couleur du club
est adoucie sur les grandes surfaces.

⚠ Écart avec le code : l'accent d'un club est aujourd'hui corrigé automatiquement jusqu'à un contraste de
4,5:1 (`frontend/src/shared/lib/color.ts:93`, `accentForMode`, appliqué par
`frontend/src/shared/hooks/useApplyClubTheme.ts:19`, et décrit dans `identite-visuelle-produit.md`). La
règle ci-dessus le contredit ; à trancher au cadrage (§4.3).

### 3.2 Ce qui se voit sans défiler

- **(01/12)** Chaque bloc d'un écran commence dans la première hauteur d'écran ; défiler pour lire la
  suite d'un bloc est accepté. Une liste d'actions se limite aux 5 plus pressées, le reste derrière un
  lien.
- **Rien sous le pli (04/12)** : des sections empilées deviennent des vues à un clic choisies en haut de
  l'écran, chacune tenant à l'écran. La modification d'une case d'un tableau s'ouvre en fenêtre flottante
  sur la case, pas en bloc sous le tableau.

### 3.3 Ligne du titre et barre du haut

- **Ligne du titre (01/12)** : rien à droite du titre sauf « Signaler un problème », un drapeau rouge qui
  ouvre une fenêtre de remontée, jamais un lien en toutes lettres. Les actions de l'écran vont sur la
  ligne du dessous.
- **Barre du haut (04/12)** : elle ne porte que Planning et Matchs. Le logo et le nom du club mènent à
  l'accueil (infobulle « Accueil »). Structure du club, Club et le reste vont dans le menu burger.

### 3.4 Filtres (01/12, 04/12)

Rangés derrière un seul bouton « Filtres » (vue, un critère choisi parmi plusieurs avec sa liste,
couleur). Un filtre **masque** ce qui ne correspond pas, il n'estompe pas. Un filtre d'équipe est une
liste déroulante à choix multiple, jamais une rangée de pastilles. Un filtre à plusieurs valeurs (rang,
statut) est un sélecteur sous le champ de recherche.

### 3.5 Listes et fiches (04/12)

- En-tête et pied de tableau distincts du corps (fond, noms de colonnes).
- Une liste à côté d'une fiche est bornée à la hauteur de la fiche et défile à l'intérieur.
- Les renvois vers d'autres écrans se montrent en liste avec un seul « Ouvrir » par ligne. Une flèche
  seule sans libellé n'est pas comprise.
- Chaque bouton montre ce qu'il ouvre (la maquette dessine les fenêtres ouvertes).
- Les formulaires « Ajouter » reprennent la disposition de la fiche correspondante de Structure.
- Toute liste tient au volume d'un grand club : recherche, filtres, « N affichés sur M ».

### 3.6 A. Densité et hiérarchie

- Une tuile, une carte, une ligne ne porte que l'essentiel ; les compteurs sont du détail et vivent au
  Récapitulatif.
- Trois niveaux de texte : principal 15 px, détail 13 px gris, mention 12 px gris. Une ligne ne se coupe
  jamais : ligne 1 l'information principale, dessous en plus petit le détail.
- Des pictos (crayon, corbeille) au lieu de « Modifier » / « Supprimer », avec le nom de l'action au
  survol et pour les lecteurs d'écran.
- De la couleur : bandeau du haut dans la couleur du club, surfaces teintées, couleur par catégorie
  d'équipe.

### 3.7 B. Finition

- Texte aligné à gauche ; casse de phrase, jamais de capitales.
- Gras rare : titres, nom de l'élément d'une ligne, bouton principal ; pastilles, étapes et valeurs en
  graisse moyenne.
- Gris teintés par la couleur du club, jamais de gris pur ; nuances d'une couleur à teinte constante ; sur
  fond coloré, texte teinté plutôt que noir pur.
- Action destructrice séparée (« Supprimer » loin d'« Enregistrer ») ; dans une rangée de pictos,
  espacement régulier, la corbeille se distingue par le rouge et la dernière place.
- Titres : interligne 1,15 à 1,25, plus d'espace au-dessus qu'en dessous.
- Ombres : aucune sur les cartes (bordures) ; plusieurs petites ombres superposées sur une modale ou un
  panneau flottant.
- Textes de tailles différentes sur une ligne : alignés sur la ligne de base.
- Champ : libellé au-dessus ; le texte fantôme ne remplace jamais le libellé (toléré seul sur une
  recherche).
- Bouton : plus de marge sur les côtés qu'en haut ; son libellé dit l'action (« Importer 37 éléments »,
  pas « Valider »).
- Colonnes de chiffres alignées à droite, chiffres à chasse fixe.
- Textes empilés : espacement réglé sur le plus petit.
- Tout écran vide dit ce qui manque et propose une seule action.

### 3.8 C. Usage et animation

- Un seul point d'attention par écran, un seul bouton plein dans la couleur du club.
- Plus un geste est fréquent, moins il est animé ; aucune animation sur les gestes du planning.
- Cibles de 44 px (40 px pour un picto).
- Moins de choix à la fois (regrouper onglets et filtres).
- Toute action répond en moins de 400 ms : état de chargement immédiat, surtout à la génération.
- Confirmer une réussite sur le bouton, sans message à part.
- Ouvrir un détail en faisant grandir l'élément cliqué plutôt qu'en le remplaçant.
- Une bascule à deux positions montre nettement la position active en sombre (pavé plein contrasté).
- **Écartés, à ne pas réintroduire** : texte à la moitié de la hauteur du bouton (contredit 44 px), flou au
  changement d'icône, effet élastique en bout de défilement, apparition par balayage.

⚠ Écarts avec les normes d'écran actuelles (`.claude/rules/frontend.md` §2) : les contrôles de ligne
y sont à 36 px (`h-9`) et le bouton-icône `icon-sm` à 36 px, contre 44 px et 40 px ici ; « Enregistrer »
/ « Annuler » d'une ligne en édition y sont du texte (norme N1), ce qui reste compatible avec des pictos
pour modifier et supprimer. À trancher au cadrage (§4.3).

### 3.9 Écran Planning (01/12)

- Consultation en lecture seule : on choisit le planning, on l'exporte ou on le retravaille
  (« Retravailler », crayon). La retouche à la main se fait dans « Retravailler ».
- Deux vues : **Grille** et **Par équipe** (une ligne par équipe, un jour par colonne). Équipe, jour et
  coach sont des filtres valables sur les deux.
- Grille : heures à gauche, jours en grandes colonnes, gymnases dessous (un essai sans échelle des heures
  a été refusé). Plein écran possible. La couleur des séances est un choix de l'utilisateur.
- Le panneau « Pourquoi ici » d'une séance a beaucoup de valeur : il reste.
- Le widget Filtres est le même que sur l'étape Génération du wizard, au même endroit : à droite de la
  barre de la grille, juste à gauche du bouton agrandir.

### 3.10 Wizard (01/12)

Cinq étapes : **Participants, Créneaux, Règles, Récapitulatif, Génération**. Plus d'étape Coachs : les
coachs, le coach principal et les adjoints sont de la structure et se règlent dans Club > Personnes, où va
l'éditeur de coachs ; un coach absent sur une période est une indisponibilité, saisie à l'étape Règles.

- Le fil des étapes porte l'état de chaque étape, **calculé par l'application, jamais coché à la main** :
  vert = bon, orange = souci non bloquant, rouge = bloquant.
- « Précédent » / « Suivant » fixés en bas.
- Un bloc latéral d'information n'a sa place que s'il est le même à chaque étape ou s'il offre un lien
  direct vers la correction.

**Étape 1, Participants**
- On peut créer une équipe qui ne vaut que pour le plan.
- Tri par glisser-déposer à l'intérieur d'un même rang ; cet ordre est celui de toutes les listes
  d'équipes de l'application (à écrire à l'écran). Le rang se règle dans la structure seulement.
- La fenêtre des liens d'une équipe (passerelles, mutualisation, entente CTC) reste accessible par ligne,
  telle qu'elle existe.
- Le niveau (Régional, Départemental…) s'affiche en lecture sous le nom ; il se règle dans Club > Équipes.
- Le coach principal s'affiche en lecture ; son absence est le point bloquant, avec un lien vers Club.
- Pas de gymnase à l'étape 1.

**Étape 2, Créneaux** (tient avec 11 gymnases)
- Ajouter un gymnase et dire s'il est divisible se font dans Club ; c'est le créneau qui dit si on divise.
- Ici : inclure ou non un gymnase dans le plan, ajouter des créneaux, « Copier sur d'autres jours » (à
  garder).
- Contrôle : somme des séances des équipes (un groupe mutualisé compte une fois) ≤ somme des places des
  créneaux, sinon le Récapitulatif bloque.
- Un gymnase touché par une indisponibilité se voit. Les accès match se voient (la grille montre que les
  matchs occupent une place) mais se règlent dans Matchs.
- Dans un wizard de période, un gymnase fermé sur les dates de la période est décoché d'office.

**Étape 3, Règles**
- Familles en colonne à gauche, dans cet ordre : Appliquées d'office, Confort, Horaires, Jours, Gymnases,
  Disponibilités des coachs, Créneaux réservés.
- Une seule limite par règle d'horaire. Tri par « Pour qui » et par « Limite » sur toutes les familles en
  liste.
- Créneaux réservés : une vraie grille (celle du planning), un gymnase à la fois choisi dans une liste,
  saisie dans une fenêtre (on clique, on place, on ferme, on revoit la grille sans avoir bougé). Les
  réservations restent dans Règles, pas d'étape à part ; la saisie sous la grille est refusée.

**Étape 4, Récapitulatif (02/12)**
- Une ligne et un crayon par sujet ; le détail seulement pour ce qui est important et distinctif (équipes
  de chaque séance commune, gymnase hors planning nommé).
- Retirer une réservation se fait dans Règles. Bouton « Continuer vers la génération ».

**Étape 5, Génération (02/12, 03/12)**
- La grille du planning avec une bascule vers un résumé de la version (les soucis à traiter) ; filtres
  gymnase / équipe / coach (même widget que Planning).
- Comparatif « Ce qui change » par rapport à la version en vigueur ou à une version choisie.
- Gestes de retouche en pictos.
- Choix de version qui tient avec 48 versions (sélecteur ou liste défilante, jamais une pastille par
  version) ; nombre de séances placées affiché par version.

### 3.11 Matchs (03/12, 04/12)

Le module sert d'abord à aider à remplir FBI.

- **Récap**, premier onglet : 5 blocs d'avancement en haut ; à droite le panneau « Reste à faire » (à
  saisir dans FBI, matchs à placer, conflits à trancher, toutes semaines confondues) ; à gauche la liste
  ouverte par un clic sur une ligne du panneau. Ce panneau ne va pas dans le calendrier.
- **Calendrier** : vues Grille (toujours la semaine) et Liste (Semaine, Mois ou Phase).
- **Conflits** : colonnes d'heures alignées, une ligne par match — Départ, Coup d'envoi, Fin du match,
  Retour club — avec le chevauchement écrit dessous ; heures qui coincent en couleur d'alerte, pas en
  gras ; comptages par famille dans « Filtres ». La liste des suites données est gardée. Le repère
  « Nouveau » depuis la dernière visite est gardé, avec son filtre.
- **Import** : un onglet par famille de compétition (celles de `FAMILY_ORDER` dans
  `frontend/src/features/matches/lib/divisionFamily.ts`, dont « Autres » comme repli) avec le rattachement
  des équipes FFBB aux équipes Amateo ; file rangée par nature (écarts à trancher, nouveautés à voir,
  déjà traitées) ; un seul bouton « Importer FBI » ; « Tout marquer comme vu » gardé (il vaut pour les
  lignes affichées). « Vérifier via le Canal FFBB » et « Engagements FFBB » sont retirés de la maquette
  sans être rangés ailleurs (le fondateur les redemandera s'il en a besoin). « Adversaires et trajets »
  vit dans Import.
- **Réglages** : Semaine type (passerelles comprises) et Contraintes sous le seul onglet « Réglages » ;
  durée de match par catégorie ; heures de la ligue, durée et échéance de saisie restent trois réglages
  séparés.
- **Passerelles** : gérées dans Structure seulement ; côté Matchs, au plus un rappel en lecture.

### 3.12 Doléances des coachs

Les pages publiques portent le logo du club et le logo du produit, avec un lien vers le site public du
produit. La marque n'est jamais un littéral dans l'application (`App\Service\ProductIdentity`,
`frontend/src/shared/lib/product.ts`).

### 3.13 Compte, saison, offre (04/12)

- **Avant la connexion** : connexion (et sa variante session expirée) ; créer un compte sur un seul écran
  (le sport devient un champ, le code FFBB affiche « Vous êtes le club … », consentement) ; vérification
  du mail ; activation ; demande transmise ; mot de passe oublié ; nouveau mot de passe ; nouvelle
  adresse e-mail ; invitation (nouveau compte / compte existant) ; demande de création d'espace (page
  publique pour la boîte officielle du club, Approuver / Refuser).
- **Profil** : un écran à part entière, à onglets — Mes informations, Mot de passe, Mes données,
  Supprimer mon compte. Le dernier montre l'avertissement de gestionnaire unique et la nomination d'un
  autre gestionnaire.
- **Nouveautés et saison** : saison de travail (une ligne par saison avec son état), « Préparer la saison
  suivante », « Reconduire les événements ».
- **Offre et démo** : un seul bandeau à la fois, le plus grave gagne (crédits restants, crédits épuisés,
  plafond d'équipes, club sans gestionnaire) ; l'horloge de démo est visible dans la barre.

## 4. Ce qui reste à faire

### 4.1 Écrans et états non dessinés

Ils se construisent depuis le code existant, en appliquant les règles du §3. Vérifié dans
`frontend/src` :

| Écran ou état | Dans le code aujourd'hui |
|---|---|
| Planning : mutualiser par dépôt sur une case occupée | Existe : choix « Mutualiser » du menu de dépôt (`features/planning/PlanningDialogs.tsx:90`). Ses deux fenêtres sont à relire dans le code |
| Planning : verrous (poser, déverrouiller) | Existe : `features/planning/SlotDetail.tsx:316`, `WeekGrid.tsx:200`, confirmation `PlanningDialogs.tsx:59`. Le panneau des verrous posés à la main : non vérifié |
| Planning : fenêtre d'export (PDF/Excel, périmètre, noms des coachs, occupations) | Existe : `features/planning/ExportMenu.tsx` ; le contenu exact de ses options est à relire |
| Planning : avis « séance sans coach » | Existe : `features/planning/PlacedAbsencesNotice.tsx` (texte `planning/texts.ts:246`) |
| Planning : « relais d'adjoint » | Existe : `features/planning/PlacedRelaysNotice.tsx:22` |
| Planning : comparer un plan de période à la saison | Existe : `features/planning/SeasonComparisonModal.tsx:22` (consultation côte à côte, lecture seule) |
| Planning : bandeau de plan de période à revoir | Existe : bandeaux de `features/planning/PlanningBanners.tsx:15` ; côté serveur `backend/src/Plans/StructureMark.php` |
| Planning : renommer un planning | Existe : `planning/texts.ts:36`, saisie en place `PlanningPage.tsx:78` |
| Planning : « le service de calcul ne répond pas » | Existe : `features/planning/GenerationServiceDown.tsx:23` |
| Accueil : modifier une fermeture de gymnase existante | N'existe pas : le formulaire ne sait que créer (`features/cockpit/VenueClosureForm.tsx:34`, seule prop de départ `initialStartDate`) ; la carte sait supprimer (`VenueClosureCard.tsx`) |
| Accueil : carte « période commencée sans planning / validée automatiquement » | Existe : `features/cockpit/PeriodPlanAlertCard.tsx:34`, textes `cockpit/texts.ts:209` |
| Matchs : fenêtre « Erreur FBI » | Existe : `features/matches/FbiErrorDialog.tsx:67` |
| Matchs : bandeau « Déjà dans FBI » | Existe : statut `matches/lib/fixtureStatusLabel.ts:29`, rattrapage `LeagueValidation.tsx`, carte `cockpit/FbiDeadlineCard.tsx` |
| Matchs : rencontres FFBB à créer | Existe : `features/matches/ReconciliationView.tsx:23` |
| Matchs : « ouvrir ce gymnase ce jour-là » | Existe : `matches/texts.ts:71`, `MatchWindowsEditor.tsx:20` |
| Wizard : panneau « Règles du système » | Existe : `features/wizard/steps/ImplicitRulesPanel.tsx:21` |
| Wizard : import des équipes par fichier FBI | Existe : `features/wizard/steps/TeamsImportModal.tsx`, appels `wizard/api.ts:86` |
| Système : 404 · accès refusé · hors ligne · erreur serveur · confidentialité | Existent : `app/NotFoundPage.tsx:26`, `app/ForbiddenPage.tsx:20`, `app/OfflineScreen.tsx` et `app/OfflineBanner.tsx:53`, `app/ServerErrorScreen.tsx`, `features/legal/PrivacyPage.tsx:30` |

### 4.2 Textes inventés dans la maquette

À remplacer au moment du code. **Règle : au code, le texte vient de l'application existante ou d'une copie
validée par le fondateur.**

- Libellé du bandeau de plafond d'équipes : en réalité fourni par le serveur
  (`me.club.entitlements.teamCapMessage`, `frontend/src/shared/credits/TeamCapBanner.tsx:17`).
- Libellé de la pastille « Démo ».
- Texte de « Demander à devenir gestionnaire ? » : le titre existe (`shared/session/texts.ts:12`), le
  corps de la maquette est à rapprocher du texte réel.
- Texte de « Mes données » ; titres des nouveautés ; la date du 15 juin ; les critères de mot de passe
  (seulement évoqués).
- Propositions non lues dans l'application : « Changer les dates », « Nouveau planning de période »
  (introuvables dans les fichiers `texts.ts`), champs de « Nouveau match » (le formulaire réel :
  `features/matches/FixtureFormDialog.tsx:60`), fin du texte « Envoyer aux coachs ».

### 4.3 Questions ouvertes à trancher au cadrage

1. **Couleur du club** : la règle « pas de correction automatique de lisibilité » (§3.1) contredit la
   dérivation actuelle de l'accent (`color.ts:93`) ; la garder, la retirer, ou la limiter à un
   avertissement.
2. **Gris teintés et bandeau** : articulation avec la décision fermée « un club ne teinte pas les surfaces
   neutres » (§2).
3. **Tailles de cibles** : 44 px / 40 px (§3.8) contre 36 px des normes d'écran actuelles.
4. **Comparaison à la saison** dans « Ce qui change » : incluse ou non.
5. **Import par onglets** : remplace-t-il l'appariement « Engagements FFBB » ? Aujourd'hui l'appariement
   des équipes FFBB aux équipes Amateo est un dialogue à part (`features/matches/FfbbEngagementsDialog.tsx`,
   ouvert depuis `CalendarPage.tsx:761` et `PhaseTable.tsx:52`) ; le retirer sans le ranger ailleurs
   supprime un geste qui existe.
6. **Filtre qui masque** : la grille du planning estompe aujourd'hui en niveaux de gris les cases hors
   surlignage (`features/planning/WeekGrid.tsx:296`, `:324`) ; la règle §3.4 veut masquer.
7. **Où va « Personnes »** : l'éditeur de coachs vit aujourd'hui dans l'écran Structure du club
   (`features/structure/PeopleEditor.tsx:345`, monté par `StructurePage.tsx:136`) ; la maquette parle de
   Club > Personnes. Nommer la destination exacte.
8. Où vont exactement quelques gestes : à lister au cadrage des écrans concernés.

### 4.4 Ce qu'il faut développer ou câbler côté backend

Chaque point est classé d'après le code lu ; « à vérifier » = non conclu.

| Point | Classement | Preuve |
|---|---|---|
| Agrégation « À traiter » (accueil) et « Ce qui arrive » (calendrier) | Existe en partie | Libellé « À traiter » `cockpit/texts.ts:11`, radar sur toute la saison `CockpitPage.tsx:40`. « Ce qui arrive » : libellé introuvable ; l'agrégation unique serveur est à vérifier |
| Comparatif « Ce qui change » entre deux versions | Existe en partie | Annonce d'une validation face à la version en vigueur : `backend/src/Plans/ValidationImpact.php:14` (famille par famille, séances qui changent de coach), `PlanChanges.php:93` ; libellé `planning/texts.ts:128`. Manque : comparaison à une version choisie, détail séance par séance. La comparaison à la saison est un côte à côte sans écart (`SeasonComparisonModal.tsx:22`) |
| Nombre de séances placées par version | N'existe pas, à construire | Le type `Schedule` (`planning/api.ts:103`) et l'entité `backend/src/Entity/Schedule.php` ne portent que score et statistiques solveur, aucun compteur de séances |
| État calculé vert/orange/rouge de chaque étape du wizard | Existe, à adapter | Rail tri-état `wizard/WizardLayout.tsx:157` (`railState`), calculé depuis `useStepValidation` ; il porte les étapes actuelles `wizard/lib/steps.ts:12`, à recaler sur les cinq étapes voulues |
| Ordre des équipes (glisser-déposer dans un rang) partagé par toutes les listes | Existe en partie | Réordonnancement par rang `backend/src/Controller/ReorderTeamsController.php:45`, `shared/structure/teams.ts:90` (`priorityTierId`, `tierOrder`), tri partagé `compareTeamsByRank` (`shared/lib/teamTiers`). Le glisser-déposer au wizard et l'usage de cet ordre dans toutes les listes sont à vérifier |
| Équipe qui ne vaut que pour un plan | N'existe pas, à construire | L'équipe est du club et de la saison ; `backend/src/Entity/PlanTeam.php:16` ne porte que la participation, les séances et le plafond par plan |
| Éditeur de coachs déplacé dans Club > Personnes, étape Coachs retirée du wizard | Existe en partie | `structure/PeopleEditor.tsx:345` existe déjà côté Structure ; l'étape Coachs est encore au wizard (`wizard/steps/CoachesStep.tsx:10`, `WizardLayout.tsx:61`, `steps.ts:14`) |
| Contrôle séances ≤ places au Récapitulatif | Existe en partie | Demande (bloc mutualisé compté une fois) et offre : `backend/src/Service/PayloadCapacityMirror.php:73`, `:48` ; avertissement `ValidateConstraintsController.php:298` ; blocage par gymnase `GenerationBlockersGuard.php:186`. Si l'écart global bloque le Récapitulatif : à vérifier |
| Import des matchs par onglet de famille et rattachement équipes FFBB ↔ Amateo | Existe en partie | Onglets par famille `matches/ImportFbiDialog.tsx:18`, `:34` (plus l'onglet « salles ») ; rattachement : dialogue séparé `FfbbEngagementsDialog.tsx`, à fusionner dans l'import (§4.3) |
| Panneau « Reste à faire » du Récap Matchs | N'existe pas sous cette forme, à construire | Aucun libellé correspondant dans `matches/texts.ts` ; les ingrédients existent (statuts de rencontre `fixtureStatusLabel.ts`, radar de conflits `ConflictRadar.tsx`, placement) mais pas l'agrégation toutes semaines |
| Logos club et produit sur les pages publiques de doléance | N'existe pas, à construire | La page publique ne montre que la marque produit en pied (`coach-wishes/PublicWishPage.tsx:35`) et ne lit aucun `logoUrl` ; le logo est servi par `ClubLogoController.php:105`, son accès sans session est à vérifier ; aucun contrôleur public de doléance n'expose `logoUrl` |
| Repère « Nouveau » depuis la dernière visite | Existe, à brancher sur le nouvel écran | `backend/src/Controller/MatchModuleVisitController.php:68`, `Entity/MatchModuleVisit.php`, pastille `matches/texts.ts:48`, empreintes `ConflictRadar.tsx:31`. Son filtre : à vérifier |
| Priorité d'un seul bandeau (offre/démo) | N'existe pas, à construire | `app/AppLayout.tsx:217` empile les bandeaux (fermeture du club, saison, transition, crédits, plafond d'équipes, déploiement) sans arbitrage |
| Liste des saisons avec leur état | Existe en partie | Sélecteur `app/SeasonSelector.tsx:124` (« en cours »), préparation `SeasonTransitionBanner.tsx:61`, reconduite `season-transition/RedateEventsDialog.tsx:40` ; la liste « une ligne par saison avec son état » est à construire |
| Filtres « masquer » équipe/coach/gymnase sur la grille ; préférence de couleur des séances | Existe en partie | Filtre de ressources `planning/PlanningWorkspace.tsx:147` ; estompage et non masquage `WeekGrid.tsx:296` ; la couleur d'une case est celle du gymnase (`lib/grid.ts:340`), aucune préférence d'utilisateur |
| Grille des créneaux réservés, un gymnase à la fois | Existe en partie | Un gymnase choisi à la fois (`wizard/steps/ReservationPanel.tsx:7`, `:103`) ; la saisie en fenêtre flottante sur la grille est à vérifier |

**Ce que la maquette n'a pas changé** : le moteur et le contrat backend⇄engine. Aucun point ci-dessus
n'exige de toucher `CONTRACT_VERSION` : ce sont des écrans, des agrégations et des états côté backend et
frontend. Une réserve à vérifier au cadrage de « l'équipe qui ne vaut que pour un plan » : elle doit
arriver au moteur comme une équipe ordinaire du payload, sans champ nouveau.

### 4.5 Comment on construira

Par morceaux. Chaque morceau passe par le cycle normal (cadrage, plan, tests, code). Chaque plan d'écran
cite les planches qu'il suit et les règles de ce fichier. Un écart à une règle se décide avec le
fondateur, jamais en silence.

Quand une partie est livrée, elle quitte ce fichier : le livré gradue vers `specs/courantes/` ou
`frontend/docs/`. Une fois la première livraison faite, les règles d'interface ont pour maison durable
les conventions frontend : la maison probable est `.claude/rules/frontend.md` §2 (normes d'écran), avec
le catalogue des primitives dans `frontend/docs/frontend-components.md` §3. Rien n'est déplacé dans cette
PR.
