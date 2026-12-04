# Chantier « Les plannings dans leur bulle » : plan d'exécution

**Statut : Version finale, validée par le fondateur le 2026-11-28.** Voie **Full**. Branche cible `lot/conception`, une PR ouverte à la fois, « Lot Gate » seul ; avant chaque merge : `make -C backend tests-complete`, `/validation-runner`, features et specs de la zone sur la stack d'épreuve. Exécutant de chaque PR : `neo`, après les rouges de `tank`.

**Cadrage** : la décision du fondateur du 2026-11-28 et ses réponses (§10). Décision écrite : `docs/architecture/adr-0008-planning-bubble.md` ; chaque PR met à jour sa section « État de la réalisation ». La photo des créneaux de saison y entre comme décision de plus, par la PR 3b.

**Ce que ce plan suppose** : tête `e389b831e` (PR 3 du lot 9 en cours dans le worktree, supposée livrée) ; la PR de doc mergée avant la PR 1. Les `fichier:ligne`, relatifs à la racine du dépôt, datent du 2026-11-28 ; seuls ceux du sujet « créneaux de saison » ont été relus sur cette tête. **Tous sont à relire à l'ouverture de chaque PR.**

**Non lu en entier** : `ScheduleConstraintBuilder`, `PlanStates`, `SeasonTransitionService`, `EntityCascadeDeleter`, `PersonEraser`, `GenerateScheduleHandler`, `ConstraintStateProcessor`, `PlanningPage.tsx`, `RadarPanel.tsx`, les deux graines, le contenu des tests hors de ceux cités.

**Découpage : quatre PR**, la troisième proposée étant scindée (3a rangement sans changement de comportement, 3b la copie et la photo). Raison : une conversion de données et une trentaine de lecteurs à faire passer par une porte ne se relisent pas avec le changement de sens.

## 1. Besoin reformulé

1. Valider le planning de saison ne supprime plus aucun planning de période et n'y pousse plus rien.
2. Un changement de structure informe les plannings touchés : « La structure du club a changé : ce planning est à revoir. » Avant une suppression, l'alerte liste les plannings touchés.
3. Chaque période porte sa copie des règles et des passerelles, prise à sa naissance. Une règle ajoutée, modifiée ou supprimée ensuite dans le planning de saison n'y apparaît pas, n'y change pas, n'en part pas.
4. « Garder ses créneaux de saison » retient les créneaux du planning de saison en vigueur le jour de la demande ; la génération ne relit plus le planning de saison.
5. La demande au moteur est identique à l'octet le jour de la conversion, sauf la référence 24 (§6).

## 2. Constats vérifiés dans le code

- **Suppression et jeton** : `backend/src/Controller/ValidateScheduleController.php:186-205`, `:265-276` ; `backend/src/Plans/PendingChanges.php:120-129` ; `backend/src/Plans/ValidationImpact.php:79-82`, `:138-157` ; `backend/src/Plans/PlanChanges.php:33-42`.
- **Lignes qui suivent** : `backend/src/Plans/PlanComposition.php:288-331`, `:411-424`, `:475-507`. La propagation se termine par `ensureLines` (`:322`) ; la demande lève si une équipe n'a pas sa ligne (`backend/src/Service/ScheduleConstraintBuilder.php:567`).
- **Une période lit le contenu des règles et les passerelles du socle** : `backend/src/Service/PeriodConstraintSelector.php:141-150` ; `ScheduleConstraintBuilder.php:1115` ; passerelles du planning de saison lues par club et saison (`:928`).
- **Identifiants émis et tri** : règle `:1841`, par équipe `:1813`, `:1833` ; passerelle `:1367` ; tri d'une demande `:1445-1447` ; tri de l'empreinte `:302`, `:311`.
- **« Garder ses créneaux de saison »** :
  - règle **datée**, d'équipe, souhaitée, sans réglage, créée par le transfert d'une doléance (`backend/src/Service/CoachWishTransferService.php:274-292`) ; le transfert rejoué efface puis recrée (`:305-316`) ; aucun écran ne la saisit (`frontend/src/features/wizard/api.ts:746`) ; sa forme n'admet aucune clé (`backend/src/Service/ConstraintConfigValidator.php:102`) ;
  - la demande retient les équipes qui la portent (`ScheduleConstraintBuilder.php:1018-1032`, `:711`) et ne l'émet jamais comme règle (`:1780`) ;
  - **à chaque génération pleine d'une période**, elle lit les séances de la version en vigueur du socle (`backend/src/Service/EngineRequestComposer.php:107-116`, `:209-220`) et les émet dans `socleReferenceAssignments`, avec gymnase et `keep`, dans l'ordre des identifiants de séance, un seul par (équipe, jour, heure) (`ScheduleConstraintBuilder.php:741-789`) ;
  - le comblement lit aussi ces séances, au geste « Combler », sans gymnase (`EngineRequestComposer.php:118-127`, `ScheduleConstraintBuilder.php:661-702`) ;
  - écrans : repère par équipe (`frontend/src/features/wizard/steps/PeriodTeams.tsx:90-98`), phrase fixe (`frontend/src/features/planning/lib/describeConstraint.ts:99-101`) ;
  - références en régime « garder » : 3, 8, 10 (`backend/tests/Fixtures/engine-requests/periode-3-…`, `periode-8-…`, `periode-10-…`).
- **Copies de version** : comparaison stricte (`backend/src/Plans/PlanState.php:44-49`) ; `TeamLink` froid en entier (`backend/src/Entity/TeamLink.php:30`) ; `NEVER_COLD` (`backend/src/Plans/PlanStates.php:49`) ; une équipe ou un gymnase de la copie absent du vivant est écarté sans bruit (`:52`, `:205-209`) ; filtre de lignes froides appliqué au seul niveau saison (`:93-98`).
- **La porte** : ne lit que le plan de saison pour une famille de niveau plan (`backend/src/Plans/InForce.php:180-183`), fait renaître une règle supprimée sous le nom de sa nature (`:64-70`, `:267-297`), lit en direct une ligne qui désigne une structure née depuis (`:229-243`), lève sans copie de la version en vigueur (`:122-124`).
- **Naissance, copie sœur, purge** : `backend/src/Plans/PlanBirth.php:64`, `:111` ; `backend/src/Service/OverlayManager.php:99-106`.
- **Lecteurs hors de la porte**. De `constraint` : `backend/src/Repository/ConstraintRepository.php:43-53` (cinq appelants) ; `MoveSlotService.php:1041` ; `GenerationComplexityGuard.php:97` ; `ScheduleDiagnosticsRecorder.php:247-258` ; `State/Provider/ConstraintStateProvider.php:30-70` ; `AdminMonitoringService.php:292` ; `ConstraintRepository.php:97-104` (sans appelant). De `team_link` : `ScheduleConstraintBuilder.php:928` ; `CoachWishFormPresenter.php:93` ; `State/Processor/TeamLinkStateProcessor.php:43`, `:104` ; `State/Provider/TeamLinkStateProvider.php:37-41`.
- **Diagnostic** : `ScheduleDiagnosticsRecorder.php:169-176` ; `frontend/src/features/planning/DiagnosticsPanel.tsx:300-303`.
- **Écran des règles d'une période** : `frontend/src/features/wizard/steps/PeriodConstraints.tsx:97`, `:139-146`, `:156`, `:174-189`.
- **Suppression** : cascade `backend/src/Deletion/CascadePlan.php:64`, `:78`, `:99`, `:109-111`, `:160` ; alerte `backend/src/Deletion/DeletionImpactCounter.php:163-200`, `frontend/src/shared/components/ui/delete-confirm.tsx:97-101` ; gymnase à matchs refusé `State/Processor/VenueStateProcessor.php:97-99`.
- **Lignes posées après coup** : cochées (`PlanComposition.php:135-143`, `:446-461`).
- **« J'ai vu »** : une seule case par plan (`backend/src/Service/SchedulePlanProvisioner.php:601-607`).
- **Repli de bien-être** : `backend/src/Service/ImplicitRuleResolver.php:123-140`.
- **Conversion par commande, précédent** : `specs/evolution/lot-conception-decoupage.md:256-263` ; `backend/tests/Integration/Migration/Lot4MigrationChainTest.php:268-271` ; le déploiement et `make bootstrap` ne jouent que les migrations (`scripts/remote-deploy.sh:82`, `:98` ; `Makefile:54`, `backend/Makefile:208`).
- **Filet** : références de période 3, 4, 8, 10, 12, 13, 15, 24 ; plafonds backend 1000 s, Behat 950 s, e2e 635 s, front 230 s.

## 3. Conception par objet

| Objet | Le plus simple | Ce que ça supprime | Un seul endroit |
|---|---|---|---|
| Valider | L'annonce reste, sans plans supprimés ; `validate` n'exige plus de jeton | `periodPlansInvalidatedBySeasonChange`, `findWithPlanNotStarted`, le 409 de `validate`, « Valider et supprimer », `futurePlansWarning` | `Plans/ValidationImpact.php` |
| Ligne posée hors naissance | Décochée, pour une équipe, un gymnase, une règle | La présélection devinée sur « le plan n'a encore aucune ligne » | `PlanComposition::ensureLines` |
| « À revoir » | Une date nullable sur le plan, trois écrivains, deux extinctions | `slotsInForce` et sa phrase | `SchedulePlanProvisioner` |
| Règles et passerelles | Les deux tables portent leur plan ; une période reçoit ses lignes à la naissance par `PlanBirth` | Tout usage de `plan_constraint`, les cinq écritures du « défaut de la nature », le miroir d'écran, la garde de datation, ce que la PR 5 du lot 9 ajoutait pour la ligne du plan de saison | `Entity/Constraint.php`, `Entity/TeamLink.php`, `Plans/PlanBirth.php` |
| Identifiant émis | Une copie garde celui de sa source dans `copied_from_id` et l'émet | — | `Constraint::engineId()`, `TeamLink::engineId()` |
| Coche d'une période | Le `isActive` de sa copie | La ligne du plan de saison du lot 9 | `Constraint.isActive` |
| Photo des créneaux de saison | Rangée dans le réglage de la règle « garder ses créneaux », prise à sa création ; la génération émet la photo | La lecture du socle à la génération (`EngineRequestComposer.php:107-116`) | `Plans/SeasonSlotPhoto.php` |
| Conversion | Une commande jouée après toutes les migrations, qui lit la porte comme une naissance | Toute réécriture de la porte en SQL | `Plans/PlanBirth.php`, `Plans/SeasonSlotPhoto.php` |

## 4. Découpage : quatre PR

### PR 1 · « Valider ne supprime plus rien, rien ne suit »

