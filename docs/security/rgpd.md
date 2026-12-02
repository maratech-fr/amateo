# RGPD — registre des traitements & mécanismes

> **Statut** : socle technique **livré** (P0-1). Les textes juridiques
> (CGU, politique de confidentialité, DPA) sont des **placeholders structurés**
> (`frontend/src/features/legal/PrivacyPage.tsx`) à faire rédiger avant commercialisation.
> Ce fichier est le **registre des traitements** (art. 30) côté ingénierie : inventaire → base
> légale → durée → mécanisme de purge → où c'est testé.

## 1. Les deux casquettes

| Casquette | Données | Qui exerce les droits |
|-----------|---------|----------------------|
| **Responsable de traitement** | comptes `User` (identité gestionnaire, email, hash) | l'utilisateur, en self-service (Profil) |
| **Sous-traitant** | données du club (`Coach`, contacts dirigeants, plannings) | le **club** (responsable), via les outils de l'app ; DPA dans les CGU |

## 2. Registre des traitements

| Traitement | Données | Base légale | Durée | Purge (mécanisme) | Testé par |
|------------|---------|-------------|-------|-------------------|-----------|
| Compte gestionnaire | User : email, prénom/nom, hash | contrat | activité + 24 mois (préavis à 23) — **comptes `is_demo` hors rétention** (P4-304 : une horloge simulée souvent passée les ferait paraître inactifs dès leur création) | `app:users:purge-inactive` (cron horaire) — anonymisation | `InactiveUsersRetentionTest` |
| Compte jamais vérifié | User non vérifié + token | contrat (précontractuel) | 7 jours | `app:users:purge-unverified` (cron) | — |
| Données du club | Identité d'un coach sur sa ligne de saison `coach` (prénom, nom, email/tél, **genre** — donnée ordinaire, PAS une catégorie particulière art. 9), adresse et position d'un gymnase sur sa ligne de saison `venue` (donnée d'établissement), équipes, plannings, contraintes | contrat (via le club) | saison courante + N-1 ; l'adresse d'un gymnase part avec sa ligne de saison | `app:seasons:purge` (cron, grâce 30 j post-bascule) ; suppression manuelle par le club (cascade, auditée) | `AccountErasureTest` (d), `PurgeCompletenessTest` |
| Effacement de compte | anonymisation immédiate + purge du club resté sans gestionnaire | obligation légale (art. 17) | grâce 30 j (annulable, revalidée) | `DELETE /api/me` → `app:clubs:purge-erased` — **l'identité publique FFBB du club survit** | `AccountErasureTest` |
| Compte sans club (P4-301) | `User.orphanNoticeSentAt` — un compte ORPHELIN (zéro adhésion active/pending, zéro demande de création de club encore vivante — prédicat unique `OrphanAccountNotifier::isOrphan`) | obligation légale (art. 17 — « garder un utilisateur relié à aucun club n'a aucun intérêt », décision fondateur 2026-10-04) | préavis par email puis grâce 30 j (annulable par toute réactivation d'accès, jamais par une simple connexion) ; comptes démo exclus | déclencheurs immédiats (désactivation/refus d'adhésion/refus de création/purge de club) best-effort via `OrphanAccountNotifier` + cron quotidien `app:users:purge-orphaned` (couvre aussi le stock au déploiement : mail PUIS 30 j, jamais supprimé sans mail) → anonymisation par `AccountErasureService` (même routine que `DELETE /api/me`) | `OrphanAccountLifecycleTest` |
| Portabilité | export JSON compte / workspace club — **périmètre DÉRIVÉ** des entités `TenantOwnedInterface`, plus recopié (D-01) | obligation légale (art. 20) | à la demande (10/h par user) | `GET /api/me/export`, `GET /api/club/export` (management) | `RgpdExportTest` + **`RgpdExportCompletenessTest`** |
| Contacts officiels FFBB | président/correspondant (nom/tél/email publiés par la FFBB) | **intérêt légitime** (organisation des rencontres, annuaire adverse) | tant que publiés (refresh FFBB) ; **survivent** à la purge du club | opposition : exclusion du refresh (à outiller avec l'annuaire) | revue DP1 |
| Journal d'audit | actions sensibles — **ids uniquement, jamais de PII** | intérêt légitime (accountability art. 5.2) | 12 mois | `app:audit:purge` (connexion admin — append-only DB pour le runtime) | `AuditTrailTest` |
| Signalements (canal in-app, chantier F — livré en entier) | `Feedback` : sujet, message libre, contexte (champs texte whitelistés + `context.auto` calculé serveur) et, depuis la capture d'écran (PR3), une **image optionnelle de l'écran courant** — peut révéler des données personnelles visibles à l'écran (nom d'un licencié, adresse affichée…), stockée HORS table/HORS RLS (`FeedbackScreenshotStorage`) | contrat (via le club — signalé par tout membre, D3) | **Texte + contexte** : 30 j après « traité » (`treated_at`), la ligne survit (`purged_at` posé, stats QoS intactes). **Capture** : au premier des deux, J+90 après le dépôt OU J+30 après « traité » — un retour à « non traité » ne prolonge jamais au-delà de J+90 | `app:feedback:purge` (`AdminJobCatalog` clé `purge-feedback`, quotidien 3h50, connexion admin) — vide message/contexte (idempotent, `purged_at IS NULL`) et détruit le blob de capture par id. Ligne `feedback` purgée à l'effacement du club (`ErasedClubPurger`, `FamilyCatalog::purgedWithClub()`) ; le blob de capture (hors table) est désormais détruit AUSSI à cet effacement, avant le `DELETE` de masse des lignes. Exportée dans la portabilité club (`RgpdExportService`, boucle générique `TenantOwnedInterface`, ni `HANDLED_APART` ni `EXCLUDED_FROM_EXPORT`) : le texte/contexte sort dans l'export (vide si déjà purgé), **jamais le blob de capture** (hors boucle DB) | `FeedbackPurgeCommandTest`, `Security/ErasedClubScreenshotPurgeTest`, `Security/RgpdExportTest::testClubExportNeverContainsTheScreenshot` (`canal-signalement.md` §3septies) |
| Doléances coachs (#10) | `CoachWish` (souhaits par équipe × semaine, **commentaire libre**), `CoachWishMutualization` (#10 D2 — demande de mutualisation par équipe × période de vacances, informative, zéro effet solveur), `CoachWishToken` (lien personnel + horodatage d'envoi `sentAt`) | contrat (via le club) | saison courante + N-1 | `app:seasons:purge` (`SeasonDataPurger` supprime `CoachWish`, `CoachWishMutualization` et `CoachWishCampaign` ; les tokens partent par cascade FK de la campagne) | `PurgeSeasonsCommandTest` |
| Information des coachs sur leurs conflits (M10) | `ConflictMailing` (`conflict_mailing`, une ligne par club × saison) : horodatage du dernier envoi, `sentByUserId` (guid interne, jamais un nom), **ids** des coachs ayant reçu une liste (la mémoire qui déclenche « plus aucun conflit »), ids des coachs sautés (sans adresse), nombre de mails. `ConflictMailReceipt` (`conflict_mail_receipt`, une ligne par club × saison × empreinte de conflit × coach) : **ids et empreintes seulement** (empreinte du conflit, sha1 du contenu affiché, horodatage d'envoi) — sert à dire « nouveau / modifié / déjà envoyé » ; FK `coach_id → coach ON DELETE CASCADE` : un coach supprimé emporte ses reçus. L'aperçu avant envoi (`GET …/mail-coaches/preview`) sert noms et adresses des coachs concernés, au **gestionnaire seul** (403 au Membre). Le MAIL lui-même (à l'adresse `Coach.email`, donnée du club) cite le prénom/nom du coach, ses équipes et les matchs en conflit ; il n'est pas conservé (file Messenger, aucune boîte d'archive hors club démo, qui n'envoie jamais) | contrat (via le club — le gestionnaire informe son encadrement de son planning, « à titre indicatif ») | saison courante + N-1 (purge saison) ; vie du compte (effacement) | `app:seasons:purge` (`SeasonDataPurger`, `FamilyCatalog::purgedWithSeason()`) ; exportée par la boucle générique de portabilité ; **club démo : envoi refusé 403**. **Refus (opt-out) d'un coach : le club retire l'adresse du coach** — il devient « sans adresse », n'est plus compté parmi les coachs à prévenir et ne reçoit plus rien ; aucun écran dédié, aucun lien de désinscription dans le mail. Plafond 200 e-mails / 24 h par club (`conflict_mail_send`) | `PurgeSeasonsCommandTest` + `RgpdExportCompletenessTest` + `MatchTenantIsolationTest` (un coach du club B ne reçoit jamais un conflit du club A, l'aperçu de B ne liste jamais un coach de A) + `CascadeDeleteApiTest` (reçus emportés avec le coach) + `MemberReadsAreSideEffectFreeTest` (aperçu refusé au Membre) |
| Visite du module matchs (RMM-3) | `MatchModuleVisit` — référence de visite PAR utilisateur (club+saison+user), horodatages seulement | contrat (via le club) | saison courante + N-1 (purge saison) ; vie du compte (effacement) | `app:seasons:purge` (`SeasonDataPurger`) **et** `DELETE /api/me` (`AccountErasureService`, boucle sur `findMemberClubIds` — clubs actifs ET quittés, pas seulement actifs) | `MatchVisitDeltaParityTest` |
| Appariement gymnase des adversaires (P2-54) | `OpponentVenueLink` — code organisme adverse, libellé de salle FBI (normalisé), gymnase fédéral apparié (snapshot label/coordonnées/ref), source AUTO\|MANUAL. **Club-scoped SANS saison** (un libellé désigne le même gymnase d'une saison à l'autre — remplace `OpponentTravel`, qui était par saison×équipe) | contrat (via le club) | vie du club — jamais purgé par saison (`#[Family(keptAtSeasonPurge: …)]`) ; vie du compte (effacement) | `DELETE /api/me` → `ErasedClubPurger` (`FamilyCatalog::purgedWithClub()`, purge par `clubId`) — une ligne `MANUAL` qui épingle un gymnase fédéral **décrémente d'abord** le compteur partagé `opponent_venue_suggestion` (`decrementSharedVenueChoices`, avant le DELETE de masse) | `PurgeCompletenessTest`, `AccountErasureTest` |
| Cache de trajets (C4) | `ClubTravelCache` — coordonnées ARRONDIES (5 décimales, ~1 m) origine/destination + profil (voiture, ou `pedestrian` — porte le temps à vélo dérivé depuis le 2026-09-30) + minutes calculées ; **club-scoped, SANS saison** (un trajet routier est une constante) | contrat (via le club) | vie du club — jamais recalculé, jamais purgé par saison (`#[Family(keptAtSeasonPurge: …)]`) ; vie du compte (effacement) | `DELETE /api/me` → `ErasedClubPurger` (`FamilyCatalog::purgedWithClub()`, purge par `clubId`) ; **exclu de l'export de portabilité** (`RgpdExportService::EXCLUDED_FROM_EXPORT` — donnée d'établissement RECOMPUTABLE, sans PII). **P4-249** : un changement de siège (`PATCH /api/club/siege`) PURGE les anciennes lignes de l'ancienne origine (nouvelle origine = nouvelle clé, l'ancienne n'aurait plus jamais été lue) — `backend/docs/geo-api.md` § cache de trajets | `PurgeCompletenessTest`, `RgpdExportCompletenessTest`, `VenueTravelTimeAutofillCacheTest` |
| Consentement | `termsAcceptedAt` + `termsVersion` au register | obligation légale (preuve) | vie du compte (anonymisé avec lui). Couvre 100 % des comptes réels : exigé au register avant le premier utilisateur de production (pas de backfill nécessaire — les comptes dev/test antérieurs n'en ont pas) | — | `ConsentTest` |
| Siège du club | `Club.address`/`postalCode`/`city`/`latitude`/`longitude` — l'adresse de l'ÉTABLISSEMENT (le club), posée par un gestionnaire (`PATCH /api/club/siege`) puis re-géocodée serveur-side ; donnée d'établissement, pas une PII (cohérent avec `Club.php:156-158` — ce sont les adresses PERSONNELLES du président/correspondant qui sont délibérément NON stockées) | contrat (via le club) | vie du club jusqu'à l'effacement d'un compte : la fiche `Club` elle-même **survit** (identité publique FFBB, § ligne « Effacement de compte »), mais **RGPD-02** (lot robustesse 2026-10-03) — l'adresse du siège N'EST PAS de l'identité publique FFBB (saisie par le gestionnaire, pas publiée par la fédération) : `ErasedClubPurger` la remet à `NULL` (adresse/CP/ville/latitude/longitude) dans la même écriture que la remise à zéro de l'abonnement ; supprimée pour de bon avec le club entier par `PurgeErasedClubsCommand` (+30 j sans membre actif revenu) | — | `ClubSiegeTest`, `Security/AccountErasureTest` |
| Registre « à corriger dans FBI » | `FbiCorrection` — rencontre visée, champ (date/heure/salle), valeur appli, valeur FBI encore affichée, alias FBI du gymnase, `decidedBy` (guid interne, jamais un email/nom) | contrat (via le club) | saison courante + N-1 (purge saison) ; **supprimée avec la rencontre** (cascade applicative, pas de FK — `FixtureStateProcessor::cascadeBeforeDelete` → `FbiCorrectionLedger::removeForFixture`, ouvertes et fermées) | `app:seasons:purge` (`SeasonDataPurger`, `FamilyCatalog::purgedWithSeason()`) — seule porte de sortie d'une entrée FERMÉE dont la rencontre survit (trace) ; exportée par la boucle générique de portabilité (`RgpdExportService::clubScopedTables()`, `TenantOwnedInterface`, aucune liste manuscrite à tenir) | `PurgeCompletenessTest`, `RgpdExportCompletenessTest` |
| Mesure d'audience de la vitrine (P4-276) | Visites de la page de vente publique (`landing/`, **hors application, aucun compte ni club**) : pages vues, référent, type d'appareil. **Pas de cookie, aucun identifiant persistant** ; l'IP transite côté serveur pour un hachage journalier non réversible, jamais conservée en clair — agrégats anonymes. Umami auto-hébergé (`docker-compose.prod.yml` service `umami`, base `umami` SÉPARÉE, rôle `umami` sans aucun accès à `amateo`, ne traverse jamais la RLS) | **intérêt légitime** (connaître et améliorer l'audience de la page de vente). Conditions d'**exemption CNIL** « mesure d'audience » réunies : finalité strictement limitée, pour le seul éditeur, pas de recoupement avec d'autres traitements, pas de suivi inter-sites, aucune transmission à des tiers → **pas de bandeau de consentement** | rétention Umami (agrégats anonymes). **Base `umami` HORS sauvegardes applicatives** (`app:db:backup` ne vise que `POSTGRES_DB=amateo`) — couverte seulement par les snapshots disque de la VM, perte acceptée (`docs/ops/backup-restore.md`) | — (hors app : injection conditionnelle par `landing/assets/site.js`, donc sur toutes les pages de `landing/` ; garde statique `LandingDiscoverabilityTest`, rendu réel = preuve manuelle navigateur) |
| Boîte aux lettres d'un club à horloge simulée (P4-16) | `ClubMailboxMessage` — e-mails INTERCEPTÉS (jamais envoyés) tant que le club vit à une date simulée : expéditeur/destinataire, sujet, corps, date simulée à l'interception. **SEC-31 — tout lien personnel à jeton (`…/doleances/<jeton>`) est MASQUÉ dans le corps à l'interception** (`ClockedClubMailInterceptor::maskPersonalLinks` → « lien personnel masqué ») : le jeton EST l'identité du coach, la boîte (lisible par tout membre et par `amateo_read`) ne le stocke jamais en clair. **Artefact de démo**, pas une donnée de workspace réel — des e-mails adressés aux coachs (doléances) y sont interceptés : la boîte peut donc garder leurs adresses, que l'effacement d'une personne réécrit (`PersonEraser`) mais que le vidage de la saison quittée ne touche pas (ADR-0010, limite ci-dessous) | contrat (via le club) | club-scoped SANS saison — vie du club ; vidée aussi en DIRECT au reset de la démo et à la désactivation de l'horloge (`AdminDemoController`, connexion admin) | `ON DELETE CASCADE` sur `club_id` (suppression du club) ; `DELETE /api/me` → `ErasedClubPurger` (`FamilyCatalog::purgedWithClub()` ; l'effacement RGPD **garde** la fiche club — identité FFBB — donc sans ce DELETE par `clubId` les adresses + corps resteraient) ; **exclue de l'export de portabilité** (`RgpdExportService::EXCLUDED_FROM_EXPORT` — artefact de démo, hors art. 20) | `PurgeCompletenessTest`, `RgpdExportCompletenessTest`, `Integration/Mail/ClockedClubMailInterceptTest` |
| Abonnement du club | `ClubSubscription` (`club_subscription`) — une ligne par club et par saison : offre, date de règlement, origine ; aucune donnée de personne | contrat (via le club) | vie du club — **jamais purgée par saison** (`#[Family(keptAtSeasonPurge: …)]` : la purge d'une saison ne retire pas ce qui a été réglé) ; vie du compte (effacement) | `DELETE /api/me` → `ErasedClubPurger` (`FamilyCatalog::purgedWithClub()`, par `clubId` ; le rôle applicatif garde `DELETE` sur cette table, pas `INSERT`/`UPDATE` — `docs/security/rls.md` § `club_subscription`). **Limite écrite** : les dates de règlement partent avec le club ; si une obligation de conservation comptable s'applique, elle est à reconsidérer le jour où la facture existe | `PurgeCompletenessTest`, `RlsIsolationTest` |

### Ce que l'export de portabilité NE contient PAS, et pourquoi

Trois tables club-scoped sont **volontairement** hors de `GET /api/club/export`. Ce sont des
décisions, tenues par `RgpdExportCompletenessTest` (qui refuse une exclusion sans raison écrite) :

| Table | Raison |
|---|---|
| `coach_wish_token` | Le token est un **secret stocké en clair** — il EST l'identité de la page publique du coach. Le verser dans un fichier téléchargeable transformerait la portabilité en **fuite de credentials** : le porteur du JSON pourrait écrire des souhaits au nom de n'importe quel coach. Les **souhaits eux-mêmes** (`coach_wish`) sont exportés : c'est là qu'est la donnée de l'art. 20. |
| `audit_log` | Base légale **distincte** : accountability (art. 5.2, intérêt légitime), pas le contrat. L'art. 20 ne couvre que les données **fournies par la personne** sur base contrat ou consentement. La table est de surcroît append-only et sans PII (ids uniquement). |
| `club_mailbox_message` | **Artefact INTERNE de démonstration** (P4-16), jamais une donnée de workspace réel : e-mails interceptés d'un club à horloge SIMULÉE. Les adresses qui y figurent sont celles des membres, **déjà exportées** via `club_user`/`app_user` — hors art. 20. |

> ⚑ **Le périmètre ne se recopie plus.** Il est dérivé des métadonnées Doctrine filtrées sur
> `TenantOwnedInterface` (`RgpdExportService::clubScopedTables()`), marqueur déjà prouvé
> équivalent à la colonne `club_id`. La liste manuscrite qui existait avant avait dérivé de
> **9 tables** — dont `coach_wish` — et l'omission était **invisible** : la réponse restait 200
> et le JSON valide, la clé simplement absente. Une entité tenant nouvelle fait
> **échouer** le test tant qu'elle n'est pas explicitement exportée ou exclue.

### La purge ne se recopie pas non plus (BCK-24)

Même patron que l'export (§ ci-dessus) : `SeasonDataPurger` et `ErasedClubPurger` exposent chacun
leur liste d'entités purgées comme une source, jamais une copie — une liste manuscrite laisserait
une entité tenant nouvelle (`OpponentTravel`, P2-54) survivre à un « réinitialiser la saison »
**et** à un effacement RGPD sans qu'aucun test ne le voie (BCK-24).

Les deux purgers ne tiennent **aucune liste propre** : ils lisent la déclaration des familles
(`#[Family]` / `#[RefersTo]` sur chaque entité, lue par `App\Structure\FamilyCatalog`).
`backend/tests/Security/PurgeCompletenessTest.php` (step bloquant, cf.
`docs/testing/blocking-tests.md`) dérive du même catalogue et **exige** que toute entité
`TenantOwnedInterface` soit, pour chaque chemin, purgée ou déclarée épargnée avec sa raison :

- purge de saison (`SeasonDataPurger`) : `FamilyCatalog::purgedViaOwner()` (familles résolues
  par la saison de leur propriétaire, effacées d'abord), puis `::purgedWithSeason()` (par
  `club_id`+`season_id`, chaque enfant avant le parent dont il meurt) ; `SeasonDataPurger::HANDLED_APART`
  garde les cas particuliers (`holiday_reminder_log` bornée par la saison seule, la ligne
  `Season` elle-même) ; une famille épargnée porte `#[Family(keptAtSeasonPurge: …)]`.
- effacement du club (`ErasedClubPurger`) : chaque saison par la purge ci-dessus, puis
  `FamilyCatalog::purgedWithClub()` (niveau club, par `club_id`) ; une famille épargnée porte
  `#[Family(keptAtErasure: …)]` (`audit_log`, `coach_wish_token`).
- filet du catalogue : une famille de niveau club, saison, plan ou version qui n'entre dans
  aucune de ces listes, ne déclare aucune épargne et n'est pas un cas nommé (`Season`,
  `HANDLED_APART`, `FamilyCatalog::OUTSIDE_THE_PURGE_LOOPS` : `club`, `transition_reminder_log`)
  fait lever une `LogicException` qui la nomme — par exemple une famille qui désignerait son club
  par une association plutôt que par une colonne `clubId`, et sortirait sinon de l'effacement en
  silence.

Le compte rendu d'audit (`CLUB_PURGED` / `SEASON_RESET`, `rowsDeleted`) compte chaque ligne
effacée, créneaux et occupations d'un plan de période compris (l'ordre de purge les efface avant
leur plan, là où sa cascade les emportait hors du compte).

Une entité tenant nouvelle fait **échouer** ce test tant qu'elle n'est pas explicitement
couverte ou exclue — le même défaut par défaut que pour l'export.

### L'identité d'un coach (ligne `coach` de la saison)

Le nom, le mail, le téléphone et le genre d'un coach vivent sur sa ligne `coach`, une par saison
(ADR-0010 ; plus de table `person`). Ce que cela change pour les droits :

- **Qui lit, qui écrit, qui exporte** : le gestionnaire ET le Membre lisent le mail et le téléphone d'un coach (`/api/coaches`, écran `/structure` et étape Coachs) ; le gestionnaire seul les écrit, et un champ envoyé vide ou à null les efface (`CoachStateProcessor::writeIdentity`). Ni l'export du planning ni celui des matchs ne les portent (`CoachContactsNeverExportedTest`, non bloquant) ; l'export de portabilité du club (`GET /api/club/export`, gestionnaire seul) les garde, avec la table `coach` : c'est la reprise de ses données par le club (`RgpdExportCompletenessTest::testTheCoachIdentityIsExportedWithItsLine`).
- **Une ligne par saison, aucun lien** : « Préparer la saison suivante » recopie les cinq champs
  (`SeasonTransitionService::copyCoaches`), puis chaque saison vit seule. Supprimer un coach supprime son
  identité de la saison ; « Charger » une version d'avant ne la ramène pas. Rien à balayer : l'identité part avec
  sa ligne, par la purge de sa saison (`SeasonDataPurger`) ou l'effacement du club.
- **Une saison quittée ne garde que les noms** (ADR-0010) : la tâche de nuit `app:seasons:purge` efface le
  téléphone et le mail des coachs, et l'adresse et la position des gymnases, de la saison quittée (N-1),
  **30 jours après le début de la saison en cours** (`Structure/QuittedSeasonContacts::clear`, appelée par
  `PurgeSeasonsCommand`, même grâce que la purge des saisons plus vieilles ; `--no-grace` l'exécute aussitôt,
  `--dry-run` compte sans écrire). Restent : noms, genre, séances, plannings, temps de trajet. Exemple : la saison
  2027-2028 commence le 15 juillet 2027 ; le 14 août à 03:00, Paul garde son nom dans 2026-2027 et perd son 06 et
  son mail. Bornes : un club à une seule saison n'est jamais vidé ; la saison en cours et une saison future gardent
  tout ; un club de démonstration n'est vidé qu'à la vraie date (le jour de son horloge simulée ne compte pas).
  La date du premier passage réel est posée une fois dans `season.transition_data.contactsClearedAt` (lue par
  `/api/me`, `seasons[].contactsCleared`) : rejouée, la tâche n'écrit plus rien. Audit : `SEASON_CONTACTS_CLEARED`
  (`season.contacts_cleared`), identifiants de saison et comptes seuls, jamais un nom ni une adresse. **Les
  sauvegardes gardent les contacts effacés** pendant leur durée de conservation (§4 : 14 dumps locaux au plus,
  copie hors site effacée au bout de 30 jours) ; aucune restauration sélective.
  **Limites connues** : (1) `QuittedSeasonContacts::clear` ne vide que `coach` et `venue` ; la boîte d'un club à
  horloge simulée (`ClubMailboxMessage`, ligne P4-16 du tableau) peut garder les adresses de coachs de la saison
  quittée, jusqu'au reset de la démo ou à la désactivation de l'horloge (qui la vident). (2) La commande prend la date
  réelle, alors que le statut archivé d'une saison se calcule sur la date simulée : une démo à date figée peut voir sa
  saison quittée vidée tout en la gardant modifiable, et des contacts ressaisis ne seraient plus revidés (drapeau posé). Preuve :
  `Security/QuittedSeasonContactsTest` (bloquant) et la feature `une-saison-quittee-ne-garde-que-les-noms.feature`.
- **Effacement du club** : `ErasedClubPurger` efface d'abord, par `club_id`, les lignes de saison dont la
  saison n'existe plus (`season_id` n'a aucune clé étrangère : aucune purge de saison ne les voit), pour qu'un coach
  orphelin ne garde ni son nom ni ses contacts. Seules les familles `purgedWithSeason()` y passent, pas les
  `purgedViaOwner()` d'une saison disparue.
