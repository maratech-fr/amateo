import { screen, waitFor } from "@testing-library/react";
import type { ReactElement } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { useWizardStore } from "@/features/wizard/store";
import { TeamsStep } from "@/features/wizard/steps/TeamsStep";
import { VenuesStep } from "@/features/wizard/steps/VenuesStep";
import { TEAMS_TEXTS } from "@/features/wizard/texts/teams";
import { renderWithProviders } from "@/test/utils";

import { StructurePage } from "./StructurePage";

/**
 * Promesse (lot 6, PR 7c, contrôle visuel) : sur « Structure du club » d'une saison ARCHIVÉE (saison quittée,
 * `isReadonly`), un gestionnaire n'a aucun geste d'écriture — exactement comme un Membre : les trois onglets lui offrent
 * les mêmes contrôles actifs qu'à un Membre, et pas un de plus. Le serveur refuse déjà l'écriture dans une saison
 * archivée ; l'écran ne propose pas un geste voué à l'échec. Même promesse dans le Wizard du planning de saison, sur ce
 * qu'il garde de modifiable (étapes Équipes et Gymnases, voir plus bas).
 *
 * Les éditeurs sont les VRAIS (`TeamsEditor`, `VenueIdentityEditor`, `PeopleEditor`), servis par le client HTTP simulé : une
 * équipe, un gymnase avec adresse, un coach. La comparaison porte sur la liste (rôle, nom) des contrôles actifs du
 * panneau, jamais sur un libellé. Témoin : le même gestionnaire dans la saison EN COURS a des contrôles de plus (sans
 * quoi la comparaison serait vraie d'un panneau vide). Jumeau, la saison vidée et son bandeau : `StructurePage.test.tsx`.
 */

const SEASON = { id: "s-2026", name: "2026-2027", startDate: "2026-07-15", endDate: "2027-07-14", isCurrent: true, isReadonly: false, contactsCleared: false };
const h = vi.hoisted(() => ({ canManage: true, readonly: false, seasonPlan: null as { id: string } | null }));

vi.mock("@/shared/session/queries", async (importOriginal) => {
  const actual = await importOriginal<object>();
  const season = () => ({ ...SEASON, isCurrent: !h.readonly, isReadonly: h.readonly });
  return {
    ...actual,
    useMe: () => ({
      data: {
        id: "u1", email: "g@club.fr", firstName: "G", lastName: "C", isDemo: false,
        membershipStatus: "active", role: h.canManage ? "admin" : "member",
        club: { id: "c1", name: "Club" }, seasons: [season()], currentSeasonId: SEASON.id, seasonPlan: h.seasonPlan,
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
  // La ligne de l'équipe dans le planning de saison ouvert (étape Équipes du Wizard) : participe, séances par semaine.
  plan_teams: [{ id: "pt1", schedulePlanId: "p-season", teamId: "t1", participates: true, sessionsPerWeek: 2, maxSessionsPerDay: 1, source: null }],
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

async function controlsOf(ui: ReactElement, route: string, who: Who, scope: () => HTMLElement, served?: () => void): Promise<string[]> {
  h.canManage = who.canManage;
  h.readonly = who.readonly;
  const view = renderWithProviders(ui, { route });
  // L'écran est servi : la ligne de l'objet est rendue (une équipe, un gymnase, un coach), en texte ou en champ.
  await waitFor(() => expect(screen.queryAllByText(/Gymnase Nord|Paul/).length + screen.queryAllByDisplayValue(/U15F1|Gymnase Nord|Paul/).length).toBeGreaterThan(0));
  // …et ce que l'écran lit après la ligne (les colonnes du planning ouvert) est rendu, actif ou non.
  if (undefined !== served) {
    await waitFor(served);
  }
  const controls = activeControls(scope());
  view.unmount();
  return controls;
}

/** Membre, gestionnaire en saison en cours (témoin), gestionnaire en saison archivée : le dernier = le premier. */
async function expectArchivedManagerEqualsMember(ui: ReactElement, route: string, scope: () => HTMLElement, served?: () => void): Promise<void> {
  const member = await controlsOf(ui, route, { canManage: false, readonly: true }, scope, served);
  const managerCurrent = await controlsOf(ui, route, { canManage: true, readonly: false }, scope, served);
  const managerArchived = await controlsOf(ui, route, { canManage: true, readonly: true }, scope, served);

  expect(managerCurrent.length, "témoin : en saison en cours, le gestionnaire a des gestes d'écriture").toBeGreaterThan(member.length);
  expect(managerArchived).toEqual(member);
}

describe("StructurePage — une saison archivée n'offre aucun geste d'écriture au gestionnaire", () => {
  it.each(["equipes", "gymnases", "personnes"])("onglet %s : gestionnaire en saison archivée = Membre, et le témoin en saison en cours a des gestes de plus", async (onglet) => {
    await expectArchivedManagerEqualsMember(<StructurePage />, `/structure?onglet=${onglet}`, () => screen.getByRole("tabpanel"));
  });
});

/**
 * Le Wizard du planning de saison lit la structure (lot 11) et n'y garde que ce qui appartient au planning : même promesse
 * dans une saison archivée, même comparaison au Membre, sur ce qui reste modifiable.
 * - Équipes : la case « participe » et le nombre de séances de chaque équipe dans le planning de saison ouvert (d'où le
 *   `seasonPlan` du mock ; sans lui l'étape n'a plus aucun geste et le témoin ne prouverait rien).
 * - Gymnases : la grille des créneaux et occupations du gymnase choisi.
 * L'étape Coachs n'a plus aucun geste, pour personne (`CoachesStep` → `ReadonlyCoaches`) : sa saisie vit dans l'onglet
 * « personnes » de Structure, gardé plus haut dans ce fichier.
 */
describe("Wizard du planning de saison — une saison archivée n'offre aucun geste d'écriture au gestionnaire", () => {
  beforeEach(() => {
    useWizardStore.setState({ mode: "season", calendarEntryId: null });
    h.seasonPlan = null;
  });

  it("étape Équipes : gestionnaire en saison archivée = Membre, sur les colonnes du planning de saison ouvert", async () => {
    h.seasonPlan = { id: "p-season" };
    await expectArchivedManagerEqualsMember(<TeamsStep />, "/wizard", () => document.body, () => {
      expect(screen.getByRole("checkbox", { name: TEAMS_TEXTS.participatesAria("U15F1") })).toBeInTheDocument();
    });
  });

  it("étape Gymnases : gestionnaire en saison archivée = Membre", async () => {
    await expectArchivedManagerEqualsMember(<VenuesStep />, "/wizard", () => document.body);
  });
});
