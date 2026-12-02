# Console superadmin — authentification, télémétrie et API de supervision

> **État courant** : SA0, SA1, la console read-only SA2, le socle
> d'historisation SA3-A, la supervision SA3-B, la planification fiable SA3-C et
> les relances d'imports SA3-D sont livrés — **plus SA2-stats (usage produit, §SA2 API),
> le tableau de capacité solveur (§Capacité), SA4 v1 (catalogue d'actions support,
> §Actions de support), l'alerting santé + data-freshness (§Fraîcheur des données et
> alerting), la console réorganisée en **5 onglets** avec pastilles d'alerte « à vérifier »
> sur Santé/Incidents (§Organisation de la console), monitoring conteneurs/dépendances
> externes + les journaux read-only audit / échecs async / erreurs système
> (§Journaux read-only) + heartbeats cron & pdf-worker, et le pilotage des deux comptes de
> démonstration (§Démos — console de pilotage), et les stats par club avec le signal
> « club qui coince » sur la ligne dépliable de l'onglet Clubs (§Supervision read-only
> SA2 — API parc et solveur, §Écran de supervision React SA2), et la « mise en prod programmée »
> — API `/api/admin/deployments*` + `app:deployment:tick`, écran console (onglet Exploitation) et
> bandeau d'annonce côté clubs, **complète depuis le 2026-10-19** : le tick attend la fin des
> générations/placements en cours (plafonné 10 min), les quatre guichets de solve refusent 409 dès
> l'heure H d'un déploiement actif, et GitHub injoignable se dégrade proprement côté console
> (§Mise en prod programmée)**. Le redémarrage de conteneur depuis l'UI a été étudié puis **retiré**
> (socle `docker.sock` non transposable en prod — voir console-superadmin.md). Les actions
> cross-tenant restent dans [`../evolution/console-superadmin.md`](../evolution/console-superadmin.md).

Le frontend React SA0 est livré sur `/admin` : client HTTP à cookie de session
séparé, store admin en mémoire uniquement, login mot de passe/TOTP, garde de route, shell
de console et logout CSRF. Il ne lit ni ne persiste le JWT club.