- **Retire** : la suppression des plans de période (`ValidateScheduleController.php:186-205`, `PendingChanges.php:121-124`, `ValidationImpact.php:79-82`) ; le jeton sur `validate` ; le suivi de portée ; `futurePlansWarning`.
- **Remplace** : `propagateSocleChanges` devient `settleLines` (retire les lignes d'une règle sortie de l'en vigueur, puis **appelle toujours `ensureLines`** ; les deux validations l'appellent) ; `ensureLines` reçoit le plan qui naît, et **toute autre ligne posée dans un plan de période, équipe, gymnase ou règle, naît décochée** ; `changes[].destroys` devient `changes[].cold`.
- **Garde** : l'annonce, le jeton d'`apply-pending-changes`, la mention sur les doléances, `SocleGuard`, `OrphanedFixtureFinder`.
- **État intermédiaire, jamais déployé, jusqu'à la PR 3b** : une règle ajoutée puis validée reste visible, décochée, à l'écran d'une période née ; une règle supprimée ou datée quitte les périodes à la validation ; une règle modifiée y est encore lue ; « garder ses créneaux » relit encore le planning de saison.
- Feature renommée : `le-socle-commande-les-plans.feature` devient `chaque-planning-vit-dans-sa-bulle.feature` (`behat.dist.php:129`).
- Tests : lignes 1 à 8. `/security-review` : non.

**Livrée le 2026-11-29 (PR 1), sur `lot/conception`, non déployée.** Écarts au plan, tels que livrés :
- (a) Références 12, 13 et 24 regravées, pas seulement la 24 : U17 et la contrainte 42, posées après la naissance du plan dans le décor, naissent décochées et sortent des demandes ; les données existantes ne changent pas. Les trois références changent de sens (« ce qui part avec la demande d'une période née avant »), les autres restent identiques à l'octet.
- (b) La chaîne de migration compare ces trois cas à des références `.migree.json` rangées à côté (`Lot4MigrationChainTest::MIGRATED_REFERENCES`) : la base migrée garde ses lignes de période cochées.
- (c) Raccourcir une fermeture s'annonce `shift` ; `vanish` n'existe plus (`ClosureWindowPlanner`).
- (d) La phrase F16 (« Vos plannings de période gardent leurs règles, leur grille et leurs séances ») ne s'affiche qu'au dialogue de validation d'un planning de saison, pas dans « Valider ces modifications », dont l'introduction le dit déjà.
- (e) `CalendarEntryRepository::findFutureHolidayMotherIds` est retiré avec `keptWishes`, son seul lecteur.

Limites, telles que livrées :
- L'état intermédiaire du plan tient : une règle supprimée ou datée quitte encore les périodes à la validation, une règle modifiée y est encore lue.
- `cold_changed_at` est écrit à la seconde (`DATE_ATOM`) : une doléance reçue la même seconde que la validation ne porte pas la mention.
- Le bandeau du Wizard (texte F21) est long.
- Au dialogue de validation, la phrase de l'écran « seule cette version sera conservée… » reste à côté de la phrase rassurante.

### PR 2 · « La structure informe »

- Migration réversible : `schedule_plan.structure_changed_at`.
- **Trois écrivains de la marque** : la suppression d'une équipe, d'un gymnase ou d'un coach, pour les plans touchés ; `ensureLines`, pour un plan de période où il pose la ligne décochée d'un objet créé depuis ; la validation, quand la liste porte une famille de structure (`Team`, `Venue`, `TeamCoach`, `CoachPlayerMembership`), pour les plans de période où l'équipe ou le gymnase concerné est coché.
- **Un plan de période terminé n'est jamais marqué** ; l'alerte, elle, le liste.
- **Deux extinctions** : « J'ai vu » ; une version réussie du plan créée après la marque.
- **Alerte** : `DeletionImpact.plans`, tous les plans touchés. **« Touché » = le plan porte au moins une ligne de l'objet, sauf une ligne de participation décochée.**
- Écran : bandeau sur `/planning` (plan validé compris), carte à l'accueil ; quand le bandeau de structure s'affiche, le bandeau « périmé » ne dit plus « vos données ont changé ».
- Tests : lignes 9 à 14. `/security-review` : **oui, courte**.

**Livrée le 2026-11-29 (PR 2), sur `lot/conception`, non déployée.** Écarts au plan, tels que livrés :
- (a) L'extinction par une version réussie compare en `<=` à la seconde : `created_at` et la marque sont rangés à la seconde, une version née dans la seconde de la marque l'éteint ; la transcription d'un planning de période l'éteint aussi.
- (b) Les trois écrivains passent par une classe, `App\Plans\StructureMark` (entrée publique : `SchedulePlanProvisioner`), qui écrit en SQL, bornée au club du contexte, à l'horloge réelle et non à la date simulée d'une démo.
- (c) `structureChanged` est lu en SQL (`StructureMark::markedAmong`), la marque s'écrivant hors de l'unité de travail.
- (d) Dans « Valider ces modifications », la phrase de structure est autonome (`applyStructureNote`) ; au dialogue de validation d'un planning de saison, elle s'ajoute à celle des plannings de période.
- (e) `changes[].structure` est servi par le serveur (`PlanChanges::STRUCTURE_FAMILIES`), l'écran ne le redérive pas.
- (f) Le nombre de séances d'un planning dans l'annonce se compte sur la version en vigueur, à défaut la chargée, à défaut la dernière version terminée.
- (g) Le libellé de la ligne gymnase de l'annonce est « 1 gymnase ajouté, retiré ou modifié ».
- (h) Correctif : après la suppression d'un gymnase nommé par des règles, les lectures d'une période ne lèvent plus (`InForce::deadRuleIds`, lu par `PlanComposition` et `PeriodConstraintSelector`).
- (i) L'exemple Behat de l'annonce utilise SM1 au lieu de U13F1.

Limites, telles que livrées :
- Les lignes de groupe mutualisé et d'occupation ne comptent pas seules comme « touché ».
- La borne club du SQL de la marque est une ceinture non isolable par un test ; la RLS reste la garde.
- Un coach touché sans séance affiche « aucune séance » sans dire pourquoi.
- Le bandeau propose « Régénérer », que le serveur refuse (« La version choisie est le planning en vigueur »), un défaut antérieur à la PR.
- En démo, la pastille Horloge chevauche la pastille Démo.

### PR 3a · « Les règles et les passerelles rangées dans leur plan » (aucun comportement ne change)

- Migration réversible : s'annule si une saison porte une contrainte ou une passerelle sans plan de saison ; `schedule_plan_id` ajoutée à `constraint` et `team_link`, remplie du plan de saison (datées comprises), obligatoire, clé vers le plan avec le club, en cascade ; l'unicité d'une passerelle gagne le plan.
- Code : les créateurs posent le plan ; `DefaultConstraintSeeder::seed` reçoit le plan de saison ; les lecteurs du §2 passent par les deux dépôts ; `PlanStates::capture` applique le filtre de lignes froides à une famille de niveau plan ; `PlanBirth::copyAll` reçoit les deux cas ; `findActiveByClub` supprimée. `team_coach` n'est pas touchée.
- Tests : lignes 15 à 20. `/security-review` : **oui**.

**Livrée le 2026-11-29 (PR 3a), sur `lot/conception`, non déployée.** Aucun comportement ne change. Tel que livré :
- `constraint` et `team_link` portent `schedule_plan_id` (obligatoire, clé composée `(schedule_plan_id, club_id)` en cascade, index mené par le plan) ; `Version20261210120000` s'annule si une saison porte une règle ou une passerelle sans planning de saison.
- Les lecteurs passent par `ConstraintRepository::permanentOfPlan` / `TeamLinkRepository::ofPlan` ou une instruction qui nomme le plan, gardés par `PlanRulesDoorTest` (step `Blocking suite` et `blocking-tests.md`) ; `findByClubSeason` et `findPermanentByClubSeason` ne lisent que le planning de saison.
- `PlanStates::capture` applique `coldRows` à une famille de niveau plan ; `PlanBirth::copyAll` copie règles permanentes et passerelles.

Limites pour la 3b, telles que livrées :
- `PlanBirth::copyAll` écrit ces deux familles en SQL et ne vide pas le cache des plannings : à revoir quand les copies de période seront réelles. Prévoir aussi de passer par les entités, avec une exception nommée dans `testEveryPermanentRuleCreatorCallsTheDoor` (`Integration/Plans/PlanCompositionTest`).
- `Deletion/TouchedPlans.php` compte les passerelles par saison et non par planning : exact tant que toutes les passerelles sont au planning de saison, à corriger en 3b (ligne de `DeletionImpactParityTest`).
- Le refus explicite de la migration (saison orpheline) n'est pas isolable par un test : le `NOT NULL` fait échouer la migration de toute façon.

### PR 3b · « Chaque période porte ses règles, ses passerelles et sa photo des créneaux de saison »

- **Une migration, réversible** : `copied_from_id` sur les deux tables. `plan_constraint` n'est pas supprimée. La photo ne demande aucune migration : elle vit dans le réglage de la règle.
- **Photo des créneaux de saison** :
  - elle est prise **à la création de la règle** (transfert d'une doléance, ou écriture par l'API) : les séances de l'équipe dans la version du planning de saison en vigueur ce jour-là, une par (jour, heure), avec leur gymnase ;
  - une **demande modifiée** reprend une photo : doléance transférée de nouveau (la règle est recréée), ou écriture qui change l'équipe visée ; changer le nom ou l'état actif ne la reprend pas ;
  - la génération émet la photo, plus jamais les séances du socle ; une entrée dont le gymnase n'existe plus n'est pas émise ;
  - un réglage envoyé par un script est ignoré : seule la photo du serveur est rangée.
- **Commande `app:plans:convert-period-rules`, jouée après toutes les migrations et après `app:plans:capture-version-states`.** Dans une transaction par saison :
  - pour chaque plan de période qui porte encore des lignes `plan_constraint` : règles permanentes et passerelles en vigueur lues par `InForce::rows` ; une copie par règle (coche = celle de la ligne **et** case de la règle) et par passerelle ; arrêt sans rien écrire si une règle en vigueur n'a pas sa ligne ou si une ligne ne correspond à aucune règle en vigueur ; copie des versions gardées convertie ; lignes converties supprimées ;
  - pour chaque règle « garder ses créneaux » sans photo : la photo du jour de la conversion ;
  - `--check` rend 1 tant qu'une ligne `plan_constraint` reste ou qu'une règle « garder ses créneaux » n'a pas sa photo ; rejouée, elle n'écrit rien.
- **Une base non convertie lève, elle ne se trompe pas en silence** : lire les règles d'un plan de période qui porte encore une ligne lève (`PlanComposition::assertRulesCopied`) ; émettre une règle « garder ses créneaux » sans photo lève. Chaque message nomme la commande.
- **Suppression de la table** : une migration d'une livraison ultérieure, qui s'annule tant que la table porte une ligne ; ligne de roadmap à ouvrir sur décision du fondateur. D'ici là, `App\Entity\PlanConstraint` reste mappée, déclarée libre.
- Code :
  - `PlanBirth::copy` copie règles et passerelles seulement si `null === $venueId` ; `copyAll` avec `copied_from_id = source.copiedFromId ?? source.id` ;
  - `PeriodConstraintSelector` lit les règles actives du plan ; la demande d'une période lit ses passerelles, émet `engineId()`, trie sur lui ;
  - `EngineRequestComposer.php:107-116` émet les photos des règles retenues par la sélection ; `socleReferenceSlots` (`:209-220`) ne sert plus qu'au comblement ;
  - `CoachWishTransferService.php:281-292` et `ConstraintStateProcessor` prennent la photo par `SeasonSlotPhoto` ;
  - `ScheduleDiagnosticsRecorder` retrouve, pour une version de période, la copie par (plan, `copied_from_id`) ;
  - `MoveSlotService.php:1041` lit, pour une période, la même source que `PlanHoldingInputs.php:60` ;
  - `ImplicitRuleResolver.php:126-135` : un plan de période sans ligne de bien-être lève ;
  - `PlanComposition` perd ses lignes de règle ; `PlanStates::restore` ne pose plus rien dans les périodes ; `BcclSeeder.php:3079-3083` règle la coche sur la copie ;
  - gardés jusqu'à la suppression de la table : la purge des lignes dans `ScopedConstraintStep.php:72` et `VenueConfigConstraintStep.php:61`, le cas de `InForceCoherence.php:134-137`.
- Écran : `PeriodConstraints.tsx` liste ce que la route sert, sans miroir ; `describeConstraint.ts:99-101` dit les créneaux gardés.
- Si elle dépasse ce qui se relit, elle se scinde à l'ouverture, sans changer ce plan : les copies, puis la photo. La commande reste unique.
- Tests : lignes 21 à 35. `/security-review` : **oui**.

**Livrée le 2026-11-29 (PR 3b), sur `lot/conception`, non déployée.** Tel que livré :
- `constraint` et `team_link` portent `copied_from_id` (`Version20261211120000`, réversible, unique par plan) ; `plan_constraint` n'est pas supprimée.
- `PlanBirth::copy` copie règles permanentes et passerelles à la naissance d'un plan de période, `copyAll` vers un plan sœur avec `copied_from_id = source.copiedFromId ?? source.id` ; `PeriodConstraintSelector` et la demande d'une période lisent ces copies sous `engineId()`.
- `/api/constraint_period_overrides` : GET (liste par plan, élément) et PUT `{isActive}` seulement ; la création et la suppression sont retirées.
- `SeasonSlotPhoto` pose la photo (`takenOn`, `seasonSlots`) ; la génération d'une période émet la photo et ne relit plus les séances du socle hors comblement.
- `app:plans:convert-period-rules [--check]` ; `PlanComposition::assertRulesCopied` et `SeasonSlotPhoto::entriesOf` lèvent en nommant la commande sur une base non convertie.
- `PlanComposition::settleLines` et les lectures de règles de `PlanComposition` sont supprimées ; `Deletion/TouchedPlans` compte règles et passerelles par planning (la limite de la 3a est levée).
- Écran : `PeriodConstraints.tsx` liste ce que la route sert ; l'étape Équipes d'une période dit les créneaux gardés.
- Référence moteur 24 (`periode-24-vacances-regle-eteinte-cochee`) : la demande d'une période n'émet plus la règle éteinte, que le moteur ignorait ; les autres références restent à l'octet.

### Contre-revue de la photo, 2026-11-29

Décisions de l'orchestrateur à la contre-revue de la photo, qui n'avait pas été relue par `smith` :
- **A.** Aucun planning de saison en vigueur, ou aucune séance de l'équipe : la photo est vide (`seasonSlots: []`) et rien n'est émis.
- **B.** `SEASON_SLOTS` est toujours datée : 422 à la création sans date ; 422 sur un changement de famille vers elle ou depuis elle (supprimer puis recréer) ; la commande de conversion s'arrête sur une règle « garder ses créneaux » permanente.
- **C.** La photo n'est reprise à l'écriture que si l'équipe visée change ; renommer, éteindre ou rallumer la garde.
- **D.** Un test bloquant dans `SocleReferencePayloadParityTest` : photo prise sur la version V1 (mardi 18:00), V2 validée (jeudi 18:00), la demande de la période émet mardi 18:00.

Limites, telles que livrées :
- Un plan de période né avant la migration, auquel l'en vigueur n'avait rien à copier le jour de la conversion, reste sans copie ; la commande rejouée après l'ajout d'une passerelle au planning de saison la lui copie.
- L'image frontend de la stack d'épreuve n'est pas reconstruite par `epreuve-up` : un contrôle visuel d'un écran modifié sert l'ancienne image (`backend/docs/commands.md`, ligne `epreuve-up`).

### Ce que deviennent les PR 4 à 6 du lot 9

| PR du lot 9 | Sort |
|---|---|
| PR 4 · lectures des règles de match | Inchangée, indépendante |
| PR 5 · règles, passerelles et coachs dans le plan de saison | **Remplacée par les PR 3a et 3b.** Gardé : la colonne de plan sur `constraint` et `team_link`, le semeur qui reçoit le plan, « chaque plan a ses coches », le scénario A1. Abandonné : la colonne sur `team_coach`, la ligne du plan de saison et son identifiant calculé, `appliedInSocle`, `setSocleApplies`, `onSocleAppliesChanged`, les gardes des routes de période, le refus de dater une règle éteinte, la garde « contrainte datée éteinte », les lignes 29 à 31, 36, A2 |
| PR 6 · jour de match et gymnase imposé | Inchangée ; passe après la PR 3b |

## 5. Contrats nouveaux

```php
// PR 1
PlanComposition::ensureLines(string $seasonId, array $socleValues = [], ?string $bornPlanId = null): void
//   $bornPlanId : seul ce plan reçoit ses lignes au défaut de sa nature ; toute autre ligne posée dans un plan de période naît décochée
PlanComposition::settleLines(string $seasonId, PlanState $inForce): void
//   retire les lignes d'une règle sortie de l'en vigueur, puis appelle ensureLines($seasonId) ; appelée par validate et apply-pending-changes
PlanChanges::changesCold(): bool                                               // remplace destroys()
// GET /api/schedules/{id}/validate-impact -> 200 {orphanedFixtures, declaredOrphanedFixtures, changes: [{family, count, cold: bool}], changesToken, coachChanges}
//   retirés : destroyedPeriodPlans, keptPeriodPlans, keptWishes ; idem dans pending-impact et pending-changes
// POST /api/schedules/{id}/validate -> 200 {id, chosen: true} ; le corps est ignoré ; plus de 409 changes_to_confirm
// POST /api/schedule_plans/{id}/apply-pending-changes : inchangé (jeton exigé)
// aperçu de fenêtre d'une fermeture : futurePlansWarning retiré de la réponse

// PR 2
// schedule_plan : + structure_changed_at datetimetz NULL
SchedulePlanProvisioner::markStructureChanged(array $planIds, DateTimeImmutable $at): void   // borné au club ; ignore un plan de période terminé au jour du club
SchedulePlanProvisioner::clearStructureChange(string $planId, DateTimeImmutable $versionBornAt): void   // version réussie seulement ; n'éteint que si la marque est antérieure
SchedulePlanProvisioner::markStructureSeen(string $planId): bool               // n'écrit que structure_changed_at = NULL ; ne touche ni alert_seen_kind ni alert_seen_date
// SchedulePlanResource : + structureChanged: bool (tout plan ; faux pour une période terminée)
// POST /api/schedule_plans/{id}/alert-seen {kind: 'structure_changed'} -> 200 {id} ; 403 Membre, 404 autre club, 409 saison archivée, 422 genre inconnu
// DeletionImpact : + list<array{planId: string, name: string, finished: bool, sessions: int, settings: int}> $plans ; − slotsInForce
//   un plan y figure s'il porte au moins une ligne de l'objet, sauf une ligne de participation décochée
//   sessions = séances de l'objet dans la version en vigueur du plan, à défaut sa version chargée
//   settings = ses autres lignes dans le plan : participation cochée, règle ou coche de règle, passerelle, créneau de grille, réservation
//   ordre : planning de saison, puis par date de début ; périodes terminées comprises
// GET /api/{teams|venues|coaches}/{id}/deletion-impact -> + plans, − slotsInForce

// PR 3a
// constraint, team_link : + schedule_plan_id guid NOT NULL ; FK (schedule_plan_id, club_id) -> schedule_plan (id, club_id) ON DELETE CASCADE ; index
// team_link : UNIQUE (club_id, season_id, schedule_plan_id, team_a_id, team_b_id)
// Constraint::$schedulePlanId, TeamLink::$schedulePlanId : #[RefersTo(SchedulePlan::class, OnDelete::DELETE)]
Constraint::getSchedulePlanId(): string ; TeamLink::getSchedulePlanId(): string
#[Family(Level::PLAN, copiedAtPlanBirth: false, cold: […], coldRows: […], copiedToNextSeason: true)]   // les deux entités, sans ofSocle
ConstraintRepository::permanentOfPlan(string $planId): list<Constraint>
ConstraintRepository::findPermanentByClubSeason(string $clubId, string $seasonId): list<Constraint>   // même nom : celles du plan de saison
TeamLinkRepository::ofPlan(string $planId): list<TeamLink>
DefaultConstraintSeeder::seed(Club $club, Season $season, SchedulePlan $seasonPlan): void
// /api/constraints, /api/team_links : aucun champ de plan ; ils lisent et écrivent le plan de saison (et les datées)
App\Tests\Architecture\PlanRulesDoorTest   // toute lecture de Constraint ou de TeamLink hors d'une liste nommée passe par leur dépôt

// PR 3b — copies
// constraint, team_link : + copied_from_id guid NULL (sans clé) ; UNIQUE (schedule_plan_id, copied_from_id)
// PlanStates::NEVER_COLD : + 'copiedFromId'
// PlanStates, plan de période : une copie de Constraint ou de TeamLink absente du vivant est écartée sans bruit au « Charger »
//   (patron UPDATED_ONLY) ; rien n'est jamais réinséré ni supprimé dans ces deux familles
Constraint::getCopiedFromId(): ?string ; Constraint::engineId(): string   // copiedFromId ?? id ; idem TeamLink
Constraint::copyId(string $planId, string $sourceId): string              // md5 de « constraint|<plan>|<source> », mis en forme d'identifiant ; idem TeamLink::copyId
#[Family(Level::PLAN, copiedAtPlanBirth: true, …)]                         // Constraint, TeamLink
#[Family(Level::PLAN, copiedAtPlanBirth: false, cold: [], copiedToNextSeason: false)]   // PlanConstraint, inerte jusqu'à la suppression de sa table
// naissance (venueId nul seulement) : une copie par règle permanente et par passerelle en vigueur ;
//   isActive = défaut de la nature pour la portée ET case de la source ; copied_from_id = identifiant de la source
// copie sœur : copied_from_id = source.copiedFromId ?? source.id
// demande d'une période : constraints[] = copies actives du plan et datées de son entrée ; constraints[].id, ses suffixes par équipe
//   et teamLinks[].id = engineId() ; tri sur engineId()
// diagnostic d'une version de période : causes[].constraintId = identifiant de la copie retrouvée par (plan, copied_from_id)
PlanComposition::assertRulesCopied(string $planId): void   // lève si le plan porte encore une ligne plan_constraint, en nommant la commande
// GET /api/constraint_period_overrides?schedulePlanId=<uuid>
//   -> 200 [{id, schedulePlanId, constraintId, isActive: bool, name, scope, scopeTargetId, family, ruleType, config}]
//      une ligne par copie du plan, constraintId = engineId() ; 400 sans schedulePlanId
// PUT /api/constraint_period_overrides/{id} {isActive: bool} -> 200 ; 404 copie inconnue ou d'un autre club (même réponse) ; 403 Membre ; 409 saison archivée
// POST, DELETE /api/constraint_period_overrides -> 405
// PlanComposition::{constraintsOf, ruleDefaultOf, ruleLinesDifferingFromDefault, ruleLinesOfConstraintDifferingFromDefault, removeRuleLines} : supprimés ;
//   settleLines se réduit à ensureLines

// PR 3b — photo des créneaux de saison
// Constraint.config d'une règle SEASON_SLOTS, écrit par le serveur seul :
//   {takenOn: 'AAAA-MM-JJ' (jour du club), seasonSlots: [{slotId: string, dayOfWeek: int 1..7, startTime: 'HH:MM:SS', venueId: string}]}
//   seasonSlots : les séances de l'équipe dans la version en vigueur du planning de saison, dans l'ordre de leur identifiant,
//   une seule par (jour, HH:MM), la première ; slotId ne sert qu'à garder cet ordre ; liste vide si l'équipe n'a aucune séance
App\Plans\SeasonSlotPhoto::take(Constraint $rule): void
//   pose config ; appelée à la création par CoachWishTransferService et ConstraintStateProcessor, et par ce dernier quand scopeTargetId change
App\Plans\SeasonSlotPhoto::entriesOf(Constraint $rule): list<array{slotId: string, teamId: string, dayOfWeek: int, startTime: string, venueId: string}>
//   lève si la règle n'a pas de clé seasonSlots, en nommant la commande
ConstraintConfigValidator : SEASON_SLOTS n'accepte aucune clé venue de l'API ; le config reçu est ignoré et remplacé par la photo
ScheduleConstraintBuilder::lastSeasonSlotPhotos(): list<array{slotId, teamId, dayOfWeek, startTime, venueId}>   // remplace lastSeasonSlotKeepTeamIds()
ScheduleConstraintBuilder::withSeasonSlotKeepReferences(array $payload, array $photoEntries): array
//   socleReferenceAssignments[] = {teamId, dayOfWeek, startTime, venueId, keep: true}, triées sur slotId ;
//   non émises : équipe hors de la demande, gymnase qui n'existe plus dans la saison ; liste vide = clé absente
// EngineRequestComposer : le régime « garder » ne lit plus la version du socle ; le comblement, lui, la lit au geste (inchangé)
// /api/constraints : config d'une règle SEASON_SLOTS servi en lecture (takenOn, seasonSlots)

// PR 3b — conversion
// bin/console app:plans:convert-period-rules [--check]
//   codes 0 et 1 ; --check : 1 tant qu'une ligne plan_constraint reste ou qu'une règle SEASON_SLOTS n'a pas sa photo
```
```ts
// PR 2
// cockpit/api.ts : SchedulePlan.structureChanged?: boolean ; markStructureSeen(planId: string): Promise<{ id: string }>
// planning/StructureChangedBanner({ planId, canManage }: { planId: string; canManage: boolean })
// stalenessMessage(opts) : + structureMarked?: boolean, qui retire la cause « vos données ont changé »
// shared/api/deletionImpact : + plans: { planId: string; name: string; finished: boolean; sessions: number; settings: number }[] ; − slotsInForce
// PR 3b
// wizard/api.ts : PeriodConstraintOverride = { id: string; schedulePlanId: string; constraintId: string; isActive: boolean } & champs de la règle
// useCreatePeriodConstraintOverride, useDeletePeriodConstraintOverride, `defaultKept` et son entrée au registre : supprimés
// wizard/api.ts : SeasonSlotsConfig = { takenOn: string; seasonSlots: { slotId: string; dayOfWeek: number; startTime: string; venueId: string }[] }
```

## 6. Conversion, références, mesures

- **Aucune migration irréversible** ; l'acte irréversible est la commande (retour arrière = la sauvegarde d'avant). Les trois migrations entrent dans `LOT_MIGRATIONS`.
- **Procédure**, site fermé, une fois (fiche du découpage, puis `docs/ops/deploy.md` par la dernière PR du lot conception ; `scripts/remote-deploy.sh` et `deploy.yml` intouchés) :
  1. les migrations, toutes ;
  2. `app:plans:capture-version-states`, puis son `--check` ;
  3. `app:plans:convert-period-rules`, puis son `--check` : code 0 exigé, sinon le site ne rouvre pas ;
  4. `app:schedule:prune-unread-snapshot-fields` ; réouverture.
- **Références touchées** : une seule, la **24 `periode-24-vacances-regle-eteinte-cochee`**, en PR 3b : la demande perd une ligne que le moteur ignorait. Toutes les autres restent à l'octet :
  - périodes 3, 4, 8, 10, 12, 13, 15, par l'identifiant émis et le tri sur lui ;
  - **3, 8 et 10, en régime « garder »**, parce que la photo prise le jour de la conversion égale ce que la génération lisait ce jour-là, dans le même ordre ; **4, en comblement**, parce que ce chemin ne change pas.
- **Décor des références de période** : posé par `PlanBirth` et `SeasonSlotPhoto::take`, ou par les migrations et la commande rejouées ; jamais en écrivant les copies ou la photo à la main.
- **Preuve** : références ; chaîne (migrations, capture, commande) ; copie de production n° 2, `diff -r` vide.
- **Copies des versions** : celles du planning de saison ne changent pas ; celles d'une période reçoivent la coche qu'elles portaient et le contenu des règles du jour. La photo n'y entre pas : une règle datée n'est pas dans la copie d'une version.

**Mesures à demander à `link`** (lecture seule, comptes)

| # | Mesure | Attendu |
|---|---|---|
| 1 | Saisons portant une contrainte ou une passerelle sans plan de saison | 0, sinon retour |
| 2 | Couples (plan de période, règle permanente) sans ligne | 0, sinon retour |
| 3 | Lignes `plan_constraint` sans règle en vigueur | 0, sinon retour |
| 4 | Règles permanentes éteintes cochées dans au moins une période | 0 ; sinon ces périodes s'afficheront « périmé » |
| 5 | Plans de période, règles permanentes et passerelles par saison | à relever |
| 6 | Versions en attente ou en cours, placements en cours | 0 |
| 7 | Règles « garder ses créneaux » par saison ; dont permanentes, dont sur une saison sans planning en vigueur | à relever ; permanentes : 0, sinon retour |

## 7. Tableau comportement → scénario (brief de `tank`)

| # | PR | Comportement | Preuve, rouge avant `neo` |
|---|---|---|---|
| 1 | 1 | Valider un planning de saison dont le froid change ne supprime aucun planning de période et ne demande aucune confirmation de suppression ; la règle ajoutée ne s'applique pas à une période née ; une période née ensuite la reçoit | `chaque-planning-vit-dans-sa-bulle.feature`, premier scénario réécrit : « Étant donné un petit club dont le planning de saison est en vigueur » / « Et <période> préparée, avec une version » / « Et la règle « pas le vendredi » pour tout le club ajoutée au planning de saison » / « Quand <voie> » / « Alors l'annonce dit que 1 règle change et ne nomme aucun planning de période » / « Et <période> subsiste, avec sa version » / « Et sa génération ignore « pas le vendredi » » / « Quand je crée une fermeture pour la semaine suivante » / « Alors sa génération respecte « pas le vendredi » ». `Exemples` : vacances à venir, « je régénère puis je valide » ; vacances à venir, « je valide ces modifications » ; fermeture commencée, « je régénère puis je valide » |
| 2 | 1 | Une équipe ou un gymnase créé après la naissance d'une période y arrive décoché ; une ligne posée par la validation aussi, et la période se génère | Même feature, scénario neuf : « Étant donné des vacances de février préparées » / « Quand je crée <objet> » / « Alors il est décoché dans les vacances de février » / « Et leur génération ne lui donne aucune séance » / « Quand je crée une fermeture pour la semaine suivante » / « Alors il y est coché ». `Exemples` : l'équipe « Loisir », le gymnase « Est ». `tests/Integration/Plans/PlanCompositionTest.php:112`, `:205`, `:314` réécrits, plus un cas : une équipe sans ligne dans une période au moment de la validation la reçoit décochée, et la demande de la période se construit |
| 3 | 1 | Élargir ou restreindre la portée d'une règle ne touche aucune ligne de période, avant comme après la validation ; supprimée ou datée, ses lignes partent à la validation (état intermédiaire) | `tests/Api/ConstraintScopeChangeTest.php` (bloquant), cinq cas réécrits |
| 4 | 1 | `validate` passe sans jeton quand du froid change et que des périodes existent, pointeur nul compris ; périodes et collecte restent ; `apply-pending-changes` exige toujours son jeton | `tests/Integration/Api/ValidateScheduleTest.php:209`, `:249`, `:283` réécrits ; `ValidateChangesConfirmationTest.php:57` retiré (filet : ligne 1), `:94` vert sans modification ; `ApplyPendingChangesGuardsTest` (bloquant) vert sans modification |
| 5 | 1 | L'annonce ne sert plus de plans supprimés ; la ligne dit `cold` | `ScheduleCapabilityParityTest.php:192` et `PlanningPage.test.tsx:1307-1314` retirés avec leur objet (filet : ligne 1) ; `queries.test.tsx` adapté ; `openapi-snapshot.json` |
| 6 | 1 | « Valider ces modifications » garde les plannings de période | `valider-des-modifications-sans-regenerer.feature:17`, `:22` : « Alors l'annonce ne nomme aucun planning de période » / « Et le planning de période à venir subsiste » |
| 7 | 1 | Valider un socle retravaillé garde les segments futurs d'une fermeture | `ClosureWindowExtendTest.php:436` retourné (bloquant) ; `ClosureWindowDialog.test.tsx:185` retiré avec son objet |
| 8 | 1 | La mention sur une doléance se pose toujours quand du froid change | `voeux-des-coachs.feature:20-22` vert sans modification ; étape `:24` de la feature gardée |
| 9 | 2 | Supprimer : l'alerte liste tous les plannings touchés, terminés compris ; après, chacun affiche « à revoir », sauf les terminés ; « J'ai vu » et une régénération réussie l'éteignent | `supprimer-emporte-ce-qui-en-depend.feature`, scénario neuf : « Étant donné <objet>, avec <n> séances dans le planning de saison en vigueur, <m> dans les vacances de février en cours et <k> dans les vacances de Noël terminées » / « Alors sa suppression annonce le planning de saison, les vacances de février et les vacances de Noël, avec ces comptes » / « Quand je le supprime » / « Alors le planning de saison et les vacances de février affichent « La structure du club a changé : ce planning est à revoir. » » / « Et les vacances de Noël ne l'affichent pas » / « Quand je dis « J'ai vu » sur le planning de saison » / « Alors il ne l'affiche plus » / « Quand je régénère les vacances de février » / « Alors elles ne l'affichent plus ». `Exemples` : le Gymnase Nord, sans match ; l'équipe U13F1 ; le coach Eden, qui tient des séances ; un coach sans séance dont l'indisponibilité est cochée dans février |
| 10 | 2 | Une équipe ou un gymnase créé après coup marque les périodes non terminées où sa ligne naît décochée | Scénario de la ligne 2, une étape : « Et les vacances de février affichent « à revoir » » |
| 11 | 2 | Un coach principal remplacé et validé marque les périodes non terminées où l'équipe est cochée, pas celles où elle est écartée, pas une période terminée, pas le planning de saison ; une version créée avant le changement ou en échec n'éteint rien | `valider-des-modifications-sans-regenerer.feature`, une étape : « Et les vacances de février, où jouent les U13M1, affichent « à revoir » » ; `tests/Integration/Plans/StructureChangeMarkTest.php`, neuf cas (quatre familles de structure ; écartée ; terminée ; génération lancée avant et finie après ; génération en échec ; transcription) |
| 12 | 2 | Plans annoncés = plans où la cascade retire ou vide une ligne **autre qu'une participation décochée**, terminés compris ; un plan où l'objet n'a qu'une ligne décochée n'est ni annoncé ni marqué ; plans marqués = annoncés non terminés ; séances et autres lignes comptées par planning | `DeletionImpactParityTest` (bloquant) étendu, sans dispense, avec le cas « équipe décochée dans février, sans autre ligne : février absent de l'alerte » |
| 13 | 2 | Abus : « J'ai vu » d'un Membre 403 sans écriture ; plan d'un autre club 404 ; saison archivée 409 ; « J'ai vu » sur la structure garde le « J'ai vu » d'une période commencée sans planning ; une suppression dans un club ne marque aucun plan d'un autre | `tests/Integration/Api/SchedulePlanAlertSeenTest.php`, quatre cas ; `PlanCompositionTenantIsolationTest` (bloquant), deux cas ; `MemberWriteSweepTest`, `AccessDeclarationSweepTest` (bloquants) adaptés ; `SeasonReadonlyTest` vert |
| 14 | 2 | À l'écran : le bandeau s'affiche sur un plan validé ; un seul bandeau quand le plan est aussi « périmé » ; la carte de l'accueil ; un Membre le lit sans « J'ai vu » | `PlanningPage.test.tsx`, deux cas ; `staleness.test.ts`, un cas ; `RadarPanel.test.tsx`, un cas ; `planAlertSeen.test` adapté ; `member-read-only.spec.ts`, une étape |
| 15 | 3a | Demande identique | Références 1 à 25 à l'octet ; chaîne |
| 16 | 3a | Chaque ligne des deux tables porte le plan de saison de sa saison ; la conversion s'annule sur une saison sans plan de saison | Chaîne, comptes par table, un cas faussé |
| 17 | 3a | Tout créateur range sa ligne dans le plan de saison | `tests/Integration/Plans/RulesOwnedByPlanTest.php`, un cas par table |
| 18 | 3a | Aucune lecture de règle ou de passerelle hors de la porte | `tests/Architecture/PlanRulesDoorTest.php` ; **ajouté au step `Blocking suite` et à `blocking-tests.md`** |
| 19 | 3a | Isolation : une ligne qui désigne le plan d'un autre club est refusée par la base, pour les deux tables ; aucune API ne laisse choisir le plan | `PlanCompositionTenantIsolationTest` (bloquant), deux cas ; `RlsIsolationTest` (bloquant) adapté |
| 20 | 3a | « Charger », copie d'une version, saison suivante, purge, effacement d'une personne, API des règles : inchangés ; aucune modification annoncée sur un planning de saison après la migration | Features `charger-une-version-ramene-son-etat`, `preparer-la-saison-suivante-reprend-la-structure`, `effacer-une-personne-efface-tout` vertes sans modification ; `Integration/Api/ConstraintApiTest` (bloquant) vert ; `PlanStatesTest`, deux cas ; `PurgeCompletenessTest`, `FamilyDeclarationSweepTest` (bloquants) adaptés |
| 21 | 3b | Le jour de la conversion, la demande de chaque période est identique ; rien n'est annoncé sur le planning de saison ; une période non convertie lève au lieu de se générer sans règles | Références 3, 4, 8, 10, 12, 13, 15 à l'octet ; 24 moins une ligne ; chaîne (migrations, capture, commande) ; `tests/Integration/Migration/BubbleRulesConversionTest.php`, dix cas : règle modifiée en attente (la copie prend le contenu en vigueur) ; règle supprimée en attente (copiée, sous le nom de sa nature) ; règle vivante sur une équipe créée depuis (copiée) ; règle éteinte cochée (copie décochée) ; planning de saison : aucune modification annoncée après la conversion ; version de période gardée (sa coche, aucune différence) ; ligne manquante (arrêt, rien écrit) ; ligne en trop (arrêt) ; avant la commande, lire les règles d'une période lève en nommant la commande ; la commande rejouée n'écrit rien et `--check` rend 0 |
| 22 | 3b | Une règle modifiée, supprimée ou élargie dans le planning de saison, puis validée, ne touche pas une période née ; une période née ensuite prend le nouvel état | Feature de la ligne 1, scénario neuf : « Étant donné « SM1 pas avant 20:30 » dans le planning de saison en vigueur et une fermeture de février créée » / « Quand <geste> dans le planning de saison, puis je régénère et je valide » / « Alors la génération de la fermeture de février respecte « SM1 pas avant 20:30 » » / « Quand je crée une fermeture en avril » / « Alors sa génération <verdict> ». `Exemples` : je passe la règle à 21:00, respecte 21:00 ; je supprime la règle, ne la connaît pas ; je l'élargis à tout le club, l'applique à toutes les équipes |
| 23 | 3b | Une règle ajoutée au planning de saison n'apparaît pas dans une période née, ni dans sa liste ni dans sa demande ; une fermeture née après qu'une règle est éteinte en saison naît avec cette règle décochée, cochable pour elle seule | `plan-de-periode-en-overlay.feature:56-72` réécrit : « Alors « pas le vendredi » n'est pas dans les règles de la période » / « Et sa génération l'ignore », trois exemples gardés ; plus le scénario A1 du plan du lot 9 |
| 24 | 3b | Charger une version du planning de saison ne touche aucune règle de période ; charger une version de période ramène ses coches ; une copie disparue depuis ne revient pas et rien ne lève | `LoadVersionTest.php:258`, `:281` réécrits (bloquant), deux cas de plus, dont : le gymnase visé par une règle de gymnase copiée dans février est supprimé, puis on charge une ancienne version de février : rien ne lève, la règle ne revient pas |
| 25 | 3b | Supprimer un plan de période emporte ses copies, ni les règles de saison ni les datées ; la copie sœur garde l'identifiant de la source d'origine ; la saison suivante ne reprend que le planning de saison | `supprimer-emporte-ce-qui-en-depend.feature`, une étape ; `Integration/Api/PeriodPlanSiblingCopyTest`, un cas ; `SeasonTransitionServiceTest`, un cas ; `PurgeCompletenessTest` |
| 26 | 3b | Supprimer une équipe emporte ses règles dans chaque plan, comptées par planning ; un coach sans séance dont l'indisponibilité est copiée dans février : février est listé et marqué ; effacer une personne retire ses règles des périodes et des copies de versions | `DeletionImpactParityTest` (bloquant), deux cas ; `PersonErasureLeavesNoTraceTest`, un cas |
| 27 | 3b | Déplacer une séance dans une période juge l'indisponibilité du coach sur les règles de la période | `tests/Integration/Service/PeriodMoveReadsPeriodRulesTest.php`, deux cas |
| 28 | 3b | Le diagnostic d'une version de période nomme la copie de la période, même si la règle a été renommée ou supprimée en saison | `tests/Integration/Service/PeriodDiagnosticNamesItsCopyTest.php`, deux cas |
| 29 | 3b | Abus : copie d'un autre club 404 identique à une inconnue ; Membre 403 ; saison archivée 409 ; `POST` et `DELETE` 405 ; liste sans plan 400 | `tests/Api/PeriodRulesApiTest.php`, six cas ; `Api/PeriodSettingUpsertTest`, `Api/UuidQueryParamGuardTest` adaptés ; `MemberWriteSweepTest`, `AccessDeclarationSweepTest` (bloquants) adaptés ; `SeasonReadonlyTest` vert |
| 30 | 3b | Chaque clé de la demande garde une source : les règles d'une période et `socleReferenceAssignments` en régime « garder » viennent de la période, plus du socle ; l'ordre de la demande est stable | `EngineRequestKeySourcesTest`, `InForceDoorTest` (bloquants) adaptés ; `Integration/EngineRequestOrderIsStableTest` vert ; `TeamLinkPayloadParityTest` (bloquant), un cas « période » |
| 31 | 3b | Un plan de période sans ligne de bien-être lève, il ne suit plus la saison | `tests/Integration/Service/TravelRuleStorageTest.php:107` retourné |
| 32 | 3b | L'écran d'une période affiche les copies que la route sert, sans recalcul du défaut | `PeriodConstraints.test.tsx`, deux cas ; `PeriodSteps.test` adapté ; `FrontRederivationRegistryTest` (groupe `contract`), entrée retirée |
| 33 | 3b | « Garder ses créneaux de saison » garde les créneaux du jour de la demande, même si le planning de saison change ensuite ; une doléance transférée de nouveau prend les créneaux du nouveau jour | `voeux-des-coachs.feature`, scénario neuf : « Étant donné les U15 le mardi à 18:00 dans le planning de saison en vigueur, et des vacances de février » / « Et la doléance de leur coach, qui demande à garder ses créneaux, transférée au planning des vacances » / « Quand le planning de saison passe les U15 au jeudi à 18:00 et que je le valide » / « Et que <geste> » / « Alors la génération des vacances de février place les U15 le <jour> à 18:00 ». `Exemples` : je génère les vacances, mardi ; je transfère de nouveau la doléance puis je génère, jeudi |
| 34 | 3b | La photo : ce qu'elle retient, quand elle est reprise, ce qui en part au moteur | `tests/Integration/Plans/SeasonSlotPhotoTest.php`, dix cas : prise au transfert, elle vaut les séances en vigueur du jour (une séance déplacée dans une version de travail non validée n'y est pas) ; le même horaire dans deux gymnases n'y est qu'une fois ; équipe sans séance : photo vide, rien n'est émis ; créée par l'API, elle est prise aussi ; un réglage envoyé par un script est ignoré ; changer l'équipe visée reprend la photo ; renommer ou éteindre puis rallumer la garde ; le gymnase de la photo supprimé : l'entrée n'est pas émise et la demande se construit ; équipe écartée de la période : rien n'est émis ; règle sans photo : la demande lève en nommant la commande. `CrossStack/SeasonSlotKeepSemanticsGateTest`, `CrossStack/SocleReferencePayloadParityTest` (régime « garder ») adaptés ; `Integration/Api/CoachWishTransferTest`, une assertion |
| 35 | 3b | Le jour de la conversion, une règle « garder ses créneaux » existante reçoit la photo du jour et sa demande est identique | Références 3, 8, 10 à l'octet ; chaîne ; `BubbleRulesConversionTest`, deux cas de plus (deux équipes qui gardent leurs créneaux dans la même période : même ordre qu'avant ; `--check` rend 1 tant qu'une règle n'a pas sa photo) |

