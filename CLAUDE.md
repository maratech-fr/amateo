# Amateo — Operational Index

> Canonical agent cheat-sheet. **Règles toujours actives seulement** — le détail vit dans `docs/`,
> les conventions par zone dans `.claude/rules/` (chargées quand la zone est touchée), les
> procédures événementielles dans `.claude/skills/`. Si un fait est évident depuis les noms de
> fichiers, il n'est pas ici ; si c'est du récit (pourquoi, quand, qui a mordu), il vit dans
> `specs/courantes/etat-des-lieux.md` ou le doc canonique — jamais ici.
> Read order: **this file → `docs/project-map.md` → `specs/courantes/`**.

## 1. What this is

Amateo (édité par Maratech — les deux noms sont une **variable, jamais un littéral** :
`App\Service\ProductIdentity` / `shared/lib/product.ts`) generates per-club, per-season training
schedules for basketball clubs (FFBB). A constraint solver (OR-Tools CP-SAT) places teams into
venue time-slots under hard rules + a soft scoring objective. **Backend** orchestrates/persists/
exposes the API, **engine** solves, **frontend** renders (wizard → generate → work-loop).

## 2. Stack & zones

| Zone | Lang / Runtime | Entry point | Role |
|------|----------------|-------------|------|
| `backend/` | PHP 8.4 · Symfony 7.4 · API Platform 4.4 · Doctrine ORM 3.7 | `public/index.php` | API, persistence, async orchestration |
| `engine/` | Python 3.14 · FastAPI · OR-Tools CP-SAT | `app/main.py` | Schedule solver (`POST /generate` · `/place-matches` · `/validate-assignments`) |
| `frontend/` | TS · React 19 · Vite · Tailwind 4 | `src/main.tsx` | UI — auth · planning work-loop · data-entry wizard |
| `landing/` | HTML/CSS statique (zéro build) | `index.html` | Vitrine publique, huit pages — **hors app**, aucun lien avec `frontend/` ; marque écrite dans le HTML, `config.js` = ce que `assets/site.js` consomme |
| `system-pages/` | HTML/CSS statique (zéro build) | `503.html` | Pages servies **quand l'app est morte** (503 subie + maintenance) — par **Caddy**, hors Docker ; frère de `landing/`, marque jamais en littéral (`.claude/rules/system-pages.md`) |
| `specs/` | Markdown | `specs/README.md` | Living specs (initiales/courantes/evolution) |

