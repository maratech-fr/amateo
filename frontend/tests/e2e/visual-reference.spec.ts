import { expect, type Page, test } from "./fixtures";

import { ensureValidated, forceTheme, landOnMatchesCalendar, loginSeededClub, settleVeil } from "./support";

/**
 * PR 8/8 de la série « uniformité des écrans » — CAPTURES DE RÉFÉRENCE (`toHaveScreenshot`).
 *
 * But : figer l'APPARENCE des écrans principaux retravaillés par la série (bandeaux, pastilles,
 * sélecteurs, hauteurs 36 px, deux-rangées…). La CI compare chaque écran à une image de référence
 * committée et ROUGIT sur tout changement d'apparence non voulu — le filet qui manquait aux sept
 * premières PR, où une régression visuelle passait tant qu'aucun test de contraste/structure ne la
 * touchait.
 *
 * ── DÉTERMINISME (sinon la référence pourrit) ────────────────────────────────────────────────────
 *  - **Thème clair FORCÉ** (`forceTheme` — pose `cs-theme` avant boot ET coupe transitions/animations).
 *  - **`animations: "disabled"`** sur chaque capture (Playwright fige en plus les animations CSS/Web).
 *  - **Horloge GELÉE aux DEUX bouts**, à l'instant canonique des features Behat (`2026-12-01T09:00`,
 *    même saison 2026-2027 que « aujourd'hui » réel → socle en vigueur, génération autorisée) :
 *    `page.clock.setFixedTime` (le `Date.now()` du navigateur : semaines affichées, dates relatives)
 *    ET `POST /api/dev/clock` (l'horloge SERVEUR en Redis, dev-only : résolution de saison, « à venir »).
 *    Le pin serveur est RELÂCHÉ en `finally` — `workers: 1`, un pin qui traîne fausserait les specs
 *    suivantes (a11y-contrast & co. supposent l'heure réelle).
 *  - **Widget `DevClock` MASQUÉ à la capture** (`mask`) + horloge serveur pinnée (valeur CONSTANTE
 *    « 01/12/2026 09:00 ») : c'est du chrome dev-only, dont le MONTAGE est racé (sa requête
 *    `["dev-clock"]` résout parfois avant/parfois après). On attend donc sa PRÉSENCE avant de capturer
 *    (header de composition stable) puis on l'exclut de la comparaison par `mask` — ses pixels ne pèsent
 *    jamais dans le diff, quelle que soit sa valeur.
 *  - **Viewport 1280×900** fixe (on capture le viewport, pas `fullPage` — hauteur stable).
 *  - **Écran POSÉ avant capture** (`settleScreen`) : voile levé (`settleVeil`) PUIS plus aucun spinner
 *    (`Loader2 .animate-spin`, `spinner.tsx`), PLUS un témoin de DONNÉE propre à l'écran (jamais la
 *    seule coquille : un titre d'étape / un onglet prouve le chrome, pas que les données sont arrivées —
 *    germe des faux verts « coach vide »/« spinner » de la 1ʳᵉ génération). On N'utilise PAS
 *    `networkidle` : le flux Mercure (SSE) garde une connexion ouverte, le réseau n'est jamais « idle ».
 *  - **`maxDiffPixelRatio: 0.01`** — motivé : environnement de génération et de comparaison IDENTIQUES
 *    (runner `ubuntu-latest` + `npx playwright install chromium` épinglé par le lock, dans les DEUX
 *    cas), donc le bruit attendu se limite à l'anti-crénelage sub-pixel. Un vrai changement de layout
 *    ou de couleur déplace bien plus de 1 % des pixels ; un seuil plus bas rougirait sur du bruit.
 *  - **INDÉPENDANCE À L'ORDRE** (la suite e2e partage le club seedé, muté par les specs amont) :
 *    /planning affiche le plan de saison VALIDÉ (en vigueur), qui est MUET côté « à régénérer »
 *    (P4-266, décision fondateur) : aucun bandeau de péremption, quelles que soient les mutations amont
 *    (le signal dérivé de l'empreinte ne vit que sur une version NON validée). Le bandeau « à revoir » du
 *    lot 12 parle, lui, sur le plan validé quand une écriture de structure amont l'a marqué : la spec
 *    l'éteint par le geste réel avant de capturer (`settleSeasonPlanReview`). Les placements, eux, ne bougent pas (moteur déterministe,
 *    plan jamais régénéré par les autres specs). Les 8 autres écrans montrent des données de SEED ou des
 *    états VIDES : ils restent stables grâce à la discipline « chaque spec nettoie ses données » ; leur
 *    témoin ÉCHOUE bruyamment si cette donnée dérive (ce n'est jamais un faux vert). Si un jour l'un
 *    d'eux rougit pour une mutation non nettoyée, re-baseliner (procédure ci-dessous) — pas l'ignorer.
 *
 * ── RE-BASELINE (UNE procédure, UNE commande) ────────────────────────────────────────────────────
 * Les PNG de référence DOIVENT être produits dans l'environnement EXACT de la CI (même image/OS/polices),
 * sinon diff de rendu de polices. On ne les génère donc JAMAIS en local : un workflow dédié le fait.
 *   1. `gh workflow run visual-baselines.yml --ref <branche> -f update=true` (déclenchement à la
 *      DEMANDE seul ; le workflow doit être sur `main`, puis `--ref` cible n'importe quelle branche).
 *   2. `gh run download <run-id> -n visual-baselines` → récupérer le dossier
 *      `frontend/tests/e2e/visual-reference.spec.ts-snapshots/`.
 *   3. Committer les PNG, re-pousser : le job `e2e` (ci.yml, required check « E2E (Playwright) »)
 *      compare alors les références à chaque PR. Il NE réécrit JAMAIS (pas de `--update-snapshots`).
 *
 * ── HORS PÉRIMÈTRE délibéré ───────────────────────────────────────────────────────────────────────
 * La page publique des vœux (`/doleances/:token`) : l'atteindre exige de forger un token de doléance
 * (coach + lien personnel), donnée qu'aucun seed CI ne garantit — écartée (« si atteignable sans base
 * réelle »). Le thème SOMBRE : une passe ultérieure si le besoin se confirme (coût × par capture).
 */
