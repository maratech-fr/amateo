# Journal des upgrades techniques — le pourquoi du comment

> Tenu par le skill `/dependabot` à chaque traitement de PRs de dépendances. **Public : le
> fondateur, pas l'agent** — chaque entrée explique en français ce que fait le paquet, ce que
> l'upgrade apporte, et ce qu'il a fallu adapter chez nous. But : comprendre les mises à jour,
> pas les subir. Ordre antichronologique.
>
> **Règle de bornage (AUD-DOC-44, 2026-09-18) : ce fichier ne garde que les 6 derniers lots.**
> Au 7e lot ajouté, le plus ancien est retiré — son détail reste lisible dans git
> (`git log -p --follow docs/upgrades.md`). Un lot qui change un CONTRAT PUBLIC laisse en plus
> une trace PERMANENTE dans `specs/courantes/etat-des-lieux.md` §3 (règle posée dans
> `.claude/skills/dependabot/SKILL.md` étape 4) — cette permanence-là ne dépend pas du bornage
> d'ici.

## 2026-12-02 — lot Dependabot sur la branche `lot/dependabot` (5 majeures)

### sentry-sdk 2.73 → 3.0.0 (majeure, MOTEUR)

**C'est quoi** : la bibliothèque qui remonte les erreurs du moteur de calcul vers Sentry. Elle tourne
en production, dans le moteur, seulement si un DSN Sentry est configuré.

**Ça apporte** : la version 2 sort du suivi. Mais la 3 change ce qu'elle collecte par défaut (identité,
corps de requêtes, cookies, en-têtes, variables locales) : or le moteur reçoit des plannings de clubs.

**Adapté chez nous** : `data_collection` est entièrement coupé dans `sentry_sdk.init`
(`engine/app/main.py`) ; le test `engine/tests/test_sentry_data_collection.py` fige les options
effectives (une catégorie inconnue le fait rougir). L'extra `[fastapi]` n'existe plus : la dépendance
devient `sentry-sdk>=3,<4` (`engine/pyproject.toml`).

### python-dateutil 2.9 → 4.0 (majeure)

**C'est quoi** : une bibliothèque de dates que nous n'importons jamais ; elle vient avec pandas, lui-même
tiré par OR-Tools (le solveur). Elle tourne dans le moteur, en production.

**Ça apporte** : rien de visible ; on suit la version que pandas accepte plutôt que de la bloquer.

**Adapté chez nous** : la version 4 exige `tzdata` (base des fuseaux horaires) : il est épinglé avec ses
empreintes dans `engine/requirements.txt`.

### PHPUnit 11 → 13 et Behat 3.33 → 4.1 (majeures, tests seulement)

**C'est quoi** : PHPUnit fait tourner les tests PHP du serveur ; Behat joue les scénarios en français
contre l'API réelle. Aucun des deux n'est dans l'image de production.

**Ça apporte** : outils de test à jour.

**Adapté chez nous** : deux ajustements mécaniques dans les tests. `assertContainsOnly('string', …)`
devient `assertContainsOnlyString(…)` (`TsFieldsMatchOpenApiSchemaTest`), et la méthode d'aide `setStatus`
de `FbiFixtureImporterTest` est renommée `setFixtureStatus` (le nom est devenu `final` dans la classe de
base de PHPUnit). Behat : rien. Les mentions « PHPUnit 11 » des docs sont corrigées.

### @testing-library/jest-dom 7 → 8 (majeure, tests seulement)

**C'est quoi** : des vérifications en plus pour les tests d'écrans du frontend (« ce bouton est
désactivé »). Hors production.

**Ça apporte** : suivi de l'outillage de test.

**Adapté chez nous** : rien.

### Groupes de mineures sans impact visible

- **Backend** (groupe de 12) : Doctrine ORM 3.8 et bundle 3.4, `sentry-symfony` 5.17, `mercure-bundle`
  0.7, `phpspreadsheet` 5.12 (exports Excel), `phpdoc-parser` 2.6 et outils de test/qualité. Symfony
  reste en 7.4.x (Flex : les splits partis en 8.0 sont ramenés par `composer update` dans le conteneur,
  sans pin). **Rector reste `~2.7.0` et PHPStan `2.3.1`** : Rector 2.9 réécrirait les écouteurs du
  tenant et PHPStan ≥ 2.3.4 casse Rector 2.7 (roadmap P4-80). Rien à adapter dans notre code.
