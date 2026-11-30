import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { createMemoryRouter, RouterProvider } from "react-router";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { SESSION_TEXTS } from "@/shared/session/texts";
import { pickListboxOption } from "@/test/pickListboxOption";

import type { ReconciliationPayload } from "./store";
import { ReconciliationView } from "./ReconciliationView";
import { useMatchesStore } from "./store";

const { listTeams, getPriorityTiers, applyFfbbRencontres } = vi.hoisted(() => ({
  listTeams: vi.fn(() => Promise.resolve([{ id: "team-1", name: "SM1", sportCategoryId: "c", level: null, gender: null, priorityTierId: 1, tierOrder: 0 }])),
  getPriorityTiers: vi.fn(() => Promise.resolve([{ id: 1, label: "S", name: "Fanion", color: null }])),
  applyFfbbRencontres: vi.fn(),
}));

vi.mock("./api", () => ({ getPriorityTiers, applyFfbbRencontres }));
vi.mock("@/shared/structure/api", () => ({
  listTeams,
}));
// Chantier Membre (PR 2) : `useCanManage` piloté par cas (gestionnaire par défaut) ; le reste de la session reste réel.
const session = vi.hoisted(() => ({ canManage: true }));
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useCanManage: () => session.canManage,
}));

const creatableA = {
  rencontreId: "renc-a",
  competitionNom: "AMICAL",
  date: "2026-09-23",
  kickoff: "20:00",
  homeAway: "HOME" as const,
  opponentLabel: "BRON BASKET",
  venueLabel: "GYMNASE STUB",
  numeroJournee: null,
  suggestedTeamId: null,
};
const creatableB = { ...creatableA, rencontreId: "renc-b", opponentLabel: "VAULX BASKET" };
const apiPayload: ReconciliationPayload = { channel: "api", creatable: [creatableA, creatableB], fetchedAt: "2026-08-24T14:05:00+00:00" };

function renderView(payload: ReconciliationPayload | null) {
  useMatchesStore.setState({ reconciliation: payload });
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const router = createMemoryRouter(
    [
      { path: "/matchs/reconciliation", element: <ReconciliationView /> },
      { path: "/matchs/importer", element: <div>FILE IMPORTER</div> },
      { path: "/matchs", element: <div>BOUCLE</div> },
    ],
    { initialEntries: ["/matchs/reconciliation"] },
  );
  return render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  listTeams.mockClear();
  applyFfbbRencontres.mockClear();
  useMatchesStore.setState({ reconciliation: null });
});
afterEach(() => {
  // Démonter AVANT de vider le store : sinon la vue encore montée se re-rend hors act().
  cleanup();
  useMatchesStore.setState({ reconciliation: null });
});

describe("ReconciliationView (PR-3b — intégration des rencontres FFBB)", () => {
  it("accès direct SANS payload → renvoi propre, aucune écriture", () => {
    renderView(null);
    expect(screen.getByText(/Rien à examiner/i)).toBeInTheDocument();
    expect(applyFfbbRencontres).not.toHaveBeenCalled();
  });

  /**
   * Chantier Membre (PR 2) : Matchs › Réconciliation se LIT par un Membre (rencontres publiées),
   * sous la bannière de consultation, sans « Intégrer ». Témoin : les cas « Intégrer » ci-dessous.
   */
  it("Membre : lit les rencontres publiées sous la bannière, sans « Intégrer »", () => {
    session.canManage = false;
    try {
      renderView(apiPayload);
      expect(screen.getByText(SESSION_TEXTS.readOnlyNotice)).toBeInTheDocument();
      expect(screen.getAllByText(/BRON BASKET/).length).toBeGreaterThan(0);
      expect(screen.queryByRole("button", { name: "Intégrer" })).not.toBeInTheDocument();
    } finally {
      session.canManage = true;
    }
  });

  it("plus AUCUN panneau d'écarts — seuls le bandeau, la provenance et les rencontres à créer", () => {
    renderView(apiPayload);
    const banner = screen.getByText(/Ce que la FFBB publie à cet instant/i);
    expect(banner.closest("[role='status']")).not.toBeNull(); // status, jamais alert
    expect(screen.getByText(/Source : Canal FFBB/i)).toBeInTheDocument();
    // Le panneau d'arbitrage d'écarts (RMM-4) a disparu.
    expect(screen.queryByText(/Tranchez chaque écart/i)).not.toBeInTheDocument();
    expect(screen.queryByRole("article")).not.toBeInTheDocument();
  });

  it("affiche les rencontres à créer triées (date · heure — heure absente en dernier du jour · adversaire)", () => {
    const early = { ...creatableA, rencontreId: "renc-late-day", date: "2026-09-25", kickoff: "20:00", opponentLabel: "AAA" };
    const noTime = { ...creatableA, rencontreId: "renc-notime", date: "2026-09-23", kickoff: null, opponentLabel: "ZZZ" };
    const midday = { ...creatableA, rencontreId: "renc-1800", date: "2026-09-23", kickoff: "18:00", opponentLabel: "MMM" };
    // Ordre d'ENTRÉE volontairement mélangé — le tri doit le réordonner.
    renderView({ channel: "api", creatable: [early, noTime, midday], fetchedAt: "2026-08-24T14:05:00+00:00" });

    const rows = screen.getAllByRole("listitem").map((li) => li.textContent ?? "");
    expect(rows[0]).toContain("MMM"); // 23, 18:00
    expect(rows[1]).toContain("ZZZ"); // 23, sans heure → dernier du jour
    expect(rows[2]).toContain("AAA"); // 25
  });

  it("« Intégrer » envoie les créations choisies puis renvoie vers la file (/matchs/importer)", async () => {
    applyFfbbRencontres.mockResolvedValueOnce({ created: 1, updated: 0, unresolvedDeviations: [], depositedAt: "2026-08-24T14:06:00+00:00" });
    const user = userEvent.setup();
    renderView(apiPayload);

    // Je choisis une équipe pour A seulement ; B reste « Ne pas créer ».
    await pickListboxOption(user, /Créer le match vs BRON BASKET/i, "SM1"); // team-1
    await user.click(screen.getByRole("button", { name: "Intégrer" }));

    await waitFor(() => expect(applyFfbbRencontres).toHaveBeenCalledOnce());
    expect(applyFfbbRencontres).toHaveBeenCalledWith([], [{ rencontreId: "renc-a", teamId: "team-1" }]);
    // FALSIFICATION — renc-b (laissé « Ne pas créer ») n'est jamais envoyé.
    const [, creations] = applyFfbbRencontres.mock.calls[0];
    expect(creations).not.toContainEqual(expect.objectContaining({ rencontreId: "renc-b" }));
    // Renvoi vers la file après intégration.
    expect(await screen.findByText("FILE IMPORTER")).toBeInTheDocument();
  });

  it("rien à intégrer (aucun choix) → « Intégrer » désactivé", () => {
    renderView(apiPayload);
    expect(screen.getByRole("button", { name: "Intégrer" })).toBeDisabled();
  });
});