const PINNED_NOW = "2026-12-01T09:00:00Z";
const SHOT = { animations: "disabled" as const, maxDiffPixelRatio: 0.01 };

/** Le widget DevClock (dev-only) du header — ASCII (préfixe du titre « Horloge simulée (dev)… »). */
const devClock = (page: Page) => page.locator('[title^="Horloge simul"]');

/** Gèle l'horloge NAVIGATEUR (`Date.now()`) — à appeler AVANT toute navigation. */
async function freezeBrowser(page: Page): Promise<void> {
  await page.clock.setFixedTime(new Date(PINNED_NOW));
}

/**
 * Gèle aussi l'horloge SERVEUR (Redis, dev-only, sans expiry). ⚠ À appeler APRÈS le login : la route
 * `/api/dev/clock` exige le cookie JWT (un POST anonyme → 401, le pin ne prenait pas). Gèle la saison
 * et les gardes de date côté serveur — les écrans capturés sont de toute façon indépendants de la date
 * (récurrents / vides / gabarits), c'est une défense qui protège d'un futur élément daté qu'on raterait.
 */
async function freezeServer(page: Page): Promise<void> {
  await page.request.post("/api/dev/clock", { data: { at: PINNED_NOW } });
}

/**
 * Le planning de saison capturé ne porte AUCUN bandeau « à revoir » (lot 12, `ReviewBanner`) : ce bandeau, lui, parle
 * AUSSI sur un plan validé, dès qu'une écriture de structure l'a marqué (`StructureMark`) — et la marque SURVIT au
 * nettoyage d'une spec amont (supprimer l'équipe éphémère qu'on a créée marque encore). Son décalage de ~100 px
 * déplaçait toute la grille : 3 % de pixels, alors que la référence (générée spec seule, `visual-baselines.yml`) n'en
 * a pas. On éteint donc ce qui attend par le geste réel « Ne pas retravailler le planning » (`apply-pending-changes`,
 * sur le jeton annoncé par `pending-impact`), puis on PROUVE qu'il ne reste rien à revoir — jamais un faux vert.
 */
async function settleSeasonPlanReview(page: Page): Promise<void> {
  const me = (await (await page.request.get("/api/me")).json()) as { seasonPlan?: { id?: string } | null };
  const planId = me.seasonPlan?.id ?? "";
  expect(planId, "le club seedé a un planning de saison").not.toBe("");
  const reviewOf = async (): Promise<string | null> =>
    ((await (await page.request.get(`/api/schedule_plans/${planId}/pending-changes`)).json()) as { review?: string | null }).review ?? null;
  if (null !== (await reviewOf())) {
    const impact = (await (await page.request.get(`/api/schedule_plans/${planId}/pending-impact`)).json()) as { changesToken?: string };
    const applied = await page.request.post(`/api/schedule_plans/${planId}/apply-pending-changes`, { data: { confirmChanges: impact.changesToken ?? "" } });
    expect(applied.ok(), `« Ne pas retravailler le planning » doit réussir (HTTP ${applied.status()})`).toBe(true);
  }
  expect(await reviewOf(), "le planning de saison capturé n'a plus rien « à revoir » (aucun bandeau)").toBeNull();
}

