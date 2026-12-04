# ADR-0002 — Pattern « Plan » : un plan nommé, des versions, un pointeur

- **Status**: accepted — Date: 2026-07-12 — **remplacé partiellement par [ADR-0007](adr-0007-cold-socle-in-force.md)**
  pour le cycle de vie du plan de SAISON : valider le socle (inv. 1 pour la garde « tant que le plan pointe »,
  inv. 2 pour la réouverture du socle, inv. 14 pour ce qui détruit les plans de période), la photo de structure et
  « Charger » (inv. 6, 7, 17, 21 pour la restauration), ce que lisent matchs, radar et plans de période (inv. 15).
  Restent en vigueur ici : le modèle Plan → Versions → Pointeur, « valider = pointer », « Retravailler » pour un plan de
  PÉRIODE (le « Rouvrir » n'existe plus), la règle de la version chargée (amendement 2026-11-03, avec l'exception nommée de l'ADR-0007), la grille
  et les règles de bien-être possédées par la période, les verrous d'une période, les amendements de fermeture.
- **Invariant 14 remplacé par l'[ADR-0008](adr-0008-planning-bubble.md)** (2026-11-28, réalisation livrée) : toucher au socle ne supprime plus aucun plan de période, la structure informe les plannings.
- **Décidé avec le fondateur** point par point (session 2026-07-12) ; référence produit :
  [`specs/courantes/types-de-planning.md`](../../specs/courantes/types-de-planning.md).

## Contexte

Le « planning » n'existe pas comme objet de premier ordre : c'est un regroupement implicite
de lignes `Schedule` par `(seasonId, calendarEntryId)`. Conséquences constatées :

- **Le nom n'a pas de maison.** Tentative E6 (nom sur `Schedule.name`) : 2 rounds de revue,
  16 findings, abandonnée (PR #214) — `Schedule` est une *version*, le nom du plan divergeait
  entre baseline, dernière version et liste.
- **Trois pointeurs à sémantique croisée** : `Season.baselineScheduleId`,
  `CalendarEntry.overlayScheduleId`, `Season.liveContextScheduleId` (★) — plus deux statuts
  de cycle de vie (`VALIDATED`, `ARCHIVED`) qui re-disent la même chose que les pointeurs.
- **Vocabulaire flou** (baseline / socle / overlay / version / planning) : le fondateur et le
  code ne parlaient pas de la même chose.
- **Le futur immédiat casse le modèle** : le découpage hebdomadaire (types-de-planning E1 —
  N plannings par vacances, réglages différents par semaine) est impossible tant que les
  réglages de période sont accrochés à la `CalendarEntry` (partagés par toute la fenêtre).

Contexte V0 : hors socle (flux saison), tout peut être reconstruit proprement — décision
explicite du fondateur : « définir un pattern simple identifiable », pas corriger un bug.

## Décision

### Le modèle : Plan → Versions → Pointeur

```
Plan                                    ← l'objet de premier ordre (nouveau)
  id, clubId, seasonId
  type              SEASON | CLOSURE | HOLIDAY
  name              le nom PUBLIC, éditable (pinceau) — « Planning de la saison 2025-2026 »,
                    le TITRE de son entrée de calendrier (depuis le 2026-08-23 — une seule identité ; avant : gabarits « Ajustement {gymnase} — {repère} », « {label} — {repère} »)
  startDate/endDate SA période d'application (SEASON = la saison ; sinon la semaine)
  calendarEntryId?  le DÉCLENCHEUR (l'indispo/les vacances du calendrier) — N plans possibles
                    par déclencheur (2 semaines ⇒ 2 plans) ; null pour SEASON
  chosenScheduleId? le POINTEUR : la version choisie (validée) ; NULL = espace de travail

Schedule (= Version)                    ← existant, recentré
  planId            rattachement au Plan (remplace la dérivation par calendarEntryId)
  versionNumber     STOCKÉ, compteur monotone par plan — V3 reste V3, le suivant est V4
  status            cycle SOLVEUR uniquement : DRAFT → PENDING → GENERATING → COMPLETED | FAILED
  name              devient un label technique auto « V{n} - {date} » (jamais édité)
  + snapshot figé, score, diagnostics, slots, photo de structure (inchangés)
```

### Les invariants (décisions fondateur, verbatim où possible)

1. **Valider = pointer.** Choisir une version ⇒ `Plan.chosenScheduleId = version` **et les
   autres versions du plan sont supprimées**. Pas de statut `VALIDATED`, pas d'`ARCHIVED` :
   « validé » se **dérive** du pointeur (une seule vérité).

   **Exception (pointage automatique d'une période, fondateur 2026-11-03/11) :** la validation
   automatique d'un planning de période (inv. 2, amendement) ne supprime PAS les sœurs : elles
   sont gardées, `Retravailler` puis « Charger » les rend au gestionnaire ; seule la validation MANUELLE les supprime.

   **Ce que l'invariant NE dit PAS** : la structure du club (équipes, gymnases, coachs, contraintes
   permanentes) reste modifiable toute l'année — c'est l'objet de la comparaison
   `snapshotHash` ⇄ empreinte de structure (`SchedulePlanProvisioner::structureHashOfPlan`,
   P4-266), pas de son gel. Un plan de saison en vigueur autorise générer, régénérer, charger et
   préparer une version de plus ([ADR-0007](adr-0007-cold-socle-in-force.md) décision 5) ; générer la
   version même que le plan pointe reste refusé.
2. **Pointeur NULL = espace de travail.** Un plan validé, de saison comme de période, ne se rouvre pas : il se
   retravaille (copie de travail, la version validée reste en vigueur et non modifiable tant que la copie n'est pas
   validée ; [ADR-0007](adr-0007-cold-socle-in-force.md), étendu aux périodes). Aucune route ne remet le pointeur à null. **Aucun pointage automatique** (l'auto-baseline
   au 1er COMPLETED disparaît) — seul le gestionnaire pointe.

   **Amendement (pointage automatique d'une période, fondateur 2026-11-03) :** un planning de
   PÉRIODE (fermeture ou vacances) qu'aucun gestionnaire n'a validé **7 jours après le début de la
   période** est pointé seul, une fois, sur sa version chargée (`PeriodPlanAutoValidator`, tâche
   `app:period-plans:auto-validate`, 00:15 Europe/Paris, chaque club à son jour). **Jamais le plan
   SEASON** (le socle reste un geste du gestionnaire), jamais un plan déjà validé une fois (même
   retravaillé : `auto_validated_date` / `first_chosen_at`), jamais une entrée `ignored`, une mère
   découpée ou une saison archivée. Rien d'autre ne bouge (ni matchs, ni e-mail, ni Mercure) ;
   `first_chosen_at` n'est pas posé (la stat « temps de clôture » reste humaine). Réversible par
   `Retravailler`.

   **Amendement (version chargée, fondateur 2026-11-03) :** dans un plan, **seule la version
   chargée** (l'étoile = la source des verrous, `SchedulePlanProvisioner::lockSourceScheduleIdOfPlan`)
   se modifie, se valide, part au moteur et compte pour les verrous à la génération de saison ; même
   règle pour un plan de période (sa version source). Les autres versions se consultent. Verdict
   unique : `App\Service\VersionEditability` (409 codé `not_loaded_version`, exposé par
   `capabilities.canEdit`). Remplace la règle d'atterrissage du 2026-08-19 : l'écran embarqué de saison
   atterrit sur la chargée, sauf génération en cours ou échec dans la session. Gardé par
   `Integration/LoadedVersionLocksOnlyTest` et `Security/LoadedVersionIsTheOnlyEditableTest`.

   **Exception nommée** : « Ne pas retravailler le planning » (`apply-pending-changes`) écrit la version EN VIGUEUR de tout plan, et seulement
   ce que l'[ADR-0007](adr-0007-cold-socle-in-force.md) décision 8 nomme.

   **Amendement (prolonger une fermeture à travers des vacances, fondateur 2026-10-27) :**
   exception NOMMÉE, bornée au rail NEUF `POST /api/schedule_plans/{id}/window-preview` +
   `POST …/window` (ancré au PLAN d'une FERMETURE, `App\Service\ClosureWindowPlanner`/
   `ClosureWindowApplier` — le rail D3 v2 du `DayDialog`, `RedatePreviewController`/
   `SplitMotherRedatePlanner`, reste INTACT et continue de naître vide ; sa décision fermée
   [`etat-des-lieux.md` §2](../../specs/courantes/etat-des-lieux.md), « un segment neuf naît
   VIDE, jamais une copie », n'est PAS rouverte, seulement bornée à son propre rail). Sur CE
   geste, chaque run d'après-vacances naît en **copie VALIDÉE d'office** de la version EN
   VIGUEUR du plan sœur « milieu » (`App\Service\PeriodPlanSiblingCopier`, COMPLETED sans
   solve, pointée, source de verrous) — jamais un espace de travail : copier le pointage fait
   partie du geste, le gestionnaire ne re-pointe rien. La fenêtre `[newStart, newEnd]` se
   SEGMENTE d'abord en runs contigus en retranchant les fenêtres de vacances recoupées, puis
   chaque run en semaines (même miroir `WeekSegmentationRule` que le découpage début·milieu·fin) ;
   une seule fenêtre résultante ne découpe rien (le plan « d'un bloc » glisse/rétrécit,
   `simpleRedate`). La racine-bloc validée devient alors une mère découpée **sans destruction** :
   le premier segment reçoit un enfant sur lequel le plan existant est RÉ-ANCRÉ (même version,
   slots intacts), chaque autre segment naît enfant+plan, rempli par la copie sœur ci-dessus. Le
   plancher « le passé ne bouge pas » (début figé d'une fenêtre déjà commencée, fin jamais sous
   aujourd'hui) est servi au front (`windowEditable`/`windowLockedReason`/`minEndDate`/
   `closureTitle` sur `SchedulePlanResource`) ; aperçu et application partagent le MÊME calcul
   (jeton recalculé sous `lockClubWindows` puis `lockPlanScope` → 409 si le décor a bougé).
3. **1 Plan de type SEASON par saison.** Créé avec la saison (onboarding / transition N+1).
4. **Deux plans ne se chevauchent jamais** (hors plan SEASON, qui couvre tout par nature) —
   la famille d'une même mère (racine, semaines/segments enfants) exclue de la règle. Tenu à
   la naissance : `App\Service\PeriodWindowUniquenessGuard::assertWindowFree` refuse en 409
   (`window_already_planned`) aux deux seuls sites de naissance — le geste « Adapter »
   (`SchedulePlanStateProcessor::processPost`) et la création d'une entrée-semaine/segment qui
   naît avec son plan (`CalendarEntryStateProcessor::processPost`) —, dans les deux sens, sous
   `SchedulePlanProvisioner::lockClubWindows` (grain club+saison) pris **avant**
   `lockPlanScope`. Le refus nomme le plan déjà en place (titre + fenêtre) et s'affiche à
   l'endroit du geste (`WindowAlreadyPlannedNotice`), reprenant le message serveur tel quel.
   Une fermeture de gymnase datée s'applique à TOUT plan dont la fenêtre la recoupe, quelle que
   soit l'entrée qui la porte — priorité au **périmètre le plus fin** : la reprise gouverne,
   l'incident y entre. Le **FAIT reste libre** : déclarer une fermeture par-dessus une période
   déjà planifiée n'est jamais refusé — seul le **PLAN** d'adaptation est borné.

   **Amendement (fermetures de gymnase, fondateur 2026-11-02) — un seul fait, la capture est
   INVERSÉE, et « Enregistrer vaut geste ».**
   - *Un seul fait.* Un gymnase qui ferme = une `CalendarEntry` `period/closure` + sa contrainte
     `venue_closed`, saisie une fois (carte du cockpit ou jour du calendrier, même formulaire).
     `VenueUnavailability` n'existe plus dans le code ; sa table est supprimée par
     `Version20261108120000` (`docs/ops/deploy.md`).
   - *Capture inversée* (`EffectiveScheduleResolver::resolve`). Une fermeture SANS version ne
     capture plus sa date : le planning en vigueur s'applique (période pointée qui gouverne, sinon
     socle) et c'est le **gymnase** fermé qui sort (`excludedVenueIds`), date par date, depuis
     l'union de toutes les fermetures déclarées. La réouverture fait foi (masque OPEN / mode BLANK
     du plan pointé) ; sous le socle, la fermeture est un fait brut. Vacances et coupures sans
     version capturent toujours (aucun entraînement). Les lecteurs (impact, conflits de personnes,
     de gymnase, occupation du jour) sautent les créneaux exclus.
   - *Enregistrer vaut geste.* Déclarer, re-dater ou élargir une fermeture **retire, dans la même
     transaction**, sur ce gymnase et aux seuls jours fermés NOUVEAUX, les verrous HARD (toute
     origine) de la version chargée et les réservations de chaque plan de période qui gouverne
     ces dates (`App\Service\ClosurePinRemover`, même calcul en lecture pour l'aperçu et en
     écriture à l'enregistrement). **Le socle n'est jamais touché** (`type <> SEASON`). Jamais un
     gymnase désactivé ni un jour décoché à la main (restent inertes, comme P3-20). Le plan devient
     périmé (son empreinte `structureHash` diverge) et se régénère sans ces épingles ; une génération
     du club en cours → 409 `generation_in_progress`, rien d'écrit (le retrait serait annulé par
     l'import). Le gestionnaire doit avoir lu l'aperçu avant d'enregistrer (formulaire) ; au
     re-datage qui retirerait quelque chose, 409 `closure_pins_preview_required` jusqu'à
     confirmation. Chaque retrait est audité (`docs/security/rgpd.md`). Supprimer la
     fermeture plus tard ne remet rien.
   - *Filet.* `OrphanPinGuard` reste : une épingle posée APRÈS la fermeture bloque la génération
     (motif nommant la fermeture) ; fin de l'ancienne exception P2-37 D4 (gymnase fermé toute la
     période = inerte).
5. **Les réglages de période s'accrochent au Plan** (pas au déclencheur calendrier) :
   composition d'équipes (une ligne `PlanTeam` par équipe : participation, séances, plafond par
   jour, figées à la naissance du plan), contraintes gardées/enlevées
   (une COPIE de chaque règle permanente, `constraint.schedule_plan_id` = le plan, servie par `GET /api/constraints?schedulePlanId=`, ADR-0008), sa grille de gymnases (`VenueTrainingSlot` scopé période —
   une COPIE du modèle de saison, cf. plus bas dans ce même invariant, #8) et ses modes de
   gymnase (`PlanVenue`, une ligne par gymnase dans chaque plan de période, servie par `/api/plan_venues`),
   réservations →
   **re-keyés `calendarEntryId` → `planId`**. Chaque plan-semaine a SES réglages.

   **Exception : les contraintes datées restent sur `CalendarEntry`.** Elles décrivent le
   **FAIT** (« Barros fermé du 20 au 26 »), pas la réponse qu'on lui apporte, et le **radar de
   conflits les lit par l'entrée** (`CalendarEntryConflictsController`) pour annoncer
   « cette fermeture gêne 3 séances » — c'est ce qui **déclenche** le geste « ajuster ». Les
   accrocher au plan les rendrait illisibles tant qu'aucun plan n'existe, or le plan naît
   justement de ce geste (voir la section « Rôle de `CalendarEntry` » ci-dessous).

   **Une période POSSÈDE sa grille de gymnases et ses 4 règles de bien-être — copie, jamais
   union.** Le `VenueTrainingSlot` scopé période n'est pas une liste de « créneaux prêtés » qui
   s'ajoutent à ceux de la saison : à la naissance du plan, TOUTE la grille de saison de chaque
   gymnase est **COPIÉE** en créneaux du plan (`App\Plans\PlanBirth::copy`) —
   `ScheduleConstraintBuilder::buildForPlan` ne lit QUE les créneaux du plan, jamais d'union
   saison ∪ période, un gymnase n'a jamais deux jeux de créneaux dans une même période. Un
   réglage par (plan, gymnase), la ligne `PlanVenue` (`mode` `DISABLED`\|`BLANK`\|hériter ;
   ligne au défaut = hériter), agit sur cette copie : DÉSACTIVÉ conserve la grille mais sort le
   gymnase du payload engine ; VIERGE la vide ; `DELETE` (retour à hériter) la revide puis la
   RECOPIE depuis le modèle de saison. Un épinglage (verrou HARD ou réservation) qui ne retombe
   plus sur aucun créneau de cette grille **bloque la génération en 422**, nommant le gymnase et
   le jour (`OrphanPinGuard`, appelé par `GenerateScheduleController`) — jamais filtré en
   silence. **Exception : un gymnase DÉSACTIVÉ, ou fermé toute la période par des jours
   décochés à la main seulement, reste inerte** (tout est conservé, rien ne bloque) ; un gymnase
   fermé toute la période par une fermeture DÉCLARÉE n'est plus inerte (l'ancienne exception
   P2-37 D4 est levée, voir l'amendement « Enregistrer vaut geste » ci-dessous). Même patron pour `ImplicitRuleSetting` (les 4 règles réglables du contrat moteur —
   repos coach, distribution salariés, enchaînements, âge croissant,
   `docs/architecture/constraint-matrix.md`) : l'ancre `schedulePlanId` (NULL = saison) porte,
   à la naissance du plan, une **copie totale** des 4 lignes (valeur saison si déviée, sinon
   défaut) — jamais sparse, pour qu'un plan « tout au défaut » reste distinguable d'un plan
   **legacy** (né avant cette fonctionnalité, zéro ligne, qui **retombe sur la saison**). Une
   fois copiée, la ligne du plan **vit sa vie** : une modification ultérieure de la saison ne
   redescend plus. Le `DELETE` en portée plan **re-copie la valeur saison courante** au lieu de
   supprimer la ligne — l'invariant « une période porte SES 4 règles » ne se brise jamais. NR :
   `Security/PeriodPlanBirthTest`, `CrossStack/ImplicitRulePayloadParityTest` (les deux
   **steps de `blocking-tests`**).

   **Pourquoi copie et pas héritage vivant** : le planning de saison du BCCL a été construit
   hors de l'application, donc ses règles de bien-être n'y sont pas appliquées ; un héritage
   vivant (la période SUIT la saison) aurait fait fuir cet artifice de transcription (seed
   `BcclSeeder`) dans chaque période de reprise sans que le gestionnaire l'ait choisi. La copie
   l'isole : une reprise démarre de la valeur saison du jour, puis devient LA SIENNE. Écran :
   en mode période, l'onglet Bien-être du wizard règle et affiche la COPIE du plan, derrière le
   même ancrage que « Réserver » (le plan résolu avant l'affichage), sans bouton « revenir à la saison » —
   détail : `frontend/docs/frontend-wizard.md`.
6. **La structure (équipes/gymnases/coachs/contraintes permanentes) reste PARTAGÉE**
   (état vivant du club par saison) — **pas de duplication par version**. L'indépendance
   des versions passe par la **copie du froid** de chaque version terminée (table `schedule_state`, sans la structure du club, lue en direct ;
   [ADR-0007](adr-0007-cold-socle-in-force.md), qui a remplacé la photo JSON d'origine) ; « charger » une
   version restaure ces conditions.
7. **L'étoile ★ = la version dont la copie est chargée dans le wizard** (l'espace de
   travail). Ce n'est PAS un pointeur de plan. Avant un chargement qui écraserait des
   réglages jamais générés → **avertissement explicite** (perte assumée si confirmée).
8. **Déblocage du cockpit** : le plan SEASON possède **≥ 1 version terminée**
   (COMPLETED ou FAILED). *Changement assumé vs aujourd'hui (c'était la validation).*
9. **Périodes sans plan** : `cutoff`/`mutualisation` restent des rappels calendrier —
   seuls SEASON/CLOSURE/HOLIDAY portent des plans.
10. **Suppressions** : les vacances (référentiel) ne se suppriment pas ; supprimer une
    **indisponibilité** supprime ses plans et leurs versions (cascade complète :
    slots, diagnostics, photos, réglages). Une période dont le planning est **validé** (le sien ou celui d'une de ses
    semaines) se supprime AVEC ANNONCE : `GET /api/calendar_entries/{id}/deletion-impact` (ligne
    `validated_period_plan`), jeton `?confirm=` exigé sur le `DELETE` (409 `impact_to_confirm` sinon).
11. **Exports** : nom de fichier = **nom du Plan**.
12. **Défauts de nom** (à la création du plan, `SchedulePlanProvisioner` — source unique) :
    SEASON `Planning de la saison {saison}` · CLOSURE et HOLIDAY : **le titre de l'entrée** (2026-08-23 ; anciens gabarits supprimés, plans anciens non migrés) ·
    HOLIDAY `{label vacances} — {repère}`. Le **repère** se lit en clair : une fenêtre couvrant
    exactement une semaine calendaire (lundi→dimanche) donne `Semaine du 17 août 2026`, toute
    autre garde ses deux bornes `du 20 octobre 2025 au 2 novembre 2025`. Le nom du plan est
    ce que TOUT lit (titre, liste des plannings, export, renommage) — jamais celui d'une
    version, qui n'a pas d'identité produit (le sélecteur l'étiquette « V2 — 20 oct. 14:32 »).
    **Conséquence sur l'API** : `POST /api/schedules` n'exige pas de `name` — omis, le serveur
    nomme la version d'après son plan. Un client qui en invente un rouvre exactement le défaut
    que cet invariant ferme (trois le faisaient, et « Version de période » ressortait dans la
    liste des plannings et le nom du PDF).

### Rôle de `CalendarEntry` (conservée, amincie)

`CalendarEntry` = **le calendrier**, pas le planning. Elle porte le **FAIT** ; le Plan porte
la **RÉPONSE**. Découle de l'invariant fondateur « l'indisponibilité est déclarée d'abord,
puis le gestionnaire décide » : le fait existe avant tout plan, et parfois sans plan
(indispo ignorée, semaine blanche, event, cutoff).

- **Garde** : les événements (`kind=event`, marqueurs AG/tournoi) ; la déclaration des
  périodes (closure/holiday/cutoff/mutualisation) ; l'affichage cockpit + radar ; le lien
  vacances scolaires (`schoolHolidayId`, zone) et les relances ; les contraintes **datées
  du fait** (« Barros fermé ») qui alimentent le radar de conflits.
- **Perd** (part au Plan) : `overlayScheduleId` (pointeur), le drapeau de pré-sélection
  d'équipes (la pré-sélection se pose à la naissance du plan), la relation 1:1 avec un planning (→ 0..N plans par entry), et l'accroche des
  réglages de période.

### Vocabulaire (fait foi — à reporter dans `docs/glossary.md` à l'implémentation)

| Terme | Définition |
|---|---|
| **Plan** | LE planning nommé (type + période + nom + pointeur). |
| **Version (Vn)** | Une résolution du solveur (`Schedule`) : « V3 - 10 juil. ». Jamais nommée par l'humain. |
| **Version choisie** | Celle que pointe le plan (= validée). |
| **Espace de travail** | Plan au pointeur null : on génère/compare des versions. |
| **★ / photo chargée** | La version dont les réglages du planning sont chargés dans le wizard (la structure se lit du jour, [ADR-0007](adr-0007-cold-socle-in-force.md)). |
| **Réglages de période** | Coches équipes/contraintes + grille de gymnases (copie, #8) + modes de gymnase d'un plan CLOSURE/HOLIDAY + copie des 4 règles bien-être (inv. 5). |
| **Termes bannis** | *baseline*, *planningName*, *overlayScheduleId*, *liveContext*, statuts *VALIDATED/ARCHIVED*. |

### Repères legacy cités dans le code (à ne pas re-nommer)

Le code (docblocks, commentaires) cite encore ces noms courts posés lors de la construction du
modèle — ils ne correspondent plus à une section de ce document (l'historique des lots vit dans
`git log -p --follow` de ce fichier), mais restent des ancres stables à comprendre en le lisant :

| Repère | Renvoie à |
|---|---|
| **A** (`ADR-0002 lot A`) | La création de `SchedulePlan` et son provisioning automatique (`SchedulePlanProvisioner`) — la fondation du modèle. |
| **B1** (`ADR-0002 lot B1`) | Le compteur de version monotone du plan (`SchedulePlan.lastVersionNumber`, jamais réattribué). |
| **C** (`ADR-0002 lot C`, « le plan naît du geste ») | Le plan CLOSURE/HOLIDAY naît au geste explicite d'« Adapter », jamais à sa première version — `CalendarEntryStateProcessor`/`SchedulePlanStateProcessor`, voir « Rôle de `CalendarEntry` » ci-dessus. |
| **C2/C3** (`ADR-0002 lot C2/C3`) | Les réglages de période (coches équipes/contraintes, créneaux, flag de seed) sont re-keyés `calendarEntryId` → `planId` (inv. 5). |
| **C4** (`ADR-0002 C4`) | `plan.type === SEASON` est l'unique façon de décider « est-ce le socle ? » — `Schedule.calendarEntryId` a disparu. |
| **D-b** (`ADR-0002 lot D-b`) | `CalendarEntry.overlayScheduleId` a disparu — « une période a une version en vigueur » se lit exclusivement via `SchedulePlanProvisioner::chosenOfPeriodPlan`. |
| **#8** | Une période possède SA grille de gymnases et ses 4 règles de bien-être — copie, jamais union (inv. 5). |

### Règles inter-plans & consommateurs (complétées après sweep exhaustif des ~320 usages)

13. **Créer un plan CLOSURE/HOLIDAY exige que le plan SEASON soit pointé** (version
    choisie non-null) — reprend la règle actuelle « les plans secondaires attendent la
    validation du socle ». (La suite de la règle, « les plans secondaires attendent », reste ; ce que la validation du socle supprime ensuite est remplacé par l'[ADR-0008](adr-0008-planning-bubble.md).)
14. **Toucher au socle quand des plans secondaires existent = destruction confirmée** (remplacé par l'[ADR-0008](adr-0008-planning-bubble.md), ce qui suit n'est plus appliqué) :
    remettre le pointeur SEASON à null (re-travailler) ou le changer, alors qu'une période
    **pas encore commencée** (`startDate > aujourd'hui`) **PORTE un plan, validé ou non**
    (`CalendarEntryRepository::findWithPlanNotStarted`) → avertissement proportionné
    (« supprime N plannings ») puis **suppression totale** : les versions, le **PLAN
    lui-même**, et tous les réglages qui s'y ancrent (grille copiée, réservations, modes
    gymnase `PlanVenue`, overrides d'équipes et de contraintes) —
    `OverlayManager::deletePeriodPlanForEntry`. L'**entrée de calendrier survit** : la
    période retombe « à traiter » au radar, à refaire. Une période **déjà commencée** (passée
    ou en cours) n'est **jamais** détruite — annoncée aux coachs et à moitié jouée, elle finit
    sur l'ancien socle. S'applique à la validation d'une version du socle (`ValidateScheduleController`) et à
    « Ne pas retravailler le planning » (`ApplyPendingChangesController`), via un 409
    `changes_to_confirm` et le jeton de la liste vue (`confirmChanges`) — « le premier plan
    secondaire fige le socle » reste vrai. Seul le **froid** supprime, et le socle ne se rouvre plus : voir
    [ADR-0007](adr-0007-cold-socle-in-force.md) décisions 5 et 6.
15. **Module matchs & radars de conflits** : ils **lisent le plan SEASON** (sa version
    choisie). Le comportement en espace de travail (pointeur null) sera **confirmé au
    cadrage du module matchs**. Consommateurs recensés : `MatchConflictDetector`,
    `FixtureConflictsController`, `CalendarEntryConflictsController`.
16. **Onboarding / mode guidé du wizard** : même règle dérivée que le cockpit (inv. 8) —
    le mode guidé s'arrête quand le plan SEASON a ≥ 1 version terminée (aujourd'hui gaté
    sur la baseline auto, qui disparaît).
17. **L'auto-★ reste, l'auto-pointeur meurt** : chaque génération COMPLETED du socle
    continue de pointer la ★ (ses réglages sont les réglages chargés) ; c'est l'ancrage
    automatique du **pointeur de plan** qui disparaît (inv. 2).
18. **Supprimés avec la reconstruction** (« on ne parle plus de baseline ») :
    `SetBaselineController` (désigner une référence sans valider n'a plus de sens —
    valider = pointer) ; le champ `Season.exportPdfUrl` (orphelin) — **l'export « du
    plan » = l'export de sa version choisie** (le fichier porte le **nom du Plan**,
    inv. 11 ; le lien d'export vit sur la version, comme aujourd'hui) ;
    `PurgeOverlaysCommand` → devient une purge de **plans** échus ; la confirmation de
    suppression (409 `changes_to_confirm`) nomme des **plans**, plus des schedules.
19. **RGPD** : la table `plan` entre dans l'export club (`RgpdExportService`) et dans les
    purges (`SeasonDataPurger`, cascades) comme toute donnée club.
20. **Validation pré-solve** (`ValidateConstraintsController`) : filtre par **plan**
    (ses réglages + datées du fait), plus par entry — absorbe la dette P4-13.
21. **« Régénérer » un plan de PÉRIODE repart des DONNÉES EN COURS, jamais de la version regardée**
    (amendement, lot verrous V1/V1bis, 2026-10-10) : une version NUE — celle que crée « Régénérer »
    sur un plan de PÉRIODE — n'a aucun `slotTemplates` propre ; sans greffe, ses verrous HARD ne
    voyageaient qu'en `previousAssignments` (terme SOFT de convergence, `backend/docs/schedule-generation-guide.md`
    §10) et pouvaient se perdre. `ScheduleConstraintBuilder::buildForPlan` (branche période) greffe donc les HARD de la version
    **SOURCE** du plan sur le payload déjà sérialisé, en forme CANONIQUE (`id` dérivé du placement
    `team:venue:jour:HH:MM`, jamais de l'id de ligne — pour que le hash de structure reste STABLE
    d'une régénération à l'autre), dédupliqués par placement (slotTemplates propres et réservations
    du payload priment ; un verrou repassé NONE ne revient pas). La version SOURCE d'un plan (SEASON
    comme PÉRIODE, maison unique `SchedulePlanProvisioner::lockSourceScheduleIdOfPlan`) est le
    pointeur `schedule_plan.lock_source_schedule_id` s'il désigne une version COMPLETED existante
    du même plan, sinon sa dernière version COMPLETED. Ce pointeur est le seul de version chargée, socle comme période ; il se pose de deux
    façons : automatiquement (chaque version qui vient de COMPLETED devient la source) ou par
    « Charger » (tout plan : `POST /api/schedules/{id}/load`, `LoadVersionController`, refusé sur la version en vigueur d'un plan de SAISON ;
    il remet d'abord l'état de travail du plan d'après la copie de la version,
    `PlanStates::restore`, [ADR-0007](adr-0007-cold-socle-in-force.md)). Régénérer en REGARDANT une autre
    version que la source ne change pas la source retenue — le front confirme avant (« vous
    regardez la version N, les données en cours sont celles de la version M… »). `ScheduleResource`
    expose `isLockSource`/`hardLockCount` ; `OrphanPinGuard` et `ScheduleResultImporter` (origine
    `MANUAL` d'un verrou hérité, répare le compteur de verrous posés de la saison) lisent la MÊME
    source.

## Mapping legacy → modèle

Le legacy de la colonne de gauche **n'existe plus**. Le tableau se lit comme une table de
correspondance pour relire du code ou des specs antérieurs.

| Legacy (supprimé) | Ce qui le remplace |
|---|---|
| Regroupement implicite `(seasonId, calendarEntryId)` | `Schedule.schedulePlanId` |
| `Season.baselineScheduleId` + auto-assignation 1er COMPLETED | `Plan(SEASON).chosenScheduleId`, posé par validation seule |
| `Season.planningName` | `Plan.name` |
| `CalendarEntry.overlayScheduleId` (1:1) | `Plan.chosenScheduleId` (N plans par entry via `Plan.calendarEntryId`) |
| `Schedule.status VALIDATED` + `ARCHIVED` (validation archive les frères) | supprimés — valider = pointer + **supprimer** les autres versions |
| `Season.liveContextScheduleId` | ★ conservée (version dont la photo est chargée), rangée sur le plan : `SchedulePlan.lockSourceScheduleId` (colonne `lock_source_schedule_id`) |
| `Season.socleValidatedAt` (gate cockpit, sticky) | dérivé : plan SEASON a ≥ 1 version terminée |
| Réglages sur `calendarEntryId` (overrides, créneaux, seed flag) | re-keyés sur `planId` (**C2/C3** dans le code) ; les contraintes datées du FAIT restent au calendrier (inv. 5) |
| « V3 » dérivé de l'ordre de création | `Schedule.versionNumber` stocké côté serveur (les libellés du front dérivent encore de l'ordre de création — voir Questions ouvertes) |
| `GenerateScheduleHandler` branche sur `calendarEntryId` | branche sur `plan.type` (payload engine **inchangé** — zéro engine, **C4** dans le code) ; `Schedule.calendarEntryId` **supprimé** (colonne droppée) |

## Conséquences

- **Refactor structurant** (axe §7.1 planning lifecycle) : ValidateSchedule/Rework/Regenerate,
  guards read-only, cockpit (radar, DayDialog, SeasonSchedulesModal), écran planning
  (sélecteur de versions, pinceau), GenerateStep, `/api/me`, exports, purges/cascades — à
  découper **en lots** avec NR phase1 à chaque lot.
- **Table `plan`** : club_id → TenantOwnedInterface + policy RLS FORCE (couvert
  automatiquement par `RlsIsolationTest`/`TenantOwnedInterfaceCompletenessTest`).
- **Migration V0** : liberté de reconstruction hors socle. Le flux SEASON est migré
  fidèlement (Plan créé par saison, pointeur depuis l'ex-baseline validée, nom depuis
  l'ex-planningName) ; les overlays existants peuvent être reconstruits.
- **Tests & fixtures à adapter** : `ValidateScheduleTest`, `ScheduleLifecycleGuardTest`,
  `ScheduleReadOnlyGuardTest`, `RegenerateTest`, `LoadVersionTest`, les fixtures
  d'import/démo (seed d'un Plan par saison) et le smoke-solveur (create → generate → poll
  passe par le Plan) ; blocking-tests inchangés sur le fond (tenant/season isolation).
- **Engine : zéro impact** — le contrat backend↔engine (payload, `CONTRACT_VERSION`) ne
  change pas ; seul l'endroit d'où le backend dérive le type de build (plan.type au lieu
  de calendarEntryId) bouge.
- **Ce que ça exclut** : plus AUCUN nom/état de plan porté par une version ; plus de
  pointage implicite ; plus d'`ARCHIVED` (une version non choisie est supprimée à la
  validation, point).