- **Frontend** (groupe de 33) : Sentry, TanStack Query, Tiptap, Vite, Vitest, Playwright 1.65.1, etc.
  Une règle du plugin ESLint TanStack Query (`stable-query-client`) a exigé un `QueryClient` stable dans
  `TeamLinksModal.test.tsx` (test seulement). L'image Playwright des tests e2e (`docker-compose.yml`)
  est alignée sur 1.65.1, version du lock.
- **Docker** : Mercure 1.1.6, Mailpit 1.34, Umami 3.5.0 (`docker-compose.yml` et
  `docker-compose.prod.yml`), et l'action CI `docker/login-action` 4.8. Rien à adapter.

### Plafonds de temps de la CI

Décision fondateur 2026-12-02 : plafond de la suite frontend 230 → 300 s et engine 60 → 90 s
(`test-time-ceiling.json`).

## 2026-11-27 — correctifs de sécurité Twig et Symfony (hors Dependabot)

### Paquets du backend

**C'est quoi** : Twig (le moteur de gabarits des mails et des pages rendues par le serveur) et les
briques Symfony du serveur (routes, sécurité, envoi des mails, appels HTTP sortants, sérialisation).

**Ça apporte** : les avis publiés les 23 et 24/11 sont corrigés : 9 sur Twig, par 3.30.0 → 3.31.1,
et ceux de neuf paquets Symfony, par la série 7.4.24. `composer audit` est revenu à zéro. Avant cette
mise à jour, le check obligatoire « Dependency Audit » était rouge sur toute PR vers `main`.

**Adapté chez nous** : rien dans notre code. Commande : `composer update twig/twig "symfony/*"
--with-dependencies`, lancée dans le conteneur. Flex garde toute la pile en 7.4.*, et aucun pin
n'est ajouté. Par ricochet, quelques paquets non visés montent d'une version mineure : `lcobucci/jwt`
5.6.1 → 5.7.0 (signature des JWT, entraîné par `mercure-bundle`), `monolog` 3.13.0,
`doctrine/collections` 3.1.1, `doctrine/deprecations` 1.2.0 et `egulias/email-validator` 4.0.5.
Validé par `make -C backend tests-complete` (code retour 0).

## 2026-11-08 — lot Dependabot (3 PRs mergées dont 1 réparée, aucune majeure)

### Paquets du backend (PR #1351 — réparée)

**C'est quoi** : Doctrine (bundle 3.3.4 et ORM 3.7.6, l'accès à la base), `sentry-symfony` 5.15
(avec `sentry` 4.36, la remontée d'erreurs), le module de réinitialisation de mot de passe (1.26.1) et
`phpstan-doctrine` 2.1.2 (règles d'analyse du code autour de Doctrine).

**Ça apporte** : correctifs de routine, rien de visible pour un club.

**Adapté chez nous** : rien dans notre code. Deux réglages dans les dépendances :
- Même piège Flex que d'habitude : dix paquets Symfony étaient partis en 8.0.x dans le verrou de
  Dependabot (le test `SymfonyStackAlignmentTest` virait au rouge). Ramenés sur la 7.4 par
  `composer update … --with-all-dependencies` dans le conteneur, sans pin.
- Rector 2.8 est sorti du lot : il convertit 14 écouteurs d'événements en attributs (dont le
  listener de tenant, priorité 7) et exige un PHPStan plus récent. Rector reste en 2.7.0, PHPStan en
  2.3.1, `phpdoc-parser` en 2.3.6 — chantier à part (roadmap P4-80).

### Paquets du moteur (PR #1353 — 8 montées mineures/patch)

**C'est quoi** : `pydantic` et `pydantic-core` (validation des données reçues), `pydantic-settings`
(configuration), `pytest` 9.2.0 et `hypothesis` (tests), `mypy` (vérification des types),
`opentelemetry-api` et `websockets` 17.4.

**Ça apporte** : correctifs de routine.

**Adapté chez nous** : rien.

### Paquets du frontend (PR #1352 — 6 montées mineures/patch)

**C'est quoi** : `@sentry/react` 11.10 (remontée d'erreurs), `lucide-react` 1.66 (icônes),
`react-router` 8.5.1 (navigation) et l'outillage (`@types/node`, `eslint`, `knip`).