**La console a une palette PROPRE, hors du système de jetons de thème de l'app.** `AdminShell`
et `AdminAuthLayout` sont câblés sur des jetons `--console-*` (`bg-console-surface`,
`text-console-text-strong`, accents `--console-accent`/`--console-warning`…, catalogue et règle
d'aliasing dans [`frontend-components.md`](../../frontend/docs/frontend-components.md)), jamais
sur `--background`/`--foreground` (`src/index.css`) qui varient avec le mode clair/sombre
applicatif — c'est une esthétique assumée pour une surface à persona fondateur, pas une dérive
(décision fermée, [`etat-des-lieux.md`](etat-des-lieux.md) §2). Les deux racines portent aussi
`scheme-dark` (`color-scheme: dark`) pour que les contrôles NATIFS — popup d'un `<select>`,
calendrier `date`/`datetime-local`, flèches d'un `number` — se dessinent en sombre (sans lui, la
liste ouverte d'un `<select>` sortait blanche sur texte blanc, retour fondateur 2026-10-18) ; un
contrôle rendu dans une modale portalée vers `document.body` n'hérite pas de la racine et porte
`scheme-dark` lui-même (select de la modale d'actions, `AdminDashboardPage.tsx`) ; gardé par
l'e2e `modal-reachability.spec.ts` (`colorScheme` calculé). Conséquence directe : une
primitive partagée qui consomme les jetons de **thème** par défaut (ex. `EmptyHint`/`EmptyBlock`,
`text-muted-foreground`) doit demander sa peau `console` explicitement (prop `variant`, foyer
`shared/lib/surfaceSkin.ts::SurfaceSkin`, même patron que les onglets) pour rendre juste sur cette
surface — les 18 empty states admin l'ont fait (P4-149, soldé 2026-10-22 option 1, trace
[`etat-des-lieux.md`](etat-des-lieux.md) §3). `AdminAuthLayout` n'offre
**aucune** bascule de thème — cette surface a sa propre palette `--console-*`, indépendante du
mode clair/sombre applicatif, donc une bascule `.dark` n'y changerait rien ; les bascules
publique (`AuthLayout`) et applicative (`AppLayout`) restent, hors de cette surface.

## Identité et frontière de sécurité

- `SuperAdmin` est une identité globale séparée de `User` et `ClubUser` ; elle ne porte
  aucun club, rôle tenant ou saison.
- Le firewall Symfony stateful `admin` couvre exclusivement `/api/admin/**` et utilise
  `SuperAdminProvider`. Un JWT club présenté à cette surface reste anonyme et reçoit 401.
- Les identités et l'audit sont lus/écrits par la connexion Doctrine `admin`, seule porte
  autorisée à franchir RLS. Le rôle runtime `app_user` n'a aucun privilège sur
  `super_admin`, `admin_audit_log` ou `admin_job_run`.

## Parcours d'authentification

1. `POST /api/admin/auth/password` reçoit `{email,password}`. Une réponse 200 crée un
   challenge de session de cinq minutes mais n'authentifie pas encore l'appelant.
2. `POST /api/admin/auth/totp` reçoit le code RFC 6238 à six chiffres. Un code valide
   régénère la session et crée le token `ROLE_SUPER_ADMIN`.
3. `GET /api/admin/auth/me` hydrate la session séparée.
4. `POST /api/admin/auth/logout` exige `X-CSRF-Token`, invalide la session et répond 204.

**Le contrôle CSRF est CENTRAL depuis SEC-18 (2026-08-07).** `AdminCsrfListener`
(`kernel.request`, priorité 6 — après le firewall et le listener tenant) exige le jeton sur
**toute méthode non sûre** sous `/api/admin`, que le contrôleur y pense ou non. Deux
exemptions, et deux seulement : `POST /api/admin/auth/password` et `POST /api/admin/auth/totp`
— les portes de connexion, qui précèdent toute session porteuse de jeton (leur défense est
ailleurs : throttle par IP, mot de passe, puis TOTP obligatoire). Les appels
`AdminSessionCsrf::isValid()` restés dans les contrôleurs deviennent une seconde barrière.
Ce n'était pas un trou — les quatre écritures existantes l'appelaient toutes — mais un piège :
le premier endpoint ajouté sans copier la ligne naissait sans protection, en silence.
`AdminRequestBoundaryTest` ÉNUMÈRE le routeur et exige un 403 sans jeton sur chaque écriture
admin : une route ajoutée demain est couverte le jour où elle est ajoutée.

Les deux étapes publiques partagent une limite glissante de 5 tentatives par IP sur
15 minutes. Les erreurs d'identifiant, de mot de passe et de compte désactivé ne révèlent
pas l'existence du compte. L'état `enabled` est revalidé à chaque restauration de la
session : désactiver une identité révoque donc aussi ses sessions existantes.

## MFA et création de compte

`app:superadmin:create <email>` demande et confirme interactivement un mot de passe
conforme à la politique serveur (12 caractères, une majuscule et un caractère spécial),
crée l'identité, puis affiche une seule fois la clé Base32 et l'URI
`otpauth://` à enregistrer dans une application compatible TOTP. Le secret stocké est
chiffré en AES-256-GCM avec une clé dérivée de `APP_SECRET`.

## Audit et garanties

Chaque réponse `/api/admin/**`, succès comme refus, ajoute une ligne avec acteur éventuel,
route, méthode, statut et horodatage. Aucun corps de requête, mot de passe, code ou secret
TOTP n'est journalisé. Si l'écriture d'audit échoue, la réponse devient 503 et la session
admin est invalidée : la surface échoue fermée.

La non-régression de l'axe auth/memberships est dans `SuperAdminAccessTest` (`phase1`) ;
les primitives TOTP et le fail-closed audit ont leurs tests unitaires.

## Capture métriques SA1

- `solver_metrics` conserve une ligne immutable par tentative de génération : club,
  schedule, issue terminale (`COMPLETED`, `FAILED` ou `INFEASIBLE`), durée solveur, taille du problème, conflits, score,
  version du solveur et horodatage.
- La table porte `club_id`, est sous RLS `FORCE` et respecte `TenantOwnedInterface`.
  Le rôle runtime ne peut jamais lire les métriques d'un autre club ; la connexion
  `admin` les lira pour les agrégations SA2.
- `Club.lastActivityAt` est mis à jour (1) par le listener d'authentification, au plus une
  fois par jour calendaire Europe/Paris **et par utilisateur** — plusieurs utilisateurs d'un
  même club écrivent chacun leur trace ; un utilisateur de plusieurs clubs marque tous ses
  clubs où son adhésion est active —, sauf pour l'adresse de `APP_ACTIVITY_EXCLUDED_EMAILS`
  (compte interne : sa trace `app_user.last_login_at` avance, ses clubs non) ; (2) à la mise
  en file de toute génération (`/generate`, `/regenerate`, `/fill` —
  `ClubActivityTrace::markGeneration`, dans la transaction du guichet, après ses gardes : une
  génération refusée ne marque pas), à l'horloge réelle, compte exclu compris ; « Charger une
  version » (`/load`, aucun solve) n'est pas une génération. La rétention six mois,
  le partitionnement mensuel et la purge sont reportés au lot d'exploitation dédié.

## Supervision read-only SA2 — API parc et solveur

Deux routes protégées par la session `ROLE_SUPER_ADMIN` exposent des agrégats calculés
sur la connexion Doctrine `admin`. Elles ne positionnent jamais `app.club_id` et ne
réutilisent ni le firewall ni le JWT club :

- `GET /api/admin/overview` retourne le nombre de clubs opérationnels, actifs à 7/30
  jours, nouveaux sur 7 jours et désabonnés, ainsi que les métriques solveur des 30
  derniers jours (volumes, issues, taux `INFEASIBLE`, p50/p95 et série journalière).
  Il porte **aussi** un bloc `usage` (**SA2-stats**, adoption produit du parc) :
  `plansByType` (plans par type, dont validés), `timeToFirstValidation` (délai jusqu'à
  la première validation, par périmètre), `solverByPlanType` (volumes et p50/p95 par
  type de plan) et `clubSizes` (répartition par tranche de taille, avec la médiane de
  gymnases) ;
- `GET /api/admin/clubs?page=1&limit=25&query=...` recherche sur nom, slug ou code FFBB
  et retourne une liste paginée avec dates d'activité (`createdAt`, `lastActivityAt`, en
  RFC 3339 — `2026-11-10T23:30:00+00:00`), saison courante, volumétrie active
  de la saison et indicateurs solveur sur 30 jours. `limit` est borné à 100 et `query` à
  100 caractères. **L'offre est rendue en deux vérités distinctes** :
  `subscription` et `nextSubscription` (la ligne d'abonnement de la saison courante et celle de
  la saison suivante, chacune `{seasonYear, planCode, planName, tierCode, paidAt, origin}` ou null
  sans ligne ; « suivante » = l'année que la bascule créera, règle de `ClubSubscriptionWriter`) et
  `effectivePlan` (l'offre qui S'APPLIQUE, calculée par la même règle que `PlanEntitlements` :
  payante/bêta effective seulement si cette ligne est réglée, sinon Découverte ; club sans
  saison → pivot sur l'horloge réelle). `teamsCounted` est le nombre d'équipes que le plafond du
  palier compte (toutes celles de la saison courante, désactivées comprises) ; `maxTeams` est le
  plafond de ce palier (`null` = illimité ou sans palier, `AdminMonitoringService`, schéma
  `AdminMonitoringPaths`) : la ligne du club dit « N équipes pour une offre limitée à M » quand
  `teamsCounted` le DÉPASSE (au plafond pile, rien). `plan` et
  `paidSeasonYear` ne sont plus servis.
  ⚠ **Limite** : pour un club de démonstration à date simulée, `subscription` pivote sur sa saison
  mais `nextSubscription` calcule « aujourd'hui » sur l'horloge RÉELLE
  (`AdminMonitoringService`), donc peut différer de l'année que `set-plan --paid-season next`
  écrit (qui pivote sur la date simulée).
  ⚑ Le champ `planId` n'existe plus : le badge console affiche l'effective, et la ligne du club
  dit l'offre de la saison en cours, son palier, le nombre d'équipes comptées, la date et l'origine
  du règlement, puis la saison suivante si elle a une ligne. Un club démo n'a AUCUN cas spécial ici : badge =
  vérité comptable, le chip « Démo » porte déjà « droits pleins » (décision fondateur).
  **Stats par club (PR2)** : chaque élément porte aussi `members` (`{active, pending}` — `pending`
  = `is_active=false` et `deactivated_at` NULL), `onboarding` (`{completed, ffbbTeamsImportedAt,
  socleChosen}` — `socleChosen` lit le plan SEASON de la saison courante), `creditsUsed` et
  `feedback.untreated`. Zéro donnée personnelle, uniquement des compteurs. Un champ `stuck` —
  `null` ou `{reasons: string[]}` — porte le signal « club qui coince », calculé en PHP par
  `AdminMonitoringService::stuck()` via l'horloge injectée (jamais `NOW()` SQL) sur quatre
  raisons indépendantes, cumulables : onboarding ouvert plus de 5 jours sans aucune génération ;
  dernière génération `FAILED`/`INFEASIBLE` (lue sans la fenêtre de 30 jours) ; aucune activité
  depuis plus de 14 jours ; des générations ont eu lieu mais le socle de saison n'a jamais été
  validé (`first_chosen_at` NULL). Un club de démonstration ou désabonné n'est jamais signalé.
  La console affiche `lastActivityAt` en **jours calendaires Europe/Paris** (« Aujourd'hui »,
  « Hier », « Il y a N jours », « Jamais » ; la date exacte et le sens au survol) — même fuseau
  que le throttle d'écriture, et à la date RÉELLE (la console relâche l'horloge simulée d'un
  club démo). Deux écarts déclarés : l'alerte « plus de 14 jours » compte en blocs de 24 h, la
  colonne en jours calendaires — elles peuvent différer d'un jour ; « aujourd'hui » côté
  console est le jour LOCAL du navigateur — ouverte hors du fuseau Paris entre minuit Paris
  et minuit local, la colonne lit ±1 jour (la console se consulte depuis la France).

La « saison courante » est la saison couvrant la date du jour ; en son absence, l'API
retourne la saison la plus récente. Toutes les lectures sont auditées par la garantie
fail-closed SA0. `SuperAdminAccessTest` couvre le rejet d'un JWT club et la lecture
cross-tenant par un superadmin authentifié.

## Santé technique SA2

`GET /api/admin/health` exécute des sondes read-only bornées sur la base admin, Redis,
l'engine et Mercure. Il expose également le backlog et les échecs des transports
Messenger, le nombre de retries depuis minuit UTC, et le dernier heartbeat du worker.

Le worker écrit au plus un heartbeat toutes les 10 secondes dans le cache Redis, avec
une expiration à 60 secondes. L'API le considère `up` jusqu'à 30 secondes ; une absence
de heartbeat est `unknown`, un heartbeat trop ancien est `down`. Messenger passe
`degraded` dès qu'un message est dans la failure queue ou que le backlog atteint 100.

Chaque sonde réseau a un timeout court. Une dépendance indisponible ne fait jamais tomber
l'endpoint : son composant passe `down`/`unknown` et le statut global devient `degraded`.
Les erreurs, DSN et URL internes ne sont jamais incluses dans la réponse. La route reste
protégée et auditée comme toutes les routes `/api/admin/**`.

## Écran de supervision React SA2

La route protégée `/admin` consomme les trois lectures SA2 sans réutiliser le JWT ni le
store club. Elle présente les indicateurs du parc et du solveur, la série quotidienne,
les sondes d'infrastructure, l'état Messenger/worker et la liste paginée des clubs.
La recherche par nom, slug ou code FFBB est envoyée à l'API ; aucun filtrage cross-tenant
n'est réalisé côté navigateur. Chaque ligne de club est **dépliable** (`aria-expanded`, PR2) :
repliée, elle montre la première raison du signal « club qui coince » le cas échéant ; dépliée,
elle détaille membres, onboarding, crédits consommés et signalements non traités (lien vers
l'onglet Incidents), ainsi que **toutes** les raisons du signal. Aucune pastille d'onglet n'est
posée pour ce signal — il reste visible seulement en dépliant la ligne.

La santé est rafraîchie toutes les 30 secondes, l'overview toutes les 60 secondes, et le
bouton « Actualiser » invalide TOUTES les requêtes `admin-*` de la console — toutes sections
confondues (demandes d'inscription, adhésions, jobs, référentiels, signalements, erreurs
système…) — SAUF `admin-session` (la re-demander déconnecterait le superadmin) ; un prédicat
partagé (`isRefreshableAdminQuery`, `AdminDashboardPage.tsx`, #22 2026-10-22) pilote à la fois
l'invalidation du clic et l'état « en cours » du bouton (`useIsFetching`). Chaque flux conserve
ses propres états chargement, erreur et vide afin qu'une sonde indisponible ne masque pas les
autres informations. SA2 ne déclenche aucune mutation ou action de support.

## Socle d'exécution des jobs SA3-A

La table globale `admin_job_run`, accessible uniquement par la connexion Doctrine
`admin`, conserve pour chaque exécution la clé du job, la commande allowlistée, l'origine,
le statut, les horodatages, la durée et le code de sortie. Elle ne stocke ni sortie
console ni texte d'exception afin de ne pas transformer la télémétrie en journal de
données métier.

`app:jobs:run <clé>` est l'unique wrapper opérationnel. À sa livraison, SA3-A a repris
telles quelles les tâches que `cron-runner` exécutait déjà chaque heure : rappels de
périodes et de transition, réconciliation des générations bloquées, purges des comptes
non vérifiés, clubs effacés, comptes inactifs, anciennes saisons et audit. Le catalogue
s'est étoffé depuis (alertes santé & fraîcheur, sauvegarde base, digest des doléances
coach, imports calendaires) — **`AdminJobCatalog` fait foi**, il est la seule source de
la liste. Un verrou advisory PostgreSQL empêche le chevauchement d'un même job ; une
tentative `running` abandonnée est marquée `interrupted` au prochain démarrage acquis.

SA3-A ne changeait pas la cadence existante ; SA3-C la remplace par les horaires décrits
ci-dessous. SA3-D ajoute les deux relances de référence décrites plus bas.

## Supervision read-only des jobs SA3-B

`GET /api/admin/jobs`, protégé par le firewall et la session superadmin séparée, rapproche
le catalogue fermé de la dernière ligne `admin_job_run` de chaque job. La réponse expose
la clé, le libellé, la commande, la cadence déclarée et, lorsqu'elle existe, la dernière
exécution avec son statut, son origine, ses dates, sa durée et son code de sortie. Un JWT
club ne peut pas accéder à cette route.

Le dashboard React `/admin` affiche **tous les jobs du catalogue** dans un panneau indépendant. Un job sans
historique est explicitement marqué « Jamais exécuté » ; une indisponibilité de ce flux ne
masque ni la santé technique, ni les indicateurs, ni les comptes clubs. Le flux est
rafraîchi toutes les 60 secondes et par le bouton d'actualisation global.

## Planification fiable des jobs SA3-C

`cron-runner` lance `app:jobs:run-due` chaque minute. Chaque définition porte une cadence
fermée calculée en `Europe/Paris` :

- réconciliation des générations bloquées toutes les 10 minutes (`--older-than 60`) ;
- **alertes santé & fraîcheur toutes les 10 minutes** (`app:health:alert`, voir plus bas) ;
- **validation automatique des plannings de période chaque jour à 00:15**
  (`app:period-plans:auto-validate`, clé `period-plan-auto-validation`) : tout club, chacun jugé à
  SON jour (fuseau, horloge simulée d'une démo) ; un club en échec n'arrête pas les suivants mais
  fait sortir le passage en échec. `--dry-run` n'écrit rien, `--date` future refusée hors
  `--dry-run`, `--club=<id>` ; règle produit : `planning-lifecycle-validated.md` §1 ;
- **sauvegarde de la base chaque jour à 01:00** (`app:db:backup`) — le tick est bon marché,
  la commande **skippe s'il n'y a eu aucune activité** : la cadence réelle des dumps suit
  l'activité (clubs, générations, journal d'audit, **connexions** — `app_user.last_login_at`,
  qui avance pour tout compte, adresse exclue de la « Dernière activité » comprise), pas le
  calendrier ;
- digest des doléances coach chaque jour à 07:00 — n'envoie que si une réponse est postérieure
  au dernier digest (silence total = aucun email), et pousse le récap final le lendemain de la
  deadline ; digest des signalements chaque jour à 07:30 ;
- rappels de périodes et de transition chaque jour à 08:00 ;
- purges comptes non vérifiés à 02:00, clubs effacés à 02:15, comptes inactifs à 02:30,
  saisons à 03:00, **démos prospect périmées à 03:15** (`app:demo:purge-stale`, ci-dessous) et
  audit à 03:30, rendus d'export à 03:45 ;
- imports des vacances scolaires à 04:00 et des jours fériés à 04:30, le 1er janvier,
  avril, juillet et octobre ;
- **contrôle de restauration chaque dimanche à 04:00** (`app:db:restore-check`, clé
  `db-restore-check`) — après le dump nocturne et les purges, avant les imports du matin :
  restaure le dernier dump dans une base jetable et la détruit (runbook
  `docs/ops/backup-restore.md` §3).

Après un arrêt, le tick rattrape uniquement le dernier créneau dû. `scheduled_for`
identifie ce créneau dans `admin_job_run` et un index PostgreSQL unique sur
`(job_key, scheduled_for)` empêche une seconde exécution ; une ligne `interrupted` libère
le créneau pour permettre le rattrapage d'un processus réellement interrompu. Le verrou
advisory par clé continue d'interdire deux exécutions simultanées.

`GET /api/admin/jobs` expose `nextRunAt`, calculé avec le même modèle et le
dernier créneau enregistré. Le tableau React affiche ce prochain passage avec les
cadences « toutes les 10 minutes », « quotidien » ou « trimestriel ».

## Relances d'imports SA3-D

`POST /api/admin/jobs/{key}/run` exige la session superadmin et son jeton CSRF. Le
catalogue expose `manualTriggerAllowed` et l'autorise pour trois jobs (`AdminJobCatalog.php`) :
`import-school-holidays`, `import-public-holidays` et `club-approval-digest` (relances
d'approbation de club). La route n'accepte jamais un nom de
commande brut : elle exécute la commande et ses arguments fixes issus du catalogue avec
la source `superadmin` et l'identité de l'acteur dans `admin_job_run`.

L'exécution est synchrone, idempotente et protégée par le même verrou advisory que les
passages planifiés ; une exécution déjà active répond 409. Le dashboard React demande
confirmation, affiche l'état en cours puis rafraîchit l'historique. Les rappels,
réconciliations et purges ne sont pas déclenchables depuis cette route.

## Fraîcheur des données et alerting

`GET /api/admin/freshness` (`AdminDataFreshnessService::referentials`) répond à « mes
données de référence sont-elles à jour ? ». Chaque ligne porte une clé, un libellé, la
date de dernière mise à jour, le seuil de péremption en jours et un booléen `stale` :
les deux référentiels calendaires (`school-holidays`, `public-holidays`, rapprochés de
leur job d'import et de leur table), la **couverture de sauvegarde** (`db-backup`,
via `BackupCoverage` : le dernier dump du répertoire de backups confronté à la dernière
activité réelle — un parc sans activité n'est pas « en retard », un parc actif sans dump
l'est) et le **contrôle de restauration** (`db-restore-check` : périmé au-delà de 8 jours
sans run **réussi** de `app:db:restore-check` dans `admin_job_run` — un run en échec ne la
rafraîchit jamais, fail-visible par construction).

Le job `health-alerts` (`app:health:alert`, toutes les 10 minutes) croise la santé
technique, ces lignes de fraîcheur et les compteurs solveur sur 24 h via
`HealthAlertEvaluator`, puis notifie. Les règles sont volontairement étroites pour ne
pas fabriquer de faux rouges :

- un service n'alerte que sur `down` — `unknown` est un indéterminé (Mercure non
  configuré, heartbeat worker expiré pendant un déploiement), pas un incident ;
- **exception Messenger** : sa file `unknown` alerte, elle — une file illisible masque
  des générations qui s'empilent, c'est le trou de silence du composant central. Le
  seuil de backlog est **lu du payload santé** (`backlogWarningThreshold`), pour que le
  dashboard et l'alerte ne puissent pas diverger ;
- taux `INFEASIBLE` : au-delà de 50 % sur 24 h, avec un **plancher de volume** — jamais
  d'alerte sur deux générations ;
- **job surveillé en échec** : indépendamment du seuil de fraîcheur ci-dessus, le dernier
  run connu d'un job de la liste surveillée (aujourd'hui `db-restore-check` seul,
  `HealthAlertCommand::jobSignals`, lu depuis `AdminJobCatalog`) qui vaut `failed` alerte
  IMMÉDIATEMENT (clé `job:db-restore-check`) — une panne active de restauration n'attend
  pas 8 jours pour se signaler.

`AdminAlertStateStore` mémorise l'état (`preview` / `commit`) : on notifie sur
**transition**, pas sur état stable — sinon un incident non résolu enverrait un mail
toutes les 10 minutes.

## Actions de support SA4 v1

`GET /api/admin/actions` publie un **catalogue fermé** (`AdminActionCatalog`) : clé,
libellé, description, un drapeau `dangerous` qui pilote la confirmation côté UI, et le
**schéma d'arguments** de l'action (A3, 2026-08-11) — par argument : un `key`, un `label`,
un `required`, une **enum fermée de `choices` `{value,label}`** et, pour un argument
conditionnel, un `gate {argument, forbiddenValues}`. La console rend ses pickers DEPUIS ce
schéma, jamais d'une liste en dur.
Les actions livrées sont `ffbb-resync` (P2-18, 2026-08-04 : ré-importe
l'identité FFBB du club — nom, coordonnées, logo, comité/ligue — le même `FfbbClubPopulator`
en mode refresh que le bouton de la fiche club ; échec FRANC si l'organisme est introuvable,
jamais un succès silencieux), `reset-current-season` (vide la saison
courante — le club repart au wizard, la saison et le club survivent) et
`purge-old-seasons` (supprime les saisons au-delà de la rétention).

**Attribution d'offres (A3, 2026-08-11)** : une **seule** entrée `set-plan` (« Offre »)
remplace les six `set-plan-*` figées. Son schéma d'arguments fermé porte `plan` (enum des
codes d'offre — `decouverte`, `complete`, `beta`, miroir de `SetClubPlanCommand`), `tier` (enum
`palier-1|palier-2|palier-3`) et `paidSeason` (enum `current|next`, la saison réglée). Il n'existe pas d'action « marquer la saison suivante
payée » : « Offre » avec `paidSeason=next` règle la saison suivante. Règles portées par le schéma, pas par
un `if` du contrôleur : `tier` est **requis** pour l'offre complète et **interdit** sur `decouverte`
et `beta` (qui n'ont pas de palier ; gate sur `plan`, `AdminActionCatalog`) ; `paidSeason` est **requis** pour toute offre payante (Bêta
comprise — une offre payante se règle toujours pour une saison) et **interdit** sur
`decouverte` (rien à encaisser, écrite sur la saison en cours). La commande écrit la ligne
d'abonnement de cette seule saison (`ClubSubscriptionWriter`, connexion propriétaire — pivot
sur `simulated_today` pour un club démo, D6). `reset-credits` (ré-ouvre
le pool de crédits de sortie du plan Découverte) reste une entrée à part. C'est la **seule
porte d'attribution** d'une offre — l'offre Bêta n'a aucun autre chemin par construction,
et le paiement v1 (virement) se matérialise par `set-plan` (offre + saison réglée)
directement.

