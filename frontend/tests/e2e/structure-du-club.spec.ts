import { expect, test, type Page } from "./fixtures";
import { registerAndVerify, settleVeil, uniqueAra } from "./support";

/**
 * **Promesse (lot 6, PR 6, ligne 22 du plan) : depuis « Structure du club », le gestionnaire crée, renomme et supprime
 * une équipe, saisit le téléphone d'un coach et le relit.** Seul un navigateur prouve le parcours entier : l'entrée du
 * menu du compte, les onglets, le geste dans la liste, et ce que l'écran relit du serveur après un rechargement.
 *
 * Décor : un club NEUF, né par l'inscription réelle (le club seedé sert aux références visuelles, on n'y crée rien).
 * Chaque écriture attend la réponse du serveur, puis l'API relit ce qui a été écrit : un écran qui afficherait sa
 * saisie sans l'avoir enregistrée ne passe pas. Nettoyage en `finally` : le compte du gestionnaire s'efface.
 *
 * Les règles serveur (Membre refusé, suppression qui emporte ce qui dépend) sont prouvées ailleurs :
 * `un-membre-lit-le-gestionnaire-ecrit.feature`, `supprimer-emporte-ce-qui-en-depend.feature`. La lecture seule du
 * Membre sur cet écran : `member-read-only.spec.ts`.
 */

const PASSWORD = "Password123!";
const PHONE = "06 12 34 56 78";

type Row = Record<string, unknown>;

async function listOf(page: Page, path: string): Promise<Row[]> {
  const res = await page.request.get(path);
  expect(res.ok(), `lecture de ${path} (HTTP ${res.status()})`).toBeTruthy();
  const body = (await res.json()) as Row[] | { member?: Row[] };
  return Array.isArray(body) ? body : (body.member ?? []);
}

/** Attend la réponse réussie de l'écriture que le geste déclenche. */
function writeTo(page: Page, method: string, pathPrefix: string): Promise<unknown> {
  return page.waitForResponse((r) => method === r.request().method() && new URL(r.url()).pathname.startsWith(pathPrefix) && r.ok(), { timeout: 20_000 });
}

/** Le champ du nom d'une équipe dans la liste, repéré par sa valeur (le formulaire d'ajout a un autre nom accessible). */
function teamNameField(page: Page, name: string) {
  return page.getByRole("textbox", { name: "Nom", exact: true }).and(page.locator(`[value="${name}"]`));
}

