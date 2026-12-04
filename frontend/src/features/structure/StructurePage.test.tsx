import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter, Route, Routes } from "react-router";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { WIZARD_TEXTS } from "@/features/wizard/texts";

import { StructurePage } from "./StructurePage";
import { STRUCTURE_TEXTS } from "./texts";

/**
 * Promesse (lot 6, PR 6, ligne 23 du plan) : sur « Structure du club », une liste d'équipes, de gymnases ou de
 * personnes qui n'a pas pu se lire s'affiche comme un échec à réessayer, jamais comme un club vide. La garde statique
 * `src/test/readStateGuard.test.ts` ne voit que la présence du patron dans `StructurePage.tsx` : un échec court-circuité
 * (`readState` lu mais la branche « failed » jamais prise) la laisse verte. Ce test voit le rendu ; les éditeurs sont
 * réduits à un marqueur, seul compte ce que la page décide de monter.
 */

let failing = false;
/** Gymnases servis à l'onglet Gymnases (vide par défaut) : T18 en pose deux pour faire paraître les trajets. */
let venuesData: Array<{ id: string; name: string }> = [];
const query = (data: unknown[] = []) => (failing ? { data: undefined, isError: true, refetch: vi.fn() } : { data, isError: false, refetch: vi.fn() });

vi.mock("@/shared/structure/teams", () => ({ useTeams: () => query() }));
vi.mock("@/shared/structure/venues", () => ({ useVenues: () => query(venuesData) }));
vi.mock("@/shared/structure/coaches", () => ({ useCoaches: () => query() }));
vi.mock("./TeamsEditor", () => ({ TeamsEditor: () => <p>ÉDITEUR ÉQUIPES</p> }));
vi.mock("./VenueIdentityEditor", () => ({ VenueIdentityEditor: () => <p>ÉDITEUR GYMNASES</p> }));
vi.mock("./PeopleEditor", () => ({ PeopleEditor: () => <p>ÉDITEUR PERSONNES</p> }));
// PageHeader tire le canal feedback, ReadOnlyNotice la session : hors du sujet, réduits à l'inerte.
vi.mock("@/shared/components/ui/page-header", () => ({ PageHeader: ({ title }: { title: string }) => <h1>{title}</h1> }));
vi.mock("@/shared/session/ReadOnlyNotice", () => ({ ReadOnlyNotice: () => null }));
// La matrice des trajets (inchangée, `TravelMatrixModal`) réduite à un marqueur : seul compte que l'onglet l'ouvre.
vi.mock("@/features/wizard/steps/TravelMatrixModal", () => ({
  TravelMatrixModal: ({ onClose }: { onClose: () => void }) => (
    <div role="dialog" aria-label="MATRICE DES TRAJETS">
      <button type="button" onClick={onClose}>
        FERMER
      </button>
    </div>
  ),
}));

/** Ce que rend `useStructureReadiness` (contrat du plan §5) — son calcul est prouvé par `useStructureReadiness.test.tsx`. */
type Readiness = {
  ready: boolean;
  isLoading: boolean;
  counts: { teams: number; venues: number; coaches: number };
  missing: Array<"team" | "venue" | "coach">;
  teamsWithoutMainCoach: string[];
};
const READY: Readiness = { ready: true, isLoading: false, counts: { teams: 12, venues: 2, coaches: 9 }, missing: [], teamsWithoutMainCoach: [] };
let readiness: Readiness = READY;
vi.mock("./useStructureReadiness", () => ({ useStructureReadiness: () => readiness }));
/** Le club a-t-il déjà généré (`me.seasonPlan.hasFinishedVersion`) ? Vrai par défaut : le récapitulatif n'apparaît pas
 *  dans les promesses d'avant le lot 11. */
let hasFinishedVersion = true;

/** La saison de travail lue par l'écran (`/api/me`, `seasons[]`) ; par défaut la saison en cours. */
type WorkingSeason = { id: string; name: string; startDate: string; endDate: string; isCurrent: boolean; isReadonly: boolean; contactsCleared: boolean };
const CURRENT: WorkingSeason = { id: "s-2027", name: "2027-2028", startDate: "2027-07-15", endDate: "2028-07-14", isCurrent: true, isReadonly: false, contactsCleared: false };
let workingSeason: WorkingSeason = CURRENT;
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<object>()),
  useWorkingSeason: () => workingSeason,
  useCanManage: () => true,
  useMe: () => ({
    data: { membershipStatus: "active", seasonPlan: { id: "p1", name: "Planning", chosenScheduleId: hasFinishedVersion ? "v1" : null, hasFinishedVersion } },
    isLoading: false,
    isError: false,
    refetch: vi.fn(),
  }),
}));

const TABS = [
  { onglet: "equipes", error: STRUCTURE_TEXTS.teamsLoadError, editor: "ÉDITEUR ÉQUIPES" },
  { onglet: "gymnases", error: STRUCTURE_TEXTS.venuesLoadError, editor: "ÉDITEUR GYMNASES" },
  { onglet: "personnes", error: STRUCTURE_TEXTS.peopleLoadError, editor: "ÉDITEUR PERSONNES" },
];

