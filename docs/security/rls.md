# PostgreSQL RLS — architecture effective

> Status: **ACTIVE** since migration `Version20260703120000` (audit SEC-03, série sécurité PR-C).
> Design détaillé : `backend/docs/RLS.md` · couche applicative : `backend/docs/TENANT.md`.

## Ce qui tourne

- **Connexion runtime = `amateo_app`** (`DATABASE_URL`) : NOSUPERUSER, DML only. **Toute table portant une colonne `club_id`** porte `ENABLE` + `FORCE ROW LEVEL SECURITY` et une policy `tenant_isolation FOR ALL TO amateo_app` (pas de compte figé ici — chaque nouvelle table tenant hérite du motif via la migration ; un décompte périmerait) :
  `USING/WITH CHECK (club_id = NULLIF(current_setting('app.club_id', true), '')::uuid)` — GUC absent → **0 ligne, pas d'erreur** (fail-closed).
- **GUC `app.club_id`** posé par `App\Service\TenantConnectionContext` via `SELECT set_config('app.club_id', ?, false)` (session-scoped, paramétré). Le `SET LOCAL` historique hors transaction était un no-op — ne pas y revenir.
- **Qui pose le GUC** :
  | Contexte | Où |
  |---|---|
  | Requête HTTP | `TenantFilterListener` (clear en début de requête, set après résolution du club) |
  | Register (anonyme) | `AuthController` dans les closures `wrapInTransaction`, dès que le club est connu ; `clear()` en `finally` |
  | Worker messenger | `GenerateScheduleHandler` / `ExportPdfHandler` : `setClubId($message->getClubId())` en 1re instruction, `clear()` en `finally` (le message porte le `clubId`) |
  | Seed dev/démo | `BcclSeeder` (`app:bccl:seed`/`app:demo:seed`, garde superuser explicite — tournent en admin de toute façon, pas de fixtures Doctrine) |
  | **Page publique doléances (anonyme, #10)** | `PublicCoachWishController` : `setClubId()` depuis le `club_id` porté par le `CoachWishToken`, dès qu'il est résolu ; `clear()` en `finally`. Route `PUBLIC_ACCESS` — **aucun JWT**, le token EST le porteur du tenant |
  | **Page publique invitation (anonyme, P4-299)** | `PublicInvitationController` : `setClubId()` depuis le `club_id` porté par la `ClubInvitation` résolue par jeton (hashé), relâché en `finally`. Route `PUBLIC_ACCESS` — **aucun JWT**, le jeton EST le porteur du tenant ; l'acceptation CONNECTÉE (`/api/invitations/{token}/accept`) résout le jeton via `runWithoutTenant` même sous le GUC d'un autre club |

## Exceptions au modèle — les quatre tables qui ne suivent pas le motif

Le motif normal est une policy unique `tenant_isolation FOR ALL`. Quatre tables s'en écartent, **chacune pour une raison structurelle**. Toute nouvelle exception doit être justifiée ICI.

- **`club_user` — `SELECT` HYBRIDE** (SEC-12 soldé, `Version20260804120000`) : `club_user_read USING (NULLIF(current_setting('app.club_id', true), '') IS NULL OR club_id = NULLIF(...)::uuid)` — **ouvert seulement hors contexte tenant** (GUC absent ou vidé par `clear()`), scopé au canon dès qu'il est posé. Le tenant est **bootstrappé** depuis les memberships (listener, register, `/api/me`) avant qu'aucun club ne soit connu → la branche ouverte couvre ce moment-là, et rien d'autre. ⚠ Le prédicat passe par `NULLIF`, pas par un `IS NULL` nu : `TenantConnectionContext::clear()` pose la **chaîne vide**, jamais NULL — un `current_setting(...) IS NULL` serait faux après tout `clear()` et `''::uuid` planterait en 22P02. Écritures tenant-scopées. Les lectures cross-tenant **légitimes** faites GUC posé (liste des clubs d'un user multi-club `ClubStateProvider`, export RGPD, effacement de compte) passent par **`TenantConnectionContext::runWithoutTenant()`** — clear, requête, restauration en `finally` : l'ouverture est un geste explicite et greppable, plus un état permanent.
- **`coach_wish_token` — RLS HYBRIDE** (#10, `Version20260726100000` ; SELECT scopé par `Version20260804120000`, même prédicat hybride que `club_user`) : `SELECT` ouvert **hors contexte tenant seulement**, écritures tenant (`tenant_isolation_{insert,update,delete}`). Raison de la branche ouverte : la page publique `/api/coach-wishes/public/{token}` n'a **pas de JWT** — il faut lire le token pour découvrir le `club_id` qui posera le GUC ; à cet instant le GUC est vide (le listener a fait `clear()`), la branche ouverte s'applique, puis le contrôleur pose le GUC et la table redevient étanche pour le reste de la requête. Défenses complémentaires : la campagne qui expose les tokens est **management-only** (SEC-07) et sous RLS tenant complète ; le token est un secret de 32 octets, sans endpoint de listing, avec un **404 byte-identique** pour l'inconnu comme le malformé.
- **`club_invitation` — RLS HYBRIDE** (P4-299, `Version20261006120000` ; même prédicat hybride que `club_user`/`coach_wish_token`) : `SELECT` ouvert **hors contexte tenant seulement** (`club_invitation_read`), écritures tenant (`tenant_isolation_{insert,update,delete}`). Raison de la branche ouverte : la page publique `/api/invitations/public/{token}` n'a **pas de JWT** — il faut lire le jeton pour découvrir le `club_id` qui posera le GUC ; l'acceptation CONNECTÉE lit aussi le jeton **sous le GUC d'un AUTRE club** (le compte invité peut être membre ailleurs) via `runWithoutTenant`. Seul le **sha256** du jeton vit en base (patron `EmailVerifier`), secret de 32 octets sans endpoint de listing, **404 byte-identique** pour l'inconnu / malformé / expiré / révoqué. Le listing management (`GET /api/invitations`) est sous RLS tenant complète (GUC posé). Rôle `amateo_read` : SELECT colonne par colonne **sauf `token_hash`** (patron `coach_wish_token.token`).
- **`audit_log` — policies scindées** : `SELECT` tenant, `INSERT WITH CHECK (club_id IS NULL OR <tenant>)` (les actions hors club sont journalisables), et **aucune policy `UPDATE` ni `DELETE`**. L'immuabilité du journal est tenue par la **base**, pas par le code. La purge à 12 mois passe par la connexion `admin`.

> **La PORTÉE des policies est gardée** (SEC-12, `RlsIsolationTest::testEveryPolicyOnClubIdTablesIsTenantScoped`, phase1). En plus de `rls_enabled`/`rls_forced`/`policies > 0`, chaque policy **permissive** des tables **portant une colonne `club_id`** est comparée par **égalité stricte** au prédicat canonique lu à l'exécution sur `team.tenant_isolation` (pas de chaîne en dur — PostgreSQL reformate les prédicats). Un `USING (true)` posé par erreur (le chemin probable : copier-coller d'une vieille migration) **fait rougir le gate bloquant** en nommant `table.policy (cmd)`. La garde suit exactement l'énumération par colonne `club_id` : il ne reste que `constraint_conflict` (résiduel assumé, cf. §Caveats) hors de portée. Les seuls écarts tolérés sont **des dérogations de FORME composées du canon runtime**, indexées sur `table.policyname.cmd` (une policy au nom inattendu échoue même sur une paire connue) : le SELECT hybride de `club_user`/`coach_wish_token`/`club_invitation` (`(NULLIF(...) IS NULL) OR <canon>` — le sous-prédicat `NULLIF` est **extrait du canon**, pas réécrit) et l'INSERT d'`audit_log` (`club_id IS NULL OR <canon>`). La liste est **bidirectionnelle** : une dérogation devenue inutile fait elle aussi rougir (« périmée — retirer l'entrée »). Les policies destinées au rôle `{amateo_owner}` prennent une branche **par rôle** (P5-7), avant le canon : elles doivent être exactement `admin_all` `ALL/true/true` permissive, et chaque table FORCE RLS doit en porter **exactement une** (présence imposée post-boucle — une migration future qui l'oublie rougit en nommant la table).
>
> **Les deux couches tiennent partout (SEC-12).** GUC posé, `club_user` et `coach_wish_token` sont étanches au niveau base comme les autres : une requête native ou un `createQuery` filtre désactivé ne fuiterait plus que dans la fenêtre pré-GUC (où il n'y a par construction aucun tenant à protéger — et où le code filtre par `user_id`/token). Comportement gardé par `testClubUserSelectIsTenantScopedOnceGucIsSet`, `testRunWithoutTenantSeesAcrossClubsThenRestoresGuc`, `testFindActiveClubIdsStaysCrossClubWithGucSet` et `testClubUserRemainsReadableWithoutGuc` (le bootstrap pré-GUC, inchangé). Ce que le test de portée n'assure pas : la justesse *sémantique* du canon (portée par les tests comportementaux) ni un prédicat équivalent écrit autrement (échoue volontairement — fail-noisy).

## `club_subscription` — le motif normal, mais le rôle applicatif ne l'écrit jamais

`club_subscription` (l'abonnement d'un club, une ligne par club et par saison ; `Version20261123120000`)
porte le motif normal (`ENABLE` + `FORCE`, `tenant_isolation`, `admin_all`, `readonly_tenant` + `GRANT SELECT`
à `amateo_read`) avec une différence : **`INSERT` et `UPDATE` sont RETIRÉS au rôle applicatif**, qui garde
`SELECT` et `DELETE` (l'effacement du club emporte les lignes, `ErasedClubPurger`). **Seule la connexion
propriétaire (`admin`) écrit une ligne**, par un écrivain unique : `ClubSubscriptionWriter`, qui ne laisse
aucun appelant choisir la connexion.

**Pourquoi** : l'offre d'un club donne des droits (cap d'équipes, crédits, bascule de saison). Une policy
tenant seule laisserait une requête applicative du club s'attribuer l'offre qu'elle veut sur SA ligne ; la
base ne l'accepte donc pas, quelle que soit la couche applicative. Le `REVOKE` est nécessaire parce que
l'`ALTER DEFAULT PRIVILEGES` de `Version20260703120000` confère `INSERT`/`UPDATE` au rôle applicatif sur toute
table neuve, et qu'un `GRANT` restreint ne les retire pas (même patron que `Version20260828170000`).
Gardé par `RlsIsolationTest::testTheApplicationRoleCanNeitherCreateNorChangeASubscriptionLineEvenOnItsOwnClub`
(locataire posé compris) et `ReadOnlyRoleTest`.

**Lecture** : `ClubSubscriptionRepository::forSeasonYear` est une requête NATIVE (la ligne ne s'écrit que
par SQL, jamais par l'ORM : une instance de l'identity map serait périmée après un geste du support). Le
filtre Doctrine `tenant_filter` ne s'applique pas à une requête native ; la lecture est bornée par la clause
`club_id` de la requête ET par la RLS.

**Environnement de test** : le rôle applicatif ne reçoit jamais `INSERT`/`UPDATE` non plus dans les tests. Le
double `tests/Double/SameTransactionClubSubscriptionWriter` (substitué à l'écrivain par
`config/services_test.yaml`) écrit par la fonction `SECURITY DEFINER` `amateo_test_record_club_subscription`,
qui n'existe que dans une base dont le nom finit par `_test` (le double refuse de la créer ailleurs) et
qu'aucune migration ne crée. Conduite des tests : `docs/testing/testing-strategy.md` § Double de l'écrivain
d'abonnement.

## `subscription_plan_tier` — un catalogue de plateforme, lu par tous, écrit par le propriétaire

`subscription_plan_tier` (les trois paliers de l'offre complète : code, rang, plafond d'équipes ;
`Version20261124120000`) n'a **pas de `club_id`** : c'est un référentiel de plateforme, donc hors RLS, lisible
par `amateo_read` (`GRANT SELECT`), comme `subscription_plan`. Un palier n'est pas une donnée de club : rien de
personnel (`docs/security/rgpd.md` n'est pas concerné).

**Écriture réservée au propriétaire.** La migration retire `INSERT`, `UPDATE`, `DELETE` et `TRUNCATE` au rôle
applicatif sur les DEUX catalogues (`subscription_plan`, `subscription_plan_tier`) et lui rend `SELECT` : même
patron que `club_subscription` (l'`ALTER DEFAULT PRIVILEGES` lui confère l'écriture sur toute table neuve).
Pourquoi : une faille applicative qui écrirait un palier à `0` (= illimité) l'ouvrirait à TOUS les clubs d'un
coup. Seule la connexion propriétaire (migrations, support) écrit. Gardé par
`RlsIsolationTest::testTheApplicationRoleNeverWritesAPlatformReferenceTable`, qui vaut pour toute table de
plateforme : celle que l'application écrit légitimement est nommée, avec son écrivain, dans
`PLATFORM_TABLES_WRITTEN_BY_THE_APPLICATION`. ⚠ `priority_tier` y figure comme exclusion nommée tant
qu'aucune migration ne sème ses rangs (les seeders et décors de test les créent par le rôle applicatif) : à
fermer le jour où une migration les sème.

**Intégrité en base** (`club_subscription`) : la clé composite `(tier_id, plan_id)` →
`subscription_plan_tier (id, plan_id)` impose que le palier d'une ligne appartienne à SON offre ; le déclencheur
`trg_club_subscription_tier_required` (`club_subscription_tier_required()`, à l'insertion et à la modification
de `plan_id`/`tier_id`) refuse une ligne dont l'offre porte des paliers et qui n'en nomme aucun — une contrainte
`CHECK` ne lit pas une autre table. Découverte et Bêta n'ont pas de palier, leur ligne a `tier_id` nul.

## L'identité d'un coach — sur la ligne `coach`, sous la RLS de `coach`

Depuis l'ADR-0010 (`Version20261215120000`, réversible), la table `person` n'existe plus : nom, mail, téléphone et genre
d'un coach vivent sur sa ligne `coach`, qui garde sa RLS (motif normal) et sa clé `UNIQUE (id, club_id)`. Plus de clé
`person_id` à composer. La lecture SQL des adresses des coachs (`CoachRepository::emailsOfClub`) porte le club en
clause explicite, sous RLS. La migration refuse de s'appliquer si un coach n'a pas sa fiche dans son club ; son retour
recrée `person` avec le même patron (RLS `ENABLE` + `FORCE`, clé composée `ON DELETE RESTRICT`), gardé par
`tests/Integration/Migration/Lot4MigrationChainTest.php`. Gardé : `tests/Security/CoachIdentityTenantIsolationTest.php`
(SQL brut sur `amateo_app`, step bloquant).

## `venue_travel_time` — le temps de trajet d'une saison, deux clés composées

`venue_travel_time` (le temps de trajet d'une saison entre deux gymnases, ADR-0010 ; `Version20261216120000`,
réversible) suit le motif normal : `ENABLE` + `FORCE`, `tenant_isolation FOR ALL TO amateo_app`, `admin_all`
(`amateo_owner`) et `readonly_tenant` (`amateo_read`). L'adresse et la position d'un gymnase sont des colonnes de
`venue` : ni table `place`, ni clé vers elle. Les deux clés du couple sont COMPOSÉES, posées à la main
(invisibles de Doctrine : ne jamais committer le DROP que propose `migration-diff`) : `(venue_a_id, club_id)` et
`(venue_b_id, club_id)` → `venue (id, club_id)`, `NO ACTION` (la suppression d'un gymnase emporte ses temps par la
cascade de l'application, `CascadePlan::forVenue`). Une clé simple laisserait un temps du club A relier le gymnase
du club B (une vérification de clé étrangère ignore la RLS). Le couple est rangé `venue_a_id < venue_b_id`
(`chk_venue_travel_time_order`), un par saison (`uniq_venue_travel_time_couple`). Gardé par
`tests/Security/VenueTravelTimeTenantIsolationTest.php` (step bloquant). La lecture servie pour une saison
(`VenueTravelTimeRepository::forSeason`) porte club et saison en clause explicite.

## `plan_team` — les équipes d'un plan, une clé composée vers le plan

`plan_team` (une ligne par (plan, équipe), socle compris : participation, séances par semaine, plafond par jour,
origine ; `Version20261128120000`) suit le motif normal : `ENABLE` + `FORCE`, `tenant_isolation FOR ALL TO
amateo_app`, `admin_all` (`amateo_owner`) et `readonly_tenant` (`amateo_read`). Sa clé vers le plan est COMPOSÉE,
posée à la main (invisible de Doctrine : ne jamais committer le DROP que propose `migration-diff`) :
`(schedule_plan_id, club_id)` → `schedule_plan (id, club_id)`, `ON DELETE CASCADE` (une ligne part avec son plan).
Une clé simple laisserait une ligne du club A désigner le plan du club B (une vérification de clé étrangère ignore la
RLS). Sa clé vers `team` est posée par le lot 6 (§ ci-dessous, « Les clés vers l'équipe, le gymnase et le coach »), sans effacement : la suppression d'une équipe passe par la cascade applicative (`CascadePlan`), qui efface la ligne d'abord. Gardé par `tests/Security/PlanCompositionTenantIsolationTest.php` (step
bloquant).

## `plan_venue` — les gymnases d'un plan, une clé composée vers le plan

`plan_venue` (une ligne par (plan, gymnase), le plan de saison compris depuis `Version20261214120000` : participation, et pour une période effet de
fermeture levé et masque de jours ; `Version20261129120000`) suit le même motif : `ENABLE` + `FORCE`, `tenant_isolation
FOR ALL TO amateo_app`, `admin_all` (`amateo_owner`) et `readonly_tenant` (`amateo_read`). Sa clé vers le plan est
COMPOSÉE, posée à la main (invisible de Doctrine : ne jamais committer le DROP que propose `migration-diff`) :
`(schedule_plan_id, club_id)` → `schedule_plan (id, club_id)`, `ON DELETE CASCADE`. Sa clé vers `venue` est posée par le lot 6 (§ ci-dessous), sans effacement : la suppression d'un gymnase passe par la
cascade applicative (`CascadePlan`), qui efface la ligne d'abord. `/api/plan_venues` et `/api/plan_teams` répondent la ligne ou le plan d'un autre club comme un inconnu
(404 en écriture d'une ligne, même réponse en lecture d'un plan, jamais une liste vide). Gardé par
`tests/Security/PlanCompositionTenantIsolationTest.php` (step bloquant). La table remplace `venue_period_override`
(supprimée).

## `plan_constraint` — table inerte, vide après la conversion

`plan_constraint` (`Version20261130120000`) portait, avant la PR 3b du chantier « bulle », une ligne par (plan de période,
règle permanente) : « s'applique ». Elle suit le motif commun : `ENABLE` + `FORCE`, `tenant_isolation FOR ALL TO
amateo_app`, `admin_all` (`amateo_owner`) et `readonly_tenant` (`amateo_read`), clé COMPOSÉE posée à la main
`(schedule_plan_id, club_id)` → `schedule_plan (id, club_id)`, `ON DELETE CASCADE`, aucune clé vers `constraint`. Plus rien
ne l'écrit : `app:plans:convert-period-rules` en convertit les lignes en copies de règle (ADR-0008) puis les supprime ;
l'entité `App\Entity\PlanConstraint` reste mappée jusqu'à la migration qui supprimera la table.

## `constraint` rangée dans son plan, `team_link` dans la structure, `plan_team_link` dans le plan — des clés composées vers le plan

`constraint` (déjà sous RLS) porte `schedule_plan_id`, obligatoire (`Version20261210120000`). Sa clé vers le plan est
COMPOSÉE, posée à la main (invisible de Doctrine : ne jamais committer le DROP que propose `migration-diff`) :
`(schedule_plan_id, club_id)` → `schedule_plan (id, club_id)`, `ON DELETE CASCADE`, car une vérification de clé étrangère
ignore la RLS : une ligne ne désigne jamais le plan d'un autre club. Un plan de période porte des COPIES de ces lignes
(`copied_from_id`, sans clé, unique par plan) : `GET /api/constraints?schedulePlanId=` répond 404, identique, pour un plan
inconnu, d'un autre club ou d'une autre saison (le plan se cherche par `findOneBy` sous les filtres du club et de la saison,
jamais par `find()`), et `PUT`/`DELETE` d'une copie inconnue ou d'un autre club répondent 404 de même ;
`POST /api/schedule_plans/{id}/retake-season-rules` cherche son plan de la même façon (404 identique) et écrit sous
`lockClubWindows` puis `lockPlanScope`, dans les verrous du club (`StructureDeletionGate::underClubLocks`).

`team_link` n'a plus de plan (`Version20261217120000`) : la passerelle est de la structure de la saison, unique par couple
(club, saison, A, B). Aucune route ne nomme un plan pour elle : `schedulePlanId` envoyé (corps ou paramètre) → 422, la
lecture se filtre par `?seasonId=` / `?teamId=` sous les filtres du club ; un `seasonId` ou un `teamId` d'un autre club ne
rend jamais sa passerelle. Chaque planning porte sa case, `plan_team_link` (une ligne par (plan, passerelle), couple
recopié, jamais changé) : table neuve sous RLS (`ENABLE` + `FORCE`, `tenant_isolation`, `admin_all`, `readonly_tenant`,
patron `plan_venue`), clé composée `(schedule_plan_id, club_id)` → `schedule_plan` en `ON DELETE CASCADE`, clé vers
`team_link` en cascade, clés composées `(team_a_id|team_b_id, club_id)` → `team` en NO ACTION (cascade applicative :
`CascadePlan`). Gardé par `tests/Api/PlanRulesApiTest.php` et `tests/Security/PlanCompositionTenantIsolationTest.php`
(step bloquant).

## `schedule_plan.structure_changed_at` — la marque « à revoir », écrite en SQL borné au club

La marque « La structure du club a changé : ce planning est à revoir » est une colonne de `schedule_plan` (table déjà sous
RLS, aucune politique neuve). `App\Plans\StructureMark` l'écrit et l'éteint en SQL brut, hors unité de travail, et borne
chaque écriture au club du contexte par `p.club_id::text = current_setting('app.club_id', true)` (`OF_CURRENT_CLUB_SQL`) :
un identifiant de plan d'un autre club ne s'écrit pas et rien ne lève. Cette clause est une ceinture : la RLS reste la
garde et la clause n'est pas isolable par un test (sous la RLS, la ligne d'un autre club est déjà invisible). Hors contexte de club (une commande sans GUC), rien n'est marqué. Le listener d'écriture de structure (`StructureWriteMarkListener`) passe par la même clause, club et saison de l'objet en plus. La lecture
(`markedAmong`) est bornée par le `club_id` du plan. Gardé par `tests/Security/PlanCompositionTenantIsolationTest.php`
(step bloquant) : une suppression dans un club ne marque aucun plan d'un autre, et l'écrivain, nourri des plans d'un autre
club, ne marque que ceux du club courant.

## `engagement` — l'équipe d'une compétition, deux clés composées avec le club

`engagement` (une ligne par (compétition, équipe) : libellé FBI, poule, journées attendues ; `Version20261203120000`)
suit le motif normal : `ENABLE` + `FORCE`, `tenant_isolation FOR ALL TO amateo_app`, `admin_all` (`amateo_owner`) et
`readonly_tenant` (`amateo_read`). Ses clés sont COMPOSÉES avec le club, posées à la main (invisibles de Doctrine :
ne jamais committer le DROP que propose `migration-diff`) : `(competition_id, club_id)` → `competition (id, club_id)`
`ON DELETE CASCADE`, et, dans l'autre sens, `fixture (competition_id, team_id, club_id)` → `engagement
(competition_id, team_id, club_id)` `ON DELETE RESTRICT` (`fixture.competition_id` est NOT NULL : tout match a une compétition, « Amicaux » d'office à défaut ; `Version20261204120000`). Sa clé vers
`team` est posée par le lot 6 (§ ci-dessous), sans effacement : la suppression d'une équipe passe par sa cascade applicative (`CascadePlan::forTeam`, étape
`TeamEngagementStep`), qui efface l'engagement d'abord. Aucune donnée libre. Gardé par `tests/Security/MatchTenantIsolationTest.php`
(`testTheBaseRefusesAnEngagementOrAMatchOnAnotherClubsCompetition`), `RlsIsolationTest` et `PurgeCompletenessTest`.

## Les clés vers l'équipe, le gymnase et le coach — la troisième couche, composée avec le club

Une vérification de clé étrangère ignore la RLS : la politique ne regarde que le `club_id` de la ligne ÉCRITE, pas celui
de la ligne désignée. Une clé simple `team_id → team(id)` laisserait donc une ligne du club A désigner l'équipe du club B
(ou une équipe absente). Chaque colonne déclarée `#[RefersTo]` vers `Team`, `Venue` ou `Coach` (une seule cible,
`DELETE` ou `CLEAR`) porte donc une clé `fk_<table>_<colonne>_club` `(colonne, club_id)` → cible `(id, club_id)`,
`NO ACTION`, non différable, adossée à `UNIQUE (id, club_id)` posée sur `team`, `venue`, `coach` et `"constraint"`
(`Version20261213120000`, réversible, posée à la main : ne jamais committer le DROP que propose `migration-diff`).
La base refuse (SQLSTATE 23503) ; la suppression d'un objet efface d'abord ses lignes par `CascadePlan`, jamais la base.
**Seules exceptions à l'absence d'effacement** : `coach_wish_token.coach_id` et `conflict_mail_receipt.coach_id`
partaient déjà avec leur coach, leur clé composée est en `ON DELETE CASCADE` et remplace leur clé simple. **Exclues** :
`scope_target_id` de `constraint` et `match_constraint` (trois cibles pour une colonne), `fixture.venue_id` (`CUSTOM`),
`team_match_habit.venue_id` et `copied_from_id` (`KEEP`), `plan_constraint` (inerte). La migration s'annule, en nommant
table et colonne, sur une ligne orpheline ou d'un autre club. Gardé par `tests/Integration/ForeignKeyMatchesDeclarationTest.php`
(le schéma réel contre les déclarations, dans les deux sens), `tests/Security/StructureReferenceTenantIsolationTest.php`
(SQL brut sur `amateo_app`) et `tests/Security/StructureReferenceWriteRouteTest.php` (une route d'écriture refuse l'objet
inconnu ou d'un autre club par la même 4xx, jamais 500), tous bloquants.

## `fixture_federal_tracking` — le suivi fédéral d'un match, une clé composée avec le club

`fixture_federal_tracking` (une ligne au plus par match : état saisi/validé, écarts source⇄app, mémo, libellé de salle
gardé ; `Version20261205120000`) suit le motif normal : `ENABLE` + `FORCE`, `tenant_isolation FOR ALL TO amateo_app`,
`admin_all` (`amateo_owner`) et `readonly_tenant` (`amateo_read`). Sa clé est COMPOSÉE avec le club, posée à la main
(invisible de Doctrine : ne jamais committer le DROP que propose `migration-diff`) : `(fixture_id, club_id)` →
`fixture (id, club_id)` `ON DELETE CASCADE` — le suivi ne désigne jamais le match d'un autre club et part avec son
match. Aucune donnée libre. Gardé par `tests/Security/MatchTenantIsolationTest.php`
(`testTheFederalTrackingOfAMatchNeverCrossesClubs`), `RlsIsolationTest` et `PurgeCompletenessTest`.

## `schedule_state` — la copie du froid d'une version, une clé vers la version

`schedule_state` (une ligne par version terminée : les valeurs froides de son plan, en JSON ; `Version20261201120000`)
suit le motif normal : `ENABLE` + `FORCE`, `tenant_isolation FOR ALL TO amateo_app`, `admin_all` (`amateo_owner`) et
`readonly_tenant` (`amateo_read`). Sa clé vers `schedule (id)` est **simple** (unique sur `schedule_id`), `ON DELETE
CASCADE` : la copie part avec sa version. Le `club_id` de la ligne est posé par `PlanStates::store`, jamais par un
client ; aucune route n'expose la table. **Aucune donnée libre** : des identifiants de coach (`TeamCoach.coachId`,
`CoachPlayerMembership.coachId` et `position`), pas de nom. Gardé par `tests/Security/RlsIsolationTest.php` et
`tests/Security/PurgeCompletenessTest.php`.

## Porte superadmin (supervision développeur)

La porte admin (P5-7, `Version20260813130000`) est **portée par des policies, plus par le
statut superuser** : chaque table `FORCE ROW LEVEL SECURITY` porte une policy
`admin_all FOR ALL TO amateo_owner USING (true) WITH CHECK (true)`. En local `amateo_owner` est
superuser et bypasse de toute façon (les policies y sont inertes) ; sur un **Postgres managé** —
où aucun rôle n'a jamais `BYPASSRLS` — le même rôle, simple propriétaire non-superuser, traverse
par ces policies. Le mode de défaillance managé est vécu en local par le test
(`RlsIsolationTest::testAdminDoorLetsOwnerCrossClubsWhileAppUserStaysScoped` : rôle jetable
`NOSUPERUSER` membre de `amateo_owner` — voit et écrit cross-club pendant qu'`amateo_app` reste
scopé). `admin_all` n'élargit **pas** `amateo_app` : une policy permissive ne s'applique qu'aux
rôles listés et à leurs membres (`pg_has_role`). Conséquence assumée : le rôle admin a
UPDATE/DELETE sur `audit_log` (comportement identique à l'ancien bypass superuser — l'immuabilité
du journal reste tenue contre `amateo_app`). Supervision totale via
- `psql -U amateo_owner`,
- `php bin/console dbal:run-sql --connection admin "…"`,
- le futur dashboard super-admin (P2) devra utiliser cette connexion.

`DATABASE_ADMIN_URL` alimente la connexion Doctrine `admin` — utilisée par les **migrations** (`doctrine_migrations.connection: admin`, donc aussi `make migration-migrate` et `make bootstrap`), `db-init`/`db-init-test`/`db-empty*` et les commandes de seed `app:bccl:seed`/`app:demo:seed` (le purge DELETE d'`app:demo:seed` serait silencieusement partiel sous RLS sans elle). **Ne jamais pointer `DATABASE_URL` runtime dessus** — `RlsIsolationTest::testConnectionUserIsNotSuperuser` le garde.

## Rôle de lecture seule pour l'exploration opérateur (`amateo_read`, P5-20)

Un **troisième** rôle, créé par la migration `Version20260930090000` (idempotente) : `SELECT`
seulement, **jamais** de porte `admin_all` — il reste scopé RLS comme `amateo_app`, ce n'est **pas**
un bypass. Destiné à l'exploration courante d'un poste (au lieu d'ouvrir un client graphique en
`amateo_owner`, qui rapatrie les données personnelles de **tous** les clubs). Naît `LOGIN` mais
**sans mot de passe** (aucun secret en git) — inutilisable tant que l'opérateur n'en pose pas un le
jour J (`docs/ops/deploy.md` §1.8).

- **LISTE BLANCHE stricte, jamais `GRANT SELECT ON ALL TABLES`** : un tel grant exposerait
  `super_admin` (mot de passe + secret TOTP), les quatre tables de tokens
  (`club_creation_request`, `reset_password_request`, `email_change_token`,
  `email_verification_token`), `app_user.password_hash`/`pending_email`, le journal admin. La
  migration énumère donc explicitement : **toutes les tables `club_id`** (patron catalogue,
  robuste aux tables futures) — table entière, sauf `coach_wish_token` dont la colonne `token`
  (secret de la page publique) est exclue par un `GRANT` colonne par colonne — plus une **liste
  blanche globale explicite** de référentiels non sensibles + `club`, et `app_user` en colonnes
  sans `password_hash` ni `pending_email`. **Toute table hors de ces deux listes est en LISTE
  NOIRE implicite** — non accordée, pas d'exception silencieuse.
- **Aucun `ALTER DEFAULT PRIVILEGES`** : une table **future** n'est PAS lisible tant qu'une
  migration ne l'a pas classée — défaut fermé, décision délibérée (pas un oubli).
- **`ALTER ROLE` étroit** re-posé explicitement après le `CREATE ROLE` idempotent
  (`NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS NOREPLICATION`) — un rôle `amateo_read`
  préexistant aux droits plus larges (créé à la main, ou hérité) serait sinon conservé tel quel.
- **Policy `readonly_tenant FOR SELECT TO amateo_read`** sur **chaque** table `club_id`, portant le
  **même prédicat canonique** que `tenant_isolation` (comparé par égalité stricte à l'exécution,
  cf. ci-dessus) — sans elle, `FORCE ROW LEVEL SECURITY` rendrait 0 ligne à l'opérateur (pas
  d'erreur, juste une table qui semble vide). **Aucune** policy `admin_all` pour `amateo_read` : il
  ne traverse jamais la frontière tenant.
- **Écriture refusée au niveau PRIVILÈGE** : aucun `GRANT` DML (`INSERT`/`UPDATE`/`DELETE`) —
  toute tentative échoue avant même d'atteindre une policy.
- ⚠ **Le scoping par club (`SET app.club_id`) est une AIDE, pas une frontière** — contrairement à
  `TenantFilterListener` côté application, rien ne borne l'opérateur à un club particulier : c'est
  lui qui pose le GUC, et il peut le reposer sur un autre club à volonté. La vraie garantie tient à
  ce que le rôle **ne voie aucun secret** et **ne puisse rien écrire** ; `amateo_read` est un rôle
  **de confiance** (l'opérateur qui détient son mot de passe), pas un rôle contraint comme
  `amateo_app`.
- **Garde du futur, NR bloquant `Security/ReadOnlyRoleTest`** (`docs/testing/blocking-tests.md`) :
  classification EXHAUSTIVE — chaque table du schéma `public` doit être soit lisible (table
  `club_id` ∪ liste blanche globale), soit dans une **liste noire explicite**
  (`super_admin`, `admin_audit_log`, `admin_alert_state`, `admin_job_run`, les quatre tables de
  tokens, `period_reminder_log`, `transition_reminder_log`, `holiday_reminder_log`, `doctrine_migration_versions`,
  `constraint_conflict`) — une table non classée fait rougir le test, jamais un `GRANT ON ALL`
  silencieux. Le test porte aussi un **filet regex** sur les noms de colonnes qui sentent le secret
  (`token|secret|hash|password|passwd|otp|totp|salt|api_?key|private`) sur TOUTE colonne lisible
  par `amateo_read`, exceptions nommées une par une (`schedule.snapshot_hash` = empreinte de
  contenu, pas un secret d'authentification). **Toute nouvelle table doit être classée — lisible ou
  interdite — dans ce test au moment où elle naît**, pas après coup.
- Écrire (corriger une donnée en prod) reste un geste `amateo_owner`, en SSH direct sur la VM,
  jamais depuis un poste avec `amateo_read` : procédure `docs/ops/deploy.md` §1.9.

## Fonction `SECURITY DEFINER` — l'exception au modèle RLS

**Une seule fonction du dépôt tourne en `SECURITY DEFINER`** : `league_window_suggestions(uuid)`
(P4-272 ②, `Version20260929120000`, durcie par `Version20261005110000` — BCK-36, lot robustesse
2026-10-03) — la tendance dominante des plages de match saisies par les AUTRES clubs de l'instance
fédérale (comité/ligue/fédération) du demandeur. C'est le SEUL endroit du produit qui **lit à
travers la frontière tenant** : `amateo_app` (RLS le borne à son club) ne peut pas agréger
`club_league_window` de tous les clubs pairs, il fallait un contexte qui voie tout.

- **BCK-36 — deux durcissements** (`Version20261005110000`) : (1) les clubs de DÉMONSTRATION
  n'entrent jamais dans les pairs agrégés (`AND NOT c.is_demo` dans la CTE `peers` — sans lui, un
  club vendeur comme ARA9999999 et ses clones comptaient dans la « tendance » servie à de vrais
  clubs, du bruit et une fuite de l'existence des démos) ; (2) `p_requesting_club` est LIÉ au
  tenant courant — la CTE `me` exige `id = NULLIF(current_setting('app.club_id', true), '')::uuid`,
  **exactement** le prédicat des policies RLS du dépôt (fail-closed) : un appel avec un club ≠ GUC
  (ou sans GUC posé) rend `me` vide → zéro ligne, la fonction `SECURITY DEFINER` ne peut plus
  agréger l'instance d'un club arbitraire, seulement celle du club du GUC posé par le listener
  tenant de la requête HTTP courante.

- **Exécutée comme son PROPRIÉTAIRE** (`amateo_owner`, qui porte la policy `admin_all` — bypasse
  la RLS, cf. « Porte superadmin » ci-dessus), pas comme l'appelant — c'est la définition même de
  `SECURITY DEFINER`.
- **Contrat de sortie strict : agrégats seulement, jamais une identité.** La fonction ne rend que
  `(category, level, gender, day_of_week, windows, club_count)` — un ENSEMBLE de plages et un
  COMPTE de clubs, jamais LESQUELS ; le SQL dérive lui-même `ligue`/`comité` depuis le
  `ffbb_club_code` du demandeur, **aucun paramètre de ligue fourni par l'appelant**.
  `LeagueWindowSuggestionService` (le seul appelant, `backend/src/Service/
  LeagueWindowSuggestionService.php`) ne sert au front que cette liste blanche.
- **Surface d'appel close** : `SET search_path = pg_catalog, public, pg_temp` figé — `pg_temp` en
  DERNIER (recommandation PostgreSQL pour un `SECURITY DEFINER` : sinon une table temporaire de
  session pourrait ombrer `club`/`season`/`club_league_window`), tables qualifiées `public.…` dans
  le corps de la requête, `REVOKE ALL … FROM PUBLIC` puis `GRANT EXECUTE` au seul rôle applicatif
  (`Version20260929120000.php:113-120`).
- **`STABLE`, en `LANGUAGE sql`** — lecture pure, aucune écriture possible depuis la fonction
  elle-même.
- **Gardée par un NR bloquant dédié** : `Security/LeagueWindowSuggestionShareTest`
  (`docs/testing/blocking-tests.md`) — falsifie, entre autres, `search_path` figé, `EXECUTE` limité
  au rôle applicatif, le seuil (≥3 ET majorité), le groupement par instance, le demandeur exclu, et
  l'absence de toute donnée club-identifiante dans la réponse.

Toute nouvelle fonction `SECURITY DEFINER` doit justifier ICI pourquoi une lecture cross-tenant
est nécessaire, et respecter le même contrat (agrégat seul, `search_path` figé, `EXECUTE` restreint
au rôle applicatif, NR de partage dédié).

## Caveats

- **pgbouncer transaction-pooling incompatible** avec le GUC session-scoped (fuite cross-tenant). À reconcevoir avant d'introduire un pooler (GUC transactionnel + transaction par requête).
- `dbal:run-sql` sans `--connection admin` = app_user sans GUC → 0 ligne sur les tables tenant. C'est le comportement attendu, pas un bug.
- Tables **sans `club_id`** = hors RLS : `club`/`app_user` (protégés au niveau API, SEC-01/02) ; les **tables de référence GLOBALES** enrichies par l'usage, sans donnée club (`public_holiday`, `school_holiday_period`, `league_match_window`, `shared_competition_deadline` — le défaut communautaire d'échéance ligue/comité, keyé sur l'id FFBB de compétition : **aucune donnée club-identifiante**, gardé par `EntryDeadlineShareTest` ; `opponent_directory` — l'annuaire fédéral d'un adversaire
  (P2-54 RMM-9, où il joue), keyé sur le code organisme fédéral public (unique), **aucune colonne
  club-identifiante** ; son champ `name` ne retombe **jamais** sur une donnée locale — le libellé
  de l'adversaire tel qu'UN club l'a orthographié dans son propre fichier FBI serait alors vu par
  TOUS les autres — mais sur le **CODE FÉDÉRAL** quand le hit fédéral ne porte pas de `nom` (BCK-26,
  `OpponentLocationResolver::locateCity`, précédent maison `FfbbClubPopulator`), gardé par
  `OpponentDirectoryShareTest` + `OpponentLocationResolverTest` ; `opponent_venue_suggestion` — le catalogue fédéral des gymnases connus d'un club adverse (P2-54 : chaque club y accumule ses choix sans en dupliquer le contenu), keyé sur le code organisme fédéral public, portant un COMPTE de choix mais **jamais lesquels** : « un compte, jamais un qui », **et des données FÉDÉRALES SEULES** — un choix `MANUAL` est RE-RÉSOLU côté serveur contre l'index FFBB (`Service/Basketball/FfbbSalleResolver`, `_geoRadius` + égalité stricte du `numero`), le libellé/ville/CP/coordonnées écrits viennent du hit fédéral, **jamais du corps client** ; une réf non résolue ou FFBB muet laisse le choix tenant seul, rien n'est écrit au partagé ; **comptabilité IDEMPOTENTE et SYMÉTRIQUE par `(club, code organisme, ref)`** (deux failles Medium corrigées : un incrément non idempotent gonflait le compteur au fil de plusieurs libellés du même club vers le même gymnase, un décrément non symétrique pouvait décrémenter le compte d'AUTRES clubs sur une ref jamais réellement créditée — `OpponentVenueLinkManager`/`OpponentVenueLinkRepository::countManualByRef`, `venueExternalRef` persisté sur le lien tenant SEULEMENT s'il résout fédéralement, donc un ref présent implique toujours un crédit passé), gardé par `OpponentVenueSuggestionShareTest`) ; les **journaux d'idempotence** keyés sur un uuid globalement unique (`period_reminder_log`, `transition_reminder_log`, `holiday_reminder_log` [clé `season_id`, uuid propre au club, purgé avec la saison] — **SEC-09 : résiduel assumé**, aucune API de lecture, pas de `club_id`, écrits par le cron ; un `calendar_entry_id` ou `season_id` non devinable ne fuit rien sans endpoint) ; le **catalogue de facturation** (`subscription_plan` et ses paliers `subscription_plan_tier`, globaux — § `subscription_plan_tier`) ; les tables **SA0/SA3** hors tenant (`super_admin`, `admin_audit_log`, `admin_job_run`, `admin_alert_state` — identité et exploitation globales, jamais rattachées à un club) ; `email_verification_token` (seul le sha256 du token est stocké, lié au `User`) ; `constraint_conflict` (porte un `schedule_id`, donc de la donnée tenant, **sans `club_id`** — DERNIER résiduel assumé : son parent `schedule` est sous RLS et il part par cascade, cf. `SeasonDataPurger`/`OverlayManager`) ; l'infra Doctrine/Symfony (`sport`, `priority_tier`, `reset_password_request`, `messenger_*`, `doctrine_migration_versions`). Règle : une table est hors RLS **ssi** elle ne porte pas de `club_id` — cf. `RlsIsolationTest` (énumération dynamique) et `TenantOwnedInterfaceCompletenessTest`.
- Prod : remplacer les mots de passe `app_user_password` / dev par des secrets réels (env), et rejouer la migration sur la base cible (idempotente côté rôle/grants).

## Tests de non-régression (phase1)

`tests/Security/RlsIsolationTest.php` — SQL brut sur la connexion runtime : isolation SELECT/UPDATE/DELETE, WITH CHECK rejette un `club_id` ≠ GUC, fail-closed sans GUC, bootstrap `club_user`, garde anti-superuser.
`tests/Security/ReadOnlyRoleTest.php` — le rôle `amateo_read` (§ ci-dessus) : classification exhaustive de toutes les tables du schéma `public` (lisible ou liste noire), filet regex sur les colonnes secrètes, policy `readonly_tenant` scopée au prédicat canonique sur chaque table `club_id`, aucune porte `admin_all`, écriture refusée au niveau privilège.
`tests/MessageHandler/ExportPdfHandlerRlsTest.php` — un handler worker pose son propre GUC (GenerateScheduleHandler : même pattern, couvert e2e par la feature Behat `generation-du-planning-de-saison.feature`, `make -C backend behat`).
Les suites Tenant* (HTTP, JWT réel) et `AuthFlowTest` (register) tournent intégralement sous RLS.
