import { screen, waitFor } from "@testing-library/react";
import type { ReactElement } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { useWizardStore } from "@/features/wizard/store";
import { CoachesStep } from "@/features/wizard/steps/CoachesStep";
import { TeamsStep } from "@/features/wizard/steps/TeamsStep";
import { VenuesStep } from "@/features/wizard/steps/VenuesStep";
import { renderWithProviders } from "@/test/utils";

import { StructurePage } from "./StructurePage";

/**
 * Promesse (lot 6, PR 7c, contrôle visuel) : sur « Structure du club » d'une saison ARCHIVÉE (saison quittée,
 * `isReadonly`), un gestionnaire n'a aucun geste d'écriture — exactement comme un Membre : les trois onglets lui offrent
 * les mêmes contrôles actifs qu'à un Membre, et pas un de plus. Le serveur refuse déjà l'écriture dans une saison
 * archivée ; l'écran ne propose pas un geste voué à l'échec. Même promesse dans le Wizard du planning de saison, qui
 * monte les mêmes éditeurs (étapes Équipes, Gymnases avec sa grille, Coachs).
 *
 * Les éditeurs sont les VRAIS (`TeamsEditor`, `VenueIdentityEditor`, `PeopleEditor`), servis par le client HTTP simulé : une
 * équipe, un gymnase avec adresse, un coach. La comparaison porte sur la liste (rôle, nom) des contrôles actifs du
 * panneau, jamais sur un libellé. Témoin : le même gestionnaire dans la saison EN COURS a des contrôles de plus (sans
 * quoi la comparaison serait vraie d'un panneau vide). Jumeau, la saison vidée et son bandeau : `StructurePage.test.tsx`.
 */

const SEASON = { id: "s-2026", name: "2026-2027", startDate: "2026-07-15", endDate: "2027-07-14", isCurrent: true, isReadonly: false, contactsCleared: false };
const h = vi.hoisted(() => ({ canManage: true, readonly: false }));

vi.mock("@/shared/session/queries", async (importOriginal) => {
  const actual = await importOriginal<object>();
  const season = () => ({ ...SEASON, isCurrent: !h.readonly, isReadonly: h.readonly });
  return {
    ...actual,
    useMe: () => ({
      data: {
        id: "u1", email: "g@club.fr", firstName: "G", lastName: "C", isDemo: false,
        membershipStatus: "active", role: h.canManage ? "admin" : "member",
        club: { id: "c1", name: "Club" }, seasons: [season()], currentSeasonId: SEASON.id, seasonPlan: null,
      },
    }),
    useWorkingSeason: () => season(),
    useCanManage: () => h.canManage,
  };
});
// PageHeader tire le canal de signalement : hors du sujet.
vi.mock("@/shared/components/ui/page-header", () => ({ PageHeader: ({ title }: { title: string }) => <h1>{title}</h1> }));

// Le client HTTP de l'app, réduit à ses lectures : toute collection non décrite ici est vide ; aucune écriture n'est jouée.
const COLLECTIONS = vi.hoisted((): Record<string, unknown[]> => ({
  teams: [{ id: "t1", name: "U15F1", sportCategoryId: "cat1", priorityTierId: 3, tierOrder: 0, gender: "F", level: "DEPARTEMENTAL", sessionsPerWeek: 2, maxSessionsPerDay: 1 }],
  venues: [{ id: "v1", name: "Gymnase Nord", color: null, canSplit: false, externalRef: "SALLE-1", address: "12 rue du Nord", latitude: "45.77", longitude: "4.88", externalLabels: [] }],
  coaches: [{ id: "c1", firstName: "Paul", lastName: "Martin", email: "paul@club.fr", phone: "0611", isEmployee: false, isActive: true, maxDaysOverride: null, isVehicled: false, gender: "UNSPECIFIED" }],
  sport_categories: [{ id: "cat1", name: "U15", sortOrder: 1 }],
  priority_tiers: [{ id: 3, label: "B", name: "Base", color: null }],
}));
vi.mock("@/shared/api/client", async (importOriginal) => {
  // Lectures servies en tableau nu (pas en collection JSON-LD).
  const bareArrays = new Set(["venues/geo-check"]);
  const read = (path: string) => {
    const key = path.replace(/^\/?(api\/)?/, "").split("?")[0];
    const member = COLLECTIONS[key] ?? [];
    // `salles` : la recherche des salles FFBB proches (`ffbb/salles…`) répond un objet, vide ici.
    return { json: async () => (bareArrays.has(key) ? member : { member, totalItems: member.length, salles: [] }) };
  };
  return { ...(await importOriginal<object>()), api: { get: read, post: read, put: read, patch: read, delete: read } };
});