- **Effacer UNE personne** (art. 17) : commande de support `app:people:erase` (`App\Command\ErasePersonCommand`,
  options dans `backend/docs/commands.md`), aucune route ni écran. **La personne est désignée par chacune de ses
  lignes de coach** (`--coach` répété, une par saison où elle entraîne) : `App\Structure\PersonEraser::erase($clubId,
  $coachIds)` joue tout dans une transaction, sous le contexte du club, sur toutes les saisons du club (lecture seule
  comprise). Une ligne inconnue ou d'un autre club : refus (code 1), rien ne bouge.
  - **Homonymes et même contact** : une ligne du club, toutes saisons, qui n'est pas désignée n'est JAMAIS effacée ;
    la sortie la nomme par identifiant, `--dry-run` compris, pour que le support relance avec elle si c'est la même
    personne. Deux repérages : le même nom (`sameNameCoachIds` : elle peut être une homonyme) et le même e-mail
    (casse et espaces ignorés) ou le même téléphone (`sameContactCoachIds`, `PersonEraser::sameContactCoachIds` :
    un nom corrigé d'une saison à l'autre ne la cache plus). Un e-mail ou un téléphone absent ou vide n'est jamais
    « le même » ; la requête est bornée au club (`club_id` en clause), un même contact dans un autre club n'est
    jamais signalé.
  - **Limite écrite** : le support vérifie lui-même qu'il a désigné toutes les lignes de la personne si elles
    n'ont ni le même nom ni le même contact (nom corrigé ET e-mail ou téléphone changés).
  - Ce qui est **effacé** : les lignes `coach` désignées (cascade de suppression d'un coach), le commentaire de leurs
    doléances, leurs jetons de collecte (resynchronisés), leurs diagnostics qui portent leur identifiant, leurs
    liens de coach principal, de joueur et leurs règles dans les copies du froid des versions (`schedule_state`),
    les messages de la boîte d'un club de démonstration qui leur sont adressés (`ClubMailboxMessage`), les PDF
    stockés des versions du club (`PdfGenerator::deleteRendersOf`) et l'adresse de rendu remise à vide sur la
    version et la saison, le cache des demandes du club (`cache.schedule`). Les séances restent, sans coach. Toutes
    les graphies du nom des lignes désignées sont effacées.
  - **Ce qui est remplacé par « Personne supprimée »** (`PersonEraser::PLACEHOLDER`), par une seule règle :
    **par identifiant** (ligne de ses rôles dans une demande figée, nom de ses règles de portée coach,
    libellé de tout tableau portant `constraintId` d'une de ses règles) ; **par texte** (demandes figées
    dont l'empreinte est réalignée, diagnostics, contexte des signalements, génération en échec comprise,
    sujet et corps des autres messages de la boîte de démonstration) : son nom composé « prénom nom », mot
    entier, casse ignorée. **Un nom réduit à un seul mot n'est JAMAIS remplacé par texte** (il se
    retrouverait dans le nom d'une autre personne). Ses règles sont relevées par identifiant AVANT la
    cascade : leur nom exact est remplacé dans les diagnostics et signalements même sans son nom composé
    (« Indispo Camille mardi »). Le remplacement par texte ne sait pas distinguer une homonyme non désignée : son
    nom, dans le texte des versions figées et des diagnostics, est réécrit aussi (perte de texte, pas une fuite) ;
    sa ligne, ses règles et sa place dans les demandes restent. Aucun autre club n'est lu. Une erreur du moteur
    d'expressions annule la transaction.
  - **Dans les demandes figées des versions déjà générées**, le nom de la ligne reste (par identifiant, c'est le
    libellé de la ligne) ; le mail et le téléphone n'y ont jamais figuré.
  - **Verrous** : `ClubGenerationLock` et `MatchPlacementLock` du club sont pris ; tenus, l'effacement est
    refusé (`PersonErasureBlockedException`, rien ne bouge, code retour 1). Les fichiers PDF et le cache,
    hors base, sont traités après la validation ; un arrêt entre les deux se rattrape par
    `app:people:erase --club <uuid> --sweep-files`.
  - **Audit** : `AuditAction::PERSON_ERASED` (`person.erased`), identifiants et comptes seuls, jamais un nom
    ni une adresse ; **acteur non tracé** (la commande de support n'a pas d'utilisateur connecté).
  - **Limites écrites (non nettoyé)** : `feedback.message` (texte libre du signalement) et les règles
    d'équipe ou de club nommées à la main avec le nom ; la capture d'écran d'un signalement (purgée à 90
    jours) ; `constraint_conflict` (hors périmètre : rien ne l'écrit) ; le prénom seul dans les textes
    libres et dans le récapitulatif de la boîte de démonstration (données fictives) ; un export PDF en cours
    pendant l'effacement peut recréer un fichier (relancer `--sweep-files`, ou arrêter le worker avant) ;
    logs, Sentry, messages Messenger en échec et caches autres que `cache.schedule`, non vérifiés ; les
    mails déjà partis et les sauvegardes jusqu'à leur rotation (§4).
  - Preuve : `Security/PersonErasureLeavesNoTraceTest` (bloquant) et la feature
    `effacer-une-personne-efface-tout.feature` (suite Behat `effacement-personne`).

### L'adresse d'un gymnase (`venue`)

L'adresse et la position d'un gymnase vivent sur sa ligne de saison `venue` (ADR-0010), et ses temps de trajet
dans `venue_travel_time`, une ligne par saison entre deux gymnases. C'est une donnée d'établissement, pas une
donnée de personne ; elle suit la vie de la saison :

- **Conservation** : la purge d'une saison (remise à zéro, `app:seasons:purge`) emporte ses gymnases, adresse et
  temps de trajet compris ; « Dissocier » de la salle fédérale vide adresse, position et temps du gymnase dans sa
  saison. Aucun balayage à part : rien n'est partagé entre saisons. L'adresse et la position de la saison quittée
  partent plus tôt, 30 jours après le début de la saison suivante (voir « L'identité d'un coach », saison quittée) ;
  le nom et les temps de trajet restent.
- **Effacement du club** : `Venue` et `VenueTravelTime` sont de niveau saison (`#[Family(Level::SEASON)]`), purgés avec les
  lignes de saison orphelines comme les coachs ; gardé par `PurgeCompletenessTest`.
- **Export** : `venue` et `venue_travel_time` sortent dans l'export des données du club (dérivées de
  `TenantOwnedInterface`, jamais exclues) — gardé par `RgpdExportCompletenessTest::testTheVenueAndItsTravelTimesAreExported`.

