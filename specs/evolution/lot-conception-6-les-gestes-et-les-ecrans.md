# Lot 6 · Les gestes et les écrans : le plan

**Ordre de lecture** : l'annexe 2 fait foi sur l'avenant, l'avenant sur la v4, l'annexe de la v4 sur la v4. Un passage du corps contredit par un texte plus haut dans cet ordre porte un renvoi « voir annexe 2 » ; la v4 parle de douze PR, l'avenant en compte quinze, plus une ou deux PR « Restes » (annexe 2).

---

# Lot 6 · Les gestes et les écrans : plan d'exécution (v4, dernière version permise)

**Statut : v4, réécrite sur la règle de la bulle (ADR-0008, fondateur 2026-11-28). Il n'y aura pas de v5.** Voie **Full**. Branche cible `lot/conception`, une PR ouverte à la fois, « Lot Gate » seul ; avant chaque merge : `make -C backend tests-complete`, `/validation-runner`, features et specs de la zone sur la stack d'épreuve. Exécutant de chaque PR : `neo`, après les rouges de `tank`.
**Cadrage** : la conception validée en tient lieu (`specs/evolution/lot-conception-decoupage.md` §5, décision 3). Fiche : découpage `:284-297`. Cible : `conception-cible.md` §5, §9.4, §12, §13, §14, §19, §20. Décision qui commande : `docs/architecture/adr-0008-planning-bubble.md`.

**Ce que ce plan suppose** : tête `a4cd088bd` de `lot/conception` (bulle PR 1, 2, 3a, 3b livrées ; lot 9 livré, sa PR 5 remplacée par la bulle). Tous les `fichier:ligne` ont été relus le 2026-11-29 ; **à relire à l'ouverture de chaque PR**.

**Non lu en entier** : `PlanningPage.tsx`, `VenuesStep.tsx`, `PeriodVenues.tsx` hors `:60-110`, `ConstraintsStep.tsx` hors les lignes citées, `useStepValidation.ts`, `PlanStates.php`, `PlanBirth.php` hors ses signatures, `InForce.php`, `EntityCascadeDeleter.php`, `MutualizeSlotService.php`, `SeasonTransitionService.php`, les deux graines, `confirm-dialog.tsx`, le contenu des tests trouvés par recherche.

**Contre-revue** : le plan touche la demande au moteur, la génération, le Wizard et cinq axes §7.1 : `smith` passe AVANT la validation du fondateur. Cette version étant la dernière, ce que `smith` relèvera devient une question au fondateur ou une limite écrite, pas une v5.

---

## 1. Besoin reformulé

1. Un écran « Structure du club » : équipes, gymnases, personnes avec leurs contacts ; on y crée, renomme, supprime.
2. Un seul Wizard pour tous les plannings ; les écrans de période en double disparaissent. Dans une période, les règles et les passerelles copiées à sa naissance se voient et se modifient.
3. Le planning de saison reçoit la case « participe » pour ses équipes et ses gymnases. **Chaque planning a sa case, aucune n'en commande une autre.**
4. Ce qui reste de la suppression forte : une équipe engagée et un gymnase qui accueille des matchs deviennent supprimables, après l'alerte (déjà livrée pour les plannings) et le mot « supprimer » ; les matchs du gymnase sont dépointés ; le niveau d'une équipe engagée reste figé.
5. Une seule déclaration par objet côté écran.
6. La page du planning rangée, sans changer ce qu'elle fait.
7. Renvois encore ouverts des autres lots : clés étrangères (lots 4, 5, 7, 9) ; fin de `schedulePlanId: null` à l'API (lot 4) ; bouton d'effacement d'une personne (lot 3) ; nom de la route `constraint_period_overrides` et visibilité d'une passerelle de période (bulle, limites 3, 4 et détail 6).
8. La demande au moteur reste identique tant que rien n'est décoché dans le planning de saison. Contrat inchangé (1.12).

**Ambiguïtés** : quatre questions que la bulle ne tranche pas, une demande de GO groupée pour des lignes de roadmap, huit détails tranchés par le plan (§10).

## 2. Constats vérifiés dans le code

**Déjà livré, donc hors de ce plan**
- La fenêtre de suppression liste chaque planning touché et annonce « à revoir » : `frontend/src/shared/components/ui/delete-confirm.tsx:113-127` ; `backend/src/Deletion/DeletionImpact.php:25-30`.
- Une équipe ou un gymnase créé après la naissance d'une période y naît décoché et la marque « à revoir » : `backend/src/Plans/PlanComposition.php:142-153`, `:351-358`, `:313-318`.
- Une période lit ses propres copies de règles et de passerelles : `backend/src/Service/PeriodConstraintSelector.php:141-144` ; `backend/src/Service/ScheduleConstraintBuilder.php:1112`.
- L'état « des modifications attendent la validation » (cible §19, point 3) : `frontend/src/features/wizard/WizardLayout.tsx:204-210`.

**Suppression : ce qui reste refusé**
- Équipe engagée : refus (`backend/src/State/Processor/TeamStateProcessor.php:71-74`), annoncé `blocked` (`backend/src/Deletion/DeletionImpactCounter.php:56-63`), corbeille grisée (`frontend/src/features/wizard/steps/TeamsStep.tsx:211`), textes `frontend/src/features/wizard/texts/teams.ts:73`, `:112-113`. La cascade emporte déjà ses matchs et son engagement (`backend/src/Deletion/CascadePlan.php:70-74`).
- Gymnase : refus dès qu'un match le désigne (`backend/src/State/Processor/VenueStateProcessor.php:97-99`), annoncé `blocked` (`DeletionImpactCounter.php:76-87`) ; aucune étape de la cascade ne dépointe un match (`CascadePlan.php:116-121`) ; raison déclarée sur la colonne (`backend/src/Entity/Fixture.php:109`). La phrase de l'alerte sur les matchs existe déjà, inatteignable tant que le geste est refusé (`delete-confirm.tsx:132-144`, filtre de la clé `venue_fixture` `:85`).
- Un match à domicile placé, saisi ou validé sans gymnase est refusé à l'écriture (`backend/src/State/Processor/FixtureStateProcessor.php:249-259`). Le dépointage remet le match « à placer » et son suivi fédéral « à saisir », sans filtre de date (`backend/src/Service/FixtureVenueLossMarker.php:44-63`) ; la validation d'un planning dépointe déjà tout match dont le gymnase a disparu, joué ou non (`backend/src/Service/OrphanedFixtureFinder.php:36-49`).
- Coach : aucune garde (`backend/src/State/Processor/CoachStateProcessor.php:57-62`). Niveau figé : `TeamStateProcessor.php:160-168`, `TeamsStep.tsx:172`.
- Aucune fenêtre ne demande d'écrire un mot (`delete-confirm.tsx:153-166`). Aucune suppression ne prend de verrou de club (`backend/src/State/Processor/AbstractStateProcessor.php:276-292`, aucun verrou dans `backend/src/Service/EntityCascadeDeleter.php`) ; l'effacement d'une personne prend celui de génération puis celui de placement et les rend (`backend/src/Structure/PersonEraser.php:103-153`).
- NR bloquants : `backend/tests/Security/EngagedTeamGuardTest.php:107`, `:383`, `:597` (`.github/workflows/ci.yml:771`) ; `DeletionImpactParityTest` (`ci.yml:1011`).

**Participation**
- Ligne d'équipe dans chaque plan, planning de saison compris ; celle du planning de saison naît cochée et rien ne l'écrit ensuite (`PlanComposition.php:119-133`). Aucune ligne de gymnase au planning de saison (`PlanComposition.php:195-203`, `:344-346`).
- La demande du planning de saison prend toutes les équipes et tous les gymnases, sans coche (`ScheduleConstraintBuilder.php:900-901`).
- **Les sept filtres de la demande d'une période** : équipes décochées (`:1061-1064`) ; règles d'équipe sérialisées qui les visent (`:1144-1151`) ; gymnases décochés (`:1072-1075`) ; leurs créneaux (`:1049-1051`) ; leurs séances verrouillées (`:1092-1095`) ; leurs réservations (`:1101-1104`) ; règles de gymnase et règles qui les nomment (`:1159-1181`). Réservation et séance verrouillée ne sont pas filtrées par équipe.
- Une période qui naît coche ses équipes selon sa nature et tous ses gymnases (`PlanComposition.php:142-150`, `:356`), en prenant séances et plafond sur la ligne de travail du planning de saison, pas sur la version en vigueur (`:110-112`, `:149`).
- Les routes de période refusent le planning de saison (`backend/src/State/Processor/TeamPeriodOverrideStateProcessor.php:72-74`, `:137-142`).
- `Team.isActive`, `Venue.isActive` : aucun écran ne les bascule (`TeamsStep.tsx:585`, `VenuesStep.tsx:508`), `buildForSocle` ne les lit pas. Lecteurs : `MutualizeSlotService.php:131`, `:389` ; `SharedTrainingBlockStateProcessor.php:222` ; `ParcImportAnalyzer.php:1148` ; `ParcImportExecutor.php:1562` ; `VenueAliasResolver.php:156` ; `SeasonTransitionService.php:343`, `:459` ; `TeamStateProvider.php:91-95` ; déclaré froid sur le gymnase (`Entity/Venue.php:22`).

**Le Wizard, en double pour les périodes**
- Six étapes (`frontend/src/features/wizard/lib/steps.ts:12-18`) ; mode et entrée de calendrier dans un store persisté (`wizard/store.ts:8`, `:73-74`, `:83-96`). Bifurcations : `TeamsStep.tsx:383-392`, `VenuesStep.tsx:277`, `CoachesStep.tsx:312-313`, `ConstraintsStep.tsx:811-813`, `:827-858`. Parcours guidé d'un club qui n'a jamais généré : `WizardLayout.tsx:202`.
- Étape Équipes d'une période : case, séances, préréglages, liens (`PeriodTeams.tsx:229-239`, `:259`) ; elle lit les passerelles **du planning de saison** (`:87`), en lecture seule (`:333`), alors que la génération lit celles de la période.
- Étape Contraintes d'une période : la liste des copies n'offre que la coche (`PeriodConstraints.tsx:157-158`, `:174`) ; une règle saisie là naît datée de l'entrée de calendrier (`ConstraintsStep.tsx:469`).
- Côté serveur : `/api/constraints` et `/api/team_links` ne servent que le planning de saison (`State/Provider/ConstraintStateProvider.php:38`, `State/Provider/TeamLinkStateProvider.php:46`) et rangent toute écriture au planning de saison (`State/Processor/ConstraintStateProcessor.php:126`) ; la route des copies ne change que la coche (`State/Processor/ConstraintPeriodOverrideStateProcessor.php:37-45`).
- Le planning de saison est « pas de plan » à l'API : `backend/src/Plans/SoclePlan.php:60-70`, onze appels (`GroupReservationController.php:135`, `TeamSoloBudgetStateProvider.php:81`, `VenueTravelRuleSettingStateProcessor.php:68`, `VenueTravelRuleSettingStateProvider.php:56`, `ImplicitRuleSettingStateProvider.php:47`, `ImplicitRuleSettingStateProcessor.php:71`, `:81`, `SharedTrainingBlockStateProcessor.php:73`, `AbstractStateProcessor.php:154`, `AbstractStateProvider.php:90`) ; exceptions de `backend/tests/Architecture/NoNullPlanBranchTest.php:30-33`. Côté écran, 39 fichiers hors tests lisent `schedulePlanId` (`ConstraintsStep.tsx:840-841`, `:858`, `TeamsStep.tsx:404`, `:495`).

**Personnes et contacts**
- L'étape Coachs saisit l'e-mail, pas le téléphone (`CoachesStep.tsx:147-155`) ; le serveur sait écrire le téléphone (`CoachStateProcessor.php:144-158`).
- Trois réponses lisibles par un Membre servent un contact : la liste des coachs (`backend/src/ApiResource/CoachResource.php:28`, `:58-61`, `:90-91`) ; la collecte de doléances (`backend/src/Service/CoachWishCampaignPresenter.php:86`, le lien personnel étant réservé au gestionnaire `:91-92` ; lu par `frontend/src/features/coach-wishes/SollicitationTab.tsx:67`) ; la boîte aux lettres d'un club à horloge simulée (`backend/src/Controller/MailboxController.php:27-33`, `:76`).
- Effacement d'une personne : commande seule (`backend/src/Command/ErasePersonCommand.php:30-31`).

**Clés étrangères** : 38 colonnes déclarées `#[RefersTo]` vers équipe, gymnase, coach ou contrainte ; en base, deux clés seulement, vers un coach, en cascade (`backend/migrations/Version20260726100000.php:47`, `Version20261110120000.php:38`). Colonnes à plusieurs cibles : `Entity/Constraint.php:78-80`, `Entity/MatchConstraint.php:73-74`. `Constraint.copied_from_id` est déclaré « garder » (`Constraint.php:65`).

**Données de l'écran** : trois exemplaires des types (`wizard/api.ts:16`, `:160`, `:594` ; `planning/api.ts:397`, `:415`, `:435` ; `matches/api/teams.ts:8`, `:58`, `matches/api/venues.ts:5`) ; deux clés (`wizard/queries.ts:71`, `:147`, `:735` ; `planning/queries.ts:224`, `:228`, `:253` ; `matches/queries.ts:353`, `:361`, `:385`) ; trois ponts (`wizard/queries.ts:32`, `:47`, `:62`).

**Périodes : « Rouvrir »** : `backend/src/Controller/ReopenScheduleController.php:51`, `:97` dépointe ; des vacances sans version pointée valent « aucun entraînement » pour le radar (`backend/src/Service/EffectiveScheduleResolver.php:57-70`) ; « Retravailler » n'accepte que le planning de saison (`ReworkScheduleController.php:83-85`) ; « Charger » refuse une période validée (`LoadVersionController.php:95`) ; bouton `frontend/src/features/planning/PlanningToolbar.tsx:223-231`.

**Page du planning** : 1 933 lignes, un export, six propriétés (`frontend/src/features/planning/PlanningPage.tsx:114`).

**Filet existant** : 29 références de demande au moteur (`backend/tests/Fixtures/engine-requests/`) ; `Lot4MigrationChainTest` ; aucun spec e2e ne parcourt les trois étapes d'une période ; plafonds 1000, 950, 635, 230 s (`test-time-ceiling.json`).

## 3. Conception par objet

| Objet | Le plus simple | Ce que ça supprime | Un seul endroit |
|---|---|---|---|
| Participation | Toute équipe et tout gymnase a sa ligne dans tout plan, planning de saison compris ; la demande du planning de saison applique les sept filtres de la période ; aucune case n'en écrit une autre | `Team.isActive`, `Venue.isActive`, la branche « pas de ligne de gymnase au planning de saison », deux routes de réglage de période | `Plans/PlanComposition.php` |
| Suppression forte | `strong` et un jeton de l'alerte vue ; les deux verrous du club tenus pendant la cascade ; les matchs du gymnase dépointés par une étape de la cascade | Les deux refus, `blocked` à vrai, la corbeille grisée | `Deletion/DeletionImpactCounter.php`, `Deletion/CascadePlan.php` |
| Clés étrangères | Une clé par colonne déclarée à une seule cible, le club dans la clé, sans effacement : la base refuse | Les lignes orphelines possibles | `Structure/RefersTo.php` |
| Règles et passerelles d'un plan | `/api/constraints` et `/api/team_links` servent le plan demandé ; une copie de période se modifie et se supprime comme une règle | La route `constraint_period_overrides`, `PeriodConstraints.tsx`, la lecture des passerelles de saison par une période | `State/Provider/ConstraintStateProvider.php`, `TeamLinkStateProvider.php` |
| Contacts | Servis au gestionnaire seul ; un oui/non là où un Membre a besoin de savoir qu'une adresse existe (question 2) | Trois expositions | `Structure/PersonDirectory.php` |
| Données de l'écran | Trois fichiers dans `shared/structure/` | Neuf types, trois ponts | `frontend/src/shared/structure/` |
| Structure et Wizard | Trois éditeurs extraits une fois, montés par la page et par les étapes | `PeriodTeams.tsx`, `PeriodVenues.tsx`, `PeriodConstraints.tsx`, `PeriodAnchorGate.tsx`, l'état `base` de l'ancre, `SoclePlan::fromApi`/`toApi` | `features/structure/` |
| Période retravaillée | « Retravailler » accepte tout plan validé (question 3) | `ReopenScheduleController`, le refus de `LoadVersionController.php:95` | `ReworkScheduleController` |

**Écarts à la fiche et à la cible, à valider avec le plan**

| # | La fiche ou la cible dit | Ce plan | Raison |
|---|---|---|---|
| E1 | `CascadePlan` « remodelée » | Elle reste l'exécutant ; une étape de plus (matchs dépointés) | La base ne sait pas annoncer |
| E2 | Clés partout | Aucune pour une colonne à plusieurs cibles, ni pour `KEEP` et `CUSTOM`, ni vers `plan_constraint` (table inerte) | Une colonne, trois cibles |
| E3 | §19, point 1 : « ajouter une équipe » depuis le Wizard de tout plan | Offert dans la structure et dans le Wizard du planning de saison ; pas dans celui d'une période, qui renvoie à la structure | ADR-0008, décision 2 : « un planning de période ne change jamais la structure » |
| E4 | Suppression « avec le mot » | L'écran demande le mot ; le serveur exige le jeton de l'alerte vue | Un script doit avoir lu la liste |
| E5 | « Les mêmes écrans » | Une règle saisie dans une période naît encore datée de son entrée de calendrier | Le modèle des fermetures et des doléances transférées en dépend (`PeriodConstraintSelector.php:90-94`) |
| E6 | Séances « au plan » | `TeamResource` sert encore séances et plafond du planning de saison | Planning et doléances les lisent |

## 4. Découpage : douze PR courtes

Raison du nombre : chaque PR se relit en une séance ; trois portent une conversion (3, 4, 8c) et ne se mélangent pas à un changement d'écran.

### PR 1 · « Le filet du lot 6 » (aucun comportement ne change)
- Spec e2e de l'actuel : Wizard de vacances (décocher une équipe, désactiver un gymnase, décocher une règle, générer).
- Test de l'actuel côté serveur : en période, équipe décochée avec réservation, avec séance verrouillée, gymnase décoché.
- Mesures de `link` (§6). Tests : lignes 1 et 2. `/security-review` : non.

### PR 2 · « La suppression forte »
- Serveur : `DeletionImpact` (`strong`, `confirmToken`, `playedFixtures`) ; `CascadePlan::forVenue` reçoit `FixtureVenueLossStep` (tous les matchs qui désignent le gymnase, joués compris, par `FixtureVenueLossMarker::markWith`) ; les trois processeurs exigent le jeton quand `strong` ; **toute suppression d'équipe, de gymnase ou de coach prend le verrou de génération puis celui de placement, les tient pendant la cascade, les rend après succès comme après échec** (patron `PersonEraser.php:103-153`) ; la garde de suppression de `TeamEngagementGuard` et le refus de `VenueStateProcessor.php:97-99` sont retirés ; raison de `Fixture.php:109` réécrite.
- Écran : `delete-confirm.tsx` (champ « supprimer ») ; `TeamsStep.tsx:211` (corbeille active ; `:172`, le niveau, reste grisé) ; `texts/teams.ts:73`, `:112-113`.
- Documents : `CLAUDE.md` §7.1 (« périmètre engagé » : le niveau reste figé, la suppression devient forte).
- Tests : lignes 3 à 9. `/security-review` : **oui, courte** (purge de données).

**Livrée le 2026-11-30 (PR 2), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **La participation seule ne rend pas une suppression forte** : la ligne `plan_team` / `plan_venue` de l'objet ne compte ni dans `strong` ni dans les plannings touchés (`TouchedPlans`) ; un objet dont rien d'autre ne dépend se supprime d'une confirmation simple, sans mot à écrire.
- (b) Le texte de la fenêtre dit « N matchs **prévus** dans ce gymnase redeviendront « à placer » » (et non « placés » : l'annonce compte aussi les matchs importés non placés), puis « Dont N déjà joués » et le conseil de décocher le gymnase dans les plannings (`delete-confirm-texts.ts`).
- (c) Le focus initial de la fenêtre va au champ « supprimer » (`ConfirmDialog`, `confirmPhrase`).
- (d) Les tests d'engagement (`EngagedTeamGuardTest`) sont passés sur le **niveau figé** : c'est lui qui prouve qu'une équipe est engagée, la suppression n'étant plus refusée ; `DeletionImpactParityTest` compte tout match qui désigne le gymnase, joués compris. `StrongDeletionTest`, `DeletionTakesClubLocksTest` et `StrongDeletionAbuseTest` sont neufs et non bloquants.
- (e) **Renvoyé à la PR « Restes »** : L1:417 (`ConflictMailReceipt.coachId` et `CoachWishToken.coachId` partent toujours en cascade sans être annoncés) ; trois défauts visuels mineurs relevés au contrôle visuel — le bouton destructif désactivé est peu lisible, le niveau grisé d'une équipe engagée se distingue peu, les boutons de défilement recouvrent des actions.
- (f) **Limite écrite** : la docblock de `backend/src/Service/FixtureVenueLossMarker.php` dit encore que la suppression d'un gymnase ne dépointe pas ; le fichier est interdit à cette PR, à corriger dans la PR qui y touchera.

### PR 3 · « Les clés étrangères »
- Migration réversible : s'annule sur une ligne orpheline ou d'un autre club en nommant table et colonne ; index manquants ; `UNIQUE (id, club_id)` sur les quatre cibles ; clés sans effacement, non différables.
- Code : ordre d'insertion et de purge corrigé là où la base refuse ; le décor de la référence née de la bascule de saison ne renumérote plus par mise à jour de clé primaire (`backend/tests/EngineRequestSocleNetDecorTrait.php:53`).
- Tests : lignes 10 à 13. `/security-review` : **oui** (isolation).

**Livrée le 2026-11-30 (PR 3), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **Ligne 12 à trois cas par cible, plus la mise à jour** : aucune colonne à cible unique ne désigne une contrainte (`scope_target_id` a trois cibles ; `plan_constraint`, inerte, est exclue), donc `StructureReferenceTenantIsolationTest` éprouve l'équipe, le gymnase et le coach (l'objet d'un autre club, l'objet absent, la même ligne vers le club passe) et le re-pointage d'une ligne existante ; `constraint` reçoit tout de même `UNIQUE (id, club_id)` (la cible est prête), gardée par `ForeignKeyMatchesDeclarationTest`. La migration qui s'annule est éprouvée dans `Lot4MigrationChainTest`, avec l'aller-retour.
- (b) **Cascade composée vers le coach** : `coach_wish_token.coach_id` et `conflict_mail_receipt.coach_id` partaient déjà avec leur coach ; leur clé simple est remplacée par une clé composée en `ON DELETE CASCADE`, les vingt-huit autres sont sans effacement (NO ACTION, non différable). `down` rend les clés simples. Le constat laissé ouvert « non annoncés dans la fenêtre de suppression » (L1:417) reste à la PR « Restes ».
- (c) **La sonde des routes d'écriture est bloquante** : `StructureReferenceWriteRouteTest` (une même 4xx pour l'objet inconnu et celui d'un autre club, jamais 500, rien d'écrit) rejoint le step `Blocking suite` et `blocking-tests.md`, avec les deux autres tests de la PR. Elle a révélé une route qui laissait remonter la violation : `POST /api/team_coaches` répond désormais 422 pour une équipe ou un coach inconnu ou d'un autre club (`TeamCoachStateProcessor`, `findOneBy` sous les filtres du club).
- (d) **Décors corrigés en créant les vrais parents** : les tests qui écrivaient un enfant sans parent créent l'équipe, le gymnase ou le coach (`CreatesReferencedStructureTrait`) ; les contextes Behat qui effaçaient un parent en SQL brut purgent d'abord ses enfants (`BaseContext::purgeRowsReferencing`). `ScheduleExportOccupanciesTest::testADormantOccupancyIsAbsent` est retiré : l'état (une occupation d'un gymnase absent) est désormais refusé par la base.
- (e) **Colonnes exclues** (écart E2) : `scope_target_id` de `constraint` et `match_constraint` (une colonne, trois cibles) ; `fixture.venue_id` (CUSTOM : la suppression du gymnase dépointe le match, qui garde sa ligne) et `team_match_habit.venue_id` (KEEP : la suppression d'un gymnase ne touche pas l'habitude) ; `copied_from_id` (KEEP : une copie survit à son origine) ; `plan_constraint`.

