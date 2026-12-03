# Les 3 types de planning — référence produit

> **Rôle de ce document** : la trace durable du modèle métier des plannings. C'est LA référence
> à consulter avant tout travail sur la génération : quel type se déclenche quand, ce qu'on y
> manipule, quel besoin il comble.
>
> **Ce doc = le PRODUIT** (déclenchement, manipulation, besoin). **Le modèle TECHNIQUE**
> (entité Plan, versions, pointeur, invariants, vocabulaire) vit dans
> [`ADR-0002 — pattern « Plan »`](../../docs/architecture/adr-0002-pattern-plan.md) — un
> concept = une maison, pas de duplication.
> Mécanique temporelle : [`accueil-cockpit-temporel.md`](accueil-cockpit-temporel.md)
> (CalendarEntry, cockpit) · entités et gardes serveur :
> [`backend-inventory.md`](../../backend/docs/backend-inventory.md) §2.

## Vue d'ensemble

| | 1. Planning principal (socle) | 2. Overlay d'ajustement | 3. Planning de reprise (vacances) |
|---|---|---|---|
| **Déclenchement** | **Automatique** : création du compte / démarrage de saison. Anticipable dès la saison N-1 (transition). | Une **indisponibilité est déclarée d'abord** ; puis **le gestionnaire décide** de s'y ajuster. Rien d'automatique dans le déclenchement. | **Manuel** : le gestionnaire **choisit les semaines** qu'il veut travailler parmi celles disponibles dans les vacances. |
| **Couverture** | **Toute la saison** | **1 semaine** (découpage auto en semaines englobant l'indispo une fois la décision prise) | **1 semaine** choisie à l'intérieur des vacances (ou N semaines identiques, voir règle) |
| **Structure** | Saisie complète (wizard) | **Verrouillée** : équipes, gymnases/créneaux, coachs non modifiables — **exception : les séances/équipe sont ajustables** (3→2, 0 = pas de créneau cette semaine) | Équipes **cochables/décochables** (défaut : **Fanion + importantes**), créneaux gym **redéfinissables** (prêts mairie), coachs lecture seule |
| **Contraintes** | Toutes (permanentes) | **C'est ce qui bouge** : héritées + datées, ajustables pour la semaine | Seul le scope CLUB hérité par défaut (ÉQUIPE/COACH/GYMNASE off) + propres à la période |
| **Ce que ça comble** | Le plan de base de l'année — le process **le mieux rodé** | **Réparer un souci ponctuel** (gym fermé, coach absent) sans toucher le socle | La **reprise progressive** semaine par semaine (vacances, effectif réduit) |
| **Nom par défaut** | `Planning de la saison 20XX-20XX` | **le TITRE de son entrée de calendrier** (décision fondateur 2026-08-23 — une seule identité ; ex. `Matéo indisponible (incident) — du 31 août 2026 au 16 oct. 2026`) | **le TITRE de son entrée** (ex. `Vacances de la Toussaint — du 20 oct. 2026 au 2 nov. 2026`) |

## Règle transverse : le SEGMENT est l'unité

**Tout planning qui n'est pas le socle couvre un SEGMENT — un bloc de semaines calendaires
pleines et contiguës (lundi→dimanche, clamp saison admis aux deux bords) ; la semaine simple est
le segment de taille 1.** Vrai côté API (`CalendarEntryStateProcessor::assertValidWeekChild`,
[ADR-0002](../../docs/architecture/adr-0002-pattern-plan.md)) **et côté écran** : le picker
(`WeekPickerDialog`) propose des SEGMENTS aux ruptures GÉOMÉTRIQUES de l'offre
(`segmentsFromOffer`, `frontend/src/features/cockpit/lib/date.ts`) — semaine d'entame/fin
partielle de l'événement, discontinuité de l'offre (exclusion vacances, filtre temporel) —
**précochés** (pour les VACANCES, le défaut est INVERSÉ — P2-64, détail au point « Reprise (écran
actuel) » ci-dessous), avec deux gestes nommés : **SCISSION** (déplier un segment en ses semaines) et
**FUSION** (assembler des segments adjacents dans l'offre, y compris par-dessus une rupture — le
serveur ne borne que contiguïté + enveloppe). Un segment multi-semaines porte une phrase
pédagogique de présentation (le sur-ferme du solveur sur des semaines qui diffèrent), jamais une
décision. Un enfant naît toujours avec SON plan (rail 1 entrée = 1 plan), quelle que soit la
largeur de son segment.

⚠ **Cette liberté (scinder/fusionner à la main) ne tient pas pour une FERMETURE (`closure`)** —
les VACANCES seules la gardent (décision fermée, [`etat-des-lieux.md`](etat-des-lieux.md) §2). Une
fermeture se découpe en au plus trois segments **IMPOSÉS** : **début** (semaine entamée de tête),
**milieu** (les semaines pleines lun→dim contiguës, UN SEUL plan — un trou de vacances ou une
fenêtre déjà planifiée par un autre plan coupe le milieu en deux runs, chacun son propre plan) et
**fin** (semaine entamée de queue) — jamais une semaine complète isolée, jamais un milieu tronqué.
`WeekPickerDialog` retire Scinder/Fusionner pour ce type ; « Adapter d'un bloc » n'est permis que
si la fermeture ne compte qu'UN segment (422 serveur sinon : « Cette indisponibilité a une semaine
entamée : adaptez-la par début, milieu, fin »). Calcul PUR aux ruptures géométriques seulement,
tenu à la fois par `App\Service\WeekSegmentationRule::segments` (backend, garde 422 des deux
portes) et son miroir déclaré `cockpit/lib/weekSegmentation.ts::weekSegments` (front, qualifie
l'offre du picker), parité mécanique `WeekSegmentationMirrorParityTest`. Détail : « Règle
transverse » ci-dessus reste vraie pour les VACANCES ; pour une FERMETURE, voir
[ADR-0002](../../docs/architecture/adr-0002-pattern-plan.md) (amendement découpage
début·milieu·fin) et `accueil-cockpit-temporel.md` §5bis.

- **Overlay** : une indispo à cheval (jeudi → jeudi suivant) ⇒ **2 overlays auto** (un par
  semaine englobée). On gère le premier ; l'outil **notifie qu'un second planning est
  ouvert à compléter**. Semaine 1 : jeudi–vendredi indisponibles ; semaine 2 : lundi–jeudi
  indisponibles — le vendredi de la semaine 2 **garde ses créneaux du socle**.
- **Reprise (écran actuel)** : le gestionnaire coche des SEGMENTS parmi ceux proposés, éditables
  par scission/fusion — un segment coché devient un enfant, avec son plan. **Le précochage par
  défaut est INVERSÉ pour les VACANCES (P2-64)** : chaque semaine PLEINE contiguë est offerte
  SEULE, précochée — plus de bloc par défaut — et « Fusionner » est le geste qui en reconstruit un
  (« Scinder » réapparaît alors sur ce bloc) ; les semaines ENTAMÉES (début/fin partielles de
  l'événement) restent précochées telles que l'offre les rend, inchangé. Présentation FRONT pure
  (`WeekPickerDialog::offeredSegments`) : `segmentsFromOffer`/`weekSegmentation.ts` (miroir
  backend, FERMETURES seulement) ne bougent pas. **N semaines cochées EN UN SEGMENT = N semaines
  IDENTIQUES** (un planning répliqué, exact si les semaines du segment sont réellement identiques,
  sur-ferme sinon) ; deux segments distincts = deux plannings.

## 1. Planning principal (socle)

- **Déclenchement** : automatique à la création du compte (onboarding wizard) ou au
  démarrage d'une nouvelle saison ; préparable en avance via « Préparer la saison
  suivante » (transition N→N+1).
- **Contenu** : toute la structure du club (équipes, gymnases + créneaux, coachs, liens,
  contraintes permanentes) → génération CP-SAT → plan de saison.
- **Cycle de vie (ADR-0002, livré)** : des **versions** (V1, V2… nom auto) ; **valider = le
  plan pointe** sur la version choisie et les autres sont **supprimées** ; **retravailler =
  une copie de travail**, la version validée reste en vigueur (plus de « Rouvrir ») ; **pointeur null = espace de travail**. Générer ne pointe
  jamais — seul le gestionnaire choisit. Modifier le socle invalide les plans construits
  dessus (confirmation proportionnée).
- **État** : le flux de référence, le mieux rodé — cycle de vie porté par le pointeur du plan ([ADR-0002](../../docs/architecture/adr-0002-pattern-plan.md)).

## 2. Overlay d'ajustement (indisponibilité)

- **Séquence** : (1) l'indisponibilité est **déclarée** (« Signaler une indispo » — gym
  fermé, etc.) — **aucun plan n'existe encore** (ADR-0002 amendé 2026-07-24 : le plan naît
  du geste d'ADAPTER, la déclaration n'est qu'un fait au calendrier, le radar en lit
  l'impact par les contraintes datées) ; (2) **le gestionnaire décide** de traiter cette
  indispo (« Adapter ») — **c'est là que le plan naît** (`POST /schedule_plans`), sans
  version ; (3) l'outil découpe **automatiquement** en autant de plannings que de **semaines
  englobées** ; (4) il gère le premier, est **notifié** des suivants à compléter.
- **Naissance de la V1 — deux voies** ([ADR-0004](../../docs/architecture/adr-0004-period-plan-birth-as-socle-copy.md)) :
  un plan de période vierge peut obtenir sa V1 par le **solve complet** habituel (`generate`), ou
  par **transcription sans solveur** (`POST /api/schedule_plans/{id}/transcribe-from-socle`) — le
  socle POINTÉ recopié à l'identique, moins ce que la sélection de période filtre (équipe
  désactivée, gymnase/jour fermé, réduction de séances), verrous HARD révocables, séances qui ne
  passent plus nommées « à replacer ». **Écran** : un bouton « Partir du planning de
  saison » propose la transcription à côté du bouton de génération tant que le plan est vierge
  (`GenerateStep`) ; l'écran embarqué affiche ensuite le panneau « à replacer » et une modale de
  comparaison avec le socle — détail : `frontend/docs/frontend-workloop.md` §6.7 bis. **Sur une
  fermeture, la transcription est le DÉFAUT** : elle se déclenche automatiquement à l'arrivée sur
  l'étape, sans clic — le bouton manuel reste le geste de repli. **Restriction assumée** : ce
  défaut ne s'applique QU'aux périodes de type fermeture — voir §3 pour les vacances, qui gardent
  le bouton manuel à l'octet près (décision fermée, [`etat-des-lieux.md`](etat-des-lieux.md) §2).