**Boundaries (critical — never cross):** `frontend → backend` via `/api/*` · `backend → engine` via
`POST http://engine:8000/generate` · `backend → frontend` via Mercure SSE (protocol 1.0, web-path
topics) — `/clubs/{clubId}/schedules/{scheduleId}` (generation progress), `/clubs/{clubId}/travel`
(async travel-time computation) and `/clubs/{clubId}/placement` (async match-placement run,
terminal bascule only, `docs/security/mercure.md`) · **engine is reactive, it NEVER calls the backend** ·
**frontend NEVER calls the engine directly** — et **aucun proxy `/engine` nulle part, ne jamais en
(ré)introduire** (l'ancien exposait le solveur SANS authentification) : pour debugger,
`docker compose exec engine …` fait le travail.

## 3. Key commands

Backend, engine and frontend tooling run **inside Docker** (Makefiles wrap Docker Compose).

```bash
make start | stop | install | test | lint     # root orchestration
make bootstrap              # JWT keypair + create/migrate dev DB — re-run after a pull adds migrations
cd backend && make test     # PHPStan(lvl8) + CS-Fixer + PHPUnit testsuite Unit SEULEMENT (§10.1)
cd backend && make tests-complete             # miroir exact de la CI — vert requis AVANT de demander le GO de merge (§10.1)
cd backend && make behat    # tests fonctionnels Gherkin FR (API réelle) — base `amateo_behat` recréée à chaque run (`backend/docs/commands.md`)
cd engine  && make test     # ruff (+format --check) + mypy + bandit + deptry + pytest  | make format
make -C frontend dev        # Dockerized Vite :5173 (proxies /api, /.well-known/mercure)
make -C frontend e2e        # Playwright entièrement dockerisé — exige stack + dev lancés
make ci-releve [DAYS=14]    # POURQUOI chaque job CI rouge l'a été (API GitHub par `gh`, sans Docker) — avant de dire « flaky » (docs/ops/ci-runner.md §8)
make ci-mesure [DAYS=30] [PART=origin/<base>] [RUN=<id>]   # minutes hébergées contre le quota (seuils de réserve), plafonds de temps, relevé hebdo, part de test (docs/ops/ci-runner.md §8-§9)
make behat-temps LOG=<journal> | JOB=<id de job GitHub>   # où part le temps d'un run Behat, par feature (docs/ops/ci-runner.md §8)
make epreuve-up WT=<worktree> | epreuve-status | epreuve-down   # worktree : Behat/e2e sur la stack d'épreuve (:8181, §10.5)
```

## 4. CI — ce qui gate quoi

Graphe des jobs, rôles et pièges : **`docs/testing/testing-strategy.md` §1** (canonique). Qui teste
quoi, par axe, et les angles morts : `docs/testing/test-coverage-map.md`.

- **Où tourne la CI** : pool, variables de routage, VM éteinte = checks « Queued » (file de 24 h,
  seulement tant que les variables pointent vers elle) : `docs/ops/ci-runner.md` §2 et § Branche
  de lot. Required checks de `main` : la liste se lit par `gh pr checks <n> --required` ; `strict`
  (branche à jour), `enforce_admins`, **Preflight** (refuse les PR de fork).
- **Trois régimes, triés par l'événement et la branche CIBLE** (jamais par dossier touché) : PR vers
  `main` = gate **complet** ; PR vers `lot/<sujet>` = le seul job « Lot Gate » (il ne joue ni `backend-tests`, ni Behat, ni e2e, ni Rector, ni Semgrep) ; push `main` = le
  seul job « Main Verdict ». Gardés par `CiWorkflowRegimeTest`. Composition du Lot Gate, rulesets
  `lot/**`, pièges : **`docs/ops/ci-runner.md` § Branche de lot** ; jobs : `docs/testing/testing-strategy.md` §1.
- **Un plafond de temps de suite** (`test-time-ceiling.json`) ne remonte que sur la ligne datée du
  fondateur dans le corps de la PR ; couverture hebdomadaire : `docs/testing/testing-strategy.md` §1.
- **Un plafond de volume de tests** (`test-volume-ceiling.json` : scénarios Behat, tests e2e) suit la même règle, par exécution ajoutée ; `make test-volume`, détail `docs/ops/ci-runner.md` §8.
- **Bloquant = chemin listé dans le step `Blocking suite` (ou le step filtré) du job
  `blocking-tests` dans `.github/workflows/ci.yml`** — jamais l'annotation `#[Group('phase1')]`
  (bien plus de fichiers la portent que le step n'en liste). Un test annoté mais non listé tourne
  dans `backend-tests`, qui ne bloque pas `build-docker`. « X est bloquant » se vérifie dans `ci.yml`.
- La liste de « quels tests gatent » vit dans **`docs/testing/blocking-tests.md`** — maison
  unique, gardée par `BlockingTestsListMatchesCiTest` (⇄ `ci.yml`, les deux sens). Ce que chaque
  test garde en détail : **son propre docblock**.
- Dans `ci.yml`, tout job du gate complet a `needs: preflight` ; seul `build-docker` attend en plus
  `blocking-tests` et `engine-tests` ; le chapeau `functional-tests` (Behat) attend ses deux moitiés
  `functional-tests-a` et `-b`. Les autres required checks (`rector`, `dependency-audit`,
  `secrets-scan`, `semgrep`, `engine-semantics`, `functional-tests`, `backend-tests`, `frontend`…)
  ne dépendent pas du gate bloquant.

## 5. Conventions (core — détail par zone dans `.claude/rules/`)

- **Backend** : PHPStan lvl 8 · CS-Fixer risky · **Rector PHP 8.4 FAIT convention** (`src/` ET
  `tests/`) · **Symfony LTS 7.4** (dérive → `composer update`, JAMAIS un pin) · PHPUnit 11.
- **Engine** : ruff — **`ruff format` fait convention, gardé en CI** · mypy `strict` · pytest +
  goldens + invariants + hypothesis.

## 6. Critical invariants (le doc pointé fait foi)

- **Multi-tenant, 3 couches** : Doctrine `TenantFilter` + listener **priority 7, APRÈS le
  firewall — ne jamais le remonter** ; **PostgreSQL RLS ACTIVE** ; Club/User scopés dans leurs
  providers ; le listener retourne immédiatement sur `/api/admin/**`. → `backend/docs/TENANT.md`
  + `docs/security/rls.md`.
- **JWT applicatif en cookie httpOnly** — `Secure` piloté par `JWT_COOKIE_SECURE`, **jamais
  `isSecure()`** ; Bearer accepté pour scripts/Behat. → `docs/security/jwt-cookie.md`.
- **Superadmin SA0** : identité globale séparée, firewall stateful `/api/admin/**`, TOTP ; un JWT
  club ne franchit jamais ce firewall, la session admin ne pose jamais `app.club_id`. →
  `specs/courantes/superadmin-auth.md`.
- **Pages publiques à token** (coach-wish, club-approval, invitation) : le token EST
  l'identité, 404 byte-identique, rate-limit IP ; le contrôleur pose lui-même `app.club_id`
  (relâché en `finally`). → `docs/security/rls.md`.
- **Concurrence** : `ClubGenerationLock` Redis + verrou asyncio par club côté engine ; placement
  matchs = rail **asynchrone** (Messenger, patron de la génération) avec son propre
  `MatchPlacementLock` (ADR-0003, amendement 2026-10-04) ; naissance/re-datage
  d'une fenêtre de plan de période = `SchedulePlanProvisioner::lockClubWindows` (grain club+saison,
  pris **avant** `lockPlanScope`, ordre club → entrée uniforme sur les trois écritures).
- **Version chargée** (ADR-0002, amendement 2026-11-03 ; exception : ADR-0007) : seule la version
  chargée (l'étoile) d'un plan se modifie, se valide et part au moteur ; les autres se consultent
  (409 `not_loaded_version`, `VersionEditability`). **Seule exception** : « Valider ces modifications »
  (`POST /api/schedule_plans/{id}/apply-pending-changes`, `PendingChanges::apply`) écrit la version
  EN VIGUEUR du socle, et seulement sa copie du froid, le coach de ses séances, son entrée figée et
  son empreinte — aucune séance ne bouge, aucune version ne naît.
- **Socle froid** (ADR-0007, remplace l'ADR-0002 pour le plan de saison) : le planning de saison se
  **retravaille** (copie), comme tout planning validé, il ne se rouvre pas ; chaque version porte la **copie de son froid**
  (`schedule_state`) ; matchs, radar, plans de période et saison suivante lisent l'en vigueur **par
  une seule porte, `App\Plans\InForce`** — les lecteurs nommés ne lisent ni le pointeur ni une famille froide en direct
  (`InForceDoorTest`). Un champ ajouté à une entité de saison ou de plan se déclare froid ou libre
  (`#[Family]`, `FamilyDeclarationSweepTest`).
- **Génération async** : controller → Messenger (Redis) → handler (snapshot figé → POST engine →
  import → Mercure). Worker = conteneur `messenger-worker`.
- **Grille de gymnase possédée par la période** (ADR-0002, intact) : slots d'une période = **copie**
  prise à la naissance du plan, jamais d'union avec la saison ; overrides sparse ; pin orphelin
  → 422 (`OrphanPinGuard`). Les verrous HARD d'une période survivent à « Régénérer » (version
  SOURCE du plan, `SchedulePlanProvisioner::lockSourceScheduleIdOfPlan` ; « Charger » les pose).
- **Chaque planning vit dans sa bulle** (ADR-0008, remplace « le socle commande les plans de
  période ») : une période reçoit à sa naissance une **copie** de ses règles et de ses passerelles
  (comme de sa grille) et ne suit plus le planning de saison ; **valider le socle ne
  supprime aucun plan de période**, un changement de structure (équipes, gymnases, coachs, coach
  principal) INFORME (« à revoir », `StructureMark`). « Garder ses créneaux de saison » retient une
  **photo**, jamais relue au socle. Reste vrai : **aucune génération de période sans socle EN
  VIGUEUR** (`SocleGuard`) — « et si le socle n'a pas de version ? » est un cas IMPOSSIBLE, jamais
  un repli à écrire.
- **Contrat backend⇄engine** : Pydantic ⇄ payload, `engine/CONTRACT_VERSION` (**1.12**, un seul
  contrat pour `/generate` · `/place-matches` · `/validate-assignments`, **allégé** : un champ que le
  solveur ne lit pas n'est ni envoyé ni accepté), **sync manuelle, pas de codegen** — gardé par les 3 `*ContractSchemaTest`.
- **FFBB outbound** : hosts hard-codés (SSRF-safe), best-effort, le frontend n'appelle jamais FFBB.
  → `backend/docs/ffbb-api.md`.
- **Solveur** : single-pass (aucune passe de relaxation ; le solve enchaîne placement puis bonus
  d'enchaînement borné, `CHAINING_PHASE_MAX_SECONDS`), budget adaptatif 60/180/600 s, INFEASIBLE → `status="failed"` +
  diagnostics expliqués ; **SEULE exception : « la réservation gagne »** — un verrou HARD qui
  contredit une règle l'emporte, le planning est produit et l'écart nommé. Aucun autre repli de
  relaxation. Ce que le Récap dit voué à l'échec est refusé 422 `blocker` AVANT le moteur, sur les
  trois guichets de génération. Exception : une équipe au-dessus de son nombre de séances par ses
  séances verrouillées est bloquée au Récap et refusée par `/generate` et `/regenerate`, pas par
  `/fill` (au comblement seules les réservations comptent).
  → `docs/architecture/adr-0001-single-pass-solve.md`.

## 7. Workflow rules (orchestrator)

**Qui lance les agents** : l'orchestrateur lance ceux du cycle, chacun à son étape, une fois
l'étape précédente validée par le fondateur (`smith` d'office sur les plans sensibles, étape 2) ;
les autres agents et skills, seulement quand le fondateur les demande — sauf ceux qu'une étape du
cycle impose (`documentation-update`, `/validation-runner`, `/security-review`).
**`mouse` (localisateur)** : `oracle`, `morpheus`, `smith`, `neo`, `tank` le lancent eux-mêmes quand l'emplacement est
inconnu ou le balayage large, et lui SEUL (`mouse` ne lance personne) ; l'orchestrateur peut aussi joindre une carte au brief.
La carte est une PISTE : l'agent lit lui-même ce qu'il modifie ou cite (étape 0 non déléguable). Détail : `.claude/agents/mouse.md`.
**Les subagents reçoivent ce fichier, le `CLAUDE.md` global et l'index mémoire dans leur contexte**
(vérifié 2026-11-05 sur `neo` et `tank`) — ils ne les relisent pas ; leur fiche ne porte que leur rôle
et pointe ici pour le reste. **L'index mémoire s'adresse à l'orchestrateur** : pour un agent, en
cas de conflit, sa fiche et ce fichier passent avant la mémoire ; une note de mémoire sur une décision
ou un état est une PISTE à vérifier à la source, jamais un fait. **Un sujet à la fois à l'écran** : on ne parle au fondateur que quand la
console est libre ; tant qu'il n'a pas clos le sujet en cours, les autres (résultats d'agents,
questions, bilans) attendent avant de s'afficher.
**Git (non négociable)** : **JAMAIS de commit sur `main`** (docs/specs compris) —
branche puis PR ; **JAMAIS de merge sans le GO explicite du user** — **sauf dans un lot validé par
le fondateur : merge autorisé dès que la CI est verte**, pour les PR **vers `lot/<sujet>`**
seulement — **la PR finale `lot/<sujet>` → `main` exige TOUJOURS le GO du fondateur** (ni validation
de plan, ni tag, ni déploiement, ni prod) ; push libre, stop à « PR ready » ;
**jamais de merge par contournement des checks** (bouton admin, `--admin`, runner indisponible
compris) : on attend le vert, en rallumant la VM si les variables de runner pointent vers elle
(`docs/ops/ci-runner.md`) ;
**avant tout GO ou merge d'une PR vers `main`** (la PR finale d'un lot comme toute autre) : lire la
sortie COMPLÈTE de `gh pr checks <n>` — deux lignes « skipping » sont admises, « Lot Gate » et
« Main Verdict » ; toute autre bloque le GO. ⚠ Le code retour ne compte pas ici (0 même avec des
« skipping »). Variante mécanique : `gh pr checks <n> --required --json name,bucket` sans aucune
entrée `skipping`. Pourquoi, remède : `docs/ops/ci-runner.md` § Branche de lot ;
**une seule PR ouverte à la fois** — deux en simultané seulement si merger l'une n'affecte pas
l'autre (roadmap, état des lieux, `ci.yml` partagés = dépendantes) ; **on n'ouvre JAMAIS une PR dont
la branche modifie un fichier déjà modifié par une PR ouverte** — avant d'ouvrir, comparer
`git diff --name-only origin/<base>...HEAD` (base = branche cible de la PR) aux fichiers des PR ouvertes **de même branche cible** (`gh pr diff <n> --name-only` ; une PR vers `lot/<a>` et la PR finale `lot/<b>` → `main` ne se bloquent pas, le recouvrement se règle au rebase de la seconde),
intersection non vide = la branche attend le merge ; les autres branches attendent.
**J'agis / j'attends** (orchestrateur) :
- **J'attends** — message court ou ambigu, question, constat, idée, réponse à une question de
  conception, « c'est mergé » : je réponds, rien ne se lance (« Tests » reçoit une réponse, zéro
  commande). **Passe de tests du fondateur** : je note ses mots, rien d'autre (ni code, ni ligne de
  roadmap, ni commit) jusqu'à ce qu'il dise la passe finie.
