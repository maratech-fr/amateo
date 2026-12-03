import { expect, test, type Page } from "./fixtures";

import { PLANNING_TEXTS } from "../../src/features/planning/texts";
import { STRUCTURE_TEXTS } from "../../src/features/structure/texts";
import { compareTeamsByRank, type TeamLike } from "../../src/shared/lib/teamTiers";
import { WIZARD_TEXTS } from "../../src/features/wizard/texts";
import { registerAndVerify, settleVeil, uniqueAra } from "./support";
import { buildTeamsXlsx } from "./support-xlsx";

const XLSX_MIME = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";

/** Une séance placée, normalisée pour les contrôles de cohérence du planning rendu. */
interface PlacedSlot {
  teamId: string;
  venueId: string;
  coachId: string | null;
  dayOfWeek: number;
  startMin: number;
  endMin: number;
  sharedTrainingBlockId: string | null;
}

/** Minutes depuis minuit du premier « HH:MM » trouvé (startTime servi en ISO ou « HH:MM:SS »). */
function minutesOf(value: unknown): number {
  const m = String(value).match(/(\d{2}):(\d{2})/);
  return null === m ? 0 : Number(m[1]) * 60 + Number(m[2]);
}

function overlaps(a: PlacedSlot, b: PlacedSlot): boolean {
  return a.dayOfWeek === b.dayOfWeek && a.startMin < b.endMin && b.startMin < a.endMin;
}

/** Lit la collection API Platform quelle que soit sa forme (tableau nu, `member`, `hydra:member`). */
function membersOf(body: unknown): Record<string, unknown>[] {
  if (Array.isArray(body)) return body as Record<string, unknown>[];
  const obj = body as Record<string, unknown>;
  return ((obj.member ?? obj["hydra:member"] ?? []) as Record<string, unknown>[]);
}

async function getJson(page: Page, path: string): Promise<unknown> {
  const resp = await page.request.get(path);
  expect(resp.ok(), `GET ${path} (HTTP ${resp.status()})`).toBeTruthy();
  return resp.json();
}

/**
 * Arme l'attente du refetch GET `/api/venues` déclenché par `useCreateVenue`
 * (invalidation de `venuesKey`, `shared/structure/venues.ts`). À APPELER juste AVANT
 * le clic « Ajouter un gymnase », puis à `await` juste après : le témoin texte du sélecteur
 * ne peut afficher le gymnase créé qu'une fois CE GET revenu, et son propre `timeout` ne doit
 * donc partir que de là — pas du clic (sous charge CI le GET traîne au-delà d'une petite marge,
 * ce qui faisait flaker le témoin direct, P4-343).
 *
 * Ne matche QUE le refetch navigateur : méthode GET (le POST de création partage le pathname),
 * pathname exact `/api/venues` (le `?page=` de `collectionAll` est ignoré), statut 200. Les
 * lectures ultérieures via `page.request` (`/api/venues?itemsPerPage=50`) ne lèvent pas
 * d'événement de page, donc ne peuvent pas être prises pour ce refetch.
 */
function awaitVenuesRefetch(page: Page) {
  return page
    .waitForResponse(
      (r) => {
        try {
          return "GET" === r.request().method() && "/api/venues" === new URL(r.url()).pathname && 200 === r.status();
        } catch {
          return false;
        }
      },
      { timeout: 30_000 },
    )
    .catch(() => null);
}