const ACTIVE_ROLES = ["button", "textbox", "combobox", "checkbox", "switch", "spinbutton", "radio", "menuitem"] as const;

/** Les contrôles ACTIFS sous `root` : (rôle, nom lisible), triés. */
function activeControls(root: HTMLElement): string[] {
  const panel = root;
  const found: string[] = [];
  for (const role of ACTIVE_ROLES) {
    for (const element of panel.querySelectorAll<HTMLElement>("*")) {
      if (!matchesRole(element, role) || element.matches(":disabled") || "true" === element.getAttribute("aria-disabled")) {
        continue;
      }
      found.push(`${role}:${(element.getAttribute("aria-label") ?? element.textContent ?? "").trim()}`);
    }
  }
  return found.sort();
}

function matchesRole(element: HTMLElement, role: (typeof ACTIVE_ROLES)[number]): boolean {
  const explicit = element.getAttribute("role");
  if (null !== explicit) {
    return explicit === role;
  }
  const tag = element.tagName;
  const type = (element.getAttribute("type") ?? "text").toLowerCase();
  switch (role) {
    case "button":
      return "BUTTON" === tag || ("INPUT" === tag && ["button", "submit", "reset"].includes(type));
    case "textbox":
      return "TEXTAREA" === tag || ("INPUT" === tag && ["text", "email", "tel", "url", "search"].includes(type));
    case "combobox":
      return "SELECT" === tag;
    case "checkbox":
      return "INPUT" === tag && "checkbox" === type;
    case "spinbutton":
      return "INPUT" === tag && "number" === type;
    case "radio":
      return "INPUT" === tag && "radio" === type;
    default:
      return false;
  }
}

type Who = { canManage: boolean; readonly: boolean };

async function controlsOf(ui: ReactElement, route: string, who: Who, scope: () => HTMLElement): Promise<string[]> {
  h.canManage = who.canManage;
  h.readonly = who.readonly;
  const view = renderWithProviders(ui, { route });
  // L'écran est servi : la ligne de l'objet est rendue (une équipe, un gymnase, un coach), en texte ou en champ.
  await waitFor(() => expect(screen.queryAllByText(/Gymnase Nord|Paul/).length + screen.queryAllByDisplayValue(/U15F1|Gymnase Nord|Paul/).length).toBeGreaterThan(0));
  const controls = activeControls(scope());
  view.unmount();
  return controls;
}

/** Membre, gestionnaire en saison en cours (témoin), gestionnaire en saison archivée : le dernier = le premier. */
async function expectArchivedManagerEqualsMember(ui: ReactElement, route: string, scope: () => HTMLElement): Promise<void> {
  const member = await controlsOf(ui, route, { canManage: false, readonly: true }, scope);
  const managerCurrent = await controlsOf(ui, route, { canManage: true, readonly: false }, scope);
  const managerArchived = await controlsOf(ui, route, { canManage: true, readonly: true }, scope);

  expect(managerCurrent.length, "témoin : en saison en cours, le gestionnaire a des gestes d'écriture").toBeGreaterThan(member.length);
  expect(managerArchived).toEqual(member);
}

describe("StructurePage — une saison archivée n'offre aucun geste d'écriture au gestionnaire", () => {
  it.each(["equipes", "gymnases", "personnes"])("onglet %s : gestionnaire en saison archivée = Membre, et le témoin en saison en cours a des gestes de plus", async (onglet) => {
    await expectArchivedManagerEqualsMember(<StructurePage />, `/structure?onglet=${onglet}`, () => screen.getByRole("tabpanel"));
  });
});

/**
 * Le Wizard du planning de saison monte les mêmes éditeurs (`TeamsStep`, `VenuesStep`, `CoachesStep`) : même promesse dans
 * une saison archivée, même comparaison au Membre.
 */
describe("Wizard du planning de saison — une saison archivée n'offre aucun geste d'écriture au gestionnaire", () => {
  beforeEach(() => {
    useWizardStore.setState({ mode: "season", calendarEntryId: null });
  });

  it.each([
    ["Équipes", <TeamsStep key="t" />],
    ["Gymnases", <VenuesStep key="v" />],
    ["Coachs", <CoachesStep key="c" />],
  ] as const)("étape %s : gestionnaire en saison archivée = Membre", async (_step, ui) => {
    await expectArchivedManagerEqualsMember(ui, "/wizard", () => document.body);
  });
});