### PR 4 · « Le planning de saison a ses coches »
- Migration irréversible, dans cet ordre : s'annule si une équipe ou un gymnase a `is_active` faux ; une ligne `plan_venue` par gymnase au planning de saison, cochée, à identifiant calculé ; les copies des versions du planning de saison reçoivent la même ligne au même identifiant ; s'annule si le compte diffère ; les deux colonnes `is_active` supprimées.
- Code : `PlanVenue::socleLineId`, `PlanComposition` (`ensureLines`, `venuesOf`), `Venue` (froid : `canSplit` seul), les lecteurs de `isActive` du §2 lisent la ligne du plan visé, Récap et les trois guichets, reprise à la saison suivante.
- `buildForSocle` applique les sept filtres du §2, dans le même ordre ; réservation et séance verrouillée d'une équipe décochée : gardées, comme en période.
- Routes `plan_teams` et `plan_venues`, pour tout plan ; les deux routes de réglage de période restent jusqu'à la PR 8c.
- **Aucune propagation** : une coche écrite dans un plan n'écrit aucune autre ligne.
- Naissance d'une période (question 1) : coche, séances et plafond lus sur le planning de saison en vigueur.
- Tests : lignes 14 à 20. `/security-review` : **oui** (routes neuves, données lues par la génération).

**Livrée le 2026-11-30 (PR 4), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **Migration réversible** (`Version20261214120000`, et non irréversible comme ci-dessus) : les deux colonnes `is_active` restent jusqu'à la PR 10, sans plus aucun lecteur ni écrivain de comportement.
- (b) **Un gymnase naît de sa coche en vigueur, comme une équipe** : une période qui naît lit sur le planning de saison en vigueur la coche de chaque gymnase, en plus de la coche, des séances et du plafond de chaque équipe ; « Préparer la saison suivante » reprend les deux coches.
- (c) **Le filtre `isActive` de la mutualisation est retiré** : `SharedTrainingBlockStateProcessorTest::testAnInactiveTeamIsRejected` l'est avec lui.
- (d) **« Aucune équipe ne participe à ce planning » et « Aucun gymnase ne participe… » bloquent pour tout plan**, planning de saison compris (Récap et trois guichets, `GenerationBlockersGuard`) ; référence de demande 26 ; `Lot6CopiesConversionTest` est bloquant (`ci.yml` et `blocking-tests.md`).
- (e) **Limite** : un gymnase sans ligne de plan est lu coché par `PlanComposition::uncheckedOf` et `noneChecked`, ce qui contredit la doctrine « une ligne manque, on lève » du docblock de `PlanComposition` ; repris aux restes de classe A de l'annexe 2.
- (f) **Le filtre 4 de `buildForSocle`** (équipe décochée) n'a aucun effet visible seul : la défense est gardée.

### PR 5 · « Une déclaration par objet » (aucun comportement ne change)
- `shared/structure/teams.ts`, `venues.ts`, `coaches.ts` ; les neuf types et les trois ponts supprimés ; imports adaptés. Tests : ligne 21. `/security-review` : non.

**Livrée le 2026-11-30 (PR 5), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **Quatre fichiers, pas trois** : `shared/structure/api.ts` porte les appels `list*` et les écritures, que les trois autres fichiers et les doublures de test importent.
- (b) **Deux doublons de plus retirés** : `TeamCoach` et `CoachPlayerMembership`, déclarés eux aussi en plusieurs exemplaires.
- (c) **`email` du coach reste obligatoire** jusqu'à la PR 6 (la ligne 265 du §4 le donne facultatif ; il le devient avec l'éditeur).
- (d) **Un seul `staleTime`, 30 s** pour tous les écrans (avant : 30 s au Wizard, 5 min au Planning et aux Matchs). Rafraîchissements en plus : `teamsKey` après une écriture de match ; `["structure"]` dans `useLoadVersion` et `useTransferCoachWishes`.
- (e) **Garde** `frontend/src/test/structureSingleReadGuard.test.ts` ; registres de `TsFieldsMatchOpenApiSchemaTest` et `TsUnionsMatchPhpEnumsTest` pointés vers `shared/structure`.
- (f) **Un cas de `coachLinkInvalidation.test.tsx` retiré** comme doublon de `wizard/queries.test.tsx`.

### PR 6 · « L'écran Structure du club »
- Extraction unique : l'éditeur d'équipes (`TeamsStep.tsx:394` et suivantes), l'identité d'un gymnase (hors grille) et l'éditeur de coachs passent dans `features/structure/` ; la page `/structure` les monte ; les étapes du Wizard du planning de saison montent les mêmes.
- Téléphone en liste et en saisie ; entrée « Structure du club » dans le menu du compte (`frontend/src/app/AppLayout.tsx:188`).
- Contacts réservés au gestionnaire aux trois endroits du §2 (question 2).
- Tests : lignes 22 à 25. `/security-review` : **oui** (données personnelles : qui les lit).