**Retirés par `tank`, avec leur filet** : `ValidateChangesConfirmationTest.php:57`, `ScheduleCapabilityParityTest.php:192`, `PlanningPage.test.tsx:1307-1314`, `ClosureWindowDialog.test.tsx:185` (filet : ligne 1) ; les tests des lignes de règle de `PlanCompositionTest.php:314-381` en PR 3b (filet : lignes 22 et 23).

**Preuve = captures (`switch`), sans test** : tous les libellés du §9 ; liste au §12.

## 8. Carte des conséquences

| Comportement | Qui écrit | Qui lit | Garde avant | Garde après |
|---|---|---|---|---|
| Plans de période à la validation | `ValidateScheduleController.php:199-205`, `PendingChanges.php:121-124` | Accueil, radar | Supprimés si du froid change, jeton | Jamais touchés |
| Jeton de `validate` | `ValidateDialog.tsx`, `useValidateReopen.ts:54` | `ValidateScheduleController.php:188-194` | Exigé si suppression | Aucun ; celui d'`apply-pending-changes` reste |
| Lignes manquantes à la validation | `PlanComposition.php:322` | `ScheduleConstraintBuilder.php:567` | Posées par la propagation, cochées | Posées par `settleLines`, décochées |
| Ligne posée hors naissance | `PlanComposition.php:135-143`, `:446-461`, `:475-507` | Demande de la période | Cochée ou au défaut | Décochée |
| `cold_changed_at` | `ValidateScheduleController.php:206-212`, `PendingChanges.php:125-128` | `CoachWishResource.php:125` | Si `destroys()` | Si `changesCold()` |
| Marque « à revoir » | Suppression, `ensureLines`, validation | `SchedulePlanResource`, bandeau, carte | N'existe pas | Posée ; éteinte par « J'ai vu » ou une version réussie créée après |
| « J'ai vu » d'une alerte de période | `SchedulePlanProvisioner.php:601-607` | `PeriodPlanAlertResolver` | Une case par plan | Inchangée : la structure a sa propre écriture |
| Alerte de suppression | `DeletionImpactCounter.php:163-200` | `delete-confirm.tsx:97-101` | Un compte, versions en vigueur | Une liste par planning, terminés compris, sans les participations décochées |
| Bandeau « périmé » | — | `staleness.ts:22-50` | Dit « vos données ont changé » | Se tait sur cette cause quand le plan est marqué |
| Rangement d'une règle, d'une passerelle | Créateurs (`ConstraintStateProcessor`, `TeamLinkStateProcessor`, `DefaultConstraintSeeder`, `SeasonTransitionService`, `CoachWishTransferService`, `BcclSeeder.php:1041`, `:1680`, `:2250`, `:2469`, `LoadTestClubSeeder.php:540`) | Lecteurs du §2 | Club et saison | Le plan ; les lectures par entrée de calendrier ne changent pas |
| Règles et passerelles lues par la demande d'une période | — | `PeriodConstraintSelector.php:141-150`, `ScheduleConstraintBuilder.php:1115` | Celles du socle en vigueur, filtrées par les lignes | Copies du plan ; lève tant que le plan n'est pas converti |
| Identifiant émis, tri | — | Moteur ; `ScheduleConstraintBuilder.php:302`, `:1367`, `:1445-1447`, `:1813`, `:1833`, `:1841` | Identifiant de la ligne | `engineId()` partout |
| Créneaux de saison gardés | `CoachWishTransferService.php:281-292` (règle sans réglage) | `EngineRequestComposer.php:107-116`, `ScheduleConstraintBuilder.php:741-789` ; `PeriodTeams.tsx:90-98` ; `describeConstraint.ts:99-101` ; `MoveSlotService.php:1164-1200` (lit la règle, pas les créneaux : inchangé) | Séances du socle en vigueur relues à chaque génération | Photo rangée dans la règle à sa création ; la génération émet la photo ; lève tant que la règle n'est pas convertie |
| Créneaux lus au comblement | — | `EngineRequestComposer.php:118-127` | Séances du socle en vigueur, au geste « Combler » | Inchangé : le geste est le moment de la demande |
| Cause d'un diagnostic | `ScheduleDiagnosticsRecorder.php:169-176`, `:247-258` | `DiagnosticsPanel.tsx:300-303` | Règle de saison | En période, la copie du plan |
| Coche d'une période | `ConstraintPeriodOverrideStateProcessor.php:67-109` | `PeriodConstraints.tsx:156` | Ligne `plan_constraint`, défaut recalculé à l'écran | `isActive` de la copie, servi |
| « Charger » | `PlanStates.php:142-175` | Périodes | Le socle retire ou pose des lignes de règle dans les périodes | Le socle ne touche que son plan ; une période écarte une copie disparue |
| Copie d'une version | `PlanStates::capture` | « Charger », comparaison (`PlanState.php:44-49`) | Saison : règles et passerelles ; période : coches | Saison : inchangée ; période : règles et passerelles |
| Suppression d'un plan de période | `OverlayManager.php:99-106` | `PurgeCompletenessTest` | Emporte ses lignes de règle | Emporte ses copies ; les datées restent |
| Suppression d'une équipe, d'un gymnase, d'un coach | `ScopedConstraintStep`, `VenueConfigConstraintStep` | Alerte | Règles de la saison, puis leurs lignes | Règles de tous les plans, comptées par planning ; un gymnase supprimé reste nommé dans une photo, sans être émis |
| Déplacer une séance d'une période | `MoveSlotService.php:1041` | Coach qui tient la séance | Toutes les contraintes de la saison | Règles actives de la période et datées de son entrée |
| Bien-être d'un plan de période sans ligne | — | `ImplicitRuleResolver.php:126-135` | Suit la saison | Lève |
| Table `plan_constraint` | Commande de conversion | `assertRulesCopied` | Lue par toute période | Vide après conversion ; supprimée par une livraison ultérieure |
| Demande au moteur, contrat | `EngineRequestComposer` | Moteur | — | Contrat 1.12 inchangé ; référence 24 moins une ligne |

