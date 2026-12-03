import { TEAMS_TEXTS } from "../../src/features/wizard/texts/teams";
import { expect, test, type Page } from "./fixtures";
import { calendarDayCell, dayDialog, ensureValidated, escapeRegExp, firstHolidayFreeMonday, forceTheme, frMonthLabel, isoLocal, loginSeededClub, registerAndVerify, settleVeil, sweepCalendarEntriesTitled, uniqueAra } from "./support";

/**
 * **Promesse (lot 6, PR 1, ligne 1 du plan) : le Wizard d'une période règle ses équipes, ses gymnases et ses règles,
 * et la génération en tient compte.** Relevé de l'ACTUEL, posé avant que les PR suivantes du lot ne fondent les écrans
 * de période dans le Wizard unique : la PR 8a le rejoue, sélecteurs adaptés mécaniquement (ligne 28 du plan).
 *
 * Parcours : des vacances d'une semaine (hors vacances scolaires, calculée depuis aujourd'hui) et leur plan, posés par
 * l'API ; le gestionnaire entre par le cockpit (« Ajuster »), DÉCOCHE une équipe cochée d'office, DÉSACTIVE le gymnase
 * qui porte le plus de créneaux de la période, DÉCOCHE la règle de club obligatoire « pas le samedi » d'un groupe
 * (copiée du planning de saison en vigueur à la naissance), puis génère.
 *
 * Ce que la génération doit montrer (lu par l'API sur la version produite, qui doit aboutir) :
 *  - aucune séance pour l'équipe décochée, aucune dans le gymnase désactivé ;
 *  - une équipe du groupe s'entraîne le samedi : le décor lui pose une règle de la période « au moins une séance le
 *    samedi » et deux créneaux du samedi ; la règle décochée, si elle partait, rendrait la demande impossible (refus au
 *    Récap ou échec du moteur) ;
 *  - témoin anti-vide : la version porte des séances, d'autres équipes, dans d'autres gymnases.
 *
 * Décor : la naissance copie les règles de la version EN VIGUEUR du planning de saison (`PlanBirth`), pas son état
 * vivant — une règle ajoutée par le test au planning de saison ne serait pas copiée ; on prend donc une règle du club
 * seedé. L'équipe décochée n'a aucune réservation dans la période ; si une passerelle ou un groupe la concerne (en
 * sommeil), la fenêtre s'ouvre et le geste passe par « Décocher » (lot 6, PR 8d, annonce lue par l'API pour le savoir ;
 * la fenêtre avec un créneau réservé retiré : le second test). Le filtre de la demande au moteur :
 * `backend/tests/Integration/Plans/SidelinedTeamPinsTest.php`, à côté d'`Integration/ScheduleConstraintBuilderOverlayTest`. Tout est retiré en
 * `finally` : la règle de la période, puis l'entrée de calendrier (plan, grille et versions en cascade).
 */

const TITLE_PREFIX = "Vacances Wizard e2e";
const TITLE = `${TITLE_PREFIX} ${Date.now()}`;
/** Samedi, en jour ISO (lundi = 1), comme le portent créneaux et règles. */
const SATURDAY = 6;

type Row = Record<string, unknown>;

/** Toutes les lignes d'une collection, page après page (une collection paginée rend 30 lignes par page). */
async function collectAll(page: Page, path: string): Promise<Row[]> {
  const rows: Row[] = [];
  const separator = path.includes("?") ? "&" : "?";
  for (let pageNumber = 1; pageNumber <= 50; pageNumber += 1) {
    const res = await page.request.get(`${path}${separator}page=${pageNumber}`);
    expect(res.ok(), `lecture de ${path} (HTTP ${res.status()})`).toBeTruthy();
    const body = await res.json();
    if (Array.isArray(body)) {
      return body as Row[];
    }
    rows.push(...((body.member ?? body["hydra:member"] ?? []) as Row[]));
    const view = (body.view ?? body["hydra:view"]) as Row | undefined;
    if (undefined === view || undefined === (view.next ?? view["hydra:next"])) {
      return rows;
    }
  }
  throw new Error(`${path} : plus de 50 pages, lecture abandonnée`);
}