## 3. Mécanismes clés (pointeurs code)

- **Anonymisation** : `AccountErasureService` — email → `deleted-{id}@anonymized.invalid`, hash aléatoire, transactionnel, memberships désactivés club-par-club sous GUC RLS. **P4-77** (ceinture) : `MembershipController` refuse en 409 de réactiver ou approuver une adhésion dont `User::anonymizedAt` est posé — ressusciter une identité anonymisée est impossible même si une pending y échappait. **BCK-34** : l'horodatage d'effacement est posé sur l'horloge **réelle** (`#[Autowire(service: 'app.clock.real')]`) — la date simulée d'un club démo ne peut ni raccourcir ni allonger ce délai.
- **Purge club différée** : `Club.erasureScheduledAt` (+30 j) est posée quand le DERNIER GESTIONNAIRE actif s'efface (geste `DELETE /api/me` ou purge d'inactivité/d'orphelin, `AccountErasureService`) — des Membres restants n'y changent rien, et l'effacement d'un Membre ne ferme jamais un club. `PurgeErasedClubsCommand` revalide à l'échéance SOUS le verrou d'approbation du club (`club-approval:<code FFBB>`, celui d'une reprise) : auto-annule (`ClubWinBackService::cancelClosure`, audit `CLUB_CLOSURE_CANCELLED`) si un gestionnaire actif est revenu, et **retient la purge tant que le rappel J-7 n'est jamais parti** (`erasureReminderSentAt` nul) : échéance repoussée de 7 jours, rappel remis à zéro, jamais retenue pour toujours — jamais de destruction sans préavis réellement envoyé. `/api/me.club.closingOn` (date) porte la fermeture tant qu'aucun gestionnaire actif n'existe. Une invitation GESTIONNAIRE acceptée (`PublicInvitationController`) annule aussi la fermeture ; une invitation Membre non. Fiche FFBB épargnée, état d'abonnement vidé, **adresse du siège remise à `NULL`** (RGPD-02 — pas de l'identité publique FFBB) (`ErasedClubPurger`).
- **Préavis compte orphelin** (P4-301) : `OrphanAccountNotifier` horodate aussi sur l'horloge réelle (même garde BCK-34), comptes démo exclus par le drapeau `is_demo` (SEC-28).
- **Vérification d'e-mail, approbation de club, consentement, dernière connexion** (P4-304) : `EmailVerifier`/`EmailVerificationService` (TTL + `emailVerifiedAt`), `ClubApprovalController` (péremption de la demande), `RegisterService` (`termsAcceptedAt`) et `LoginSuccessListener` (`lastLoginAt`) sont des routes publiques ou déclenchées par un JWT — `TenantFilterListener` y pose `_club_id` dès qu'un JWT est présent, donc un gestionnaire de club démo y ferait suivre sa date simulée sans l'horloge réelle explicite (`app.clock.real`, même garde BCK-34).
- **Win-back** : ré-inscription sur l'ARA d'un club sans gestionnaire actif (`ClubRepository::findRealByFfbbCode`, démos ignorées) n'inscrit plus directement (décision fondateur 2026-10-03) — elle ouvre une demande `club_pending`, approuvée par le contact officiel FFBB (même porte que la création d'un club neuf) ; à l'approbation, `ClubApprovalService::approve` appelle `ClubWinBackService::reprise` (gestionnaire `admin` actif d'office, re-seed si le workspace a été purgé). Rappel J-7 avant la suppression définitive au contact officiel : `app:clubs:erasure-remind` (`ClubErasureReminderCommand`, job quotidien `AdminJobCatalog`), idempotent via `Club.erasureReminderSentAt`. **Préavis de fermeture aux Membres restants** (J0 à l'effacement du dernier gestionnaire, J-7 par la commande) : `MembershipRequestMailBuilder::buildClubClosing`, envoyés AUX MEMBRES ACTIFS D'ABORD puis à l'adresse officielle (annuaire FFBB, repli `Club.contactEmail`) — l'absence d'adresse officielle ne prive jamais les Membres de leur préavis ; le stamp `erasureReminderSentAt` n'est posé qu'après au moins un envoi accepté. Un préavis d'inactivité (23 mois) nomme le club dont le compte est le dernier gestionnaire actif (`InactivityMailBuilder`).
- **Demandes d'adhésion** (chantier Membre) : `MembershipRequestNotifier` (APRÈS commit, best-effort) prévient les gestionnaires ACTIFS d'une demande en attente — jamais un Membre —, un mail par transaction listant nom et e-mail des demandeurs ; plafond par club (`membership_request_notify`, 5/jour, puis UNE synthèse `membership_request_digest`, puis silence). Le nom saisi par l'inconnu passe par `MailSafeName` (aucun lien, adresse ni domaine n'atteint le sujet ni le corps ; un nom inexploitable devient « Un demandeur »). Le demandeur apprend l'issue (accepté avec son rôle, refusé) en un mail. Aucune nouvelle donnée personnelle stockée.
- **Demande de rôle gestionnaire** (chantier Membre, PR 3) : deux horodatages sur la ligne d'adhésion, `club_user.manager_requested_at` et `manager_request_escalated_at`, et `club.purge_hold_until` (retenue de purge, au plus jusqu'à l'échéance de la demande). Les deux horodatages sont **exportés** à l'art. 15 (`RgpdExportService`, bloc des adhésions) ; ils sont effacés à la promotion, au refus, à l'annulation, à la reprise, à la désactivation et à l'effacement du compte (`AccountErasureService`), et la demande officielle vivante du compte effacé passe `cancelled` (lien 404). **Audit, ids seuls** (jamais nom ni adresse) : `MEMBERSHIP_ROLE_REQUESTED`, `_REQUEST_CANCELLED`, `_REQUEST_ESCALATED`, `_GRANTED`, `_REFUSED` (champ `source` : `manager`, `official_address`, `invitation`). Sortie nommée : à l'escalade (cron) ou pour un club en fermeture, l'adresse officielle FFBB est lue, bornée par le seau `manager_role_request_official` du club.
- **Membre en lecture** (chantier Membre, PR 2) : un Membre lit les campagnes de doléances (état de réponse, adresse du coach) mais **jamais le lien personnel** d'un coach — le secret qui permettrait de répondre à sa place n'est servi (`CoachWishCampaignPresenter::toResource(…, includeTokens)`) qu'à un gestionnaire prouvé, ni dans la campagne ni dans l'aperçu. L'export reste ouvert au Membre.
- **Activité** : `LoginSuccessListener` (throttlé 1 écriture par jour calendaire Europe/Paris, par utilisateur, best-effort — l'authenticator JWT déclenche l'événement à chaque requête). `app_user.last_login_at` avance pour TOUT compte, adresse de `APP_ACTIVITY_EXCLUDED_EMAILS` comprise : cette liste ne fait taire que la « Dernière activité » des clubs dans la console, jamais la trace de rétention.
- **Audit** : `AuditTrail` (INSERT DBAL + SAVEPOINT, no-PII) ; append-only tenu par la DB (aucune policy UPDATE/DELETE) ; horodatage sur l'horloge réelle (BCK-34, même raison) ; lecture = future console superadmin (SA1).
- **Retraits système audités** (fermetures de gymnase) : enregistrer, re-dater ou élargir une fermeture retire des verrous HARD et des réservations de plans de période sans geste manuel sur chacun (`ClosurePinRemover`, cf. ADR-0002). Chaque retrait laisse sa trace, ids seulement : `LOCK_CHANGED` par verrou (`before`/`after`) et `ENTITY_DELETED` par réservation, tous deux avec `{cause: 'venue_closed', constraintId}`. L'acteur est le gestionnaire connecté. Rien n'est remis à la suppression de la fermeture : l'audit en est la seule mémoire.
- **Consentement** : requis au register (400 sinon, validation payload-only = enumeration-safe A3) ; version des textes = `AuthController::TERMS_VERSION`.

