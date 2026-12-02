---
name: dependabot
description: Traite toutes les PRs Dependabot ouvertes — vérifie que chaque upgrade ne casse rien, répare si besoin, lance les tests, merge et pousse le correctif. Invoquer ce skill vaut GO de merge pour les PRs Dependabot uniquement (sauf les majeures : fiche au fondateur d'abord).
---

# Dependabot — traitement des PRs de dépendances

Tu traites **toutes les PRs Dependabot ouvertes** du dépôt, de bout en bout. L'invocation de ce
skill par l'utilisateur **vaut autorisation de merger ces PRs-là** (et uniquement celles-là — la
règle « jamais merger sans go » reste en vigueur pour tout le reste). **Exception : une montée de
version MAJEURE** attend la décision du fondateur sur sa fiche (étape 1, point 2).

**Régime** : les PR de version visent la branche de lot permanente `lot/dependabot`
(`target-branch` de `.github/dependabot.yml`), où seul « Lot Gate » tourne ; on y merge chaque PR
(`--squash`). Une PR finale `lot/dependabot` → `main` joue le gate complet une fois et exige TOUJOURS
le GO du fondateur — ce skill ne la merge pas (`docs/ops/ci-runner.md` § 9, « Règles de geste »).

## Étape 0 — Inventaire & tri

1. `gh pr list --author app/dependabot --state open` — liste complète (colonne base : `lot/dependabot` ;
   une PR de sécurité GHSA vise `main`, à confirmer).
2. Grouper par **zone** : `frontend` (npm), `backend` (composer), `engine` (pip), `ci`
   (github-actions). Traiter zone par zone, une PR à la fois dans la zone.
3. Dans chaque zone, ordre : **mineurs/patch d'abord, majeurs en dernier** (un majeur cassant ne
   doit pas bloquer les mineurs sains). Les PRs « group » de Dependabot passent avant les PRs
   individuelles qu'elles englobent (souvent Dependabot ferme les doublons tout seul après merge).
4. Vérifier que la CI de `main` est verte avant de commencer — sinon la réparer d'abord (une base
   rouge rend le verdict des PRs illisible). Le lot `lot/dependabot` doit être à jour de `main`
   (« Rebase final », `docs/ops/ci-runner.md` § 9) avant les nouvelles PR du mois.

## Étape 1 — Par PR : vérifier

1. `gh pr checkout <n>` puis rebase sur le lot à jour (`git fetch origin && git rebase origin/lot/dependabot`).
   Conflit de lockfile → régénérer le lockfile (`npm install` / `composer update <paquet>` /
   pip selon la zone) plutôt que résoudre à la main — **toujours DANS le container de la zone**,
   jamais sur l'hôte (voir l'encart Flex ci-dessous : c'est le container qui porte les plugins qui
   contraignent la résolution). Deux PR qui touchent les mêmes requirements / lock se mergent
   l'une après l'autre : la seconde est rebasée sur le lot à jour.
2. **Majeur ?** Lire le changelog/notes de migration du paquet (WebFetch sur le repo GitHub du
   paquet) AVANT de lancer les tests — savoir quoi surveiller. **Si le paquet collecte ou émet des
   données** (télémétrie, monitoring, analytics, crash-reporting) : vérifier dans le changelog les
   **défauts de collecte / PII qui changent** (une majeure peut rallumer une catégorie éteinte).
   S'il en change un ⇒ poser un **verrou d'options + test** dans la MÊME PR, patron
   `frontend/src/test/sentryOptions.test.ts` (il fige chaque catégorie de collecte, défaut v11
   « non défini = tout collecter »).
   **Fiche majeure (consigne fondateur 2026-10-16)** — pour CHAQUE montée de version majeure,
   rédiger une fiche courte en langage simple, preuves à l'appui (notes de version + code cité
   `fichier:ligne`). **Elle s'ouvre par « C'est quoi »** (consigne fondateur 2026-12-02) : à quoi
   sert la dépendance chez Amateo et où elle tourne (zone, conteneur, dev/prod/CI). Puis quatre
   questions :
   1. **Qu'est-ce que ça apporte de plus ?** (fonctionnalités, correctifs de sécurité, fin de
      support de l'ancienne version)
   2. **Qu'est-ce que ça change pour nous ?** (config, code, image, contrat — concrètement dans
      NOTRE dépôt, prod comme dev)
   3. **Quel risque ça engendre ?** (ce qui peut casser, où, comment on le détecte, retour arrière)
   4. **Qui va être impacté ?** (gestionnaires et coachs des clubs, fondateur en exploitation
      prod, dev local, CI — ce que chacun verrait concrètement)
   La fiche est présentée au fondateur **avant** le merge de la majeure : il décide sur la valeur
   et le risque, pas parce que Dependabot la propose. Une image/service présent en dev ET en prod
   (Mercure, Redis, nginx…) monte **des deux côtés à la même version** — jamais d'écart dev/prod.