- **J'agis sans redemander** — plan validé en entier : tests rouges, code, doc et validation locale
  se déroulent jusqu'au bout, lots suivants indépendants en worktree ; l'OUVERTURE d'une PR,
  elle, suit la règle Git ci-dessus (une seule, deux si elles sont indépendantes et sans fichier commun) ;
  chantier fini + règle respectée = la PR s'ouvre sans demander. **Dans un lot validé** : j'enchaîne ; ne reviennent au fondateur que le cadrage d'`oracle`
  et le plan de `morpheus` (à valider), puis la PR finale (règles de merge ci-dessus).
- **Toujours son GO** — merge hors lot, tag, déploiement, écriture sur sa base, ouverture d'une
  ligne de roadmap, marque.
- **« On en est où »** → un tableau d'état, puis je continue ce qui était autorisé.
- **Ton** : cadrage, plan, question et bilan en phrases complètes ; suivi d'exécution (code, tests,
  CI) en grandes lignes télégraphiques.

**Branche `release`** = iso-prod, pilotée par le workflow de déploiement (recalée sur le commit
déployé) — **jamais de commit direct** ; correctif rapide = PR vers `release` puis report sur `main`
(`docs/ops/deploy.md`). Un correctif passé par `release` n'a aucun run `ci.yml` : son scénario se
prouve sur la stack d'épreuve, `make -C backend tests-complete` tourne en local, et son report sur
`main` rejoue le gate complet.