**Tests, décors, écrans et code à relire, PR par PR** (liste de `smith`, répartie par moi, à confirmer à l'ouverture de chaque PR ; les fichiers de la photo sont ajoutés en PR 3b)

| | PR 1 | PR 2 | PR 3a | PR 3b |
|---|---|---|---|---|
| Tests bloquants | `ApplyPendingChangesGuardsTest`, `ConstraintScopeChangeTest`, `ClosureWindowExtendTest`, `ScheduleCapabilityParityTest`, `LoadVersionTest` | `DeletionImpactParityTest`, `PlanCompositionTenantIsolationTest`, `MemberWriteSweepTest`, `AccessDeclarationSweepTest` | `ConstraintApiTest`, `Lot4MigrationChainTest`, `FamilyDeclarationSweepTest`, `PlanCompositionTenantIsolationTest`, `PurgeCompletenessTest` | `ConstraintApiTest`, `Lot4MigrationChainTest`, `LoadVersionTest`, `DeletionImpactParityTest`, `FamilyDeclarationSweepTest`, `PurgeCompletenessTest`, `MemberWriteSweepTest`, `AccessDeclarationSweepTest`, `EngineRequestReferenceTest` |
| Tests non bloquants | `ValidateChangesConfirmationTest`, `ValidateScheduleTest`, `PlanCompositionTest` | `SchedulePlanAlertSeenTest`, `CascadeDeleteApiTest`, `PlanCompositionTest` | `CalendarEntryApiTest`, `CascadeDeleteApiTest`, `GridLockAuditTest`, `SchedulePlanAnchorCascadeTest`, `BcclSeederIdempotenceTest`, `PeriodRedateTest` | `PeriodSettingUpsertTest`, `UuidQueryParamGuardTest`, `PeriodPlanSiblingCopyTest`, `PlanCompositionTest`, `SchedulePlanAnchorCascadeTest`, `BcclSeederIdempotenceTest`, `CoachWishTransferTest`, `PublicCoachWishTest`, `SeasonSlotKeepSemanticsGateTest`, `SocleReferencePayloadParityTest`, `SlotRemovalTest`, `CoachWishUpserterTest` |
| Décors | `SoclePlansContext`, `PendingChangesApplyContext`, `PeriodOverlayContext` | `MemberReadOnlyDecorTrait`, `PendingChangesApplyContext` | `ComposesPlanConstraintsTrait`, `EngineRequestRulesNetDecorTrait`, `Fixtures/lot-9/complements.sql` | `ComposesPlanConstraintsTrait`, `EngineRequestRulesNetDecorTrait`, `EngineRequestDecorTrait`, `MemberReadOnlyDecorTrait`, `PeriodOverlayContext`, `SoclePlansContext`, `CoachWishesContext`, `DailyCapSmallClubContext`, `Fixtures/lot-9/complements.sql` ; `Fixtures/lot-7/schema-avant.sql` : rien à vérifier tant que la table reste |
| Frontend | `planning/ValidateDialog`, `api`, `texts`, `lib/useValidateReopen`, `PlanningPage` et son test, `queries.test` ; `cockpit/ClosureWindowDialog` et son test, `api`, `queries`, `texts` | `planning/lib/staleness` et son test, `PlanningPage` et son test ; `cockpit/api`, `queries`, `RadarPanel.test`, `planAlertSeen.test` ; `shared/api/deletionImpact`, `shared/components/ui/delete-confirm` et son test ; `wizard/steps/TeamsStep.test` | — | `wizard/api`, `queries`, `steps/PeriodConstraints`, `PeriodSteps.test`, `steps/PeriodTeams` ; `planning/lib/describeConstraint` |
| Code backend | `PlanComposition` | `PlanComposition` | `PlanStates`, `PlanBirth`, `BcclSeeder` | `ConstraintPeriodOverrideResource`, `ConstraintPeriodOverrideStateProcessor`, `ConstraintPeriodOverrideStateProvider`, `Entity/PlanConstraint`, `PlanBirth`, `PlanComposition`, `PlanStates`, `BcclSeeder`, `EngineRequestComposer`, `ScheduleConstraintBuilder`, `CoachWishTransferService`, `ConstraintStateProcessor`, `ConstraintConfigValidator` ; relus sans y retirer leur cas `PlanConstraint` : `ScopedConstraintStep`, `VenueConfigConstraintStep`, `InForceCoherence` |

## 9. Parcours de bout en bout

- **Ajouter une règle au planning de saison en janvier.** Wizard du planning de saison, étape Contraintes, « pas le vendredi » ; régénérer puis « Valider », ou « Valider ces modifications ». Le dialogue liste « 1 règle ajoutée, retirée ou modifiée ». Les vacances de février gardent leur planning ; la règle n'apparaît pas dans leur Wizard. Pour l'y appliquer : la saisir dans le Wizard de février. Inverse : supprimer la règle et valider ; février ne bouge pas. Variantes : fermeture ; période créée ensuite (reçue, cochée selon sa nature) ; Membre (lecture).
- **Garder ses créneaux de saison.** Le coach des U15 coche « garder mes créneaux habituels » dans sa doléance ; le gestionnaire la transfère au planning des vacances de février le 10 décembre (`Vacances › Doléances › Transférer au planning`) : la règle retient « mardi 18:00, Gymnase Nord ». En janvier le planning de saison passe les U15 au jeudi, validé. Février, généré ensuite, les place le mardi à 18:00. L'étape Équipes de février et le panneau des règles disent le créneau gardé et sa date. Inverse : retirer la règle depuis l'étape Équipes de février (`PeriodTeams.tsx`, geste existant). Pour prendre le jeudi : transférer de nouveau la doléance. Variantes : équipe sans séance le jour de la demande (rien à garder) ; gymnase de la photo supprimé depuis (la règle ne garde plus ce créneau) ; équipe écartée de février (sans effet).
- **Supprimer un gymnase.** Wizard, étape Gymnases, corbeille. La fenêtre liste chaque planning touché, vacances de Noël terminées comprises. Après : bandeau et carte pour le planning de saison et février, pas pour Noël. Inverse : aucun. Variantes : gymnase qui désigne un match, **refusé comme aujourd'hui** (limite 2) ; équipe ; coach avec séances ; coach sans séance mais avec une indisponibilité ; objet décoché dans une période et sans autre ligne : cette période n'est pas listée.
- **Éteindre « à revoir ».** « J'ai vu » ; ou régénérer le plan avec succès. Membre : pas de bouton.
- **Créer une équipe en cours de saison.** Étape Équipes du planning de saison. Dans février elle est décochée, et février affiche « à revoir ». Inverse : la cocher dans février.
- **Remplacer le coach principal.** Étape Coachs, puis « Valider ces modifications ». Les séances du planning de saison changent de coach ; les périodes non terminées où l'équipe joue affichent « à revoir ».
- **Modifier une règle du planning de saison.** « SM1 pas avant 20:30 » passe à 21:00, validée. La fermeture de février garde 20:30, à l'écran comme à la génération.

**Textes qui changent, mot pour mot**

| Où | Texte |
|---|---|
| Dialogue de validation, sous la liste, toujours (PR 1) | « Vos plannings de période gardent leurs règles, leur grille et leurs séances. » |
| Même endroit, en plus, quand la liste porte de la structure (PR 2) | « Ceux que ces changements concernent afficheront « La structure du club a changé : ce planning est à revoir. » » |
| Dialogue de validation (supprimés) | « Aucun planning de période n'est supprimé. » ; « 1 planning de période pas encore commencé sera supprimé et devra être refait : {titre}. » et son pluriel ; « La doléance déjà reçue pour les vacances à venir est conservée. » et son pluriel ; le bouton « Valider et supprimer » |
| `planning/texts.ts:116` | « Aucune séance ne change de place : rien n'est régénéré. Les modifications valent ensuite pour les matchs ; les plannings de période gardent leurs règles, leur grille et leurs séances. » |
| `wizard/texts.ts:119-120` | « Premier planning de période : il part d'une copie de votre planning de saison. Modifier ensuite le planning de saison ne changera ni ses règles, ni sa grille, ni ses séances ; les équipes, gymnases et coachs restent communs à tous les plannings. » |
| `WizardLayout.tsx:479` (mon texte, calqué sur le précédent) | « Le planning de saison validé reste en vigueur. Ce que vous modifiez ici ne vaut qu'après validation, et ne changera ni les règles, ni la grille, ni les séances d'un planning de période déjà créé ; les équipes, gymnases et coachs restent communs à tous les plannings. » |
| `cockpit/texts.ts:133` | Supprimé |
| Refus 409 de `validate` | Supprimé : « Valider cette version supprime des plannings de période à venir : confirmez ce qui change. » |
| Bandeau et carte (neuf) | « La structure du club a changé : ce planning est à revoir. » ; bouton « J'ai vu » |
| Fenêtre de suppression (neuf, remplace `delete-confirm.tsx:97-101`) | « Plannings touchés : » ; par ligne « {planning} : » puis « aucune séance » / « 1 séance » / « {n} séances » ; pour un coach « 1 séance sans coach » / « {n} séances sans coach » ; puis, s'il y en a, « , 1 réglage » / « , {m} réglages » ; puis, pour une période terminée, « (terminé) » ; sous la liste « Les plannings en cours ou à venir afficheront « La structure du club a changé : ce planning est à revoir. » » |
| `describeConstraint.ts:99-101` et repère de `PeriodTeams.tsx` (remplace « garde ses créneaux de saison ») | Un créneau : « garde son créneau de saison du {JJ/MM} : {jour} {HH:MM}, {gymnase} » ; plusieurs : « garde ses créneaux de saison du {JJ/MM} : {jour} {HH:MM}, {gymnase} ; {jour} {HH:MM}, {gymnase} » ; aucun : « n'avait aucun créneau de saison le {JJ/MM} : rien à garder » ; gymnase supprimé depuis : « {jour} {HH:MM}, gymnase supprimé » |
| `ConstraintStateProcessor.php:207-210` | Supprimé : « Cette contrainte a des décochages par plan : retirez-les avant de la dater. » |
| `ConstraintPeriodOverrideStateProcessor.php:81`, `:87`, `:92` | Supprimés avec le `POST` |

## 10. Décisions

**Décisions du fondateur (2026-11-28)**
1. Chaque période porte sa copie des règles et des passerelles.
2. Un objet créé après coup arrive décoché, avec « à revoir ».
3. L'alerte liste les impacts, les lignes de l'objet partent, chaque planning touché affiche « à revoir ».
4. Le message s'affiche sur le planning de saison et les périodes non terminées, à leur écran et à l'accueil, et s'éteint à la régénération ou par « J'ai vu ».
5. La mention sur les doléances reste.
6. **Une passerelle supprimée en saison reste appliquée dans une période née avant**, sans y être visible jusqu'au lot 6.
7. **« Garder ses créneaux de saison » retient une photo**, prise au moment où la demande est faite : « quand je demande le planning la même chose que la saison, c'est au moment où je la demande ; si après la saison change, je ne dois pas être impacté ». Exemple : le coach des U15 demande le 10 décembre, ils sont le mardi à 18 h ; en janvier la saison passe au jeudi ; février garde le mardi à 18 h. Il n'y a plus aucune exception à la bulle.

**Tranché par le coordinateur** : une règle ajoutée au planning de saison n'apparaît pas dans une période née, même décochée ; un gymnase qui accueille des matchs reste non supprimable jusqu'au lot 6 ; une demande modifiée prend une nouvelle photo.

**Aucune question ne reste au fondateur.**

**Détails tranchés par ce plan, contestables**
1. Quatre PR au lieu de trois.
2. La commande de conversion supprime les lignes qu'elle a converties ; la table vide attend une livraison ultérieure.
3. Un changement de coach principal ou de catégorie ne marque que les périodes où l'équipe est cochée.
4. « J'ai vu » vaut pour tout le club.
5. Le nombre de séances d'un planning dans l'alerte est celui de sa version en vigueur, à défaut chargée.
6. La route `constraint_period_overrides` garde son nom jusqu'au Wizard unique du lot 6.
7. Déplacer une séance d'une période lit les règles de la période.
8. La feature est renommée.
9. « Demande modifiée » = doléance transférée de nouveau, ou écriture qui change l'équipe ; renommer, éteindre ou rallumer la règle garde la photo.
10. La photo vit dans le réglage de la règle, pas dans une table à elle.
11. Une entrée de la photo dont le gymnase a été supprimé reste rangée et n'est plus émise ; l'écran le dit.

## 11. Limites écrites

1. **Levée par la PR 3b.** Entre la PR 1 et la PR 3b, jamais déployé : une règle ajoutée reste visible, décochée, à l'écran d'une période née ; une règle supprimée ou datée quitte les périodes à la validation ; une règle modifiée y est encore lue ; « garder ses créneaux » relit encore le planning de saison.
2. Un gymnase qui accueille des matchs reste refusé à la suppression jusqu'au lot 6 ; l'alerte comptera les matchs dès que le lot 6 ouvrira ce geste.
3. Aucun geste ne modifie le contenu d'une règle dans une période, ni n'y ramène une règle ajoutée ou modifiée depuis en saison : il faut la saisir dans la période. Le Wizard unique du lot 6 l'apportera.
4. **Une passerelle supprimée dans le planning de saison reste appliquée dans une période née avant ; aucun écran de la période ne la montre jusqu'au lot 6** (décision 6).
5. Une version de période d'avant la conversion reçoit, dans sa copie, les règles du jour de la conversion avec la coche qu'elle portait.
6. Une contrainte datée est rangée dans le plan de saison, qui ne l'applique pas.
7. La demande du planning de saison émet toujours une règle éteinte avec `isActive` faux, celle d'une période ne l'émet pas.
8. **Deux gestes lisent encore le planning de saison, au moment où le gestionnaire les fait** : « Combler » et « Partir du planning de saison » ; c'est le moment de la demande, rien n'est relu ensuite. Un écran le lit pour comparer sans rien écrire : les écarts d'une fermeture avec le planning de saison (`SocleDeviationController`).
9. Une règle « garder ses créneaux » convertie reçoit la photo du jour de la conversion, pas celle du jour où le coach l'a demandée : ce jour-là n'est gardé nulle part.
10. La photo retient un gymnase ; s'il est supprimé ou fermé dans la période, le créneau n'est plus gardé, et aucun autre n'est proposé à sa place.
11. **`make bootstrap` après la PR 3b, sur une base qui porte des plans de période, celle du fondateur comprise** : il joue les migrations et rien d'autre. L'application démarre. Tout écran qui lit les règles d'une période lève avec la consigne (son Wizard, sa génération, les lectures de conflits de personnes qui passent par `PlanHoldingInputs.php:60`), jusqu'à ce que `app:plans:capture-version-states` puis `app:plans:convert-period-rules` aient tourné. Une base neuve ou seedée n'est pas concernée. Sur la base du fondateur, ces deux commandes ne se jouent qu'après annonce et avec son accord.
12. La table `plan_constraint` reste, vide, jusqu'à une livraison ultérieure.
13. Le message « à revoir » ne dit pas ce qui a changé.
14. **Non vérifié** :
    - que l'API des contraintes accepte de créer une règle « garder ses créneaux » (la ligne 34 le fige ; si elle le refuse, ce cas et l'appel dans `ConstraintStateProcessor` tombent) ;
    - qu'un planning de saison est toujours en vigueur quand une doléance est transférée ;
    - ce que le moteur fait d'une entrée « garder » dont le gymnase est désactivé dans la période (comportement d'aujourd'hui, non modifié) ;
    - que les graines créent ou non une règle « garder ses créneaux » ;
    - ce que fait le paramètre `edit` du lien d'un diagnostic en mode période ;
    - que `PersonEraser` retire d'une copie de version les règles de portée coach ;
    - l'ordre des purges de saison et de club pour les deux familles passées au niveau plan ;
    - les contextes Behat qui écrivent `constraint`, `team_link` ou `plan_constraint` en SQL brut ;
    - les points d'appel exacts de l'extinction ;
    - par quel chemin une équipe peut se trouver sans ligne dans une période au moment d'une validation ;
    - tous les écrans qui lisent les règles d'une période non convertie ;
    - la répartition par PR de la liste du §8 ;
    - le coût en secondes de chaque ligne.