**Arbitrages P3-4 (PR B, 2026-08-05)** : `GET /api/admin/club-requests` liste les demandes
de création de club **pending ET expirées** (« le superadmin peut valider si besoin » — le
lien public meurt à J+7, pas la console) ; `POST /api/admin/club-requests/{id}/decision`
approuve (provisionne, comme la page publique) ou refuse — mêmes gardes que les actions
(session + CSRF + audit posé avant toute garde). `GET /api/admin/pending-memberships` +
`POST /api/admin/pending-memberships/{id}/activate` : **activer une adhésion** quand la
passation n'a pas lieu (gestionnaire parti fâché — décision fondateur). ⚠ Depuis P1-1 PR B
(2026-08-10), la porte ne voit et n'active que les adhésions **en attente** (`deactivated_at IS NULL`) —
un membre **désactivé par son club** ne se restaure que par le geste club
(`POST /api/memberships/{id}/reactivate`) : la console ne contourne pas la décision du club. Chantier Membre : sur un club **sans gestionnaire actif**, l'activation répond **409** (« La reprise d'un club sans gestionnaire passe par l'approbation du club. ») — un tel club ne se reprend que par l'approbation de son adresse officielle, la console ne la remplace pas ; approuver une demande de club depuis la console (`decision`) reste possible, et rend 404 si la demande a déjà été décidée ou annulée. Le job planifié
`club-approval-digest` (quotidien 08:30, relançable) porte les relances (3 j restants +
jour J) et l'expiration.

