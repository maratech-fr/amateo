# `config` d'une contrainte — la liste blanche (SEC-13)

> Source de vérité du code : `App\Service\ConstraintConfigValidator`.
> Cette page explique le POURQUOI ; la liste qui fait foi est dans la classe.

Le `config` était le seul champ du formulaire de contrainte sans aucune
validation. Mesuré sur l'API réelle le 2026-08-07 : `{"maxStartTme": "19:00"}`
— une lettre en moins — rendait **201**, la contrainte s'affichait « Rien après
19h · HARD · active », et le solveur plaçait la séance à **20:00**. Le
gestionnaire distribue un planning en croyant une règle appliquée ; elle n'existe
pas. Depuis SEC-13, toute clé hors liste est refusée **à l'écriture** en 422,
avec le nom de la clé et les réglages acceptés pour la famille.

## La table

| Famille | Clé | Type attendu | Lue par |
|---|---|---|---|
| **TIME** | `minStartTime` `maxStartTime` `maxEndTime` | `HH:MM` | moteur (`constraints/` — paquet) |
| **DAY** | `preferredDays` `forbiddenDays` `forcedDays` `allowedDays` | liste d'entiers 1-7 (lundi = 1) | moteur (`constraints/`, `objective.py`). **`preferredDays` émis par le wizard depuis P4-312** (mode JOUR « à privilégier », `PREFERRED` soft ; refusé en `HARD`, cf. matrice d'intensité plus bas). **`forcedDays` crédite les verrous (ALIGN-16, patron P4-97)** : une séance déjà verrouillée le jour imposé satisfait la règle, aucune contrainte posée par-dessus — détail du mécanisme et du diagnostic quand le jour est vidé par ailleurs : `engine/docs/constraint-vocabulary.md` §DAY |
| **COACH_AVAILABILITY** | `unavailableDays` `availableDays` | liste d'entiers 1-7 | moteur (`constraints/` — paquet). **Honoré seulement pour un coach PRINCIPAL d'au moins une équipe (ALIGN-19)** : un coach adjoint partout a une indisponibilité jamais lue par le moteur, signalée Indicative au récap et à l'écran Contraintes des matchs — détail : `engine/docs/constraint-vocabulary.md` §COACH_AVAILABILITY |
| **FACILITY** | `forcedVenueId` `forbiddenVenueId` `preferredVenueId` `minAtVenueId` | UUID de gymnase | moteur (`constraints/` — paquet). **Une seule liste des clés qui nomment un gymnase** : `ConstraintConfigValidator::uuidKeys()`, lue par le constructeur de la demande et le sélecteur de période (une règle qui nomme un gymnase désactivé est écartée) et par la suppression d'un gymnase : la règle part avec lui, annoncée « contrainte qui nomme ce gymnase » (`VenueConfigConstraintStep`, `CascadePlan::forVenue`) |
| **FACILITY** | `minAtVenueCount` | entier ≥ 1 | moteur |
| **FACILITY** | `type` (`venue_closed`) · `startDate` · `endDate` | constante · `AAAA-MM-JJ` | **backend seul** (`VenueClosureDays`) — une fermeture datée DÉRIVE un défaut de jours fermés (jamais stockée telle quelle) ; le réglage du plan (la ligne `PlanVenue` : `participates`, `closureLifted`, `dayOverrides`) peut le contredire jour par jour — la composition des deux vit dans `PlanVenueClosures::effectiveStateForPlan/Entry` (l'indisponibilité déclarée est INFORMATIVE), et c'est l'état EFFECTIF qui ne produit aucune ligne de payload pour les jours fermés. **Suit le re-datage d'une racine CLOSURE (D3 v1)** : quand `startDate`/`endDate` de cette contrainte valent EXACTEMENT l'ancienne fenêtre de l'entrée, ils sont recalés sur la nouvelle (`CalendarEntryStateProcessor::redateEntryPairedConstraints`) — une fermeture datée plus finement par le gestionnaire (dates différentes) reste intouchée. **P4-300 — MATCHS** : trois consommateurs distincts lisent le FAIT BRUT de cette même contrainte via `PlanVenueClosures::closureIntervals` (dates du `config`, repli legacy = fenêtre de l'entrée porteuse, **jamais** la composition des lignes `PlanVenue` ci-dessus) : `MatchPlacementPayloadBuilder` (fusion dans `venues[].unavailabilities` du payload `/place-matches`), `ConflictRadarLoader` (radar, famille `VENUE_UNAVAILABLE`) et `FixtureStateProcessor` (refus 422 du placement manuel) — ainsi que l'endpoint lecture `GET /api/venue_closures` |
| **COACH_AVAILABILITY** | `fromTime` `untilTime` | `HH:MM` | moteur — bornent l'indisponibilité dans la journée |
| **toutes** | `targetTag` | libellé de groupe non vide | **backend seul** — éclaté en N contraintes par équipe, puis RETIRÉ du payload (`ScheduleConstraintBuilder`). **Forme HISTORIQUE, toujours lue** : équivaut à `targetTags: [x]` |
| **toutes** | `targetTags` | liste de tags | **INTERSECTION** — l'équipe doit porter TOUS ces tags (ex. `["SENIOR","COMPETITION"]`). Mélanger avec `targetTag` → **422** (jamais d'ambiguïté silencieuse) |
| **toutes** | `excludeTags` | liste de tags | **UNION soustraite** de la cible (ex. `targetTags:["ADULTE"], excludeTags:["LOISIR_ADULTE"]` → les adultes en compétition, sans le loisir adulte). **Sans `targetTags`** : la base est TOUTE la saison, moins les exclus |
| **SEASON_SLOTS** | `takenOn`, `seasonSlots` | écrites par le serveur seul | **la PHOTO** des séances de l'équipe dans le planning de saison en vigueur le jour de la demande (`App\Plans\SeasonSlotPhoto`) : `takenOn` = `AAAA-MM-JJ` (jour du club), `seasonSlots` = liste `{slotId, dayOfWeek 1..7, startTime 'HH:MM:SS', venueId}`, une entrée par (jour, heure), vide si l'équipe n'a aucune séance ou si aucun planning de saison n'est en vigueur. **Aucune clé n'est acceptée de l'API** : un `config` reçu est ignoré et remplacé par la photo (`ConstraintConfigValidator`, `ConstraintStateProcessor`). Toujours datée : 422 sans date, 422 sur un changement de famille vers elle ou depuis elle ; la photo est reprise quand l'équipe visée change, pas pour un renommage ni une coche. Le moteur ne lit pas ce `config` : la génération émet la photo en `socleReferenceAssignments` (régime `keep`, détail `engine/docs/constraint-vocabulary.md` §Référence socle ; `backend/docs/generation-flow.md` §3b) |


> ⚑ **Résolution des cibles par tag — foyer UNIQUE** (`TeamTagResolver::resolveConstraintTeamIds`) :
> « (∩ `targetTags`) − (∪ `excludeTags`) », tri contractuel des
> teamIds conservé. Le **payload solveur** (`ScheduleConstraintBuilder`) ET le **verdict du gate de
> période** (`PeriodConstraintSelector::clubTagVerdict`) passent par ce foyer — leur parité est un
> step bloquant (`PeriodGatePayloadParityTest`). **Le contrat moteur ne bouge pas** : les 3 clés de
> tag sont retirées à la sérialisation, le moteur ne reçoit que des contraintes d'ÉQUIPE résolues.
> Refus à l'écriture (422) : nom hors du catalogue fermé des tags (`TeamTagService::catalog`, le même
> pour tous les clubs — un nom du catalogue est connu même sans rien d'enregistré) · `targetTags ∩ excludeTags` non vide · mélange
> `targetTag`+`targetTags` · résolution VIDE sur la saison courante · **clé de tag sur la famille
> `COACH_AVAILABILITY`** (ALIGN-21 : la résolution ne produit que des lignes d'ÉQUIPE — une
> disponibilité coach ciblée par groupe serait acceptée puis sans effet ni avertissement ; une
> disponibilité vise un coach, le scope). Le no-op+warning du builder reste en backstop (une
> résolution peut se vider APRÈS coup — équipes désactivées).

## Quelle INTENSITÉ pour quelle clé — la matrice muette

Une clé de la liste blanche n'est pas honorée à tous les crans. Le moteur range les règles par
`ruleType` **avant** de les appliquer : le chemin dur ne lit que HARD
(`engine/app/solver/constraints/targeting.py`), le chemin souple filtre `ruleType == "PREFERRED"`
strictement et ne connaît qu'une poignée de clés (`engine/app/solver/objective/terms/preferred.py`). Une clé
posée au mauvais cran tombe donc entre les deux : **elle s'affiche comme active et ne fait rien**.

| Clé | Cran refusé | Pourquoi elle serait muette |
|---|---|---|
| `maxEndTime` | hors HARD | le chemin souple ne lit que `minStartTime`/`maxStartTime` |
| `forcedDays` | hors HARD | les règles DAY dures ne sont collectées que pour HARD ; le souple ne lit que `preferredDays` |
| `allowedDays` | hors HARD | rangée en fenêtre de temps côté dur (sautée par le filtre de cran), jamais lue côté souple |
| `forcedVenueId` | hors HARD | la carte des gymnases imposés n'est nourrie qu'en HARD ; la règle est son seul porteur (l'équipe n'a plus de champ de gymnase imposé : un `forcedVenueId` envoyé aux API des équipes, des règles de match ou des habitudes de match est refusé 422, jamais ignoré) |
| `preferredDays` | **en HARD** | symétrique : le chemin dur ne lit pas cette clé, et le souple exige PREFERRED. Une préférence ne peut pas être obligatoire par nature (décision fondateur) |
| `preferredVenueId` | **en HARD** | refusé plus tôt, **à l'écriture** (422) — seule cellule gardée par le write-path |

⚠ **Ces refus ne vivent PAS dans le chemin d'écriture** (sauf `preferredVenueId`) : ils sont rendus
par `App\Service\ConstraintValidationService`, lue par le **récap pré-génération**
(`ValidateConstraintsController`). Une écriture directe par API passe donc toujours ; la règle est
nommée avant la génération, pas au moment de la saisie. C'est le patron historique, pas un oubli —
le déplacer vers le 422 serait une décision à prendre, pas un correctif.

⚑ **La preuve vit ailleurs** : `ConstraintKeysAreHonouredByEngineTest` (testsuite `Contract`, jouée
par le required check `engine-semantics`) envoie chaque cellule au VRAI moteur et vérifie qu'elle
change ce qu'il fait. Une cellule souple s'y prouve par le **choix** — une grille à deux issues de
coût identique où seul le terme souple les départage — jamais par un score : un score bouge aussi
quand un bonus est accroché à la mauvaise condition.

⚑ **`BONUS` et `LOCK` n'existent pas (plus) comme cran de `ruleType`** : la liste acceptée
(`RuleIntensity::withoutOff()`) ne compte que HARD/PREFERRED (`LOCK` retiré, ALIGN-18, 2026-10-03 — « on ne verrouille que les
créneaux ») — la table ci-dessus n'a donc que deux crans à connaître, jamais quatre.

## Trois règles pour maintenir cette liste

**1. Une clé entre par son LECTEUR, jamais par la donnée.** Un premier inventaire
tiré de la base a manqué `type`/`startDate`/`endDate` : aucune ligne ne les
portait ce jour-là, mais le cockpit en crée à chaque fermeture de gymnase
(`frontend/src/features/cockpit/queries.ts`). Livrer la liste déduite des données
aurait cassé ce geste au premier usage.

**2. Une clé moteur doit PROUVER qu'elle change le résultat.**
`ConstraintKeysAreHonouredByEngineTest` (job CI « Engine semantics ») construit,
pour chaque clé, un payload où elle est décisive, l'envoie au **vrai moteur**, et
exige que le résultat diffère de celui obtenu sans elle. Ajouter une clé sans son
scénario fait rougir la CI : **on ne peut pas déclarer sans prouver**.

**3. Une seule orthographe.** Le moteur acceptait des alias snake_case
(`forbidden_days`, `preferred_days`) que personne n'émettait ; ils ont été retirés
du moteur en même temps que l'API a cessé de les accepter. Deux façons d'écrire
une règle, c'est deux endroits où la chercher le jour où elle ne s'applique pas.

## Ce que la liste ne contient pas, et pourquoi

- **`coachId`** — doublon exact de `scope_target_id` (6 lignes sur 6, mesuré),
  supprimé par `Version20260807190000`. La cible d'une contrainte de
  disponibilité est le SCOPE.
- **`dateStart` / `dateEnd`** — recopiées vers un payload que le moteur ignore
  (`extra="ignore"`), lues par personne, zéro ligne en base. Autoriser une date
  sans effet, ce serait fabriquer le mensonge qu'on corrige.

## Où le contrôle s'applique

- **À l'écriture** (`POST`/`PUT /api/constraints`) → **422**, la donnée fautive
  n'entre pas. C'est la barrière principale.
- **Au pré-solve** (`/api/constraints/validate`, le récap du wizard) → le MÊME
  validateur, pour la forme. Il rattrape ce qui est entré hors API (fixtures,
  imports, SQL direct). Le reste du pré-solve — contradictions entre contraintes,
  coach doublé, capacité, gymnase fermé — n'est pas concerné : l'écriture ne peut
  pas voir ces choses-là.