**Livrée le 2026-11-30 (PR 6), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées (l'avenant A2 fait foi : contacts lus par le gestionnaire et le Membre, écrits par le gestionnaire seul, aucun export ; `/security-review` : non) :
- (a) **`/structure` entre dans `ONBOARDING_ALLOWED`** (`AuthGuard.tsx:19`) : sans cela un club qui n'a jamais généré était renvoyé au Wizard depuis l'entrée du menu ; cas ajouté à `AuthGuard.test.tsx`.
- (b) **`StructurePage.test.tsx` ajouté** : la garde statique ne voyait pas un échec de lecture affiché comme une liste vide.
- (c) **Correctif « un contact se vide »** : champ `email` ou `phone` présent à null ou vide = effacé, absent = inchangé (`CoachStateProcessor::writeIdentity`) ; avant, vider le champ à l'écran laissait le contact en base.
- (d) **« Trier » par glisser-déposer reste dans le Wizard** ; sur `/structure`, flèches ↑↓ seulement.
- (e) **Tri par colonne et en-têtes de colonnes absents sous 992 px** de largeur d'éditeur, pour tenir à 768 ; équipes sur deux rangées.
- (f) **`hardcodedTextGuard` gagne `TeamsEditor.tsx` et `VenueIdentityEditor.tsx`.**
- (g) **Re-référence visuelle « wizard coachs » REPORTÉE à la fin du lot** (rouge dû au bandeau du Wizard sur deux lignes, antérieur à la PR) : une seule régénération après les PR 8a et 8b, qui changent aussi le Wizard. **Geste obligatoire avant la PR finale** (voir Restes).
- (h) **P4-615 cite le téléphone d'un coach sans écran** : ligne de roadmap à relire par le fondateur, non retirée par cette PR.

### PR 7 · « Effacer une personne depuis l'écran »
- Route `POST /api/people/{personId}/erase` ; `PersonEraser` restaure les filtres de club en sortie et reçoit l'acteur ; `CoachResource.personId` ; bouton et dialogue (question 4).
- Tests : lignes 26 et 27. `/security-review` : **oui** (RGPD, isolation).

### PR 8a · « Un seul Wizard : équipes et gymnases »
- Chaque étape reçoit le plan ; les éditeurs de la PR 6 reçoivent les colonnes du plan (case, séances, plafond ; pour un gymnase : case, grille du plan) ; `PeriodTeams.tsx` et `PeriodVenues.tsx` supprimés ; dans une période, création et renommage renvoient à la structure (E3) ; la corbeille ne reste dans le Wizard que pendant le parcours guidé ; store : `planId` (migration du store persisté).
- Tests : lignes 28 à 30. `/security-review` : non (aucune route neuve).

### PR 8b · « Un seul Wizard : les règles et les passerelles de chaque planning »
- Serveur : `/api/constraints` et `/api/team_links` servent le plan demandé ; modifier ou supprimer une copie de période ne touche que cette période ; `/api/constraint_period_overrides` supprimée.
- Écran : `PeriodConstraints.tsx` et `PeriodAnchorGate.tsx` supprimés ; l'étape Contraintes liste les règles du plan, modifiables ; la fenêtre « Liens » lit et écrit les passerelles du plan.
- « Charger » une version d'une période ramène une règle ou une passerelle supprimée depuis (voir §12, retour au fondateur).
- Tests : lignes 31 à 35. `/security-review` : **oui** (routes par plan).

### PR 8c · « La fin du plan nul »
- `SoclePlan::fromApi`/`toApi` supprimés ; toute route porte l'identifiant réel du plan ; `team_period_overrides` et `venue_period_overrides` supprimées ; exceptions d'API retirées de `NoNullPlanBranchTest`.
- Tests : lignes 36 et 37. `/security-review` : **oui**.

### PR 9 · « Une période se retravaille » (si la question 3 reçoit A)
- `ReworkScheduleController` (tout plan validé), `ReopenScheduleController` supprimé, `LoadVersionController.php:95`, `PeriodPlanAutoValidator`, `useValidateReopen.ts`, `PlanningToolbar.tsx`.
- Tests : lignes 38 à 40. `/security-review` : non.

### PR 10 · « La page du planning rangée », et les documents (aucun comportement ne change)
- `PlanningPage` garde son export et ses six propriétés ; corps réparti par usage, aucun fichier au-dessus de 500 lignes. Documents du lot (§12).
- Tests : ligne 41. `/security-review` : non.

## 5. Contrats nouveaux

```php
// PR 2
// DeletionImpact : + bool $strong (au moins une ligne, un planning touché ou un match), + string $confirmToken (empreinte de l'alerte servie),
//   + int $playedFixtures (parmi les matchs du gymnase, ceux dont la date est passée au jour du club ; zéro hors gymnase)
// GET /api/{teams|venues|coaches}/{id}/deletion-impact
//   -> 200 {blocked: false, reason: null, lines, plans, placedFixtures, declaredFixtures, playedFixtures, strong: bool, confirmToken: string}
// DELETE /api/{teams|venues|coaches}/{id}?confirm=<confirmToken> -> 204
//   strong et jeton absent ou périmé -> 409 {code: 'impact_to_confirm', error: string, impact: {…}} ; rien n'est écrit
//   verrou de génération ou de placement tenu -> 409 {code: 'generation_in_progress', error: string} ; rien n'est écrit
App\Deletion\FixtureVenueLossStep   // CascadePlan::forVenue ; clé 'venue_fixture'

// PR 3
// UNIQUE (id, club_id) sur team, venue, coach, "constraint"
// pour chaque colonne #[RefersTo(X, OnDelete::DELETE|CLEAR)] à une seule cible, X ∈ {Team, Venue, Coach, Constraint} :
//   fk_<table>_<colonne>_club FOREIGN KEY (<colonne>, club_id) REFERENCES <x> (id, club_id)   -- NO ACTION, non différable
// table sans club_id : clé simple ; les deux cascades existantes vers coach restent
App\Tests\Integration\ForeignKeyMatchesDeclarationTest   // schéma ⇄ #[RefersTo], dans les deux sens

// PR 4
// plan_venue : une ligne par (plan, gymnase), planning de saison compris ; team.is_active et venue.is_active supprimées
PlanVenue::socleLineId(string $seasonPlanId, string $venueId): string   // md5 de « plan_venue|<plan>|<gymnase> », en forme d'identifiant ; le même en PHP et en SQL
PlanComposition::venuesOf(string $planId): array<string, PlanVenue>      // aussi pour le planning de saison ; lève si une ligne manque
// GET /api/plan_teams?schedulePlanId=<uuid>
//   -> 200 [{id, schedulePlanId, teamId, participates: bool, sessionsPerWeek: int, maxSessionsPerDay: int, source: ?string}] ; 400 sans plan
// PUT /api/plan_teams/{id} {participates?: bool, sessionsPerWeek?: int 1..7, maxSessionsPerDay?: int 1..4}
//   -> 200 la ligne ; 404 ligne inconnue ou d'un autre club (même réponse) ; 403 Membre ; 409 saison archivée ; 422 hors bornes
// GET /api/plan_venues?schedulePlanId=<uuid> -> 200 [{id, schedulePlanId, venueId, participates: bool, closureLifted: bool, dayOverrides: ?object}]
// PUT /api/plan_venues/{id} {participates?: bool, closureLifted?: bool, dayOverrides?: object|null}
//   -> mêmes codes ; closureLifted ou dayOverrides sur le planning de saison -> 422
// /api/teams, /api/venues : isActive absent de la réponse ; envoyé, il est ignoré
// tests/Fixtures/engine-requests/socle-26-equipe-et-gymnase-decoches.json

// PR 6
// GET /api/coaches : email et phone servis au gestionnaire seul
// GET /api/coach_wish_campaigns : coaches[].hasEmail: bool (tous) ; coaches[].email (gestionnaire seul)
// GET /api/mailbox, /api/mailbox/{id} : `to` servi au gestionnaire seul

// PR 7
// POST /api/people/{personId}/erase {confirm: 'effacer'}
//   -> 200 {removedCoachIds: list<string>} ; 404 fiche inconnue ou d'un autre club (même réponse) ; 403 Membre ;
//      409 {code: 'generation_in_progress'} ; 422 sans confirm
PersonEraser::erase(string $clubId, string $personId, ?string $actorId = null): array   // filtres de club restaurés en sortie
// CoachResource : + personId: string (lecture)

// PR 8b
// GET /api/constraints?schedulePlanId=<uuid>
//   -> planning de saison : ses règles permanentes ; plan de période : ses copies et les règles datées que son entrée lit
//   chaque règle porte en plus schedulePlanId: string, copiedFromId: ?string (lecture) ; sans schedulePlanId : comportement actuel
// PUT /api/constraints/{id} sur une copie de période : name, config, ruleType, scope, scopeTargetId, isActive -> 200
// DELETE /api/constraints/{id} sur une copie de période -> 204 ; seule cette copie part
// POST /api/constraints : inchangé (une règle saisie dans une période reste datée par calendarEntryId)
// GET /api/team_links?schedulePlanId=<uuid> -> les passerelles de ce plan
// POST /api/team_links {…, schedulePlanId?: uuid} ; DELETE /api/team_links/{id} : aussi pour une passerelle de période
// plan inconnu ou d'un autre club -> 404, même réponse ; Membre -> 403 ; saison archivée -> 409
// /api/constraint_period_overrides -> 404

// PR 8c
// toute route qui portait schedulePlanId : identifiant réel, planning de saison compris ; null ou absent -> 422 « Le planning visé est obligatoire. »
// /api/team_period_overrides, /api/venue_period_overrides -> 404
// POST /api/plan_venues/{id}/reset-grid, POST /api/plan_venues/{id}/clear-grid -> 200 ; sur le planning de saison -> 422

// PR 9
// POST /api/schedules/{id}/rework : tout plan validé -> 201 {id} ; POST /api/schedules/{id}/reopen -> 404
```
```ts
// PR 2
// DeleteConfirm : onConfirm: (confirmToken?: string) => void ; champ « supprimer » quand impact.strong
// DeletionImpact : + strong: boolean ; confirmToken: string ; playedFixtures: number
// useDeleteTeam(), useDeleteVenue(), useDeleteCoach() : mutate({ id: string, confirm?: string })

// PR 5 — frontend/src/shared/structure/
// teams.ts   : Team, TeamPayload, teamsKey = ["structure","teams"], useTeams(), useCreateTeam(), useUpdateTeam(), useDeleteTeam(), useReorderTeams()
// venues.ts  : Venue, VenuePayload, venuesKey, useVenues(), useCreateVenue(), useUpdateVenue(), useDeleteVenue()
// coaches.ts : Coach (phone?, email?), CoachPayload, coachesKey, useCoaches(), useCreateCoach(), useUpdateCoach(), useDeleteCoach(),
//              TeamCoach, teamCoachesKey, useTeamCoaches(), CoachPlayerMembership, coachPlayersKey, useCoachPlayers()

// PR 6 — frontend/src/features/structure/
// StructurePage (route "/structure", ?onglet=equipes|gymnases|personnes) ; texts.ts : STRUCTURE_TEXTS
// TeamsEditor({ planColumns?: (team: Team) => ReactNode, structure: "edit" | "read", canDelete: boolean })
// VenueIdentityEditor({ planColumns?: (venue: Venue) => ReactNode, structure: "edit" | "read", canDelete: boolean })
// PeopleEditor({ canDelete: boolean })
// CampaignCoach : hasEmail: boolean ; email?: string | null

// PR 8a
// useWizardStore : planId: string | null (null = le planning de saison de la saison de travail) ; openPlan(planId: string), openSeasonPlan()
// usePlanTeams(planId: string), useUpdatePlanTeam(planId: string) ; usePlanVenues(planId: string), useUpdatePlanVenue(planId: string)
// PR 8b
// useWizardConstraints(planId: string) ; useTeamLinks(planId: string) ; PeriodConstraintOverride et ses hooks : supprimés
// PeriodAnchor perd l'état "base"
```

## 6. Conversion et mesures

- **Irréversible** : PR 4. Réversible : PR 3. Les deux entrent dans `LOT_MIGRATIONS`. Aucune commande de conversion de plus.
- **Copies des versions** : la migration de la PR 4 ajoute la ligne de gymnase à chaque copie d'un planning de saison ; règle : une version sans différence avec l'état vivant avant n'en a pas après.
- **Preuve** : références de demande au moteur à l'octet ; chaîne de migration ; copie de production n° 2, `diff -r` vide.

| # | Mesure à demander à `link` (lecture seule, comptes) | Attendu |
|---|---|---|
| 1 | Équipes, gymnases avec `is_active` faux | 0, sinon retour |
| 2 | Par colonne déclarée vers équipe, gymnase, coach, contrainte : lignes à cible absente ou d'un autre club | 0 partout, sinon retour |
| 3 | Équipes engagées ; par gymnase, matchs à venir, matchs joués, dont validés par la ligue | à relever (PR 2) |
| 4 | Plans de période validés ; dont en cours | à relever (PR 9) |
| 5 | Versions en attente ou en cours, placements en cours | 0 |
| 6 | Membres non gestionnaires actifs par club | à relever (question 2) |

## 7. Tableau comportement → scénario (brief de `tank`)

| # | PR | Comportement | Preuve, rouge avant `neo` |
|---|---|---|---|
| 1 | 1 | Actuel : le Wizard d'une période règle équipes, gymnases et règles, et la génération en tient compte | `frontend/tests/e2e/wizard-plan.spec.ts`, un test, vert sur l'actuel |
| 2 | 1 | Actuel, en période : une équipe décochée garde la séance de sa réservation et sa séance verrouillée ; un gymnase décoché perd les siennes | `tests/Integration/Plans/SidelinedTeamPinsTest.php`, trois cas, vert sur l'actuel |
| 3 | 2 | Une équipe engagée se supprime, avec confirmation | `supprimer-emporte-ce-qui-en-depend.feature`, scénario neuf : « Étant donné « SM1 » engagée en championnat avec 3 matchs, dont 1 placé » / « Alors la suppression de « SM1 » annonce 3 matchs et 1 engagement en compétition » / « Quand je supprime « SM1 » sans confirmer » / « Alors c'est refusé et « SM1 » garde ses 3 matchs » / « Quand je supprime « SM1 » en confirmant » / « Alors « SM1 », ses matchs et son engagement n'existent plus ». `EngagedTeamGuardTest:107` réécrit (bloquant) |
| 4 | 2 | Le niveau d'une équipe engagée reste figé | `EngagedTeamGuardTest:383`, `:466`, `:499` : verts sans modification |
| 5 | 2 | Un gymnase qui accueille des matchs se supprime : tous redeviennent « à placer », aucun ne disparaît ; ses plannings affichent « à revoir » ; l'import FBI suivant ne lève aucun écart de salle pour eux | Même feature, scénario neuf : « Étant donné au « Gymnase Nord » un match <état> et 2 séances dans le planning de saison » / « Alors la suppression du « Gymnase Nord » annonce le planning de saison et <annonce> » / « Quand je supprime le « Gymnase Nord » en confirmant » / « Alors ce match est « à placer », sans gymnase, à sa date et son heure » / « Et son suivi dans FBI est <suivi> » / « Et le planning de saison affiche « à revoir » » / « Quand je réimporte le même fichier FBI » / « Alors aucun écart de salle n'est levé pour ce match ». `Exemples` : placé à venir, « 1 match à placer », sans suivi ; saisi dans FBI à venir, « à re-soumettre », « à saisir » ; joué et validé par la ligue, « dont 1 déjà joué », « à saisir ». `EngagedTeamGuardTest:597` réécrit |
| 6 | 2 | Un coach lié se supprime avec confirmation ; un objet dont rien ne dépend, par une confirmation simple ; le jeton périme (un match importé entre l'alerte et la confirmation : 409 avec la liste à jour) | `tests/Api/StrongDeletionTest.php`, cinq cas |
| 7 | 2 | Une suppression prend les deux verrous du club : refusée si une génération ou un placement en tient un ; pendant qu'elle les tient, une génération lancée est refusée ; ils sont rendus après un échec | `tests/Api/DeletionTakesClubLocksTest.php`, cinq cas |
| 8 | 2 | Abus : jeton d'un autre objet ; objet d'un autre club (404 identique) ; Membre 403 ; saison archivée 409 | `tests/Security/StrongDeletionAbuseTest.php`, quatre cas |
| 9 | 2 | L'annonce égale ce qui part, matchs compris ; à l'écran, la corbeille d'une équipe engagée est active, son niveau reste grisé, confirmer est impossible sans « supprimer » | `DeletionImpactParityTest` (bloquant) étendu ; `delete-confirm.test.tsx`, deux cas ; `TeamsStep.test.tsx`, un cas |
| 10 | 3 | Demande identique | Références à l'octet (bloquant) |
| 11 | 3 | Chaque colonne déclarée à une cible a sa clé, le club dans la clé, sans effacement ; une clé sans déclaration rougit | `tests/Integration/ForeignKeyMatchesDeclarationTest.php` ; **ajouté au step `Blocking suite` et à `blocking-tests.md`** |
| 12 | 3 | Abus : une ligne qui désigne l'équipe, le gymnase, le coach ou la contrainte d'un autre club est refusée par la base ; la migration s'annule sur une ligne orpheline | `tests/Security/StructureReferenceTenantIsolationTest.php`, quatre cas (équipe, gymnase, coach, re-pointage) ; **bloquant, même PR** ; chaîne, un cas faussé ; sonde des routes d'écriture `StructureReferenceWriteRouteTest`, bloquante aussi |
| 13 | 3 | Supprimer, remettre la saison à zéro, charger, préparer la saison suivante, effacer une personne, purger : inchangés | `supprimer-emporte-ce-qui-en-depend.feature`, `charger-une-version-ramene-son-etat.feature`, `preparer-la-saison-suivante-reprend-la-structure.feature`, `effacer-une-personne-efface-tout.feature`, `PurgeCompletenessTest`, `DeletionImpactParityTest` : verts sans modification |
| 14 | 4 | Demande identique tant que tout participe ; chaque gymnase a sa ligne cochée ; la conversion s'annule sur un `is_active` faux | Références à l'octet ; chaîne, comptes et un cas faussé |
| 15 | 4 | Après conversion, le planning de saison n'annonce aucune modification en attente | `tests/Integration/Migration/Lot6CopiesConversionTest.php`, trois cas (validé avant ; version de travail d'avant ; copie portant un gymnase supprimé depuis) ; **ajouté au step `Blocking suite` et à `blocking-tests.md`** |
| 16 | 4 | Décocher une équipe du planning de saison puis générer ; la recocher | `generation-du-planning-de-saison.feature`, scénario neuf : « Étant donné l'équipe « U17F » décochée du planning de saison » / « Quand je génère le planning de saison » / « Alors « U17F » a <séances> séance » / « Et chaque autre équipe a toutes ses séances » / « Et « U17F » garde son match de samedi » / « Quand je la recoche et régénère » / « Alors « U17F » a ses 2 séances ». `Exemples` : libre, 0 ; une réservation le mardi à 18:00, 1 ; gymnase décoché, aucune séance dans ce gymnase |
| 17 | 4 | **La bulle** : décocher puis valider dans le planning de saison ne change aucune case d'aucune période, et l'inverse | `chaque-planning-vit-dans-sa-bulle.feature`, scénario neuf : « Étant donné les vacances de février préparées, où « U17F » est cochée » / « Quand je décoche « U17F » du planning de saison et valide » / « Alors « U17F » reste cochée dans les vacances de février » / « Et les vacances de février subsistent, avec leur version » / « Quand je décoche « SM1 » dans les vacances de février » / « Alors « SM1 » reste cochée dans le planning de saison ». `Exemples` : équipe, gymnase |
| 18 | 4 | Chacun des sept filtres s'applique au planning de saison ; réservation et séance verrouillée d'une équipe décochée restent ; groupe et passerelle perdent l'équipe décochée ; les règles des autres sont honorées | Référence 26 (bloquant) ; `tests/CrossStack/SocleParticipationPayloadParityTest.php`, neuf cas ; `une-contrainte-saisie-est-honoree.feature`, une ligne d'`Exemples` |
| 19 | 4 | Naissance d'une période (question 1) : décochée et validée en saison, l'équipe y naît décochée et se coche ensuite librement ; décochée sans valider, elle naît cochée ; séances modifiées sans valider, elle naît aux séances en vigueur | `tests/Integration/Plans/PlanBirthReadsInForceTest.php`, quatre cas |
| 20 | 4 | Abus et gardes : ligne d'un autre club 404 ; Membre 403 ; saison archivée 409 ; bornes 422 ; réglage de fermeture sur le planning de saison 422 ; aucune équipe ou aucun gymnase coché : 422 `blocker` aux trois guichets ; « Charger » ramène les coches ; la saison suivante les reprend | `tests/Api/PlanLinesApiTest.php`, huit cas ; `tests/Api/SocleParticipationTest.php`, trois cas ; `charger-une-version-ramene-son-etat.feature` et `preparer-la-saison-suivante-reprend-la-structure.feature`, une étape chacune ; `MemberWriteSweepTest`, `SeasonReadonlyTest` verts |
| 21 | 5 | Rien ne change | Suites Vitest, e2e et `wizard-plan.spec.ts` vertes ; adaptation mécanique des imports seulement |
| 22 | 6 | Créer, renommer, supprimer une équipe ; saisir le téléphone d'un coach et le relire | `frontend/tests/e2e/structure-du-club.spec.ts`, un test |
| 23 | 6 | Un échec de lecture ne s'affiche jamais comme une liste vide | `readStateGuard.test.ts` (liste étendue) |
| 24 | 6 | Abus : aucune réponse lisible par un Membre ne sert l'e-mail ni le téléphone d'un coach ; le gestionnaire les lit toujours ; un Membre voit encore qui n'a pas d'adresse | `tests/Security/CoachContactAudienceTest.php`, cinq cas (`/api/coaches` ; `/api/coach_wish_campaigns` ; `/api/mailbox` et son détail ; la route des conflits lisible par un Membre ; `/api/users/{id}` d'un autre compte) |
| 25 | 6 | À l'écran d'un Membre : la puce « Pas d'email » suit `hasEmail`, le champ d'adresse n'est pas rendu | `SollicitationTab.test.tsx`, deux cas ; `member-read-only.spec.ts` étendu |
| 26 | 7 | Effacer une personne depuis l'écran fait ce que fait la commande | `effacer-une-personne-efface-tout.feature`, scénario neuf : « Quand j'efface « Camille » depuis la structure du club en confirmant » / « Alors son nom, son e-mail et son téléphone ont disparu de toutes les saisons » / « Et ses séances restent, sans coach » / « Et les plannings où elle entraînait affichent « à revoir » ». `PersonErasureLeavesNoTraceTest` vert |
| 27 | 7 | Abus : fiche d'un autre club 404 identique ; Membre 403 ; génération en cours 409 ; sans confirmation 422 ; après l'appel, une lecture dans le même processus ne voit aucun autre club | `tests/Security/PersonErasureRouteTest.php`, cinq cas ; **bloquant, même PR** |
| 28 | 8a | Le Wizard d'une période fait ce qu'il faisait ; dans celui du planning de saison, décocher une équipe puis générer la laisse sans séance | `wizard-plan.spec.ts` rejoué (sélecteurs adaptés mécaniquement) et un second test ; tests de `PeriodTeams.test.tsx` et `PeriodSteps.test.tsx` portés sur les étapes uniques |
| 29 | 8a | Nouveau club : corriger un nom dans la ligne, saisir l'e-mail d'un coach à sa création, supprimer une équipe créée en double sans quitter le Wizard ; une fois un planning généré, la corbeille n'y est plus | `journey.spec.ts` étendu, trois gestes ; `TeamsStep.test.tsx`, un cas |
| 30 | 8a | Dans une période, ni création ni renommage ; un échec de lecture des lignes du plan n'est jamais du vide | `TeamsStep.test.tsx`, deux cas |
| 31 | 8b | Modifier, éteindre ou supprimer une règle dans une période ne touche ni le planning de saison ni une autre période, et la génération de la période en tient compte | `chaque-planning-vit-dans-sa-bulle.feature`, scénario neuf : « Étant donné « SM1 pas avant 20:30 » dans le planning de saison en vigueur, et les vacances de février et de Pâques créées » / « Quand <geste> dans les vacances de février » / « Alors la génération des vacances de février <verdict> » / « Et le planning de saison et les vacances de Pâques gardent « SM1 pas avant 20:30 » ». `Exemples` : je passe la règle à 21:00, respecte 21:00 ; je supprime la règle, ne la connaît plus ; je l'éteins, l'ignore |
| 32 | 8b | Une passerelle supprimée en saison se voit dans une période née avant ; l'y supprimer la retire de cette période seule | `tests/Integration/Plans/PeriodLinksAreItsOwnTest.php`, trois cas ; `TeamLinkPayloadParityTest` (bloquant), un cas |
| 33 | 8b | « Charger » une version d'une période ramène la règle et la passerelle supprimées depuis, sauf si leur équipe, gymnase ou coach n'existe plus | `LoadVersionTest` (bloquant), deux cas |
| 34 | 8b | Abus : règle ou passerelle d'un plan d'un autre club 404 identique ; Membre 403 ; saison archivée 409 ; l'ancienne route 404 | `tests/Api/PlanRulesApiTest.php`, six cas ; `PlanRulesDoorTest` (bloquant) vert ; `MemberWriteSweepTest`, `AccessDeclarationSweepTest` adaptés |
| 35 | 8b | L'étape Contraintes d'une période liste ses règles avec les mêmes gestes que le planning de saison | `ConstraintsStep.test.tsx`, deux cas ; `PeriodConstraints.test.tsx` retiré avec son objet (filet : ligne 31) ; `FrontRederivationRegistryTest`, entrée retirée |
| 36 | 8c | Le planning de saison se lit et s'écrit avec l'identifiant de son plan ; nul refusé ; plan d'un autre club refusé comme un plan inconnu | `SoclePlanApiFrontierTest` réécrit ; `NoNullPlanBranchTest` (bloquant) sans exception d'API |
| 37 | 8c | Les routes retirées répondent 404 ; les actions de grille refusent le planning de saison | `PlanLinesApiTest`, quatre cas ; `openapi-snapshot.json` |
| 38 | 9 | Retravailler une période : sa version validée reste en vigueur pour les matchs pendant le travail ; valider la remplace | `plan-de-periode-en-overlay.feature`, scénario du « Rouvrir » réécrit : « Quand je retravaille le planning des vacances de Noël » / « Alors sa version validée reste en vigueur » / « Quand je régénère puis valide » / « Alors la nouvelle version est en vigueur et l'ancienne a disparu » |
| 39 | 9 | La validation automatique ne vise plus qu'une période commencée jamais validée | `un-planning-de-periode-commence-se-valide-seul.feature`, scénario réécrit |
| 40 | 9 | « Rouvrir » n'existe plus ; « Charger » est permis sur une période validée ; sa version en vigueur reste non modifiable | `ReopenScheduleTest` retiré avec son filet (ligne 38) ; `OverlayVersionsTest`, `ScheduleLifecycleGuardTest`, `LoadedVersionIsTheOnlyEditableTest` (bloquant), `PeriodPlanAutoValidationTest`, `StalePeriodPlanRegenerationTest`, `SeasonPlanInForceTest`, `ManagementRoleTest`, `FbiCorrectionApiTest` adaptés |
| 41 | 10 | Rien ne change | Suites existantes vertes sans modification |

**Preuve = captures (`switch`), sans test** : tous les libellés du §9 ; liste au §12, « Contrôle visuel ».

## 8. Carte des conséquences

| Comportement | Qui écrit | Qui lit | Garde avant | Garde après |
|---|---|---|---|---|
| Coche d'équipe du planning de saison | `PlanComposition.php:130` | `ScheduleConstraintBuilder.php:901`, `:925` ; Récap ; copie de version | Toujours cochée | Route `plan_teams` ; les sept filtres ; vaut à la validation |
| Coche de gymnase du planning de saison | — | `ScheduleConstraintBuilder.php:900` | `Venue.isActive`, sans effet | Ligne `plan_venue` à identifiant calculé |
| Coche dans une période | Routes de période | `PeriodConstraintSelector.php:106-109` | Propre à la période | **Inchangée : rien ne l'écrit depuis un autre planning** |
| Ligne de période qui naît | `PlanComposition.php:142-150`, `:356` | Demande de la période | Nature seule ; valeurs de travail du planning de saison | Nature et coche en vigueur ; valeurs en vigueur (question 1) |
| Réservation, séance verrouillée d'une équipe décochée | Étape Contraintes ; `/planning` | `ScheduleConstraintBuilder.php:907`, `:912` | — | Gardées, comme en période |
| `Team.isActive`, `Venue.isActive` | `TeamStateProcessor.php:108`, `:195` ; `VenueStateProcessor.php:133-134`, `:203-204` | Les lecteurs du §2 | Colonne | Supprimée ; ligne du plan visé |
| Copie d'une version du planning de saison | `PlanStates::capture` | Comparaison, « Charger », porte de l'en vigueur | Sans ligne de gymnase | Avec, au même identifiant partout |
| Suppression d'une équipe engagée | `TeamStateProcessor.php:65-77` | `DeletionImpactCounter.php:56-63` ; `TeamsStep.tsx:211` | Refus, corbeille grisée | Jeton ; matchs et engagement partent ; plannings touchés « à revoir » (déjà livré) |
| Suppression d'un gymnase | `VenueStateProcessor.php:88-102` | `DeletionImpactCounter.php:76-87` ; `delete-confirm.tsx:132-144` | Refus dès un match | Jeton ; tous ses matchs dépointés ; plannings touchés « à revoir » |
| Match « à placer » par perte de salle | `FixtureVenueLossMarker.php:44-63` | Module matchs, radar, export, import FBI | À la validation seule | À la validation et à la suppression ; même état |
| Verrous du club | Génération, placement, `PersonEraser.php:105`, `:113` | Les mêmes | La suppression n'en prend aucun | Elle prend les deux, les tient, les rend |
| Lignes orphelines | `CascadePlan` seule | Tout lecteur | Rien en base | La base refuse |
| Règles d'une période, à l'écran | `ConstraintPeriodOverrideStateProcessor.php:37-45` | `PeriodConstraints.tsx:174` | Coche seule | Contenu, coche, suppression ; `engineId()` inchangé pour la demande |
| Passerelles d'une période, à l'écran | — | `PeriodTeams.tsx:87` (celles de la saison) ; `ScheduleConstraintBuilder.php:1112` (celles de la période) | L'écran et la génération ne lisent pas la même liste | Les deux lisent celles de la période ; modifiables |
| « Charger » une période | `PlanStates::restore` | Périodes | Une copie disparue ne revient pas ; rien n'est supprimable à l'écran | Une copie supprimée à l'écran revient ; une copie dont la cible a disparu ne revient pas |
| E-mail et téléphone d'un coach | `CoachStateProcessor.php:144-158` | `CoachResource.php:58-61` ; `CoachWishCampaignPresenter.php:86` ; `MailboxController.php:76` | Servis à tout membre | Gestionnaire seul ; `hasEmail` à tous |
| E-mail d'un coach, envois | idem | Envoi des liens de collecte et des conflits, côté serveur | Lu côté serveur | Inchangé |
| Effacement d'une personne | `PersonEraser.php:103` | — | Commande | Route de gestionnaire, mêmes verrous, filtres restaurés ; marque « à revoir » déjà posée par la cascade |
| Clé en mémoire d'une équipe | `wizard/queries.ts:71` | `planning/queries.ts:224`, `matches/queries.ts:353` | Deux clés, un pont | Une clé |
| Plan visé par l'écran | `wizard/store.ts:73-74` | Les 39 fichiers | `null` = planning de saison | Identifiant réel |
| Version en vigueur d'une période | `ReopenScheduleController.php:97` | `EffectiveScheduleResolver.php:57-70`, `TrainingCalendarContext.php:74-83` | Dépointée pendant le travail | Reste pointée (question 3) |
| Demande au moteur, contrat | `EngineRequestComposer` | Moteur | — | Identique ; différences : un planning de saison où quelque chose est décoché ; une période née d'un planning de saison retravaillé non validé ; une règle de période modifiée |

## 9. Parcours de bout en bout

- **Nouveau club.** Wizard guidé (`WizardLayout.tsx:202`). Étape Équipes : ajout par le formulaire ; un nom mal tapé se corrige dans la ligne ; une équipe en double se supprime par sa corbeille. Étape Coachs : nom, e-mail, téléphone. Récap, génération. Une fois un planning généré, la corbeille quitte le Wizard ; un lien mène à la structure.
- **Sortir une équipe du planning de saison.** Wizard du planning de saison, étape Équipes, case décochée. Générer : aucune séance. Valider : l'annonce dit « 1 équipe… », aucune période ne change. Inverse : recocher, régénérer, valider. Variantes : **réservée**, elle garde la séance de sa réservation, à retirer à l'étape Contraintes, onglet « Réserver » ; **libre**, aucune séance ; **période**, la case existe déjà et reste indépendante : la décocher en saison ne la décoche pas en février, et l'inverse ; Membre, lecture.
- **Créer des vacances après avoir décoché une équipe (question 1).** U17F décochée et validée en janvier ; vacances de Pâques créées en mars : U17F y naît décochée ; on la coche à l'étape Équipes de Pâques si elle revient pour le stage.
- **Supprimer une équipe qui joue.** Structure, onglet Équipes, corbeille. Alerte : plannings touchés, matchs, champ « supprimer ». Inverse : aucun. Variantes : équipe dont rien ne dépend, confirmation simple ; génération en cours, refus ; un match arrive pendant que la fenêtre est ouverte, la liste se recharge.
- **Supprimer un gymnase qui accueille des matchs.** Onglet Gymnases, corbeille. L'alerte liste les plannings touchés, compte les matchs, dit combien sont déjà joués et combien sont à re-soumettre, et conseille de décocher. Après : chaque planning non terminé touché affiche « à revoir » ; les matchs sont « à placer ». Inverse : recréer le gymnase, replacer les matchs un par un. Variante conseillée : le décocher dans les plannings, aucun match ne bouge.
- **Modifier une règle dans une période.** Wizard des vacances de février, étape Contraintes : « SM1 pas avant 20:30 » passe à 21:00. Le planning de saison et Pâques gardent 20:30. Inverse : la remettre à 20:30, ou « Charger » la version d'avant. Variantes : l'éteindre ; la supprimer ; fermeture ; Membre, lecture.
- **Voir et retirer une passerelle dans une période.** Étape Équipes de février, icône « Liens » de SM2 : la passerelle SM1 ↔ SM2 copiée à la naissance s'y lit même si elle a été supprimée depuis en saison ; on la retire pour février seul.
- **Corriger un téléphone.** Onglet Personnes. Variante : Membre, aucune colonne de contact (question 2).
- **Effacer une personne.** Onglet Personnes, « Effacer ses données », champ « effacer ». Inverse : aucun.
- **Retravailler des vacances validées (question 3).** `/planning`, « Retravailler ». Inverse : « Charger » la version en vigueur.

**Textes qui changent, mot pour mot**

| Où | Texte |
|---|---|
| Menu du compte, titre de page | « Structure du club » |
| Onglets | « Équipes », « Gymnases », « Personnes » |
| Case, tout planning (remplace « {équipe} active cette période ») | « {équipe} participe à ce planning » ; « {gymnase} participe à ce planning » |
| Étape Équipes, planning de saison | « Cochez les équipes qui s'entraînent dans ce planning. Une équipe décochée reste dans le club, avec ses matchs ; vos autres plannings ne changent pas. » |
| Étapes 1 à 3 du planning de saison, hors parcours guidé | Lien « Supprimer : structure du club » |
| Étapes 1 à 3 d'une période | Lien « Créer, renommer, supprimer : structure du club » |
| Blocage, aucune équipe (remplace `useStepValidation.ts:244`) | « Aucune équipe ne participe à ce planning : cochez-en au moins une. » |
| Blocage, aucun gymnase (remplace `:245`) | « Aucun gymnase ne participe à ce planning : cochez-en au moins un. » |
| Annonce de validation, ligne neuve | « 1 gymnase ajouté au planning ou retiré » / « {n} gymnases ajoutés au planning ou retirés » |
| `teams.ts:73` | « Engagée en compétition — niveau verrouillé. » |
| `teams.ts:113` et suivantes | « Leur niveau de jeu est verrouillé ; le reste (nom, rang, créneaux, gymnase) se modifie librement. » |
| Suppression, équipe engagée | « Cette équipe joue en compétition. Son match part avec elle. » / « Cette équipe joue en compétition. Ses {n} matchs partent avec elle. » ; puis « La fédération les connaît toujours : au prochain import, sa division reviendra sans correspondance. » |
| Suppression, gymnase, à la suite de la phrase existante sur les matchs | « Dont 1 déjà joué. » / « Dont {n} déjà joués. » ; puis « Pour qu'il ne serve plus aux entraînements sans toucher aux matchs, décochez-le dans vos plannings au lieu de le supprimer. » |
| Fenêtre de suppression, champ | « Écrivez « supprimer » pour confirmer. » |
| Refus `impact_to_confirm` | « Ce que cette suppression emporte a changé : relisez la liste avant de confirmer. » |
| Refus `generation_in_progress`, suppression et effacement | « Une génération ou un placement de matchs est en cours : réessayez dans quelques minutes. » |
| Étape Contraintes d'une période, bandeau (remplace `PeriodConstraints.tsx:153`) | « 1 règle de ce planning est éteinte : rallumez-la si elle s'applique pendant cette période. » / « {n} règles de ce planning sont éteintes : rallumez celles qui s'appliquent pendant cette période. » |
| Suppression d'une règle dans une période | « Supprimer cette règle de ce planning ? Le planning de saison et vos autres plannings gardent la leur. » |
| Effacement | Titre « Effacer les données de {prénom nom} ? » ; corps « Son nom, son e-mail et son téléphone sont effacés de toutes les saisons du club. Ses règles et ses indisponibilités sont supprimées. Ses séances restent, sans coach. Cette action est définitive. » ; bouton « Effacer » ; succès « Les données de cette personne sont effacées. » |
| API, plan absent | « Le planning visé est obligatoire. » |
| Textes supprimés | « Cette équipe joue en compétition : ses matchs sont engagés auprès de la fédération. Elle ne peut plus être supprimée. » ; « Ce gymnase accueille des matchs : le supprimer les laisserait sans salle. Retirez-les d'abord, puis supprimez le gymnase. » ; « Le planning de saison ne se règle pas comme une période : modifiez l'équipe. » ; « Contraintes du planning de saison » et « Cochez celles à garder pendant cette période — le planning de saison n'est pas modifié. » ; avec la PR 9 : « Ce planning de période est validé. Rouvrez-le avant de charger une autre version. » et le bouton « Rouvrir » |

## 10. Questions au fondateur (celles que la bulle ne tranche pas)

| # | Question | Recommandation | Exemple |
|---|---|---|---|
| 1 | Une période qui naît part-elle des cases du planning de saison en vigueur, libre à vous de les changer ensuite ? | Oui : une période naît comme une copie du planning de saison, puis vit seule | U17F part au pôle en janvier : vous la décochez du planning de saison et validez. En mars vous créez les vacances de Pâques : sans cette règle U17F, équipe « importante », y est cochée d'office et reçoit 2 séances ; avec elle, U17F y naît décochée, et vous la cochez à l'étape Équipes de Pâques si elle revient pour le stage. Les vacances de février, créées avant, ne bougent pas dans les deux cas |
| 2 | Le téléphone et l'e-mail des coachs sont-ils réservés aux gestionnaires, partout où l'application les sert ? | Oui, aux trois endroits : liste des coachs, collecte de doléances, boîte aux lettres d'un club de démonstration | Léa, Membre du bureau, ouvre Structure du club, onglet Personnes : elle voit le nom de Paul, pas son 06. Dans Doléances, onglet Sollicitation, elle voit toujours qui a répondu et la puce « Pas d'email », plus l'adresse de Paul |
| 3 | Une période validée se retravaille-t-elle comme le planning de saison (sa version reste en vigueur pendant le travail), à la place de « Rouvrir » ? | Oui (A, PR 9). B : garder « Rouvrir », la PR 9 sort du lot | Vacances de Noël validées, une séance de plus pour les U15 : aujourd'hui « Rouvrir » fait lire « aucun entraînement » au radar des matchs pendant que vous travaillez ; avec A le radar garde le planning validé jusqu'à la nouvelle validation. À accepter avec A : un jour de gymnase rouvert pendant le travail vaut tout de suite pour les matchs |
| 4 | Une personne a-t-elle deux gestes, « Supprimer » (la saison en cours) et « Effacer ses données » (toutes les saisons, définitif) ? | Oui, les deux réservés au gestionnaire | Paul arrête d'entraîner en janvier : « Supprimer ». Camille, partie l'an dernier, demande l'effacement : « Effacer ses données », aujourd'hui une commande de support |
| 5 | Donnez-vous votre accord pour ouvrir ces lignes de roadmap, hors du lot ? | Oui | (a) choisir une personne déjà connue en créant un coach : vous supprimez Paul puis le recréez, il a deux fiches ; (b) dans une période, reprendre d'un geste les règles actuelles du planning de saison : aujourd'hui vous les ressaisissez ; (c) dire qu'une équipe décochée garde sa séance réservée au moment où on la décoche ; (d) la suppression de la table vide `plan_constraint` — voir annexe 2, point 5 : cinq lignes s'ouvrent, (a) et (c) non. |

**Détails tranchés par ce plan, contestables**
1. L'écran s'appelle « Structure du club », atteint par le menu du compte ; « Modifier les données du club » ouvre toujours le Wizard du planning de saison (`SeasonPlanBanner.tsx:79-89`).
2. Le mot « supprimer » n'est demandé que si la suppression emporte au moins une chose ; sinon, confirmation simple.
3. Tous les matchs d'un gymnase supprimé sont dépointés, joués compris : un match placé sans gymnase est un état refusé, et la validation le fait déjà ainsi. L'alerte donne les deux comptes et conseille de décocher.
4. Toute suppression d'équipe, de gymnase ou de coach prend les deux verrous du club, forte ou non.
5. Les clés refusent, elles n'effacent pas.
6. Dans le Wizard, la corbeille n'est offerte que pendant le parcours guidé d'un club qui n'a rien généré ; ensuite on supprime dans la structure.
7. Une règle saisie dans une période reste datée de son entrée de calendrier (E5).
8. Ce lot n'attend pas le lot 10 ; s'il reprend, ses PR passent entre deux PR de ce lot, jamais en même temps (`planning/queries.ts`, `PlanningPage.tsx`, `journey.spec.ts`, `member-read-only.spec.ts`, `PersonEraser` sont communs). La dernière PR exécutée des deux lots porte la procédure de `docs/ops/deploy.md`.

## 11. Limites écrites

1. Les écarts E1 à E6.
2. Une équipe décochée d'un planning garde la séance de sa réservation ; aucun texte ne le dit au moment de décocher (ligne de roadmap 5c).
3. Supprimer une équipe engagée laisse ses matchs dans FBI.
4. Supprimer un gymnase remet ses matchs joués « à placer » et, pour ceux que la ligue avait validés, « à saisir » ; rien ne les revalide seul.
5. Une période retravaillée : ses réglages lus en direct (jour de gymnase rouvert) valent avant validation (question 3, réponse A).
6. « Valider ces modifications » sans régénérer reste propre au planning de saison.
7. Une table sans colonne de club reçoit une clé simple.
8. Dans une période, on modifie, on éteint et on supprime une règle copiée ; on n'y ramène pas d'un geste une règle ajoutée depuis en saison.
9. Un club de démonstration : un Membre n'y voit plus le destinataire d'un mail intercepté.
10. La découpe de `PlanningPage` est fixée par ses bornes, pas fichier par fichier.
11. **Non vérifié** : par quel chemin une équipe décochée garde la séance de sa réservation dans la demande (la ligne 2 le fige avant d'y toucher) ; si `PUT /api/constraints/{id}` atteint déjà une copie de période ; le coût, dans `PlanStates::restore`, de ramener une copie supprimée (ligne 33) ; si le serveur refuse déjà une période sans équipe ni gymnase coché ; ce que `MutualizeSlotService` et l'import du parc veulent dire par « équipe active » ; si un match peut désigner un gymnase sans être placé ni saisi (`VenueStateProcessor.php:97` compte tout match, `DeletionImpactCounter.php:176` les seuls placés ou saisis) ; que `confirm-dialog.tsx` sait déjà demander une phrase ; l'ordre des purges et des graines sous des clés qui refusent ; les lecteurs en direct des réglages d'une période autres que `TrainingCalendarContext.php:74-83` ; le coût en secondes de chaque ligne.

## 12. Checklist de cadrage

- **Zones** : `backend/`, `frontend/`, `docs/`, `specs/`, `.github/workflows/ci.yml` (lignes 11, 12, 15, 27), `CLAUDE.md` (§7.1, §6 si une ligne le demande). `engine/`, `landing/`, `system-pages/` : aucun fichier.
- **Autorisés** : `backend/src/{Deletion,Plans,Structure,Entity,Repository,State,ApiResource,Dto,Controller,Service,Seed,OpenApi}`, `backend/migrations`, `backend/tests`, `backend/features` ; `frontend/src/{shared/structure,shared/api,shared/components/ui,features/structure,features/wizard,features/planning,features/matches,features/cockpit,features/coach-wishes,features/mailbox,app}`, `frontend/tests/e2e`.
- **Interdits** : `engine/**`, `engine/CONTRACT_VERSION`, les trois `*ContractSchemaTest`, les références existantes de demande au moteur, `tests/Fixtures/lot-4/`, `scripts/remote-deploy.sh`, `.github/workflows/deploy.yml`, `frontend/src/features/admin/**`, les pages publiques à jeton, `Entity/MatchConstraint.php`, `Plans/StructureMark.php`, `Plans/SeasonSlotPhoto.php`, `Service/FbiFixtureImporter.php`, `Service/FixtureVenueLossMarker.php` (appelé, non modifié), `Entity/PlanConstraint.php` et sa table.
- **Aucun refactoring hors périmètre** : confirmé. Non touchés : `Coach.isActive`, les libellés des six étapes, `ParcImportModal`, les écrans des matchs hors imports de types, la console d'administration, le modèle des règles datées, la marque « à revoir » et ses trois écrivains, la photo des créneaux de saison.
- **Axes §7.1 et NR** : *périmètre engagé* (3, 4, 5, 9) ; *chaîne de génération* (7, 10, 14, 18) ; *sens des contraintes* (16, 18, 31) ; *cycle des plans* (15, 17, 19, 33, 38 à 40) ; *isolation* (8, 11, 12, 20, 24, 27, 34, 36) ; *contrat avec le moteur* : non modifié ; *auth et adhésions* : la lecture d'un Membre se resserre (24). Quatre tests neufs bloquants, `ci.yml` et `blocking-tests.md` dans la même PR : lignes 11, 12, 15, 27. Non bloquants, et le plan le dit : `SidelinedTeamPinsTest`, `StrongDeletionTest`, `DeletionTakesClubLocksTest`, `StrongDeletionAbuseTest`, `SocleParticipationPayloadParityTest`, `SocleParticipationTest`, `PlanBirthReadsInForceTest`, `PlanLinesApiTest`, `CoachContactAudienceTest`, `PeriodLinksAreItsOwnTest`, `PlanRulesApiTest`.
- **Tests d'abus** : pas de section « Signaux » (pas de cadrage `oracle`) ; chemins nommés : lignes 7, 8, 12, 20, 24, 27, 34, 36.
- **`/security-review`** : PR 2 (courte), 3, 4, 6, 7, 8b, 8c. Non : PR 1, 5, 8a, 9, 10.
- **Behat touchés** : `supprimer-emporte-ce-qui-en-depend.feature`, `generation-du-planning-de-saison.feature`, `chaque-planning-vit-dans-sa-bulle.feature`, `une-contrainte-saisie-est-honoree.feature`, `charger-une-version-ramene-son-etat.feature`, `preparer-la-saison-suivante-reprend-la-structure.feature`, `effacer-une-personne-efface-tout.feature`, `plan-de-periode-en-overlay.feature`, `un-planning-de-periode-commence-se-valide-seul.feature` ; rejoués : `un-membre-lit-le-gestionnaire-ecrit.feature`, `voeux-des-coachs.feature`, `un-club-ne-voit-jamais-un-autre-club.feature` ; contextes qui appellent `/reopen` : `LockContext`, `TenantIsolationContext`, `ClosurePinsSmallClubContext`, `PeriodAutoValidationContext` ; tout contexte qui écrit un enfant avant son parent en SQL brut, à relever par `tank` (PR 3).
- **Playwright touchés** : `journey.spec.ts`, `member-read-only.spec.ts`, `mutualize.spec.ts`, `closure-extend.spec.ts`, `redate-closure.spec.ts`, `listbox.spec.ts`, `tables-sticky.spec.ts`, `modal-reachability.spec.ts`, `a11y-contrast.spec.ts`, `veil-double-click.spec.ts`, `support.ts` ; `visual-reference.spec.ts` : re-référence de « wizard coachs » (PR 6) et « wizard contraintes » (PR 8b) ; deux specs neuves (`wizard-plan.spec.ts`, `structure-du-club.spec.ts`).
- **Feature qui prouve la zone** : `generation-du-planning-de-saison.feature`, `supprimer-emporte-ce-qui-en-depend.feature`, `chaque-planning-vit-dans-sa-bulle.feature`.
- **Plafonds**, estimations non mesurées, pour le lot entier : backend +70 s ; Behat +60 s (lignes 5, 16, 17, 31 appellent le moteur, la ligne 5 rejoue un import), les plans précédents notant le plafond déjà dépassé en local ; e2e +55 s ; front +6 s. Si Behat déborde : la ligne 16 garde deux exemples, la ligne 31 deux, la ligne 5 garde « joué et validé », la ligne 17 garde l'exemple « équipe ». Si e2e déborde : le second test de la ligne 28 rejoint le premier ; la ligne 22 perd le renommage. Au-delà, ligne datée du fondateur dans la PR.
- **Contrôle visuel (`switch`)** : PR 2, la fenêtre de suppression (équipe engagée ; gymnase avec plannings, matchs à venir et joués, avec le conseil ; coach lié ; objet sans rien ; champ vide et rempli) et la liste des équipes avec une équipe engagée. PR 6, « Structure du club » : trois onglets, vide, rempli, Membre ; l'étape Coachs du Wizard ; l'onglet Sollicitation en gestionnaire et en Membre ; la boîte aux lettres en Membre. PR 7, le dialogue d'effacement. PR 8a, le Wizard : Équipes et Gymnases, en planning de saison (un objet décoché) et en vacances ; parcours guidé avec corbeille. PR 8b, Contraintes d'une période (règle modifiée, règle éteinte, bandeau au singulier et au pluriel) ; fenêtre « Liens » d'une période. PR 9, `/planning` sur une période validée. PR 10, `/planning` et l'étape Génération, avant et après, à l'identique.
- **Documentation** : au fil des PR : `frontend/docs/frontend-wizard.md`, `frontend-data.md`, `frontend-features.md`, `frontend-components.md`, `frontend-api-contract.md`, `frontend/AGENTS.md`, `.claude/rules/frontend.md` §3, `backend/AGENTS.md`, `backend/docs/backend-controllers.md`, `backend-inventory.md`, `TENANT.md`, `docs/security/rls.md`, `docs/security/rgpd.md` (PR 6, 7), `docs/glossary.md`, `openapi-snapshot.json`, `blocking-tests.md`, `test-coverage-map.md`, `etat-des-lieux.md`. PR 2 : `CLAUDE.md` §7.1. PR 4 et 8b : ADR-0008, « État de la réalisation » (participation du planning de saison, naissance, règles modifiables en période). PR 8c : renvois « lot 6 » des plans des lots 3, 4, 5, 7, 9 et de la bulle, fermés. PR 9 : ADR-0007, ADR-0002, `planning-lifecycle-validated.md`, `types-de-planning.md`. PR 10 : fiche du lot 6 et §6 du découpage ; un ADR « cocher dans un planning, supprimer dans la structure » au prochain numéro libre, `adr-index.md`.
- **Retour au fondateur si** : une mesure 1 ou 2 hors attendu ; une référence existante qui devrait changer ; `diff -r` non vide ; un plafond ; un lecteur de `isActive` qui ne peut pas lire une ligne de plan ; une quatrième réponse lisible par un Membre qui sert un contact ; « Charger » qui ne peut pas ramener une copie supprimée sans réécrire la restauration (la ligne 33 deviendrait une limite) ; une purge que la base refuse sans changement de comportement ; un lecteur en direct qui rend la réponse A de la question 3 fausse pour les matchs.

## 13. Exécution

**Pas d'exécution avant** : la passe de `smith`, les réponses aux questions 1 à 5, les mesures de `link`.

| Ordre | PR | Ce qu'elle livre | Ce qui la rend rouge |
|---|---|---|---|
| 1 | PR 1 · Le filet | Deux tests de l'actuel, mesures | Un des deux rouge sur le code d'avant |
| 2 | PR 2 · Suppression forte | Jeton, mot, matchs dépointés, verrous | Une suppression sans jeton ; un match disparu ; un match laissé placé sans gymnase ; un niveau d'équipe engagée changé ; un verrou non rendu |
| 3 | PR 3 · Les clés | Une trentaine de clés qui refusent | Une référence qui bouge ; une colonne sans clé ; une clé qui efface |
| 4 | PR 4 · Les coches du planning de saison | Ligne de gymnase, sept filtres, deux routes | Une référence existante qui bouge ; **une case d'un autre planning modifiée par une coche** ; une modification annoncée après conversion |
| 5 | PR 5 · Une déclaration | Trois fichiers partagés | Un test existant modifié autrement que mécaniquement |
| 6 | PR 6 · Structure du club | La page, trois éditeurs extraits, contacts réservés | Un contact servi à un Membre ; un éditeur en double |
| 7 | PR 7 · Effacer | La route et le bouton | Une lecture qui voit un autre club après l'appel |
| 8 | PR 8a · Wizard : équipes et gymnases | Deux fichiers d'écran en moins | Le spec du filet |
| 9 | PR 8b · Wizard : règles et passerelles | Une route et deux fichiers d'écran en moins | Une règle de saison ou d'une autre période modifiée par un geste de période ; une lecture hors de la porte des règles |
| 10 | PR 8c · Fin du plan nul | Deux routes en moins, identifiant réel partout | Une exception de plus dans `NoNullPlanBranchTest` |
| 11 | PR 9 · Période retravaillée | « Retravailler » pour tout plan | Une période sans version en vigueur pendant le travail |
| 12 | PR 10 · Planning rangé, documents | Fichiers plus courts, ADR | Un test existant modifié autrement que mécaniquement |

**Fichiers d'étape, sans extraction refaite** : `TeamsStep.tsx`, `VenuesStep.tsx`, `CoachesStep.tsx` sont touchés par la PR 2 (corbeille, appel de suppression), la PR 5 (imports), la PR 6 (l'éditeur sort vers `features/structure/`, l'étape le monte), la PR 8a (l'étape lui passe les colonnes du plan). `ConstraintsStep.tsx` : PR 8b seule, puis 8c.

**Recommandation : GO pour la passe de `smith`, puis pour la validation du fondateur ; pas pour l'exécution avant les réponses.** La question 1 décide de la ligne 19, la 2 des lignes 24 et 25, la 3 de la PR 9 entière, la 4 de la PR 7.

**Laissé hors périmètre, volontairement** : toute propagation d'un planning à un autre ; l'ajout d'une équipe depuis le Wizard d'une période ; le choix d'une personne connue ; un geste « reprendre les règles de la saison » dans une période ; `Coach.isActive` ; le retrait des séances de `TeamResource` ; l'export de la liste des contacts ; les clés sur colonnes à plusieurs cibles ; le retrait des matchs dans FBI ; la revalidation d'un match joué dont le gymnase a été supprimé ; la suppression de la table `plan_constraint` ; dire ce qui a changé dans le message « à revoir ».

## Ce que la v3 disait et qui tombe avec la bulle

| La v3 disait | Sort |
|---|---|
| « Ce qui est retiré du planning de saison et validé l'est aussi des périodes en cours » (besoin 3, PR 3b, `propagateSocleChanges` pour les coches) | **Tombe.** Chaque planning a sa case ; la ligne 17 prouve le contraire de l'ancienne ligne 15 |
| Recocher dans une période ce que le planning de saison a décoché : refus 422 et ses deux textes | **Tombe.** Aucune case n'en commande une autre |
| Question 4, « le planning de saison commande », et son exemple « recocher supprime de nouveau les vacances à venir » | **Tombe.** Valider ne supprime plus rien (livré, bulle PR 1) |
| « Une période pas commencée est supprimée par la validation » (carte des conséquences, parcours) | **Tombe**, livré à l'inverse |
| L'annonce « Ce changement attend la validation… les plannings de période gardent l'ancien réglage » et le test de l'annonce sur la page de structure | **Tombe.** Les périodes ne suivent plus le planning de saison ; l'état « en attente » existe déjà dans le Wizard |
| La coche qui éteint une règle du planning de saison par une ligne dédiée (E6, renvoi du lot 9) | **Tombe.** La PR 5 du lot 9 est remplacée par la bulle ; la case est celle de la règle |
| L'alerte chiffrée par planning, la marque sur les plannings touchés | **Déjà livrées** (bulle PR 2) ; ce plan n'y ajoute que les matchs, le mot et le jeton |
| Limites 11 et 12 (aller-retour décocher puis recocher ; portée différente des coches et des règles) | **Sans objet** |
| Question 9, les matchs joués d'un gymnase supprimé | **Plus une question** : ADR-0008, décision 4, « les matchs d'un gymnase supprimé sont dépointés » ; détail 3 |
| Question 3, l'ajout d'une équipe depuis le Wizard d'une période | **Plus une question** : ADR-0008, décision 2 ; écart E3 |
| Questions 1, 2, 7, 8 (nom de l'écran, corbeille du Wizard, ordre avec le lot 10, personne déjà connue) | Détails 1, 6, 8 et ligne de roadmap 5a |
| « Les PR 2 à 6 du lot 9 ne sont pas construites » | **Faux aujourd'hui** : livrées, la PR 5 remplacée |

## Changements depuis la version précédente

| Correction reçue | Section modifiée |
|---|---|
| Règle de la bulle : aucune propagation, aucun refus de recocher, aucune suppression à la validation | §1 (besoin 3), §3 (ligne « Le socle commande » retirée), §4 (PR 3b fondue dans la PR 4, sans propagation), §5, §7 (ligne 17 neuve, anciennes lignes 15 et 19 retirées), §8, §9, §10 |
| Retirer ce qui est livré (alerte par planning, marque, copies de règles) | §2 (bloc « Déjà livré »), §4 PR 2 réduite aux matchs, au mot, au jeton et aux verrous |
| Relire le code | §2 réécrit sur la tête `a4cd088bd` ; lignes de `PlanComposition`, `ScheduleConstraintBuilder`, `PeriodConstraintSelector`, des processeurs et des écrans recitées |
| Garder le Wizard unique, y compris ce que la bulle lui renvoie | §4 PR 8b neuve (règles et passerelles d'une période visibles et modifiables), contrats §5, lignes 31 à 35 |
| Questions : seulement celles que la bulle ne tranche pas | §10 : dix questions ramenées à quatre et une demande de GO groupée ; question 1 neuve (cases à la naissance d'une période) |
| Section « ce qui tombe » | Ajoutée |
| PR raisonnables | §4 : douze PR ; les verrous passent de la PR des clés à la PR 2 ; la PR 7 de la v3 scindée en 8a, 8b, 8c |
| Résumé pour le fondateur | Ajouté |

**Décisions de la v3 retirées, avec leur raison** : la propagation des coches aux périodes en cours et son refus 422 (ADR-0008, décision 2) ; la suppression des périodes à venir comme effet d'une coche (ADR-0008, décision 3) ; l'annonce « attend la validation » sur la page de structure (les périodes ne suivent plus) ; l'ADR-0007 point 10 à étendre aux coches (remplacé par l'ADR-0008) ; `usePendingValidationNotice` (sans lecteur). **Aucune correction non appliquée.**

## Résumé pour le fondateur

1. **Un écran « Structure du club ».** Vos équipes, vos gymnases, vos coachs avec leur téléphone, au même endroit. Exemple : vous y corrigez le 06 de Paul sans ouvrir le Wizard.
2. **Un seul Wizard pour tous vos plannings.** Les vacances de février s'ouvrent sur les mêmes écrans que le planning de saison. Exemple : dans février, vous passez « SM1 pas avant 20:30 » à 21:00 ; le planning de saison et Pâques gardent 20:30.
3. **Une case « participe » dans chaque planning, et chacune vit seule.** Exemple : U17F part au pôle, vous la décochez du planning de saison ; elle n'a plus de séance, garde ses matchs, et reste cochée dans février si elle l'était.
4. **Supprimer devient possible partout, mais ça pèse.** Exemple : vous supprimez le Gymnase Nord ; la fenêtre annonce « Planning de la saison : 6 séances », « Vacances de février : 2 séances », 15 matchs dont 12 déjà joués, et vous demande d'écrire « supprimer ». Les 15 matchs redeviennent « à placer », aucun ne disparaît. Si vous voulez seulement ne plus vous y entraîner, décochez-le : rien ne bouge côté matchs.
5. **Une équipe qui joue en compétition se supprime aussi**, avec la même alerte. Exemple : SM1 fait forfait général ; ses 3 matchs partent avec elle. Son niveau, lui, reste verrouillé tant qu'elle existe.
6. **Les passerelles d'une période se voient enfin.** Exemple : la passerelle SM1 ↔ SM2, supprimée en saison en janvier, s'applique encore en février : vous la voyez dans février et vous l'y retirez si vous voulez.
7. **Effacer les données d'une personne depuis l'écran.** Exemple : Camille, partie l'an dernier, demande l'effacement ; vous le faites vous-même, en écrivant « effacer ».
8. **Sous le capot, sans effet pour vous** : la base refuse désormais une donnée qui pointerait vers une équipe disparue ; l'écran n'a plus qu'une définition d'une équipe, d'un gymnase, d'un coach ; la page du planning est rangée.
9. **Quatre décisions vous attendent**, plus un accord pour quatre reports :
   - une période créée après coup part-elle des cases du planning de saison ? (U17F décochée en janvier : décochée ou cochée dans Pâques, créé en mars ?) ;
   - le téléphone et l'e-mail des coachs sont-ils réservés aux gestionnaires ? (Léa, Membre, voit le nom de Paul, pas son 06) ;
   - une période validée se retravaille-t-elle sans perdre son planning en vigueur ? (aujourd'hui « Rouvrir » fait croire au radar qu'il n'y a aucun entraînement à Noël pendant que vous travaillez) ;
   - une personne a-t-elle deux gestes, « Supprimer » pour la saison et « Effacer ses données » pour toujours ?

---

## Annexe · Contre-revue de `smith` sur la v4 (2026-11-29) et arbitrages de l'orchestrateur

Il n'y a pas de v5 : chaque point devient une décision tranchée, une limite écrite ou une ligne du brief de `tank`. **Cette annexe fait foi sur le corps du plan en cas de conflit.**

1. **PR 8b, « Charger » une période (limite écrite, ce qui remplace la ligne 33).** Dans une période, supprimer une copie de règle ou de passerelle est définitif pour ce planning : « Charger » ne la ramène pas, comme la PR 3b de la bulle l'a livré (`PlanStates.php:56-62`). La fenêtre de suppression d'une copie ajoute « Pour la retrouver plus tard, éteignez-la au lieu de la supprimer. » La ligne 33 sort du tableau. La PR 8b ne touche pas `PlanStates`, et le retour au fondateur de `:433` sur ce point est retiré.
2. **La question 1 devient un détail tranché.** Une période naît de la nature de l'équipe ET de sa coche dans le planning de saison **en vigueur**. Séances et plafond sont aussi ceux en vigueur. C'est la décision 1 de l'ADR-0008 et l'ADR-0004. Lire la ligne de travail (`PlanComposition.php:110-112`, `:149`) est un écart à corriger. Ligne 19 : un cinquième cas, « la transcription de Pâques ne donne aucune séance à une équipe décochée en vigueur ».
3. **PR 8b, règles datées (limite écrite et ligne de brief).** Une règle datée (fermeture, doléance transférée) se modifie comme aujourd'hui et vaut pour son entrée et ses entrées enfants. Elle est servie avec `dated: true`. Ligne 31, un exemple de plus : on modifie une fermeture d'une entrée mère depuis l'enfant, et l'effet sur la mère est écrit dans le scénario.
4. **PR 4, photos de versions (ligne de brief).** La conversion retire aussi la clé `isActive` des lignes `Venue` et `Team` de chaque photo. `Lot6CopiesConversionTest` gagne deux cas : « Charger une version d'avant la conversion ne lève pas » et « la comparaison avec une version d'avant est vide ».
5. **PR 4, lecteurs de `is_active` (ligne de brief).** La mesure 1 attend 0. Les lecteurs sans plan retirent donc le filtre, et le comportement reste celui d'aujourd'hui : `ParcImportAnalyzer.php:1148`, `VenueAliasResolver.php:156`, `MutualizeSlotService.php:131`, `:389`. `AdminMonitoringService.php:128-129` et `:287-290` comptent tout. Ligne 14 : `AdminMonitoringClubsPlanTest` vert.
6. **Découpage de la PR 4 (limite écrite).** La PR 4 garde les colonnes `is_active`, qui ne sont plus ni lues ni écrites, et reste réversible. Leur suppression, seule étape irréversible, passe dans la PR 10, après toutes les mesures. À l'ouverture, la PR 4 se scinde si elle dépasse une séance de relecture : 4a pour les lignes, les routes et les filtres, 4b pour la naissance.
7. **Bulle, marque « à revoir » (ligne de brief).** Ligne 17, ajouter : « Et les vacances de février n'affichent pas « à revoir » », dans les deux sens (décocher puis valider ; recocher puis valider).
8. **PR 2, matchs et FBI (lignes de brief, retour au fondateur).**
   - Ligne 3 : un cas « réimport après suppression de SM1 », qui observe ce que dit l'import. Sans preuve, le texte `:373` est retiré.
   - Ligne 9 : un exemple « match importé non placé qui désigne le gymnase ». Les deux comptes, le refus et l'alerte, sont alignés sur « tout match qui désigne le gymnase ».
   - Retour au fondateur si un écart exige de toucher `FbiFixtureImporter`.

---

# Avenant du 2026-11-29 au plan du lot 6 (ce n'est pas une v5)

Trois constats vérifiés dans le code, qui ont précédé les décisions de l'avenant :

1. **Un export des contacts existe déjà** : l'export de portabilité du club (`GET /api/club/export`, gestionnaire seul) copie toute table du club par `SELECT *`, donc e-mail et téléphone des coachs (`backend/src/Service/RgpdExportService.php:120-136`, `backend/src/Controller/RgpdExportController.php:67`). La décision « aucun export, ni existant ni ajouté » ne dit pas s'il est visé : question 1 de l'A11 (tranchée, annexe 2, réponse 1).
2. **Supprimer `plan_constraint` dans le lot impose une mise en production en deux passes de migration** : la conversion `app:plans:convert-period-rules` lit cette table après les migrations (`backend/src/Command/ConvertPeriodRulesCommand.php:172`, `:216`, `:258` ; `specs/evolution/lot-conception-decoupage.md:384-388`). La suppression sort du lot (annexe 2, réponse 3).
3. **Aucun code ne pose le statut « archivée »** (`backend/src/Enum/SeasonStatus.php:22-25`) : une saison est « quittée » par le calendrier (`backend/src/Service/SeasonResolver.php:44-51`). Le seul point d'accroche automatique est la tâche de nuit `app:seasons:purge` (`backend/src/AdminJob/AdminJobCatalog.php:65`).


## Avenant · Décisions du fondateur du 2026-11-29

**Statut.** Cet avenant fait foi sur le corps du plan et sur l'annexe de `smith` en cas de conflit. Correspondance : « Q1, Q2, Q3 » du fondateur = questions 2, 3, 4 du §10 ; la question 1 du §10 est déjà un détail tranché (annexe, point 2) ; la question 5 est soldée par la décision 7. Les mesures de `link` sont faites (décision 8) : la condition « pas d'exécution avant les mesures » du §13 est levée ; les 129 couples (période, règle) sans coche reçoivent le défaut de nature à la migration `Version20261130120000`, sans décision. Annexe 2 fait foi sur lui.

**Contre-revue.** L'avenant touche la demande au moteur (PR 8d), le Wizard, l'isolation et le RGPD : `smith` passe sur l'avenant seul avant la validation du fondateur. Ses relevés deviennent limite écrite ou question, pas une version.

### A1. Constats vérifiés dans le code

- **Le modèle visé est celui de `main`.** Sur `main`, « Préparer la saison suivante » recopie nom, e-mail, téléphone, genre, adresse, position et temps de trajet (`git show main:backend/src/Service/SeasonTransitionService.php`, `:187-189`, `:273-283`, `:475-492`) ; sur le lot, elle réutilise la fiche et le lieu (`backend/src/Service/SeasonTransitionService.php:332`, `:424`).
- **Trois migrations du lot 3 ont créé `person`, `place`, `place_travel_time`**, sans fusion, une fiche par coach : `backend/migrations/Version20261122140000.php:44-58`, `Version20261125120000.php`, `Version20261126120000.php`. Toutes trois irréversibles.
- **L'API ne montre ni fiche ni lieu** : `CoachResource` et `VenueResource` servent les mêmes champs qu'avant le lot 3 (`backend/src/ApiResource/CoachResource.php:52-61`, `VenueResource.php:58-65`) ; aucun fichier d'écran ne lit un identifiant de fiche ou de lieu (le `personId` des conflits est l'identifiant du coach, `backend/src/Service/PlacedSessionPersonConflictDetector.php:167`).
- **« Charger » ne recrée jamais un coach ni un gymnase** : `Coach` n'a aucun champ dans la copie d'une version (`backend/src/Entity/Coach.php:21`, `backend/src/Structure/FamilyCatalog.php:204`), un gymnase n'y est que mis à jour (`backend/src/Plans/PlanStates.php:56`) ; un lien vers un coach disparu est ôté (`PlanStates.php:186-240`).
- **Les demandes figées ne portent ni contact ni adresse** : coach = prénom et nom (`backend/src/Service/ScheduleConstraintBuilder.php:1628-1637`), gymnase = nom (`:1485-1495`).
- **Les exports de planning et de matchs ne portent aucun contact** : nom seul (`backend/src/Export/ScheduleExportDataProvider.php:97-104`) ; l'export des matchs porte l'adresse du gymnase à domicile (`backend/src/Export/MatchesExportDataProvider.php:215`).
- **Un Membre lit déjà e-mail et téléphone** (`CoachResource.php:36`, `:58-61`).
- **La tâche de nuit garde la saison en cours, la précédente et les futures, après 30 jours de grâce** (`backend/src/Command/PurgeSeasonsCommand.php:126`, `:135`) ; hors requête, l'horloge est la vraie, même pour un club de démonstration (`backend/src/Clock/ClubClock.php:32-34`).
- **Tout ce qui concerne une équipe dans un plan est rangé par plan** : réservation (`backend/src/Entity/Reservation.php:31`), passerelle (`TeamLink.php:34`), groupe (`SharedTrainingBlock.php:40`), règle (colonne `schedule_plan_id`, `backend/src/Deletion/TouchedPlans.php:118`). Le calcul par planning existe déjà (`TouchedPlans.php:104-128`) ; le compteur de suppression, lui, compte par saison (`backend/src/Deletion/CascadePlan.php:44-52`).
- **Une équipe décochée sort déjà de la demande avec ses règles, ses passerelles et sa place dans un groupe** (`ScheduleConstraintBuilder.php:1061-1064`, `:1144-1151`, `:1353-1361`, `:1313-1322`) ; rien ne refuse de lui réserver un créneau (aucune lecture de la coche dans `backend/src/State/Processor/ReservationStateProcessor.php`).
- **Les copies de règles d'une période ont un identifiant calculé** et se remplacent déjà en bloc pour une copie sœur (`backend/src/Plans/PlanBirth.php:245-270`, `:272-285`, `:304-318`).
- **`plan_constraint`** : huit fichiers de `src` la lisent encore (`Entity/PlanConstraint.php`, `Plans/PlanComposition.php:225`, `Plans/PlanBirth.php:141`, `Plans/InForceCoherence.php:134`, `Deletion/TouchedPlans.php:120-125`, `Deletion/ScopedConstraintStep.php:85`, `Deletion/VenueConfigConstraintStep.php:73`, `Command/ConvertPeriodRulesCommand.php`).
- **D-11** : le champ `matchDay` n'existe plus dans `backend/src/Dto/TeamInput.php`, `Entity/Team.php` ni `ApiResource/TeamResource.php` (recherche vide) ; restent `specs/evolution/roadmap.md:39-40` et `specs/evolution/duplications-de-verite.md:55`.

### A2. Découpage mis à jour : quinze PR

La PR 7 du plan (« Effacer une personne depuis l'écran ») est retirée ; **7a, 7b et 7c la remplacent**. La décision 6 devient la **PR 8d**. Le geste (b) entre dans la PR 8b. La suppression de `plan_constraint` et le retrait de D-11 entrent dans la PR 10. Raison de trois PR pour la décision 4 : deux conversions de schéma qui touchent chacune une cinquantaine de fichiers de façon mécanique, et un comportement destructeur (7c) qui se relit seul.

| Ordre | PR | Statut | Ce qu'elle fait | `/security-review` | Contrôle visuel (`switch`) |
|---|---|---|---|---|---|
| 1 | 1 · Le filet | inchangée | | non | aucun |
| 2 | 2 · Suppression forte | inchangée | | oui, courte | inchangé |
| 3 | 3 · Les clés | inchangée | | oui | aucun |
| 4 | 4 · Les coches du planning de saison | modifiée | Lignes 16 et 18 allégées (A4) ; ne dit plus rien de la réservation d'une équipe décochée | oui | aucun |
| 5 | 5 · Une déclaration | inchangée | | non | aucun |
| 6 | 6 · Structure du club | modifiée | La restriction des contacts au gestionnaire est retirée : gestionnaire et Membre les lisent, le gestionnaire seul les écrit ; aucun export ne les porte | non (personne de plus ne lit, rien n'est purgé ni exporté) | « Structure du club », trois onglets, vide, rempli, Membre (contacts visibles, non modifiables) ; étape Coachs |
| 7 | **7a · La personne appartient à la saison** | neuve | Nom, e-mail, téléphone, genre reviennent sur la ligne du coach ; `person` disparaît ; « Préparer la saison suivante » recopie ; la commande d'effacement désigne des lignes de coach | oui (RGPD, isolation) | aucun (API identique) ; captures avant/après de l'étape Coachs, à l'identique |
| 8 | **7b · Le lieu et les trajets appartiennent à la saison** | neuve | Adresse et position reviennent sur le gymnase ; temps de trajet par saison, entre deux gymnases ; `place`, `place_travel_time` disparaissent | oui (isolation : table neuve sous RLS) | captures avant/après de l'étape Gymnases et de la matrice des trajets, à l'identique |
| 9 | **7c · Une saison quittée ne garde que les noms** | neuve | La tâche de nuit efface téléphones, e-mails, adresses et positions de la saison quittée | oui (RGPD, purge) | saison quittée : onglets Personnes et Gymnases avec le bandeau ; Doléances, onglet Sollicitation ; export des matchs |
| 10 | 8a · Wizard : équipes et gymnases | inchangée | | non | inchangé |
| 11 | 8b · Wizard : règles et passerelles | modifiée | Gagne le geste « Reprendre les règles du planning de saison » (une route, un bouton). Se scinde à l'ouverture si elle dépasse une séance de relecture | oui | inchangé, plus le bouton et sa fenêtre |
| 12 | 8c · Fin du plan nul | inchangée | | oui | aucun |
| 13 | **8d · Décocher une équipe** | neuve | La fenêtre de ce qui la concerne dans ce planning ; ses réservations de ce planning partent ; règles, passerelles et groupe en sommeil | oui, courte (route par plan, données lues par la génération) | la fenêtre : avec réservation, avec groupe réservé, sans rien (pas de fenêtre) ; en planning de saison et en vacances |
| 14 | 9 · Une période se retravaille | confirmée (plus conditionnelle) | | non | inchangé |
| 15 | 10 · Planning rangé, documents, suppressions | modifiée | Ajoute la suppression de `plan_constraint`, le retrait de D-11, l'ADR-0010 complété | non | inchangé **Voir annexe 2** : la suppression de `plan_constraint` sort du lot (première version publiée après son déploiement) ; le retrait de D-11 reste en PR 10. |

**PR 7a, contenu.** Migration (A6). `Coach` porte l'identité (`backend/src/Entity/Coach.php:55-62`, `:82-90`) ; `Entity/Person.php` et `Structure/PersonDirectory.php` supprimés, leurs lecteurs appellent le coach (liste en A5) ; `SeasonTransitionService::copyCoaches` recopie les cinq champs (`:419-428`) ; `CoachStateProcessor` écrit la ligne (`:71`, `:109-115`) ; `PersonEraser` et `ErasePersonCommand` désignent des lignes de coach ; `UnusedIdentitySweeper` perd sa moitié « personne » ; graines (`backend/src/Seed/BcclSeeder.php:805-847`, `LoadTestClubSeeder.php:482`). ADR-0010 créé.

**Livrée le 2026-11-30 (PR 7a), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées (ADR-0010 créé ; ADR-0006 « remplacé en partie », le lieu restant pour la PR 7b) :
- (a) **Variantes jouées en étapes d'un même scénario**, pas en scénarios de plus : dans `preparer-la-saison-suivante-reprend-la-structure.feature`, la correction d'un e-mail dans la saison suivante, d'un prénom (coach sans équipe), puis d'un e-mail dans la saison en cours, et la suppression d'un coach, se suivent dans le scénario existant ; `effacer-une-personne-efface-tout.feature` gagne un scénario pour la désignation d'une seule des deux lignes (la commande nomme l'autre, sans l'effacer).
- (b) **Décor** : le décor de la saison suivante gagne une coach sans équipe (« Mannon ») et des contacts à chaque coach (le compte de coachs passe de 4 à 5).
- (c) **Correctif de tri de `fixTransitionIds`** : l'identité du coach revient sur sa ligne, donc dans la clé de numérotation ; elle en est écartée (prénom, nom, e-mail, téléphone, genre), comme l'était la fiche, sinon les coachs de la saison suivante échangent leurs identifiants fixés.
- (d) **Le nom reste dans les demandes figées des versions déjà générées** (par identifiant) ; l'e-mail et le téléphone y ont toujours été absents, ils disparaissent donc avec la ligne.
- (e) **Contrat de la commande** : `app:people:erase --club <uuid> --coach <uuid> [--coach <uuid> …]` ; `PersonEraser::erase(clubId, coachIds)` ; une ligne inconnue ou d'un autre club = code 1, rien ne bouge ; toutes les graphies du nom des lignes désignées sont effacées ; `--sweep-files` inchangé.
- (f) **Audit sans `personId`** : `PERSON_ERASED` porte `Coach` et l'identifiant de la première ligne désignée, plus les comptes ; plus de fiche à nommer.
- (g) **`--dry-run` nomme les homonymes non désignés** par identifiant, comme l'effacement réel.
- (h) **Renforts de `tank`** : la garde de la migration (un coach sans fiche l'annule) et la RLS de `person` recréée par le retour sont falsifiables (`Lot4MigrationChainTest`) ; `PersonDirectoryTest` retiré avec son objet, `PersonPlaceTenantIsolationTest` réduit côté personne (reste bloquant pour le lieu et la ligne du coach).

**PR 7b, contenu.** Migration (A6). `Venue` porte adresse et position ; `Entity/Place.php`, `Entity/PlaceTravelTime.php`, `Repository/PlaceTravelTimeRepository.php`, `Structure/PlaceDirectory.php`, `Structure/UnusedIdentitySweeper.php` supprimés ; `VenueTravelTime` et son dépôt reviennent ; `copyVenues` recopie adresse et position (`:332`), routine `copyTravelTimes` neuve ; « Dissocier » vide la ligne du gymnase de sa saison, sans lieu neuf (`backend/src/State/Processor/VenueStateProcessor.php:159-167`, `:195-197`, `:296-314` retirés) ; le recalcul après un déplacement ne vise que sa saison (`:250-266`) ; `CascadePlan::forVenue` reprend les deux étapes « barème de trajet » de `main` (`git show main:backend/src/Deletion/CascadePlan.php`, `:111-112`) ; graines (`BcclSeeder.php:424-426`, `LoadTestClubSeeder.php:365`, `backend/src/Service/ParcImport/ParcImportExecutor.php:269`).

**Livrée le 2026-11-30 (PR 7b), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées (ADR-0010 « réalisé en partie » : personne, lieu et trajets, il reste la saison quittée ; ADR-0006 « remplacé par ADR-0010 » en entier) :
- (a) **Pas de garde d'annulation à l'aller** : `Version20261216120000::up()` ne refuse rien (un lieu sans gymnase et ses temps disparaissent, comme décidé en A6) ; le retour rejoue la conversion du lot 3 sans fusion et s'arrête si le compte des lieux diffère de celui des gymnases.
- (b) **Un gymnase recréé repart sans adresse ni temps** : « Charger » ne crée aucun gymnase, et un gymnase créé par l'écran naît vide ; rien ne le raccroche à une adresse d'avant.
- (c) **`VenueTravelTime` porte `cold: []`** : un temps de trajet est libre, le corriger ne périme aucun planning (`#[Family(Level::SEASON, cold: [], copiedToNextSeason: true)]`).
- (d) **Décor de la référence 20** adapté à la table par saison ; les références de demande au moteur restent à l'octet (`VenueTravelTimePayloadParityTest`, bloquant).
- (e) **Témoin par saison dans `PeriodOverlayContext`** : le temps de trajet que le contexte crée et nettoie est cherché dans la saison du plan de saison (`venue_travel_time` par saison), non plus au club.
- (f) **Renforts de `tank`** : « Dissocier » (adresse, position et temps du gymnase de sa seule saison vidés, rien créé, l'autre saison intacte) et l'étape B de la cascade (barème de trajet annoncé et emporté avec le gymnase) ont leurs scénarios et cas ; `PersonPlaceTenantIsolationTest` devient `CoachIdentityTenantIsolationTest` et `VenueTravelTimeTenantIsolationTest` est neuf, tous deux bloquants (`ci.yml`, `blocking-tests.md`) ; `PlaceDirectoryTest` retiré avec son objet.
- (g) **Gardes doublées notées** : un gymnase d'un autre club est refusé deux fois, par le processor (422 « Gymnase inconnu pour ce club ») et par les clés composées vers `venue (id, club_id)` ; un couple de gymnases de deux saisons n'est refusé que par le processor (422, `VenueTravelTimeStateProcessor::applyInput`), la base ne compare pas les saisons des deux gymnases.

**PR 7c, contenu.** `QuittedSeasonContacts::clear` appelé par `PurgeSeasonsCommand` pour la saison précédente, après la grâce de 30 jours (`:126`) ; trace d'audit en identifiants et comptes ; `--dry-run` compte ; un bandeau sur « Structure du club » d'une saison quittée.

**Livrée le 2026-12-01 (PR 7c), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées (ADR-0010 « réalisé » : toutes ses décisions) :
- (a) **Contrat `/api/me`** : `seasons[].contactsCleared` (booléen, vrai dès que `season.transition_data.contactsClearedAt` existe) ; le bandeau de « Structure du club » exige en plus `isReadonly` : une saison en cours ne le dit jamais, même drapeau posé.
- (b) **Stockage du drapeau** : la clé `contactsClearedAt` (date du premier passage réel) vit dans `transition_data`, sans colonne ni migration (A6 : « aucune ») ; elle est posée même quand rien n'était à vider, et la saison est ensuite sautée : rejouée, la tâche ne réécrit rien.
- (c) **« Jour 30 » = la borne exacte de la grâce** : la purge saute tant que `startDate > aujourd'hui − 30 jours` ; au trentième jour exactement, la saison quittée est vidée (exemples du Behat : 10 et 30).
- (d) **Variantes en PHPUnit, pas en scénarios de plus** (`QuittedSeasonContactsTest`) : club à une seule saison jamais vidé, saison future et saison en cours intactes, démonstration sous horloge simulée vidée seulement à la vraie date, autre club jamais touché (aussi par un appel désignant la saison d'un autre club), `--dry-run` sans écriture, trace d'audit en identifiants et comptes.
- (e) **Correctifs de `neo` dans le test de `tank`** : l'identifiant de saison sort du balayage de la trace d'audit (un UUID aléatoire peut contenir « 06 ») ; le test du bandeau pose le drapeau sur une saison NON archivée pour prouver qu'elle ne l'affiche pas.
- (f) **Aucun cache ne ressert un contact** : `ScheduleConstraintBuilder` ne lit ni e-mail, ni téléphone, ni adresse, donc aucune demande au moteur mise en cache n'en porte.
- (g) **Une saison archivée n'offre plus aucun geste d'écriture** (défaut hérité de la PR 6 : un gestionnaire y voyait encore les boutons, le serveur refusait en 409). `useCanWrite()` (`shared/session/canWrite.ts` : gestionnaire ET saison non archivée) et `SeasonWriteOnly` (`shared/session/ManagerOnly.tsx`) gardent les éditeurs de « Structure du club » (équipes, gymnases, personnes) et l'étape Gymnases du Wizard. `ManagerOnly` reste pour les gestes qui ne dépendent pas de la saison (réglages du club, membres).
- (h) **`MatchWindowsEditor` touché** : ses fenêtres de match et d'ouverture passent sous `SeasonWriteOnly`, même défaut.
- (i) **Bandeau** : icône d'information, `tone="muted"`, `role="status"`, texte `STRUCTURE_TEXTS.quittedSeasonNotice` (A8).
- (j) **`--no-grace` le dit** : son aide annonce que la saison quittée perd aussitôt ses contacts.
- (k) **La nuit qui supprime aussi une saison N-2** : `SeasonDataPurger::purge` vide l'unité de travail Doctrine, la saison quittée chargée avant serait détachée et son drapeau `contactsClearedAt` jamais écrit ; `PurgeSeasonsCommand` la recharge avant l'écriture. Cas de test : `QuittedSeasonContactsTest::testTheNightThatAlsoDeletesAnOlderSeasonStillMarksTheQuittedSeasonCleared`.

**Livrée le 2026-12-01 (PR 8a), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **`openSeasonPlan()` du contrat §5 non écrit** : `exitPeriodMode` remet `planId` à `null` (le planning de saison), et les dix appelants restent inchangés.
- (b) **`PeriodPlanOpener`** résout le plan de l'entrée ouverte par `startPeriodMode(entryId)` puis appelle `openPlan` ; il évite de réécrire les appelants de `startPeriodMode`. Tant que `planId` est `null` en période, l'étape ne rend que l'état de la résolution et n'écrit rien.
- (c) **Préréglages (« Fanion seul », « + importantes », « Tout le club ») et « garde ses créneaux de saison » gardés** sur l'étape Équipes d'une période (ligne 28).
- (d) **Les passerelles d'une période restent en lecture** : leur écriture par plan est la PR 8b.
- (e) **Masque de jours et gestes de grille d'une période restent sur leurs hooks actuels** : la PR 8c retire les tables d'exceptions.
- (f) **La corbeille est réservée au parcours guidé, pour les gymnases aussi** ; ensuite un lien mène à « Structure du club » (`/structure`).
- (g) **La clé de cache des lignes du plan inclut les identifiants** : une équipe créée reçoit sa case aussitôt.
- (h) **`TEAM_COLUMNS.name` passe de `min-w-40` à `min-w-32`** : constante partagée avec le formulaire d'ajout, le plancher tient la ligne la plus chargée sur une rangée à 1280 px.
- (i) **Limite écrite** : un `planId` périmé en mémoire (plan détruit puis recréé) n'est pas recalé ; la lecture échoue avec « Réessayer ». Disparaît en 8c.

**Livrée le 2026-12-01 (PR 8b1), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **La PR 8b est scindée à l'ouverture** : 8b1 (règles et passerelles par planning : lignes 31, 32, 34, 35, annexes 1 et 3) et 8b2 (« Reprendre les règles du planning de saison » : lignes 51 et 52).
- (b) **`PeriodAnchor` garde l'état « base »** : le retirer réécrit les appelants en saison ; il passe à la PR 8c.
- (c) **`useEntryConstraints`** garde l'ancien lecteur par entrée pour le Récap, les réservations et l'étape Équipes ; `useWizardConstraints(planId)` lit les règles du plan.
- (d) **La liste des règles d'un plan n'est pas paginée.**
- (e) **L'exemple de l'annexe 3 prend une règle horaire datée** : une fermeture de gymnase ne se modifie que depuis le calendrier.
- (f) **`PlanRulesApiTest` est bloquant** (écart au §12 : isolation entre clubs).
- (g) **Trois comportements de l'ancien `PeriodConstraints` rétablis** : règle d'équipe hors planning grisée avec sa raison ; règle de club d'un groupe sans équipe participante masquée ; échec de lecture affiché. « Réessayer » vaut aussi en saison.
- (h) **Revue de sécurité** : F1 (moyen) corrigé, une copie ne change jamais d'entrée (422) ; `find()` devient `findOneBy` aux trois résolutions de plan (un club nommant le plan d'un autre répondait 500). Limites écrites : la liste par plan n'a pas de plafond (un club ne gonfle que la sienne ; plafond de génération de 500 contraintes). Non prouvé : la sélection datée de la génération ne filtre pas explicitement la saison.
- (i) **Décision du fondateur du 2026-12-01** : le modèle « passerelle copiée par planning » livré ici sera remplacé par une passerelle de structure avec une case par planning (lot 11 du lot de conception) ; livrée telle quelle en attendant.

**Livrée le 2026-12-01 (PR 8b2), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **Une règle reprise prend la coche de la règle de saison (allumée), pas le défaut de naissance des vacances** : la génération respecte les deux règles (ligne 51) et A8 dit « éteint ici est perdu » ; `copySeasonRules(atBirth: false)`.
- (b) **Le scénario change d'exemple** : « U15 pas le mercredi » devient « U17M1 pas le mercredi » (U15 n'est pas cochée par défaut en vacances) ; il gagne la passerelle reprise et les exemples règle supprimée / règle éteinte.
- (c) **Le bouton est placé sous la barre d'onglets.**
- (d) **`InForceDoorTest` n'est pas étendu à `retakeSeasonRules`** : faux positif sur `purgeCopiesOf`, qui lit les copies du plan lui-même ; la promesse « seule la version validée est reprise » est portée par `PlanRulesApiTest` (bloquant).
- (e) **Revue de sécurité** : aucun finding. Limites écrites, plausibles, non prouvées : une reprise qui croise une validation, une réouverture ou l'application des changements du socle peut recopier l'ancienne version en vigueur ou rendre 500 au lieu de 404 (ces contrôleurs ne prennent pas les verrous du club) ; une période sans entrée de calendrier ne prendrait pas `lockPlanScope` (cas non vérifié).

**Livrée le 2026-12-01 (PR 8c), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **Une seule règle de refus** : toute route qui portait `schedulePlanId` exige l'identifiant réel, planning de saison compris ; nul ou absent, 422 « Le planning visé est obligatoire. » (`SoclePlan::PLAN_REQUIRED`). Les lectures par plan passent par `ReadsRequestedPlanTrait` : absent 422, mal formé 400, inconnu ou d'un autre club 404 (même réponse). `SoclePlan::fromApi` et `toApi` sont supprimés ; `NoNullPlanBranchTest` n'a plus d'exception d'API.
- (b) **Routes retirées** : `/api/team_period_overrides` et `/api/venue_period_overrides` répondent 404 ; les réglages d'une période s'écrivent par `PUT /api/plan_teams/{id}` et `PUT /api/plan_venues/{id}`, qui ne touchent jamais la grille. Les gestes de grille sont `POST /api/plan_venues/{id}/reset-grid` et `/clear-grid` (`VenuePeriodGridActionController`) : 200 sur une ligne de période, 422 sur le planning de saison, 404 pour une ligne d'un autre club (avant le 422).
- (c) **Trace d'audit gardée sur les gestes neufs** (décision de l'orchestrateur) : `grid.changed` sur le PUT d'une ligne de période (`PlanVenue`, `PlanTeam` : avant et après, identifiants seuls, jamais le nom d'équipe) et sur chaque action de grille (`details.action`). Le planning de saison n'en émet pas.
- (d) **Correctif hors plan accepté** : `VenuePeriodGrid::clear()` suspend puis rallume le filtre de saison ; sans lui, vider la grille d'une période de la saison suivante répondait 200 sans rien vider.
- (e) **Lectures sans plan laissées hors 8c** : `shared_training_blocks`, `team_links` et `constraints` gardent leur lecture sans `schedulePlanId` (filtre facultatif) ; l'écriture d'une passerelle ou d'un groupe, elle, exige le plan.
- (f) **Front** : plus de CRUD d'override ; `PeriodAnchor` n'a plus l'état « base » (hors période, l'ancre est « absent » et l'écran travaille le planning de saison) ; `usePlanOrSeason` traduit le `null` d'écran en identifiant du planning de saison (`/api/me`) ; la portée des blocs est servie par le serveur (`blocksInScope` supprimé).
- (g) **`SoclePlanApiFrontierTest` est bloquant** (`ci.yml`, `blocking-tests.md`) ; `PlanVenueGridApiTest` reprend les gestes de grille des deux anciens fichiers de test de route retirés.

**Livrée le 2026-12-01 (PR 8d), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **La clé `plan_team_group_left` est gardée** : un groupe qui garde au moins deux autres membres cochés continue sans l'équipe décochée, l'annonce le dit (« elle en sort, le groupe continue ») au lieu de le dire en sommeil.
- (b) **Le jeton est obligatoire dès qu'une ligne est retirée** : sans lui, ou avec un jeton périmé, `PUT plan_teams {participates:false}` répond 409 `impact_to_confirm` et n'écrit rien ; sans rien à retirer (règles, passerelles, groupes seuls), pas de jeton.
- (c) **Les sélections rapides de période (« Fanion seul », « + importantes ») passent par une seule fenêtre récapitulative** quand une équipe y perd quelque chose (ou qu'une annonce est illisible) ; sinon elles s'appliquent directement. Chaque ligne s'écrit avec le jeton de sa propre annonce.
- (d) **Repli A12 : le plan « Décocher » du Behat `bulle` est réduit à deux lignes d'Exemples** (les vacances de février : l'une avec une séance verrouillée, l'autre avec un groupe de deux, le planning de saison servant de « autre planning » qui ne bouge pas) ; les autres cas sont prouvés au plus bas (`PlanLinesApiTest`, `SocleParticipationPayloadParityTest`, `SidelinedTeamPinsTest`), listés en commentaire de la feature.
- (e) **Libellés hors A8** : ceux de `plan_team_group_left`, du chargement, de l'échec de lecture et de la fenêtre récapitulative ; les autres lignes viennent du serveur.
- (f) **Comptes** : seulement les règles TEAM actives, et les séances verrouillées d'origine MANUAL et UNKNOWN (celles nées d'une réservation partent avec elle).
- (g) **Revue de sécurité, round 1.** F2 corrigé : le jeton engage les identifiants des réservations et des séances, pas leur nombre. F3 corrigé : club et saison archivée contrôlés en tête, avant l'annonce et les verrous. Limite F1 écrite : une course entre deux gestionnaires du même club peut retirer plus que l'annonce, ou laisser une réservation à une équipe décochée, qui ne part jamais au moteur. F4 hors surface : `PlanBirth`, `SeasonTransitionService` et `MutualizeSlotService` créent des réservations sans `assertParticipates`, mais le filtre du moteur les écarte.
- (h) **`TeamUncheck` est une classe distincte de `PlanComposition::uncheckImpact`**, pour éviter un cycle d'injection (elle dépend de `ReservationRemoval`, `ManualEditService` et `ReservationGroupOccupancy`).

**PR 8d, contenu.** Route d'annonce ; `PUT /api/plan_teams/{id}` avec `participates: false` retire les réservations de l'équipe dans ce plan ; les séances verrouillées d'une équipe décochée ne partent plus au moteur ; réserver pour une équipe décochée est refusé ; fenêtre montée sur la case de l'étape Équipes unique (PR 8a).

**Livrée le 2026-12-01 (PR 9), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **« Rouvrir » n'existe plus** : `ReopenScheduleController` est supprimé et `POST /api/schedules/{id}/reopen` répond 404. « Retravailler » (`POST /api/schedules/{id}/rework`) accepte tout plan validé, période comprise ; il prend `lockPlanScope` du plan (celui de la validation), relit le pointeur sous le verrou et répond 409 si la version n'est pas en vigueur.
- (b) **« Charger » est permis sur une période validée** (le refus « rouvrez-le avant » est retiré). La version en vigueur reste non modifiable : `VersionEditability` n'a plus qu'un message, « retravaillez-le », pour la saison comme pour la période.
- (c) **La validation automatique ne vise que les périodes jamais validées** : une période retravaillée garde sa version en vigueur et sa copie de travail n'est jamais validée d'elle-même.
- (d) **Supprimer une période dont le planning est validé s'annonce et se confirme.** `GET /api/calendar_entries/{id}/deletion-impact` donne une ligne `validated_period_plan` (l'entrée plus ses semaines filles), forte dès que le compte dépasse zéro ; `DELETE ?confirm=` exige le jeton, sinon 409 `impact_to_confirm` ; la cascade passe ensuite en `force`. Le jeton engage les identifiants des plans validés et leur `chosen_schedule_id`, pas leur nombre.
- (e) **Front** : « Retravailler » sur une période ; les fenêtres de suppression `DeletePlanningButton`, `DayDialog` (`DeleteConfirm`) et `VenueClosureCard` (`ConfirmDialog` avec `confirmPhrase`) lisent l'annonce ; le texte d'aide du bloc validé dit de supprimer d'abord la période ; `reopenSchedule`, `useReopenSchedule` et `OverlaysExistError` disparaissent.
- (f) **Behat** : l'exemple U20M1 de `plan-de-periode-en-overlay.feature` est retiré (décocher retire la réservation depuis la PR 8d) ; l'étape `jEcarte` envoie le jeton ; le scénario de la fermeture déclarée pendant un plan validé se joue avec « Retravailler ».
- (g) **Tests** : `ValidatedPeriodDeletionTest` est bloquant (`ci.yml`, `blocking-tests.md`) ; `/rework` est ajouté à SEC-07 (`ManagementRoleTest`, `MemberWriteSweepTest`).
- (h) **Limites** : (1) l'isolation 404 de `deletion-impact` est prouvée au vert, jamais vue rouge : la RLS masque encore, et la désactiver en base de test a été refusé par les permissions ; (2) pas de scénario Behat pour la suppression avec annonce, elle est couverte par le NR bloquant PHPUnit et par vitest ; (3) `VenueClosureCard` garde `ConfirmDialog` ; (4) revue de sécurité, round 1 : F1 corrigé ; F2 : `confirm` n'est pas documenté dans l'OpenAPI du DELETE, comme pour l'équipe ; F3 corrigé ; H1, hors périmètre : « Charger » prend un verrou différent de la validation et de la suppression et ne relit rien sous ce verrou, plausible, non prouvé, et la PR élargit la fenêtre ; les jetons `forSlot` et `build()` (équipe, gymnase, coach) n'engagent que des nombres, ils existaient avant la PR et ne sont pas corrigés.

**Livrée le 2026-12-01 (PR 10), sur `lot/conception`, non déployée.** Décisions prises pendant la PR, telles que livrées :
- (a) **La page est découpée sans changement de comportement** : `PlanningPage.tsx` garde son export et ses propriétés ; son corps passe dans `lib/usePlanningData.ts`, `lib/usePlanningView.ts`, `PlanningBanners.tsx`, `PlanningWorkspace.tsx`, `PlanningGridArea.tsx` et `PlanningDialogs.tsx` (sept fichiers avec la page, aucun au-dessus de 500 lignes). Aucun test n'est modifié autrement que mécaniquement : la liste de `hardcodedTextGuard` reçoit les quatre composants (le JSX découpé reste policé comme l'était l'original), et un commentaire de `ScheduleExportCoachResolutionTest` pointe vers `usePlanningView`.
- (b) **Documents** : l'ADR-0011 « Cocher dans un planning, supprimer dans la structure » (`docs/architecture/adr-0011-check-in-planning-delete-in-structure.md`, ligne dans `adr-index.md`) ; D-11 retiré (le champ n'existe plus) : `duplications-de-verite.md` reste au dépôt, sans ligne ouverte, et sort de la liste des fichiers de détail de la roadmap.
- (c) **Limite écrite** : la garde `deleteConfirmGuard` ne voyait déjà pas un `deleteMutation.mutate` sans confirmation dans `PlanningPage`, puisqu'elle juge un fichier entier. La confirmation réelle est `PlanningToolbar.tsx:285-290`. Aucun test ne prouve que `onDelete` n'est appelé qu'après la confirmation (reste (b) de l'annexe 2).

### A3. Contrats nouveaux (remplacent ou complètent le §5)

```php
// PR 6 — le bloc « PR 6 » du §5 est retiré : aucun contrat serveur neuf. /api/coaches sert email et phone à tout membre (inchangé).
// PR 7 du §5 — retirée en entier (route d'effacement, CoachResource.personId).

// PR 7a
// coach : + first_name VARCHAR(120) NOT NULL, last_name VARCHAR(120) NOT NULL, email VARCHAR(180) NULL, phone VARCHAR(40) NULL,
//           gender VARCHAR(12) NOT NULL DEFAULT 'UNSPECIFIED' ; − person_id, fk_coach_person_club, uniq_coach_season_person ; table person supprimée
new Coach()                                                    // sans argument
Coach::identity(): PersonIdentity                              // remplace PersonDirectory::of($coach) ; setFirstName/LastName/Email/Phone/Gender sur Coach
CoachRepository::emailsOfClub(string $clubId): list<string>    // club en clause, sous RLS
PersonEraser::erase(string $clubId, list<string> $coachIds): array{removedCoachIds: list<string>, blankedWishes: int, rewrittenSchedules: int,
    rewrittenFeedbacks: int, rewrittenMailboxMessages: int, sameNameCoachIds: list<string>}
// app:people:erase --club <uuid> --coach <uuid> [--coach <uuid> …] [--dry-run] ; sortie en identifiants et comptes
// /api/coaches : mêmes champs, mêmes codes

// PR 7b
// venue : + address VARCHAR(255) NULL, latitude NUMERIC(10,7) NULL, longitude NUMERIC(10,7) NULL ; − place_id, fk_venue_place_club, uniq_venue_season_place
// venue_travel_time (id, version, created_at, updated_at, club_id, season_id, venue_a_id, venue_b_id, driving_minutes, walking_minutes, driving_source, walking_source)
//   UNIQUE (club_id, season_id, venue_a_id, venue_b_id) ; CHECK (venue_a_id < venue_b_id) ; RLS au patron de Version20261110120000
//   fk_venue_travel_time_venue_a_id_club, fk_venue_travel_time_venue_b_id_club (règle de la PR 3) ; tables place et place_travel_time supprimées
App\Entity\VenueTravelTime   // #[Family(Level::SEASON, copiedToNextSeason: true)] ; venueAId, venueBId : #[RefersTo(Venue::class, OnDelete::DELETE)]
VenueTravelTimeRepository::forSeason(string $clubId, string $seasonId): list<array{row: VenueTravelTime, venueAId: string, venueBId: string}>
new Venue() ; Venue::getAddress(), getLatitude(), getLongitude() et leurs setters
SeasonTransitionService::ROUTINES += [VenueTravelTime::class => 'copyTravelTimes']
// /api/venues, /api/venue_travel_times : mêmes champs, mêmes codes

// PR 7c
App\Structure\QuittedSeasonContacts::clear(string $clubId, string $seasonId, bool $dryRun = false): array{coaches: int, venues: int}
AuditAction::SEASON_CONTACTS_CLEARED    // {seasonId, coaches, venues}, jamais un nom ni une adresse

// PR 8b (ajout)
PlanBirth::retakeSeasonRules(string $planId): array{rules: int, links: int}
// POST /api/schedule_plans/{id}/retake-season-rules -> 200 {rules: int, links: int}
//   planning de saison -> 422 ; plan inconnu ou d'un autre club -> 404, même réponse ; Membre -> 403 ; saison archivée -> 409 ;
//   génération ou placement en cours -> 409 {code: 'generation_in_progress'}

// PR 8d
PlanComposition::uncheckImpact(string $planId, string $teamId): list<array{key: string, count: int, one: string, many: string, effect: 'removed'|'dormant'}>
// GET /api/plan_teams/{id}/uncheck-impact -> 200 {lines: [{key, count, one, many, effect}]}
//   clés : plan_team_reservation, plan_team_group_reservation (removed) ; plan_team_rule, plan_team_link, plan_team_group (dormant)
//   ligne inconnue ou d'un autre club -> 404, même réponse ; Membre -> 200 (lecture)
// PUT /api/plan_teams/{id} {participates: false} : retire dans la même transaction les réservations de l'équipe dans ce plan -> 200 la ligne
// POST /api/reservations pour une équipe décochée du plan visé -> 422 « Cette équipe ne participe pas à ce planning : cochez-la avant de lui réserver un créneau. »

// PR 10 (ajout)
// plan_constraint supprimée ; la migration s'annule si une ligne y reste, en nommant app:plans:convert-period-rules   // voir annexe 2 : retiré du lot
// app:plans:convert-period-rules : table absente = base convertie (code 0)   // voir annexe 2 : retiré du lot
```
```ts
// PR 6 : CampaignCoach.hasEmail du §5 retiré (email reste servi à tous)
// PR 7c : STRUCTURE_TEXTS.quittedSeasonNotice
// PR 8b : useRetakeSeasonRules(planId: string) : mutate()
// PR 8d : usePlanTeamUncheckImpact(planTeamId: string | null)
//         UncheckTeamDialog({ open: boolean, teamName: string, impact?: UncheckImpact | null, impactLoading?: boolean, impactFailed?: boolean,
//                             onConfirm: () => void, onCancel: () => void })
```

### A4. Tableau comportement → scénario : lignes retirées, modifiées, neuves

**Retirées** : 24, 25 (contacts réservés au gestionnaire), 26, 27 (PR 7). La ligne 33 l'était déjà (annexe, point 1).

**Modifiées**
- **2** (PR 1) : reste le relevé de l'actuel ; la PR 8d le réécrit (équipe décochée : plus de séance réservée ni verrouillée dans la demande).
- **13** (PR 3) : `effacer-une-personne-efface-tout.feature` reste vert sans modification en PR 3, puis est adapté en PR 7a (ligne 44).
- **16** (PR 4) : l'exemple « une réservation le mardi à 18:00, 1 » sort ; restent « libre, 0 » et « gymnase décoché ». L'exemple réservé passe à la ligne 53.
- **18** (PR 4) : retirer « réservation et séance verrouillée d'une équipe décochée restent ».
- **22** (PR 6) : inchangée.
- **38 à 40** (PR 9) : confirmées (réponse « oui »).

**Neuves**

| # | PR | Comportement | Preuve, rouge avant `neo` |
|---|---|---|---|
| 24b | 6 | Gestionnaire et Membre lisent le téléphone et l'e-mail d'un coach ; seul le gestionnaire les écrit ; ni l'export du planning ni celui des matchs ne les portent | `un-membre-lit-le-gestionnaire-ecrit.feature`, étapes ajoutées : « Alors Léa, Membre, lit le téléphone et l'e-mail de « Paul » » / « Et sa tentative de les modifier est refusée : « Cette action est réservée aux gestionnaires. » ». `tests/Security/CoachContactsNeverExportedTest.php`, deux cas (données de l'export du planning ; de l'export des matchs). `member-read-only.spec.ts` étendu à l'onglet Personnes |
| 42 | 7a | « Préparer la saison suivante » recopie nom, e-mail, téléphone, genre ; ensuite aucune saison ne touche l'autre | `preparer-la-saison-suivante-reprend-la-structure.feature`, lignes 59-65 réécrites : « Et les 4 coachs de la saison suivante portent le nom, l'e-mail et le téléphone de ceux de la saison en cours » / « Quand je corrige l'e-mail de « Camille » dans la saison suivante » / « Alors « Camille » garde son ancien e-mail dans la saison en cours » / « Quand je supprime le coach « Camille » de la saison suivante » / « Alors « Camille » entraîne toujours ses équipes dans la saison en cours, avec son nom et son e-mail » |
| 43 | 7a | Supprimer un coach supprime sa fiche de la saison ; « Charger » une version d'avant ne le ramène pas | `supprimer-emporte-ce-qui-en-depend.feature` : ligne 60 remplacée par « Et plus aucune ligne de la saison ne porte le nom, l'e-mail ni le téléphone de « Camille » », ligne 80 retirée. `charger-une-version-ramene-son-etat.feature`, étape ajoutée : « Quand je supprime le coach « Camille » puis charge la version d'avant » / « Alors « Camille » n'existe pas et « U15M1 » n'a pas de coach principal ». `Exemples` : planning de saison ; vacances |
| 44 | 7a | La commande efface les lignes de coach désignées, saison par saison, et nomme par identifiant les lignes du même nom qu'on ne lui a pas désignées | `effacer-une-personne-efface-tout.feature` adapté : « Étant donné « Camille Durand » coach de la saison en cours et de la saison suivante préparée » / « Quand le support efface « Camille Durand » en désignant ses deux lignes » / « Alors plus aucune colonne de la base ne contient son nom, son mail, son téléphone ni son commentaire ». Cas ajouté : une seule ligne désignée, l'autre est nommée et reste. `PersonErasureLeavesNoTraceTest` (bloquant, `ci.yml:708`) adapté ; `ErasePersonCommandTest`, `PersonEraserTest` adaptés |
| 45 | 7a | Conversion : après les migrations du lot 3 puis celle-ci, chaque coach porte le nom, l'e-mail, le téléphone et le genre qu'il avait avant le lot ; elle s'annule si un coach n'a pas sa fiche ; son retour rend une fiche par coach | `Lot4MigrationChainTest` : la migration entre dans `LOT_MIGRATIONS`, deux cas (aller-retour égal ; cas faussé) |
| 46 | 7b | Adresse et position recopiées, puis indépendantes ; « Dissocier » ne vide que le gymnase de sa saison | Même feature, lignes 66-78 réécrites : « Et les 3 gymnases de la saison suivante portent l'adresse et la position de ceux de la saison en cours » / « Quand je corrige l'adresse du « Gymnase Nord » dans la saison suivante » / « Alors le « Gymnase Nord » de la saison en cours garde son ancienne adresse » / « Quand je dissocie le « Gymnase Nord » de sa salle fédérale dans la saison suivante » / « Alors il n'y a plus d'adresse, et celui de la saison en cours garde la sienne et ses temps de trajet » |
| 47 | 7b | Temps de trajet de la saison : recopié, puis indépendant ; supprimer un gymnase l'annonce et emporte ses temps ; la demande au moteur ne change pas | Même feature : « Et le temps de trajet Nord–Sud de la saison suivante vaut 12 minutes en voiture, comme en saison en cours » / « Quand je le corrige à 15 minutes dans la saison suivante » / « Alors il vaut toujours 12 minutes dans la saison en cours ». `supprimer-emporte-ce-qui-en-depend.feature` : lignes 62-63 inversées (« annonce 1 barème de trajet »), lignes 69 et 81 réécrites (« n'a plus ni adresse ni temps de trajet »). `VenueTravelTimePayloadParityTest` (bloquant, `ci.yml:1067`) adapté ; références de demande à l'octet |
| 48 | 7b | Abus : un temps de trajet ne relie jamais les gymnases de deux clubs ; un autre club ne le lit, ne le modifie ni ne l'efface | `tests/Security/VenueTravelTimeTenantIsolationTest.php`, trois cas ; **bloquant, même PR** : il remplace `PersonPlaceTenantIsolationTest` (`ci.yml:702`, `blocking-tests.md:149`), dont les neuf autres cas partent avec `person` et `place` |
| 49 | 7c | Trente jours après le début de la saison suivante, la saison quittée ne garde que les noms ; la saison en cours garde tout ; l'ancien planning s'affiche encore | `backend/features/une-saison-quittee-ne-garde-que-les-noms.feature`, neuf : « Étant donné la saison 2026-2027 où « Paul » a un téléphone et un e-mail et le « Gymnase Nord » une adresse, et la saison 2027-2028 préparée » / « Quand la saison 2027-2028 a commencé depuis <jours> jours et que la tâche de nuit passe » / « Alors dans 2026-2027 « Paul » <contacts> et le « Gymnase Nord » <adresse> » / « Et dans 2027-2028 « Paul » a son téléphone et son e-mail, le « Gymnase Nord » son adresse » / « Et le planning de 2026-2027 nomme toujours « Paul » sur ses séances » / « Et le temps de trajet Nord–Sud de 2026-2027 vaut toujours 12 minutes ». `Exemples` : 10, garde son téléphone et son e-mail, garde son adresse ; 31, n'a plus ni téléphone ni e-mail, n'a plus ni adresse ni position |
| 50 | 7c | Abus et gardes : un autre club n'est jamais touché ; rejouée, la tâche n'écrit rien ; `--dry-run` compte sans écrire ; la saison préparée et la saison en cours restent entières ; un club à une seule saison n'est jamais vidé | `tests/Security/QuittedSeasonContactsTest.php`, cinq cas ; **ajouté au step `Blocking suite` et à `blocking-tests.md`** |
| 51 | 8b | Dans une période, « Reprendre » remplace ses règles et ses passerelles par celles du planning de saison en vigueur ; les règles datées restent ; aucun autre planning ne change | `chaque-planning-vit-dans-sa-bulle.feature`, scénario neuf : « Étant donné les vacances de février nées avec « SM1 pas avant 20:30 », passée à 21:00 dans février » / « Et « U15 pas le mercredi » ajoutée depuis au planning de saison et validée » / « Quand je reprends les règles du planning de saison dans les vacances de février » / « Alors février porte « SM1 pas avant 20:30 » et « U15 pas le mercredi » » / « Et sa fermeture du « Gymnase Nord » est toujours là » / « Et les vacances de Pâques n'ont pas changé » / « Et la génération de février respecte les deux règles » |
| 52 | 8b | Abus : plan d'un autre club 404 identique ; Membre 403 ; planning de saison 422 ; saison archivée 409 ; une règle de saison non validée n'est pas reprise | `tests/Api/PlanRulesApiTest.php`, cinq cas de plus |
| 53 | 8d | Décocher une équipe annonce ce qui la concerne dans ce planning ; ses réservations de ce planning partent ; règles, passerelles et groupe dorment et reviennent ; rien ne bouge ailleurs | `chaque-planning-vit-dans-sa-bulle.feature`, scénario neuf : « Étant donné « U17F » cochée dans <planning>, avec <ce qui la concerne> » / « Alors décocher « U17F » de <planning> annonce <annonce> » / « Quand je la décoche et génère <planning> » / « Alors « U17F » n'a aucune séance et le créneau <créneau> n'est plus réservé » / « Et <autre planning> garde ses réservations, ses règles et ses passerelles » / « Quand je la recoche et régénère » / « Alors « U17F » respecte « pas avant 18:00 » et n'a plus de créneau réservé ». `Exemples` : planning de saison, un créneau réservé le mardi à 18:00 et la règle « pas avant 18:00 » et une passerelle avec « U15F », « 1 créneau réservé retiré, 1 règle et 1 passerelle en sommeil », vacances de février ; vacances de février, les mêmes, la même annonce, planning de saison ; vacances de février, membre d'un groupe réservé le mercredi à 17:00, « 1 réservation de groupe retirée pour tout le groupe, 1 groupe en sommeil », planning de saison |
| 54 | 8d | Demande au moteur : sans l'équipe, sans ses règles, sans sa passerelle, sans sa séance verrouillée ; recochée, règles et passerelle reviennent à l'identique. Abus : ligne d'un autre club 404 identique ; Membre 403 à l'écriture ; réserver pour une équipe décochée 422 ; « Charger » la version d'avant ramène la coche et les réservations | `SocleParticipationPayloadParityTest`, trois cas de plus ; `tests/Api/PlanLinesApiTest.php`, quatre cas de plus ; `SidelinedTeamPinsTest` réécrit (ligne 2) ; `charger-une-version-ramene-son-etat.feature`, une étape |
| 55 | 8d | À l'écran : la fenêtre s'ouvre si quelque chose concerne l'équipe, la case se décoche sans fenêtre sinon ; « Décocher » est inactif tant que l'annonce n'a pas répondu ; un échec de lecture se dit | `UncheckTeamDialog.test.tsx`, trois cas ; `wizard-plan.spec.ts`, un geste de plus |
| 56 | 10 | La suppression de `plan_constraint` s'annule tant qu'une ligne y reste ; la conversion rejouée après la suppression rend 0 | Chaîne, un cas faussé ; `BubbleRulesConversionTest`, un cas — voir annexe 2 : ligne retirée du lot. |

**Preuve = captures, sans test** : les textes du A8.

### A5. Carte des conséquences des décisions 4 et 5

| Comportement | Qui écrit | Qui lit | Avant | Après |
|---|---|---|---|---|
| Identité d'un coach | `State/Processor/CoachStateProcessor.php:71`, `:109-115` ; `Seed/BcclSeeder.php:805-847` ; `Seed/LoadTestClubSeeder.php:482` | API : `State/Provider/CoachStateProvider.php:38`, `CoachStateProcessor.php:140`. Noms : `Plans/ValidationImpact.php:184`, `Service/ScheduleDiagnosticsRecorder.php:309`, `Service/PlacedSessionPersonConflictDetector.php:419`, `:576`, `Service/CoachDoubleBookingDetector.php:1085`, `:1174`, `Service/DevScheduleReportWriter.php:80`, `:319`, `Service/CoachWishTransferService.php:342`, `Service/CoachWishFormPresenter.php:145`, `Service/CoachWishPerimeter.php:123`, `Command/CoachWishDigestCommand.php:250`, `Export/ScheduleExportDataProvider.php:97`, `Service/ScheduleConstraintBuilder.php:1630`. Contacts : `Service/CoachWishCampaignPresenter.php:81-86`, `:130`, `Service/ConflictCoachMailing.php:213`, `:223`, `Service/ConflictCoachMailBuilder.php:94`, `:141`, `:193`, `Controller/CoachWishCampaignActionController.php:211`, `Controller/ConflictCoachMailController.php:319`, `:402`, `:428`, `:465`, `EventListener/ClockedClubMailInterceptor.php:173` | Fiche au club, lue par `PersonDirectory` ; corriger vaut pour toutes les saisons | Ligne du coach de la saison ; corriger ne vaut que là |
| Coach de la saison suivante | `Service/SeasonTransitionService.php:424` | les mêmes | Réutilise la fiche | Recopie les cinq champs |
| Suppression d'un coach | `CoachStateProcessor.php:57-62` | « Charger » (`Plans/PlanStates.php:186-240`) | La fiche reste jusqu'à la purge | La ligne part, identité comprise ; « Charger » ne la ramène pas (déjà vrai du coach) |
| Fiches et lieux sans usage | `Structure/UnusedIdentitySweeper.php:27-39`, appelé par `Controller/ResetSeasonController.php:61`, `Command/PurgeSeasonsCommand.php:147`, `Command/ResetClubSeasonCommand.php:97` | — | Balayés après remise à zéro et purge | Sans objet : le module et ses trois appels disparaissent |
| Effacement d'une personne | `Structure/PersonEraser.php:103`, `:185-190`, `:317-326` ; `Command/ErasePersonCommand.php:85`, `:95`, `:102` | — | Une fiche, toutes ses saisons | Les lignes de coach désignées ; les lignes du même nom non désignées sont nommées, jamais effacées (règle de l'homonyme, `PersonEraser.php:49-50`) |
| Adresse et position d'un gymnase | `State/Processor/VenueStateProcessor.php:112`, `:154-167`, `:282-293` ; `Service/ParcImport/ParcImportExecutor.php:269` ; `BcclSeeder.php:424-426` ; `LoadTestClubSeeder.php:365` | `State/Provider/VenueStateProvider.php:50`, `VenueStateProcessor.php:226`, `Service/Geo/VenueGeoCheck.php:79`, `Service/Geo/VenueTravelTimeAutofillService.php:303-306`, `:343-350`, `Export/MatchesExportDataProvider.php:61`, `:215` | Lieu au club, lu par `PlaceDirectory` | Ligne du gymnase de la saison |
| Gymnase de la saison suivante | `SeasonTransitionService.php:332` | les mêmes | Réutilise le lieu | Recopie adresse et position |
| « Dissocier » | `VenueStateProcessor.php:159-167`, `:296-314` | — | Lieu neuf, report des couples | Vide la ligne ; ses temps de trajet de la saison sont vidés s'il reste sans position (même résultat visible) |
| Temps de trajet | `State/Processor/VenueTravelTimeStateProcessor.php:104`, `:120` ; `VenueTravelTimeAutofillService.php:326-338` ; `VenueStateProcessor.php:250-266` | `Repository/PlaceTravelTimeRepository.php:33-41` ; `ScheduleConstraintBuilder.php:1429` ; `State/Provider/VenueTravelTimeStateProvider.php:101` ; `CoachDoubleBookingDetector.php:1155` ; `PlacedSessionPersonConflictDetector.php:400` | Au club, entre deux lieux, partagé | À la saison, entre deux gymnases, recopié par « Préparer la saison suivante » ; même forme servie au moteur et à l'API |
| Suppression d'un gymnase | `Deletion/CascadePlan.php:102-121` | `Deletion/DeletionImpactCounter.php:69-87` | Ses temps de trajet restent au lieu | Ils partent avec lui et sont annoncés |
| Isolation | — | `tests/Security/PersonPlaceTenantIsolationTest.php` | RLS et clés composées sur `person`, `place`, `place_travel_time` | RLS sur `coach`, `venue`, `venue_travel_time` ; clés de la PR 3 |
| Contacts et adresses d'une saison quittée (décision 5) | `QuittedSeasonContacts` (neuf), depuis `PurgeSeasonsCommand.php:111-150` | Tous les lecteurs ci-dessus, pour la saison quittée | Gardés jusqu'à la purge de la saison (deux ans) | Effacés 30 jours après le début de la saison en cours |

