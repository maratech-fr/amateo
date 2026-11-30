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
