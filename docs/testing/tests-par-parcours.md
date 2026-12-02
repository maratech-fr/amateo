# Les tests par parcours — charte

> Ce que **chaque niveau de test doit prouver**, par parcours de gestionnaire. C'est le livre de
> règles de l'agent `tank` : il entre par une PROMESSE (jamais par le code), et ce fichier lui dit
> à quel étage la prouver, quand un doublon est voulu, et quand un test peut partir.
> Compagnon de [`testing-strategy.md`](testing-strategy.md) (le graphe CI, backend+engine),
> [`blocking-tests.md`](blocking-tests.md) (la liste canonique des tests qui gatent) et
> [`test-coverage-map.md`](test-coverage-map.md) (qui teste quoi, par axe, et les angles morts).

## 0. Règles fondateur

- **Behat est le CONTRAT.** Chaque promesse métier se lit dans un scénario Gherkin français, écrit
  ROUGE avant le code — correctif urgent compris. Un scénario est un enchaînement de bout en bout,
  calqué sur un geste réel de gestionnaire (je me connecte, j'importe, je déclenche, ça me donne
  ça) ; une décision de comportement s'écrit comme une étape d'un enchaînement existant quand il en
  existe un, comme un scénario neuf sinon.
- **Un test ne s'écrit que pour une décision de comportement.** Couleur, libellé et placement se
  prouvent par capture, sans test.
- **E2E = parcours navigateur + les contrôles que seul le navigateur peut faire** (contraste,
  reflow, en-têtes nginx, hit-testing, pixel-diff, flux SSE Mercure).
- **Réduire le nombre sans baisser la qualité** — règle de retrait au §3. Deux scénarios qui paient
  la même mise en place chère (une génération, un petit club, un décor de plusieurs objets créés puis supprimés) se fondent : le second devient une ligne « Quand / Alors » du premier. Sous le plafond
  de temps d'une suite (`test-time-ceiling.json`), l'ordre est : accélérer, fusionner, puis
  question au fondateur ; le plafond ne remonte que sur sa ligne datée dans le corps de la PR.
- **Une variante se range selon sa mise en place.** Elle partage la mise en place du scénario : elle devient une ligne « Quand / Alors » de ce scénario, et ne coûte rien de plus. Elle demande une autre mise en place : elle devient une ligne d'« Exemples », qui rejoue mise en place et nettoyage et que le cliquet de volume compte (`make test-volume`). Un pas ne boucle jamais sur des variantes qui rejouent une mise en place : ce serait une ligne d'« Exemples » cachée au cliquet. Exemple : « réservé » et « libre » partagent la mise en place, deux lignes « Quand / Alors » ; « période » demande un plan de période, donc une autre mise en place : une ligne d'« Exemples », comptée.
- **Une ligne d'« Exemples » coûte un scénario entier.** Son prix est le champ `seconds` de sa clé dans `test-volume-ceiling.json`, mesuré sur la VM de CI par `make behat-temps`. Un plan qui ajoute des scénarios ou des lignes d'exemples écrit ce prix dans son budget de temps.
- **Décor réaliste** : la préparation passe par l'API (le geste réel du gestionnaire) ; le SQL
  direct est réservé au nettoyage et au pointage.
- **Les parcours décrivent comment PENSE le gestionnaire**, pas ce que fait Amateo : un écart entre
  le parcours et le code est soit un test à réécrire, soit un **manque produit** (ligne de roadmap).
- **Lisibilité** : chaque test énonce en UNE phrase — docblock ou nom — la promesse qu'il protège.
  Un test dont on ne sait pas dire ce qu'il garde est **candidat au retrait**. Les tests ne sont pas
  simples : leur lisibilité compte autant que leur couverture.
- **Les doublons sont ACCEPTÉS — voire voulus — sur les points sensibles** (plusieurs angles sur la
  même vérité) ; HORS de ces points, un test qui existe sous plusieurs formes sans plus-value part.

## 1. Le sensible (où le doublon est voulu) et les tests sous Behat

Un test à un second niveau, ou un angle de plus, ne se justifie que sur le **sensible**, liste
fermée : **isolation entre clubs · tests d'abus (§5) · moteur · axes §7.1** (`CLAUDE.md`). Hors de
cette liste, un seul angle suffit, et un second est une dette à retirer.

Un test sous Behat ne s'écrit que si le plan le nomme, dans trois cas : une logique à nombreux cas ; la non-régression d'un axe §7.1 ; ce que seul l'écran porte : un geste, une donnée affichée, un état lié à une règle métier, et tout bug corrigé côté écran.

Un test nommé par le plan pour une logique à nombreux cas n'est pas un second angle : il prouve les
cas, le scénario prouve la promesse.

## 2. La charte des niveaux

Pour chaque étage : ce qu'il **doit** prouver, ce qu'il **ne doit jamais** porter, un **exemple du
dépôt**.

### Behat (`backend/features/`, Gherkin FR, API réelle)
- **Doit** : rejouer un ENCHAÎNEMENT métier de bout en bout sur un décor réaliste préparé par l'API
  (connexion → saisie → déclenchement → vérité). Une feature = une promesse métier.