**Ce que la décision 5 casse, et ce qu'elle ne casse pas**
- Anciens plannings : rien. Les noms restent ; l'export du planning et les demandes figées n'utilisent que le nom.
- Temps de trajet de la saison quittée : les minutes restent, donc les conflits affichés sur l'ancien planning aussi. Les recalculer devient impossible, et l'écriture y est déjà refusée (saison archivée).
- Export des matchs d'une saison quittée : la colonne d'adresse du gymnase à domicile est vide (`MatchesExportDataProvider.php:215`).
- Doléances d'une saison quittée : l'onglet Sollicitation affiche « Pas d'email » pour tous (`CoachWishCampaignPresenter.php:86`). Limite écrite, aucun code.
- Contrôle de localisation d'un gymnase : muet sans position (`VenueGeoCheck.php:82-84`).
- Export de portabilité : la saison quittée y paraît sans contacts.
- « Préparer la saison suivante » ne lit jamais une saison quittée (`SeasonTransitionService.php:127-129`) : elle ne recopie jamais du vide.
- Graines et démonstration : les graines n'ont qu'une saison (`BcclSeeder.php:331-336`, `LoadTestClubSeeder.php:296-301`) ; la tâche de nuit suit la vraie date, pas l'horloge simulée d'un club de démonstration.
- Retrouver le numéro d'un coach parti : impossible après les 30 jours.