`POST /api/admin/clubs/{clubId}/actions/{key}` exécute l'action. La route **n'accepte
jamais un nom de commande brut** : elle prend la commande et ses arguments **fixes** du
catalogue, et n'ajoute que des **arguments runtime bornés par le schéma fermé** de l'action
(enum de valeurs seule, aucun texte libre représentable) plus le club — lui-même validé.
Le body JSON optionnel est validé **fail-closed** AVANT toute exécution : clé inconnue,
valeur hors enum, argument requis manquant, argument interdit présent, ou tout body sur une
action SANS schéma → **400**, rien ne tourne. Le **schéma porte la règle** (dont la
conditionnalité de `set-plan`) ; le contrôleur ne fait que l'appliquer. L'ordre des gardes
est délibéré : le contexte d'audit (club visé + action visée) est posé **avant toute garde**,
pour qu'une tentative *refusée* soit tracée ; puis CSRF de session, puis identité
`SuperAdmin`, puis existence de l'action, puis validation du body (schéma), puis forme UUID
du club, puis existence du club. Aucun `requirements` de route sur `clubId` : il ferait un
404 **au routeur, avant le firewall**, ce qui apprendrait la forme attendue à un probe
non authentifié sans rien tracer.

L'historique vit sous la clé `action:{key}`, jamais mélangé au dernier passage du
panneau jobs, et le verrou advisory est **partagé avec le job planifié** quand la
commande en a un (`purge-seasons`) : geste manuel et cron se sérialisent au lieu de se
masquer.

