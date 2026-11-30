import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { HTTPError } from "ky";
import { beforeEach, describe, expect, it, vi } from "vitest";

import type { TeamImportAnalysis, TeamImportResult } from "../api";

// On mocke la SEULE couture réseau (la ky `api`) — les fonctions d'API, les hooks de
// mutation ET `errorMessage` restent RÉELS : c'est la PROD qu'on éprouve, pas un double.
const post = vi.hoisted(() => vi.fn());
vi.mock("@/shared/api/client", () => ({
  api: { get: vi.fn(), post, put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));

import { api } from "@/shared/api/client";
import { teamsKey } from "@/shared/structure/teams";

import { TeamsImportModal } from "./TeamsImportModal";

/**
 * Le catalogue des rangs, au format EXACT de l'API (`priority_tiers`, JSON-LD
 * `member`) — la modale le lit (`usePriorityTiers`) pour peupler la colonne Rang.
 */
const TIERS = [
  { id: 1, label: "S", name: "Elite", color: null },
  { id: 2, label: "A", name: "Régional+", color: null },
  { id: 3, label: "B", name: "Régional", color: null },
  { id: 4, label: "C", name: "Départemental", color: null },
  { id: 5, label: "D", name: "Loisir", color: null },
];

/** Un HTTPError réel + son `.data` (ky 2.x expose le corps parsé ainsi — cf. errorMessage). */
function httpError(status: number, body?: unknown): HTTPError {
  const response = new Response(body === undefined ? null : JSON.stringify(body), {
    status,
    headers: { "content-type": "application/json" },
  });
  const error = new HTTPError(response, new Request("http://t/api/clubs/club-1/import-teams"), {} as never);
  (error as unknown as { data?: unknown }).data = body;
  return error;
}

const xlsx = (): File =>
  new File(["some xlsx bytes"], "equipes.xlsx", {
    type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  });

/** Route `api.post(...).json()` par le chemin : /analyze → analyse, sinon import. */
function wireApi(opts: {
  analysis?: TeamImportAnalysis | (() => Promise<never>);
  result?: TeamImportResult | (() => Promise<never>);
}): void {
  post.mockImplementation((path: string) => ({
    json: () => {
      const isAnalyze = path.endsWith("/analyze");
      const value = isAnalyze ? opts.analysis : opts.result;
      if (typeof value === "function") {
        return value();
      }
      return Promise.resolve(value);
    },
  }));
}

function renderModal() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  const invalidateSpy = vi.spyOn(queryClient, "invalidateQueries");
  const onClose = vi.fn();
  const utils = render(
    <QueryClientProvider client={queryClient}>
      <TeamsImportModal clubId="club-1" seasonId="season-1" onClose={onClose} />
    </QueryClientProvider>,
  );
  return { ...utils, invalidateSpy, onClose };
}

// Le back sert désormais un rang + un genre suggérés par ligne (#4) : le mock les
// porte TOUS, au format EXACT de l'API, sans quoi il divergerait du contrat servi
// (garde `FrontMockDateFormatMatchesContractTest` / règle « le mock envoie ce que
// l'API envoie »). `suggestedGender` est "M" | "F" | "MIXTE" | null.
const THREE_ROWS: TeamImportAnalysis = {
  rows: [
    { row: 3, name: "SM1", category: "Seniors", number: "1", alreadyPresent: false, suggestedTierId: 1, suggestedGender: "M", suggestedCtc: false },
    { row: 4, name: "SF1", category: "Seniors", number: "2", alreadyPresent: true, suggestedTierId: 2, suggestedGender: "F", suggestedCtc: false },
    { row: 5, name: "SM2", category: "Seniors", number: "3", alreadyPresent: false, suggestedTierId: 3, suggestedGender: "M", suggestedCtc: false },
  ],
  errors: [],
  total: 3,
};

/**
 * Chantier D — deux lignes dont une PORTE l'entente dans son libellé (« CTC »), l'autre
 * pas. Le back sert `suggestedCtc` par ligne (miroir `FfbbExcelImporter::analyze`) ; la
 * modale en pré-coche la case « Entente (CTC) », décochable, et l'envoie dans `overrides`.
 */
const CTC_ROWS: TeamImportAnalysis = {
  rows: [
    { row: 2, name: "U15F CTC RILLIEUX", category: "U15", number: "1", alreadyPresent: false, suggestedTierId: 2, suggestedGender: "F", suggestedCtc: true },
    { row: 3, name: "SM1", category: "Seniors", number: "1", alreadyPresent: false, suggestedTierId: 1, suggestedGender: "M", suggestedCtc: false },
  ],
  errors: [],
  total: 2,
};

/** Dépose un fichier et attend que l'écran de sélection soit rendu. */
async function deposit(user: ReturnType<typeof userEvent.setup>): Promise<void> {
  await user.upload(screen.getByLabelText("Fichier FBI (.xlsx)"), xlsx());
  await screen.findByRole("checkbox", { name: /^SM1/ });
}

describe("TeamsImportModal", () => {
  beforeEach(() => {
    post.mockReset();
    // La modale lit le catalogue des rangs via `usePriorityTiers` (GET priority_tiers) :
    // toujours câblé, au format JSON-LD réel, pour tous les tests.
    vi.mocked(api.get).mockReset();
    vi.mocked(api.get).mockImplementation(
      (path) =>
        ({
          json: () => Promise.resolve(String(path).startsWith("priority_tiers") ? { member: TIERS } : { member: [] }),
        }) as never,
    );
  });

  it("dépose le fichier → analyse appelée avec un FormData file + seasonId, puis les lignes s'affichent", async () => {
    wireApi({ analysis: THREE_ROWS });
    const user = userEvent.setup();
    renderModal();

    await deposit(user);

    const call = post.mock.calls.find((c) => String(c[0]).endsWith("/import-teams/analyze"));
    expect(call, "analyze doit avoir été POSTé").toBeTruthy();
    expect(call?.[0]).toBe("clubs/club-1/import-teams/analyze");
    const form = (call?.[1] as { body: FormData }).body;
    expect(form).toBeInstanceOf(FormData);
    expect(form.get("seasonId")).toBe("season-1");
    expect((form.get("file") as File).name).toBe("equipes.xlsx");

    expect(screen.getByRole("checkbox", { name: /^SM1/ })).toBeInTheDocument();
    expect(screen.getByRole("checkbox", { name: /^SF1/ })).toBeInTheDocument();
    expect(screen.getByRole("checkbox", { name: /^SM2/ })).toBeInTheDocument();
  });

  it("décoche par défaut les équipes déjà présentes, mais les laisse cochables", async () => {
    wireApi({ analysis: THREE_ROWS });
    const user = userEvent.setup();
    renderModal();
    await deposit(user);

    // SM1/SM2 (nouvelles) cochées ; SF1 (déjà présente) décochée.
    expect(screen.getByRole("checkbox", { name: /^SM1/ })).toBeChecked();
    expect(screen.getByRole("checkbox", { name: /^SM2/ })).toBeChecked();
    const sf1 = screen.getByRole("checkbox", { name: /^SF1/ });
    expect(sf1).not.toBeChecked();
    // Le marqueur est du TEXTE (jamais couleur seule), lu dans le nom de la case.
    expect(sf1).toHaveAccessibleName(/déjà présente/);

    // …mais cochable à la main.
    await user.click(sf1);
    expect(sf1).toBeChecked();
  });

  it("l'import envoie EXACTEMENT les lignes cochées, et le bouton porte le compte vivant", async () => {
    wireApi({ analysis: THREE_ROWS, result: { message: "ok", created: 2, skipped: 0, errors: [] } });
    const user = userEvent.setup();
    renderModal();
    await deposit(user);

    // Défaut {3,5} → on retire SM2 (5). Reste {3}.
    await user.click(screen.getByRole("checkbox", { name: /^SM2/ }));
    expect(screen.getByRole("button", { name: "Importer 1 équipe" })).toBeEnabled();

    await user.click(screen.getByRole("button", { name: "Importer 1 équipe" }));

    const call = post.mock.calls.find((c) => String(c[0]) === "clubs/club-1/import-teams");
    expect(call, "import doit avoir été POSTé").toBeTruthy();
    const form = (call?.[1] as { body: FormData }).body;
    expect(form.get("seasonId")).toBe("season-1");
    expect(form.get("rows")).toBe("[3]");
  });

  it("désarme le bouton d'import quand aucune ligne n'est cochée", async () => {
    wireApi({ analysis: THREE_ROWS });
    const user = userEvent.setup();
    renderModal();
    await deposit(user);

    // On décoche les deux seules cochées par défaut (SF1 est déjà décochée) → compte 0.
    await user.click(screen.getByRole("checkbox", { name: /^SM1/ }));
    await user.click(screen.getByRole("checkbox", { name: /^SM2/ }));
    expect(screen.getByRole("button", { name: "Importer 0 équipe" })).toBeDisabled();
  });

  it("affiche le rapport « N créées · M ignorées » et les erreurs 200 du serveur", async () => {
    wireApi({
      analysis: THREE_ROWS,
      result: { message: "ok", created: 13, skipped: 2, errors: ["Ligne 9 : catégorie inconnue."] },
    });
    const user = userEvent.setup();
    renderModal();
    await deposit(user);

    await user.click(screen.getByRole("button", { name: /^Importer/ }));

    expect(await screen.findByText(/13 équipes créées/)).toBeInTheDocument();
    expect(screen.getByText(/2 ignorées/)).toBeInTheDocument();
    expect(screen.getByText("Ligne 9 : catégorie inconnue.")).toBeInTheDocument();
    // La phrase de suite (complétion manuelle) est là.
    expect(screen.getByText(/Complétez maintenant chaque équipe/)).toBeInTheDocument();
  });

  it("invalide teams ET sport_categories après un import réussi", async () => {
    wireApi({ analysis: THREE_ROWS, result: { message: "ok", created: 2, skipped: 0, errors: [] } });
    const user = userEvent.setup();
    const { invalidateSpy } = renderModal();
    await deposit(user);

    await user.click(screen.getByRole("button", { name: /^Importer/ }));
    await screen.findByText(/équipes? créées?/);

    const keys = invalidateSpy.mock.calls.map((c) => JSON.stringify((c[0] as { queryKey: unknown }).queryKey));
    expect(keys).toContain(JSON.stringify(teamsKey));
    expect(keys).toContain(JSON.stringify(["sport_categories"]));
  });

  it.each([
    [413, "Fichier trop volumineux (max 2 Mo).", /trop volumineux/i],
    [422, "Ce fichier appartient à un autre club.", /autre club/i],
    [429, "Trop d'imports — réessayez plus tard.", /trop d'imports/i],
  ])("affiche tel quel le message serveur d'un %i, dans un encart d'alerte", async (status, serverMsg, expected) => {
    wireApi({ analysis: () => Promise.reject(httpError(status, { error: serverMsg })) });
    const user = userEvent.setup();
    renderModal();

    await user.upload(screen.getByLabelText("Fichier FBI (.xlsx)"), xlsx());

    const alert = await screen.findByRole("alert");
    expect(alert).toHaveTextContent(expected);
  });

  it("traduit une panne réseau en « Problème de connexion »", async () => {
    wireApi({ analysis: () => Promise.reject(new TypeError("Failed to fetch")) });
    const user = userEvent.setup();
    renderModal();

    await user.upload(screen.getByLabelText("Fichier FBI (.xlsx)"), xlsx());

    expect(await screen.findByRole("alert")).toHaveTextContent(/problème de connexion/i);
  });

  it("se ferme par « Fermer »", async () => {
    wireApi({ analysis: THREE_ROWS });
    const user = userEvent.setup();
    const { onClose } = renderModal();

    // La primitive Modal porte aussi une croix « Fermer » (aria-label) : on cible le
    // bouton TEXTE du pied (le seul dont le contenu vaut « Fermer »).
    const footerClose = screen.getAllByRole("button", { name: "Fermer" }).find((b) => "Fermer" === b.textContent?.trim());
    await user.click(footerClose as HTMLElement);
    expect(onClose).toHaveBeenCalledOnce();
  });

  // --- #4 : deux colonnes éditables Rang + Genre, pré-remplies par le back, envoyées dans `overrides` ---

  /** Les overrides envoyés, décodés et indexés par numéro de ligne Excel. */
  function sentOverrides(): Record<number, { row: number; tierId: number; gender: string | null; ctc: boolean }> {
    const call = post.mock.calls.find((c) => String(c[0]) === "clubs/club-1/import-teams");
    expect(call, "import doit avoir été POSTé").toBeTruthy();
    const raw = (call?.[1] as { body: FormData }).body.get("overrides");
    expect(typeof raw, "le champ multipart « overrides » doit être envoyé").toBe("string");
    const list = JSON.parse(String(raw)) as { row: number; tierId: number; gender: string | null; ctc: boolean }[];
    return Object.fromEntries(list.map((o) => [o.row, o]));
  }

  it("pré-remplit Rang et Genre depuis le back et envoie un override par ligne COCHÉE", async () => {
    wireApi({ analysis: THREE_ROWS, result: { message: "ok", created: 2, skipped: 0, errors: [] } });
    const user = userEvent.setup();
    renderModal();
    await deposit(user);

    // On n'édite RIEN : le défaut part tel que le back l'a suggéré. Cochées par défaut :
    // SM1 (row 3) et SM2 (row 5) ; SF1 (row 4) est déjà présente → décochée → pas d'override.
    await user.click(screen.getByRole("button", { name: /^Importer/ }));

    const overrides = sentOverrides();
    expect(overrides[3]).toEqual({ row: 3, tierId: 1, gender: "M", ctc: false });
    expect(overrides[5]).toEqual({ row: 5, tierId: 3, gender: "M", ctc: false });
    expect(overrides[4], "une ligne décochée ne part jamais dans overrides").toBeUndefined();
  });

  it("une édition du rang d'une ligne part dans overrides (Select « Rang de … »)", async () => {
    wireApi({ analysis: THREE_ROWS, result: { message: "ok", created: 2, skipped: 0, errors: [] } });
    const user = userEvent.setup();
    renderModal();
    await deposit(user);

    // Contrat : colonne Rang = `Select` natif (role combobox) au nom accessible
    // contextualisé « Rang de SM1 », options = valeurs des rangs (id en string).
    // On remplace le rang suggéré S (1) par C (4).
    await user.selectOptions(screen.getByRole("combobox", { name: "Rang de SM1" }), "4");
    await user.click(screen.getByRole("button", { name: /^Importer/ }));

    expect(sentOverrides()[3]).toEqual({ row: 3, tierId: 4, gender: "M", ctc: false });
  });

  // --- Chantier D : case « Entente (CTC) » par ligne, pré-cochée depuis le back, décochable, envoyée ---

  it("pré-coche la case « Entente (CTC) » depuis la suggestion du serveur et l'envoie dans overrides", async () => {
    // Promesse : l'entente suggérée par le serveur (`suggestedCtc`) arrive pré-cochée ;
    // une ligne sans marqueur arrive décochée. L'état part dans `overrides.ctc`.
    wireApi({ analysis: CTC_ROWS, result: { message: "ok", created: 2, skipped: 0, errors: [] } });
    const user = userEvent.setup();
    renderModal();
    await user.upload(screen.getByLabelText("Fichier FBI (.xlsx)"), xlsx());
    await screen.findByRole("button", { name: /^Importer/ });

    // Nom accessible CONTEXTUALISÉ (A11Y-28) : « Entente (CTC) pour <équipe> ».
    expect(screen.getByRole("checkbox", { name: "Entente (CTC) pour U15F CTC RILLIEUX" })).toBeChecked();
    expect(screen.getByRole("checkbox", { name: "Entente (CTC) pour SM1" })).not.toBeChecked();

    await user.click(screen.getByRole("button", { name: /^Importer/ }));

    const overrides = sentOverrides();
    expect(overrides[2]?.ctc, "l'équipe suggérée en entente part ctc:true").toBe(true);
    expect(overrides[3]?.ctc, "l'équipe sans marqueur part ctc:false").toBe(false);
  });

  it("la case « Entente (CTC) » est décochable — l'override part ctc:false même si le nom contient CTC", async () => {
    // Abus « jamais d'office », côté écran : décocher l'entente d'une équipe dont le nom
    // porte « CTC » envoie ctc:false — l'entente reste une DÉCISION, jamais imposée.
    wireApi({ analysis: CTC_ROWS, result: { message: "ok", created: 2, skipped: 0, errors: [] } });
    const user = userEvent.setup();
    renderModal();
    await user.upload(screen.getByLabelText("Fichier FBI (.xlsx)"), xlsx());
    await screen.findByRole("button", { name: /^Importer/ });

    const ctc = screen.getByRole("checkbox", { name: "Entente (CTC) pour U15F CTC RILLIEUX" });
    await user.click(ctc);
    expect(ctc).not.toBeChecked();

    await user.click(screen.getByRole("button", { name: /^Importer/ }));

    expect(sentOverrides()[2]?.ctc, "l'entente décochée part ctc:false").toBe(false);
  });

  // --- Refonte PR2 (§0 point 1 AMENDÉ) : genre OBLIGATOIRE à l'import FBI (« plus MIXTE ») ---
  // Une équipe dont le serveur n'a lu AUCUN genre (`suggestedGender: null`) arrive avec un menu
  // Genre VIDE qu'il faut trancher : « À choisir » + ⚠, `aria-invalid`, « Importer » désarmé AVEC sa
  // raison comptée (« 1 équipe sans genre »). Option A — TANK écrit ROUGE, NEO implémente.

  /** Une analyse d'une seule équipe SANS genre lisible (le serveur rend `suggestedGender: null`). */
  const ONE_ROW_NO_GENDER: TeamImportAnalysis = {
    rows: [{ row: 2, name: "Loisir Détente", category: "Loisir", number: "1", alreadyPresent: false, suggestedTierId: 5, suggestedGender: null, suggestedCtc: false }],
    errors: [],
    total: 1,
  };

  it("genre obligatoire — une équipe cochée SANS genre désarme « Importer » avec sa raison, et le menu Genre est « À choisir » + aria-invalid", async () => {
    wireApi({ analysis: ONE_ROW_NO_GENDER });
    const user = userEvent.setup();
    renderModal();
    await user.upload(screen.getByLabelText("Fichier FBI (.xlsx)"), xlsx());
    await screen.findByRole("checkbox", { name: /^Loisir Détente/ });

    // La ligne est cochée (neuve) MAIS sans genre : « Importer » est désactivé, et la raison se lit EN CLAIR à
    // côté du bouton, pas seulement au lecteur d'écran (exception A11Y-30 : raison visible, pas de `disabledReason`).
    const importBtn = screen.getByRole("button", { name: /^Importer/ });
    expect(importBtn).toBeDisabled();
    const reason = screen.getByText("1 équipe sans genre — choisissez-le pour importer");
    expect(reason, "la raison est du texte visible").not.toHaveClass("sr-only");
    expect(reason).toHaveClass("text-warning");

    // Le menu Genre : option vide « À choisir » (plus « — »), valeur vide, et signalé invalide.
    const gender = screen.getByRole("combobox", { name: "Genre de Loisir Détente" });
    expect(gender).toHaveValue("");
    expect(gender, "un genre manquant est signalé invalide (aria-invalid)").toBeInvalid();
    expect(within(gender).getByRole("option", { name: "À choisir" }), "l'option vide porte « À choisir », jamais « — »").toBeInTheDocument();
  });

  it("genre obligatoire — choisir un genre lève l'invalidité, réarme « Importer » et part dans overrides", async () => {
    wireApi({ analysis: ONE_ROW_NO_GENDER, result: { message: "ok", created: 1, skipped: 0, errors: [] } });
    const user = userEvent.setup();
    renderModal();
    await user.upload(screen.getByLabelText("Fichier FBI (.xlsx)"), xlsx());
    await screen.findByRole("checkbox", { name: /^Loisir Détente/ });

    const gender = screen.getByRole("combobox", { name: "Genre de Loisir Détente" });
    await user.selectOptions(gender, "F");
    expect(gender).toBeValid();

    const importBtn = screen.getByRole("button", { name: /^Importer/ });
    expect(importBtn).toBeEnabled();
    expect(screen.queryByText(/sans genre/i), "le genre choisi fait disparaître la raison").toBeNull();

    await user.click(importBtn);
    expect(sentOverrides()[2]?.gender, "le genre tranché part dans l'override").toBe("F");
  });
});