## 4. Doctrine backups (**livrée** — cf. `docs/ops/backup-restore.md`)

Les sauvegardes contiennent des données effacées : purge **naturelle par rotation**, **aucune
restauration sélective** de données effacées (une restauration complète post-incident ré-exécute
les purges au cron suivant — les champs `anonymizedAt`/`erasureScheduledAt` restaurés
re-déclenchent les mécanismes). Trois mécanismes réels, aucun « 60 jours » :

- **local** : `DatabaseBackupCommand::RETENTION` = 14 dumps EN NOMBRE (14 nuits d'activité, non
  borné en jours — le tick saute les nuits sans activité) ;
- **bucket `amateo-backups` (`nl-ams`)** : règle `expiration-dumps-30j`, version courante 30 j
  (`docs/ops/backup-restore.md` §4bis) ;
- **snapshots VM** : non confirmés (`backup-restore.md` §4).

Le texte public (`landing/vos-donnees.html`, `PrivacyPage`) ne promet donc que ce qui est vrai des
trois : données sorties des sauvegardes « à mesure qu'elles sont remplacées par de plus récentes »,
copie hors site effacée au bout de 30 jours. Borner le local par l'âge : ligne de roadmap (P4-548).

## 5. Logs & PII

- Backend : sweep 2026-07-11 — aucun email/nom dans les `logger->…` (codes FFBB publics, ids,
  messages d'exception). Règle : **jamais d'email/nom dans un log** ; les ids suffisent.
- Engine : les access-logs uvicorn contiennent des IPs (données perso) — la **rotation** est posée
  par l'ancre `logging` de `docker-compose.prod.yml` (cf. `docs/ops/prod-stack.md`) ; la **durée de
  rétention** reste à confirmer côté hébergeur.
- Mercure : payloads `{status, score, unplaced, warnings}` — pas de PII.
- **Sentry (front, `@sentry/react` v11)** : erreurs uniquement, **collecte minimale EXPLICITE** —
  aucune PII envoyée. En v11 `sendDefaultPii` a disparu et un `dataCollection` non défini collecte
  TOUT par défaut (IP, utilisateur, cookies, en-têtes, corps de requête) ; on fige donc chaque
  catégorie au niveau le plus restrictif dans `buildSentryOptions`
  (`frontend/src/app/sentry.ts`, `userInfo: false` → pas d'`ip_address`), verrouillé par
  `frontend/src/test/sentryOptions.test.ts` (détail : `docs/ops/observability.md` § Sentry front).
  Côté backend, les refus HTTP < 500 sont filtrés (`before_send`, même doc).
- **Doléances (#10)** : le **commentaire libre** d'une doléance est un champ à contenu non maîtrisé
  (le coach y écrit ce qu'il veut, potentiellement des données personnelles) — **jamais loggé**,
  jamais inclus dans un payload Mercure ni dans un message d'erreur.
  Les absences saisies pour le staff (`CoachWish.staffUnavailability`) portent l'identifiant du coach et ses jours : la suppression d'un coach retire sa ligne (`CoachWishStaffLineStep`). « Charger » fait de même pour un coach absent de la version chargée, avant d'effacer la structure ; un coach présent dans cette version garde sa ligne.
- **Sentry (diagnostic d'erreurs, inerte tant que le DSN est vide)** : chaque événement envoyé porte
  l'**identifiant INTERNE de l'utilisateur** (pseudonyme — jamais email/nom/IP) et le **code FFBB du
  club** en tag `club_ffbb` (identifiant public FFBB), posés explicitement côté back
  (`App\Sentry\BeforeSend`) et front (`useApplySentryIdentity`) — décision fondateur 2026-10-06,
  finalité **diagnostic** (rejouer un bug). Collecte minimale maintenue : `send_default_pii: false`
  et `dataCollection` restrictif → **aucune autre donnée** (pas d'IP, de cookies, d'en-têtes ni de
  corps de requête). Base légale : intérêt légitime (fiabilité du service). Détail de la chaîne :
  `docs/ops/observability.md`.

## 6. Reste à faire (hors P0-1)

- Textes juridiques finaux (CGU, politique, DPA) — fondateur/juriste, avant commercialisation.
  Les phrases de délais de `PrivacyPage` (sauvegardes, effacement de l'espace du club) ont été
  reformulées pour s'aligner sur `landing/vos-donnees.html` **sans changer** `TERMS_VERSION` : les
  délais annoncés sont les mêmes (30 jours de reprise, copie hors site 30 jours), la reformulation
  n'est pas substantielle (décision de la PR vitrine).
- Mécanisme d'opposition outillé pour les contacts FFBB (avec l'annuaire adverse) — pas encore construit.