- **Ne doit jamais** : porter à lui seul une logique à nombreux cas (→ test nommé par le plan), ni préparer son décor par SQL
  direct (sauf nettoyage/pointage), ni dépendre d'une API externe réelle (FFBB).
- ⚠ **Piège Gherkin** : une ligne de description libre sous `Scénario:` ne commence jamais par un mot-clé d'étape (`Quand`, `Et`, `Alors`, `Étant donné`, `Soit`, `Mais`, `Lorsque`, `Donc`) — le parseur la lit comme une étape : zéro scénario joué, suite rouge, que Behat attrape seul (`vendor/bin/behat --dry-run <feature>` la détecte sans stack).
- **Exemple** : `generation-du-planning-de-saison.feature` (le seul smoke plein format A→Z).

### E2E Playwright (`frontend/tests/e2e/`, vraie stack)
- **Doit** : rejouer un geste réel de bout en bout (données créées par le test via l'API, nettoyées
  en `finally`) OU mesurer ce que seul un navigateur voit (boundingBox/scroll, couleurs calculées,
  hit-testing, en-têtes nginx, pixel-diff, flux SSE).
- **Ne doit jamais** : porter une règle métier serveur (→ Behat/PHPUnit), la présence/le libellé
  d'un composant (→ Vitest), une parité miroir (→ test de parité).
- **Exemple** : `journey.spec.ts` (seule preuve navigateur du pipeline SSE Mercure) ;
  `a11y-contrast.spec.ts` (contraste calculé, invisible à jsdom).

### PHPUnit (`backend/tests/`)
- **Doit** : prouver une logique à nombreux cas que le plan nomme, ou une garde du sensible
  (invariant, calcul), au plus bas coût, témoin falsifiable ; un NR d'axe §7.1 y vit et GATE via
  `ci.yml` + `blocking-tests.md`.
- **Ne doit jamais** : rejouer tout un parcours (→ Behat), ni rester vert une garde désactivée (une
  garde doublée « en défense en profondeur » sur le même chemin d'écriture peut rendre le NR
  intestable — falsifier, pas lire).
- **Exemple** : `MatchConflictDetectorTest` (les vérités géométriques des conflits de matchs).

#### Patron — NR de migration de données (obligatoire JUSQU'À l'application en prod)
Un test qui rejoue le SQL d'une migration de données (`backend/tests/Integration/Migration*Test`,
purge/backfill/rename/DDL round-trip) est un NR **obligatoire tant que la migration n'a pas tourné
en prod** : il protège le run réel qui va modifier des données. Une fois la migration appliquée en
prod, elle ne rejouera jamais (une migration est jouée une seule fois) — le test ne garde alors plus
rien d'actionnable et part à la passe de réduction. La RÈGLE que la migration posait (l'invariant
d'état qu'elle établit, p. ex. « une équipe ne siège jamais deux fois à la même case ») doit, elle,
vivre dans un test de code VIVANT (garde API/service), jamais dépendre du test de migration pour sa
preuve.

### Vitest (`frontend/src/**`, deux projets : `logique` en node, `ecran` en jsdom + RTL)
- **Doit** : prouver ce que seul l'écran porte (§1) en mutant la PROD, pas le mock (redérivation
  interdite).
- **Ne doit jamais** : porter une classe, une couleur, un libellé ou un placement ; prétendre tester le contraste ou le reflow (jsdom n'a aucun moteur de
  layout → vert par construction, il n'atteste rien ; un garde STATIQUE le remplace avant le scan
  Playwright) ni valider une version périmée dans l'image tooling (la rebâtir AVANT).
- **Deux projets** (`frontend/vitest.config.ts`) : `logique` (node, sans `setup.ts`) joue les `.test.ts` ;
  `ecran` (jsdom + `setup.ts`) joue les `.test.tsx`. Un `.test.ts` qui importe directement l'un des
  modules testant la présence du navigateur — `api/client`, `clipboard`, `toastStore`,
  `sessionExpiredNotice`, `online`, `lastClickStore`, `brand-splash.math`, `clock` — ou en dépend
  transitivement, est un `.test.tsx`. ⚠ En node il passerait à VIDE (la branche « pas de navigateur »
  répond, le test reste vert sans rien prouver).
