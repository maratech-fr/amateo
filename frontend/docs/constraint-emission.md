# Émission des contraintes (frontend) + alignement 3 couches

> **But** : (1) lister ce que le **wizard émet** réellement, et (2) mettre les **3 couches côte à côte**
> (frontend → backend → engine) pour repérer les **scissions** et les **angles morts** — les cas où
> « ce que le front veut » n'est **pas** écrit par le backend ou **pas** compris par l'engine.
>
> Compléments : `engine/docs/constraint-vocabulary.md` (tout ce que l'engine comprend) ·
> `backend/docs/constraint-coverage.md` (besoins gestionnaire couverts) ·
> `docs/architecture/constraint-matrix.md` (verrou de test de l'offre wizard↔engine).

## 1. Ce que le wizard émet (`ConstraintsStep.tsx` → `POST/PUT /api/constraints`)

| Écran / mode | `config` émise | ruleType | Exemple BCCL |
|---|---|---|---|
| **TIME** « Pas avant / Pas après » | `minStartTime` et/ou `maxStartTime` | sélecteur (défaut PREFERRED) | EMB max 17h30 |
| **TIME** « Fini avant » | `maxEndTime` (fin = début + durée) | **HARD** (épinglé) | U15 fini avant 20h30 |
| **DAY** « à éviter » | `forbiddenDays` | sélecteur | SM2 évite vendredi |
| **DAY** « uniquement » | `allowedDays` (whitelist) | **HARD** (épinglé) | Vétérans vendredi uniquement |
| **DAY** « au moins une » | `forcedDays` (« au moins une séance l'un de ces jours ») | **HARD** (épinglé) | au moins une séance lundi ou mercredi |
| **DAY** « à privilégier » | `preferredDays` (P4-312) | **PREFERRED** (épinglé, jamais la valeur d'état) | privilégie le mardi |
| **FACILITY** « préfère » | `preferredVenueId` | **PREFERRED** (épinglé — D1, plus de sélecteur, pastille figée « Préféré ») | Matéo préféré Régionales |
| **FACILITY** « évite » | `forbiddenVenueId` | sélecteur | Vétérans interdits |
| **FACILITY** « impose » | `forcedVenueId` | **HARD** (épinglé) | SM4 → Jean Vilar |
| **FACILITY** « au moins N » | `minAtVenueId` + `minAtVenueCount` (défaut 1) | **HARD** (épinglé) | au moins 1 séance à Armand |
| **COACH_AVAILABILITY** « indisponible » | `unavailableDays` (+ `fromTime`/`untilTime` optionnels, Lot C) — la **cible est le `scope`** (`scope: "COACH"` + `scopeTargetId`), jamais une clé du `config` | **HARD** (épinglé) ; lue par le moteur au chevauchement de la séance en pose libre, à l'heure de début pour l'existant | Coach 01 indispo vendredi ; indispo mardi à partir de 20:00 |
| **COACH_AVAILABILITY** « disponible uniquement » | `availableDays` (whitelist) (+ `fromTime`/`untilTime` optionnels) — cible = `scope` idem | **HARD** (épinglé) | coach dispo seulement le mardi de 20:00 à 22:00 |
| **Cible** | `targetTag` si groupe (sinon `scope`/`scopeTargetId`) | — | groupe FEMININE / REGIONAL |
| **Onglet « Réserver »** | *pas une contrainte* → entité **`Reservation`** persistée serveur (`POST`/`DELETE /api/reservations`), stratifiée par `calendarEntryId` (NULL = plan de base, sinon overlay de période — même stratification que les contraintes). Le backend la sérialise en verrou **HARD** dans les `slotTemplates` du payload moteur (`ScheduleConstraintBuilder`). Verrouille le **créneau entier**, divisible ou non (ALIGN-07) ; partager = co-épingler les N équipes (picker borné à `capacity`) | — | épingle 1 séance ; SM1 seul, ou SM1+SM2 co-épinglés |
| **Écran Gymnases** (hors onglet contraintes) | *aucune contrainte* — `canSplit` devient `trainingSlots[].capacity` côté backend (`canSplit ? capacity : 1`) | — | ADN divisible |
| **Classement équipes** (hors onglet) | `PRIORITY_TIER` **sans** `orToolsWeight` (poids fixes codés en dur côté engine) | — | rangs S/A/B/C/D |
| **Panneau Bien-être** (hors onglet) | `implicitRules` (règles réglables : jour de repos coach, salarié, enchaînement de créneaux, jours d'affilée, jeunes avant les grands) — trois crans Obligatoire / Souhaitée / Ignorée (HARD / PREFERRED / OFF, contrat 1.11 ; `ImplicitRulesPanel.tsx`). ⚠ `salarieDistribution` n'offre que Souhaitée et Ignorée (`isNeverMandatory`, HARD refusé 422) : le moteur en fait un objectif à HARD comme à PREFERRED (ALIGN-22). Une règle réglée Ignorée n'est ni posée ni diagnostiquée | HARD / PREFERRED / OFF | repos coach ≥ 1 jour |
| **Mutualisation / passerelles** (hors onglet) | *aucune contrainte* — le backend émet `sharedBlocks` et `teamLinks` (`ScheduleConstraintBuilder.php`) ; sémantique : `engine/docs/constraint-vocabulary.md` | — | séance de groupe ; deux équipes jamais en même temps |
| **« Garder ses créneaux de saison »** | `SEASON_SLOTS`, jamais saisie dans le wizard : née de « Transférer au planning », toujours datée, son réglage est la photo des créneaux du jour de la demande. Son effet passe par `socleReferenceAssignments` avec `keep` (la photo, jamais les séances du socle relues), émis **en génération pleine d'un plan de période seulement** (`GenerateScheduleHandler.php`, branche `!$isFill`) — en comblement, la même équipe suit le régime socle commun (ALIGN-23) ; la pastille de `PeriodTeams.tsx` ne distingue pas les deux cas | — | équipe qui garde son jour+heure de saison au jour de la demande |

> ⚠️ `ScheduleSlotTemplate` ne porte **plus** les réservations : il ne stocke que les
> **résultats** du solveur, liés à un `Schedule`. L'ancien flux « store client → template au
> lancement » a été supprimé (B2).

## 1bis. Ce que le wizard émet en **mode période** (#8)

En mode période, le wizard écrit sur trois canaux **qui ne sont pas des contraintes** mais qui
modifient la grille et le périmètre servis au solveur. Les ignorer donne une lecture fausse du
tableau d'alignement ci-dessous : une contrainte peut être parfaitement alignée sur les trois
couches et rester sans effet parce que son gymnase est désactivé pour la période.

| Canal | Ce que le front écrit | Effet |
|---|---|---|
| **Grille de la période** | `VenueTrainingSlot` propres au plan de période (création / édition / suppression) | La période **possède** sa grille — copie du modèle de saison prise à la naissance du plan ; l'overlay ne s'unit **jamais** aux créneaux de la saison |
| **Ligne `PlanVenue`** (`PUT /api/plan_venues/{id}`) | `participates: false` (case décochée) + deux **actions** atomiques `POST /api/plan_venues/{id}/reset-grid` (« reprendre la grille ») et `clear-grid` (« vider ») | décocher retire le gymnase de la période **sans toucher sa grille** ; les deux actions sont destructives et emportent les réservations du gymnase en cascade |
| **Copie de règle** (`Constraint` dont `copiedFromId` est posé, lue par `GET /api/constraints?schedulePlanId=`) | Coche d'une règle **copiée à la naissance de la période** (ADR-0008) : l'écran liste les copies que la route sert, à la coche servie, sans relire les règles du planning de saison ni recalculer de défaut (le défaut de la nature du plan — fermeture : tout ; vacances : les règles de tout le club — est posé par le serveur à la naissance, `PlanBirth::copy`) | `PUT /api/constraints/{id}` sur la copie : active/désactive la copie **pour la fenêtre** ; ni le planning de saison ni le `Constraint.isActive` de la source ne sont jamais modifiés |
| **Ligne `PlanTeam`** (`PUT /api/plan_teams/{id}`) | Case cochée / décochée d'une équipe pour la fenêtre (`participates`) | Une contrainte TEAM d'une équipe désactivée est **non applicable** et retirée du payload côté serveur ; **ses réservations et ses séances verrouillées (modèles de créneau) ne partent pas non plus** — planning de saison (`buildForSocle`) comme période (`buildForPeriod`, y compris les HARD hérités de la version source) ; un créneau libre (réservation sans équipe) reste. Décocher les retire d'ailleurs du plan (`TeamUncheck`, annonce `GET …/uncheck-impact`, jeton `?confirm=`) |

Détail des écrans et des arbitrages : `frontend-wizard.md`.

## 2. Table d'alignement 3 couches

Colonnes : le **front** l'émet-il ? · le **backend** le transmet/transforme-t-il ? · l'**engine** l'honore-t-il ?

| Clé / notion | Frontend | Backend | Engine | Verdict |
|---|---|---|---|---|
| `minStartTime` / `maxStartTime` | ✅ TIME | passe | ✅ fenêtre dure / bonus soft | ✅ **aligné** |
| `forbiddenDays` | ✅ « à éviter » | passe | ✅ dur / soft | ✅ **aligné** |
| `allowedDays` | ✅ « uniquement » | passe | ✅ whitelist (interdit le complément) | ✅ **aligné** *(depuis ENG-16)* |
| `preferredVenueId` | ✅ « préfère » (D1 : émis **PREFERRED uniquement**, plus de sélecteur ; HARD refusé en 422 à la source, `ConstraintStateProcessor::assertPreferredVenueIsNotMandatory`) | passe (engine reste défense-en-profondeur : un `preferredVenueId` HARD legacy force toujours) | ✅ +10 soft ; forcé si legacy HARD | ✅ **aligné** |
| `forbiddenVenueId` | ✅ « évite » | passe | ✅ interdit / −10 soft | ✅ **aligné** |
| `forcedVenueId` | ✅ « impose » | passe (D1 : plus d'exclusivité tag — ne réserve plus le gymnase aux autres équipes) | ✅ salle forcée | ✅ **aligné** |
| `unavailableDays` | ✅ coach « indisponible » | passe | ✅ union, dur ; une séance n'est fermée que si **tous** les coachs principaux requis sont bloqués (« un coach suffit », `available_coach_exists`) ; un adjoint seul ne ferme rien (ALIGN-19) | ✅ **aligné** |
| `availableDays` (coach « disponible **uniquement** ») | ✅ coach *(depuis ALIGN)* | passe | ✅ whitelist (intersection) | ✅ **aligné** |
| `maxTeams` / famille `FACILITY_CAPACITY` | ❌ jamais émis (l'écran Gymnases n'émet pas de contrainte) | ❌ famille **retirée** le 2026-08-08 (SEC-13 PR C) — absente de la liste blanche | ❌ retirée du moteur le même jour (commentaire FACILITY_CAPACITY au passé dans `app/main.py`) | ✅ **sans objet** : la divisibilité voyage **uniquement** par `trainingSlots[].capacity` (`canSplit ? capacity : 1`). La famille était honorée par le moteur alors qu'aucun chemin UI ne pouvait la créer — zéro ligne en base |
| `venue_closed` (période) | ✅ (cockpit) | → **retrait des créneaux** du gymnase les jours fermés (`VenueClosureDays`, P2-5 5b #263) | ✅ | ✅ **aligné** *(plus d'expansion `forbiddenVenueId` : `expandClosedVenues` supprimé — le créneau fermé est retiré du payload à la source)* |
| `targetTag` (groupe) | ✅ | → N contraintes TEAM | ✅ (par équipe) | ✅ **aligné** |
| `targetTags` / `excludeTags` (groupe « et aussi » / « sauf », P2-29) | ✅ `ConstraintsStep.tsx` (« et aussi » = intersection `targetTags`, « sauf » = union soustraite `excludeTags` — jamais avec `targetTag` legacy, 422 sinon) | ✅ `ScheduleConstraintBuilder::resolveTagToTeamIds` (∩ `targetTags`) − (∪ `excludeTags`) résout en N contraintes **TEAM**, les deux clés retirées du `config` transmis (D11 : aucune clé de tag ne part au moteur) | ✅ reçoit des contraintes **TEAM déjà éclatées** — zéro clé `targetTags`/`excludeTags` dans le payload engine | ✅ **aligné** |
| `orToolsWeight` (tier) | ❌ jamais émis (nulle part dans `frontend/src`) | ❌ ne l'envoie pas (retiré volontairement) | poids **fixes codés en dur** (`LEVEL_2_OBJECTIVE_WEIGHTS`) | ✅ **sans objet** : la priorité S≫A≫B≫C≫D est garantie côté engine sans transport du poids |
| **`forcedDays`** (« au moins une séance tel jour ») | ✅ mode « au moins une » *(depuis ALIGN-09, HARD seul — pas de sélecteur de règle)* | passe | ✅ compris (dur, somme sur l'UNION par équipe) | ✅ **aligné** *(ALIGN-09)* |
| **`preferredDays`** | ✅ mode « à privilégier » *(P4-312, PREFERRED épinglé)* | passe | ✅ (objectif) | ✅ **aligné** |
| **`maxEndTime`** (« Fini avant X h ») | ✅ « Fini avant » | passe | ✅ fenêtre dure (fin ≤ borne) | ✅ **aligné** *(ALIGN-04)* |
| **`minAtVenueId`** + `minAtVenueCount` (« au moins N à ») | ✅ « au moins N » | passe (validation fail-fast) | ✅ plancher dur, fail-soft si inatteignable | ✅ **aligné** *(ALIGN-05)* |
| **`spacing`** (espacer les jours) | *implicite* (aucune saisie) | — | ✅ malus soft jours consécutifs | ✅ **aligné** *(ALIGN-06, règle implicite)* |
| **`maxConsecutiveDays`** (« pas N jours d'affilée », **dur ou soft**) | ✅ panneau Bien-être (3 crans : Obligatoire / Souhaitée / Ignorée) | passe dans `implicitRules` — **omis quand la règle est OFF** (opt-in : son absence vaut « inactive » ; les quatre autres partent en `OFF` explicite) | ✅ contrainte dure ou malus −6 | ✅ **aligné** *(P2-42, 2026-08-19 — l'angle mort triple d'ALIGN-08 est fermé)* |
| **`travelTime`** (trajet entre gymnases — départage « moindre trajet » + battement) | ACTIVATION *implicite* (aucune saisie ConstraintsStep — DÉRIVÉE de la présence de matrice `venue_travel_time`, saisie/autofill sur l'écran Gymnases) ; RÉGLAGES **choisis** via `TravelRuleNotice` (onglet **Bien-être**, depuis le 2026-09-30 — cran Inactive/Préféré/Obligatoire + battement toléré + temps par défaut, écrit la ligne `travelTime` du plan affiché) | passe dans `implicitRules`, **omis** sans matrice OU si le cran vaut `OFF` — sinon intensité/`toleranceMinutes`/`defaultMinutes` = réglage du plan **?? PREFERRED**/20/20 pour le planning de saison sans ligne (`ScheduleConstraintBuilder::travelRuleOf`) | ✅ départage soft (barème brut) + battement PREFERRED/MANDATORY sur l'écart RETRANCHÉ du battement toléré | ✅ **aligné** *(P2-53 RMM-8, 4 PR, livré le 2026-08-26 ; cran OFF + battement toléré + vélo, 2026-09-30)* |

## 3. Synthèse — scissions & angles morts

- **Aligné** : tout ce que le wizard émet est écrit par le backend et honoré par l'engine. Les scissions historiques « déclaré ≠ effectif » (ENG-10/11/12/13 offre↔engine, **ENG-16** forcedDays↔allowedDays) sont **corrigées** et verrouillées par `constraint_matrix.py`.
- **Scission A — l'engine sait, le front n'émet pas** : plus aucune clé `config` connue de l'engine n'est dans ce cas (`forcedDays`, `availableDays` et `preferredDays` sont exposés).
- **✅ Angles morts résorbés (2026-07-08)** : `maxEndTime` (**ALIGN-04**, mode « Fini avant »), **minimum de séances par gymnase** `minAtVenueId` (**ALIGN-05**, mode « au moins N »), **espacement** `spacing` (**ALIGN-06**, règle implicite soft) sont désormais câblés sur les 3 couches et verrouillés (matrice engine + offre wizard). `max_consecutive_days` (écart **dur** « pas N jours d'affilée ») a suivi le **2026-08-19** (P2-42) — voir la ligne `maxConsecutiveDays` de la table ci-dessus, désormais **aligné** ; aucun angle mort dur ne reste ouvert sur cette famille.
- **✅ `travelTime` — le front active ET règle désormais** (P2-53 RMM-8, 4 PR, livré le 2026-08-26) : l'activation reste dérivée de la matrice, mais l'intensité (Inactive/Préféré/Obligatoire depuis le 2026-09-30) est un vrai levier depuis PR-4 (route `venue_travel_rule_settings`, une règle par plan depuis le lot 9) — l'engine comprenait déjà MANDATORY depuis PR-2, le front peut maintenant le poser, ainsi que le battement toléré et le temps par défaut. Plus un angle mort.

> **Où le vérifier automatiquement — deux verrous complémentaires, aucun ne couvre tout :**
>
> 1. `constraint_matrix.py` + son test figent l'**offre** wizard↔engine (colonnes Frontend↔Engine, cellules **offertes**).
> 2. **Depuis SEC-13 (2026-08-08)** : la **liste blanche `config`** est la source unique des clés acceptées (`backend/src/Service/ConstraintConfigValidator.php`, `SPEC`) — une clé hors liste est refusée en **422 à l'écriture**, et le job CI **dédié et bloquant `engine-semantics`** (`--group contract`) exige, pour chaque clé moteur, la **preuve qu'elle CHANGE le résultat du solveur** (`backend/tests/CrossStack/ConstraintKeysAreHonouredByEngineTest.php`). C'est le seul verrou qui prouve l'**effet**, pas seulement l'offre. Localement : `make -C backend tests-engine-semantics`.
>
> Restent hors verrou automatique : la couche **backend** (targetTag→N TEAM, `venue_closed`→retrait de créneaux, `preferredVenueId` HARD legacy→forcé côté engine, refusé en 422 à l'écriture) et les **angles morts** ci-dessus — c'est le rôle de l'**axe « alignement contraintes » de l'audit** (`/audit`) de les contre-vérifier bout-en-bout à chaque édition.