async function nameOf(page: Page, path: string): Promise<string> {
  const res = await page.request.get(path);
  expect(res.ok(), `lecture de ${path} (HTTP ${res.status()})`).toBeTruthy();
  return (await res.json()).name as string;
}

/** Amène le calendrier du cockpit sur un mois donné (il s'ouvre sur le mois courant). */
async function goToMonth(page: Page, label: string): Promise<void> {
  const monthHeading = page.getByRole("heading", {
    level: 2,
    name: /^(janvier|février|mars|avril|mai|juin|juillet|août|septembre|octobre|novembre|décembre) \d{4}$/i,
  });
  for (let i = 0; i < 18; i += 1) {
    await expect(monthHeading).toBeVisible({ timeout: 20_000 });
    const current = (await monthHeading.textContent())?.trim();
    if (label === current) {
      return;
    }
    await page.getByRole("button", { name: "Mois suivant" }).click();
    await expect.poll(async () => (await monthHeading.textContent().catch(() => current))?.trim(), { timeout: 20_000 }).not.toBe(current);
  }
  await expect(monthHeading).toHaveText(label, { timeout: 10_000 });
}

/** Attend la réponse réussie de l'écriture que le geste déclenche. */
function writeTo(page: Page, pathPrefix: string): Promise<unknown> {
  return page.waitForResponse(
    (r) => ["POST", "PUT", "PATCH"].includes(r.request().method()) && new URL(r.url()).pathname.startsWith(pathPrefix) && r.ok(),
    { timeout: 20_000 },
  );
}