### A6. Migrations

| PR | Migration | Réversible ? | Remarque |
|---|---|---|---|
| 3 | Clés étrangères | oui | inchangé |
| 4 | Lignes de gymnase du planning de saison | oui (annexe, point 6) | inchangé |
| 7a | `coach` reprend ses cinq colonnes depuis `person` (jointure sur `person_id` et le club) ; s'annule si un coach n'a pas sa fiche ; clé, unicité, colonne `person_id` et table `person` supprimées | **oui** : le retour rejoue la conversion du lot 3, une fiche par coach (`Version20261122140000.php:44-58`) | Ce qui ne se reconstruit pas : le partage d'une fiche entre deux saisons (c'est la décision) et une fiche sans coach |
| 7b | `venue` reprend adresse et position depuis `place` ; `venue_travel_time` créée et remplie, une ligne par saison où les deux lieux ont un gymnase (jointure de `PlaceTravelTimeRepository.php:38-40`) ; `place_id`, `place_travel_time`, `place` supprimées | **oui**, même principe | Un lieu sans gymnase et ses temps disparaissent |
| 7c | aucune | — | Effet sur les données par la tâche de nuit, pas par une migration |
| 10 | Suppression de `team.is_active`, `venue.is_active`, de `plan_constraint` | **non** | Seule étape irréversible du lot, en dernier — voir annexe 2 : `plan_constraint` n'y est plus. |