/** Relâche le pin serveur (retour à l'heure réelle) — impératif, les specs suivantes la supposent. */
async function releaseServerClock(page: Page): Promise<void> {
  await page.request.post("/api/dev/clock", { data: { at: null } }).catch(() => undefined);
}

/**
 * Écran AUTHENTIFIÉ posé : voile levé + plus aucun spinner résiduel + DevClock monté (le header reste
 * déterministe). Le widget est masqué (`display:none`) sous 1700 px de large, donc absent des captures à
 * 1280 px ; le masque de capture reste, inoffensif. Le témoin de DONNÉE propre à l'écran est vérifié par
 * l'appelant.
 */
async function settleScreen(page: Page): Promise<void> {
  await settleVeil(page);
  await expect(page.locator(".animate-spin")).toHaveCount(0, { timeout: 30_000 });
  // DevClock monté : chaque `goto` recharge la page, le widget remonte après sa requête `dev/clock`.
  // On attend qu'il soit attaché au DOM (pas visible : masqué sous 1700 px) pour que le header ait
  // toujours la même composition.
  await expect(devClock(page)).toBeAttached({ timeout: 15_000 });
}

test("visual reference — écrans publics (clair)", async ({ page }) => {
  await forceTheme(page, "light");
  await freezeBrowser(page);
  await page.setViewportSize({ width: 1280, height: 900 });
  // Splash de connexion (absent au repos — on capture /login sans cliquer) masqué par sécurité.
  const shot = { ...SHOT, mask: [page.getByTestId("login-splash")] };

  // Login — écran d'entrée, capturé AU REPOS (pas de clic « Se connecter », donc pas de splash).
  await page.goto("/login");
  await expect(page.getByRole("button", { name: /se connecter/i })).toBeVisible();
  await expect(page).toHaveScreenshot("login.png", shot);

  // Register — l'écran des CHAMPS (étape 2, après le choix du sport) : dense en Input/Select partagés,
  // représentatif des hauteurs 36 px (PR 7/7).
  await page.goto("/register");
  await expect(page.getByRole("button", { name: /continuer/i })).toBeVisible();
  await page.getByRole("button", { name: /continuer/i }).click();
  await expect(page.getByRole("button", { name: /créer le compte/i })).toBeVisible();
  await expect(page).toHaveScreenshot("register-champs.png", shot);
});

