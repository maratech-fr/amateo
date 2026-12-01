import { render, screen } from "@testing-library/react";
import { MemoryRouter } from "react-router";
import { beforeEach, describe, expect, it, vi } from "vitest";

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
const query = () => (failing ? { data: undefined, isError: true, refetch: vi.fn() } : { data: [], isError: false, refetch: vi.fn() });

vi.mock("@/shared/structure/teams", () => ({ useTeams: () => query() }));
vi.mock("@/shared/structure/venues", () => ({ useVenues: () => query() }));
vi.mock("@/shared/structure/coaches", () => ({ useCoaches: () => query() }));
vi.mock("./TeamsEditor", () => ({ TeamsEditor: () => <p>ÉDITEUR ÉQUIPES</p> }));
vi.mock("./VenueIdentityEditor", () => ({ VenueIdentityEditor: () => <p>ÉDITEUR GYMNASES</p> }));
vi.mock("./PeopleEditor", () => ({ PeopleEditor: () => <p>ÉDITEUR PERSONNES</p> }));
// PageHeader tire le canal feedback, ReadOnlyNotice la session : hors du sujet, réduits à l'inerte.
vi.mock("@/shared/components/ui/page-header", () => ({ PageHeader: ({ title }: { title: string }) => <h1>{title}</h1> }));
vi.mock("@/shared/session/ReadOnlyNotice", () => ({ ReadOnlyNotice: () => null }));

/** La saison de travail lue par l'écran (`/api/me`, `seasons[]`) ; par défaut la saison en cours. */
type WorkingSeason = { id: string; name: string; startDate: string; endDate: string; isCurrent: boolean; isReadonly: boolean; contactsCleared: boolean };
const CURRENT: WorkingSeason = { id: "s-2027", name: "2027-2028", startDate: "2027-07-15", endDate: "2028-07-14", isCurrent: true, isReadonly: false, contactsCleared: false };
let workingSeason: WorkingSeason = CURRENT;
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<object>()),
  useWorkingSeason: () => workingSeason,
  useCanManage: () => true,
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