- **Exemple** : `EvictConfirmDialog.test.tsx` (le verdict d'un déplacement vers une case occupée).

### Pytest (`engine/tests/`, ruff + mypy strict)
- **Doit** : prouver une vérité du solveur — goldens, invariants, hypothesis, sémantique (une
  contrainte saisie est honorée, pas seulement COMPLETED).
- **Ne doit jamais** : dépasser la sémantique du moteur vers le métier backend (le moteur est
  réactif, il n'appelle jamais le backend).
- **Exemple** : les paires `racine` / `semantic/` qui se citent (angles VOULUS, pas des doublons).

### Contrats cross-stack (`backend/tests/**ContractSchemaTest`, groupe `contract`)
- **Doit** : garder le contrat Pydantic ⇄ payload et `CONTRACT_VERSION` (un seul contrat pour
  `/generate` · `/place-matches` · `/validate-assignments`), sync manuelle, pas de codegen.
- **Ne doit jamais** : être oublié quand l'axe backend↔engine est touché (NR d'axe).
- **Exemple** : les trois `*ContractSchemaTest`.

### Gardes doc / CI
- **Doit** : ancrer un précédent opposable (placement d'un doc, taille thématique, fraîcheur,
  présent sans historique, liste bloquante ⇄ `ci.yml`).
- **Ne doit jamais** : être affaibli (exemption élargie, motif réécrit) pour faire taire un rouge —
  on corrige la cause, l'exemption nouvelle exige sa raison structurelle.
- **Exemple** : `BlockingTestsListMatchesCiTest` (⇄ `ci.yml`, les deux sens),
  `DocPlacementTest`, `SpecsCarryNoHistoryTest`.

### Sélecteurs front (tout NOUVEAU test Vitest / E2E)
- Viser le **rôle + le nom accessible** (`getByRole('button', { name: … })`,
  `getByRole('heading', { name: … })`) plutôt que la phrase exacte (`getByText("…")`) quand c'est
  possible — robuste au changement de libellé, porteur de sens a11y.
- La vérification d'un TEXTE précis passe par les **clés de textes centralisées** (fondation PR7,
  cf. ci-dessous) : un test vérifie la CLÉ, jamais la phrase recopiée. Sur un écran hors de la
  liste, un libellé en dur recopié reste toléré là où le rôle ne discrimine pas — on n'en ajoute
  pas sans nécessité.

### Textes centralisés (fondation PR7)

- **Maison unique par feature** : `frontend/src/features/<feature>/texts.ts` (scission
  `texts/<écran>.ts` au-delà de ~300 lignes), `export const <FEATURE>_TEXTS = { … } as const
  satisfies Record<string, string | ((...args: never[]) => string)>` ; clés camelCase par
  INTENTION ; interpolation par fonctions typées (pluriels compris). Pas de lib i18n (une typo de
  clé = erreur `tsc`). JAMAIS dans une valeur : libellé de jour (→ `shared/lib/days.ts`),
  heure/durée (→ `time.ts`/`duration.ts`), marque (→ `shared/lib/product.ts`), identifiant interne.
- **Côté test** : un test d'un écran migré assert la CLÉ — `getByText(PLANNING_TEXTS.evictTitle)`,
  ou `getByRole(…, { name: PLANNING_TEXTS.… })` quand c'est plus juste — **jamais** la phrase
  recopiée. Une clé dont la valeur = le texte actuel laisse le test VERT (byte-identique) : c'est
  normal, la valeur bouge, le test non.
- **Garde** : `frontend/src/test/hardcodedTextGuard.test.ts` (patron `timeFormatGuard`), liste
  nominative `MIGRATED_FILES`. Dans un écran listé, un nœud texte JSX littéral ≥ 3 lettres ou un
  littéral FR dans `title=`/`aria-label=`/`placeholder=`/`message=`/`label=` rougit. Largeur
  documentée (reliquat helper-returned / interpolation mêlée → revue) ; exemptions ≤ 5 motivées.
  `texts.ts` est hors portée (il DÉTIENT les littéraux). **`MIGRATED_FILES` est gelée** : la liste ne
  grandit plus, et les écrans qui y figurent restent policés.