3. Installer et lancer la **suite de la zone** :
   - `frontend/` : **dans le container**, jamais sur l'hôte — `make -C frontend test` (qui enchaîne
     `lint` = eslint + `tsc -b --force`, puis vitest ; `lint` rebâtit d'abord l'image tooling, qui
     COPIE le code). Une commande lancée hors de ces cibles (`docker compose … run frontend-tooling`)
     exige `make -C frontend install` avant. Compléter par un `npx vite build` dans le même
     container si le paquet touche la chaîne de build.
   - `backend/` : dans le container — `composer install`, puis `make -C backend tests-complete`
     (PHPStan + CS-Fixer + `phpunit tests/`, miroir exact du job CI ; il enchaîne lui-même
     `db-init-test`). ⚠️ **Pas `make test`**, qui ne lance que la testsuite `Unit` (rapide, sans
     DB) — `Integration` et `Contract` restent hors de vue par construction (cf. CLAUDE.md §10.1).
     Si le lot touche php-cs-fixer, phpstan ou rector, lancer AUSSI `make -C backend rector` : ces
     trois-là sont des gates CI distincts et peuvent rougir sur du code inchangé. **Ne PAS relever
     Rector ni PHPStan au-delà de la borne P4-80** (`specs/evolution/roadmap.md` : `rector ~2.7.0`,
     PHPStan 2.3.1) ; vérifier ces deux lignes de `composer.json` après chaque lot backend.
   - `engine/` : dans le container — `make test` (ruff, `ruff format --check`, mypy, bandit, deptry, puis pytest — `engine/Makefile`)
   - `ci` (github-actions) : pas de tests locaux — vérifier que les versions d'actions existent et
     lire le diff (breaking inputs renommés/supprimés).
4. Dépendance **runtime** backend ou engine touchée (pas dev-only) → redémarrer les containers
   longue durée (`docker compose restart engine messenger-worker`). **Behat** : le gate reste le
   job CI `functional-tests` (CLAUDE.md §7 étape 5) — pas de run local systématique ici non plus ;
   un `make -C backend behat` local (sur sa base `amateo_behat`) ne se justifie que si la CI est
   bloquée ou pour diagnostiquer un Behat rouge en CI.

## Étape 2 — Par PR : réparer si rouge

1. Diagnostiquer : la casse vient-elle de l'upgrade (API changée, config à migrer, dépréciation
   devenue erreur) ou d'un flaky ? Flaky → relancer une fois avant de conclure. **Avant tout :
   la casse est-elle INTRODUITE par la PR, ou déjà présente sur `main` ?** Comparer les deux
   (ex. `git show origin/main:backend/composer.lock`) — un défaut préexistant ne se répare pas ici.

> ⚠️ **Piège composer/Flex — attendu à CHAQUE lot backend.** `SymfonyStackAlignmentTest` échoue en
> listant des paquets Symfony passés en 8.0.x ? Ce n'est ni un flaky ni une régression de notre
> code : **Dependabot résout hors de notre container**, donc sans le plugin Flex qui impose
> `extra.symfony.require` (`7.4.*`) à TOUS les splits Symfony, transitifs compris. Il tire alors la
> dernière majeure. **Correctif** : `composer update <les paquets visés> --with-all-dependencies`
> **dans le container**, ce qui conserve les montées voulues et ramène Symfony sur la LTS.
> **Surtout PAS un pin dans `composer.json`** : il traiterait le symptôme en laissant croire que les
> transitifs ne sont pas couverts (CLAUDE.md §5).
2. Réparer **notre code** pour suivre la nouvelle API — jamais figer/downgrader la version pour
   éviter la réparation. Qui répare : ce skill régénère lockfile et config lui-même ; toute
   réparation de code de production ou de test se confie à `neo` (`CLAUDE.md` §7 : tout code
   applicatif passe par lui), et à `tank` s'il faut écrire un test. Exception : si la migration
   dépasse ~1 h de travail ou touche un axe structurant (§7.1 CLAUDE.md), commenter la PR avec le
   diagnostic, la laisser ouverte, la signaler à l'utilisateur dans le bilan.
3. Committer le correctif **sur la branche de la PR Dependabot** (préfixe `(IA Claude) `,
   **aucun trailer** — fondateur 2026-09-30) et pousser. Dependabot tolère les commits ajoutés à ses branches.
4. Relancer la suite de la zone → verte.

## Étape 3 — Par PR : merger dans le lot

1. **En LOCAL, avant chaque merge dans le lot** (`CLAUDE.md` §7 étape 5) : `make -C backend
   tests-complete` ET la suite de la zone touchée (étape 1) verts — « Lot Gate » ne joue pas
   `backend-tests`, ni Behat, ni e2e. Pour une majeure, GO du fondateur sur sa fiche.
