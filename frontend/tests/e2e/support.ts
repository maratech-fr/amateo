import AxeBuilder from "@axe-core/playwright";
import { expect, type Locator, type Page } from "@playwright/test";

import { THEME_STORAGE_KEY } from "../../src/shared/stores/themeStore";

/** Unique ARA per run — the dev DB is not rolled back between e2e runs. */
export function uniqueAra(prefix: string): string {
  const rand = Math.floor(Math.random() * 1_000_000).toString(36);
  return (prefix + Date.now().toString(36) + rand).toUpperCase().replace(/[^A-Z0-9]/g, "").slice(0, 20);
}

const MAILPIT_URL = process.env.MAILPIT_WEB_URL ?? "http://127.0.0.1:8025";

interface RegisterOpts {
  email: string;
  ara: string;
  firstName?: string;
  lastName?: string;
  password?: string;
  /** Provide for a NEW club; omit when joining an existing ARA. */
  clubName?: string;
}

/** Fill and submit the register form, then assert the "check your email" state. */
export async function submitRegister(page: Page, opts: RegisterOpts): Promise<void> {
  // ⚑ Boîte VIDÉE avant d'inscrire. `fetchVerificationToken` cherche `to:{email}` et prend le
  // PREMIER résultat : sur une Mailpit qui s'accumule (des dizaines de runs locaux, la base dev
  // n'étant jamais réinitialisée), la recherche finit par ne plus rendre le bon message et le
  // parcours échoue dans la lecture du mail — un échec qui ressemble à un bug produit et n'en
  // est pas. Constaté le 2026-08-21 en local. Best-effort : en CI la boîte est neuve, c'est un
  // no-op ; si Mailpit ne répond pas, on continue — ce n'est pas le sujet du test.
  await page.request.delete(`${MAILPIT_URL}/api/v1/messages`).catch(() => undefined);
  await page.goto("/register");
  // Étape 1 = choix du sport (basket) → étape 2 = les champs (retour fondateur 2026-07-18).
  await page.getByRole("button", { name: /continuer/i }).click();
  const password = opts.password ?? "Password123!";
  await page.getByLabel("Prénom").fill(opts.firstName ?? "Jean");
  await page.getByLabel("Nom", { exact: true }).fill(opts.lastName ?? "Dupont");
  await page.getByLabel("Email", { exact: true }).fill(opts.email);
  await page.getByLabel("Mot de passe", { exact: true }).fill(password);
  // Champ de confirmation obligatoire (le bouton reste désarmé sans lui).
  await page.getByLabel("Confirmer le mot de passe").fill(password);
  // Le champ du code club (ex-« Code ARA du club », renommé « Code club FFBB » par le lot UX
  // d'octobre 2026 — placeholder « Ex. ARA0069013 »). La valeur, elle, reste un code ARA/FFBB.
  await page.getByLabel(/code club ffbb/i).fill(opts.ara);
  if (undefined !== opts.clubName) {
    await page.getByLabel(/nom du club/i).fill(opts.clubName);
  }
  // RGPD : consentement CGU/confidentialité obligatoire (le bouton reste
  // désarmé sans la case).
  await page.getByRole("checkbox", { name: /j'accepte/i }).check();
  await page.getByRole("button", { name: /créer le compte/i }).click();
  await expect(page.getByText(/email de confirmation/i)).toBeVisible({ timeout: 15_000 });
}

/**
 * Registration no longer authenticates (A3): the JWT is issued only via the emailed
 * verification link. Pull that email out of Mailpit, extract the raw token, and visit
 * /verify-email/:token on the e2e origin (the email's absolute FRONTEND_BASE_URL may
 * differ from the e2e base URL, so only the token is reused).
 */
async function fetchVerificationToken(page: Page, email: string): Promise<string> {
  let token = "";
  await expect
    .poll(
      async () => {
        const search = await page.request.get(`${MAILPIT_URL}/api/v1/search`, { params: { query: `to:${email}` } });
        if (!search.ok()) return "";
        const first = (await search.json()).messages?.[0];
        if (undefined === first) return "";
        const detail = await page.request.get(`${MAILPIT_URL}/api/v1/message/${first.ID}`);
        const body: string = (await detail.json()).Text ?? "";
        token = body.match(/verify-email\/([a-f0-9]{64})/)?.[1] ?? "";
        return token;
      },
      { timeout: 15_000 },
    )
    .not.toBe("");
  return token;
}

/** Register a fresh account and follow its verification link — lands in the app. */
export async function registerAndVerify(page: Page, opts: RegisterOpts): Promise<void> {
  await submitRegister(page, opts);
  const token = await fetchVerificationToken(page, opts.email);
  await page.goto(`/verify-email/${token}`);

  // P3-4 : la vérification ne matérialise plus le club — la demande attend
  // l'approbation du club (mail FFBB) ou du superadmin. Les specs testent
  // l'APRÈS-création : on approuve via le relais dev (le vrai service
  // d'approbation, 404 en prod), puis on recharge pour entrer dans l'app.
  // SEC-16 : le JWT n'est plus lisible depuis le JS (cookie httpOnly). On attend
  // le DRAPEAU de session, et l'appel API part sans en-tête : `page.request`
  // partage le bocal à cookies du contexte, donc il est authentifié tout seul —
  // exactement comme le navigateur du gestionnaire.
  await page.waitForFunction(() => {
    const raw = window.localStorage.getItem("cs-auth");
    return null !== raw && true === (JSON.parse(raw) as { state?: { isAuthenticated?: boolean } })?.state?.isAuthenticated;
  });
  const approved = await page.request.post("/api/dev/approve-club-request");
  // 404 = pas de demande en attente (ex. adhésion à un club existant) — flux inchangé.
  if (approved.ok()) {
    await page.goto("/");
  }
}

/** Les identifiants d'une structure posée par `seedStructure`, par nom. */
export interface SeededStructure {
  teamIds: Record<string, string>;
  venueIds: Record<string, string>;
  coachId: string;
}

/**
 * Lot 11 — la structure d'abord : un club neuf n'entre dans le Wizard de saison qu'avec au moins une équipe, un gymnase et
 * un coach (sinon `/wizard` renvoie à « Structure du club »). Pour une spec dont le SUJET est ailleurs (un écran du Wizard,
 * un en-tête, un contraste), ce décor minimal se pose par l'API, avec les cookies de `page` ; le geste de saisie de la
 * structure est prouvé par `journey.spec.ts` et `structure-du-club.spec.ts`. Équipes en catégorie « Senior », une séance
 * par semaine ; aucun créneau (chaque spec pose les siens).
 */
export async function seedStructure(page: Page, opts: { teams: string[]; venues: string[] }): Promise<SeededStructure> {
  const categories = (await (await page.request.get("/api/sport_categories?itemsPerPage=100")).json()) as { name: string; id: string }[] | { member?: { name: string; id: string }[] };
  const senior = (Array.isArray(categories) ? categories : (categories.member ?? [])).find((c) => "Senior" === c.name);
  expect(senior, "le catalogue sert la catégorie « Senior »").toBeTruthy();
  const post = async (path: string, data: Record<string, unknown>): Promise<string> => {
    const res = await page.request.post(path, { headers: { "Content-Type": "application/json" }, data });
    expect(res.ok(), `décor : POST ${path} (HTTP ${res.status()})`).toBeTruthy();
    return ((await res.json()) as { id: string }).id;
  };
  const teamIds: Record<string, string> = {};
  for (const name of opts.teams) {
    teamIds[name] = await post("/api/teams", { name, sportCategoryId: senior?.id, priorityTierId: 5, sessionsPerWeek: 1 });
  }
  const venueIds: Record<string, string> = {};
  for (const name of opts.venues) {
    venueIds[name] = await post("/api/venues", { name, color: "#3498DB", canSplit: false, source: "manual" });
  }
  const coachId = await post("/api/coaches", { firstName: "Coa", lastName: "Ch", isEmployee: false, isActive: true });
  return { teamIds, venueIds, coachId };
}

/**
 * WCAG 2.2 AA colour-contrast gate (1.4.3) — real browser only. jsdom (vitest) has
 * no layout engine and cannot compute contrast; this runs axe-core inside Playwright
 * Chromium against the live app. Scoped to the `color-contrast` rule so a regression
 * is a precise, actionable failure (structural WCAG is the jsx-a11y + vitest-axe job).
 * `label` names the screen (+ theme) in the failure output.
 */
export async function expectNoContrastViolations(page: Page, label: string, include?: string): Promise<void> {
  const builder = new AxeBuilder({ page }).withRules(["color-contrast"]);
  // `include` scopes the scan to one subtree — e.g. a modal's own dialog, so what sits BEHIND
  // it (a grid with its own, pre-existing contrast debt) is not attributed to this screen.
  const results = await (include === undefined ? builder : builder.include(include)).analyze();
  const offenders = results.violations.flatMap((v) =>
    v.nodes.map((n) => `  ${n.target.join(" ")} — ${(n.failureSummary ?? "").split("\n").join(" ")}\n    HTML: ${n.html}`),
  );
  expect(offenders, `${label}: colour-contrast (WCAG 1.4.3) violations:\n${offenders.join("\n")}`).toEqual([]);
}

/**
 * Scan axe COMPLET (structurel + contraste) contre l'app réelle. Là où `expectNoContrastViolations`
 * ne garde QUE la couleur, celui-ci garde tout le référentiel `wcag2a`/`wcag2aa`/`wcag21aa` : c'est
 * lui qui attrape A11Y-23 (`aria-valid-attr-value` — un `aria-controls` vers un id absent) et A11Y-24
 * (`scrollable-region-focusable` — une région défilante non atteignable au clavier), défauts que
 * jsdom (vitest) ne voit pas. `include` scope le scan à un sous-arbre. `label` nomme l'écran (+ thème)
 * dans la sortie ; chaque violation est préfixée de son id de règle pour un diagnostic direct.
 */
export async function expectNoA11yViolations(
  page: Page,
  label: string,
  tags: string[] = ["wcag2a", "wcag2aa", "wcag21aa"],
  include?: string,
): Promise<void> {
  const builder = new AxeBuilder({ page }).withTags(tags);
  const results = await (include === undefined ? builder : builder.include(include)).analyze();
  const offenders = results.violations.flatMap((v) =>
    v.nodes.map((n) => `  [${v.id}] ${n.target.join(" ")} — ${(n.failureSummary ?? "").split("\n").join(" ")}\n    HTML: ${n.html}`),
  );
  expect(offenders, `${label}: axe (${tags.join(", ")}) violations:\n${offenders.join("\n")}`).toEqual([]);
}

/**
 * Seeded dev club (BasketballInit) — full data, but INCOMPLETE onboarding. Le login et l'onboarding
 * jusqu'à « planning principal validé » vivent ICI (maison unique) : `matches.spec` en porte
 * historiquement une copie (candidat de convergence — à faire pointer sur ces exports).
 */
export const SEEDED_CLUB = { email: "dev-bccl@amateo.local", password: "charge-load-test-pwd" } as const;

export async function loginSeededClub(page: Page): Promise<void> {
  await page.goto("/login");
  await page.getByLabel("Email").fill(SEEDED_CLUB.email);
  await page.getByLabel("Mot de passe", { exact: true }).fill(SEEDED_CLUB.password);
  await page.getByRole("button", { name: "Se connecter" }).click();
  await expect(page.getByRole("button", { name: "Saison de travail" })).toBeVisible({ timeout: 15_000 });
}

/**
 * Amène le club seedé à l'état 3 (planning principal validé) pour débloquer les matchs. Idempotent
 * (la base de dev n'est pas réinitialisée) : si la nav Matchs est déjà un lien actif, le socle est
 * validé → rien à faire. Sinon on conduit l'étape génération du wizard puis on valide le plan.
 */
export async function ensureValidated(page: Page): Promise<void> {
  await page.goto("/");
  const validated = await page
    .getByRole("link", { name: "Matchs" })
    .waitFor({ state: "visible", timeout: 5_000 })
    .then(() => true)
    .catch(() => false);
  if (validated) {
    return;
  }

  await page.goto("/wizard");
  // Jamais `networkidle` (le hub Mercure garde un flux ouvert → l'attente ne retombe pas) : on
  // draine le voile de navigation du wizard, signal déterministe que l'écran est posé.
  await settleVeil(page);

  const railGenerate = page.locator("nav").getByRole("button", { name: /Génération/ });
  if (await railGenerate.isEnabled({ timeout: 3_000 }).catch(() => false)) {
    await railGenerate.click();
  }

  const cont = page.getByRole("button", { name: "Continuer vers la génération" });
  const launch = page.getByRole("button", { name: "Lancer la génération" });
  const onGenerationPath = await Promise.race([
    cont.waitFor({ state: "visible", timeout: 10_000 }).then(() => true),
    launch.waitFor({ state: "visible", timeout: 10_000 }).then(() => true),
  ]).catch(() => false);

  if (!onGenerationPath) {
    const landed = await page
      .locator("[aria-current]")
      .first()
      .textContent()
      .then((t) => t?.trim() ?? "inconnue")
      .catch(() => "inconnue");
    throw new Error(
      `ensureValidated: le wizard a atterri sur « ${landed} » au lieu du chemin de génération. ` +
        "La base de DEV a dérivé (une étape est redevenue incomplète). En CI (base fraîche) ce cas ne se produit pas.",
    );
  }

  if (await cont.isVisible().catch(() => false)) {
    if (!(await cont.isEnabled({ timeout: 5_000 }).catch(() => false))) {
      throw new Error("ensureValidated: « Continuer vers la génération » est DÉSACTIVÉ (gate du récap : contrainte invalide ou bloqueur non résolu).");
    }
    await cont.click();
  }
  const validate = page.getByRole("button", { name: "Valider" });
  const alreadyGenerated = await validate.isVisible({ timeout: 3_000 }).catch(() => false);
  if (!alreadyGenerated && (await launch.isEnabled({ timeout: 5_000 }).catch(() => false))) {
    await launch.click();
  }
  await expect(validate).toBeVisible({ timeout: 180_000 });
  await validate.click();
  const dialog = page.getByRole("dialog", { name: "Valider le planning" });
  await expect(dialog).toBeVisible();
  await dialog.getByRole("button", { name: "Valider", exact: true }).click();
  await expect(page.getByRole("link", { name: "Matchs" })).toBeVisible({ timeout: 15_000 });
}

/**
 * Persist the theme mode before the app boots (zustand-persist key `cs-theme`)
 * AND kill transitions/animations, so axe samples settled colours — a
 * `transition-colors` mid-flight briefly reads intermediate, sub-AA values.
 */
export async function forceTheme(page: Page, mode: "dark" | "light"): Promise<void> {
  await page.addInitScript(
    ({ key, m }) => {
      window.localStorage.setItem(key, JSON.stringify({ state: { mode: m, accent: null }, version: 1 }));
      const style = document.createElement("style");
      style.textContent = "*,*::before,*::after{transition:none!important;animation:none!important}";
      document.documentElement.appendChild(style);
    },
    { key: THEME_STORAGE_KEY, m: mode },
  );
}

/**
 * Attend que le VOILE BLOQUANT (lot C, `app/ActionVeil`) se soit LEVÉ avant d'interagir.
 *
 * ⚠ RÉSERVE, plus utilisé dans `journey.spec` : depuis le 2026-08-21, le contexte « page » ne
 * BLOQUE qu'à 250 ms (quand le voile est visible), donc une saisie rapide (< 250 ms après une
 * transition) rentre AVANT tout `inert` — le parcours n'a plus besoin d'attendre. Ce helper reste
 * pour un chargement LENT (> 250 ms) : là, le contenu passe `inert` et un `fill` tombé pendant est
 * perdu EN SILENCE — Playwright n'attend PAS l'inert pour un `fill` (contrairement à un `click`, qui
 * attend le hit-test de l'overlay). On respecte alors le voile, on ne le contourne pas : on attend
 * qu'il se lève, comme un humain qui attend que la page réponde. Idempotent : sans voile, ne coûte
 * que la petite fenêtre de détection.
 */
export async function settleVeil(page: Page): Promise<void> {
  // Laisse la transition armer le voile (montage + démarrage des premiers chargements de la
  // destination), puis attend sa levée. La temporisation borne la course « le voile n'est pas
  // encore apparu » — sans elle, un `toBeHidden` immédiat passerait AVANT que le voile ne s'arme.
  await page.waitForTimeout(120);
  await expect(page.getByTestId("action-veil")).toBeHidden({ timeout: 20_000 });
}

/**
 * Entre dans le module matchs et rejoint le Calendrier de façon DÉTERMINISTE — la maison unique
 * pour « je viens d'arriver sur /matchs et je veux agir sur le Calendrier ». Même doctrine que
 * `settleVeil` : attendre que l'écran soit vraiment posé avant d'agir.
 *
 * ⚠ Pourquoi ce helper existe (UXS-07, `MatchesLanding.tsx`) : l'index `/matchs` n'est plus
 * inconditionnellement le Calendrier. Il rend un `FullPageSpinner` tant que le compte de conflits
 * n'est pas connu, PUIS `<Navigate to="/matchs/conflits" replace/>` s'il y a des conflits ouverts,
 * sinon `<CalendarPage/>`. Cliquer « Calendrier » PENDANT que cette décision est en vol est un
 * no-op (on est déjà sur la route de ce lien) : le clic ne fait rien, le compte arrive, la
 * redirection pousse sur Conflits, et la suite du scénario cherche des éléments du Calendrier sur
 * la page Conflits jusqu'au timeout. Il faut d'abord ATTENDRE que la décision soit RENDUE.
 *
 * ⚠ LE VOILE (`app/ActionVeil`) — pourquoi ce helper draine `settleVeil` autour de son clic. Un
 * voile bloquant encore LEVÉ pose sur `document.documentElement` un overlay `z-[60]` qui CAPTE les
 * clics. Playwright le signale « <html … class="dark"> intercepts pointer events », retente, puis
 * l'élément visé se DÉTACHE quand le voile retombe (« element was detached from the DOM ») et le
 * clic tourne jusqu'au TIMEOUT. C'est le flaky mesuré après PR #966 (`matches.spec` « create a
 * fixture… » : rouge au 1ᵉʳ essai — 240 s —, vert au retry) : le helper rendait la main dès que le
 * groupe « Semaine affichée » était VISIBLE, mais un `toBeVisible` traverse l'`inert` du voile sans
 * broncher — l'écran était « visible » et pourtant pas POSÉ. Le scénario enchaînait alors son clic
 * sur le sélecteur « Équipe » (modale « Nouveau match »), intercepté, détaché, timeout.
 *
 * On draine donc le voile AUTOUR de la SEULE action pointeur du helper — le clic d'onglet — et non
 * ailleurs : les deux `toBeVisible` (étapes 1 et 3) se lisent sous `inert`, un voile ne les gêne
 * pas. AVANT le clic : le voile peut TRAÎNER de l'étape que l'appelant vient de jouer (génération +
 * validation dans `ensureValidated`, transition wizard/planning via `navTransitionStore`) — le clic
 * doit partir sur un écran posé, pas compter sur l'auto-retry de Playwright pour masquer
 * l'interception. APRÈS le clic : le voile peut être levé par ce que la navigation déclenche — on
 * ne rend la main qu'une fois retombé, sinon on rejoue le flaky sur le PROCHAIN clic de l'appelant.
 * `settleVeil` est idempotent (sans voile : ~120 ms de détection puis sortie immédiate).
 *
 * Contrat :
 *  1. Attendre que la décision d'atterrissage soit RENDUE, INDÉPENDAMMENT de son issue — surtout
 *     pas en pariant sur « il y aura des conflits » (un `waitForURL(/conflits/)` pendrait le jour
 *     où le club n'en a plus). Le signal juste : attendre que l'UN des deux contenus TERMINAUX
 *     soit visible — le Calendrier (groupe « Semaine affichée », `WeekCounters`) OU les Conflits
 *     (groupe « Regrouper par », `ConflictsPage`). Tant qu'un `FullPageSpinner` est seul à l'écran
 *     (celui de `MatchesLanding`, PUIS celui de la page résolue pendant qu'elle charge ses propres
 *     données), aucun `role="group"` n'existe : c'est exactement la condition de sortie voulue.
 *  2. Drainer le voile, PUIS rejoindre le Calendrier en cliquant l'onglet (scopé à la nav du
 *     module), PUIS drainer le voile À NOUVEAU. La décision d'atterrissage est derrière nous : le
 *     clic est une vraie navigation si on est sur Conflits, un no-op inoffensif si on est déjà sur
 *     le Calendrier — plus rien ne peut la défaire.
 *  3. Terminer par un TÉMOIN POSITIF : le groupe « Semaine affichée » est visible. Un helper qui
 *     rend la main sans avoir prouvé où il a posé le scénario est un faux vert en puissance.
 *
 * Timeouts généreux : la décision traverse DEUX spinners en cascade (MatchesLanding → page
 * résolue), et rejoindre le Calendrier depuis Conflits relance le spinner propre de `CalendarPage`.
 */
export async function landOnMatchesCalendar(page: Page): Promise<void> {
  // 1. La décision est rendue dès que l'un des deux contenus terminaux paraît. `.or()` sort au
  //    premier des deux visible ; sous le(s) spinner(s) aucun n'existe → on attend vraiment.
  const calendar = page.getByRole("group", { name: "Semaine affichée" });
  const conflicts = page.getByRole("group", { name: "Regrouper par" });
  await expect(calendar.or(conflicts).first()).toBeVisible({ timeout: 30_000 });

  // 2. Drainer un éventuel voile TRAÎNANT (étape de l'appelant) AVANT d'agir, rejoindre le
  //    Calendrier (scopé à la nav du module — Playwright fait défiler avant de cliquer, donc reste
  //    correct à 400 px où la nav déborde), puis drainer À NOUVEAU ce que la navigation a pu lever
  //    — on ne rend jamais la main sur un voile encore levé (cf. bloc de contrat ci-dessus).
  await settleVeil(page);
  await page.getByRole("navigation", { name: "Espaces matchs" }).getByRole("link", { name: "Calendrier" }).click();
  await settleVeil(page);

  // 3. Témoin positif : on est bien posé sur le Calendrier.
  await expect(calendar).toBeVisible({ timeout: 30_000 });
}

/**
 * **Enregistre les appels d'API qui ÉCHOUENT, pour qu'un parcours qui casse dise POURQUOI.**
 *
 * ⚑ Écrit après l'avoir payé deux fois dans la même journée (2026-08-21, PR #684 puis #687) :
 * `journey.spec.ts` a échoué sur `expect(page.locator('input[value="SM1"]')).toBeVisible()` —
 * « element(s) not found », trois tentatives, puis une relance complète verte. Ce message dit ce
 * qui MANQUE à l'écran ; il ne dit pas si la création d'équipe a été refusée par le serveur, si
 * elle a répondu 422, ou si c'est la liste qui ne s'est pas rafraîchie. Deux enquêtes pour rien.
 *
 * ⚠ **Ce n'est pas une assertion, et c'est délibéré.** On n'échoue PAS sur un appel en erreur :
 * certains parcours en provoquent exprès (fail-closed, 404 attendus, refus de rôle). On COLLECTE,
 * et l'appelant attache la liste au rapport quand le test tombe — le diagnostic arrive avec
 * l'échec, sans transformer un 4xx légitime en faux rouge.
 *
 * Retourne le tableau vivant : il se remplit au fil du test.
 */
export function watchFailedApiCalls(page: Page): string[] {
  const failures: string[] = [];
  page.on("response", (response) => {
    const url = new URL(response.url());
    if (!url.pathname.startsWith("/api/") || response.status() < 400) {
      return;
    }
    failures.push(`${response.request().method()} ${url.pathname}${url.search} → ${response.status()}`);
  });

  return failures;
}

/**
 * Nettoyage IDEMPOTENT des fermetures e2e par TITRE (défaut relevé par SWITCH : « Fermeture e2e à
 * re-dater » / « … à prolonger » restaient dans la base e2e). Un `finally` qui ne supprime que l'id
 * créé par CE run laisse les résidus d'un run tué avant l'affectation de l'id, et une mère devenue
 * « découpée » (élargissement) n'a plus de plan : on la rate en balayant les plans seuls.
 *
 * Ordre : les semaines-enfants, puis les racines, chacune supprimée AVEC le jeton de son annonce
 * (`deleteCalendarEntryConfirmed` — une période au planning validé se refuse 409 sans lui). Chaque
 * suppression est VÉRIFIÉE (2xx ou 404 déjà parti) : un échec silencieux est ce qui laissait les résidus.
 */
export async function sweepCalendarEntriesTitled(page: Page, title: string): Promise<void> {
  const today = new Date();
  const from = isoLocal(new Date(today.getFullYear() - 1, today.getMonth(), today.getDate()));
  const to = isoLocal(new Date(today.getFullYear() + 2, today.getMonth(), today.getDate()));
  type Entry = { id: string; title: string; parentEntryId: string | null };
  const entries: Entry[] = [];
  for (let pageNumber = 1; pageNumber <= 20; pageNumber += 1) {
    const res = await page.request.get(`/api/calendar_entries?from=${from}&to=${to}&page=${pageNumber}`);
    if (!res.ok()) {
      break;
    }
    const body = await res.json();
    const batch = (Array.isArray(body) ? body : (body.member ?? body["hydra:member"] ?? [])) as Entry[];
    entries.push(...batch);
    if (0 === batch.length) {
      break;
    }
  }
  const mine = entries.filter((e) => e.title.includes(title));
  if (0 === mine.length) {
    return;
  }
  const ordered = [...mine.filter((e) => null !== e.parentEntryId), ...mine.filter((e) => null === e.parentEntryId)];
  for (const entry of ordered) {
    const status = await deleteCalendarEntryConfirmed(page, entry.id);
    expect([204, 200, 404], `suppression de « ${entry.title} » (${status})`).toContain(status);
  }
}

/**
 * Supprime une période comme la fenêtre de suppression le fait (lot 6, PR 9 — « Rouvrir » n'existe plus) : lit
 * l'annonce (`GET /api/calendar_entries/{id}/deletion-impact`), puis supprime avec son jeton — une période au planning
 * validé se refuse 409 `impact_to_confirm` sans lui. Rend le code de la suppression (404 = déjà partie).
 */
export async function deleteCalendarEntryConfirmed(page: Page, entryId: string): Promise<number> {
  const impact = await page.request.get(`/api/calendar_entries/${entryId}/deletion-impact`);
  if (404 === impact.status()) {
    return 404;
  }
  const token = impact.ok() ? (((await impact.json()) as { confirmToken?: string }).confirmToken ?? "") : "";
  const query = "" === token ? "" : `?confirm=${encodeURIComponent(token)}`;
  const res = await page.request.delete(`/api/calendar_entries/${entryId}${query}`);

  return res.status();
}

// ── P4-353 — fenêtres de calendrier FUTURES, calculées depuis aujourd'hui ───────────────────────
// Les specs qui posent une fermeture/indisponibilité datée ne doivent JAMAIS figer un mois en dur
// (il devient « passé » dès que l'horloge réelle le dépasse, et la case-jour n'est plus cliquable).
// On calcule la fenêtre depuis aujourd'hui ET on l'écarte des vacances scolaires (certains gestes,
// comme le découpage début·milieu·fin d'une indisponibilité, perdent une semaine couverte par une
// vacance — cf. ClosureSegmentation). La source des vacances est la MÊME que le serveur : le feed de
// la zone du club (GET /api/school-holidays), jamais un calendrier recopié en dur dans le test.

const FR_MONTHS = ["janvier", "février", "mars", "avril", "mai", "juin", "juillet", "août", "septembre", "octobre", "novembre", "décembre"];

/** Y-m-d sur la date LOCALE (même base que `shared/lib/clock.ts::toISODate`, donc que le « aujourd'hui » de l'app). */
export function isoLocal(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;
}

/** Nom de mois CAPITALISÉ, « Novembre » (libellé d'une case-jour du calendrier cockpit). */
export function frMonthName(d: Date): string {
  const m = FR_MONTHS[d.getMonth()];
  return `${m.charAt(0).toUpperCase()}${m.slice(1)}`;
}

/** Libellé d'en-tête du calendrier cockpit, « Novembre 2026 ». */
export function frMonthLabel(d: Date): string {
  return `${frMonthName(d)} ${d.getFullYear()}`;
}

/** Les fenêtres de vacances scolaires de la zone du club, [startISO, endISO] (feed serveur). */
export async function schoolHolidayWindows(page: Page): Promise<[string, string][]> {
  const res = await page.request.get("/api/school-holidays");
  if (!res.ok()) {
    return [];
  }
  const body = (await res.json()) as { items?: { startDate: string; endDate: string }[] };
  return (body.items ?? []).map((h) => [h.startDate, h.endDate] as [string, string]);
}

/**
 * Le LUNDI de la 1ʳᵉ série de `weeks` semaines calendaires lun→dim CONSÉCUTIVES, FUTURES, dont
 * chaque semaine ouvrée (lun→ven) est HORS vacances scolaires et — si `sameMonth` — toutes dans le
 * MÊME mois (pour qu'une seule navigation « Mois » suffise). Buffer de 2 semaines : la fenêtre reste
 * future même lancée un vendredi. Lève si aucune fenêtre n'est trouvée dans la saison (bornée à ~1,5 an).
 */
export async function firstHolidayFreeMonday(page: Page, weeks: number, sameMonth = true): Promise<Date> {
  const holidays = await schoolHolidayWindows(page);
  const overlapsHoliday = (monISO: string, friISO: string): boolean => holidays.some(([hs, he]) => monISO <= he && friISO >= hs);
  const now = new Date();
  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());
  const toNextMonday = ((8 - today.getDay()) % 7) || 7; // 1 = lundi
  const base = new Date(today.getFullYear(), today.getMonth(), today.getDate() + toNextMonday + 7);
  for (let attempt = 0; attempt < 80; attempt += 1) {
    let ok = true;
    for (let w = 0; w < weeks; w += 1) {
      const mon = new Date(base.getFullYear(), base.getMonth(), base.getDate() + 7 * w);
      const fri = new Date(mon.getFullYear(), mon.getMonth(), mon.getDate() + 4);
      if (sameMonth && (mon.getMonth() !== base.getMonth() || fri.getMonth() !== base.getMonth())) {
        ok = false;
        break;
      }
      if (overlapsHoliday(isoLocal(mon), isoLocal(fri))) {
        ok = false;
        break;
      }
    }
    if (ok) {
      return base;
    }
    base.setDate(base.getDate() + 7);
  }
  throw new Error(`P4-353 : aucune fenêtre de ${weeks} semaine(s) future hors vacances trouvée dans la saison`);
}

// ── Ciblage du calendrier cockpit (case-jour, dialogue du jour) ───────────────────────────────────

/** Un texte libre (nom d'équipe, titre d'entrée) devient un motif littéral : « U11M1 (bis) » ne casse pas la RegExp. */
export function escapeRegExp(value: string): string {
  return value.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
}

/**
 * La case-jour CLIQUABLE du calendrier cockpit qui porte l'entrée `title`. Son nom accessible
 * (`MonthCalendar.tsx`) est « 3 Décembre[, aujourd'hui][, vacances — …], <titre> » : l'ancre `^\d`
 * écarte tout autre bouton qui contiendrait le titre (« Supprimer <titre> » du dialogue du jour, qui
 * reste dans l'arbre a11y derrière la modale) ; la lookbehind finale écarte une case PASSÉE
 * (« …, passé (non modifiable) », mot présent seulement dans l'aria-label, jamais dans le texte).
 * Une fermeture de plusieurs jours a une case par jour : l'appelant prend `.first()`.
 */
export function calendarDayCell(page: Page, title: string): Locator {
  return page.getByRole("button", { name: new RegExp(`^\\d{1,2} [^,]+, .*${escapeRegExp(title)}.*(?<!passé \\(non modifiable\\))$`) });
}

/** Le dialogue d'UN jour du cockpit (`DayDialog` → `Modal label="Jour <ISO>"`), jamais la confirmation qu'il ouvre par-dessus. */
export function dayDialog(page: Page): Locator {
  return page.getByRole("dialog", { name: /^Jour \d{4}-\d{2}-\d{2}$/ });
}
