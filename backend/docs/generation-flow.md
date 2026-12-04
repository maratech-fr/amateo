# Documentation technique du flux de génération de planning

> Amateo — Symfony 7 + API Platform + Messenger Redis + Mercure SSE. Contexte : BCCL (B CHARPENNES CROIX LUIZET, code FFBB ARA0069036, ligue ARA).

---

## 1. Vue d'ensemble du flux

La génération d'un planning au BCCL suit un pipeline asynchrone en cinq étapes. L'utilisateur clique sur "Générer", le backend délègue le travail lourd à un worker, appelle le moteur de calcul Python, importe le résultat, et notifie le frontend en temps réel.

```
Utilisateur (interface React)
    ↓ POST /api/schedules/{id}/generate
GenerateScheduleController
    ↓ dispatch(GenerateScheduleMessage)
Messenger Bus (async, transport Redis)
    ↓
GenerateScheduleHandler (conteneur messenger-worker)
    ├─ 1. Verrou Redis (ClubGenerationLock)
    ├─ 2. Composition de la demande (EngineRequestComposer → ScheduleConstraintBuilder)
    ├─ 3. POST http://engine:8000/generate
    ├─ 4. Traitement réponse (ScheduleResultImporter)
    └─ 5. Notification temps réel (Mercure SSE)
         ↓
    Frontend (EventSource)
    ↓ Rafraîchissement automatique du calendrier
```

Ce flux est **non bloquant** pour l'utilisateur. La requête HTTP initiale retourne immédiatement. Tout le travail se fait en arrière-plan, dans le conteneur `messenger-worker`.

---

## 2. Étape 1 — Déclenchement

### 2.1 Action utilisateur

Dans l'interface du BCCL, l'administrateur du club ouvre le planning de la saison 2025-2026, vérifie que les équipes (SM1, SM2, SM3, SF1, SF2, SF3, U9M, U9F, U11M, U11F, U13M1, U13M2, U13F, U15M, U15F, U18M, U18F) et les salles (ADN, Jean Vilar, Matéo, Gymnase Nord) sont bien configurées, puis clique sur le bouton **"Générer le planning"**.

### 2.2 Requête HTTP

Le frontend envoie :

```http
POST /api/schedules/550e8400-e29b-41d4-a716-446655440000/generate
Authorization: Bearer <token>
```

### 2.3 Traitement par GenerateScheduleController

Le contrôleur `GenerateScheduleController` commence par **cinq refus synchrones** — aucun ne crée de planning `PENDING` ni de diagnostic, l'appelant reçoit l'erreur immédiatement :