## Capacité — tenue du système sous charge

`GET /api/admin/capacity` (`AdminCapacityService::capacity`, `backend/src/Service/AdminCapacityService.php`,
connexion `admin` seule) lit `solver_metrics` sur une fenêtre de **90 jours** (le pic de septembre
reste visible tout l'automne) et rend : volume quotidien (p50/max + jour du pic) et profil horaire
en heure LOCALE Europe/Paris ; attente (file applicative queue→solve et attente engine, en ms) ;
durées par TAILLE de problème (`nb_teams × nb_venues`, tiers `small ≤50 / medium 51-200 / large
>200`, alignés aux tiers moteur) avec p50/p95 et le taux de preuve non fermée (`FEASIBLE` non
optimal) ; mémoire du worker engine (RSS pic p50/p95/max, baseline avant solve) ; répartition des
issues terminales. Toutes les colonnes de capacité sont nullable (ajoutées par migration additive,
sans backfill) — un solve antérieur à leur ajout ou un chemin terminal sans détail (échec, engine
muet) laisse `null`, rendu « — » côté écran. Consommé par `CapacitySection.tsx`
(`frontend/src/features/admin/sections/`,
`useAdminCapacity()`, refetch 5 min, lecture seule).

## Mesure d'audience de la vitrine (Umami)

`GET /api/admin/audience` (`AdminMonitoringController::audience`, session superadmin, même
frontière que les autres routes `/api/admin/**` — un JWT club ou anonyme reçoit 401) répond
**TOUJOURS 200**, sur **trois états** calculés par `AdminAudienceService` :

- clé API ou identifiant de site Umami non configurés (`UmamiStatsClient::isConfigured()` faux)
  → `{configured: false}` ;
- configuré mais Umami injoignable ou en erreur → `{configured: true, available: false}` ;
- sinon → `{configured: true, available: true, windows: {d7, d30}, topPages, topSources}` —
  chaque fenêtre porte `visitors`/`visits`/`pageviews` et une `trend` (variation des visiteurs en
  % face à la période de comparaison précédente, `compare=prev` côté Umami) ; `topPages`/
  `topSources` sont les 5 lignes `{value, count}` les plus vues sur 30 jours.

`UmamiStatsClient` (`backend/src/Service/UmamiStatsClient.php`) porte la COUTURE sortante, même
durcissement que `GitHubDeployClient` : hôte `http://umami:3000` en **constante**
(`UmamiStatsClient::API_HOST`, jamais dérivé d'une config ni d'une entrée), clé API en en-tête
`Authorization: Bearer` **seul** (jamais une URL, une query ni un corps), timeout serré (3 s),
redirections coupées (`max_redirects: 0`) — et **inerte** (`isConfigured()` faux, aucune requête
émise) tant que `UMAMI_API_KEY`/`UMAMI_WEBSITE_ID` sont absents. La réponse est **mise en cache**
(`cache.app`, clé stable `admin.audience.v1`) 300 s sur succès et 60 s sur échec — un tiers lent
ou absent ne ralentit ni ne fait jamais tomber la console. La frontière (401 club/anonyme, 200
superadmin) est éprouvée par `SuperAdminAccessTest` ; les trois états et le cache par
`AdminAudienceTest`.

Côté console, `AudienceSection.tsx` (`frontend/src/features/admin/sections/`) rend la mesure en
tête de l'onglet **Statistiques** (`useAdminAudience()`, `staleTime` 5 min, pas de refetch auto) —
un bandeau dédié pour chacun des deux états dégradés (non configurée / indisponible), sinon les
deux fenêtres et les deux tops.

Gestes fondateur (site Umami créé, compte LECTURE SEULE + clé API posés, script de collecte
branché sur la landing) : [`deploy.md`](../../docs/ops/deploy.md) §1.11 (F5/F7) —
`specs/courantes/etat-des-lieux.md` §3 trace leur avancement ; tant que `UMAMI_API_KEY`/
`UMAMI_WEBSITE_ID` ne sont pas posés sur une instance donnée, la section reste inerte
(`{configured: false}`).

## Organisation de la console — 5 onglets et pastilles d'alerte

`ADMIN_TABS` (`frontend/src/features/admin/tabs/tabsConfig.ts`) fixe les **5 onglets** de
`/admin`, dans cet ordre : **Clubs** (défaut — comptes, demandes, adhésions, actions ; les
comptes de démonstration sont rendus en bas, §Démos) · **Statistiques** (vue d'ensemble, usage,
capacité, mesure d'audience de la vitrine) · **Santé** (services, conteneurs, dépendances externes, jobs, fraîcheur) ·
**Incidents** (sous-onglets : signalements par défaut, erreurs système, échecs async, audit) ·
**Exploitation** (mise en prod programmée, puis notes de nouveautés). Les anciens identifiants d'onglet (`vue-densemble`,
`infrastructure`, `jobs`, `referentiels`, `demos`, `signalements`, `journaux`) sont reportés vers
leur nouvel onglet par `LEGACY_TAB_MAP` — un lien ou un `localStorage` mémorisé avant la
réorganisation continue d'ouvrir le bon onglet.

Les **notes de nouveautés** (`/api/admin/release-notes`, `AdminReleaseNoteController`) portent une
**version produit facultative** (`release_note.product_version`, exposée sous la clé JSON `version`, `null`
pour une note sans version) : le serveur retire les espaces et un « v » de tête (« v1.3.5 » → « 1.3.5 »),
un vide vaut « sans version », sinon 2 à 4 segments numériques ou 400. Le formulaire de la console
pré-remplit la version du bundle quand elle est un numéro. Il n'existe pas de route de modification
d'une note (roadmap P4-535).

Le **corps d'une note** se saisit dans un éditeur riche (`features/admin/releaseNoteEditor/`, TipTap confiné à
ce dossier) : gras, italique, un niveau de titre, listes à puces et numérotées (3 niveaux au plus), 5 couleurs
(rouge, orange, vert, bleu, gris), sauts de ligne, emoji par un sélecteur de la barre d'outils ; ni lien, ni
image, ni tableau. Le payload porte `bodyRich` (JSON, `release_note.body_rich`) ; le serveur le valide contre
une liste blanche fermée (`ReleaseNoteRichDoc`) et dérive `body` en texte brut ; sans `bodyRich`, `body` brut
reste accepté. Un collage garde titres et listes, perd les liens (texte brut) et les couleurs externes.
Limites : la liste collée depuis Word pour Windows arrive en paragraphes « · texte » (à remettre en liste
d'un clic) ; un collage de texte brut « a. … » peut produire une liste numérotée de type « a » refusée en 400
à l'enregistrement (non testé). L'aperçu est rendu en peau console. Règles, bornes et gardes :
[`docs/security/rich-content.md`](../../docs/security/rich-content.md).

Santé et Incidents portent une **pastille d'alerte** (« à vérifier » — un point décoratif +
texte `sr-only` sur l'onglet, primitive `Tabs`/`TabItem.badge`,
`frontend/src/shared/components/ui/tabs.tsx`) calculée **au niveau de la page**
(`AdminDashboardPage.tsx`), jamais par l'onglet lui-même, pour rester visible même onglet fermé.
Principe fondateur : **la console se tait quand tout va bien** — pas de pastille sur un simple
`isFetching`, ni sur une dépendance externe dégradée, ni sur un conteneur `unknown`, ni sur
l'audit (diagnostic, jamais un incident).

