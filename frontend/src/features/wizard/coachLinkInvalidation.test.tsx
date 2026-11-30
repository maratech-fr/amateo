import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { renderHook, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { describe, expect, it, vi } from "vitest";

import * as wizardApi from "./api";
import { useCreateCoachPlayer, useCreateTeamCoach, useDeleteCoachPlayer, useDeleteTeamCoach } from "./queries";
import { coachPlayersKey, teamCoachesKey } from "@/shared/structure/coaches";

vi.mock("./api", () => ({
  createTeamCoach: vi.fn(() => Promise.resolve({ id: "tc1" })),
  deleteTeamCoach: vi.fn(() => Promise.resolve()),
  createCoachPlayer: vi.fn(() => Promise.resolve({ id: "cp1" })),
  deleteCoachPlayer: vi.fn(() => Promise.resolve()),
}));
vi.mock("@/shared/structure/api", () => ({
  listCoaches: vi.fn(() => Promise.resolve([])),
  listTeamCoaches: vi.fn(() => Promise.resolve([])),
  listCoachPlayers: vi.fn(() => Promise.resolve([])),
}));

/**
 * P4-268 — Promesse : lier ou délier un coach (ou un joueur-coach) dans le Wizard rafraîchit le
 * planning, qui lit ces liens pour bâtir `lookups.teamCoach` / `teamPlayerCoaches` (le coach affiché
 * sur une séance générée sans coach — `planning/lib/grid.ts`). Planning et Wizard lisent la même clé
 * (`teamCoachesKey` / `coachPlayersKey`, `shared/structure/coaches.ts` ; garde de la clé unique :
 * `src/test/structureSingleReadGuard.test.ts`) ; chaque geste du Wizard doit l'invalider. Avant, un
 * coach déclaré via « Modifier les données du club » manquait au planning pendant cinq minutes.
 * Supprimer un coach : `features/wizard/queries.test.tsx` (« useDeleteCoach … »).
 */
describe("les liens coach du wizard invalident la clé lue par le planning", () => {
  const harness = () => {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    const spy = vi.spyOn(queryClient, "invalidateQueries");
    const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>;
    return { spy, wrapper };
  };

  const invalidated = (spy: ReturnType<typeof vi.spyOn>, ...expected: string[]): boolean =>
    spy.mock.calls.some(([arg]: [unknown]) => {
      const key = (arg as { queryKey?: unknown[] } | undefined)?.queryKey;
      return Array.isArray(key) && key.length === expected.length && expected.every((k, i) => key[i] === k);
    });

  it("lier un coach à une équipe invalide la clé des liens d'équipe lue par le planning", async () => {
    const { spy, wrapper } = harness();
    const { result } = renderHook(() => useCreateTeamCoach(), { wrapper });
    result.current.mutate({ teamId: "t1", coachId: "c1", role: "MAIN" });
    await waitFor(() => expect(vi.mocked(wizardApi.createTeamCoach)).toHaveBeenCalled());
    await waitFor(() => expect(invalidated(spy, ...teamCoachesKey)).toBe(true));
  });

  it("délier un coach d'une équipe invalide la clé des liens d'équipe lue par le planning", async () => {
    const { spy, wrapper } = harness();
    const { result } = renderHook(() => useDeleteTeamCoach(), { wrapper });
    result.current.mutate("tc1");
    await waitFor(() => expect(vi.mocked(wizardApi.deleteTeamCoach)).toHaveBeenCalled());
    await waitFor(() => expect(invalidated(spy, ...teamCoachesKey)).toBe(true));
  });

  it("déclarer un joueur-coach invalide la clé des joueurs-coachs lue par le planning", async () => {
    const { spy, wrapper } = harness();
    const { result } = renderHook(() => useCreateCoachPlayer(), { wrapper });
    result.current.mutate({ teamId: "t1", coachId: "c1", isActive: true });
    await waitFor(() => expect(vi.mocked(wizardApi.createCoachPlayer)).toHaveBeenCalled());
    await waitFor(() => expect(invalidated(spy, ...coachPlayersKey)).toBe(true));
  });

  it("retirer un joueur-coach invalide la clé des joueurs-coachs lue par le planning", async () => {
    const { spy, wrapper } = harness();
    const { result } = renderHook(() => useDeleteCoachPlayer(), { wrapper });
    result.current.mutate("cp1");
    await waitFor(() => expect(vi.mocked(wizardApi.deleteCoachPlayer)).toHaveBeenCalled());
    await waitFor(() => expect(invalidated(spy, ...coachPlayersKey)).toBe(true));
  });
});