**Deux lanes — choisir AVANT de commencer et le dire** :
- **Full** (défaut : feature, comportement/API/schéma, axe §7.1).
- **Light** (TOUTES : ≤2 fichiers, zéro comportement/API/schéma, zéro axe) : implémenter →
  tests verts → `documentation-update` → PR → GO user. **Tout code applicatif passe par `neo`,
  dans les deux lanes** — l'orchestrateur ne code jamais ; en Light, pas de `tank`
  séparé (règle 2026-10-30). Zéro comportement, donc zéro test ; si un test s'impose, la voie est Full.
- **PR de doc ou de consignes seules** (zéro code, quel que soit le nombre de fichiers) : `trinity`
  en worktree → `make -C backend tests-complete` (gardes de documentation) → description de PR =
  contrôle de complétude (skill `documentation-update` § Doc-only PRs) → GO du fondateur ; ni
  `oracle`, ni `morpheus`, ni `tank`, ni `neo`.

**Cycle full lane** :
0. **Lire le CODE avant d'analyser** — tout constat vérifié (grep/read/test) et cité
   `fichier:ligne`, jamais de mémoire ni depuis un doc ; jamais « vérifié » sur balayage partiel.
1. **Need validation** (agent `oracle`, lecture seule) : ce qui a été compris (dans les mots du
   user), puis analyse RAPIDE — l'existant cité `fichier:ligne`, ce qui coince, 2-3 directions, les
   questions qui décident. **Il ne tranche rien** : la direction se règle en discussion. **User
   valide — pas de `/plan` avant.** Jamais un identifiant (P4-…, D…) sans son contenu en une phrase.