- **Santé** s'allume sur : statut global `degraded`, un conteneur à l'arrêt (jamais
  `unknown`), un job dont le dernier run est `failed`/`interrupted`, un référentiel périmé
  (`freshness.items[].stale`), ou l'échec d'une de ces trois lectures.
- **Incidents** s'allume sur : un signalement non traité (`feedback.qos.oldestUntreatedAgeHours`
  non nul, lecture déjà posée pour le sous-onglet Signalements), un message Messenger en échec
  (`health.messenger.failed > 0`), une erreur système des **7 derniers jours**
  (`GET /api/admin/system-errors?since=…&limit=1`, fenêtre dédiée au comptage — distincte du
  sous-onglet paginé qui lit toute la table), ou l'échec d'une de ces lectures.

Aucune sonde backend n'a été ajoutée pour ce calcul : les deux onglets consomment des lectures
déjà exposées (`/api/admin/health`, `/jobs`, `/freshness`, `/feedback`, `/system-errors`) ; le
seul appel réseau neuf au niveau page est le comptage `system-errors` à 7 jours (`limit=1`), qui
s'ajoute aux lectures déjà hissées en page (voir P4-28, sondes séquentielles).

## Journaux read-only

Trois lectures paginées complètent la console, toutes protégées et auditées comme le
reste de `/api/admin/**` :

- `GET /api/admin/audit-log` — le journal d'audit SA0, filtrable par `actor` (UUID
  validé), `route` et `since` ;
- `GET /api/admin/messenger/failed` — les messages de la failure queue ; un message dont
  la classe n'existe plus dans le code est rendu « (classe inconnue) » plutôt que de
  faire tomber la lecture ;
- `GET /api/admin/system-errors` — les erreurs système, filtrables par `since` (date ISO).

Toutes trois pratiquent la même pagination (`page`/`limit`, limite par défaut et plafond
côté serveur) et rendent **400** sur un paramètre malformé plutôt que de le laisser
atteindre PostgreSQL. `GET /api/admin/health` a par ailleurs été étendu de façon
**append-only** par `containers[]` et `externalDependencies[]`.

Ces trois routes sont des **contrôleurs purs**, donc invisibles de l'export tant qu'une
entrée ne les déclare pas — elles le sont depuis le 2026-08-11 (P4-47, soldée), avec toute
la surface `/api/admin/**`, dans `AdminJournalPaths::contribute()` (un des 16 contributeurs
par domaine que `CustomRoutesOpenApiFactory` compose depuis P4-138, 2026-08-30 —
`backend/docs/backend-controllers.md` §OpenAPI).
⚠ Le contrat de `/api/admin/messenger/failed` porte explicitement que le **body d'un message
n'est jamais rendu** (PII) : seuls la classe, l'horodatage et le message d'erreur sortent.

## Démos — console de pilotage (PR B)

`AdminDemoController` (`/api/admin/demos*`) pilote les deux comptes de démonstration — mêmes
gardes que les actions de support (contexte d'audit posé AVANT toute garde, puis CSRF de
session, puis identité `SuperAdmin`) — sur la connexion Doctrine `admin`, **aucun `club_id`
posé** (surface cross-tenant, contrat SA0).

- `GET /demos` rend l'état des deux comptes : fenêtre d'activation ISO, club démo courant
  (résolu SERVEUR depuis l'adhésion active du compte, jamais depuis la requête), et la date
  simulée (`simulated_today`) de chacun des **deux** comptes (bccl ET prospect) ; **ainsi que la
  liste des clubs démo CONSERVÉS** (`retained` — nom + échéance, triés par échéance croissante),
  lue par la table `club` (pas par une adhésion : un club conservé en est détaché) ; **ainsi que
  l'état du reset BCCL** (`reset` — `{state: running|succeeded|failed, at}` ou `null`, voir
  ci-dessous).
- `POST /demos/prospect/retain` **conserve 14 jours** le club démo prospect (décision fondateur
  2026-10-03, option B) : refusé en **409** tant que la fenêtre démo prospect est OUVERTE
  (conservation et fenêtre d'accès ne se chevauchent jamais). Sinon, geste atomique : l'horloge
  revient à aujourd'hui + boîte vidée, l'animateur est **détaché** du club (sinon le raccourci
  démo suivant refuse en 409, et la purge nocturne par adhésion le détruirait), et
  `demo_retained_until` reçoit aujourd'hui + 14 j (Europe/Paris, horloge RÉELLE, durée **fixe**,
  aucun bouton de prolongation). Le club garde son code FFBB, son nom et ses données de démo
  jusqu'à la reprise (approbation classique P3-4 du contact officiel homonyme, cf.
  `backend-controllers.md` §P3-4) ou l'expiration (purge nocturne, ci-dessous).
- `POST /demos/{bccl|prospect}/activate` ouvre la fenêtre d'activation (`app_user.demo_active_until`)
  pour **4 h à l'horloge RÉELLE** : un re-clic **redémarre** la fenêtre depuis maintenant, il ne
  l'étend jamais (la valeur est remplacée, pas additionnée). `POST /demos/{target}/deactivate` la
  ferme (`NULL`).