2. Lecture COMPLÈTE de `gh pr checks <n> --required` : « Lot Gate » vert, aucune autre entrée
   requise rouge ni en attente (le code retour ne compte pas). Puis
   `gh pr merge <n> --squash --delete-branch`.
3. Vérifier la base AVANT de merger : `gh pr view <n> --json baseRefName` doit dire `lot/dependabot`.
   `@dependabot rebase` remet la base sur `main` : recibler par
   `gh api -X PATCH repos/{owner}/{repo}/pulls/<n> -f base=lot/dependabot` (`gh pr edit --base`
   échoue sur un bug GraphQL « Projects classic »), puis vérifier que « Lot Gate » apparaît.
4. **Un ancien run « queued » d'une PR bloque le nouveau run** dans le groupe de concurrence :
   l'annuler (`gh run cancel <id>`).
5. `git fetch origin` avant la PR suivante, rebasée sur le lot à jour et re-validée (étape 1).
   Une seule PR à la fois dans le lot.
6. **PR finale** : quand toutes les PR du mois sont mergées dans le lot et qu'aucune n'est ouverte,
   « Rebase final » du lot sur `main`, puis PR `lot/dependabot` → `main` (gate complet, lecture de
   `gh pr checks` selon `CLAUDE.md` §7). **Elle attend le GO du fondateur.** Le lot n'est jamais
   supprimé (`lot-no-delete`).

## Étape 4 — Bilan + journal des upgrades (obligatoire)

1. **Tableau final** : PR · paquet(s) · verdict (mergée / réparée+mergée / laissée ouverte+pourquoi).
   Signaler explicitement toute PR laissée ouverte et la raison (migration lourde, axe structurant,
   breaking irréparable). Si un correctif a touché du code produit (pas seulement lockfile/config),
   le mentionner — c'est un candidat à revue.
2. **Mettre à jour `docs/upgrades.md`** (le journal du pourquoi) : une section datée par lot,
   une entrée par upgrade notable (les mineurs sans impact peuvent être groupés). Chaque entrée,
   **écrite pour le fondateur, pas pour l'agent**, répond à trois questions en français simple :
   - **C'est quoi** — ce que fait le paquet dans l'application (une phrase, zéro jargon non défini) ;
   - **Ça apporte** — ce que la mise à jour change concrètement (perf, sécu, pérennité, features)
     et pourquoi la faire maintenant plutôt que la subir plus tard ;
   - **Adapté chez nous** — ce que l'upgrade a forcé à changer dans NOTRE code (ou « rien »).
   Ce journal se committe **dans la même PR** que les correctifs quand il y en a, sinon sur une
   branche doc dédiée. Une dette découverte au passage (paquet installé jamais utilisé, config
   morte) : PROPOSER une ligne de roadmap dans le bilan (problème, preuve `fichier:ligne`, seau visé) —
   l'ouverture d'une ligne demande le GO du fondateur (`CLAUDE.md` §7) ; référencer la proposition
   depuis l'entrée du journal.
3. **Un lot qui change un CONTRAT PUBLIC laisse EN PLUS une ligne datée dans
   `specs/courantes/etat-des-lieux.md` §3** — `docs/upgrades.md` seul ne
   suffit pas : ce fichier est le journal du *pourquoi technique*, l'état des lieux est celui du
   *livré produit*, et un contrat public qui bouge (schéma OpenAPI exposé au frontend, forme d'une
   réponse API, version d'un contrat backend⇄engine) est un changement produit même quand il n'est
   voulu par personne (ex. : une montée d'API Platform qui fait passer OpenAPI de 3.1 à 3.2).
   Ne pas ajouter de ligne pour un lot qui ne touche aucun contrat exposé (dépendance
   interne, outillage, dev-only).

## Gardes-fous

- **Jamais** merger une PR dont la suite de zone est rouge.
- **Jamais** merger une montée de version majeure sans avoir présenté sa fiche (apport · changement
  pour nous · risque · qui est impacté) et reçu le GO du fondateur.
- **Jamais** downgrader une dépendance de sécurité (les PRs `security` de Dependabot sont prioritaires — les traiter en premier, toutes zones confondues).
- **Tout se lance dans les containers, backend, engine et frontend compris** (PHPUnit avec
  `APP_ENV=test`). L'hôte n'a que Docker, Docker Compose et
  Make — convention du dépôt (CLAUDE.md §3), et **toutes les cibles de `frontend/Makefile` passent par
  `docker compose`, sans exception**. Tester le frontend sur l'hôte valide une version de Node qui
  n'est celle de personne : ni celle de la CI (runners `setup-node`), ni celle de l'image tooling —
  et fait conclure à tort qu'il faut agir sur le poste du fondateur.
- Une seule PR à la fois — pas de merges parallèles (conflits de lockfile en cascade).
- **Jamais** merger la PR finale `lot/dependabot` → `main` sans le GO du fondateur.