/**
 * **LE parcours de bout en bout (audit P0.2, FRT-05), sur un club RÉALISTE de 10 équipes.**
 *
 * « Travailler avec une équipe n'a aucun sens — un petit club c'est 10-12 équipes » (fondateur) :
 * la version 1-équipe ne prouvait presque rien. Ici un club NEUF importe ses 10 équipes depuis un
 * export FBI (geste réel — ce spec absorbe `teams-import.spec.ts`, retiré : une équipe créée à la
 * main, le doublon détecté et décoché, les neuf nouvelles importées), équipe 2 gymnases avec de
 * quoi placer 20 séances, crée un coach lié à DEUX équipes, lance une VRAIE génération (CP-SAT,
 * palier 60 s), voit le planning posé, le valide, le consulte, le rouvre, puis atterrit sur le
 * cockpit. En fin de course, on relit le planning RENDU et on prouve sa cohérence : chaque équipe
 * est placée, jamais deux équipes sur la même case d'un gymnase, un coach jamais à deux endroits à
 * la fois. Ces trois vérités sont des invariants dont le MOTEUR est la source (doublon VOULU sur un
 * point sensible — pipeline de génération : voir `engine/tests/` invariants + `MatchConflictDetectorTest`
 * côté géométrie) ; ici elles gardent le bout « pipeline → planning servi → rendu » pour un décor réaliste.
 *
 * **Lot 11 — la structure d'abord.** Le club neuf atterrit sur « Structure du club » : il y crée ses équipes (un nom mal
 * tapé se corrige dans sa ligne, un doublon se supprime par sa corbeille), ses gymnases et leurs trajets (« Trajets entre
 * gymnases »), son coach (e-mail saisi à la création). Le récapitulatif compte ce qui existe et nomme les équipes sans coach
 * principal ; tant qu'il manque un coach, « Passer au planning de saison » reste fermé et `/wizard` renvoie à la structure.
 * Le Wizard de saison LIT la structure (aucun ajout) et porte les créneaux, les contraintes et la génération. Jumeaux
 * écran : `StructureRecap.test.tsx`, `AuthGuard.test.tsx`, `WizardPage.test.tsx`.
 */