- Les trois migrations du lot 3 restent dans la chaîne, non modifiées. En production : aller (coach vers fiche) puis retour (fiche vers coach), sans perte, la conversion du lot 3 étant sans fusion. Preuve : ligne 45 et copie de production n° 2 (colonnes d'identité, d'adresse et de trajet égales avant et après).
- **Base du fondateur, stack d'épreuve, décors de test** : convertis par la migration ordinaire (`make bootstrap`). Un coach présent dans deux saisons reçoit la même identité sur ses deux lignes. Les décors `tests/Fixtures/lot-4/`, `lot-7/`, `lot-9/` ne sont pas touchés : la chaîne les rejoue jusqu'aux nouvelles migrations.
- **Mise en production, deux passes** (à porter dans `docs/ops/deploy.md` par la dernière PR) : migrer jusqu'à l'avant-dernière migration ; `app:plans:capture-version-states` et son contrôle ; `app:plans:convert-period-rules` et son contrôle ; migrer la dernière.
- **Mesure de plus pour `link`** (lecture seule) : par club, coachs d'une saison quittée portant e-mail ou téléphone, gymnases d'une saison quittée portant une adresse. C'est ce que la première nuit effacera.

### A7. Parcours de bout en bout (complète le §9)

- **Corriger un contact dans une seule saison.** Mai 2027 : « Préparer la saison suivante » (permis dès le 1er mai, `SeasonTransitionService.php:136-141`). Dans 2027-2028, étape Coachs, l'e-mail de Camille est corrigé (`CoachesStep.tsx:147-155` ; le téléphone, après la PR 6). 2026-2027 garde l'ancien. Inverse : le recorriger. Variante : gymnase, son adresse.
- **Supprimer Paul.** Structure du club, onglet Personnes, corbeille, saison en cours. Sa ligne part, avec nom et contacts ; ses séances restent sans coach. « Charger » la version d'avant ne le ramène pas : on le recrée. Variantes : planning de saison, période ; saison suivante préparée, où Paul reste.
- **Saison quittée.** 14 août 2027, 03:00 : dans 2026-2027, Paul garde son nom, le Gymnase Nord le sien. Le gestionnaire qui choisit 2026-2027 dans le sélecteur de saison voit le bandeau, le planning, les noms. Inverse : aucun.
- **Décocher une équipe.** Wizard d'un planning, étape Équipes, case de U17F. Fenêtre : « 1 créneau réservé : retiré… », « 1 règle : en sommeil ». « Décocher ». Inverse : recocher (règles et passerelles reviennent, la réservation non) ; « Charger » la version d'avant (tout revient). Variantes : **réservée**, créneau libéré ; **libre**, pas de fenêtre ; **période**, mêmes gestes, le planning de saison ne change pas ; groupe réservé, la réservation part pour tout le groupe ; Membre, case non modifiable.
- **Reprendre les règles de la saison.** Wizard des vacances de février, étape Contraintes, bouton, fenêtre, « Reprendre ». Inverse : aucun pour le contenu des règles. Variantes : planning de saison, bouton absent ; règle de saison non validée, non reprise.