- **Les E2E gardent leurs littéraux** (`tests/e2e/` hors portée) : témoin indépendant des clés.
- **Suite progressive (reliquat de la vague 1, à ne pas perdre)** : deux clés de `COCKPIT_TEXTS` —
  `weeksCoveredCount` et `venueUnavailableTitle` — sont des **oracles de TEST simplifiés** (pluriel /
  format approchés) que la SOURCE ne consomme pas (NEO a gardé le gabarit inline réel) : à
  réconcilier quand le pluriel/format source sera figé, sans jamais toucher la valeur d'une clé que
  les tests référencent déjà. Le **reliquat NON policé** relevé par NEO (libellés retournés par un
  `switch` d'aide, texte mêlé à `{…}` sur une même ligne — hors de la largeur de la garde) peut
  rester en dur sur un écran migré sans rougir : il part au fil des PR, pas d'un coup.

## 3. Règle anti-doublon opérationnelle (les 4 étages)

1. **Grep la promesse dans les 4 étages** (Behat · E2E · unitaires backend/front/engine · contrats
   & gardes) **+ `blocking-tests.md` + `test-coverage-map.md`** — chaque preuve existante citée
   `fichier:ligne`.
2. **Déjà prouvée au MÊME niveau** → ne pas ajouter.
3. **À un AUTRE niveau** → seulement si le domaine est **sensible** (§1) OU si l'angle est **nommé
   dans le docblock AVEC citation croisée du test jumeau** — patron : les deux
   `test_coach_player_block_exemption.py`, qui se citent l'un l'autre.
4. **Niveau le plus bas d'abord** : la promesse descend au niveau le moins cher qui la prouve
   vraiment (décision du guide E2E ci-dessous : jsdom la voit ? → Vitest ; elle traverse le
   serveur ? → Behat/PHPUnit ; seul un navigateur la voit ? → E2E).
5. **Falsifier dans les DEUX sens** : un test neuf (ou une garde) n'est acquis qu'après l'avoir
   désactivé et constaté le ROUGE, puis le VERT une fois rétabli.
6. **Retrait.** Sur le sensible (§1) : filet cité, vert avant — un test plus bas, **nommé et cité**,
   prouve la même promesse ET est vert sur la base réelle avant le retrait. Ailleurs : seul sort un
   test de couleur, de libellé, de placement ou de doubles seuls ; dans le doute il reste. **Jamais
   `cat >` / `Write` sur un fichier de test existant** (il détruit une suite qui reste verte) — on
   ÉDITE.
7. **Les trois preuves d'une PR de réduction**, produites par `tank` en local et rejouées par
   l'orchestrateur avant `gh pr create` : (a) les titres disparus entre la base et la tête, le
   sensible rougissant — `python3 -I scripts/tests-retires.py --titres <avant> <après>` sur les
   listes des lanceurs (`vitest list`, `phpunit --list-tests`, `playwright test --list`, lignes
   « Scénario ») ; (b) un tableau « promesse retirée → ce qui la garde encore, ou rien » (« rien »
   seulement pour l'apparence, un libellé ou un placement), posé dans le corps de la PR ; (c) les
   lignes de produit qui perdent leur couverture, fichier par fichier —
   `scripts/tests-retires.py --couverture <avant> <après>` sur les rapports de `make -C backend
   coverage` et `make -C frontend coverage`, chacune rattachée à une ligne du tableau. La mesure
   avant et après (durée de la suite, couverture) figure au rapport.
8. **Le plancher de couverture est une alarme hebdomadaire** (`quality-weekly.yml`,
   [`testing-strategy.md`](testing-strategy.md) §1) : un retrait conforme qui le franchit se
   signale, il ne s'annule pas.

## 4. Décor de référence (petit club réaliste)

**« Travailler avec une équipe n'a aucun sens — aucun club n'a une équipe ; un petit club, c'est
10-12 équipes. »** Le décor de référence est un **petit club réaliste de 10-12 équipes / 3
gymnases**, préparé PAR L'API, qui tient le palier solveur 60 s. Pour la reprise, un décor plus
dense (~20 équipes / 6-7 gymnases) tient le palier 180 s (au lieu de 600 s). Un **décor partagé**
(équipes + gymnases + coachs + fichier FBI) se réutilise entre les parcours (naissance de club,
matchs, incident, reprise).

**Maison du décor** : le trait `SmallClubFixtureTrait` (`backend/tests/Behat/`) bâtit ce petit club
jetable PAR L'API (inscription → vérification → approbation, puis 11 équipes de rangs variés dont un
rang S, 3 gymnases avec leurs créneaux, des coachs dont un sur deux équipes), génère et VALIDE son
socle (palier 60 s, complexité équipes × gymnases ≤ 50, `engine/app/main.py::_adaptive_timeout`), et
le nettoie en `AfterScenario` par la purge canonique `app:clubs:purge-erased` (gardée par
`PurgeCompletenessTest`). Un context qui `use` ce trait appelle `teardownSmallClub()`. Son smoke :
`un-petit-club-se-genere-par-l-api.feature`. Réutilisé par la boucle de travail (P3) et, à venir
(PR4c), par la fermeture (P1) et la reprise (P2).

**Fichier FBI canonique** (via `support-xlsx.ts`) : **10 équipes**, import =
**6 équipes × 5 journées + 3 équipes × 10 journées + 1 équipe × 22 journées** (≈ 82 rencontres,
domicile/extérieur). C'est la matière de l'import réel qui alimente le parcours matchs et la
naissance de club (≥ 10 équipes importées, et non une seule).

## 5. Les parcours — promesses et niveau cible

### P1 — Incident de gymnase (fermeture annoncée)
La mairie prévient, je déclare la fermeture, je vois qui est touché, j'échange / mutualise / divise,
je génère, j'exporte en PDF. **Réussite** : les équipes majeures gardent leurs jours ; jusqu'au rang
B ≥ 80 % des séances ; aucune prioritaire ne perd.
- Déclarer → plan de fermeture en copie, séances « à replacer » : bloquants `PeriodCopyBirthTest`,
  `PeriodPlanBirthTest` ; Behat `plan-de-periode-en-overlay` ; le découpage début·milieu·fin d'une
  indisponibilité est replié au plus bas sur `SplitMotherRedateTest` / `WeekSegmentationMirrorParityTest`
  (feature `une-indisponibilite-se-decoupe` retirée, PR4a).
- 3→2 / mutualiser / diviser : overrides de période, gates `SharedBlock*`, capacité
  `VenueTrainingSlot`.
- Bilan par rang après adaptation : **LIVRÉ** (fermetures de gymnase, PR 2) — `Security/SocleDeviationParityTest`
  (comptes servis, « commune avec »), `SocleDeviationPanel.test.tsx` / `PlanningPage.test.tsx` (lecture
  depuis `/planning`, filtre « Seulement les séances qui ont changé »). Aperçu « qui est touché » dès la
  déclaration : **LIVRÉ** (fermetures de gymnase PR 1) — `Security/ClosureImpactSaysTheSameEverywhereTest`
  (l'aperçu et l'impact enregistré disent le même chiffre), retrait des épingles à l'enregistrement
  `Security/ClosureRemovesPinsAtomicallyTest`.
- **LIVRÉ (P4-342, 2026-10-19)** : feature `une-fermeture-adapte-le-planning.feature`, suite
  `fermeture-planning` (`backend/behat.dist.php`), context `VenueClosureSmallClubContext`
  (`SmallClubFixtureTrait`, décor 11 équipes / 3 gymnases, palier 60 s). Le gestionnaire ferme deux
  semaines PLEINES du gymnase le PLUS OCCUPÉ du socle par les DEUX gestes réels de l'application
  (entrée calendrier `closure` + contrainte FACILITY `venue_closed` datée, attachée à l'entrée) ; les
  deux équipes de Camille sont mutualisées AU PRÉALABLE (sans quoi fermer le plus chargé sur les 2
  gymnases restants ne serait pas faisable) ; le flux P1 réel transcrit le socle (copie HARD des
  séances, le couple gymnase/jour fermé sauté en « à replacer ») puis remplit. Assertions : la
  version aboutit (`COMPLETED`) ; zéro séance au gymnase fermé ; au moins une séance ailleurs
  (anti-vide — sinon « zéro au fermé » serait vrai d'un planning entièrement vide) ; aucune équipe de
  rang S (SM1, SF1) ne perd de séance (compte de séances socle vs adapté jamais inférieur) ; le bilan
  par rang servi (`socle-deviation`) dit la même chose : aucune équipe de rang S avec une séance perdue.
  **Substitution assumée** : le critère founder « les équipes majeures gardent leurs JOURS » a été
  mesuré INSTABLE sur ce scénario (~1 run sur 6 rouge — le jour exact d'une séance DÉPLACÉE du
  gymnase fermé n'est qu'un objectif souple du moteur, jamais une garantie dure) et remplacé par
  « aucune prioritaire ne perd de SÉANCE », le critère de réussite P1 réellement garanti par une
  version `COMPLETED`. Mesuré : 2 solves ~5 s chacun, scénario ~21 s, +~1 min sur le budget Behat CI.
- **Cible E2E** : `club-life.spec.ts` (incident consulté), `redate-closure.spec.ts` (incident
  re-daté + contraste).

### P2 — Semaine de reprise
Créer la semaine → **collecte des doléances (obligatoire)** → transfert en critères → gymnases
laissés par la mairie → ~20 équipes (SM1/SF1/U21M1 prennent leur semaine) → contraintes d'équipe de
saison écartées du solveur → génération. **Réussite** : doléances appliquées, tenant dans les
gymnases laissés.
- Briques : `voeux-des-coachs`, bloquants `CoachWishTransferTest`, `SeasonSlotKeepSemanticsGateTest`.
- **Cible Behat → PR4c** (≈20 équipes / 6-7 gymnases, palier 180 s) : « la semaine de reprise se prépare
  comme sur le terrain, puis se génère » (aucune séance des équipes en pause, aucune sur un gymnase
  retiré, aucune des U13M le mardi, contraintes d'équipe de saison non parties au solveur). Reporté en
  PR4c (décision fondateur) — demande un mode ~20 équipes du `SmallClubFixtureTrait` et le flux doléances
  → transfert. Le filet PHPUnit `PeriodConstraintSelector` est écrit AVANT de retirer le scénario
  « contrainte d'équipe ignorée en vacances ».
- **État (2026-10-19, P4-342)** : toujours DIFFÉRÉ — le blocage `maxConsecutiveDays` levé par P4-340
  n'a rechiffré que P1 (ci-dessus) ; P2 est raccroché au lot P2-63 (« Transférer au planning ») comme
  **preuve de recette** plutôt qu'un scénario Behat à part — son plan (7 PR, §8) est déjà stocké sur
  la branche NON mergée `feat/p4-297-video-promo` (commit `579a75d9`, en pause pour un autre motif) ;
  on ne le code pas ici, on cite seulement où il vit. Filet `PeriodConstraintSelectorTest` VÉRIFIÉ VERT
  (4 tests, dont `testHolidayDropsTeamCoachAndFacilityByDefaultButKeepsClub`). Le mode ~20 équipes du
  trait reste à bâtir ; le flux doléances → transfert est outillé par `CoachWishesContext` (patron
  réutilisable).

### P3 — Planning de saison
Smoke A→Z, puis nominal : équipes + passerelles, gymnases, coachs, règles de club, préférences,
créneaux S réservés, indispos → génération → corrections (**verrouiller puis relancer le solveur**).
- **Fait (PR4b)** : le smoke `generation-du-planning-de-saison` reste (seul plein format) ; l'enchaînement
  `la-boucle-de-travail-du-gestionnaire.feature` (« je contrains, je réserve, je verrouille, je régénère :
  tout tient », sur `SmallClubFixtureTrait`, 2 solves) replace `une-contrainte-saisie-est-honoree:9` +
  `un-verrou-est-souverain:9` (verrou de saison après régénération) + `un-verrou:31` (créneau libre réservé).
  `une-contrainte-saisie:15` (impossible → FAILED diagnostiqué) gardée ; `un-verrou:15` (déplacer vers une
  case fermée) repliée au plus bas sur `SlotMoveVerdictTest::testMoveToCaseWithNoOpenSlotIsRejectedWithoutCallingEngine`
  (jumeau MOVE de `SlotPlacementVerdictTest::testPlacementWithNoWindowIsRejectedBeforeEngine`) ; `un-verrou:21/:40`
  (jour imposé satisfait par verrou, règle contraire signalée) GARDÉS en saison. `une-personne-est-signalee-a-deux-endroits`
  et `l-import-des-equipes` gardés. Passerelles / repos / ≤ 3 séances à la suite = niveau engine, pas de Behat.
- **Fait (PR4c)** : les trois régénérations de PLAN DE PÉRIODE d'`un-verrou-est-souverain` (ex-`:47/:57/:69` — verrou
  de période qui survit à « Régénérer », deuxième régénération, « Charger » une version plus ancienne) sont RÉ-EXPRIMÉES
  sur `SmallClubFixtureTrait` (palier 60 s) dans `un-verrou-de-periode-survit-a-la-regeneration.feature` — mêmes promesses,
  mêmes assertions (les deux séances reviennent HARD aux mêmes cases), et l'aboutissement overlay prouvé par le décor.
  Réduction ultérieure : régénération et « régénérer encore » forment UN scénario, et « le verrou d'un autre jour survit
  à une fermeture » est retiré (couvert par le scénario de fermeture déclarée pendant un plan validé de
  `plan-de-periode-en-overlay.feature`). Le smoke « une période de fermeture obtient son plan, l'overlay aboutit » n'est
  plus un scénario à part : le scénario « une fermeture obtient son planning sur sa propre grille, occupations comprises ; la prolonger ne demande pas de le refaire »
  le porte. ⚠ **Manque produit découvert**
  par le décor réaliste : un club NEUF ne peut pas générer un plan de PÉRIODE — sa règle opt-in `maxConsecutiveDays` naît OFF
  sur le plan, et le moteur REFUSE `intensity:"OFF"` (422), là où le payload de SAISON l'omet (`ImplicitRuleResolver::
  resolveFromIndexed` sérialise une opt-in STOCKÉE à OFF au lieu de la sauter comme une opt-in ABSENTE). Le décor règle la
  règle à PREFERRED (geste réel) pour éprouver la promesse de verrou ; le correctif (la copie de plan devrait sauter une opt-in OFF)
  vit en roadmap.

### P4 — Matchs
Erreurs de recopie FBI signalées (4a) ; conflits de coach remontés et traités (4b) ; puzzle par
vagues (4c) : le déjà placé ne bouge pas, tout placé, aucun conflit, **anticiper les vagues à venir**
(manque produit, roadmap).
- **Fait (PR4b)** : les 6 vérités GÉOMÉTRIQUES pures de `les-conflits` (D1/lot M — match sur sa propre
  équipe, deux matchs enchaînés 2 h même gymnase, match déjà joué, échauffement du 2ᵉ domicile même/deux
  gymnases, recouvrement réel qui maintient le conflit) sont repliées sur `Unit/Service/MatchConflictDetectorTest`
  (famille `testTwoHomeMatches*` / `testTwoMatchesChainedTwoHoursApart` / `testMatchOnItsOwnTeamTrainingStaysSilent`
  / `testPastMatchesAreDroppedFromEveryFamily…`) ; le chemin RADAR→DÉTECTION de bout en bout reste prouvé par les
  scénarios SERVEUR gardés (heure murale via plan de période pointé, conflit de personne joueuse/coache, enveloppe
  de ligue). `les-conflits:130` (fenêtre de ligue corrigée) repliée sur `Integration/Service/ConflictRadarLeagueWindowTest`.
- **Reste (non fait, ROI faible)** : `placement-des-matchs` demeure la colonne — l'élagage de ce que
  `MatchPlacementSemanticsGateTest` prouve n'a pas été fait (le gate est à MOTEUR réel, il ne couvre pas le chemin
  API→payload que le Behat prouve) ; la fusion `ce-que-fbi-doit-refleter` + `une-erreur-fbi` non faite (réorganisation,
  réduction faible).

### P5 — Mutualisation
Déclarée à l'étape Équipes (5a) ou en cours de route (5b, « on répartit, on ne crée rien »).
Toujours : total de séances par équipe conservé, **un coach du groupe suffit**, déplacement d'un
bloc, régénération en fin de travaux.
- **Cible** : solide — `l-unite-de-placement-est-le-bloc` + les 5 gates bloquants `SharedBlock*`.
  E2E : `mutualize` (mutualiser en cours de route).

### P6 — Retouche
Le plus fréquent : gymnase mal choisi → déplacement manuel ; geste coûteux → avertissement
franchissable (manque produit, roadmap) ; méthode : **verrouiller puis relancer**.
- **Cible** : gestes gardés par les bloquants `SlotMoveVerdictTest`, `SlotPlacementVerdictTest`,
  `SlotMoveGridParityTest`, `SlotRemovalTest` ; l'enchaînement « je déplace, je verrouille, je
  relance, ça tient » est couvert par la cible P3 fondue. Pas d'E2E dédié.

### P7 — Sécurité du tenant
Deux clubs de la même ville, même gymnase, mêmes adversaires : le partagé exprès (suggestions de
gymnase d'adversaire — un compte, jamais un « qui ») le reste, tout le reste est étanche.
- **Cible** : prouvé en PHPUnit bloquant (`TenantIsolationTest`, `RlsIsolationTest`,
  `MatchTenantIsolationTest`, `OpponentVenueSuggestionShareTest`). Pas d'E2E.
- **Écarté (décision fondateur 2026-10-14)** : PAS de nouvel enchaînement Behat « deux clubs ». L'invariant
  du partagé (suggestion de gymnase d'adversaire — « un compte, jamais un qui ») est DÉJÀ prouvé bloquant
  par `OpponentVenueSuggestionShareTest` (falsifié dans les deux sens), et un scénario Behat le dupliquerait
  sans plus-value (le gate couvre la vérité que le Behat illustrerait). `un-club-ne-voit-jamais-un-autre-club`
  reste en l'état.

### P8 — Inscription
Seul (compte → e-mail → code FFBB → approbation du contact officiel → gestionnaire) ou invité par un
membre. **Cible** : garder `inscription-et-premier-planning` (les deux portes) + UN scénario
d'invitation ; replier le reste sur `ClubInvitationTest`, `RegisterClubLookupTest`,
`LoginFailureCopyTest`.

### Parcours « oubliés » — GARDÉS
- **Démo prospect** : la fenêtre de connexion et la capture du code FFBB sont repliées au plus bas
  sur `DemoWindowTest` / `DemoClubCaptureTest` (feature `la-demo-ne-s-ouvre-que-pendant-sa-fenetre`
  retirée, PR4a) ; l'enchaînement démo → conservation → reprise reste porté par
  `le-club-demo-d-un-prospect-se-conserve` (à étoffer en PR4b si besoin).
- **Transition de saison** : E2E `season-transition.spec.ts`, fusionné en 1 parcours.
- **Démarrage en cours de saison** : `un-championnat-commence-valide-seul-ses-matchs-a-domicile`, en
  l'état.

### Chemins d'abus — toujours gardés, nommés
Démo hors fenêtre (`DemoWindowTest`) · capture du code FFBB d'une démo (`DemoClubCaptureTest`) ·
export anonyme refusé (`ExportAuthenticationTest`) · lien d'invitation révoqué/expiré
(`ClubInvitationTest`) · purge à 30 j d'un compte sans club (`OrphanAccountLifecycleTest`). Un abus
ne part jamais sans remplaçant cité.

## 6. Guide E2E (décision et stabilité)

- **Décider le niveau** : jsdom peut-il le voir ? non → E2E. La promesse traverse le serveur ? →
  Behat/PHPUnit. Sinon → Vitest. Exemples : `veil-double-click` (hit-test, E2E seul) ; contraste
  (`textOpacityGuard.test.ts` statique AVANT, `a11y-contrast` mesure APRÈS).
- **Stabilité** : `test` importé de `./fixtures` ; `settleVeil` avant toute action pointeur
  post-navigation (axe saute un sous-arbre `inert` ; un `toBeVisible` ne voit pas l'`inert`) ;
  **témoin positif** qui ÉCHOUE en nommant le vide quand un scénario peut devenir vide ; données
  uniques par run + DELETE API en `finally` ; `storageState` superadmin unique par run (jamais de
  login par spec → quota `admin_auth`) ; jamais `networkidle` (SSE) ni `waitForTimeout` à sec ;
  re-baseline visuelle par `visual-baselines.yml`.
- **Locators scopés** : un nom générique (`.first()`, `link /^Importer/`) prend le premier élément de la PAGE, pas de la zone visée → scoper au conteneur (`<nav>` nommé, `aria-controls`) ; les options d'une liste déroulante vivent dans un portail : `page.getByRole("listbox").getByRole("option")`. Un compteur lu avant la fin de sa requête rend 0 en silence : attendre sa forme finale. Changer les DÉFAUTS d'un écran casse les scénarios qui créent des données « neutres » : chercher aussi les contrôles supprimés. Le témoin positif se choisit écran par écran, prouvé `fichier:ligne`.
- **Pièges d'image** : l'image tooling COPIE le code (la rebâtir avant Vitest) ; le service
  `frontend` :8081 sert un `dist` CUIT (rebuild + recreate avant un e2e qui doit voir la modif).

### Les 10 parcours navigateur cibles
1. Naissance d'un club — 10 équipes importées par fichier FBI (journey ; **absorbe** l'ex-import des
équipes, `teams-import` retiré) · 2. Autres portes de l'entrée (auth fusionné) · 3. *(fondu dans 1 —
l'import des équipes FBI est le premier geste de journey)* · 4. Incident consulté (club-life) ·
5. Incident re-daté · 6. Mutualiser en cours de route (`mutualize`) · 7-8-9. Matchs : placer/traiter,
consulter/filtrer (+ FBI à faire), file d'import — réunis dans `matches.spec.ts` · 10. Transition de
saison. P2 / P6 / P7 n'ont pas d'E2E (aucun geste que seul le navigateur prouve).

## 7. La boucle de travail sous contrat Behat : des créneaux courts

La stack d'épreuve est unique. Elle se prend pour une preuve et se rend aussitôt ; entre deux
créneaux, l'agent travaille sur le socle de test privé de son worktree, si bien que plusieurs
chantiers à comportement serveur avancent en parallèle.

| Créneau | Qui | Pour quoi | Il la rend |
|---|---|---|---|
| Rouge | `tank` | Jouer sa suite seule, la voir rouge pour la bonne raison, noter sa durée | Dès le rouge constaté |
| Vert | `neo` | Rejouer cette suite jusqu'au vert | Au vert, ou après trois essais ou trente minutes |
| Falsification | `tank` | Couper la garde et voir le rouge, la rétablir et voir le vert, puis jouer les suites de la zone touchée | À la fin |

- **Prendre** : `make epreuve-status`, puis `make epreuve-up WT=<worktree>`. Une seule suite :
  `make -C backend behat SUITE=<nom>` (sans `SUITE`, il joue tout) ; la base `amateo_behat` est
  recréée à chaque run et `vendor/bin/behat` lancé à la main est refusé par la garde de Behat.
- **Rendre** : aucun run Behat en cours (on attend sa fin : un run tué laisse des générations
  fantômes, un verrou et un `backend/.env.local` marqué — gestes dans `backend/docs/commands.md` §Behat a sa base) ; `make epreuve-down` ; son travail commité dans son worktree ; une ligne au rapport —
  suite jouée, verdict, durée. L'occupant suivant repart d'une base PostgreSQL vide et reseedée
  (`epreuve-up` la refait à chaque montée).
- **Redis garde ses volumes à la descente** : file Messenger et verrous de génération et de
  placement par club. Un message ou un verrou survivant ferait prendre au créneau suivant un 409
  étranger à son code. Avant de rendre après un run tué, un créneau coupé à trente minutes ou une
  génération encore en file, l'occupant réconcilie les générations bloquées, vide la file et retire
  les clés de verrou une par une — jamais `FLUSHALL` — et le note dans sa ligne de rapport.
- **Une montée coûte** l'infra, l'installation, les clés JWT, la base vidée et migrée, trois seeds,
  la stack complète et le contrôle d'isolation ; un chantier en paie au moins trois au lieu d'une,
  c'est le prix du parallèle. Le premier créneau mesure la durée d'une montée et l'écrit ici.
- **Occupée** : `make epreuve-up` refuse et nomme l'occupant. L'agent continue sur son socle privé,
  relit `make epreuve-status` par une attente bornée à trente minutes, puis rend la main à
  l'orchestrateur, qui tient la file. Jamais `epreuve-down` ni `epreuve-destroy` sur la stack d'un
  autre, jamais Behat sur la stack du fondateur, jamais une seconde stack.
- **`neo` entre deux créneaux** code contre le texte du scénario rouge ; sur son socle privé,
  `make -C backend phpstan`, `cs`, `rector`, puis `make -C backend tests-complete` pour l'existant
  (`make -C frontend test` côté front) ; le test à nombreux cas, si le plan en nomme un, est déjà
  écrit par `tank` et tourne sur ce socle. Il redémarre le moteur de la stack d'épreuve s'il l'a
  touché, au début de son créneau.
- **Correctif urgent** : l'orchestrateur déclare l'urgence ; le chantier qui tient la stack finit
  son run en cours et fait `make epreuve-down` ; le correctif enchaîne ses créneaux sans la rendre
  (rouge de `tank`, vert de `neo`, falsification) ; le chantier interrompu la reprend par une
  nouvelle montée. Le contrat n'a pas d'exception : pas de correctif sans scénario rouge.
- **Correctif passé par la branche `release`** : le worktree part de `origin/release`, la stack
  d'épreuve monte ce code, le scénario se prouve de la même façon, en priorité. Aucun run `ci.yml`
  n'existe pour cette PR : `make -C backend tests-complete` et les suites Behat de la zone touchée,
  en local, sont les seules preuves avant le GO. Le report sur `main` est une PR ordinaire : scénario
  et correctif y jouent le gate complet.
- **Ce qui n'y passe pas** : ce que seul l'écran porte se prouve par `make -C frontend test`,
  permis en worktree nu.