test("parcours complet : structure (10 équipes FBI, 2 gymnases, trajets, coach) → Wizard → génération → planning cohérent → validé → cockpit", async ({ page }) => {
  test.setTimeout(360_000); // import FBI + calcul des trajets + vraie génération d'un club de 10 équipes (palier 60 s) + validation.

  // --- Inscription d'un club neuf : il atterrit sur « Structure du club », la structure ne suffit pas encore.
  const ara = uniqueAra("E2EF");
  const clubName = "E2E Journey Club";
  await registerAndVerify(page, { email: `journey-${ara}@e2e.fr`, ara, firstName: "Flo", lastName: "Journey", clubName });
  await expect(page, "le club neuf atterrit sur la structure").toHaveURL(/\/structure/, { timeout: 15_000 });
  await settleVeil(page);
  const goToSeasonPlan = page.getByRole("button", { name: STRUCTURE_TEXTS.recapGoToSeasonPlan });
  await expect(page.getByText(STRUCTURE_TEXTS.recapTeams(0), { exact: true })).toBeVisible({ timeout: 20_000 });
  await expect(goToSeasonPlan, "rien n'existe : le planning de saison reste fermé").toBeDisabled();

  // --- Équipes : UNE créée à la main (le futur doublon), puis NEUF importées depuis FBI.
  // Le nom est mal tapé (« SMI ») et se corrige dans la ligne : c'est le nom corrigé que l'import reconnaîtra plus bas
  // comme déjà présent.
  await page.getByRole("tab", { name: "Équipes" }).click();
  await page.getByLabel("Nom de l'équipe").fill("SMI");
  await page.getByLabel("Catégorie").selectOption({ label: "Senior" });
  await page.getByRole("button", { name: "Ajouter l'équipe" }).click();
  const typo = page.locator('input[value="SMI"]');
  await expect(typo).toBeVisible({ timeout: 20_000 });
  const renamed = page.waitForResponse((r) => "PUT" === r.request().method() && new URL(r.url()).pathname.startsWith("/api/teams/") && r.ok(), { timeout: 20_000 });
  await typo.fill("SM1");
  await page.keyboard.press("Tab");
  await renamed;
  await expect(page.locator('input[value="SM1"]')).toBeVisible({ timeout: 20_000 });
  expect(membersOf(await getJson(page, "/api/teams?itemsPerPage=50")).map((t) => t.name), "le serveur porte le nom corrigé").toEqual(["SM1"]);

  // Une équipe saisie en double (« SF 1 », que l'import apportera sous le nom « SF1 ») : elle se supprimera par sa corbeille.
  await page.getByRole("textbox", { name: "Nom de l'équipe" }).fill("SF 1");
  await page.getByRole("combobox", { name: "Catégorie" }).first().selectOption({ label: "Senior" });
  await page.getByRole("button", { name: "Ajouter l'équipe" }).click();
  await expect(page.locator('input[value="SF 1"]')).toBeVisible({ timeout: 20_000 });

  // Le fichier FBI : SM1 (doublon) + neuf nouvelles, toutes au code club du run (= l'ARA).
  const organisme = `${ara} - CLUB E2E`;
  const newTeams = [
    { nom: "SF1", categorie: "Senior", numero: "2" },
    { nom: "U18M1", categorie: "U18", numero: "3" },
    { nom: "U18F1", categorie: "U18", numero: "4" },
    { nom: "U15M1", categorie: "U15", numero: "5" },
    { nom: "U15F1", categorie: "U15", numero: "6" },
    { nom: "U13M1", categorie: "U13", numero: "7" },
    { nom: "U13F1", categorie: "U13", numero: "8" },
    { nom: "U11M1", categorie: "U11", numero: "9" },
    { nom: "U11F1", categorie: "U11", numero: "10" },
  ];
  const buffer = buildTeamsXlsx([
    { nom: "SM1", categorie: "Senior", numero: "1", organisme },
    ...newTeams.map((t) => ({ ...t, organisme })),
  ]);
  await page.getByRole("button", { name: "Importer depuis FBI" }).click();
  const importDialog = page.getByRole("dialog", { name: "Importer vos équipes (export FBI)" });
  await expect(importDialog).toBeVisible();
  await importDialog.getByLabel("Fichier FBI (.xlsx)").setInputFiles({ name: "equipes.xlsx", mimeType: XLSX_MIME, buffer });
  // Le doublon SM1 est marqué « déjà présente » et décoché ; les neuf nouvelles sont cochées.
  const dupe = importDialog.getByRole("checkbox", { name: /^SM1/ });
  await expect(dupe).toBeVisible({ timeout: 15_000 });
  await expect(dupe).toHaveAccessibleName(/déjà présente/);
  await expect(dupe).not.toBeChecked();
  await expect(importDialog.getByRole("checkbox", { name: /^U11M1/ })).toBeChecked();
  await importDialog.getByRole("button", { name: /^Importer \d+ équipe/ }).click();
  await expect(importDialog.getByText(/équipes? créées?/)).toBeVisible({ timeout: 15_000 });
  await importDialog.getByRole("button", { name: "Fermer" }).last().click();
  // Les dix équipes sont en liste, SM1 jamais dupliquée.
  await expect(page.locator('input[value="U11M1"]')).toBeVisible({ timeout: 20_000 });
  await expect(page.locator('input[value="SM1"]')).toHaveCount(1);

  // Le doublon « SF 1 » se supprime par sa corbeille, après confirmation.
  await page.getByRole("button", { name: "Supprimer l'équipe SF 1" }).click();
  const deleteDialog = page.getByRole("dialog");
  await expect(deleteDialog).toBeVisible();
  const deleted = page.waitForResponse((r) => "DELETE" === r.request().method() && new URL(r.url()).pathname.startsWith("/api/teams/") && r.ok(), { timeout: 20_000 });
  await deleteDialog.getByRole("button", { name: "Supprimer", exact: true }).click();
  await deleted;
  await expect(page.locator('input[value="SF 1"]'), "le doublon quitte la liste").toHaveCount(0);
  const teamNames = membersOf(await getJson(page, "/api/teams?itemsPerPage=50")).map((t) => t.name as string);
  expect(teamNames, "le serveur n'a plus le doublon").not.toContain("SF 1");
  expect(teamNames, "les dix équipes du club restent").toHaveLength(10);

  // --- Gymnases : deux, créés dans l'onglet de la structure. Armé AVANT chaque clic : la liste n'affiche le gymnase créé
  //     qu'APRÈS le refetch de `/api/venues` (invalidé par `useCreateVenue`).
  await page.getByRole("tab", { name: "Gymnases" }).click();
  for (const [i, name] of ["Gymnase A", "Gymnase B"].entries()) {
    if (0 < i) {
      // L'accordéon d'ajout se referme après un ajout réussi : on le rouvre pour le gymnase suivant.
      await page.getByRole("button", { name: "Ajouter des gymnases" }).click();
    }
    await page.getByLabel("Nom du gymnase").fill(name);
    const refetched = awaitVenuesRefetch(page);
    await page.getByRole("button", { name: "Ajouter un gymnase" }).click();
    expect(await refetched, `${name} : le refetch GET /api/venues n'est jamais revenu après « Ajouter un gymnase ».`).not.toBeNull();
  }
  const venues = membersOf(await getJson(page, "/api/venues?itemsPerPage=50"));
  const venueByName = new Map(venues.map((v) => [v.name as string, v.id as string]));
  const venueAId = venueByName.get("Gymnase A");
  const venueBId = venueByName.get("Gymnase B");
  expect(venueAId && venueBId, "les deux gymnases doivent exister côté serveur").toBeTruthy();

  // --- Trajets entre gymnases : la matrice s'ouvre depuis l'onglet ; première ouverture = le calcul proposé (ces
  //     gymnases sans adresse ne se résolvent pas), puis un temps saisi à la main dans la case du couple.
  await page.getByRole("button", { name: WIZARD_TEXTS.venueTravelButton }).click();
  const travelModal = page.getByRole("dialog", { name: WIZARD_TEXTS.venueTravelButton });
  await expect(travelModal).toBeVisible();
  await travelModal.getByRole("button", { name: "Calculer les trajets" }).click();
  const pairCell = travelModal.getByRole("button", { name: /^Modifier le trajet Gymnase A ↔ Gymnase B/ }).first();
  await expect(pairCell, "le calcul terminé, la matrice offre la case du couple").toBeVisible({ timeout: 60_000 });
  await pairCell.click();
  await page.getByRole("textbox", { name: "En voiture — Gymnase A ↔ Gymnase B (minutes)" }).fill("12");
  const travelWritten = page.waitForResponse((r) => ["POST", "PUT", "PATCH"].includes(r.request().method()) && new URL(r.url()).pathname.startsWith("/api/venue_travel_times") && r.ok(), { timeout: 20_000 });
  await page.getByRole("button", { name: WIZARD_TEXTS.save, exact: true }).click();
  await travelWritten;
  const travelRows = membersOf(await getJson(page, "/api/venue_travel_times"));
  expect(
    travelRows.some((r) => 12 === r.drivingMinutes && [r.venueAId, r.venueBId].includes(venueAId) && [r.venueAId, r.venueBId].includes(venueBId)),
    "le serveur porte le trajet saisi entre les deux gymnases",
  ).toBeTruthy();
  await travelModal.getByRole("button", { name: WIZARD_TEXTS.travelDone, exact: true }).click();
  await expect(travelModal).toBeHidden();

  // --- Cas inverse : des équipes, des gymnases, mais aucun coach. Le manque est écrit, le passage reste fermé, et
  //     `/wizard` ramène à la structure.
  await expect(page.getByText(STRUCTURE_TEXTS.recapMissingCoach)).toBeVisible({ timeout: 20_000 });
  await expect(goToSeasonPlan, "sans coach, le planning de saison reste fermé").toBeDisabled();
  await page.goto("/wizard");
  await expect(page, "sans coach, /wizard ramène à la structure").toHaveURL(/\/structure/, { timeout: 15_000 });
  await settleVeil(page);

  // --- Personnes : le coach, créé dans l'onglet ; l'e-mail se saisit à la création (la carte s'ouvre en édition).
  await page.getByRole("tab", { name: "Personnes" }).click();
  await page.getByLabel("Prénom").fill("Coa");
  await page.getByLabel("Nom", { exact: true }).fill("Ch");
  await page.getByRole("button", { name: "Ajouter le coach" }).click();
  await expect(page.getByRole("button", { name: "Terminer l'édition" })).toBeVisible({ timeout: 15_000 });
  const createdCard = page.locator("[data-coach-id]").filter({ has: page.getByRole("button", { name: "Terminer l'édition" }) });
  const emailWritten = page.waitForResponse((r) => "PUT" === r.request().method() && new URL(r.url()).pathname.startsWith("/api/coaches/") && r.ok(), { timeout: 20_000 });
  await createdCard.getByRole("textbox", { name: "Email" }).fill(`coach-${ara.toLowerCase()}@e2e.fr`);
  await page.keyboard.press("Tab");
  await emailWritten;
  const coaches = membersOf(await getJson(page, "/api/coaches?itemsPerPage=5"));
  expect(coaches[0]?.email, "le serveur porte l'e-mail saisi à la création").toBe(`coach-${ara.toLowerCase()}@e2e.fr`);
  const coachId = coaches[0]?.id as string | undefined;
  expect(coachId, "le coach créé doit exister").toBeTruthy();

  // Le coach lié coach principal de DEUX équipes par l'API (le décor « un coach sur deux équipes » qui donne son sens au
  // contrôle « jamais à deux endroits »).
  const teams = membersOf(await getJson(page, "/api/teams?itemsPerPage=50"));
  expect(teams.length, "les dix équipes doivent exister").toBeGreaterThanOrEqual(10);
  const coachedTeamIds = [teams[0].id as string, teams[1].id as string];
  for (const teamId of coachedTeamIds) {
    const r = await page.request.post("/api/team_coaches", {
      headers: { "Content-Type": "application/json" },
      data: { teamId, coachId, role: "MAIN" },
    });
    expect(r.ok(), `liaison coach→équipe ${teamId} (HTTP ${r.status()})`).toBeTruthy();
  }

  // --- Le récapitulatif relu : les compteurs, les huit équipes sans coach principal nommées, le passage ouvert.
  await page.reload();
  await settleVeil(page);
  await expect(page.getByText(STRUCTURE_TEXTS.recapTeams(10), { exact: true })).toBeVisible({ timeout: 20_000 });
  await expect(page.getByText(STRUCTURE_TEXTS.recapVenues(2), { exact: true })).toBeVisible();
  await expect(page.getByText(STRUCTURE_TEXTS.recapCoaches(1), { exact: true })).toBeVisible();
  // Dans l'ordre d'affichage : le rang canonique (`compareTeamsByRank`, celui de `useStructureReadiness`).
  const uncoached = (teams as unknown as TeamLike[])
    .filter((t) => !coachedTeamIds.includes(t.id))
    .sort(compareTeamsByRank)
    .map((t) => t.name);
  expect(uncoached, "huit équipes sans coach principal").toHaveLength(8);
  await expect(page.getByText(STRUCTURE_TEXTS.recapTeamsWithoutMainCoach(uncoached), { exact: true }), "les équipes sans coach principal sont nommées").toBeVisible({ timeout: 20_000 });
  await expect(page.getByText(STRUCTURE_TEXTS.recapMissingCoach)).toHaveCount(0);
  await expect(goToSeasonPlan, "la structure suffit : le planning de saison s'ouvre").toBeEnabled();

  // --- « Passer au planning de saison » ouvre le Wizard, qui LIT la structure : aucun ajout d'équipe.
  await goToSeasonPlan.click();
  await expect(page).toHaveURL(/\/wizard/, { timeout: 15_000 });
  // L'atterrissage guidé (`WizardLayout.tsx`) mène au premier trou du planning : des gymnases sans créneau → Gymnases.
  await expect(page.getByRole("heading", { name: /Étape 2\/6/ }), "atterrissage : les gymnases n'ont pas encore de créneau").toBeVisible({ timeout: 20_000 });
  await settleVeil(page);
  await page.locator("nav").getByRole("button", { name: /^Équipes/ }).click();
  await expect(page.getByRole("heading", { name: /Étape 1\/6/ })).toBeVisible({ timeout: 15_000 });
  await expect(page.getByRole("checkbox", { name: "SM1 participe à ce planning" }), "témoin : l'étape Équipes lit la structure").toBeVisible({ timeout: 20_000 });
  await expect(page.getByRole("button", { name: "Ajouter l'équipe" }), "le Wizard de saison n'ajoute aucune équipe").toHaveCount(0);
  await page.getByRole("button", { name: "Suivant" }).click();

  // --- Étape Gymnases · les créneaux. On PROUVE le geste (refus « après minuit » + un créneau par gymnase) dans le
  //     navigateur, puis on garnit la capacité par l'API (créneaux non chevauchants) : 10 équipes × 2 séances = 20
  //     placements, il faut de la marge. Le geste reste réel, le volume reste robuste.
  await expect(page.getByRole("heading", { name: /Étape 2\/6/ })).toBeVisible();
  await expect(page.getByRole("button", { name: "Ajouter un gymnase" }), "le Wizard de saison n'ajoute aucun gymnase").toHaveCount(0);
  const venuePicker = page.getByLabel("Gymnase", { exact: true });
  await venuePicker.click();
  await page.getByRole("option", { name: /Gymnase A/ }).click();
  await expect(venuePicker).toContainText("Gymnase A", { timeout: 15_000 });
  await expect(page.getByText(/cliquez la grille pour ajouter un créneau/i)).toBeVisible();
  // Refus « finirait après minuit » (150 min à 22:45) — la grille reste intacte, aucun créneau posé.
  await page.getByLabel("Durée à poser").selectOption("150");
  await page.getByRole("button", { name: "Lun 22:45", exact: true }).click();
  await expect(page.getByText(/finirait après minuit/i)).toBeVisible();
  await page.getByLabel("Durée à poser").selectOption("90");
  // Un vrai créneau posé à la grille (Lun 18:00) — le geste prouvé.
  await page.getByRole("button", { name: "Lun 18:00", exact: true }).click();

  // Second gymnase choisi au sélecteur, puis un créneau à la grille (Mar 18:00 sur B) — B bien courant AVANT le clic,
  // sinon « Mar 18:00 » tomberait sur A.
  await venuePicker.click();
  await page.getByRole("option", { name: /Gymnase B/ }).click();
  await expect(venuePicker).toContainText("Gymnase B", { timeout: 15_000 });
  await page.getByRole("button", { name: "Mar 18:00", exact: true }).click();

  // Capacité par l'API : une grille lun→ven × {18:00, 19:30, 21:00} (90 min, dos à dos, JAMAIS chevauchants) sur les
  // deux gymnases, en SAUTANT les deux cases déjà posées à la grille.
  const times = ["18:00", "19:30", "21:00"];
  const seasonPlanId = ((await getJson(page, "/api/me")) as { seasonPlan?: { id?: string } }).seasonPlan?.id;
  for (const [venueId, skipDayAt18] of [[venueAId, 1] as const, [venueBId, 2] as const]) {
    for (let day = 1; day <= 5; day += 1) {
      for (const startTime of times) {
        if ("18:00" === startTime && day === skipDayAt18) continue; // posé à la grille, pas de doublon.
        const r = await page.request.post("/api/venue_training_slots", {
          headers: { "Content-Type": "application/json" },
          data: { venueId, dayOfWeek: day, startTime, durationMinutes: 90, capacity: 1, schedulePlanId: seasonPlanId },
        });
        expect(r.ok(), `créneau API ${String(venueId)} j${day} ${startTime} (HTTP ${r.status()})`).toBeTruthy();
      }
    }
  }
  await page.getByRole("button", { name: "Suivant" }).click();

  // --- Étape Coachs · en lecture (le coach vient de la structure).
  await expect(page.getByRole("heading", { name: /Étape 3\/6/ })).toBeVisible();
  await expect(page.getByRole("button", { name: "Ajouter le coach" }), "le Wizard de saison n'ajoute aucun coach").toHaveCount(0);
  await page.getByRole("button", { name: "Suivant" }).click();

  // --- Step 4 · contraintes (aucune — on passe).
  await expect(page.getByRole("heading", { name: /Étape 4\/6/ })).toBeVisible();
  await page.getByRole("button", { name: "Suivant" }).click();

  // --- Step 5 · récap → génération.
  await expect(page.getByRole("heading", { name: /Étape 5\/6/ })).toBeVisible();
  await page.getByRole("button", { name: "Continuer vers la génération" }).click();

  // --- Step 6 · vraie génération + planning posé.
  await expect(page.getByRole("heading", { name: /Étape 6\/6/ })).toBeVisible();

  // P4-168 — TÉMOIN Mercure volet (a) : armé AVANT le clic, il prouve qu'un flux SSE s'est OUVERT
  // (réponse `/.well-known/mercure`, `text/event-stream`, 200) — pas que le hub est joignable. Sans
  // lui, un hub mort passerait par le repli polling en silence (D1 : hub muet = ÉCHEC, jamais un skip).
  const mercureStream = page
    .waitForResponse(
      (r) =>
        /\/\.well-known\/mercure/.test(r.url())
        && 200 === r.status()
        && (r.headers()["content-type"] ?? "").includes("text/event-stream"),
      { timeout: 15_000 },
    )
    .catch(() => null);
  await page.getByRole("button", { name: "Lancer la génération" }).click();
  expect(
    await mercureStream,
    "Mercure : aucun flux SSE ouvert après le lancement — hub absent ou bloqué (D1 : échec, pas skip)",
  ).not.toBeNull();

  // Le planning embarqué remplace le lanceur dès qu'un schedule est COMPLETED (SM1 apparaît).
  await expect(page.getByText("SM1").first()).toBeVisible({ timeout: 180_000 });

  // P4-168 — TÉMOIN Mercure volet (b) : le compteur d'événements SSE (`data-schedule-stream-events`,
  // ScheduleStreamWitness) prouve la livraison PAR LE FLUX, pas par le repli polling. `events === 0`
  // ⇒ hub muet (D2). Le flux est déjà relâché ici (fin de génération) ; le compteur, monotone, survit.
  const witness = page.locator("[data-schedule-stream]").first();
  await expect(witness).toHaveCount(1);
  const streamState = await witness.getAttribute("data-schedule-stream");
  const eventsReceived = Number(await witness.getAttribute("data-schedule-stream-events"));
  expect(
    eventsReceived,
    `Planning livré SANS événement Mercure : le repli polling a masqué un hub muet (D2). État du flux : ${streamState}, événements SSE : ${eventsReceived}.`,
  ).toBeGreaterThanOrEqual(1);

  // --- Valider dans le wizard embarqué (Valider = la SORTIE, symétrie Valider ↔ Retravailler).
  await page.getByRole("button", { name: "Valider" }).click();
  const dialog = page.getByRole("dialog", { name: "Valider le planning" });
  await expect(dialog).toBeVisible();
  await dialog.getByRole("button", { name: "Valider", exact: true }).click();

  // --- Le succès ATTERRIT sur /planning (version en vigueur). L'URL est l'assertion falsifiable ;
  //     un bouton visible seul serait un FAUX VERT.
  await expect(page).toHaveURL(/\/planning/, { timeout: 15_000 });
  await expect(page.getByText("SM1").first()).toBeVisible();
  await expect(page.getByText("Terminé").first()).toBeVisible();
  // Le sélecteur de version est ABSENT sur /planning (geste de travail, embarqué seulement) — c'est
  // ce qui prouve qu'on a QUITTÉ l'atelier, pas juste qu'un bouton a changé.
  await expect(page.getByRole("combobox", { name: /version du planning/i })).toHaveCount(0);
  const rework = page.getByRole("button", { name: PLANNING_TEXTS.rework, exact: true });
  await expect(rework).toBeVisible();

  // --- Contrôle de COHÉRENCE du planning EN VIGUEUR, lu via l'API de la version pointée (c'est ce
  //     que le navigateur rend) : chaque équipe placée, aucune collision de gymnase, aucun coach à
  //     deux endroits. Invariants dont le MOTEUR est la source (doublon VOULU, point sensible
  //     « pipeline de génération » — voir engine/tests invariants + `MatchConflictDetectorTest`). On
  //     le lit AVANT « Retravailler », qui charge une copie de travail (la version lue ici reste en vigueur).
  const me = (await getJson(page, "/api/me")) as { seasonPlan?: { chosenScheduleId?: string | null } };
  const scheduleId = me.seasonPlan?.chosenScheduleId ?? null;
  expect(scheduleId, "le plan de saison validé doit pointer une version").toBeTruthy();
  const slots: PlacedSlot[] = membersOf(await getJson(page, `/api/schedule_slot_templates?scheduleId=${String(scheduleId)}`))
    .filter((r) => "string" === typeof r.teamId)
    .map((r) => {
      const startMin = minutesOf(r.startTime);
      return {
        teamId: r.teamId as string,
        venueId: r.venueId as string,
        coachId: (r.coachId ?? null) as string | null,
        dayOfWeek: r.dayOfWeek as number,
        startMin,
        endMin: startMin + (r.durationMinutes as number),
        sharedTrainingBlockId: (r.sharedTrainingBlockId ?? null) as string | null,
      };
    });
  expect(slots.length, "la génération doit avoir posé des séances").toBeGreaterThan(0);

  // (1) chaque équipe placée.
  const placedTeamIds = new Set(slots.map((s) => s.teamId));
  for (const t of teams) {
    expect(placedTeamIds.has(t.id as string), `l'équipe ${String(t.name ?? t.id)} doit avoir au moins une séance placée`).toBeTruthy();
  }
  // (2) jamais deux équipes DIFFÉRENTES qui se chevauchent dans le MÊME gymnase (hors bloc mutualisé commun).
  for (let i = 0; i < slots.length; i += 1) {
    for (let j = i + 1; j < slots.length; j += 1) {
      const a = slots[i];
      const b = slots[j];
      if (a.venueId !== b.venueId || a.teamId === b.teamId) continue;
      const sameSharedBlock = null !== a.sharedTrainingBlockId && a.sharedTrainingBlockId === b.sharedTrainingBlockId;
      if (sameSharedBlock) continue;
      expect(overlaps(a, b), `collision de gymnase : ${a.teamId} et ${b.teamId} se chevauchent dans le même gymnase`).toBeFalsy();
    }
  }
  // (3) un coach jamais à deux endroits à la fois (le coach lié à deux équipes donne son sens au contrôle).
  for (let i = 0; i < slots.length; i += 1) {
    for (let j = i + 1; j < slots.length; j += 1) {
      const a = slots[i];
      const b = slots[j];
      if (null === a.coachId || a.coachId !== b.coachId || a.teamId === b.teamId) continue;
      expect(overlaps(a, b), `coach à deux endroits : ${a.coachId} sur ${a.teamId} et ${b.teamId} en même temps`).toBeFalsy();
    }
  }

  // --- « Retravailler » boucle le cycle : après confirmation, une copie de travail naît de la version en
  //     vigueur et le wizard s'ouvre, étape Génération, SUR cette copie (le sélecteur de version porte l'id
  //     servi par POST /rework, distinct de la version en vigueur) ; « Valider » y est de nouveau offert.
  await rework.click();
  const reworkResponse = page.waitForResponse((r) => "POST" === r.request().method() && /\/api\/schedules\/[^/]+\/rework$/.test(new URL(r.url()).pathname));
  await page.getByRole("dialog").getByRole("button", { name: PLANNING_TEXTS.rework, exact: true }).click();
  const reworked = await reworkResponse;
  expect(reworked.ok(), `POST rework (HTTP ${reworked.status()})`).toBeTruthy();
  const workVersionId = ((await reworked.json()) as { id: string }).id;
  expect(workVersionId, "la copie de travail est une version NEUVE, pas la version en vigueur").not.toBe(scheduleId);
  await expect(page).toHaveURL(/\/wizard/, { timeout: 15_000 });
  await expect(page.getByRole("heading", { name: /Étape 6\/6/ })).toBeVisible();
  await expect(page.getByRole("combobox", { name: PLANNING_TEXTS.versionSelectLabel })).toHaveValue(workVersionId, { timeout: 15_000 });
  await expect(page.getByText("SM1").first()).toBeVisible({ timeout: 15_000 });
  await expect(page.getByRole("button", { name: "Valider" })).toBeVisible({ timeout: 15_000 });

  // --- L'étape Équipes du Wizard n'offre aucune corbeille et mène à « Structure du club ».
  await page.locator("nav").getByRole("button", { name: /Équipes/ }).click();
  await expect(page.getByRole("heading", { name: /Étape 1\/6/ })).toBeVisible({ timeout: 15_000 });
  await expect(page.getByRole("checkbox", { name: "SM1 participe à ce planning" }), "témoin : l'étape Équipes est rendue, la ligne de SM1 aussi").toBeVisible({ timeout: 20_000 });
  await expect(page.getByRole("button", { name: "Supprimer l'équipe SM1" }), "aucune corbeille dans le Wizard").toHaveCount(0);
  await expect(page.locator('main a[href="/structure"]').first(), "l'étape mène à « Structure du club »").toBeVisible();

  // --- L'accueil ouvre sur le cockpit temporel (calendrier au mois) : « Mois suivant » est son repère.
  await page.goto("/");
  await expect(page.getByRole("button", { name: "Mois suivant" })).toBeVisible({ timeout: 15_000 });
});