## 12. Checklist de cadrage

- **Zones** : `backend/`, `frontend/`, `docs/`, `specs/`, `.github/workflows/ci.yml` (ligne 18), `CLAUDE.md` (§6). `engine/`, `landing/`, `system-pages/` : aucun fichier.
- **Autorisés** : `backend/src/{Plans,Deletion,Entity,Repository,State,ApiResource,Dto,Controller,Service,Seed,Structure,OpenApi,Command}`, `backend/migrations`, `backend/tests`, `backend/features`, `backend/behat.dist.php` ; `frontend/src/{features/planning,features/cockpit,features/wizard,shared/api,shared/components/ui}`, `frontend/tests/e2e`.
- **Interdits** : `engine/**`, `engine/CONTRACT_VERSION`, les trois `*ContractSchemaTest`, les références hors la 24, `tests/Fixtures/lot-4/`, `Entity/TeamCoach.php`, `Entity/MatchConstraint.php`, `Service/SocleGuard.php`, `Service/OrphanedFixtureFinder.php`, le régime de comblement d'`EngineRequestComposer.php:118-127`, `scripts/remote-deploy.sh`, `.github/workflows/deploy.yml`, `docs/ops/deploy.md`, `Makefile` (cible `bootstrap`).
- **Aucun refactoring hors périmètre** : confirmé. Non touchés : le refus de supprimer un gymnase à matchs, l'engagement d'une équipe, `PeriodVenues.tsx`, le nom de la route des coches, le message d'`OverlayManager.php:188`, la table `plan_constraint`, le formulaire public des doléances, le message de `MoveSlotService.php:1196`.
- **Axes §7.1 et NR** : *cycle des plans* (1, 2, 4 à 7, 9 à 12, 24, 25) ; *sens des contraintes* (1, 3, 22, 23, 27, 33, 34) ; *chaîne de génération* (15, 21, 30, 35) ; *isolation* (13, 19, 29) ; *contrat avec le moteur* : non modifié, `socleReferenceAssignments` garde sa forme ; *périmètre engagé*, *auth et adhésions* : non touchés. Un test neuf bloquant, `ci.yml` et `blocking-tests.md` dans la même PR : ligne 18. Non bloquants, et le plan le dit : `StructureChangeMarkTest`, `RulesOwnedByPlanTest`, `BubbleRulesConversionTest`, `PeriodMoveReadsPeriodRulesTest`, `PeriodDiagnosticNamesItsCopyTest`, `PeriodRulesApiTest`, `SeasonSlotPhotoTest`.
- **Tests d'abus** : pas de section « Signaux » ; chemins nommés : lignes 13, 19, 29, et le cas « réglage envoyé par un script » de la ligne 34.
- **`/security-review`** : PR 2 (courte), PR 3a, PR 3b. Non : PR 1.
- **Contre-revue** : `smith`, deux passes faites ; cette v4 est la dernière version. La photo des créneaux de saison, décidée après sa seconde passe, n'a pas été relue par lui : voir « Contre-revue de la photo » sous la PR 3b.
- **Behat touchés** : `le-socle-commande-les-plans.feature` (renommée), `valider-des-modifications-sans-regenerer.feature`, `supprimer-emporte-ce-qui-en-depend.feature`, `plan-de-periode-en-overlay.feature`, `voeux-des-coachs.feature` (un scénario neuf) ; rejouées : `charger-une-version-ramene-son-etat`, `preparer-la-saison-suivante-reprend-la-structure`, `effacer-une-personne-efface-tout`, `une-contrainte-saisie-est-honoree` ; contextes au §8.
- **Playwright touchés** : `member-read-only.spec.ts` ; `journey.spec.ts` et `closure-extend.spec.ts` à rejouer ; `visual-reference.spec.ts` si la référence « wizard contraintes » en période change.
- **Feature qui prouve la zone** : `chaque-planning-vit-dans-sa-bulle.feature`, `supprimer-emporte-ce-qui-en-depend.feature`, `plan-de-periode-en-overlay.feature`, `voeux-des-coachs.feature`.
- **Plafonds**, estimations non mesurées :

  | PR | Backend | Behat | Front | e2e |
  |---|---|---|---|---|
  | 1 | 0 | +20 s | 0 | 0 |
  | 2 | +20 s | +45 s | +2 s | +5 s |
  | 3a | +20 s | 0 | 0 | 0 |
  | 3b | +55 s | +75 s (cinq générations) | +1 s | 0 |

  Behat part déjà au-dessus du plafond en local. S'il déborde : la ligne 9 garde deux exemples, la ligne 22 deux, la ligne 33 un seul (le second passe dans `SeasonSlotPhotoTest`), la ligne 2 s'arrête avant la génération. Si backend déborde : la ligne 21 garde six cas, la ligne 34 six. Au-delà, ligne datée du fondateur dans la PR.