2. `/plan` (agent `morpheus`, porte la checklist §9 — dont **contrats nouveaux** et **tableau
   comportement → scénario**, qui est le brief de `tank`, **carte des conséquences** et **parcours de bout en bout**) ; `smith`
   **obligatoire** si le plan touche moteur, génération, wizard ou axe §7.1, optionnel sinon. User valide.
   **Plafond : 4 versions** (v1 → smith → v2 → … v4 = dernière, pas de v5) ; le reste ouvert devient question au fondateur ou limite écrite (2026-11-17).
3. **Le contrat d'abord** : pour chaque décision de COMPORTEMENT, `tank` écrit le scénario Behat en
   français, ROUGE ; un test ne s'écrit jamais pour une couleur, un libellé ou un placement. `neo`
   implémente **strictement dans le scope** (zéro refactor opportuniste) jusqu'au vert et n'adapte un
   test que MÉCANIQUEMENT (renommage/signature), jamais n'en crée ni n'en supprime (option A, charte
   `docs/testing/tests-par-parcours.md`). Un plan de plus d'une tranche (découpage de `morpheus`)
   ne se confie jamais en entier à un seul `neo` ni `tank` : un agent NEUF par tranche, qui commite et rend la main.
   Un agent arrêté à sa limite de tours est coupé net, sans tour de conclusion : avant de le relancer (SendMessage) ou de confier la suite à un autre, l'orchestrateur lit `git status` et `git log` de son worktree ; seul ce qui est commité est acquis.
