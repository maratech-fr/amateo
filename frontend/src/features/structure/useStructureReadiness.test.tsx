import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, renderHook, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { orderedTeams } from "@/features/wizard/lib/ranking";
import * as structureApi from "@/shared/structure/api";
import type { Coach, TeamCoach } from "@/shared/structure/coaches";
import type { Team } from "@/shared/structure/teams";
import type { Venue } from "@/shared/structure/venues";

import { useStructureReadiness } from "./useStructureReadiness";

/**
 * Promesse (lot 11, PR 3, T15) : « la structure suffit-elle ? » se calcule en UN seul endroit, ce hook — au moins une
 * équipe, un gymnase et un coach de la saison sélectionnée ; une équipe sans coach principal est NOMMÉE mais ne bloque
 * pas ; des listes en chargement ne décident rien ; en accueil et sans équipe, les équipes se relisent toutes les 5 s
 * (au plus 60 s) pour que l'import FBI de l'inscription apparaisse sans geste.
 * Le garde d'atterrissage (`app/AuthGuard.test.tsx`) et le récapitulatif (`StructurePage.test.tsx`) consomment ce hook
 * doublé : ici on prouve le calcul sur les VRAIES lectures partagées (`shared/structure`), l'API seule est doublée.
 */

vi.mock("@/shared/structure/api", () => ({
  listTeams: vi.fn(),
  listVenues: vi.fn(),
  listCoaches: vi.fn(),
  listTeamCoaches: vi.fn(),
  listCoachPlayers: vi.fn(),
}));

const { meState } = vi.hoisted(() => ({ meState: { hasFinishedVersion: false } }));
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useMe: () => ({
    data: { membershipStatus: "active", seasonPlan: { id: "p1", name: "Planning", chosenScheduleId: null, hasFinishedVersion: meState.hasFinishedVersion } },
    isLoading: false,
    isError: false,
  }),
}));

const team = (id: string, name: string) => ({ id, name }) as Team;
const venue = (id: string) => ({ id, name: `Gymnase ${id}`, externalLabels: [] }) as unknown as Venue;
const coach = (id: string) => ({ id, firstName: `Coach ${id}`, lastName: "", isActive: true }) as unknown as Coach;
const link = (teamId: string, coachId: string, role: TeamCoach["role"]): TeamCoach => ({ id: `${teamId}-${coachId}`, teamId, coachId, role, wishRecipient: false });

function serve(lists: { teams?: readonly Team[]; venues?: readonly Venue[]; coaches?: readonly Coach[]; links?: readonly TeamCoach[] }) {
  vi.mocked(structureApi.listTeams).mockResolvedValue([...(lists.teams ?? [])]);
  vi.mocked(structureApi.listVenues).mockResolvedValue([...(lists.venues ?? [])]);
  vi.mocked(structureApi.listCoaches).mockResolvedValue([...(lists.coaches ?? [])]);
  vi.mocked(structureApi.listTeamCoaches).mockResolvedValue([...(lists.links ?? [])]);
  vi.mocked(structureApi.listCoachPlayers).mockResolvedValue([]);
}

function wrapperFor(client: QueryClient) {
  return ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

function renderReadiness() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return renderHook(() => useStructureReadiness(), { wrapper: wrapperFor(client) });
}

beforeEach(() => {
  vi.clearAllMocks();
  meState.hasFinishedVersion = false;
});

afterEach(() => {
  vi.useRealTimers();
});