1. **409 Conflict** si la version est celle que son plan **pointe** : c'est le planning en vigueur, il faut d'abord le **retravailler** (`POST /api/schedules/{id}/rework`, copie de travail).
2. **422 Unprocessable Entity** si `GenerationComplexityGuard` juge le problème hors bornes (garde anti-DoS A10 « generation bomb » : plafonds généreux, ~10× un gros club FFBB ; les contraintes y sont comptées **permanentes only**, comme dans le payload).
3. **422 Unprocessable Entity** si `OrphanPinGuard` trouve un **épinglage orphelin** — un verrou ou une réservation qui ne correspond plus à aucun créneau après une refonte de la grille de période. Le message nomme le gymnase et le jour ; c'est au gestionnaire de trancher (planning de période uniquement).
4. **422 Unprocessable Entity** si `CoachInTwoPlacesGuard` trouve un **coach seul à deux endroits en même temps** (aucun autre coach de l'équipe ne peut tenir la séance : `CoachDoubleBookingDetector::holdersFor` rend `null` ; tant qu'un coach la tient, ce n'est pas un conflit) : mêmes réservations et contraintes que ce qui part au solveur, même détecteur que le Récap, qui le disait déjà mais que ces guichets ne traversent pas. Le message nomme le coach et les deux gymnases. La même garde est posée sur `/regenerate` et `/fill`.
5. **422 Unprocessable Entity `{error, blocker: true}`** si `GenerationBlockersGuard::firstBlockerMessage` trouve un blocage que le Récap dit voué à l'échec (décision fondateur 2026-11-02) : jour imposé sans créneau, saturation de la grille, sur-réservation lue sur le payload (volume de période ; compte = réservations PLUS séances HARD de la version chargée lues dans `slotTemplates`, une case posée sur sa propre réservation comptant une fois ; une équipe membre d'un groupe de la portée garde les seules réservations, et au comblement seules les réservations comptent), réservation orpheline, groupe de séances communes inservable, jour imposé vidé (équipe seule ou fenêtre horaire d'un membre de groupe). Même payload que celui du solveur (saison : `buildForPlan` + contraintes permanentes + réservations hors plan ; période : `PeriodConstraintSelector` + `buildForPlan` + réservations du plan hors gymnases désactivés ; comblement : épingles de la version source ajoutées, motif dit avec les mots du geste), même texte que `/api/constraints/validate` (`GenerationBlockersGuard::blockersFor` + `PreSolvePreventionWarnings::detectBlockers`). Rien n'est écrit, rien n'est mis en file. Un build qui lève est journalisé et ne ferme pas le guichet : le moteur tranche. ⚠ Le refus consomme 1 des 5 générations par heure (`ClubQuotaSubscriber` passe avant le contrôleur).

Avant le contrôleur, le contrôle central (`ClubAccessListener`, `kernel.request` priorité 4, d'après `#[ClubFunction(output: Output::SOLVE)]`) a déjà refusé 403 un Membre, puis un club Découverte dont le pool de crédits est à sec ; le plafond horaire par club (`ClubQuotaSubscriber`, priorité 5, 429) se lit sur la même sortie déclarée et passe avant lui. Demander ne coûte rien : le crédit se prend à l'obtention (§5.1).

Ces gardes passées, il exécute trois actions :

1. **Vérification des droits** : l'utilisateur appartient-il au club propriétaire du planning ?
2. **Mise à jour du statut** : `Schedule.status` passe de `DRAFT` à `PENDING`.
3. **Dispatch du message** : un objet `GenerateScheduleMessage` est envoyé sur le bus Messenger async (transport Redis).

Le contrôleur retourne immédiatement :

```json
{
  "message": "Schedule generation queued"
}
```

Code HTTP : `202 Accepted`. L'utilisateur peut fermer son navigateur, la génération continuera.

---

## 3. Étape 2 — Traitement asynchrone (GenerateScheduleHandler)

Le handler `GenerateScheduleHandler` s'exécute dans le conteneur Docker `messenger-worker`. Il consomme les messages de la file Redis `async` un par un.

### 3a — Verrou Redis (ClubGenerationLock)

Avant tout traitement, le handler tente d'acquérir un verrou Redis :

```
SET schedule_generation:club:{clubId} <token> NX EX {timeoutSeconds + 60}
```

- La **valeur** est un token aléatoire (16 octets hex) : seul le détenteur du token peut libérer le verrou (compare-and-delete atomique en Lua).
- `NX` : uniquement si la clé n'existe pas encore.
- `EX` : expiration automatique après `timeoutSeconds + 60` secondes, soit **810 s** avec le timeout par défaut de 750 s (safety net en cas de crash du worker).

**Si le verrou est déjà tenu** (une autre génération pour le même club est en cours), le handler :
1. Remet `Schedule.status` → `PENDING`.
2. Lève une `RecoverableMessageHandlingException` : Messenger **réessaiera** le message plus tard.

Il n'y a donc **pas d'échec** pour l'utilisateur ; il n'existe pas de diagnostic `engine_busy` : la seconde demande attend simplement son tour.

> Exemple concret : si l'administrateur du BCCL clique deux fois rapidement sur "Générer", la seconde génération reste en `PENDING` et sera rejouée par le worker une fois la première terminée. Cela évite de surcharger le moteur et de corrompre les données, sans faire échouer la demande.

### 3a-bis — Garde de redélivrance

Le verrou acquis, le handler relit `Schedule.status` **à l'instant même** (fresh read, pas la copie chargée avant le verrou) : si le statut est déjà `COMPLETED`, le handler **n'appelle pas le moteur** — il journalise un `info` et acquitte le message sans rien publier sur Mercure.

Ce cas se produit sur une **redélivrance Messenger** : un worker tué (SIGKILL, OOM) **après** avoir flushé `COMPLETED` mais **avant** d'acquitter le message fait revenir le message dans la file, et sans cette garde le handler re-résoudrait le même planning — écrasant au passage une éventuelle retouche manuelle faite entre-temps. **Seul `COMPLETED` bloque** : les trois contrôleurs qui dispatchent une génération (`GenerateScheduleController`, `RegenerateController`, `FillPeriodPlanController`) posent tous `PENDING` **avant** le dispatch, donc un `COMPLETED` à l'entrée du handler ne peut désigner qu'un travail déjà terminé. `GENERATING` (un SIGKILL en plein solve ne déclenche aucun `catch`/`finally` — la redélivrance est précisément ce qui sort le planning de cet état), `FAILED` et `PENDING` continuent tous vers le solve normal.

Gardé par `RedeliveredGenerationTest` (bloquant, `docs/testing/blocking-tests.md`). Détail produit : `specs/courantes/generation-pipeline.md` §3.

### 3b — Construction du payload (ScheduleConstraintBuilder)

Le verrou acquis, `EngineRequestComposer::compose` (lecture seule : ni la version ni la base ne bougent ; il lève `EngineRequestNotComposable` si la période a disparu ou si la version de départ est introuvable) compose la demande destinée au moteur — l'entrée figée, puis les greffes de convergence — et rend un `ComposedEngineRequest` ; le handler en fige le snapshot, son empreinte et la greffe. Le payload lui-même est construit par `ScheduleConstraintBuilder`.

> ⚠️ **Deux branches.** Ce qui suit décrit la branche plan de saison de `buildForPlan` (plan de base). Le compositeur dérive la
> branche du **PLAN** (`SchedulePlanProvisioner::periodEntryIdOf`, ADR-0002 C4 — plus de
> `Schedule.calendarEntryId`, colonne droppée) : si le plan de la version est une PÉRIODE, il
> bascule sur la branche période de `buildForPlan`, qui **contourne le cache
> d'entrées** et lit **la grille de la période et elle seule** — les `VenueTrainingSlot` ancrés à
> son `schedulePlanId`, **jamais d'union** avec les créneaux de saison (feature #8). Sur ce chemin,
> la branche période greffe en plus les verrous HARD **hérités** de la version SOURCE du plan —
> lot verrous V1/V1bis, détail `backend/docs/schedule-generation-guide.md` §10. Détail dans `backend/AGENTS.md`.
>
> **Cas comblement (fill).** Sur une génération de comblement (`GenerateScheduleMessage::fillSourceScheduleId` posé), le compositeur greffe en plus, APRÈS le hash de snapshot (§3c), le bloc `socleReferenceAssignments` — les placements `{teamId, dayOfWeek, startTime}` (sans `venueId`) de la version **pointée** du plan SEASON (`EngineRequestComposer::socleReferenceSlots`, `ScheduleConstraintBuilder::withSocleReferenceAssignments`). Le solveur y répond par un bonus d'objectif de **phase 1** par tier (`add_socle_reference_bonus`, `SOCLE_REFERENCE_TIER_WEIGHTS`, engine `weights.py`) — détail : `backend/docs/backend-controllers.md` (« Référence socle du comblement »).

> **Cas « garder ses créneaux de saison » (génération PLEINE d'un plan de période).** La même clé `socleReferenceAssignments` porte, pour chaque équipe qui a la règle `SEASON_SLOTS` retenue par la sélection, la **PHOTO** rangée dans la règle à sa création (`App\Plans\SeasonSlotPhoto::entriesOf`, `ScheduleConstraintBuilder::withSeasonSlotKeepReferences`) : `{teamId, dayOfWeek, startTime, venueId, keep: true}`, triées sur `slotId`. Elle n'est **jamais relue sur le socle** à la génération (une version du socle validée depuis la photo ne la change pas) ; une entrée dont le gymnase n'existe plus dans la saison, ou dont l'équipe est hors de la demande, n'est pas émise. Une règle sans photo (base non convertie) fait lever la composition en nommant `app:plans:convert-period-rules`. Le bloc n'entre pas dans le hash de snapshot (greffe post-hash, comme le comblement). Gardé par `SocleReferencePayloadParityTest`.

Voici ce que fait la branche de base, dans l'ordre :

1. **Salles actives** (`venues[]`) : récupère toutes les salles du club pour la saison active. Il n'y a **pas de fenêtres par défaut** : chaque salle est sérialisée avec ses créneaux d'ouverture réels (`VenueTrainingSlot`) dans une clé `trainingSlots` — liste éventuellement **vide** si aucun créneau n'a été saisi (la salle est alors inutilisable par le solveur).

   > Exemple : ADN expose `trainingSlots: [{dayOfWeek: 2, startTime: "17:00", durationMinutes: 300, capacity: 1}, …]` — uniquement les créneaux effectivement déclarés dans le wizard.

2. **Équipes actives** (`teams[]`) : récupère toutes les équipes avec leur âge minimal (`ageMin`, de leur catégorie), leur nom, leur jour de match dérivé de leur habitude de match, seul porteur, nul sans habitude (`matchDay`), et un `forcedVenueId` toujours nul (le gymnase imposé vit dans la règle) et leur nombre de séances hebdomadaires (`sessionsPerWeek`). Le contrat allégé (1.12) ne porte ni catégorie, ni âge maximal, ni genre, ni niveau, ni lien de saison : le solveur ne les lit pas, et leur changement ne périme donc aucun planning. Elles portent aussi leur plafond de séances par jour (`maxSessionsPerDay`, contrat 1.10), émis **seulement au-delà de 1** : la valeur de la période (`PlanSelection::$maxPerDayOverrides`) l'emporte, sinon celle de la saison (`EffectiveTeamSessions::maxPerDay`) ; un club resté à 1 garde un payload, donc une empreinte, identique.

   > Exemple : SM3 part avec `sessionsPerWeek: 2` et son `ageMin` ; son niveau `HONNEUR` ne part pas.

   Une équipe (ou un gymnase) **décochée** du plan généré, planning de saison compris, ne part pas, ni ses séances, ni les règles et passerelles qui la visent (`ScheduleConstraintBuilder::buildForSocle`, mêmes filtres que la demande d'une période) ; la coche vit sur la ligne `plan_team` / `plan_venue` du plan, jamais sur l'équipe ou le gymnase. Un plan sans équipe cochée, ou sans gymnase coché, est refusé 422 avant le moteur (`GenerationBlockersGuard`).

3. **Entraîneurs actifs** (`coaches[]`) : récupère tous les entraîneurs, sérialisés avec leur **identité et métadonnées seules** (nom, `isEmployee`, `maxDaysOverride`, etc.). Leurs indisponibilités ne sont **pas** portées par l'objet coach : ce sont des contraintes `COACH_AVAILABILITY` dans `constraints[]`. Les liens d'encadrement (`TeamCoach`) sont eux aussi sérialisés en contraintes dédiées.

   > Exemple : l'objet coach de Coach 05 ne contient que son identité. Son indisponibilité du vendredi voyage dans `constraints[]` (`COACH_AVAILABILITY`, `scopeTargetId` = Coach 05, `config: {unavailableDays: [5]}` — la cible est le scope, SEC-13), et ses encadrements SM1 (MAIN) / SM2 (ASSISTANT) en contraintes issues de `TeamCoach`.

4. **Contraintes utilisateur** (`constraints[]`) : `ConstraintRepository::findPermanentByClubSeason` — **uniquement les contraintes permanentes** (`calendarEntryId IS NULL`) **du planning de saison** (chaque règle est rangée dans son plan, `schedule_plan_id`), jamais `findByClubSeason`. Une contrainte **datée** appartient à une période du cockpit et ne doit JAMAIS alimenter la génération du plan de base. Résout ensuite les tags `CLUB` en contraintes `TEAM` individuelles (voir [constraints.md](./constraints.md) section 4). Sérialise au format v2.

5. **Créneaux existants** (`slotTemplates[]`) : récupère les `ScheduleSlotTemplate` existants avec leur `lockLevel` (enum `NONE` | `SOFT` | `HARD` — il n'existe pas de valeur `LOCK`). Les créneaux `HARD` sont figés, le solveur ne peut pas les déplacer (en pratique seuls `NONE` et `HARD` atteignent le payload : le `SOFT` est rejeté à l'écriture). Les réservations (`Reservation`) sont fusionnées dans la même liste, comme des pins `HARD`. **Un template HARD d'origine `RESERVATION` (`lockOrigin`) est sauté** (base ET période, `ScheduleConstraintBuilder::buildPayload`) : l'import du résultat écrit ce template au même placement que la `Reservation` durable, et le reprendre l'enverrait deux fois au moteur ; seule la `Reservation` durable alimente l'épingle (incident d'un club pilote, `ReservationPinsNotDoubledTest`). Les HARD `MANUAL` (work-loop) et `UNKNOWN` (origine indécidable) restent repris.

   > Exemple : le créneau du SM1 le mardi 20h00-22h00 à Matéo est verrouillé (`lockLevel: "HARD"`) par l'administrateur. Le solveur doit le conserver tel quel.

6. **Niveaux de priorité** : il n'y a **pas** de clé `priorityTiers` top-level dans le payload. Les `PriorityTier` du club (S, A, B, C, D) sont sérialisés comme des **contraintes** de type `PRIORITY_TIER` dans `constraints[]`. Leurs poids ne sont pas envoyés (`orToolsWeight` volontairement omis) : le solveur applique des poids **codés en dur** côté engine — S=10000, A=1000, B=100, C=10, D=1 — un poids par tier serait accepté puis ignoré.

7. **Métadonnées** : ajoute `version: "1.12"` (`ScheduleConstraintBuilder::CONTRACT_VERSION`, alignée sur `engine/CONTRACT_VERSION`), `clubId`, `seasonId`, `solverSeed` et `solverTimeoutSeconds`.

Le payload complet pèse généralement entre 50 et 200 Ko de JSON selon la taille du club.

### 3c — Snapshot SHA-256

Le payload construit **à ce stade** (avant la greffe de convergence ci-dessous) est hashé en SHA-256 par `ScheduleConstraintBuilder::structureHash` (maison unique de l'empreinte de structure, partagée avec `structureHashOfPlan`) : elle **ignore `version`** (un numéro de contrat n'est pas de la structure) et **les `slotTemplates` non HARD** (une séance NONE est un résultat du solveur, relu à la génération suivante ; le payload, lui, les garde). Elle **trie les `constraints` par id** : l'ordre lu en base n'est pas de la structure. Le constructeur trie d'ailleurs ses lectures AVANT de sérialiser (contraintes, créneaux de gymnase de la saison ou de la période ; côté placement, `MatchPlacementPayloadBuilder` trie chacune des siennes) : sans `ORDER BY`, PostgreSQL rend l'ordre physique, qui change dès qu'une ligne est réécrite — la même donnée donne la même demande au moteur (`EngineRequestOrderIsStableTest`, `EngineRequestReferenceTest` contre les demandes de `backend/tests/Fixtures/engine-requests/`). Comme le payload n'envoie plus les champs que le solveur ne lit pas (contrat 1.12), ils n'entrent plus dans l'empreinte ; les noms, eux, y restent. « Régénérer » est grisé seulement si l'empreinte est égale ET que le planning n'a pas été modifié à la main. Le hash est stocké sur l'entité `Schedule` dans le champ `snapshotHash`, et le payload lui-même est conservé dans `snapshotData`.

**À quoi ça sert ?**

- **Debug** : si un utilisateur dit "la génération d'hier donnait un meilleur résultat", on peut comparer les hash pour voir si les données d'entrée ont changé (nouvelle équipe, nouvelle contrainte, nouvel entraîneur).
- **Détection de changement** : c'est ce hash (`ScheduleConstraintBuilder::fingerprint` : le hash de structure sans les clés libres — noms, adjoints, salarié, véhiculé, jours maximum, temps de trajet — plus la règle de trajet), recomparé à l'empreinte de structure PAR PLAN (`SchedulePlanProvisioner::structureHashOfPlan`, servie par `GET /api/schedule_plans/{id}/structure-hash`), qui alimente le garde « structure inchangée » (bouton Régénérer grisé, bandeau « à régénérer » de `/planning` — P4-266) — pas une optimisation future, un mécanisme déjà en place.

⚠ **`snapshotData` seul n'est PAS ce qui a été envoyé au moteur.** Après le hash, le compositeur greffe `previousAssignments` (régénération) ou `socleReferenceAssignments` (comblement) — une préférence de CONVERGENCE, volontairement tenue HORS du hash pour ne jamais le faire diverger de l'empreinte de structure (`structureHashOfPlan`). Cette greffe est persistée à part (`Schedule.payloadGraft`, colonne `payload_graft`, extraite par différence de clés entre le payload post-greffe et `snapshotData`) : `Schedule::engineInput()` = `snapshotData` + `payloadGraft` est la **seule** reconstitution fidèle de l'entrée RÉELLE du solve — c'est elle que consomme `FeedbackController` pour un signalement, jamais `snapshotData` seul. Un planning `COMPLETED` généré avant cette colonne a `payload_graft` à `NULL` : le passé n'est pas reconstitué a posteriori (la greffe part de la dernière version `COMPLETED` du plan, qui devient CE planning une fois terminé — la rejouer le grefferait sur lui-même).

---

## 4. Étape 3 — Appel au moteur de calcul

### 4.1 Requête HTTP

Le handler envoie un POST synchrone (depuis le point de vue du worker) vers l'engine :

```http
POST http://engine:8000/generate
Content-Type: application/json

{
  "version": "1.7",
  "clubId": "bccl-uuid",
  "seasonId": "2025-2026-uuid",
  "solverSeed": 42,
  "solverTimeoutSeconds": 650,
  "venues": [
    {
      "id": "uuid-adn",
      "name": "Gymnase ADN",
      "trainingSlots": [
        {"dayOfWeek": 2, "startTime": "17:00", "durationMinutes": 300, "capacity": 1},
        {"dayOfWeek": 3, "startTime": "14:00", "durationMinutes": 480, "capacity": 1},
        {"dayOfWeek": 5, "startTime": "17:00", "durationMinutes": 300, "capacity": 1}
      ]
    }
  ],
  "teams": [
    {
      "id": "uuid-sm3",
      "name": "SM3",
      "sessionsPerWeek": 2,
      "tags": ["SENIOR", "MASCULINE", "HONNEUR"],
      "priorityTier": "C"
    }
  ],
  "coaches": [
    {
      "id": "uuid-coach-05",
      "firstName": "Coach 05",
      "lastName": "Martin",
      "isActive": true,
      "isEmployee": false
    }
  ],
  "constraints": [
    {
      "scope": "TEAM",
      "scopeTargetId": "uuid-sm3",
      "family": "DAY",
      "ruleType": "HARD",
      "config": {"allowedDays": [3]}
    },
    {
      "scope": "TEAM",
      "scopeTargetId": "uuid-sm3",
      "family": "TIME",
      "ruleType": "HARD",
      "config": {"minStartTime": "20:00"}
    },
    {
      "scope": "COACH",
      "scopeTargetId": "uuid-coach-05",
      "family": "COACH_AVAILABILITY",
      "ruleType": "HARD",
      "config": {"coachId": "uuid-coach-05", "unavailableDays": [5]}
    }
  ],
  "slotTemplates": [
    {
      "teamId": "uuid-sm1",
      "venueId": "uuid-mateo",
      "coachId": "uuid-coach-05",
      "dayOfWeek": 2,
      "startTime": "20:00",
      "durationMinutes": 120,
      "lockLevel": "HARD"
    }
  ]
}
```

Points d'attention sur ce format :

- les salles portent leurs créneaux réels dans `trainingSlots` (`{dayOfWeek, startTime, durationMinutes, capacity}`) — pas de `availabilityWindows` ni de `closedDays` ;
- les coachs sont réduits à leur **identité** : leurs indisponibilités voyagent en contraintes `COACH_AVAILABILITY`, leurs encadrements en contraintes issues de `TeamCoach` ;
- il n'y a **pas** de clé `priorityTiers` top-level (les tiers sont des contraintes `PRIORITY_TIER` dans `constraints[]`) ;
- le schéma Pydantic de l'engine est **`extra="forbid"`** : toute clé inconnue fait rejeter le payload.

### 4.2 Timeout et gestion d'erreur

Le timeout de l'appel HTTP côté backend est de **750 secondes** par défaut (`GenerateScheduleMessage.timeoutSeconds`). Il doit dépasser le **pire chemin** du moteur, somme des phases (palier adaptatif le plus haut, solve diagnostique, sonde et best-effort, chaînage, deux passes de choix du coach stocké `_settle_holds`) : ≈ **710 s** en majorant, donc sous 750 s (attente HTTP) et sous 810 s (verrou) — gardé par `GenerationLockOutlivesTheSolveTest` qui lit les constantes du moteur. Côté engine, le budget du solveur CP-SAT est **adaptatif** selon la taille du problème (`n_teams × n_venues`) : 60 s (≤ 50), 180 s (≤ 200) ou 600 s au-delà — le `solverTimeoutSeconds` du payload (650 par défaut) n'est qu'un **plafond**, jamais le budget effectif.

Note importante sur les réponses HTTP : `EngineClient` lit la réponse avec `toArray(false)` — il ne lève **pas** d'exception sur un statut HTTP d'erreur générique. Toute réponse JSON sans clé `status` (par exemple un corps d'erreur Pydantic qui ne serait pas un 422, improbable en pratique) est traitée comme `status: "failed"`, donc planning `FAILED` avec un diagnostic `engine_failed`. Il n'existe **pas** de diagnostic `engine_validation_error`.

⚠ **Exception pour `/generate` (P4-340)** : `EngineClient::solve()` détecte spécifiquement un **422** (refus de CONTRAT Pydantic — un champ du payload hors contrat, p.ex. `implicitRules.maxConsecutiveDays.intensity:"OFF"`, le moteur n'acceptant que `HARD`/`PREFERRED`) et lève `EngineRequestRejectedException` **avant** d'appeler `toArray()` ; `GenerateScheduleHandler` la rattrape pour poser un diagnostic `engine_rejected` **LISIBLE**, nommant le(s) champ(s) en cause (le `loc` Pydantic sans `body`, déduplié, borné à 5) sans jamais faire fuir la valeur refusée, le message anglais de Pydantic ni l'URL interne du moteur. `engine_rejected` est un refus **déterministe** (pas de « relancez »), exclu de `SERVICE_FAILURE_TYPES` côté front (`frontend/src/features/planning/lib/serviceFailure.ts`, gardé par `EngineFailureTypeMirrorTest`). **Cette détection est limitée à `solve()`** : `placeMatches()` et `validateAssignment()` gardent leur propagation inchangée — un 422 sur ces deux rails retombe sur le traitement générique ci-dessous (roadmap P4-341).

| Réponse engine | Traitement backend | Diagnostic créé |
|----------------|-------------------|-----------------|
| `200 OK` + `status: "completed"` | Import des créneaux | Aucun (ou diagnostics métier) |
| `200 OK` + `status: "failed"` | Import diagnostics, statut `FAILED` | `conflict` + liste équipes non placées |
| `422 Unprocessable Entity` sur `/generate` (refus de contrat Pydantic) | Détecté par `EngineClient::solve()`, statut `FAILED` | `engine_rejected` (lisible, champ nommé) |
| `422 Unprocessable Entity` sur `/place-matches` ou `/validate-assignments` (corps sans `status`) | Traité comme `failed`, statut `FAILED` | `engine_failed` |
| `500 Internal Server Error` (corps sans `status`) | Traité comme `failed`, statut `FAILED` | `engine_failed` |
| Timeout HTTP ou erreur de TRANSPORT (> 750 s, hôte injoignable, connexion refusée — `TransportExceptionInterface`) | Statut `FAILED` | `engine_timeout` |
| Exception moteur NON traduite (ni transport, ni 422 de contrat) — ex. réponse `200 OK` au corps non-JSON | Statut `FAILED` | `engine_error` (libellé stable sans URL ni détail d'infra ; substance technique dans le log serveur) |

> Exemple concret : si le BCCL ajoute une contrainte `HARD` "SM3 uniquement le mercredi après 20h" et que le mercredi soir est déjà saturé par SM1, SM2, SF1 et SF2, le solveur peut déclarer le problème infaisable (INFEASIBLE côté CP-SAT). Il retourne alors `status: "failed"` avec un diagnostic listant SM3 comme équipe non placée.

---

## 5. Étape 4 — Traitement de la réponse (ScheduleResultImporter)

### 5.1 Cas : statut "completed"

Le moteur a trouvé un planning valide. `ScheduleResultImporter` exécute les opérations suivantes dans une transaction Doctrine :

1. **Suppression des anciens créneaux libres non ré-émis** : les `ScheduleSlotTemplate` existants dont `lockLevel = "NONE"` et que l'engine n'a **pas** ré-émis dans sa réponse sont supprimés. Tous les créneaux `lockLevel != "NONE"` (verrouillés) sont préservés.

2. **Import des nouveaux créneaux** : pour chaque `slot` dans la réponse engine, création (ou mise à jour) d'un `ScheduleSlotTemplate` :
   - `teamId`, `venueId`, `coachId`, `dayOfWeek`, `startTime`, `durationMinutes`
   - `lockLevel` repris de la réponse (défaut `"NONE"` : les nouveaux créneaux ne sont pas verrouillés)
   - **Origine d'une séance verrouillée** (`lockOrigin`, maison unique de la règle) : `RESERVATION` seulement si une réservation **du plan de la séance** occupe sa case (équipe, gymnase, jour, heure `H:i`) — le socle est le plan de saison (ses réservations portent son identifiant), l'id du plan de la séance sinon (`ScheduleResultImporter::reservationPlacements`, club et saison gardés) ; une réservation d'un autre plan sur la même case ne compte pas. Sinon `MANUAL` si la version chargée portait cette case en `MANUAL`, sinon `UNKNOWN`. Exemple : une séance de période sur la case d'une réservation du socle n'est pas `RESERVATION` (`MANUAL` si l'épingle l'était, `UNKNOWN` après un comblement). Les lignes déjà enregistrées avec une origine fausse ne sont pas réparées : elles se corrigent à la régénération suivante — tout critère aval doit donc lire « une réservation du plan occupe la case », jamais `lockOrigin = RESERVATION`.
   - **Tolérance d'arrivée tardive** d'une séance verrouillée : lue dans le snapshot figé de la version (épingles `HARD`, clé `placementKey`), pas dans les réservations — l'empreinte `structureHashOfPlan` reste ainsi égale au `snapshotHash` après greffe, comblement et réservation du plan.

   Il n'y a **pas** de champ `source` sur `ScheduleSlotTemplate`.

   > Exemple : le moteur place SM3 le mercredi 20h00-22h00 à ADN. Un nouveau `ScheduleSlotTemplate` est créé avec ces valeurs.

3. **Import des diagnostics** : les `diagnostics[]` retournés par l'engine (avertissements sur des contraintes `PREFERRED` violées, par exemple) sont transformés en entités `ScheduleDiagnostic`.
   - **« La réservation gagne »** (ADR-0001, amendement 2026-10-30, contrat 1.8) : quand un verrou HARD (réservation ou verrou manuel) rend une règle dure insatisfiable, le moteur ne renvoie PAS `failed` — il produit le planning (`completed`), tient le verrou et émet un diagnostic `rule_sacrificed` (règle levée) ou `blocked_by_reservation` (séance restée non placée, la réservation d'une autre équipe prenant la seule case compatible). `DiagnosticMessageBuilder` préfère le message du moteur et ne compose le sien que s'il est vide. Sans verrou en cause, l'échec nommé du §5.2 demeure. Cas d'un groupe (bloc de mutualisation) dont tous les membres sont réservés sur une case sans coach de l'union au début : planning produit et une alerte `rule_sacrificed` de groupe (`teamId` absent, case portée par `venueId`/`dayOfWeek`/`startTime`), importée comme les autres ; le Récap (`PreSolvePreventionWarnings::sharedBlockWithoutCommonServableCase`) ne l'annonce plus comme un échec, mais annonce encore un groupe réservé sur trop de cases ou deux groupes imbriqués réunis par une seule case réservée.

4. **Mise à jour du planning** :
   - `Schedule.status` → `COMPLETED`
   - `Schedule.score` → valeur du score objectif (ex: `117679`)
   - `Schedule.solverNbVariables` / `solverNbConstraints` / `solverNbConflicts` / `solverWallTimeMs` → métriques brutes du solveur. **Il n'existe pas de champ `solverMetrics`** : ce sont quatre colonnes distinctes, et l'historique par génération vit dans l'entité `SolverMetric` (alimentée par `SolverMetricsRecorder`).

5. **Le crédit fait partie du résultat** (`GenerateScheduleHandler`, `OutputCreditLedger::settle`). Import des créneaux, statut `COMPLETED` et crédit Découverte (+1 au club du MESSAGE, offre bridée seulement) s'écrivent dans UNE transaction tenue sur la connexion ; la photo de structure et la publication Mercure viennent APRÈS le commit, hors transaction. Une version qui n'aboutit pas (§5.2, §5.3) ne coûte aucun crédit. Une erreur du registre annule tout : la version finit « échouée » au message générique, les créneaux d'avant restent, le message est acquitté. Un `COMPLETED` redélivré ne reprend jamais un second crédit (garde de redélivrance, §3a-bis). Le refus « crédits épuisés » se juge avant la mise en file, au contrôle central (`ClubAccessListener`), jamais dans le handler.

6. **L'extinction de « La structure du club a changé »** (`GenerateScheduleHandler`, après le pointage de la version source des verrous : `SchedulePlanProvisioner::clearStructureChange` → `StructureMark::clear`). Une version `COMPLETED` née au plus tard dans la même seconde que la marque `schedule_plan.structure_changed_at` l'éteint (`<=` : `schedule.created_at` et la marque sont rangés à la seconde, une régénération lancée juste après une suppression éteint donc la marque) ; une version née avant la marque, ou une génération en échec, n'éteint rien. La transcription d'un planning de période (`PeriodPlanTranscriber`) l'éteint de la même façon. Écriture SQL bornée au club du contexte.

### 5.2 Cas : statut "failed"

⚠ Il n'existe **pas** de statut `"infeasible"` sur le fil : le schéma de sortie du moteur est un `Literal["queued", "generating", "completed", "failed"]` (`engine/app/schemas/output_schema.py:152`) — une instance INFEASIBLE arrive en `status: "failed"` avec ses diagnostics — sauf si un verrou HARD en est la cause directe (voir « La réservation gagne », §5.1 : le statut est alors `completed`).

Le moteur n'a pas pu produire de planning complet.

1. **Import des diagnostics** : les diagnostics incluent obligatoirement la liste des équipes `unplaced` (non placées) et les contraintes `HARD` en conflit.

   > Exemple : `{"type": "conflict", "severity": "ERROR", "message": "SM3 cannot be placed: no available slot matches HARD constraints DAY+TIME", "unplacedTeams": ["uuid-sm3"]}`

2. **Mise à jour du planning** :
   - `Schedule.status` → `FAILED`
   - `Schedule.score` → `null`

3. **Préservation des créneaux** : contrairement au cas `completed`, **aucun créneau existant n'est supprimé**. L'administrateur conserve son ancien planning et peut l'ajuster pour résoudre le conflit.

### 5.3 Cas : engine inaccessible, en timeout, ou réponse non interprétable

Deux branches distinctes dans `GenerateScheduleHandler`, selon la NATURE de l'exception :

- **`TransportExceptionInterface`** (Symfony HttpClient) : couvre aussi bien un dépassement de
  délai (> 750 s) qu'un engine injoignable (conteneur arrêté, réseau coupé, DNS cassé) — les deux
  lèvent la MÊME exception de transport, donc le MÊME diagnostic `engine_timeout` (pas de
  distinction « trop lent » vs « injoignable » côté diagnostic).
- **Toute autre exception non traduite** — ni une erreur de transport, ni un refus de contrat 422
  (`EngineRequestRejectedException`, §4.2) — par exemple une réponse `200 OK` au corps non-JSON
  (page d'erreur HTML d'un proxy devant l'engine) : diagnostic `engine_error`, avec un libellé
  STABLE qui ne recopie jamais l'URL/l'hôte interne du moteur ni le message brut de l'exception
  (celui-ci irait sinon jusqu'à `auto.generationFailure.firstError` d'un signalement, lisible par
  le support). La substance technique (type d'exception, message d'origine) est journalisée
  côté serveur (`make logs SERVICE=messenger-worker`).

Dans les deux cas :

1. Crée un `ScheduleDiagnostic` du type retenu ci-dessus.
2. Met à jour `Schedule.status` → `FAILED`.
3. Libère le verrou Redis.
4. Publie l'échec via Mercure (même libellé stable que le diagnostic).

---

## 6. Étape 5 — Notification temps réel (Mercure SSE)

Quel que soit le résultat (succès ou échec), le handler publie un événement Mercure à la fin du traitement.

### 6.1 Topic

Le publieur émet toujours sur le topic **exact** d'un planning (`MercureTopic::for`, foyer unique — D-10) :

```
/clubs/{clubId}/schedules/{scheduleId}
```

> Exemple pour le BCCL : `/clubs/bccl-uuid/schedules/550e8400-e29b-41d4-a716-446655440000`

Le frontend ouvre **UN seul** `EventSource` par session, abonné au **sélecteur TEMPLATE du club**
(`/clubs/{clubId}/schedules/:id`, le groupe nommé URLPattern 1.0 `:id` —
`MercureTopic::selectorForClub`) obtenu
via `GET /api/mercure/auth` (champ `topicTemplate`) — toutes les générations du club arrivent sur
la même connexion, sans en connaître les ids à l'avance (`frontend/src/features/planning/lib/scheduleStream.ts`).

### 6.2 Payload SSE

L'update Mercure est **privé** (réservé aux abonnés autorisés du topic club) et porte **cinq**
champs : `scheduleId`, `status`, `score`, `unplaced`, `warnings` (`ScheduleProgressPublisher::publish`).
`scheduleId` est nécessaire depuis que l'abonnement est un TEMPLATE partagé par tous les plannings
du club (§6.1) — sans lui, l'événement ne dirait pas de quel planning il parle. Il n'y a ni
`timestamp`, ni liste de `diagnostics` (elles se consultent via l'API).

**Cas succès :**

```json
{
  "scheduleId": "550e8400-e29b-41d4-a716-446655440000",
  "status": "COMPLETED",
  "score": 117679,
  "unplaced": 0,
  "warnings": []
}
```

**Cas échec :**

```json
{
  "scheduleId": "550e8400-e29b-41d4-a716-446655440000",
  "status": "FAILED",
  "score": null,
  "unplaced": 2,
  "warnings": ["Schedule generation timed out."]
}
```

### 6.3 Comportement frontend

Le frontend maintient la connexion `EventSource` unique décrite en §6.1 et retombe sur le polling
react-query si le flux se coupe — comportement propre à la zone frontend, détaillé (clés
react-query invalidées, repli, diagnostic observable) dans
[`frontend/docs/frontend-data.md`](../../frontend/docs/frontend-data.md) §5 « Suivi temps réel de
la génération ».

---

## 7. Cas d'erreur et diagnostic

Voici un tableau récapitulatif de tous les cas d'erreur possibles, avec leur cause, leur statut final, et le diagnostic créé.

| Cas | Cause | Statut résultant | Diagnostic | Action recommandée |
|-----|-------|-----------------|------------|-------------------|
| **Version en vigueur** | La version est celle que son plan **pointe** (ADR-0002 inv. 1) | — (refus synchrone **409**, rien n'est mis en file) | Aucun | La retravailler d'abord : `POST /api/schedules/{id}/rework` |
| **Problème hors bornes** | `GenerationComplexityGuard` (A10) : le club/saison dépasse les plafonds anti-« generation bomb » | — (refus synchrone **422**) | Aucun | Réduire le périmètre. Les plafonds sont ~10× un gros club FFBB : les franchir signale une donnée aberrante, pas un usage normal |
| **Épinglage orphelin** | `OrphanPinGuard` (#8) : un verrou ou une réservation ne correspond plus à aucun créneau de la grille de période | — (refus synchrone **422**) | Aucun | Le message nomme le gymnase et le jour : redéfinir les créneaux, ou retirer l'épinglage |
| **Club déjà en génération** | Verrou Redis `schedule_generation:club:{clubId}` tenu par un autre worker | `PENDING` (retry Messenger via `RecoverableMessageHandlingException`) | Aucun | Rien à faire : la demande sera rejouée automatiquement à la fin de la génération en cours |
| **Timeout HTTP (> 750 s)** | Problème trop complexe pour le solveur CP-SAT (budget adaptatif 60/180/600 s dépassé côté engine) | `FAILED` | `engine_timeout` | Simplifier les contraintes `HARD`, augmenter le nombre de salles, ou réduire le nombre d'équipes |
| **Payload invalide (422)** | Réponse engine sans clé `status` (corps d'erreur Pydantic) — improbable car le payload est construit par `ScheduleConstraintBuilder` | `FAILED` | `engine_failed` | Comparer le `snapshotData` au schéma engine (contrat 1.12, `engine/CONTRACT_VERSION`) |
| **Engine inaccessible** | Conteneur `engine` arrêté ou crash | `FAILED` | `engine_error` | Vérifier l'état des conteneurs Docker (`make logs SERVICE=engine`) |
| **Planning infaisable** | Contraintes `HARD` mutuellement exclusives | `FAILED` | `conflict` + liste équipes non placées | Relâcher une contrainte `HARD` en `PREFERRED`, ou ajouter des ressources (salle, coach) |
| **Partiellement résolu** | Ressources insuffisantes pour toutes les équipes | `COMPLETED` (score bas) | `unplaced` diagnostics | Accepter le planning incomplet, ou ajouter des créneaux/salles |
| **Verrou Redis expiré** | Worker crashé en cours de génération | — (la génération suivante peut acquérir le verrou) | Aucun | Le verrou s'auto-expire après `timeoutSeconds + 60` s (≈ 810 s par défaut) |

> Exemple concret au BCCL : l'administrateur ajoute une contrainte `HARD` "Aucune équipe féminine à Jean Vilar" et une autre `HARD` "SF3 doit s'entraîner à Jean Vilar". Ces deux contraintes sont contradictoires. Le solveur retourne `infeasible` avec un diagnostic `conflict` indiquant que SF3 est `unplaced`. L'administrateur doit alors choisir : supprimer la contrainte sur Jean Vilar pour SF3, ou changer la règle globale sur les équipes féminines.

---

## 8. Cycle de vie du statut d'un planning

Le champ `Schedule.status` suit un cycle de vie strict à **cinq** états.

```
DRAFT ──► PENDING ──► GENERATING ──► COMPLETED
                          │
                          └──► FAILED
```

| Statut | Signification | Qui le définit |
|--------|---------------|----------------|
| `DRAFT` | Planning créé, jamais généré | API Platform (création de l'entité) |
| `PENDING` | Génération demandée, message en file d'attente Redis | `GenerateScheduleController` (ou le handler si le verrou club est tenu) |
| `GENERATING` | Le worker `GenerateScheduleHandler` est en cours d'exécution | `GenerateScheduleHandler` (début du traitement) |
| `COMPLETED` | Le moteur a retourné un planning valide, les créneaux sont importés | `ScheduleResultImporter` (cas succès) |
| `FAILED` | Erreur à n'importe quelle étape (timeout, infaisabilité, engine down, etc.) | `GenerateScheduleHandler` ou `ScheduleResultImporter` (cas échec) |

**« Validé » n'est pas un statut** (ADR-0002 inv. 1) : c'est le **plan** (`schedule_plan`) qui **pointe** la version faisant foi (`chosen_schedule_id`), et une version pointée reste `COMPLETED`. Il n'y a pas non plus d'archive : valider **supprime** les versions sœurs.

La version que son plan pointe **bloque `POST /generate`** : la requête est refusée en `409 Conflict` — il faut d'abord la **retravailler** (`POST /api/schedules/{id}/rework`, copie de travail ; la version validée reste en vigueur).

### 8.1 Transitions possibles

- `DRAFT` → `PENDING` : l'utilisateur clique sur "Générer".
- `PENDING` → `GENERATING` : le worker consomme le message Redis.
- `GENERATING` → `COMPLETED` : le moteur retourne un planning valide.
- `GENERATING` → `FAILED` : n'importe quelle erreur (verrou, timeout, infaisabilité, engine down).
- `COMPLETED` → `PENDING` : l'utilisateur reclique sur "Générer" pour regénérer.
- `FAILED` → `PENDING` : l'utilisateur reclique sur "Générer" après avoir corrigé le problème.

> Note : il n'y a pas de transition directe `COMPLETED` → `DRAFT`. Une fois qu'un planning a été généré, il reste au minimum en `FAILED` s'il est réinitialisé.

### 8.2 Affichage frontend

Le frontend utilise ce statut pour afficher des indicateurs visuels :

- `DRAFT` : badge gris "Brouillon".
- `PENDING` : badge jaune "En attente" avec spinner.
- `GENERATING` : badge orange "Génération en cours..." avec barre de progression indéterminée.
- `COMPLETED` : badge vert "Planning généré" avec score affiché.
- `FAILED` : badge rouge "Échec" avec bouton "Voir les détails du conflit".

---

## 9. Référence des entités et services impliqués

| Classe | Rôle | Conteneur |
|--------|------|-----------|
| `GenerateScheduleController` | Point d'entrée HTTP, dispatch du message | `php-fpm` |
| `GenerateScheduleMessage` | DTO du message async | — |
| `GenerateScheduleHandler` | Worker qui orchestre les 5 étapes | `messenger-worker` |
| `ClubGenerationLock` | Verrou Redis par club | `messenger-worker` |
| `EngineRequestComposer` | Composition de la demande engine (`ComposedEngineRequest`) | `messenger-worker` |
| `ScheduleConstraintBuilder` | Construction du payload engine | `messenger-worker` |
| `ScheduleResultImporter` | Import des résultats du solveur | `messenger-worker` |
| `Schedule` | Entité planning (statut, score, hash) | — |
| `ScheduleSlotTemplate` | Entité créneau (jour, heure, salle, équipe, coach) | — |
| `ScheduleDiagnostic` | Entité diagnostic (type, sévérité, message) | — |
| `MercureHub` | Publication SSE | `messenger-worker` |

---

## 10. Commandes utiles pour le debug

> ⚠️ `redis-cli` n'est **pas installé** dans l'image `php-fpm` : les commandes Redis se lancent depuis le conteneur `redis` lui-même (`docker compose exec redis redis-cli …`). Par ailleurs le transport Messenger utilise les **Redis Streams** (stream `messages`), pas une liste — `LRANGE messenger_messages` ne retourne rien.

### Voir les messages en attente dans Redis

```bash
docker compose exec redis redis-cli XLEN messages
docker compose exec redis redis-cli XRANGE messages - + COUNT 10
```

### Forcer la consommation d'un message

⚠ Invariant **un seul consommateur du transport `async` à la fois** (ADR-0003 §2) : le rattrapage des
placements au démarrage du worker et les gardes de redélivrance supposent qu'aucun autre
`messenger:consume async` ne tourne — un second consommateur lancé pendant un run les contredit.

```bash
cd backend && make exec
# Dans le conteneur php-fpm :
php bin/console messenger:consume async --limit=1
```

### Vérifier l'état du verrou Redis

```bash
docker compose exec redis redis-cli GET schedule_generation:club:{clubId}
```

### Supprimer manuellement un verrou bloqué

```bash
docker compose exec redis redis-cli DEL schedule_generation:club:{clubId}
```

### Voir les logs du worker

```bash
make logs SERVICE=messenger-worker
```

### Voir les logs de l'engine

```bash
make logs SERVICE=engine
```

### Rejouer une génération avec le même payload

```bash
cd backend && make exec
# Dans le conteneur, extraire le hash et reconstruire le payload :
php bin/console debug:container ScheduleConstraintBuilder
# Puis appeler manuellement l'engine avec curl pour isoler un problème.
```