### A8. Textes qui changent, mot pour mot

| Où | Texte |
|---|---|
| Retirés du §9 | Tout le bloc « Effacement » ; « Refus `generation_in_progress`, suppression et effacement » devient « …, suppression » |
| Structure du club, saison quittée (bandeau) | « Saison terminée : les téléphones, les e-mails et les adresses ne sont plus conservés. » |
| Fenêtre « Décocher », titre | « Décocher {équipe} de ce planning ? » |
| Fenêtre, introduction | « Voici ce qui la concerne dans ce planning. » |
| Ligne réservation | « 1 créneau réservé : retiré, le créneau se libère. » / « {n} créneaux réservés : retirés, les créneaux se libèrent. » |
| Ligne réservation de groupe | « 1 réservation de groupe : retirée pour tout le groupe. » / « {n} réservations de groupe : retirées pour tout le groupe. » |
| Ligne règles | « 1 règle : en sommeil. » / « {n} règles : en sommeil. » |
| Ligne passerelles | « 1 passerelle : en sommeil. » / « {n} passerelles : en sommeil. » |
| Ligne groupes | « 1 groupe mutualisé : en sommeil. » / « {n} groupes mutualisés : en sommeil. » |
| Fenêtre, pied | « Règles, passerelles et groupes reviennent tels quels si vous la recochez. Vos autres plannings ne changent pas. » |
| Fenêtre, boutons | « Décocher » ; « Annuler » |
| Refus de réservation | « Cette équipe ne participe pas à ce planning : cochez-la avant de lui réserver un créneau. » |
| Étape Contraintes d'une période, bouton | « Reprendre les règles du planning de saison » |
| Fenêtre « Reprendre », titre | « Reprendre les règles du planning de saison ? » |
| Fenêtre « Reprendre », corps | « Les règles et les passerelles de ce planning sont remplacées par celles du planning de saison en vigueur. Ce que vous aviez modifié, éteint ou supprimé ici est perdu. Les fermetures et les règles propres à cette période restent. » |
| Fenêtre « Reprendre », bouton ; succès | « Reprendre » ; « Règles du planning de saison reprises. » |

### A9. ADR

**ADR-0006 est remplacé, pas amendé** : ses sept décisions tombent (fiche au club, clé composée vers la fiche, porte de lecture, fiche gardée sans rôle, réutilisation à la saison suivante, lieu au club, trajets au club). Statut « remplacé par ADR-0010 », corps gardé. **ADR-0010 « La saison dans sa bulle : la personne et le lieu appartiennent à la saison »** : créé par la PR 7a (personne, effacement), complété par la 7b (lieu, trajets) et la 7c (saison quittée). L'ADR « cocher dans un planning, supprimer dans la structure » de la PR 10 prend le numéro 0011. `adr-index.md` suit.

### A10. Points tranchés par l'avenant, contestables

1. **Retour au modèle de `main`, pas une fiche « de saison ».** Les colonnes reviennent sur `coach` et `venue`, `person` et `place` disparaissent : une table à part pour une seule ligne n'a plus de raison. Exemple : Paul, coach en 2026-2027 et 2027-2028, a deux lignes de coach, chacune avec son nom et son 06. Coût : une cinquantaine de fichiers de code et de test adaptés mécaniquement par PR.
2. **Les migrations du lot 3 ne sont pas retirées ; on avance.** Exemple : en production, les coachs passent en fiches puis reviennent, à l'identique ; votre base, déjà au schéma du lot, se convertit par la même migration.
3. **Les temps de trajet redeviennent ceux de la saison, entre deux gymnases, recopiés par « Préparer la saison suivante ».** Exemple : Nord–Sud vaut 12 minutes en 2026-2027 ; recopié en 2027-2028 ; corrigé à 15 là, il reste 12 en 2026-2027.
4. **Entre mai et juillet, deux saisons se tiennent à jour à la main.** Exemple : saison suivante préparée le 5 mai ; l'e-mail de Camille corrigé le 10 juin dans la saison en cours n'est pas dans la suivante.
5. **Moment de la décision 5 : 30 jours après le début de la saison en cours, à 03:00, par la tâche de nuit qui purge déjà les vieilles saisons.** Exemple : 2027-2028 commence le 15 juillet 2027 ; le 14 août à 03:00, dans 2026-2027, Paul garde son nom et perd son 06 et son e-mail, le Gymnase Nord garde son nom et perd adresse et position. Ni à « Préparer la saison suivante » (en mai, la saison en cours envoie encore des mails aux coachs), ni la nuit même de la bascule (même grâce que la purge, `PurgeSeasonsCommand.php:120-127`). Un club qui ne prépare pas de saison suivante n'est jamais vidé.
6. **La commande d'effacement désigne chaque ligne.** Exemple : Camille a une ligne en 2026-2027 et une en 2027-2028 ; le support passe les deux identifiants ; s'il n'en passe qu'un, la commande nomme l'autre et ne l'efface pas (elle peut être une homonyme).
7. **Décocher retire la réservation d'un groupe pour tout le groupe.** Exemple : U11M1 et U11M2 réservées ensemble le mercredi à 17:00 ; U11M2 décochée de février : la réservation part pour les deux, le groupe reste, en sommeil. Raison : une réservation de groupe amputée d'un membre donne au moteur une sur-capacité sans cause visible (`backend/src/Deletion/SharedBlockReservationPruneStep.php:13-20`). **Remplacé : voir annexe 2, C4.**
8. **Une séance verrouillée d'une équipe décochée ne part plus au moteur.** Exemple : U17F verrouillée le jeudi à 19:00 puis décochée : à la génération suivante elle n'a plus cette séance ; recochée avant de régénérer, le verrou vaut encore. **Précisé : voir annexe 2, C1 et C2 (la séance est retirée au décochage).**
9. **Pas de fenêtre si rien ne concerne l'équipe ; pas de fenêtre pour un gymnase.** Exemple : U9, sans réservation ni règle, se décoche d'un clic. Un gymnase décoché garde ses réservations en sommeil, comme aujourd'hui.
10. **Réserver un créneau pour une équipe décochée est refusé.** Exemple : U17F décochée de février, « Réserver » le mardi à 18:00 pour elle : refus, avec le texte du A8.
11. **« Reprendre » remplace règles et passerelles, depuis le planning de saison en vigueur.** Exemple : « SM1 pas avant 20:30 » passée à 21:00 dans février revient à 20:30 ; « U15 pas le mercredi », validée en saison depuis, arrive ; une règle de saison saisie mais pas validée n'arrive pas ; la fermeture du Gymnase Nord reste.
12. **Supprimer `plan_constraint` dans le lot coûte une mise en production en deux passes.** Exemple : sans cela, la migration supprimerait la table avant que la conversion ait lu les coches des périodes existantes. **Caduc : voir annexe 2, réponse 3.**
13. **PR 6 sans `/security-review`.** Exemple : Léa, Membre, lit déjà le 06 de Paul par l'API ; la PR ne fait que l'afficher.
14. **D-11 : retrait de documentation seul**, en PR 10. Le champ n'existe plus ; `duplications-de-verite.md` reste au dépôt (doctrine), sans ligne ouverte, et sort de la liste des fichiers de détail de la roadmap.
15. **Le geste « Reprendre » entre dans la PR 8b**, pour ne pas ajouter une seizième PR.