describe("useStructureReadiness — le calcul de la condition", () => {
  it("compte les équipes, gymnases et coachs de la saison et déclare la structure suffisante", async () => {
    serve({
      teams: [team("t1", "U13F1"), team("t2", "U15M2")],
      venues: [venue("v1"), venue("v2")],
      coaches: [coach("c1"), coach("c2"), coach("c3")],
      links: [link("t1", "c1", "MAIN"), link("t2", "c2", "MAIN")],
    });
    const { result } = renderReadiness();
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    expect(result.current.counts).toEqual({ teams: 2, venues: 2, coaches: 3 });
    expect(result.current.missing).toEqual([]);
    expect(result.current.ready).toBe(true);
  });

  it.each([
    ["team", { venues: [venue("v1")], coaches: [coach("c1")] }],
    ["venue", { teams: [team("t1", "U13F1")], coaches: [coach("c1")] }],
    ["coach", { teams: [team("t1", "U13F1")], venues: [venue("v1")] }],
  ] as const)("il manque « %s » : le manque est nommé et la structure ne suffit pas", async (expected, lists) => {
    serve(lists);
    const { result } = renderReadiness();
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    expect(result.current.missing).toEqual([expected]);
    expect(result.current.ready).toBe(false);
  });

  it("club vide : les trois manques, dans l'ordre équipe, gymnase, coach", async () => {
    serve({});
    const { result } = renderReadiness();
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    expect(result.current.counts).toEqual({ teams: 0, venues: 0, coaches: 0 });
    expect(result.current.missing).toEqual(["team", "venue", "coach"]);
    expect(result.current.ready).toBe(false);
  });

  it("une équipe sans coach principal (aucun lien, ou un adjoint seul) est nommée, sans bloquer", async () => {
    serve({
      teams: [team("t1", "U13F1"), team("t2", "U15M2"), team("t3", "SF2")],
      venues: [venue("v1")],
      coaches: [coach("c1"), coach("c2")],
      // t1 : principal → couverte ; t2 : adjoint seul → sans principal ; t3 : aucun lien → sans principal.
      links: [link("t1", "c1", "MAIN"), link("t2", "c2", "ASSISTANT")],
    });
    const { result } = renderReadiness();
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    // Qui est nommé ; l'ordre se prouve au cas suivant (ces équipes n'ont pas de rang).
    expect([...result.current.teamsWithoutMainCoach].sort()).toEqual(["SF2", "U15M2"]);
    expect(result.current.missing).toEqual([]);
    expect(result.current.ready).toBe(true);
  });

  /**
   * Lot 11, PR 3 (contrôle visuel du 2026-12-03) : les équipes sans coach principal se nomment dans l'ordre où la liste
   * d'équipes et le Wizard les montrent (rang, ordre manuel dans le rang, puis nom — `orderedTeams`), jamais dans
   * l'ordre où l'API les rend.
   */
  it("les équipes sans coach principal sont nommées dans l'ordre d'affichage des équipes, pas dans celui de l'API", async () => {
    const ranked = (id: string, name: string, priorityTierId: number, tierOrder: number) => ({ id, name, priorityTierId, tierOrder }) as Team;
    // Rangs connus (1 = S, 5 = D) : l'ordre d'affichage est le même avec ou sans la liste des rangs.
    const served = [ranked("t3", "SF2", 5, 0), ranked("t1", "U13F1", 1, 1), ranked("t5", "SM1", 1, 0), ranked("t2", "U15M2", 1, 0), ranked("t4", "U11M1", 1, 0)];
    serve({ teams: served, venues: [venue("v1")], coaches: [coach("c1")], links: [link("t5", "c1", "MAIN")] });
    const expected = orderedTeams(served)
      .map(({ team: t }) => t)
      .filter((t) => "t5" !== t.id)
      .map((t) => t.name);
    const serverOrder = served.filter((t) => "t5" !== t.id).map((t) => t.name);
    expect(expected, "témoin : l'API rend les équipes dans un autre ordre que l'affichage").not.toEqual(serverOrder);

    const { result } = renderReadiness();
    await waitFor(() => expect(result.current.isLoading).toBe(false));
    expect(result.current.teamsWithoutMainCoach).toEqual(expected);
  });

  it("listes encore en chargement : `isLoading` vrai et la structure n'est jamais déclarée suffisante", () => {
    vi.mocked(structureApi.listTeams).mockReturnValue(new Promise(() => {}));
    vi.mocked(structureApi.listVenues).mockReturnValue(new Promise(() => {}));
    vi.mocked(structureApi.listCoaches).mockReturnValue(new Promise(() => {}));
    vi.mocked(structureApi.listTeamCoaches).mockReturnValue(new Promise(() => {}));
    const { result } = renderReadiness();
    expect(result.current.isLoading).toBe(true);
    expect(result.current.ready).toBe(false);
  });

  it("désactivé (`enabled = false`) : aucune lecture ne part", () => {
    serve({});
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    renderHook(() => useStructureReadiness(false), { wrapper: wrapperFor(client) });
    expect(structureApi.listTeams).not.toHaveBeenCalled();
    expect(structureApi.listVenues).not.toHaveBeenCalled();
    expect(structureApi.listCoaches).not.toHaveBeenCalled();
  });
});