- `POST /demos/bccl/reset` (**BCK-35, lot robustesse 2026-10-03 : rail ASYNCHRONE**, l'ancien
  sous-processus synchrone tenu depuis la requête HTTP — nginx coupait à 120 s en laissant le
  seed continuer en arrière-plan, 504 trompeur, et deux clics lançaient deux seeds concurrents).
  Le contrôleur prend d'abord un verrou Redis (`DemoResetTracker::begin()`, `SET NX EX 900`) :
  un reset déjà en cours → **409** net ; succès → enfile `ResetDemoBcclMessage` (Messenger) et
  répond **202**. Le worker (`ResetDemoBcclHandler`) relance `app:demo:seed` en sous-processus
  (toujours `DemoResetRunner`, `DATABASE_ADMIN_URL`), remet `club.simulated_today` à `NULL`
  (décision fondateur : le reset repart TOUJOURS à aujourd'hui) **sans toucher la fenêtre
  d'activation du compte**, pose l'issue terminale (`succeeded`/`failed`) puis relâche le verrou
  par compare-and-delete du token en `finally` — un worker tué (`SIGKILL`) n'enlise jamais le
  verrou au-delà de son TTL (900 s, au-dessus du budget max du seed) ; un `running` sans verrou
  vivant est rendu comme absent par `GET /demos` plutôt que figé à l'écran. **Vide aussi la
  boîte aux lettres** (P4-16) — les e-mails interceptés d'une démo précédente ne survivent pas à
  une réinitialisation. La console affiche « Réinitialisation en cours… » et bloque le bouton
  tant que l'état `running` est lu.
- `POST /demos/{bccl|prospect}/clock` pose (`date`, `YYYY-MM-DD`) ou relâche (`clear`) la date
  simulée du club démo COURANT du compte visé — exactement l'un des deux, jamais les deux ni
  aucun ; la date doit se relire à l'identique (`2026-02-31` refusé, même garde que
  `ClubClockCommand`) ; le club est résolu SERVEUR depuis le compte, et l'`UPDATE` reste gardé
  `is_demo = TRUE`, **jamais de confirmation** (un compte démo a les droits pleins, aucun e-mail
  réel en jeu). **Bornée comme le widget d'en-tête** (BCK-34) : hors de la fenêtre début de la
  saison en cours → fin de la saison suivante du club visé, 422 nommant les deux dates. **Relâcher
  la date (`clear`) vide la boîte aux lettres** — hors horloge, le club redevient réel et
  enverrait pour de vrai, les e-mails boxés n'ont plus de raison d'être ; **poser/changer une
  date ne la touche jamais**.

**L'horloge simulée ne vit que pour un compte de démonstration** (décision fondateur 2026-10-02,
revirement sur « capacité générique activable pour tout club ») : il n'existe plus de route
superadmin posant `simulated_today` sur un club réel — décaler l'horloge d'un vrai club lui
donnerait la main sur des mécanismes datés qui ne le concernent pas (radar, bascule de saison,
e-mails). L'horloge d'un compte démo se pose désormais aussi depuis l'app elle-même, par son
gestionnaire : `POST /api/club/clock` (widget d'en-tête, rôle MANAGER, 403 si le club n'est pas
`is_demo`), détail `backend-demo.md` §Module démo. **Poser une date valide aussitôt, pour CE club,
les plannings de période dont le 7ᵉ jour après le début est atteint à cette date** (même service que
la tâche de 00:15, jamais sur `clear` ; un échec est journalisé, la réponse reste 200, l'horloge
posée) — **reculer l'horloge ne dé-valide rien** : rejouer une démo = la remettre à zéro.

