import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";

import type { Venue } from "@/shared/structure/venues";
import { ReservationPanel } from "./ReservationPanel";

// Les hooks de données sont mockés : ce test ne porte que sur le TEXTE d'intro du panneau
// (la survie des verrous à la régénération), pas sur la grille elle-même.
// Chantier Membre (PR 2) : les cas de ce fichier sont joués en gestionnaire (`useCanManage`).
vi.mock("@/shared/session/queries", async (importOriginal) => ({ ...(await importOriginal<typeof import("@/shared/session/queries")>()), useCanManage: () => true }));
vi.mock("../queries", () => ({
  useGridSlots: () => ({ data: [] }),
  useReservations: () => ({ data: [] }),
  useSharedTrainingBlocks: () => ({ data: [] }),
  useVenueTravelTimes: () => ({ data: [] }),
  useTeamSoloBudgets: () => ({ data: [], isPending: false, isError: false, refetch: vi.fn() }),
  useWizardConstraints: () => ({ data: [] }),
}));
vi.mock("@/shared/structure/coaches", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/coaches")>()),
  useTeamCoaches: () => ({ data: new Map(), isPending: false, isError: false, refetch: vi.fn() }),
  useCoachPlayers: () => ({ data: [] }),
  useCoaches: () => ({ data: [] }),
}));

vi.mock("@/features/cockpit/queries", () => ({
  useEntryConflicts: () => ({ data: { closures: [] }, isError: false, refetch: vi.fn() }),
}));

const venue: Venue = { id: "v1", name: "Gymnase A", color: "#00aa00", canSplit: false, isActive: true, externalLabels: [] } as Venue;

describe("ReservationPanel — l'intro énonce la survie des verrous", () => {
  it("dit que les réservations survivent aux régénérations", () => {
    render(<ReservationPanel teams={[]} tiers={[]} venues={[venue]} schedulePlanId={null} />);

    // Le verrou HARD était déjà annoncé « honoré à la génération » ; il l'est AUSSI aux
    // régénérations — c'est ce que ce lot ajoute à l'écran.
    expect(screen.getByText(/régénér/i)).toBeInTheDocument();
  });
});