4. **NR obligatoire si axe §7.1 touché — même PR, porté par `tank`.** ⚠ `phase1` ne gate pas (§4) :
   un NR qui doit gater = step `ci.yml` **ET** ligne `docs/testing/blocking-tests.md`, même PR — sinon le dire.
5. **« Résolu » ne se dit qu'après avoir JOUÉ les variantes du cas** (réservé, libre, période ; règle
   fondateur 2026-10-30) ; où ranger chaque variante (ligne « Quand / Alors », ou ligne d'`Exemples`
   comptée) : `docs/testing/tests-par-parcours.md` §0.
   - **Pas de suite lourde en local pendant qu'un run de CI tourne dans la VM** (`tests-complete`, Behat, e2e, `make -C frontend test`, stack d'épreuve ; décision fondateur 2026-12-01) : on la lance avant de pousser, ou on attend la fin du run. Contrôle et raison : `docs/ops/ci-runner.md` §8.
   - **Tests verts en local avant de proposer le merge** : `/validation-runner` (suite ciblée +
     contrats cross-zone). Table feature↔zone d'un Behat rouge en CI : `.claude/skills/validation-runner/SKILL.md`.
   - **Behat** : le gate est le job CI `functional-tests` ; la suite entière ne se rejoue pas en
     local avant chaque PR (décision fondateur 2026-10-11).
   - **Le scénario du chantier** se joue sur la stack d'épreuve : rouge `tank`, vert `neo`, falsifié
     `tank` (créneaux, correctif urgent prioritaire : `docs/testing/tests-par-parcours.md` §7).
   - **Avant le merge d'une PR vers `lot/<sujet>`** : `/validation-runner` ET `make -C backend
     tests-complete` (complet, obligatoire) verts en local, ET sur la stack d'épreuve (décision
     fondateur 2026-11-10) **seulement** les features Behat et specs e2e qui prouvent DIRECTEMENT la
     PR : celles qu'elle crée ou réécrit, plus la feature « de zone » nommée par son plan (décision
     fondateur 2026-12-03). Avant de choisir, `grep` des consommateurs de ce que la PR change
     (symbole, clé de copie, texte, route) dans `backend/features/`, `backend/tests/Behat/` et
     `frontend/tests/e2e/` : une suite dont les étapes lisent ce qui change est jouée. Le corps de
     la PR liste ce qui est joué et « le reste : gate de la PR finale » (`functional-tests` et
     `e2e` de la PR `lot/<sujet>` → `main`), où un rouge se diagnostique par `git bisect`
     (`docs/ops/ci-runner.md` § Branche de lot).
   - **Contrôle visuel** (agent `switch`) si le plan nomme des écrans dont l'apparence change :
     captures sur un club de test du bac à sable + passe de design, AVANT de dire au user « prêt ».
6. Résumé (liste des détails tranchés par l'orchestrateur, pour que le fondateur puisse en contester un ;
   la part de test du diff, par `make ci-mesure PART=origin/<base>`) +
   **`documentation-update` (avant CHAQUE PR, les deux lanes)** — « rien d'impacté » se
   conclut en regardant, jamais en supposant.
7. **`/code-review` : le fondateur seul le déclenche.** **`/security-review` est systématique**
   si la PR touche un item de cette **liste fermée** : auth · memberships · code FFBB / identité
   club · démo · horloge simulée · page publique à token · RGPD / purge ou export de données ·
   intégration externe sortante (FFBB, IGN, télémétrie) · **isolation entre clubs** (tenant/RLS,
   sujets Mercure, données d'un club lues ou écrites par la génération). Lancée par l'orchestrateur,
   exécutée par un agent neuf qui n'a pas écrit le code. Répondre à une revue : skill
   `review-response` (plafond 4 rounds, GO fondateur dès le round 2).
8. PR → **GO explicite du user** (vers `main` : lecture de `gh pr checks` d'abord, règle §7 Git) → merge. **Après chaque merge, toute PR suivante / empilée est
   rebasée sur sa base à jour (`main`, ou `lot/<sujet>`) et RE-VALIDÉE (les suites de l'étape 5 rejouées sur la base réelle)
   AVANT de proposer le GO suivant** — une PR empilée n'hérite jamais du vert d'avant le merge.

### 7.1 Structuring axes (liste fermée — NR requis si touché ; l'étendre = décision user)

La liste borne aussi le **sensible** (avec les tests d'abus et le moteur) : là seulement, un second
angle de test est voulu (`docs/testing/tests-par-parcours.md` §1).

tenant isolation · generation pipeline (controller→messenger→engine→import→Mercure) ·
**constraint semantics** (une contrainte saisie doit être honorée par le solveur — smoke
sémantique, pas juste COMPLETED) · planning lifecycle (plan SEASON pointé = calendrier ;
valider/retravailler + verrous — ADR-0002, ADR-0007) · **périmètre engagé** (équipe en compétition : niveau
figé ; sa suppression est forte, elle ne passe qu'en confirmant l'annonce de ce qui part) · backend↔engine contract (CONTRACT_VERSION) ·
auth & memberships.

## 8. Documentation rules

`CLAUDE.md` = index court ; `docs/` = détail ; **one canonical home, no duplication**. Root
`AGENTS.md` pointe ici ; `<zone>/AGENTS.md` = détail de zone. Mise à jour via le skill
`documentation-update` avant chaque PR. Décisions structurantes → ADR
(`docs/architecture/adr-index.md`). Décision business prise en session (positionnement, marque,
prix, juridique, terrain) → l'agent `niobe` met `business/` à jour (hors dépôt, hors PR,
jamais exigé en CI ; ce qui doit être opposable au code est recopié en substance dans
`specs/courantes/` par `trinity`).

**Les deux fichiers de suivi — ne jamais les confondre** : `specs/evolution/roadmap.md` =
**l'ouvert seulement** ; `specs/courantes/etat-des-lieux.md` = **le livré + les décisions fermées**.
Un item livré **quitte** la roadmap (jamais en ✅). « Est-ce que X est fait ? » se répond dans
l'état des lieux.

**Provenance : jamais le nom d'une personne ni d'un club réel** — on ne dit pas de qui ni de quel
club vient une règle ou un exemple (« cas réel de <club> », « retours <prénom> », « founder case »)
dans le code, les tests, les specs ou les docs : on écrit la règle et l'exemple chiffré. Ne sont pas
visés : les identifiants techniques (`BcclSeeder`, `seed-bccl`, fixtures `bccl_*`), les données
publiques (clubs FFBB des imports), les tiers des fichiers de dépendances, et les repères « décision
fondateur JJ/MM » qui datent une règle active ; le récit daté vit dans
`specs/courantes/etat-des-lieux.md` (fondateur, 2026-11-05). **Même discipline, plus large : aucune
information sans valeur** — un commentaire ou une doc ne porte que ce qui aide à lire, tester ou
exploiter (la règle, l'exemple chiffré, le piège) ; sans réponse à « à qui sert-elle dans six mois ? »,
on ne l'écrit pas (fondateur, 2026-11-07).

## 9. Scope checklist

La checklist de cadrage (zone, dossiers autorisés/interdits, fichiers probables, doc à mettre à
jour, axes §7.1 → NR, feature Behat qui prouve la zone si backend/engine touché — info de
couverture, pas un run local obligatoire, §7 étape 5) **vit dans `.claude/agents/morpheus.md`** —
maison unique, c'est l'agent qui l'exécute. Tout plan produit doit la remplir littéralement.

## 10. Gotchas (top)

1. ⚠ **`make phpunit` = `--group phase1` seul (un fichier : `make -C backend phpunit F=tests/… [FILTER=…]`) · `make test` = testsuite `Unit` seule** — or la CI
   `backend-tests` lance `phpunit tests/` ENTIER. **`make -C backend tests-complete`
   vert avant tout merge — PR vers `lot/<sujet>` comprise, où `backend-tests` ne tourne pas** (miroir CI — détail : `backend/docs/commands.md`) ; vers `lot/<sujet>`, la PR
   se pousse dès le rebase et cette suite tourne en parallèle du Lot Gate ; vers `main`, elle tourne AVANT de pousser (§7 étape 5). Chaque
   dossier de `tests/` est dans une testsuite (garde `TestsuitesCoverEveryTestDirectoryTest`).
2. Pas de `contracts/` ni `tests/` à la racine du dépôt — les tests cross-stack vivent dans
   `backend/tests/`.
3. Tenant résolu côté serveur depuis le JWT **uniquement** — l'en-tête `X-Club-Id` n'existe plus
   côté serveur (AUD-SEC-25, `TenantFilterListener::resolveClubId`).
4. ⚠ **Garde-fou actif** (hook PreToolUse Bash, `.claude/hooks/bounded-loop-guard.sh`) : toute
   boucle d'attente `while`/`until` DOIT être bornée par `timeout <durée>` ≤ 4 h — sinon refus
   (attendre la fin d'un journal, jamais un `pgrep -f` qui se trouve lui-même).
5. ⚠ **Worktree = sa propre stack Docker, jamais celle du fondateur** — `backend/scripts/lib/stack-resolve.sh`
   classe chaque copie : **principal** (stack du fondateur, CI) · **nu** (worktree par défaut : socle de
   test privé `amateo-test-<hash>`, sans port publié, liste FERMÉE de cibles `make -C backend` —
   `tests-complete`, `test`, `phpunit`, `phpstan`, `cs`… ; **`make -C backend test-destroy` à la fin
   du worktree**, `test-down` = simple pause ; **`tests-complete` balaie d'abord, dans toute copie, les
   stacks `amateo-test-*`/`agent-*` dont le worktree n'existe plus et le cache de build de plus de 7
   jours** (`stack-sweep.sh`, filet — pas une dispense)) · **épreuve** (UNE stack
   complète et seedée, `make epreuve-up WT=<worktree>`, pour Behat et e2e ; `epreuve-status` avant,
   `epreuve-down` après ; refus si occupée) · **unknown** : refusé. Une cible Docker hors liste en nu est
   refusée, jamais redirigée vers le principal. Détail : `backend/docs/commands.md` ; rôle des agents :
   `.claude/agents/neo.md` §Worktree.
6. ⚠ **Agents : une commande simple par appel Bash, `rtk` sur les lectures longues.** L'isolement du
   worktree refuse ce qu'il ne sait pas vérifier : jamais `git push`
   et `make` dans la même ligne, ni variable (`W=$PWD`, `$C exec …`), `$(…)`, `cd` calculé, script écrit
   dans la commande (`python3 - <<EOF` → Edit/Write), `sh`/`bash` chaîné. Chemin absolu en clair, un
   seul geste, un filtre de sortie au plus ; un refus se corrige en simplifiant, jamais en contournant.
   Lectures longues préfixées `rtk` (`rtk git diff`, `rtk git log`, `rtk grep`) : même résultat, moins
   de tokens — écrit ici pour que la règle ne dépende pas du fichier d'instructions global, privé.

**Pointers:** `docs/project-map.md` (**la carte** — zones, ops, sécurité, tout le reste) ·
`docs/glossary.md` · `docs/testing/testing-strategy.md` · `docs/testing/tests-par-parcours.md` (charte des tests : ce que chaque niveau prouve, par parcours — maison de l'agent `tank`) · `specs/evolution/roadmap.md`
(**l'ouvert**) · `specs/courantes/etat-des-lieux.md` (**le livré**) ·
`docs/architecture/adr-index.md` · `backend/docs/commands.md` · ops : `docs/ops/` · sécurité :
`docs/security/` · clés `config` d'une contrainte : `backend/docs/constraint-config-keys.md`.