**Ça apporte** : correctifs de routine, rien de visible pour un club.

**Adapté chez nous** : rien dans les dépendances. Cette PR était rouge à cause d'un test frontend à
date en dur (une rencontre « à venir » devenue passée) : corrigé à part par la PR #1356.

### Faux rouges rencontrés

Le job « Engine Tests » (mesure mémoire `rss_before_mb` revenue à `None` sur le runner) a été relancé
une fois sur #1352 et #1353, vert ensuite ; un scénario Behat d'export relancé sur #1353, vert aussi.

## 2026-11-05 — lot Dependabot (4 PRs mergées dont 1 réparée, 2 majeures en attente)

### Paquets du backend (PR #1330 — réparée)

**C'est quoi** : les briques PHP du serveur — Symfony (le cadre de l'application : routes, sécurité,
envoi des mails, file de tâches), Doctrine (l'accès à la base), le module de réinitialisation de mot
de passe, et l'outillage d'analyse du code.

**Ça apporte** : **18 alertes de sécurité Symfony corrigées** (`composer audit` : plus aucune), toutes
réglées par la série 7.4.23 — c'est la raison de traiter ce lot tout de suite plutôt que de le subir.

**Adapté chez nous** : rien dans notre code. Deux réglages dans les dépendances :
- Dependabot résout hors de notre conteneur, sans le plugin Flex : 13 paquets Symfony étaient partis
  en 8.0.x. Ramenés sur la LTS 7.4 par `composer update --with-all-dependencies` dans le conteneur
  (le piège habituel, décrit dans le skill `dependabot`).
- PHPStan reste en 2.3.1 et Rector en 2.7 : PHPStan ≥ 2.3.4 empêche Rector 2.7 de lire les docblocks,
  et Rector 2.8 réécrirait `TenantFilterListener` et des listeners de sécurité. Cette montée est un
  chantier à part, qui touche l'isolation entre clubs (roadmap P4-80).

### Paquets du moteur (PR #1333 — 9 montées mineures/patch)

**C'est quoi** : FastAPI et Starlette (le serveur web du moteur), pandas (calculs sur tableaux),
pydantic-settings (lecture de la configuration), sentry-sdk (remontée d'erreurs), et l'outillage de
test et d'analyse (hypothesis, coverage, ruff, certifi).

**Ça apporte** : correctifs de routine, rien de visible pour un club.

**Adapté chez nous** : rien.

### Images Docker (PR #1331)

**C'est quoi** : Mercure, le canal temps réel qui pousse l'avancement d'une génération vers l'écran
(dev ET prod, même version des deux côtés), et Mailpit, la boîte aux lettres de test (dev seulement).

**Ça apporte** : correctifs de version patch (Mercure 1.1.2 → 1.1.5, Mailpit 1.31.6 → 1.32.0).

**Adapté chez nous** : rien.

### Paquets du frontend (PR #1329 — 8 montées mineures/patch)

**C'est quoi** : `@sentry/react` (remontée d'erreurs), `@tanstack/react-query` (données serveur à
l'écran), `lucide-react` (les icônes), `zustand` (état de l'écran), `vite` (la construction du site),
et l'outillage (`typescript-eslint`, `knip`, plugin eslint de react-query).

**Ça apporte** : correctifs de routine, rien de visible pour un club.

**Adapté chez nous** : rien.

### Deux montées majeures (traitées dans le lot du 2026-12-02)

- **PHPUnit 11 → 13** (PR #1332) : l'outil qui fait tourner les tests PHP.
- **python-dateutil 2 → 3** (PR #1334) : gestion des dates, que nous n'utilisons pas directement (il
  vient avec pandas).

### Alerte restante

`minimatch` 10.2.5 (alerte GitHub n°16, modérée, déni de service sur des motifs de fichiers) :
dépendance de l'outillage frontend seulement, rien en prod.

## 2026-10-31 — lot Dependabot (4 PRs mergées : frontend, puppeteer, umami, moteur)

### Paquets du frontend (PR #1284 — 5 montées mineures/patch)

**C'est quoi** : `@tanstack/react-query` 5.104.5 (la couche qui va chercher les données du serveur et les
garde à jour à l'écran, avec son plugin de règles `@tanstack/eslint-plugin-query`), `react-router` 8.5.0
(la navigation entre les écrans), `typescript-eslint` 8.72.0 (les règles d'analyse du code) et `knip`
6.42.1 (l'outil qui repère le code et les dépendances inutilisés).

**Ça apporte** : correctifs de routine, rien de visible pour un club.

**Adapté chez nous** : rien.

### Image `puppeteer` 25.14.0 → 25.16.0 (PR #1285)

**C'est quoi** : l'image de base du « pdf-worker » (`docker/pdf-worker/Dockerfile`), le petit service qui
pilote un vrai navigateur sans écran pour fabriquer les PDF d'export.

**Ça apporte** : correctifs du navigateur embarqué et de la librairie qui le pilote.

**Adapté chez nous** : rien (l'image reste figée par son empreinte).

### Image `umami` 3.4.0 → 3.4.1 (PR #1286)

**C'est quoi** : Umami, l'outil de statistiques de fréquentation de la vitrine, auto-hébergé
(`docker-compose.prod.yml`) — sans cookie ni service tiers.

**Ça apporte** : correctif de routine.

**Adapté chez nous** : rien.

### Paquets du moteur (PR #1287 — 7 montées mineures/patch)

**C'est quoi** : les bibliothèques Python du moteur de calcul — FastAPI 0.150.0 (le serveur web qui reçoit
les demandes du backend) et Starlette 1.9.0 (dessous), `hypothesis` 6.170.5 (tests par données générées),
`ruff` 0.17.1 (analyse et mise en forme du code), `websockets` 17.3, `pluggy` 1.7.0 (extensions de
pytest) et `ast-serialize` 0.13.1 (outillage de mypy).

**Ça apporte** : correctifs et suivi de routine.

**Adapté chez nous** : rien.

## 2026-10-25 — lot Dependabot (2 PRs mergées, frontend + engine)

### Paquets du frontend (PR #1265 — 17 montées mineures/patch)

**C'est quoi** : les bibliothèques de l'interface, dont React (le moteur d'affichage), Sentry
(remontée des erreurs), Vitest (tests unitaires) et `@playwright/test` (le robot qui joue les
parcours dans un vrai navigateur) — React 19.3.1, Sentry 11.8, Vitest 5.0.5, Playwright 1.64.1
en tête de lot.

**Ça apporte** : correctifs de routine.

**Adapté chez nous** : comme à chaque montée de `@playwright/test`, l'image Docker qui lance
Playwright en local/CI doit porter la MÊME version que le paquet — tag aligné sur
`v1.64.1-noble` dans `docker-compose.yml` (argument de build `PLAYWRIGHT_IMAGE` du service `e2e`), gardé par
`backend/tests/Unit/Dependency/PlaywrightImageMatchesLockTest.php`.

### Paquets du moteur (PR #1240 — 7 montées mineures/patch)

**C'est quoi** : les bibliothèques Python du moteur de calcul des plannings — FastAPI 0.143.1
(le serveur web qui reçoit les demandes du backend), Pydantic 2.14.1 + `pydantic-settings` 2.16
(vérification de la forme des données), Starlette 1.8 (sous FastAPI), Ruff 0.17 (outil
d'analyse), `httptools` 0.9, NumPy 2.5.4 et `sentry-sdk` 2.72.

**Ça apporte** : correctifs et suivi de routine.

**Adapté chez nous** : rien.