- **Contrôle visuel (`switch`)** :
  - PR 1 : dialogue de validation (rien ne change ; liste et sa phrase) ; dialogue « Valider ces modifications » ; aperçu de re-datage d'une fermeture ; étape Génération d'un premier planning de période ; bandeau du Wizard.
  - PR 2 : fenêtre de suppression (gymnase avec trois plannings dont un terminé ; équipe ; coach avec séances ; coach sans séance ; objet sans rien ; singulier et pluriel) ; `/planning` avec le bandeau (planning de saison en vigueur, période validée, plan aussi « périmé ») ; accueil avec la carte ; dialogue de validation avec la phrase de structure ; vue Membre.
  - PR 3b : étape Contraintes d'une période (ses copies ; une règle dont la source a été renommée ou supprimée en saison) ; étape Équipes d'une période et panneau des règles avec « garde son créneau de saison du… » (un créneau, plusieurs, aucun, gymnase supprimé).
- **Documentation** : au fil des PR : ADR-0008 (« État de la réalisation » ; en PR 3b, la décision de la photo), `specs/courantes/planning-lifecycle-validated.md`, `accueil-cockpit-temporel.md`, `types-de-planning.md`, `etat-des-lieux.md`, `CLAUDE.md` §6, `backend/AGENTS.md:31`, `backend/docs/backend-controllers.md`, `backend-inventory.md`, `commands.md`, `constraints.md`, `constraint-config-keys.md`, `generation-flow.md`, `TENANT.md`, `docs/security/rls.md`, `docs/glossary.md` (« Garder ses créneaux de saison »), `frontend/docs/frontend-features.md`, `frontend-wizard.md`, `docs/testing/test-coverage-map.md`, `blocking-tests.md`, `.claude/skills/validation-runner/SKILL.md:33`, `openapi-snapshot.json`, `lot-conception-filet.md`. PR 3a : ADR-0005, bloc daté dans le plan du lot 9, fiche du chantier et §6 du découpage. PR 3b : ADR-0007 (limite du coach principal), ADR-0004 (la référence au socle), procédure de conversion dans la fiche du découpage.
- **Retour au fondateur si** : une mesure 1, 2 ou 3 hors attendu ; une mesure 4 non nulle ; une règle « garder ses créneaux » permanente (mesure 7) ; une référence autre que la 24 qui devrait changer ; `diff -r` non vide ; un plafond ; un lecteur de règle qui ne peut pas dire quel plan il lit ; un quatrième écrivain de la marque ; la commande de conversion qui s'arrête sur une base de référence.