test("lot 6 — le Wizard d'une période règle équipes, gymnases et règles, et la génération en tient compte", async ({ page }) => {
  test.setTimeout(600_000);
  await forceTheme(page, "light");
  await page.setViewportSize({ width: 1280, height: 900 });

  await loginSeededClub(page);
  // « Ajuster » une période sans version exige un planning de saison validé (DayDialog, `adjustLocked`).
  await ensureValidated(page);
  // Les vacances d'un run tué avant son `finally` occuperaient la même semaine : on les retire d'abord.
  await sweepCalendarEntriesTitled(page, TITLE_PREFIX);

  let entryId = "";
  let ruleId = "";
  try {
    // --- Décor (API) : des vacances d'une semaine et leur plan ; la naissance copie les règles du planning de saison. ---
    const monday = await firstHolidayFreeMonday(page, 1);
    const friday = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + 4);
    const entry = await page.request.post("/api/calendar_entries", {
      headers: { "Content-Type": "application/json" },
      data: { kind: "period", periodType: "holiday", title: TITLE, startDate: isoLocal(monday), endDate: isoLocal(friday) },
    });
    expect(entry.ok(), `création des vacances (HTTP ${entry.status()})`).toBeTruthy();
    entryId = (await entry.json()).id as string;
    const plan = await page.request.post("/api/schedule_plans", { headers: { "Content-Type": "application/json" }, data: { calendarEntryId: entryId } });
    expect(plan.ok(), `naissance du plan des vacances (HTTP ${plan.status()})`).toBeTruthy();
    const planId = (await plan.json()).id as string;

    // La règle à décocher : une copie de règle de club, obligatoire, cochée d'office, qui interdit le samedi à un groupe.
    const weekendRule = (await collectAll(page, `/api/constraints?schedulePlanId=${planId}`)).find((c) => {
      const config = (c.config ?? {}) as { forbiddenDays?: number[]; targetTag?: string };
      return true === c.isActive && "CLUB" === c.scope && "DAY" === c.family && "HARD" === c.ruleType && (config.forbiddenDays ?? []).includes(SATURDAY) && "string" === typeof config.targetTag;
    });
    if (undefined === weekendRule) {
      throw new Error("décor non tenu : aucune règle de club obligatoire « pas le samedi » d'un groupe, copiée et cochée dans la période");
    }
    const ruleName = weekendRule.name as string;
    const ruleTag = ((weekendRule.config ?? {}) as { targetTag: string }).targetTag;
    const tagId = (await collectAll(page, "/api/team_tags")).find((t) => t.name === ruleTag)?.id;
    const groupTeamIds = new Set((await collectAll(page, "/api/team_tag_assignments")).filter((a) => a.tagId === tagId).map((a) => a.teamId as string));

    // Les équipes : la ligne de chaque équipe dans le plan porte sa case.
    const reservedTeamIds = new Set((await collectAll(page, `/api/reservations?schedulePlanId=${planId}`)).map((r) => r.teamId as string));
    const teamLines = await collectAll(page, `/api/plan_teams?schedulePlanId=${planId}`);
    const unticked = new Set(teamLines.filter((l) => false === l.participates).map((l) => l.teamId as string));
    const ticked = (await collectAll(page, "/api/teams")).map((t) => t.id as string).filter((id) => !unticked.has(id));
    // L'équipe à décocher : cochée d'office, sans réservation dans la période (une réservation la garderait, voir docblock).
    const sidelinedId = ticked.find((id) => !reservedTeamIds.has(id));
    // L'équipe témoin de la règle : cochée, du groupe que la règle vise ; elle reçoit une règle de la période
    // « au moins une séance le samedi », que seule la règle décochée contredit.
    const heldId = ticked.find((id) => id !== sidelinedId && groupTeamIds.has(id));
    if (undefined === sidelinedId || undefined === heldId) {
      throw new Error(`décor non tenu : ${ticked.length} équipe(s) cochée(s) d'office — il en faut une sans réservation à décocher et une du groupe « ${ruleTag} »`);
    }
    const sidelinedName = await nameOf(page, `/api/teams/${sidelinedId}`);
    const heldName = await nameOf(page, `/api/teams/${heldId}`);

    // Les gymnases : on désactive celui qui porte le plus de créneaux de la période ; le suivant reçoit deux créneaux
    // du samedi (18:00 et 20:00, compatibles avec les règles d'horaire des groupes jeunes et seniors).
    const slotsByVenue = new Map<string, number>();
    for (const slot of await collectAll(page, `/api/venue_training_slots?schedulePlanId=${planId}`)) {
      slotsByVenue.set(slot.venueId as string, (slotsByVenue.get(slot.venueId as string) ?? 0) + 1);
    }
    const byLoad = [...slotsByVenue.entries()].sort((a, b) => b[1] - a[1]);
    if (byLoad.length < 2) {
      throw new Error(`décor non tenu : ${byLoad.length} gymnase(s) avec des créneaux dans la période — il en faut un à désactiver et un qui reste`);
    }
    const disabledVenueId = byLoad[0][0];
    const disabledVenueName = await nameOf(page, `/api/venues/${disabledVenueId}`);
    for (const startTime of ["18:00", "20:00"]) {
      const slot = await page.request.post("/api/venue_training_slots", {
        headers: { "Content-Type": "application/json" },
        data: { venueId: byLoad[1][0], dayOfWeek: SATURDAY, startTime, durationMinutes: 90, capacity: 1, schedulePlanId: planId },
      });
      expect(slot.ok(), `créneau du samedi ${startTime} dans la période (HTTP ${slot.status()})`).toBeTruthy();
    }
    const held = await page.request.post("/api/constraints", {
      headers: { "Content-Type": "application/json" },
      data: { name: `${heldName} · au moins un samedi (e2e)`, scope: "TEAM", scopeTargetId: heldId, family: "DAY", ruleType: "HARD", config: { forcedDays: [SATURDAY] }, isActive: true, calendarEntryId: entryId },
    });
    expect(held.ok(), `règle de la période pour ${heldName} (HTTP ${held.status()})`).toBeTruthy();
    ruleId = (await held.json()).id as string;

    // --- Parcours gestionnaire : cockpit → jour des vacances → « Ajuster » → Wizard de la période. ---
    await page.goto("/");
    await expect(page.getByRole("button", { name: /Tous les plannings/ })).toBeVisible({ timeout: 30_000 });
    await settleVeil(page);
    await goToMonth(page, frMonthLabel(monday));
    const dayCell = calendarDayCell(page, TITLE).first();
    await expect(dayCell, "une case-jour des vacances doit être cliquable").toBeVisible({ timeout: 30_000 });
    await dayCell.click();
    const dialog = dayDialog(page);
    await expect(dialog).toBeVisible({ timeout: 15_000 });
    await dialog.getByRole("button", { name: "Ajuster" }).click();
    await expect(page).toHaveURL(/\/wizard/, { timeout: 15_000 });
    await settleVeil(page);
    const rail = page.locator("nav");

    // Équipes : décocher une équipe cochée d'office.
    await rail.getByRole("button", { name: /Équipes/ }).click();
    await settleVeil(page);
    const teamBox = page.getByRole("checkbox", { name: `${sidelinedName} participe à ce planning` });
    await expect(teamBox, "témoin : l'équipe choisie est cochée d'office").toBeChecked({ timeout: 20_000 });
    // Ce qui la concerne dans la période (une passerelle, un groupe : en sommeil) ouvre la fenêtre ; « Décocher » écrit.
    const sidelinedLineId = teamLines.find((l) => l.teamId === sidelinedId)?.id as string;
    const announcement = await page.request.get(`/api/plan_teams/${sidelinedLineId}/uncheck-impact`);
    expect(announcement.ok(), `annonce « décocher » de ${sidelinedName} (HTTP ${announcement.status()})`).toBeTruthy();
    const announced = ((await announcement.json()).lines as unknown[]).length > 0;
    const teamWritten = writeTo(page, "/api/plan_teams");
    await teamBox.click(); // case contrôlée : elle bascule au retour du serveur
    if (announced) {
      const uncheckDialog = page.getByRole("dialog", { name: TEAMS_TEXTS.uncheckTitle(sidelinedName) });
      await expect(uncheckDialog, `quelque chose concerne ${sidelinedName} : la fenêtre s'ouvre`).toBeVisible({ timeout: 15_000 });
      await uncheckDialog.getByRole("button", { name: TEAMS_TEXTS.uncheckConfirm, exact: true }).click();
    }
    await teamWritten;
    await expect(teamBox).not.toBeChecked();
    await expect(page.getByRole("dialog"), "la fenêtre se ferme une fois la case écrite").toHaveCount(0);

    // Gymnases : choisir le gymnase le plus chargé, le désactiver.
    await rail.getByRole("button", { name: /Gymnases/ }).click();
    await settleVeil(page);
    await page.getByRole("button", { name: /^Gymnase / }).click();
    await page.getByRole("listbox").getByRole("option", { name: new RegExp(`^${escapeRegExp(disabledVenueName)}`) }).first().click();
    const venuePanel = page.getByRole("region", { name: `Gymnase ${disabledVenueName}` });
    const venueBox = venuePanel.getByRole("checkbox", { name: `${disabledVenueName} participe à ce planning` });
    const venueWritten = writeTo(page, "/api/plan_venues");
    await venueBox.click();
    await venueWritten;
    await expect(venueBox, "le gymnase est désactivé pour la période").not.toBeChecked({ timeout: 15_000 });

    // Contraintes : la règle copiée du planning de saison est cochée d'office ; la décocher.
    await rail.getByRole("button", { name: /Contraintes/ }).click();
    await settleVeil(page);
    await page.getByRole("button", { name: "Jours", exact: true }).click();
    const ruleBox = page.getByRole("checkbox", { name: `${ruleName} appliquée cette période` });
    await expect(ruleBox, "témoin : la règle de club est copiée et cochée d'office").toBeChecked({ timeout: 20_000 });
    const ruleWritten = writeTo(page, "/api/constraints");
    await ruleBox.click();
    await ruleWritten;
    await expect(ruleBox).not.toBeChecked();

    // Génération : lancer, retenir la version créée, attendre qu'elle aboutisse.
    await rail.getByRole("button", { name: /Génération/ }).click();
    await settleVeil(page);
    const generate = page.getByRole("button", { name: /^Générer le planning de période/ });
    await expect(generate, "rien ne bloque la génération au Récap (la règle décochée n'y compte plus)").toBeEnabled({ timeout: 30_000 });
    const [createdResponse] = await Promise.all([
      page.waitForResponse((r) => "POST" === r.request().method() && "/api/schedules" === new URL(r.url()).pathname, { timeout: 30_000 }),
      generate.click(),
    ]);
    expect(createdResponse.ok(), `création de la version (HTTP ${createdResponse.status()})`).toBeTruthy();
    const versionId = (await createdResponse.json()).id as string;
    await expect
      .poll(
        async () => {
          const r = await page.request.get(`/api/schedules/${versionId}`);
          return r.ok() ? ((await r.json()).status as string) : `HTTP ${r.status()}`;
        },
        { message: "la génération de la période aboutit (la règle décochée n'est pas partie)", timeout: 420_000, intervals: [1000, 2000, 5000] },
      )
      .toBe("COMPLETED");

    // --- Ce que la version produite dit des trois réglages. ---
    const sessions = (await collectAll(page, `/api/schedule_slot_templates?scheduleId=${versionId}`)).filter((s) => "string" === typeof s.teamId);
    const otherTeams = new Set(sessions.map((s) => s.teamId as string).filter((id) => id !== sidelinedId));
    const otherVenues = new Set(sessions.map((s) => s.venueId as string).filter((id) => id !== disabledVenueId));
    expect(otherTeams.size, "témoin : la version place d'autres équipes").toBeGreaterThan(0);
    expect(otherVenues.size, "témoin : la version place des séances dans d'autres gymnases").toBeGreaterThan(0);
    expect(sessions.filter((s) => s.teamId === sidelinedId), `aucune séance pour ${sidelinedName}, décochée`).toEqual([]);
    expect(sessions.filter((s) => s.venueId === disabledVenueId), `aucune séance au gymnase ${disabledVenueName}, désactivé`).toEqual([]);
    expect(sessions.filter((s) => s.teamId === heldId && SATURDAY === s.dayOfWeek).length, `${heldName} s'entraîne le samedi : « ${ruleName} », décochée, n'est pas partie`).toBeGreaterThan(0);
  } finally {
    if ("" !== ruleId) {
      await page.request.delete(`/api/constraints/${ruleId}`);
    }
    if ("" !== entryId) {
      await page.request.delete(`/api/calendar_entries/${entryId}`);
    }
  }
});