function renderAt(onglet: string) {
  return render(
    <MemoryRouter initialEntries={[`/structure?onglet=${onglet}`]}>
      <StructurePage />
    </MemoryRouter>,
  );
}

beforeEach(() => {
  venuesData = [];
  readiness = READY;
  hasFinishedVersion = true;
});

describe("StructurePage — un échec de lecture n'est jamais une liste vide", () => {
  beforeEach(() => {
    failing = false;
    workingSeason = CURRENT;
  });

  it.each(TABS)("onglet $onglet : la lecture échoue → l'échec se dit, l'éditeur n'est pas monté", ({ onglet, error, editor }) => {
    failing = true;
    renderAt(onglet);
    expect(screen.getByText(error)).toBeInTheDocument();
    expect(screen.queryByText(editor)).not.toBeInTheDocument();
  });

  it.each(TABS)("onglet $onglet : la lecture répond, même vide → l'éditeur est monté (témoin)", ({ onglet, error, editor }) => {
    renderAt(onglet);
    expect(screen.getByText(editor)).toBeInTheDocument();
    expect(screen.queryByText(error)).not.toBeInTheDocument();
  });
});

/**
 * Promesse (lot 6, PR 7c, annexe 2 C7) : sur « Structure du club » d'une saison quittée, le bandeau dit que les
 * téléphones, les e-mails et les adresses ne sont plus conservés — une fois l'effacement FAIT seulement (`/api/me`,
 * `seasons[].contactsCleared`), jamais avant (jour 10), jamais dans la saison en cours. Le serveur qui pose le drapeau :
 * `features/une-saison-quittee-ne-garde-que-les-noms.feature` (dernière étape).
 */
describe("StructurePage — la saison quittée se dit vidée une fois l'effacement fait", () => {
  const QUITTED: WorkingSeason = { id: "s-2026", name: "2026-2027", startDate: "2026-07-15", endDate: "2027-07-14", isCurrent: false, isReadonly: true, contactsCleared: true };

  beforeEach(() => {
    failing = false;
    workingSeason = CURRENT;
  });

  it.each(TABS)("onglet $onglet : saison quittée et vidée → le bandeau le dit", ({ onglet }) => {
    workingSeason = QUITTED;
    renderAt(onglet);
    expect(STRUCTURE_TEXTS.quittedSeasonNotice).toEqual(expect.any(String));
    expect(screen.getByRole("status")).toHaveTextContent(STRUCTURE_TEXTS.quittedSeasonNotice);
  });

  it("saison quittée pas encore vidée (jour 10) → aucun bandeau", () => {
    workingSeason = { ...QUITTED, contactsCleared: false };
    renderAt("personnes");
    expect(screen.queryByRole("status")).not.toBeInTheDocument();
    expect(screen.getByText("ÉDITEUR PERSONNES")).toBeInTheDocument();
  });

  // Le drapeau seul ne suffit pas : une démonstration à une date simulée ANTÉRIEURE à la vraie peut lire comme
  // « en cours » une saison que la tâche de nuit (à la vraie date) a déjà vidée ; le bandeau ne parle que d'une saison quittée.
  it("saison en cours, même portant le drapeau → aucun bandeau", () => {
    workingSeason = { ...CURRENT, contactsCleared: true };
    renderAt("personnes");
    expect(screen.queryByRole("status")).not.toBeInTheDocument();
  });
});

/** Une clé de texte du récapitulatif : absente, elle vaudrait `undefined` et un `getByRole({ name: undefined })` passerait à tort. */
function text<K extends string>(key: K): string {
  const value = (STRUCTURE_TEXTS as Record<string, unknown>)[key];
  expect(value, `STRUCTURE_TEXTS.${key}`).toEqual(expect.any(String));
  return value as string;
}
/** Une clé-fonction de texte (compteur, signalement) : même filet. */
function textFn<A extends unknown[]>(key: string): (...args: A) => string {
  const value = (STRUCTURE_TEXTS as Record<string, unknown>)[key];
  expect(value, `STRUCTURE_TEXTS.${key}`).toEqual(expect.any(Function));
  return value as (...args: A) => string;
}

function renderWithWizard(onglet: string) {
  return render(
    <MemoryRouter initialEntries={[`/structure?onglet=${onglet}`]}>
      <Routes>
        <Route path="/structure" element={<StructurePage />} />
        <Route path="/wizard" element={<p>WIZARD</p>} />
      </Routes>
    </MemoryRouter>,
  );
}

/**
 * Promesse (lot 11, PR 3, T15) : tant que le club n'a jamais généré, « Structure du club » porte le récapitulatif de sa
 * structure — les compteurs, chaque manque qui bloque, les équipes sans coach principal nommées (sans bloquer) — et le
 * passage au planning de saison n'est ouvert que quand rien ne manque. Le club qui a généré ne le voit plus.
 * Le calcul (doublé ici) est prouvé par `useStructureReadiness.test.tsx` ; le renvoi d'atterrissage par `app/AuthGuard.test.tsx`.
 * Libellés et placement : captures (`switch`), plan §7.
 */