## 13. Exécution

| Ordre | PR | Ce qu'elle livre | Ce qui la rend rouge |
|---|---|---|---|
| — | Lot 9, PR 3 ; PR de doc (ADR-0008) | Hors de ce plan | — |
| 1 | PR 1 · Valider ne supprime plus rien | Validation sans suppression ni jeton ; toute ligne posée hors naissance décochée | Un plan de période supprimé ; une ligne de période changée par une validation ; une période qui ne se génère plus après une validation ; `apply-pending-changes` sans jeton |
| 2 | PR 2 · La structure informe | La marque, le bandeau, la carte, la liste de l'alerte | Un plan terminé marqué ; un plan touché non annoncé ; un plan annoncé pour une seule participation décochée ; deux bandeaux ; un « J'ai vu » d'alerte de période effacé ; un plan d'un autre club marqué |
| — | Lot 9, PR 4 | Où une place se libère | — |
| 3 | PR 3a · Rangées dans leur plan | Colonne de plan sur deux tables, la porte | Une référence qui bouge ; une lecture hors porte ; une modification annoncée sur un planning de saison |
| 4 | PR 3b · La copie et la photo | Copies à la naissance, photo des créneaux de saison, commande de conversion | Une référence de période autre que la 24 qui bouge ; une période changée par une règle de saison ; une règle ajoutée visible dans une période née ; une génération de période qui relit les séances du socle hors comblement ; une période ou une règle non convertie qui passe en silence ; un « Charger » de période qui lève |
| — | Lot 9, PR 6 ; lot 6 (v4) | Hors de ce plan | — |
| — | Lot 10 | En pause chez le fondateur. S'il reprend, ses PR passent entre deux PR de ce chantier, jamais en même temps (`PersonEraser`, `planning/queries.ts`, `PlanningPage.tsx`, `journey.spec.ts`, `member-read-only.spec.ts`, l'état des lieux sont communs). Ce chantier ne l'attend pas | — |
| — | Livraison ultérieure | La migration qui supprime `plan_constraint`, protégée par le contrôle de la commande | — |