/**
 * **Promesse (lot 6, PR 8a, ligne 28 du plan) : dans le Wizard du planning de saison, décocher une équipe puis générer
 * la laisse sans séance ; les autres s'entraînent.** Le planning de saison a sa case « participe » comme une période
 * (ADR-0008 : chaque planning a sa case, aucune n'en commande une autre) ; la demande au moteur la respecte depuis la
 * PR 4 (`SocleParticipationPayloadParityTest`) — seul un navigateur prouve le geste de bout en bout : la case de l'étape
 * Équipes, l'écriture de la ligne, puis la génération lancée depuis le Wizard.
 *
 * Décor : un club NEUF, né par l'inscription réelle (le planning de saison du club seedé sert aux autres specs, on ne
 * le régénère pas). Trois équipes saisies dans « Structure du club » (lot 11) ; un gymnase, dix créneaux et un coach posés par l'API
 * (ce que le geste n'éprouve pas). Le compte du gestionnaire s'efface en `finally`.
 *
 * Lot 6, PR 8d (ligne 55 du plan) : l'équipe décochée a un créneau réservé ; décocher ouvre la fenêtre de ce qui la
 * concerne, « Décocher » l'écrit et le créneau réservé part du planning de saison. La décoche sans fenêtre (rien ne
 * concerne l'équipe) : `TeamsStep.plan.test.tsx`.
 */