### A11. Questions au fondateur

| # | Question | Recommandation | Exemple |
|---|---|---|---|
| 1 | « Aucun export des contacts » vise-t-il aussi l'export de portabilité du club (le fichier JSON de toutes les données, réservé au gestionnaire) ? Il contient déjà e-mail et téléphone des coachs | Non : le laisser. C'est le droit du club de reprendre ses données, pas une liste de contacts | Vous cliquez « Exporter les données du club » : le fichier contient la ligne de Paul avec son 06. Si oui, ces deux colonnes en sortent, et la PR 6 passe sous `/security-review` |
| 2 | À la mise en production, les saisons déjà quittées de tous les clubs perdent-elles leurs contacts et adresses dès la première nuit ? | Oui, même règle pour tous ; `link` compte avant, et vous lisez le compte | Un club passé en 2026-2027 en juillet : sa saison 2025-2026 garde les noms, perd les 06 |

### A12. Checklist, ce qui change

- **Zones** : inchangées (`backend/`, `frontend/`, `docs/`, `specs/`, `ci.yml`). `engine/` : aucun fichier.
- **Autorisés, en plus** : `backend/src/Command`, `backend/src/Export`, `backend/src/EventListener`, `backend/src/AdminJob` (lecture), `frontend/src/features/coach-wishes`.
- **Interdits, modifiés** : `Entity/PlanConstraint.php` et sa table sortent de la liste (PR 10). Restent interdits : les trois migrations du lot 3, `tests/Fixtures/lot-4/`, `lot-7/`, `lot-9/`, le contrat et ses trois tests de schéma. Voir annexe 2 : `Entity/PlanConstraint.php` et sa table restent interdits.
- **Aucun refactoring hors périmètre** : confirmé. Non touchés : `PersonIdentity`, les textes des mails aux coachs, la boîte aux lettres de démonstration, la règle de remplacement de `PersonEraser`, la purge des saisons.
- **Axes §7.1 et NR** : *isolation* (45, 48, 50, 52, 54) ; *chaîne de génération* (47, 54) ; *sens des contraintes* (51, 53) ; *cycle des plans* (43, 53, 54). Bloquants neufs, `ci.yml` et `blocking-tests.md` dans la même PR : lignes 48 et 50. Bloquants adaptés : `PersonErasureLeavesNoTraceTest`, `VenueTravelTimePayloadParityTest`. Bloquant retiré avec son objet : `PersonPlaceTenantIsolationTest`. Non bloquants : `CoachContactsNeverExportedTest`, `UncheckTeamDialog.test.tsx`, les cas ajoutés à `PlanRulesApiTest` et `PlanLinesApiTest`. Les quatre bloquants neufs du §12 deviennent cinq : 11, 12, 15, 48, 50 (27 retirée).
- **Tests d'abus** : lignes 24b, 44, 48, 50, 52, 54.
- **`/security-review`** : PR 2 (courte), 3, 4, 7a, 7b, 7c, 8b, 8c, 8d (courte). Non : 1, 5, 6, 8a, 9, 10.
- **Behat touchés, en plus** : `preparer-la-saison-suivante-reprend-la-structure.feature`, `supprimer-emporte-ce-qui-en-depend.feature`, `effacer-une-personne-efface-tout.feature`, `charger-une-version-ramene-son-etat.feature`, `chaque-planning-vit-dans-sa-bulle.feature`, `un-membre-lit-le-gestionnaire-ecrit.feature` ; neuf : `une-saison-quittee-ne-garde-que-les-noms.feature`. Contextes qui écrivent une fiche ou un lieu : `SeasonTransitionContext`, `DeletionCascadeContext`, `LoadVersionContext`, `PersonErasureContext`, `PeriodOverlayContext`, `CoachLateRelayContext`, `PlacedPersonConflictContext`.
- **Playwright touchés, en plus** : `member-read-only.spec.ts`, `wizard-plan.spec.ts`, `structure-du-club.spec.ts`. Aucun spec ne lit une fiche ou un lieu.
- **Plafonds**, estimations non mesurées, en plus de celles du §12 : backend +40 s, Behat +35 s (lignes 51 et 53 appellent le moteur), e2e +10 s, front +2 s. Si Behat déborde : la ligne 53 garde deux exemples, la ligne 51 perd sa génération (le cas passe dans `PlanRulesApiTest`).
- **Documentation, en plus** : `docs/architecture/adr-0006-person-role-place-at-club.md`, ADR-0010 neuf, `adr-index.md`, `docs/security/rgpd.md` (fiche de personne, rétention des contacts), `docs/security/rls.md`, `backend/docs/TENANT.md`, `backend/docs/commands.md`, `backend/docs/backend-inventory.md`, `backend/docs/geo-api.md`, `backend/AGENTS.md`, `docs/glossary.md`, `docs/testing/blocking-tests.md`, `docs/testing/test-coverage-map.md`, `specs/evolution/conception-cible.md` (§3, §9, §13), `specs/evolution/lot-conception-3-personnes-et-lieux.md` (renvoi à l'ADR-0010), `specs/evolution/lot-conception-10-entrees-sorties-envois-signalements.md` (il cite `PersonDirectory` : à relire), `specs/evolution/roadmap.md:39-40`, `specs/evolution/duplications-de-verite.md:55`, `docs/ops/deploy.md` (deux passes), `specs/courantes/etat-des-lieux.md`.
- **Limites du §11 modifiées** : la 2 est remplacée par la PR 8d ; la 8 par le geste « Reprendre » (en bloc, pas règle par règle) ; la 9 tombe. Limites neuves : point 4 du A10 ; « Pas d'email » partout dans une saison quittée ; un club de démonstration sous horloge simulée n'est vidé qu'à la vraie date.
- **Hors périmètre, liste du §13 modifiée** : sortent « le choix d'une personne connue » (sans objet), « reprendre les règles de la saison » et « la suppression de `plan_constraint` » (dans le lot). Reste hors périmètre : toute liste de contacts à exporter ; une fenêtre pour un gymnase décoché ; cacher « Pas d'email » dans une saison quittée. Voir annexe 2 : `plan_constraint` reste hors du lot.
- **Retour au fondateur si** : une référence de demande au moteur existante change en PR 7b ou 8d ; l'aller-retour de la ligne 45 n'est pas égal ; votre base : accord avant d'y jouer les migrations 7a et 7b ; le compte de la question 2 ; `BubbleRulesConversionTest` ne peut plus jouer sans la table. Voir annexe 2 : `BubbleRulesConversionTest` n'est plus concerné.
- **Non vérifié** : jusqu'à quelle migration montent `PersonConversionMigrationTest`, `PlaceConversionMigrationTest` et `TravelTimeConversionMigrationTest` ; comment `BubbleRulesConversionTest` construit son décor ; la signature de `ReservationGroupOccupancy::reservationsOnGroupCompleteCases` et sa lecture bornée à un plan ; ce que fait aujourd'hui la demande d'une réservation dont l'équipe est hors de la liste des équipes (limite 11 du plan) ; que `InForce::rows` rend les lignes vivantes pour `Coach` (`InForce.php` non lu) ; que les projections de trajet à l'extérieur de l'export des matchs ne lisent pas la position de nos gymnases ; les écrans d'une saison quittée (alertes d'adresse manquante) ; les valeurs de `AuditAction` ; le coût en secondes de chaque ligne.

### A13. Recommandation

**GO pour la passe de `smith` sur l'avenant, puis pour la validation du fondateur.** Les PR 1 à 5 ne dépendent d'aucune des deux questions. La question 1 décide du test de la ligne 24b et du passage de la PR 6 sous `/security-review` ; la question 2 décide de la procédure de mise en production, pas du code.

**Laissé hors périmètre, volontairement** : retrouver une personne d'une saison à l'autre, fusionner des homonymes, une fenêtre d'impact pour un gymnase décoché, le retrait de la commande de conversion après la mise en production.

---

# Annexe 2 · Contre-revue de smith sur l'avenant (2026-11-30) et réponses du fondateur — fait foi sur l'avenant

## Réponses du fondateur (2026-11-30)
1. L'export de portabilité du club (`GET /api/club/export`, gestionnaire seul) reste tel quel, contacts compris : ce n'est pas une liste de contacts. La PR 6 reste sans `/security-review`.
2. À la mise en production, les saisons déjà quittées de tous les clubs perdent contacts et adresses dès la première nuit ; `link` compte avant (comptes seulement, démo exclue), le fondateur lit le compte avant le déploiement.
3. La suppression de la table `plan_constraint` sort du lot : elle se fait à la première version publiée après le déploiement du lot (retour au §13 de la v4). Raison (smith B1) : `scripts/remote-deploy.sh:82` joue toutes les migrations d'un coup ; la garde d'annulation arrêterait le déploiement au milieu. La ligne de roadmap (d) s'ouvre donc, datée, avec cette raison. Le retrait de D-11 reste en PR 10.
4. Les restes de classe A des lots livrés (liste ci-dessous) entrent dans le lot, en une ou deux PR « Restes » après la PR 10 (morpheus les découpe au moment venu ; chaque reste qui change un comportement a sa ligne au brief de tank).
5. Cinq lignes de roadmap s'ouvrent (GO fondateur 2026-11-30), chacune avec son exemple :
   - règles par compétition : jours, heures, durée, échauffement (le plan du lot 7, E1/E2/E11 et `:685`, renvoie à une ligne qui n'existait pas) ;
   - un club qui ne renouvelle pas garde son offre sans limite ; la conception (§7) dit qu'il retombe en Découverte (plan du lot 8 `:299`) ;
   - aucun écran ne montre l'écart d'un planning de vacances à son planning de saison (plan du lot 5 `:597`, `:607`, `:651`) ;
   - le message « à revoir » ne dit pas ce qui a changé (bulle `:465`) ;
   - l'entente et les mutualisations ne suivent pas à la saison suivante (plan du lot 5 `:319`).
   Et la ligne (d) du point 3. Les lignes (a) et (c) de la v4 ne s'ouvrent pas : (a) sans objet, (c) devenue la PR 8d.

## Arbitrages de l'orchestrateur sur la contre-revue (contestables)
- **C4 (remplace A10.7)** : décocher une équipe d'un groupe ne retire que SA réservation ; le groupe continue tant qu'il garde au moins deux membres cochés (`ScheduleConstraintBuilder.php:1313-1325`), sinon il est en sommeil. Texte de la fenêtre selon le cas : « sort du groupe » ou « groupe en sommeil ». Exemple : U11M1 et U11M2 réservées ensemble mercredi 17:00 ; U11M2 décochée de février : seule U11M2 perd son créneau.
- **C1, C2 (précise A10.8)** : une séance verrouillée d'une équipe décochée est annoncée par la fenêtre (clé `plan_team_locked_session`) et RETIRÉE au décochage, comme une réservation. Texte : « 1 séance verrouillée (jeudi 19:00) : elle sera retirée. » `OrphanPinGuard.php:204-214` entre dans la carte A5 : aucun verrou d'équipe décochée ne reste, donc aucun refus de génération ; ligne au brief (54) : « équipe décochée avec verrou : la génération passe ».
- **C3** : le refus de réserver pour une équipe décochée va dans la garde commune `ReservationGroupOccupancy` (appelée par l'import du parc, `ParcImportExecutor.php:687`) et couvre `GroupReservationController.php:202`, `ReservationStateProcessor.php:148` et `:218`. Les réservations existantes d'équipes décochées en période : `link` les compte ; la demande filtre les réservations d'une équipe décochée (`ScheduleConstraintBuilder.php:1101-1104`). `PlanBirth::copyAll` (`:173-180`) ne recopie pas une réservation d'équipe décochée. Lignes au brief (54).
- **C5** : `ContractSchemaTest` et `ValidateAssignmentsContractSchemaTest` s'adaptent MÉCANIQUEMENT en 7a et 7b (`new Coach`, `new Venue`) ; le contrat lui-même reste interdit.
- **C6** : carte A5 complétée : `ErasedClubPurger.php:108-121`, `SeasonDataPurger.php:96-98` (ordre `FamilyCatalog`, `venue_travel_time` avant `venue`), `PurgeCompletenessTest` au brief ; `VenueTravelTimeResource` ; `VenueGeoChangeTravelRecomputeTest` adapté (le recalcul ne vise que sa saison), ligne 47.
- **C7** : le bandeau de la saison quittée ne s'affiche qu'une fois l'effacement fait ; captures « jour 10 / jour 31 ».
- **C8** : brief complété — ligne 53 : variantes « séance verrouillée » et « groupe à trois » ; ligne 51 : passerelles reprises, règle supprimée dans février qui revient par « Reprendre » ; ligne 49 : `--no-grace` efface aussitôt.
- **Mineurs retenus** : `PUT participates:false` qui retire réservations ou verrous exige le jeton d'alerte vue de l'E4 (un script doit avoir lu la liste) ; migrations de 7a et 7b nommées après `Version20261212120000` et ajoutées à `LOT_MIGRATIONS` ; `docs/security/rgpd.md` dit que les sauvegardes nocturnes gardent les contacts effacés pendant leur durée de conservation ; A7 : un club qui prépare sa saison suivante en octobre perd les contacts de la saison quittée dès la nuit suivante.

## Restes de classe A entrant dans le lot (relevé du 2026-11-29 ; plans dans `specs/evolution/`)
- L1:442 — `SeasonStateProcessor`, `SeasonInput`, `input:` de `SeasonResource` morts (`SeasonResource.php:26`).
- L3:147 — `DeleteByFieldStep::$clubScoped` sans appelant à faux (`DeleteByFieldStep.php:26`, `:62`).
- PR 3 — `PlanBirth.php:432` : `EXISTS (venue)` devenu code mort (la clé refuse un gymnase absent).
- PR 3 — `ScheduleExportDataProvider.php:286` : branche devenue défensive (l'état qu'elle traite est refusé par la base).
- PR 3 — `BaseContext::purgeRowsReferencing` recopie la liste des colonnes de la migration `Version20261213120000` : à lire du catalogue `#[RefersTo]` plutôt.
- PR 3 (antérieur) — `ConstraintStateProcessor.php:130`, `:187` écrivent `scopeTargetId` sans vérifier que la cible est du club.
- PR 3 (antérieur, à confirmer voulu) — `FixtureStateProcessor.php:158`, `:247` acceptent tout `venueId` pour un match à l'extérieur.
- L1:417 — `ConflictMailReceipt.coachId` et `CoachWishToken.coachId` partent en cascade sans être annoncés dans la fenêtre de suppression.
- PR 2 — défauts visuels mineurs de la fenêtre de suppression : bouton destructif désactivé peu lisible ; niveau grisé d'une équipe engagée peu distinct ; boutons de défilement qui recouvrent des actions.
- L3:159-161 — `PersonDirectory` optionnel dans cinq classes (sans objet après 7a : à vérifier qu'il disparaît).
- PR 7b — le docblock de `VenueTravelTimeAutofillCacheTest` raconte l'ancien seed et le test retiré « au lot 3 (PR 4) » alors que `venue.latitude/longitude` existent de nouveau : à réécrire au présent.
- PR 7b (relecture de sécurité, confiance moyenne) — un `PUT` de temps de trajet écrit la saison des gymnases, pas forcément celle de la requête ; la garde d'archivage (`SeasonAccessGuard::assertWritable`) lit la saison de la requête (`VenueTravelTimeStateProcessor::process`) : vérifier qu'il ne peut pas déplacer un temps vers les gymnases d'une saison ARCHIVÉE du même club (garde sur la saison cible), test à écrire.
- L5:262 — `NoNullPlanBranchTest` scrute encore `StructureAnchor` disparu.
- L5:308 — front mort `OverlaysExistError` (`api.ts:1141`, `queries.ts:696`).
- L5:323 — 409 « Rouvrez-le avant de régénérer » (`GenerateScheduleController.php:95`) → « Retravaillez-le ».
- B:109 — le bandeau propose « Régénérer », refusé par le serveur.
- B:110 — en démo, la pastille Horloge chevauche la pastille Démo.
- B:106, B:108 — groupe mutualisé et occupation ne comptent pas seuls comme « touché » ; coach touché sans séance affiche « aucune séance » sans dire pourquoi.
- B:82 — « Seule cette version sera conservée… » à côté de la phrase rassurante (`ValidateDialog.tsx:181`).
- B:80, B:81 — `cold_changed_at` à la seconde ; bandeau F21 long.
- B:124 — `PlanBirth::copyAll` ne vide pas le cache des plannings.
- B:176 — `epreuve-up` ne reconstruit pas l'image frontend.
- L5:308 — dialogue « Valider ces modifications » : « Rien ne change » alors que du froid attend ; focus initial ; liste d'incohérences sans plafond.
- L5:308, L5:274 — trous de tests : `coachChanges` de `validate-impact` ; « plannings gardés sans froid changé » ; « le premier lien équipe-coach tient la séance ».
- L5:262, L5:290 — contrôle « génération en cours » de `LoadVersionController` et `rework` hors du verrou de saison.
- L5:290 — écriture en console : `cache.schedule` périmé (`CacheInvalidationListener` à `kernel.terminate`).
- L5:245, L9:218 — tests instables : `ClubActivityTraceTest` (minuit Paris) ; `plan-de-periode-en-overlay.feature:46`.
- L5:290, L9:217, L9:534 — `member-read-only.spec.ts` jamais joué ; rendu Membre de l'encart de trajet non capturé.
- (a) *Décision du fondateur, 2026-12-01.* Les jetons `DeletionImpactCounter::forSlot` et `build()` (équipe, gymnase, coach) n'engagent que des nombres ; ils doivent engager les éléments, sur le patron de `forCalendarEntry` (PR 9). Exemple : la suppression d'une équipe annonce « 1 réservation (mardi 18h) » ; la réservation est remplacée par une autre (jeudi 19h) avant la confirmation ; l'ancien jeton ne doit plus confirmer.
- (b) Un test de `PlanningToolbar` qui prouve que `onDelete` n'est appelé qu'après la confirmation (`PlanningToolbar.tsx:285-290`).
- L7:192 = P4-618 (1)(2) — trois lecteurs de types de conflit exemptés (`ConflictTypeListParityTest.php:62-65`) ; docblock `conflictResolution.ts:37` vers `FAMILY_EXTRA` disparu.
- P4-618 (3)(4), L7:174 — vues enregistrées saison courante seule ; clés de tableau en clair dans les empreintes. P4-618 (5) déjà levé (`Lot7MigrationChainTest.php`) : la ligne se met à jour, et quitte la roadmap quand tout est levé.
- L7:278 — `CompetitionRegistry::engage()` (`:107`) 500 → 422.
- L7:359 — `Fixture::$competitionId` `?string` + `@phpstan-ignore` alors que NOT NULL.
- L7:362 — `FbiDivisionSignature::isFriendlyCode` ne reconnaît pas « Amicaux ».
- L7:425 — `HandPlaced::is` N+1.
- L7:431, L7:693 — « Rendre au système » déborde (`PlacementPanel.tsx` ~411).
- L7:697, L7:694 — bandeau de repli de ligue persistant ; badge « nouveau conflit » une fois.
- L7:785-786 — §15 vide du plan du lot 7.
- L9:231 — `MatchConstraintRepository::findClubScopedForClubSeason` sans appelant.
- L9:230 — aucun test à deux saisons portant des règles de match.
- L9:529 — `matchDay`/`forcedVenueId` ignorés en silence à l'API.
- L9:532 — aucun texte ne dit qu'un plan de vacances commencé garde sa règle de trajet ; le Récap n'annonce pas un trajet « Ignorée ».
- L4:220 — naissance d'un plan sur une saison sans plan de saison tolérée.
- L1:740, L1:742 — messages de bord (démo avant le 1er mai ; club sans équipe, règle de groupe par l'API).
- L8:146 — console démo : « aujourd'hui » sur l'horloge réelle.
- L8:302, L8:303 — baisser un palier sous le nombre d'équipes sans avertissement ; « Charger » au-dessus du palier sans prévenir.
- PR 4 — `PlanComposition::uncheckedOf` et `noneChecked` lisent un gymnase sans ligne coché : les aligner sur la doctrine du docblock (une ligne manque, on lève), ou écrire la limite dans le docblock, avec les décors sans lignes.
- PR 5 — `frontend/src/features/wizard/api.ts:299`, `:310` : un `maxSessionsPerDay` déclaré à vérifier (`TeamPeriodOverride`, `TeamPeriodOverridePayload`).
- PR 5 — `backend/tests/CrossStack/TsFieldsMatchOpenApiSchemaTest.php:33` : le docblock cite encore « `planning/Team` » (code de test, hors de la passe de doc).
- PR 6 — **OBLIGATOIRE avant la PR finale** : régénérer la référence visuelle « wizard coachs » (`visual-reference.spec.ts`), une seule fois après les PR 8a et 8b ; elle est rouge depuis le bandeau du Wizard sur deux lignes.
- PR 6 — les boutons de défilement flottants du Wizard recouvrent « Ajouter l'équipe » à 768 (déjà connu).
- PR 8b1 — les boutons flottants de défilement recouvrent le bord des actions (antérieur, `WizardLayout.tsx:94`) ; libellés de Select tronqués dans la ligne d'édition d'une règle (antérieur) ; case grisée « état des équipes inconnu » sans raison ; le cas `readOnlyLinks=true` de `TeamLinksModal.test.tsx` n'a plus d'appelant.
- PR 8a — contrôle visuel : fond atténué d'une ligne décochée en retrait des bords ; atténuation discrète d'un gymnase décoché en saison ; identité d'un gymnase en période d'aspect modifiable ; « Réessayer » sans apparence de bouton ; barré lourd du gymnase désactivé en période ; nom du gymnase répété en période ; lignes éditables pendant un échec de lecture en saison ; deux paragraphes empilés avant la liste en période ; à 1024 « Ajouter l'équipe » sous les boutons flottants de défilement ; pastille « Démo » recouverte par « Horloge » ; boutons `size-8` (32 px) de corbeille et « Liens », antérieurs ; lignes sans rang (seau « Autres ») : l'en-tête réserve la place des flèches.
- PR 7a — `PersonEraser::sameNameCoachIds` ne signale pas une ligne d'une autre saison dont le nom a été corrigé entre-temps ; signaler aussi les lignes qui partagent l'e-mail ou le téléphone d'une ligne désignée (relecture de sécurité, confiance moyenne ; limite écrite dans `docs/security/rgpd.md`).
- PR 7a — le motif de nom de `PersonEraser` réécrit aussi le texte des versions figées et des diagnostics pour un homonyme non désigné (perte de texte, pas une fuite).
- PR 4 — `PlanComposition::uncheckedOf` et `noneChecked` : borne `club_id` explicite à ajouter (relecture de sécurité).
- PR 4 — `backend/docs/generation-flow.md:133` : titre « Équipes actives » à relire ; `specs/courantes/etat-des-lieux.md:60` cite `PlanConstraint` parmi les lignes portées par le plan, à vérifier.
- Documents à recaler (déjà levés dans le code) : `lot-conception-decoupage.md:404` (« §7.2 ») ; P4-618 (5) ; L9:215 ; consigne c du lot 2 ; bulle `TouchedPlans`.
Hors lot (gardés ailleurs) : L2:397 (lot 10, `ImportGate`) ; L8:98 (geste de mise en production) ; L9:270-271 (mesures faites le 2026-11-29).