test("visual reference — écrans authentifiés (clair)", async ({ page }) => {
  test.setTimeout(300_000); // le 1er run du club seedé peut conduire une génération CP-SAT réelle
  await forceTheme(page, "light");
  await freezeBrowser(page);
  await page.setViewportSize({ width: 1280, height: 900 });

  try {
    await loginSeededClub(page);
    await freezeServer(page); // APRÈS le login : la route exige le cookie JWT
    await ensureValidated(page); // débloque /planning et /matchs (socle validé)
    // Widget DevClock monté (settleScreen) mais masqué sous 1700 px : absent des captures à 1280 px ;
    // le masque reste, inoffensif.
    const authShot = { ...SHOT, mask: [devClock(page)] };

    // ── Planning (semaine) ───────────────────────────────────────────────────────────────────────
    // Témoin de donnée : une carte de séance RÉELLE (`WeekGrid` `data-slot-id`), posée par le plan.
    // P4-266 : AUCUN bandeau « à régénérer » ici — le plan de saison affiché est VALIDÉ (en vigueur),
    // donc muet (décision fondateur). Le bandeau « à revoir » du lot 12, lui, parle sur un plan validé
    // marqué par une spec amont : on l'éteint avant la capture (`settleSeasonPlanReview`).
    await settleSeasonPlanReview(page);
    await page.goto("/planning");
    await settleScreen(page);
    await expect(page.locator("[data-slot-id]").first()).toBeVisible({ timeout: 30_000 });
    await expect(page).toHaveScreenshot("planning-semaine.png", authShot);

    // ── Matchs · Calendrier ──────────────────────────────────────────────────────────────────────
    // Le club seedé n'a AUCUNE rencontre (le seed pose des habitudes, pas de `Fixture`) : le Calendrier
    // rend sa coquille + l'état vide — déterministe, et représentatif du shell (en-tête, onglets,
    // filtres) retravaillé par la série. Témoin de donnée : l'état vide TERMINAL (après résolution de
    // la requête fixtures), pas la seule barre d'outils.
    await page.goto("/matchs");
    await landOnMatchesCalendar(page);
    await expect(page.getByText("Aucun match importé")).toBeVisible({ timeout: 30_000 });
    await settleScreen(page);
    // Le bandeau du gardien décale tout l'écran : s'il paraît, une spec amont a laissé des rencontres
    // dans le club partagé. On le dit ici plutôt qu'en différence de pixels. Le retry ne le soignait
    // qu'en apparence : l'horloge figée ouvre une nouvelle visite, la référence tourne, l'essai 2 passe.
    await expect(page.getByRole("status").filter({ hasText: "Depuis votre dernière visite" })).toHaveCount(0);
    await expect(page).toHaveScreenshot("matchs-calendrier.png", authShot);

    // ── Matchs · Semaine type ────────────────────────────────────────────────────────────────────
    // Gabarit (non daté). Témoin de donnée : la région n'est rendue QUE si ≥1 habitude est chargée
    // (`columns.length > 0`) — le seed en pose 32.
    await page.goto("/matchs/semaine-type");
    await settleScreen(page);
    await expect(page.getByRole("region", { name: "Grille de la semaine type" })).toBeVisible({ timeout: 30_000 });
    await expect(page).toHaveScreenshot("matchs-semaine-type.png", authShot);

    // ── Matchs · Contraintes (section Club ouverte) ──────────────────────────────────────────────
    // `?section=club` ouvre l'accordéon Club. La section rend un `FullPageSpinner` tant que ses données
    // chargent ; témoin de donnée : le sélecteur « Type » de la ligne d'ajout, propre à la section Club
    // chargée (les autres sections, fermées, ne rendent pas leurs champs).
    await page.goto("/matchs/contraintes?section=club");
    await settleScreen(page);
    await expect(page.getByLabel("Type", { exact: true })).toBeVisible({ timeout: 30_000 });
    await expect(page).toHaveScreenshot("matchs-contraintes-club.png", authShot);

    // ── Club ─────────────────────────────────────────────────────────────────────────────────────
    // Témoins de donnée : le `<h1>` (PageHeader), l'indice texte « Chargement des offres… » DISPARU, et
    // plus aucun spinner (la section « Demandes d'adhésion » en porte un le temps de sa requête).
    await page.goto("/club");
    await expect(page.getByRole("heading", { level: 1 })).toBeVisible({ timeout: 30_000 });
    await expect(page.getByText("Chargement des offres…")).toBeHidden({ timeout: 30_000 });
    await settleScreen(page);
    await expect(page).toHaveScreenshot("club.png", authShot);

    // ── Wizard · étape Coachs ────────────────────────────────────────────────────────────────────
    // Deep-link `?step=coaches` (club déjà généré → navigation ouverte). Témoin de donnée : l'état vide
    // « Aucun coach pour le moment. » a DISPARU (le seed a des coachs → la liste a remplacé l'indice).
    await page.goto("/wizard?step=coaches");
    await settleScreen(page);
    await expect(page.getByRole("heading", { name: /Étape 3\/6/ })).toBeVisible({ timeout: 30_000 });
    await expect(page.getByText("Aucun coach pour le moment.")).toBeHidden({ timeout: 30_000 });
    await expect(page).toHaveScreenshot("wizard-coachs.png", authShot);

    // ── Wizard · étape Contraintes ───────────────────────────────────────────────────────────────
    // Deep-link `?step=constraints`. Socle en vigueur → l'étape affiche, au-dessus du constructeur, un
    // bandeau d'une ligne disant que le planning validé reste en vigueur (sans cadenas : l'étape reste
    // modifiable). La famille par défaut est « Horaires »
    // (`useState("TIME")`), peuplée par le seed (Groupe Adulte/Jeune/Senior…). Témoins : le titre d'étape
    // + l'en-tête de colonne « Cible » du tableau de contraintes (rendu dès qu'il y a ≥1 règle chargée ;
    // affiché « CIBLE » par `uppercase` CSS, mais le texte DOM est « Cible » — d'où le rôle columnheader).
    await page.goto("/wizard?step=constraints");
    await settleScreen(page);
    await expect(page.getByRole("heading", { name: /Étape 4\/6/ })).toBeVisible({ timeout: 30_000 });
    await expect(page.getByRole("columnheader", { name: "Cible" })).toBeVisible({ timeout: 30_000 });
    await expect(page).toHaveScreenshot("wizard-contraintes.png", authShot);
  } finally {
    await releaseServerClock(page);
  }
});