test("lot 6 — dans le planning de saison, une équipe décochée n'a aucune séance après la génération", async ({ page }) => {
  test.setTimeout(300_000);
  await page.setViewportSize({ width: 1280, height: 900 });
  const ara = uniqueAra("WPSN");
  const password = "Password123!";
  try {
    await registerAndVerify(page, { email: `wizard-saison-${ara.toLowerCase()}@e2e.fr`, ara, password, clubName: `Club ${ara}` });
    await expect(page, "lot 11 : le club neuf atterrit sur la structure").toHaveURL(/\/structure/, { timeout: 15_000 });

    // --- Décor (API) : un gymnase, dix créneaux du lundi au vendredi, un coach.
    const venue = await page.request.post("/api/venues", { headers: { "Content-Type": "application/json" }, data: { name: "Gymnase Saison", color: "#3498DB", canSplit: false, source: "manual" } });
    expect(venue.ok(), `création du gymnase (HTTP ${venue.status()})`).toBeTruthy();
    const venueId = (await venue.json()).id as string;
    const seasonPlanId = ((await (await page.request.get("/api/me")).json()) as { seasonPlan?: { id?: string } }).seasonPlan?.id;
    for (let day = 1; day <= 5; day += 1) {
      for (const startTime of ["18:00", "19:30"]) {
        const slot = await page.request.post("/api/venue_training_slots", {
          headers: { "Content-Type": "application/json" },
          data: { venueId, dayOfWeek: day, startTime, durationMinutes: 90, capacity: 1, schedulePlanId: seasonPlanId },
        });
        expect(slot.ok(), `créneau j${day} ${startTime} (HTTP ${slot.status()})`).toBeTruthy();
      }
    }
    const coach = await page.request.post("/api/coaches", { headers: { "Content-Type": "application/json" }, data: { firstName: "Coa", lastName: "Ch", isEmployee: false, isActive: true } });
    expect(coach.ok(), `création du coach (HTTP ${coach.status()})`).toBeTruthy();

    // --- Trois équipes saisies dans « Structure du club » (lot 11 : le Wizard de saison n'en crée plus), puis l'étape
    // Équipes du Wizard, où l'une est décochée du planning de saison.
    await page.reload();
    await settleVeil(page);
    await page.getByRole("tab", { name: "Équipes" }).click();
    for (const name of ["SM1", "SF1", "U13M1"]) {
      await page.getByRole("textbox", { name: "Nom de l'équipe" }).fill(name);
      await page.getByRole("combobox", { name: "Catégorie" }).first().selectOption({ label: "Senior" });
      await page.getByRole("button", { name: "Ajouter l'équipe" }).click();
      await expect(page.locator(`input[value="${name}"]`)).toBeVisible({ timeout: 20_000 });
    }
    await page.goto("/wizard");
    // L'atterrissage guidé (`WizardLayout.tsx`) : rien ne manque (chaque gymnase a ses créneaux) → Récapitulatif.
    await expect(page.getByRole("heading", { name: /Étape 5\/6/ })).toBeVisible({ timeout: 20_000 });
    await settleVeil(page);
    await page.locator("nav").getByRole("button", { name: /^Équipes/ }).click();
    await expect(page.getByRole("heading", { name: /Étape 1\/6/ })).toBeVisible({ timeout: 15_000 });
    const sidelined = page.getByRole("checkbox", { name: "U13M1 participe à ce planning" });
    await expect(sidelined, "témoin : une équipe naît cochée dans le planning de saison").toBeChecked({ timeout: 20_000 });
    const sidelinedId = (await collectAll(page, "/api/teams")).find((t) => "U13M1" === t.name)?.id as string;
    const reserved = await page.request.post("/api/reservations", {
      headers: { "Content-Type": "application/json" },
      data: { teamId: sidelinedId, venueId, dayOfWeek: 2, startTime: "18:00", durationMinutes: 90, schedulePlanId: seasonPlanId },
    });
    expect(reserved.ok(), `créneau réservé de U13M1 (HTTP ${reserved.status()})`).toBeTruthy();
    await sidelined.click();
    const uncheckDialog = page.getByRole("dialog");
    await expect(uncheckDialog, "un créneau réservé concerne U13M1 : la fenêtre s'ouvre").toBeVisible({ timeout: 15_000 });
    const lineWritten = writeTo(page, "/api/plan_teams");
    await uncheckDialog.getByRole("button", { name: "Décocher", exact: true }).click(); // littéral, témoin indépendant de la clé (charte §sélecteurs) ; case contrôlée : elle bascule au retour du serveur
    const uncheckWrite = (await lineWritten) as { url(): string };
    expect(new URL(uncheckWrite.url()).searchParams.get("confirm"), "le geste porte le jeton de l'annonce vue (E4)").toBeTruthy();
    await expect(sidelined).not.toBeChecked();
    const left = (await collectAll(page, `/api/reservations?schedulePlanId=${seasonPlanId}`)).filter((r) => r.teamId === sidelinedId);
    expect(left, "décochée, U13M1 perd son créneau réservé du planning de saison").toEqual([]);
    await expect(page.getByRole("checkbox", { name: "SM1 participe à ce planning" }), "la case d'une autre équipe ne bouge pas").toBeChecked();

    // --- Les étapes suivantes, jusqu'à la génération.
    for (const step of [2, 3, 4, 5]) {
      await page.getByRole("button", { name: "Suivant" }).click();
      await expect(page.getByRole("heading", { name: new RegExp(`Étape ${step}/6`) })).toBeVisible({ timeout: 20_000 });
    }
    await page.getByRole("button", { name: "Continuer vers la génération" }).click();
    await expect(page.getByRole("heading", { name: /Étape 6\/6/ })).toBeVisible({ timeout: 20_000 });
    const [createdResponse] = await Promise.all([
      page.waitForResponse((r) => "POST" === r.request().method() && "/api/schedules" === new URL(r.url()).pathname, { timeout: 30_000 }),
      page.getByRole("button", { name: "Lancer la génération" }).click(),
    ]);
    expect(createdResponse.ok(), `création de la version (HTTP ${createdResponse.status()})`).toBeTruthy();
    const versionId = (await createdResponse.json()).id as string;
    await expect
      .poll(
        async () => {
          const r = await page.request.get(`/api/schedules/${versionId}`);
          return r.ok() ? ((await r.json()).status as string) : `HTTP ${r.status()}`;
        },
        { message: "la génération du planning de saison aboutit", timeout: 240_000, intervals: [1000, 2000, 5000] },
      )
      .toBe("COMPLETED");

    // --- Ce que la version produite dit de la case.
    const teams = await collectAll(page, "/api/teams");
    const idOf = (name: string): string => teams.find((t) => name === t.name)?.id as string;
    const sessions = (await collectAll(page, `/api/schedule_slot_templates?scheduleId=${versionId}`)).filter((s) => "string" === typeof s.teamId);
    expect(sessions.filter((s) => s.teamId === idOf("SM1")).length, "témoin : SM1, cochée, s'entraîne").toBeGreaterThan(0);
    expect(sessions.filter((s) => s.teamId === idOf("SF1")).length, "témoin : SF1, cochée, s'entraîne").toBeGreaterThan(0);
    expect(sessions.filter((s) => s.teamId === idOf("U13M1")), "aucune séance pour U13M1, décochée du planning de saison").toEqual([]);
  } finally {
    await page.request.delete("/api/me", { data: { password } }).catch(() => undefined);
  }
});