describe("useStructureReadiness — relecture des équipes en accueil (import FBI de l'inscription)", () => {
  it("en accueil et sans équipe : les équipes se relisent toutes les 5 s", async () => {
    vi.useFakeTimers();
    serve({ venues: [venue("v1")], coaches: [coach("c1")] });
    renderReadiness();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(0);
    });
    const afterFirstRead = vi.mocked(structureApi.listTeams).mock.calls.length;
    expect(afterFirstRead).toBeGreaterThanOrEqual(1);

    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_000);
    });
    expect(vi.mocked(structureApi.listTeams).mock.calls.length).toBe(afterFirstRead + 1);

    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_000);
    });
    expect(vi.mocked(structureApi.listTeams).mock.calls.length).toBe(afterFirstRead + 2);
  });

  it("une équipe arrivée après l'ouverture s'affiche sans geste, puis la relecture s'arrête", async () => {
    vi.useFakeTimers();
    serve({ venues: [venue("v1")], coaches: [coach("c1")] });
    const { result } = renderReadiness();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(0);
    });
    expect(result.current.counts.teams).toBe(0);

    vi.mocked(structureApi.listTeams).mockResolvedValue([team("t1", "U13F1")]);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_000);
      // La relecture part à t = 5 000 ms ; sa réponse ne rejoint le hook qu'au tick suivant (notification react-query
      // différée d'un minuteur) : 1 ms de plus, sans quoi on lirait l'état d'avant la réponse.
      await vi.advanceTimersByTimeAsync(1);
    });
    expect(result.current.counts.teams).toBe(1);
    expect(result.current.missing).toEqual([]);

    const callsAtFirstTeam = vi.mocked(structureApi.listTeams).mock.calls.length;
    await act(async () => {
      await vi.advanceTimersByTimeAsync(20_000);
    });
    expect(vi.mocked(structureApi.listTeams).mock.calls.length).toBe(callsAtFirstTeam);
  });

  it("la relecture s'arrête au bout de 60 s, même sans équipe", async () => {
    vi.useFakeTimers();
    serve({ venues: [venue("v1")], coaches: [coach("c1")] });
    renderReadiness();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(60_000);
    });
    const callsAt60s = vi.mocked(structureApi.listTeams).mock.calls.length;
    // 1 lecture initiale + au plus 12 relectures en 60 s : la relecture a bien tourné pendant la fenêtre.
    expect(callsAt60s).toBeGreaterThan(5);
    expect(callsAt60s).toBeLessThanOrEqual(13);

    await act(async () => {
      await vi.advanceTimersByTimeAsync(30_000);
    });
    expect(vi.mocked(structureApi.listTeams).mock.calls.length).toBe(callsAt60s);
  });

  it("club qui a déjà généré : aucune relecture, même sans équipe", async () => {
    vi.useFakeTimers();
    meState.hasFinishedVersion = true;
    serve({ venues: [venue("v1")], coaches: [coach("c1")] });
    renderReadiness();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(0);
    });
    const afterFirstRead = vi.mocked(structureApi.listTeams).mock.calls.length;
    await act(async () => {
      await vi.advanceTimersByTimeAsync(20_000);
    });
    expect(vi.mocked(structureApi.listTeams).mock.calls.length).toBe(afterFirstRead);
  });
});
