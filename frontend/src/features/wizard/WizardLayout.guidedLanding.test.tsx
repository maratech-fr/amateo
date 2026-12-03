import { waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { renderWithProviders } from "@/test/utils";

/**
 * Lot 11, PR 3 (« atterrissage guidé réduit ») : le Wizard de saison ne crée plus la structure — équipes et coachs se
 * saisissent dans « Structure du club », qui garde l'entrée du Wizard tant qu'il en manque. L'atterrissage guidé ne
 * ramène donc plus jamais vers Équipes ni Coachs, écrans où il n'y a plus rien à compléter ; seul le trou du planning
 * (un gymnase sans créneau) y ramène encore, sinon on atterrit sur Récap. Décor : `WizardLayout.openingDate.test.tsx`,
 * qui garde le trou « gymnase » (jumeau : même effet de positionnement, autre cas).
 */
const h = vi.hoisted(() => ({
  windows: [] as unknown[],
  teams: [] as unknown[],
  coaches: [] as unknown[],
}));

vi.mock("@/shared/session/queries", () => ({ useCanManage: () => true,
  useMe: () => ({ data: { seasonPlan: { id: "plan-saison", name: "Saison", chosenScheduleId: null, hasFinishedVersion: false }, club: { id: "c", name: "Club" } } }),
  useWorkingSeason: () => null,
}));
vi.mock("@/features/matches/queries", async (orig) => ({
  ...(await orig<typeof import("@/features/matches/queries")>()),
  useVenueMatchWindows: () => ({ data: h.windows, isLoading: false }),
}));
vi.mock("./api", async (orig) => ({
  ...(await orig<typeof import("./api")>()),
  listSportCategories: vi.fn(() => Promise.resolve([{ id: "cat1", name: "U11", sortOrder: 0 }])),
  listPriorityTiers: vi.fn(() => Promise.resolve([{ id: 1, label: "S", name: "Elite", color: null }])),
  listVenueSlots: vi.fn(() => Promise.resolve([])),
  listConstraints: vi.fn(() => Promise.resolve([])),
  listImplicitRuleSettings: vi.fn(() => Promise.resolve([])),
  validateConstraints: vi.fn(() => Promise.resolve({ valid: true, errors: {}, conflicts: [] })),
}));
vi.mock("@/shared/structure/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/api")>()),
  listTeams: vi.fn(() => Promise.resolve(h.teams)),
  listVenues: vi.fn(() => Promise.resolve([{ id: "v1", name: "Gymnase Alpha", color: "#3498DB", canSplit: false, isActive: true, externalRef: null, address: null, latitude: null, longitude: null }])),
  listCoaches: vi.fn(() => Promise.resolve(h.coaches)),
  listTeamCoaches: vi.fn(() => Promise.resolve([])),
  listCoachPlayers: vi.fn(() => Promise.resolve([])),
}));

import { useWizardStore } from "./store";
import { WizardPage } from "./WizardLayout";

const SF1 = { id: "t1", name: "SF1", sportCategoryId: "cat1", priorityTierId: 1, tierOrder: 0, gender: null, level: null };
const COACH = { id: "c1", firstName: "A", lastName: "B", gender: "UNSPECIFIED" };
// Une ligne hebdo de fenêtre match : le gymnase n'est pas un trou (même témoin que `WizardLayout.openingDate.test.tsx`).
const WEEKLY_WINDOW = { id: "w", venueId: "v1", appliesOnPublicHolidays: false, label: null, startTime: "14:00", endTime: "20:00", dayOfWeek: 6, openingDate: null };

beforeEach(() => {
  useWizardStore.setState({ stepId: "teams", mode: "season", calendarEntryId: null });
  h.windows = [WEEKLY_WINDOW];
  h.teams = [SF1];
  h.coaches = [COACH];
});

describe("WizardLayout — l'atterrissage guidé ne ramène plus vers la structure (lot 11)", () => {
  it.each([
    { manque: "aucun coach", teams: [SF1], coaches: [] },
    { manque: "aucune équipe", teams: [], coaches: [COACH] },
  ])("$manque : on atterrit sur Récap, jamais sur une étape qui se lit", async ({ teams, coaches }) => {
    h.teams = teams;
    h.coaches = coaches;
    useWizardStore.setState({ stepId: "venues" });
    renderWithProviders(<WizardPage />, { route: "/wizard" });
    await waitFor(() => expect(useWizardStore.getState().stepId).toBe("recap"));
  });

  it("témoin : un gymnase sans créneau ramène encore à Gymnases", async () => {
    h.windows = [];
    renderWithProviders(<WizardPage />, { route: "/wizard" });
    await waitFor(() => expect(useWizardStore.getState().stepId).toBe("venues"));
  });
});