describe("StructurePage — le récapitulatif de la structure (club en accueil)", () => {
  beforeEach(() => {
    failing = false;
    workingSeason = CURRENT;
    hasFinishedVersion = false;
  });

  it("club jamais généré : le récapitulatif est là, titré", () => {
    renderAt("equipes");
    expect(screen.getByRole("heading", { name: text("recapTitle") })).toBeInTheDocument();
  });

  it("club qui a généré : aucun récapitulatif", () => {
    hasFinishedVersion = true;
    renderAt("equipes");
    expect(screen.queryByRole("heading", { name: text("recapTitle") })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: text("recapGoToSeasonPlan") })).not.toBeInTheDocument();
  });

  it.each([
    [0, 0, 0],
    [1, 1, 1],
    [12, 2, 9],
  ])("compteurs %i équipe(s) · %i gymnase(s) · %i coach(s) : chacun se lit", (teams, venues, coaches) => {
    readiness = { ...READY, counts: { teams, venues, coaches } };
    renderAt("equipes");
    expect(screen.getByText(textFn<[number]>("recapTeams")(teams))).toBeInTheDocument();
    expect(screen.getByText(textFn<[number]>("recapVenues")(venues))).toBeInTheDocument();
    expect(screen.getByText(textFn<[number]>("recapCoaches")(coaches))).toBeInTheDocument();
  });

  it.each([
    ["team", "recapMissingTeam"],
    ["venue", "recapMissingVenue"],
    ["coach", "recapMissingCoach"],
  ] as const)("il manque « %s » : ce manque, et lui seul, se dit", (missing, key) => {
    readiness = { ...READY, ready: false, missing: [missing] };
    renderAt("equipes");
    expect(screen.getByText(text(key))).toBeInTheDocument();
    for (const other of (["recapMissingTeam", "recapMissingVenue", "recapMissingCoach"] as const).filter((k) => k !== key)) {
      expect(screen.queryByText(text(other))).not.toBeInTheDocument();
    }
  });

  it("équipes sans coach principal : nommées, et le passage reste ouvert (signalement non bloquant)", () => {
    readiness = { ...READY, teamsWithoutMainCoach: ["U13F1", "U15M2", "SF2"] };
    renderAt("equipes");
    expect(screen.getByText(textFn<[readonly string[]]>("recapTeamsWithoutMainCoach")(["U13F1", "U15M2", "SF2"]))).toBeInTheDocument();
    expect(screen.getByRole("button", { name: text("recapGoToSeasonPlan") })).toBeEnabled();
  });

  it("aucune équipe sans coach principal : aucun signalement (témoin)", () => {
    renderAt("equipes");
    expect(screen.queryByText(textFn<[readonly string[]]>("recapTeamsWithoutMainCoach")(["U13F1"]))).not.toBeInTheDocument();
  });

  it("il manque quelque chose : « Passer au planning de saison » est inerte, un clic reste sur la structure", async () => {
    readiness = { ...READY, ready: false, counts: { teams: 0, venues: 2, coaches: 9 }, missing: ["team"] };
    renderWithWizard("equipes");
    const go = screen.getByRole("button", { name: text("recapGoToSeasonPlan") });
    expect(go.hasAttribute("disabled") || "true" === go.getAttribute("aria-disabled")).toBe(true);
    await userEvent.click(go);
    expect(screen.queryByText("WIZARD")).not.toBeInTheDocument();
  });

  it("rien ne manque : « Passer au planning de saison » mène au Wizard", async () => {
    renderWithWizard("equipes");
    await userEvent.click(screen.getByRole("button", { name: text("recapGoToSeasonPlan") }));
    expect(screen.getByText("WIZARD")).toBeInTheDocument();
  });
});

/**
 * Promesse (lot 11, PR 3, T18) : les trajets entre gymnases se règlent dans l'onglet Gymnases de « Structure du club »,
 * dès qu'il y a deux gymnases — le bouton ouvre la matrice des trajets (inchangée). Le pied du Wizard ne le porte plus :
 * `features/wizard/steps/VenuesStep.test.tsx` (jumeau, l'autre bout du déplacement).
 */
describe("StructurePage — onglet Gymnases : les trajets entre gymnases (T18)", () => {
  beforeEach(() => {
    failing = false;
    workingSeason = CURRENT;
  });

  it("deux gymnases : « Trajets entre gymnases » ouvre la matrice des trajets", async () => {
    venuesData = [
      { id: "v1", name: "Gymnase Nord" },
      { id: "v2", name: "Gymnase Sud" },
    ];
    renderAt("gymnases");
    expect(screen.queryByRole("dialog", { name: "MATRICE DES TRAJETS" })).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: WIZARD_TEXTS.venueTravelButton }));
    expect(screen.getByRole("dialog", { name: "MATRICE DES TRAJETS" })).toBeInTheDocument();
  });

  it("un seul gymnase : pas de trajets à régler, pas de bouton", () => {
    venuesData = [{ id: "v1", name: "Gymnase Nord" }];
    renderAt("gymnases");
    expect(screen.queryByRole("button", { name: WIZARD_TEXTS.venueTravelButton })).not.toBeInTheDocument();
  });
});