- **Une fois la V1 née — TROIS gestes (générer / transcrire / combler)** :
  après une transcription (ou tout autre solve) qui laisse des séances « à replacer », le
  gestionnaire n'est plus borné à « régénérer entièrement » ou « déplacer une par une » — un
  bouton **« Combler automatiquement »** (`PlanningPage`, visible dès que la dérive porte des
  entrées « à replacer ») déclenche `POST /api/schedules/{id}/fill` : une V+1 où **tout ce qui est
  déjà placé reste EXACTEMENT en place** (les placements de la version source sont épinglés HARD
  **dans le payload du solve seulement**, jamais persistés) et le solveur ne place QUE les trous.
  Miroir « Régénérer » côté rail (savepoint, verrou de génération, Mercure, import — tous
  réutilisés, zéro changement moteur/contrat) mais borné à une version de PÉRIODE ; le socle se
  régénère toujours via `/regenerate`. Détail : `backend/docs/backend-controllers.md` §3,
  `frontend/docs/frontend-workloop.md` §6.7 bis.
- **Validation automatique** : un planning de période (fermeture ou vacances) que personne n'a
  validé **7 jours après le début de la période** est pointé seul sur sa version chargée, les
  autres versions gardées ; jamais le planning de saison, jamais un planning déjà validé une fois
  (même rouvert). Sans version terminée : rien n'est écrit et le radar dit « La période a commencé
  sans planning. ». Détail : `planning-lifecycle-validated.md` §1 ; radar : `accueil-cockpit-temporel.md` §5.1.