Front : `DemosSection.tsx` est rendue en bas de l'onglet **Clubs** (réorganisation en 5 onglets,
§Organisation de la console) — deux cartes : « Démo BCCL » (fenêtre + réinitialisation sous
`ConfirmDialog` nominatif, et la date de sa **dernière réinitialisation lancée** —
`lastResetAt`, lue du journal d'audit, `null` si aucune n'a jamais eu lieu) et « Démo prospect »
(fenêtre), chacune portant la carte « Date simulée » (`ClockCard`, maison factorisée : champ
date, Appliquer, Revenir à aujourd'hui).
La liste des comptes clubs ne porte plus de bouton d'horloge (retiré avec la route générique). Les
heures sont rendues à l'**heure de Paris** (`Intl.DateTimeFormat` dédié) — l'API répond en ISO UTC.

**Purge nocturne du prospect périmé** : `app:demo:purge-stale` (cron-runner, quotidien
**03:15**, clé `demo-purge-stale` dans `AdminJobCatalog`) détruit les clubs démo de l'animateur
PROSPECT créés **avant le jour courant** (Europe/Paris) — la ligne `club` est supprimée, ce qui
libère son code FFBB ; une réactivation le même jour réutilise le club existant. Chemin sûr
`DemoClubMaterializer::teardownStaleDemos()` (miroir de `teardownPreviousDemo()` qui sert le
raccourci register) : un club non démo ou démo **partagé** (un autre membre) est SAUTÉ, jamais
détruit ; un club créé le **jour même** est gardé. La démo BCCL permanente n'est jamais une
adhésion de l'animateur prospect — elle est hors scope par construction, pas par un cas
particulier du job. **Purge aussi les clubs démo CONSERVÉS expirés**
(`DemoClubMaterializer::teardownExpiredRetainedDemos()`, indépendante du compte animateur) :
sélection par la table `club` (`is_demo AND demo_retained_until < aujourd'hui`, un club conservé
vivant jusqu'à la fin de son jour d'échéance), jamais par adhésion — un club conservé en est
détaché, sinon il serait immortel ; sauté s'il porte un membre actif (repris entre-temps).

## Mise en prod programmée

**Rail backend, écran console (onglet Exploitation), bandeau d'annonce côté clubs, attente des
générations/placements en cours et gel des guichets de solve, tous livrés (roadmap P4-331, puis
P4-348/P4-350 le 2026-10-19).** Programmer un déploiement est un geste de PROD **cross-tenant** : mêmes gardes que les actions de support (contexte d'audit posé AVANT
toute garde, CSRF de session doublé par `AdminCsrfListener`, identité `SuperAdmin`). Entité
GLOBALE `scheduled_deployment` (pas de `club_id`, pas de RLS — un GRANT à `amateo_app`, même
patron que `release_note`/`public_holiday`), écrite par la connexion `admin`.

- `GET /api/admin/deployments` liste les 20 derniers déploiements (actifs et terminés), et porte
  `configured` (`GitHubDeployClient::isConfigured()` — jeton/dépôt absents → `false`, la console
  sait afficher que la fonctionnalité est inerte sans jamais révéler le jeton, qui n'est de toute
  façon jamais stocké en base).
- `GET /api/admin/deployments/tags` liste les tags déployables (`^v`, les plus récents d'abord) et
  porte `available` : `true` normalement, `false` (liste vide) quand GitHub est injoignable (4xx ou
  panne de transport) — jamais une 500, la console dégrade (message + « Réessayer », « Programmer »
  désactivé).
- `POST /api/admin/deployments` programme : `{version, scheduledAt, windowMinutes}`. Refuse en
  **422** — fonctionnalité non configurée ; corps invalide ; date invalide ; heure H à moins de
  **10 minutes** de maintenant ; `windowMinutes` hors `[1, 240]` ; version absente des tags
  déployables ; CI non verte pour ce tag — en **409** un second déploiement tant qu'un premier
  est **actif** (`scheduled`|`dispatched`, garanti ultimement par un index unique PARTIEL en
  base) — et en **502** si GitHub est injoignable pendant la validation du tag/CI (rien n'est
  persisté). Répond `201` avec `{id, version, status, scheduledAt, expectedReturnAt}`
  (`expectedReturnAt = scheduledAt + windowMinutes` — re-daté sur le dispatch RÉEL si le tick a dû
  retarder le départ, voir ci-dessous).
- `DELETE /api/admin/deployments/{id}` annule un `scheduled` (`404` si l'UUID ne matche pas le
  motif ou la ligne n'existe pas) ; refuse en **409** un `dispatched` (le train est parti) ou un
  déploiement déjà terminé.

`App\Command\DeploymentTickCommand` (`app:deployment:tick`, cron-runner **chaque minute**, hors
`AdminJobCatalog` — détail et machine à états : [`../../docs/ops/deploy.md`](../../docs/ops/deploy.md)
§Mise en prod programmée) fait avancer l'unique déploiement actif :

1. à H, s'il reste une **génération** (`schedule` en `GENERATING`) ou un **placement de matchs**
   (`match_placement_run` en `RUNNING`) en cours — tous clubs confondus, comptés par la connexion
   `admin` en LECTURE SEULE — le départ est **retardé** : statut `scheduled` inchangé, une note
   (`dispatch_note`, « note du tick », texte libre FR, affichée en console et reportée dans
   l'e-mail final ; les notes s'ajoutent à la suite, séparées par « · ») dit le retard. Plafonné à `scheduledAt` **+ 10 minutes** (`WAIT_CAP_MINUTES`) : au-delà, le départ est
   **forcé malgré l'activité** (note dédiée) ;
2. les préconditions tag/CI sont **re-vérifiées** (sans activité restante, ou plafond atteint) —
   l'une a changé → échec **sans dispatch** ; une lecture qui **échoue** (GitHub injoignable) est un
   cas distinct, réessayé (point 4) ;
3. préconditions au vert → le tick lit le dernier run `workflow_dispatch` de `deploy.yml`
   (`GitHubDeployClient::latestDeployRun()`, même bloc : une erreur GitHub y est réessayée) et
   persiste sa date de création dans `scheduled_deployment.run_lookup_after` (interne, jamais
   servie par la console) ; `expectedReturnAt` est **re-daté** sur l'instant réel du dispatch (now +
   la fenêtre d'origine), puis `GitHubDeployClient::dispatchDeploy()` déclenche `deploy.yml` avec ce
   `maintenance_until` re-daté ;
4. un dispatch qui échoue (GitHub injoignable, lectures du point 2 ou dispatch lui-même) est
   **réessayé** jusqu'à `scheduledAt` **+ 10 (point 1) + 10 minutes** (`DISPATCH_RETRY_MINUTES`),
   puis **abandonné** : statut `failed`, e-mail « GitHub est resté injoignable. La maintenance n'a
   pas été posée. » ;
5. le run créé par le dispatch est **retrouvé** : le plus ancien des runs `workflow_dispatch` de
   `main` créés après `run_lookup_after` (`dispatchRunsAfter`) — jamais le run d'avant ; plusieurs
   candidats → le premier, et la note le dit. Toute lecture GitHub de cette phase qui échoue est
   réessayée en silence (statut inchangé, aucun e-mail), dans deux bornes : **recherche** —
   introuvable 10 minutes (`RUN_LOOKUP_MINUTES`) après le dispatch → `failed` ; **suivi** —
   `expectedReturnAt` + 30 minutes (`POLL_GRACE_MINUTES`) : conclusion jamais lue ou run figé →
   `failed`, jobs illisibles sur un run `success` → `PROD_UPDATED_UNVERIFIED` (`succeeded`), sur un
   autre run → `UNDETERMINED`. Le gel des guichets de solve est **levé** à chaque `failed` ;
6. run terminé → verdict (`DeployRunOutcome`, enum `DeployRunVerdict`) lu dans les **jobs et steps**
   (`Raise the maintenance window`, `SSH deploy`, `Clear the maintenance window` du job de bascule),
   pas dans la seule conclusion. `PROD_UPDATED`, `PROD_UPDATED_RELEASE_NOT_MOVED`,
   `PROD_UPDATED_MAINTENANCE_LEFT`, `PROD_UPDATED_UNVERIFIED` → statut `succeeded` (les réserves
   s'ajoutent à la note du tick ; maintenance restée affichée : retirer `maintenance.on`, jamais un
   rollback) ; `BUILD_ONLY`, `FAILED_APP_IN_SERVICE`, `FAILED_UNDER_MAINTENANCE`, `UNDETERMINED` →
   `failed` (l'e-mail dit si la maintenance reste posée ; pas de rollback automatique, décision
   fondateur v1). Table des cas : `docs/ops/deploy.md` § Mise en prod programmée. Chaque transition
   de statut envoie un e-mail aux superadmins **actifs** (même patron de destinataires que
   `HealthAlertCommand`), reportant la note du tick (point 1) le cas échéant.

`App\Service\GitHubDeployClient` (`backend/src/Service/GitHubDeployClient.php`) porte la COUTURE
sortante : hôte `api.github.com` en constante (jamais dérivé d'une entrée), jeton en en-tête
`Authorization` seulement (jamais une URL, un corps ni un message), `GitHubDeployException`
expurgée par construction — y compris une panne de **transport** (DNS, connexion refusée, timeout),
réemballée sans le message brut qui pourrait porter l'hôte/le port ; inerte (`isConfigured()` faux)
si `GITHUB_DEPLOY_TOKEN`/`GITHUB_DEPLOY_REPOSITORY` sont absents — gestes fondateur de
configuration : [`../../docs/ops/deploy.md`](../../docs/ops/deploy.md) §Mise en prod programmée.

**Gel des guichets de solve** (`App\Service\DeploymentGate`, `backend/src/Service/DeploymentGate.php`,
axe *generation pipeline*) : dès que l'heure H d'un déploiement **actif** (`scheduled`|`dispatched`)
est atteinte (lue sur l'horloge **réelle** `app.clock.real`, jamais l'horloge simulée d'un club
démo), les quatre guichets qui enfilent un run moteur — `GenerateScheduleController`,
`RegenerateController`, `FillPeriodPlanController`, `PlaceMatchesController` — refusent en **409**
avec la constante `DeploymentGate::FREEZE_MESSAGE` (« Une mise en production est imminente —
réessayez après la maintenance. »), **sans fuiter la version, l'acteur ni « GitHub »**. Un
déploiement futur ou annulé ne gèle rien. NR bloquant : `DeploymentImminentFreezeTest`
(`docs/testing/blocking-tests.md`).

`GET /api/deployment-notice` (JWT club, **aucune** garde superadmin — toute identité club connue)
sert le bandeau d'annonce que verra tout club connecté dès qu'un déploiement est `scheduled` ou
`dispatched` : **contrat fixé**, `{"scheduledAt": ISO-8601, "expectedReturnAt": ISO-8601}` et
**rien d'autre** (ni version, ni acteur, ni jeton) — ou le littéral `null` (rien de programmé, ou
annulé/terminé). Consommateur frontend : `DeploymentNoticeBanner`
(`frontend/src/shared/deployment/`), monté dans `AppLayout` — détail du rendu et de la fermeture
par session : [`../../docs/ops/deploy.md`](../../docs/ops/deploy.md) §Mise en prod programmée.