test("structure du club : créer, renommer et supprimer une équipe ; saisir le téléphone d'un coach et le relire", async ({ page }) => {
  test.setTimeout(180_000);
  const ara = uniqueAra("STRU");
  try {
    await registerAndVerify(page, { email: `structure-${ara.toLowerCase()}@e2e.fr`, ara, password: PASSWORD, clubName: `Club ${ara}` });
    await settleVeil(page);

    // --- L'entrée : le menu du compte mène à la page.
    await page.getByRole("button", { name: "Menu du compte" }).click();
    const entry = page.getByRole("menuitem", { name: "Structure du club" });
    await expect(entry, "le menu du compte offre « Structure du club »").toBeVisible({ timeout: 15_000 });
    await entry.click();
    await expect(page).toHaveURL(/\/structure/, { timeout: 15_000 });
    await settleVeil(page);
    await expect(page.getByRole("heading", { level: 1, name: "Structure du club" })).toBeVisible({ timeout: 20_000 });

    // --- Équipes : créer.
    await page.getByRole("tab", { name: "Équipes" }).click();
    await page.getByLabel("Nom de l'équipe").fill("SM1");
    await page.getByLabel("Catégorie").selectOption({ label: "Senior" });
    const created = writeTo(page, "POST", "/api/teams");
    await page.getByRole("button", { name: "Ajouter l'équipe" }).click();
    await created;
    await expect(teamNameField(page, "SM1"), "l'équipe créée est dans la liste").toBeVisible({ timeout: 20_000 });
    const teamId = (await listOf(page, "/api/teams")).find((t) => "SM1" === t.name)?.id as string | undefined;
    expect(teamId, "le serveur a enregistré l'équipe").toBeTruthy();

    // --- Renommer dans la ligne, puis relire après rechargement.
    const renamed = writeTo(page, "PUT", `/api/teams/${teamId}`);
    await teamNameField(page, "SM1").fill("SM2");
    await page.keyboard.press("Tab");
    await renamed;
    await page.reload();
    await settleVeil(page);
    await expect(teamNameField(page, "SM2"), "le nouveau nom est relu après rechargement").toBeVisible({ timeout: 20_000 });
    await expect(teamNameField(page, "SM1"), "l'ancien nom a disparu").toHaveCount(0);
    expect((await listOf(page, "/api/teams")).map((t) => t.name), "le serveur porte le nouveau nom").toEqual(["SM2"]);

    // --- Supprimer : la corbeille de la ligne, puis la confirmation.
    await page.getByRole("button", { name: "Supprimer l'équipe SM2" }).click();
    const dialog = page.getByRole("dialog");
    await expect(dialog).toBeVisible();
    const deleted = writeTo(page, "DELETE", `/api/teams/${teamId}`);
    await dialog.getByRole("button", { name: "Supprimer", exact: true }).click();
    await deleted;
    await expect(teamNameField(page, "SM2"), "l'équipe supprimée quitte la liste").toHaveCount(0);
    expect(await listOf(page, "/api/teams"), "le serveur n'a plus l'équipe").toEqual([]);

    // --- Personnes : créer un coach, saisir son téléphone, le relire dans la liste.
    await page.getByRole("tab", { name: "Personnes" }).click();
    await page.getByLabel("Prénom").fill("Paul");
    await page.getByLabel("Nom", { exact: true }).fill("Martin");
    const coachCreated = writeTo(page, "POST", "/api/coaches");
    await page.getByRole("button", { name: "Ajouter le coach" }).click();
    await coachCreated;
    const coachId = (await listOf(page, "/api/coaches")).find((c) => "Paul" === c.firstName)?.id as string | undefined;
    expect(coachId, "le serveur a enregistré le coach").toBeTruthy();
    const card = page.locator(`[data-coach-id="${coachId}"]`);
    await expect(card, "la carte du coach est rendue").toBeVisible({ timeout: 20_000 });
    const edit = card.getByRole("button", { name: "Éditer le coach" });
    if (await edit.isVisible()) {
      await edit.click();
    }
    const phoneWritten = writeTo(page, "PUT", `/api/coaches/${coachId}`);
    await card.getByRole("textbox", { name: "Téléphone" }).fill(PHONE);
    await page.keyboard.press("Tab");
    await phoneWritten;
    await page.reload();
    await settleVeil(page);
    await expect(page.locator(`[data-coach-id="${coachId}"]`).getByText(PHONE), "le téléphone est relu dans la liste après rechargement").toBeVisible({ timeout: 20_000 });
    const coach = (await listOf(page, "/api/coaches")).find((c) => c.id === coachId);
    expect(coach?.phone, "le serveur porte le téléphone saisi").toBe(PHONE);

    // --- Vider le téléphone : le champ effacé s'enregistre, et rien ne revient après rechargement.
    const reloadedCard = page.locator(`[data-coach-id="${coachId}"]`);
    await reloadedCard.getByRole("button", { name: "Éditer le coach" }).click();
    const phoneCleared = writeTo(page, "PUT", `/api/coaches/${coachId}`);
    await reloadedCard.getByRole("textbox", { name: "Téléphone" }).fill("");
    await page.keyboard.press("Tab");
    await phoneCleared;
    await page.reload();
    await settleVeil(page);
    await expect(page.locator(`[data-coach-id="${coachId}"]`), "la carte du coach est rendue après rechargement").toBeVisible({ timeout: 20_000 });
    await expect(page.locator(`[data-coach-id="${coachId}"]`).getByText(PHONE), "le téléphone vidé ne revient pas après rechargement").toHaveCount(0);
    const cleared = (await listOf(page, "/api/coaches")).find((c) => c.id === coachId);
    expect(cleared?.phone ?? null, "le serveur n'a plus de téléphone pour ce coach").toBeNull();
  } finally {
    await page.request.delete("/api/me", { data: { password: PASSWORD } }).catch(() => undefined);
  }
});