- **Manipulation** : structure verrouillée (équipes entières, gymnases/créneaux, coachs) ;
  **exception validée** : le **nombre de séances par équipe** est ajustable — un
  gestionnaire réel passe une équipe de 3 à 2 créneaux, ou supprime les créneaux d'une
  équipe loisir pour la semaine. Les **contraintes** sont l'outil principal d'ajustement.
- **Résultat** : un calendrier secondaire borné à la semaine ; hors des jours d'indispo,
  les créneaux du socle restants **sont conservés**.
- **Re-dater un incident sans le redéclarer** : changer les dates d'une fermeture qui porte déjà
  un plan ne détruit ni le plan ni ses versions — la version pointée survit. Si elle est **en
  vigueur** (validée), aucun signal ne s'affiche (P4-266, décision fondateur : un planning validé
  est muet) ; sinon, le bandeau de `/planning` la signale « à régénérer » SEULEMENT si le
  déplacement fait entrer ou sortir une contrainte datée de la sélection de la période (sinon
  l'empreinte reste à l'identique — prolonger/raccourcir une fenêtre sans y toucher laisse le
  planning muet, règle fondateur « si ça ne change rien, pas de bandeau »). Le geste diffère selon
  la forme de la fermeture :
  - **Un seul bloc** (pas encore découpée en semaines-enfants) : re-datage direct — la fenêtre du
    plan, les contraintes datées nées du même geste et le titre du plan (s'il portait encore le
    libellé auto) suivent la nouvelle fenêtre. Refusé si la fenêtre chevauche un autre plan déjà en
    place, ou si elle ne tiendrait plus dans le découpage début·milieu·fin imposé (§ règle
    transverse ci-dessus).
  - **Déjà découpée en semaines-enfants** : le geste passe par un aperçu puis une confirmation,
    jamais une application directe — chaque ancien enfant reçoit un verdict (conservé, glissé avec
    son plan, absorbé par un nouveau segment, disparu si plus aucun segment ne le couvre, ou un
    enfant neuf naît sans copie) ; la confirmation applique EXACTEMENT ce que l'aperçu a annoncé.
    Les vacances gardent toujours la main sur leur propre fenêtre — jamais bloquées par ce geste.
  - Une racine liée au référentiel des vacances scolaires, ou toute autre identité de la période
    (type, lien vacances), reste gelée par ce mécanisme.
  Geste écran : liste du jour du cockpit (`DayDialog.tsx`), bouton « Modifier les dates de … ».
  Détail technique (endpoints, prédicats, jeton d'aperçu) : [ADR-0002](../../docs/architecture/adr-0002-pattern-plan.md),
  `backend/docs/backend-inventory.md`, `accueil-cockpit-temporel.md` §5bis.
- **Prolonger/raccourcir un bloc pour qu'il ENJAMBE des vacances, en reprenant le planning validé**
  (rail distinct, fondateur 2026-10-27) : contrairement aux deux gestes ci-dessus (qui ne
  connaissent pas le trou de vacances), celui-ci **segmente** la fenêtre demandée en runs en
  retranchant les fenêtres de vacances recoupées, puis chaque run en semaines ; une seule fenêtre
  résultante glisse/rétrécit sans se découper. Sinon, la racine-bloc validée devient une mère
  découpée **sans destruction** : le run déjà travaillé (le « milieu ») garde sa version
  (ré-ancrée, slots intacts), et **chaque autre run naît en COPIE VALIDÉE D'OFFICE** de cette même
  version — amendant, bornée à CE rail, la règle « un segment neuf naît vide » du geste « Déjà
  découpée en semaines-enfants » ci-dessus, qui reste par ailleurs inchangée. Le passé ne bouge
  jamais (début figé si déjà commencée, fin jamais sous aujourd'hui) ; aperçu et application
  partagent le même calcul, jeton recalculé sous verrous. Geste écran : bouton « Dates » sur la
  ligne de plan CLOSURE de « Tous les plannings » et sur la page du planning (`ClosureWindowDialog`).
  Détail technique : [ADR-0002](../../docs/architecture/adr-0002-pattern-plan.md) inv. 2
  (amendement) · `backend/docs/backend-controllers.md` · `accueil-cockpit-temporel.md` §5bis.
- **État** : rodé — découpage hebdomadaire (E1) avec granularité JOUR, contraintes héritées
  cochables, séances par équipe ajustables dans l'écran (champ 1–7 + bascule = 0 séance), défaut =
  tout le club actif, nom auto = le titre de l'entrée (E6). Reste ouvert, non cadré en roadmap : la
  notification des plannings multi-semaines encore à compléter.

## 3. Planning de reprise (vacances)

- **La transcription du socle (§2) reste MANUELLE ici, à l'octet près** (décision fermée,
  [`etat-des-lieux.md`](etat-des-lieux.md) §2) : contrairement à une fermeture, une reprise de
  vacances n'obtient jamais sa V1 automatiquement — le bouton « Partir du planning de saison »
  reste le seul chemin. Deux raisons : de sens (« les vacances sont TOTALEMENT différentes d'un
  incident de saison, c'est un planning TOUT nouveau, régénérer de zéro y est accepté, je ne veux
  pas de copie du socle ici ») et technique (une reprise dont la grille est réécrite en journée
  verrait les séances du soir du socle copiées en verrous HARD hors grille — `OrphanPinGuard`
  refuserait alors 422 « Régénérer » ET « Combler », enfermant le gestionnaire).
- **Séquence** : depuis le cockpit (radar vacances ou clic sur un jour de vacances), le
  gestionnaire **choisit les semaines** à travailler parmi celles des vacances → chaque
  sélection ouvre le wizard en mode période → génération. **Chaque semaine cochée naît
  avec SON plan (c'est le geste)** ; la mère, pur ancrage, **n'a jamais de plan** — sauf
  chemin « d'un bloc » explicite, où le clic Adapter le crée. **Découper une mère au
  plan-bloc commencé (0 version) supprime ce plan et ses réglages** ; revenir au bloc =
  supprimer soi-même chaque semaine puis re-Adapter (jamais de bascule automatique —
  décision fondateur 2026-07-24).
- **Manipulation** : équipes **cochables/décochables** — défaut : **Fanion + importantes**
  (rangs S + A) pré-cochées ; séances/équipe surchargables ; **créneaux gym
  redéfinissables** (un gymnase prêté par la mairie juste pour la fenêtre) ; contraintes
  **héritées** avec un défaut qui ne garde QUE le scope CLUB (équipe, coach et gymnase
  désactivés par défaut — décision fondateur 2026-10-10, un bandeau compte celles encore
  désactivées) + contraintes propres à la période.
- **Exemples réels** :
  - **Toussaint** : 2 semaines différentes → **2 plannings**.
  - **Noël** : 1 semaine blanche (aucun planning) + 1 semaine de reprise → **1 planning**.
  - **Été** : rien pendant l'été, puis **2 semaines de reprise dégradée** → **2 plannings**.
- **Collecte des doléances coachs (E5)** : UN seul bouton **« Doléances »** (radar + bandeau
  wizard) ouvre **une fenêtre unique** à trois onglets — **Doléances** (todo-list par équipe ×
  semaine ; case de sélection par ligne NON traitée + bouton **« Transférer au planning (N) »**
  au pied convertit en masse les cochées en réglages de plan, P2-63 PR 5 — « traité » se lit en
  pastille verte, (dé)marquage manuel au crayon ; + section **« Mutualisations »** — une demande
  par équipe × PÉRIODE, coche « traité »,
  saisissable aussi au nom d'un coach), **Sollicitation** (la campagne : liens tokenisés sans
  login `/doleances/{token}` → page publique pré-remplie, bloc **« Mutualisation (facultatif) »**
  par équipe — partenaires proposés = équipes de la campagne, passerelles `TeamLink` en tête — →
  emails + digest quotidien + relance ; bouton **« Voir la page d'un coach »** = aperçu
  gestionnaire en lecture seule, `/doleances/apercu/{campaignId}?coach=` ; l'onglet n'existe
  qu'une fois la campagne créée et son libellé compte les coachs sans réponse) et **Réglages**
  (création/paramétrage de la collecte : semaines, équipes, date limite). La fenêtre résout
  elle-même sa campagne. Le radar garde en plus son **badge** « X/Y répondu · N à traiter »,
  visible sans clic et hors du repli. Une mutualisation est une demande **informative**, jamais une
  contrainte — le solveur ne la lit pas, rien n'est pré-rempli ; une équipe partenaire supprimée
  depuis n'est jamais purgée, elle est ignorée à l'affichage (décision fermée,
  [`etat-des-lieux.md`](etat-des-lieux.md) §2). Détail :
  [`backend-inventory.md`](../../backend/docs/backend-inventory.md) §2 (entités, token, page publique).
- **État** : rodé — règles COPIÉES à la naissance de la période (elle ne suit plus le planning de saison ensuite, ADR-0008) ; passerelles de la structure, chaque période portant sa case et son intensité, coche par défaut limitée au scope CLUB pour les vacances, équipes activables/
  désactivables et séances ajustables, grille de gymnases possédée par la période (copie du
  modèle de saison, éditable gymnase par gymnase à l'écran), choix des semaines, été inclus,
  défaut équipes = Fanion + importantes, nom auto `{label vacances} — {repère}` (E6), collecte
  des doléances coachs + mutualisations déclaratives + aperçu gestionnaire par coach (E5).
  Reste optionnel, non demandé : un flux guidé « reprise progressive ».

> **Décisions de conception figées de la collecte** — le *pourquoi*
> derrière E5, à ne pas re-poser : **token stocké EN CLAIR** (« copier le lien » doit
> re-fonctionner à tout moment pour WhatsApp, ce qu'un hash interdit ; le privilège est borné par
> construction — n'écrit qu'un souhait, dans le périmètre du token, et meurt à la deadline) ·
> **D1** `sentAt` **par token** (un coach ajouté tardivement garde sa propre date) · **D2** le
> bouton global n'est **pas** un renvoi général — uniquement les jamais-servis (un changement de
> périmètre ne re-notifie pas) · **D3** blocage de relance = **jour calendaire**, pas 24 h
> glissantes · **D5** le récap final **part toujours**, même à 0/8 (c'est le signal d'agir
> autrement) · **D6** deadline **incluse** · **D8** format email validé à la saisie **et** à
> l'envoi. Hors périmètre, non demandés : tracking d'ouverture, préférences de notification, SMS.