**Pas d'exécution avant** : la validation de ce plan par le fondateur, le merge de la PR de doc et de la PR 3 du lot 9 ; les mesures de `link` avant la PR 3a.

**Recommandation : GO pour validation par le fondateur.** Réserve : la photo des créneaux de saison n'a pas eu de contre-revue ; la montrer à `smith` avant d'ouvrir la PR 3b.

**Laissé hors périmètre, volontairement** : modifier une règle ou une passerelle dans une période, y ramener une règle de saison, la suppression d'un gymnase à matchs, dire ce qui a changé dans le message, l'émission des règles éteintes du planning de saison, la porte de l'en vigueur pour les périodes, la suppression de la table `plan_constraint`, proposer un autre créneau quand le gymnase d'une photo disparaît.

## Résumé pour le fondateur

1. **PR 1.** Valider le planning de saison ne supprime plus aucun planning de vacances ou de fermeture. Exemple : vous ajoutez « pas le vendredi » en janvier et validez ; les vacances de février restent telles quelles.
2. **PR 1, suite.** Une équipe ou un gymnase créé en cours de saison arrive décoché dans les périodes déjà préparées : à vous de le cocher si vous le voulez en février.
3. **PR 2.** Quand la structure change, chaque planning concerné affiche « La structure du club a changé : ce planning est à revoir. », sur son écran et à l'accueil. Vous l'éteignez par « J'ai vu » ou en régénérant.
4. **PR 2, suite.** Avant de supprimer un gymnase, une équipe ou un coach, la fenêtre liste les plannings touchés. Exemple : « Planning de la saison : 6 séances », « Vacances de février : 2 séances », « Vacances de Noël : 3 séances (terminé) ».
5. **PR 3a.** Rien ne change pour vous : les règles et les passerelles sont rangées avec leur planning.
6. **PR 3b.** Chaque période garde les règles qu'elle avait à sa création. Exemple : « SM1 pas avant 20:30 » passe à 21:00 en janvier ; février garde 20:30, Pâques, créé ensuite, prend 21:00. Une règle ajoutée ensuite n'apparaît pas dans février : vous la saisissez dans février si vous la voulez.
7. **PR 3b, suite.** « Garder ses créneaux de saison » retient les créneaux du jour de la demande. Exemple : le coach des U15 demande le 10 décembre, ils sont le mardi à 18 h ; la saison passe au jeudi en janvier ; février garde le mardi. Pour prendre le jeudi, vous transférez de nouveau sa doléance.
8. **Ce qui ne change pas encore** (lot 6) : un gymnase qui accueille des matchs ne se supprime pas ; on ne modifie pas une règle copiée dans une période ; une passerelle supprimée en saison reste appliquée en février sans y être visible.
9. **Sur votre base de travail**, après la PR 3b, deux commandes sont à jouer une fois pour convertir vos périodes ; d'ici là leurs écrans s'arrêtent sur un message qui le dit. Rien ne sera lancé sans votre accord.
10. **Plus aucune question ne vous attend** : il reste à valider ce plan.

## Fichiers à relire en premier

- docs/architecture/adr-0008-planning-bubble.md
- backend/src/Service/EngineRequestComposer.php
- backend/src/Service/ScheduleConstraintBuilder.php
- backend/src/Service/CoachWishTransferService.php
- backend/src/Service/ConstraintConfigValidator.php
- backend/src/Service/ConstraintValidationService.php
- backend/src/State/Processor/ConstraintStateProcessor.php
- backend/src/Service/PeriodConstraintSelector.php
- backend/src/Service/PlanHoldingInputs.php
- backend/src/Service/MoveSlotService.php
- backend/src/Service/SchedulePlanProvisioner.php
- backend/src/Plans/PlanComposition.php
- backend/src/Plans/PlanStates.php
- backend/src/Plans/PlanBirth.php
- backend/src/Plans/InForce.php
- backend/src/Plans/ValidationImpact.php
- backend/src/Plans/PendingChanges.php
- backend/src/Controller/ValidateScheduleController.php
- backend/src/Entity/Constraint.php
- backend/src/Entity/TeamLink.php
- backend/src/Entity/PlanConstraint.php
- backend/src/Deletion/DeletionImpactCounter.php
- backend/src/Deletion/CascadePlan.php
- backend/tests/Integration/Migration/Lot4MigrationChainTest.php
- backend/tests/CrossStack/SeasonSlotKeepSemanticsGateTest.php
- backend/tests/Fixtures/engine-requests/periode-3-generation-sur-place-verrou-garder-creneaux.json
- backend/features/chaque-planning-vit-dans-sa-bulle.feature
- backend/features/voeux-des-coachs.feature
- frontend/src/features/wizard/steps/PeriodTeams.tsx
- frontend/src/features/wizard/steps/PeriodConstraints.tsx
- frontend/src/features/planning/lib/describeConstraint.ts
- frontend/src/features/planning/ValidateDialog.tsx
- frontend/src/shared/components/ui/delete-confirm.tsx
- specs/evolution/lot-conception-decoupage.md
- scripts/remote-deploy.sh
- Makefile