## Alternatives considérées

1. **Nom du plan sur `Schedule.name`** (tentée, PR #214) : rejetée — une version n'est pas
   le plan ; divergences baseline/dernière-version, 16 findings en 2 rounds.
2. **Conteneurs implicites nettoyés** (nom sur Season + CalendarEntry, pas d'entité) :
   rejetée par le fondateur — pattern non identifiable, 3 types traités différemment.
3. **Duplication de la structure par version** (chaque version possède SES équipes…) :
   rejetée — explosion de données, ambiguïté « quelle version j'édite », et la photo D2
   donne déjà l'indépendance recherchée pour ~35 ko/version. Le scénario fondateur
   (V3 = 25 équipes, V4 = 29, recharger V3 → 25, revenir V4 → 29) est couvert par les photos.

## Questions ouvertes (non bloquantes, à trancher au cadrage des lots)

1. ~~Chevauchement CLOSURE × HOLIDAY~~ **Tranché (fondateur, 2026-07-12)** : rien de
   spécial — l'invariant 4 tient (jamais deux plans qui se chevauchent). Un gym
   indisponible pendant une semaine de reprise se gère **dans le plan de reprise
   lui-même** (on y redéfinit les créneaux / une contrainte) — pas de plan CLOSURE
   concurrent, pas de mécanisme dédié.
2. **Découpage hebdomadaire (E1)** — précisé (fondateur, 2026-07-12), livré dans un lot
   ultérieur mais le modèle le porte dès maintenant :
   - un découpage qui implique 2 semaines **crée les 2 plans automatiquement** ; le
     gestionnaire traite le premier ;
   - le système voit alors que le fait X a « un planning validé + un planning en cours »
     et **notifie l'action restante** (radar) ;
   - **un fait est « ajusté »** quand le/les plans qui couvrent le changement sont tous
     créés **et pointés** — état **dérivé** sur le fait (aucun flag stocké : on compte
     les plans du fait dont le pointeur est null).
3. ~~Vieilles versions supprimées à la validation~~ **Tranché (fondateur, 2026-07-12)** :
   aucun besoin de comparaison post-validation — la suppression des versions non choisies
   à la validation est confirmée (la photo de la version choisie suffit).

## Note de nommage (résolution de collision)

Le concept est « le Plan » dans tout ce document, mais l'entité technique s'appelle
**`SchedulePlan`** (table `schedule_plan`). Le nom `Plan`/`plan` était déjà pris par le
**catalogue de facturation** (tiers d'abonnement : `maxTeams`, prix, features) ; ce catalogue
a été renommé **`SubscriptionPlan`** (table `subscription_plan`, route `/api/subscription_plans`)
dans le même lot, pour qu'aucun des deux sens de « plan » ne soit ambigu dans le code.
