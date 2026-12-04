import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import type { DeletionImpact } from "@/shared/api/deletionImpact";

import { DeletePlanningButton } from "./DeletePlanningButton";
import { COCKPIT_TEXTS } from "./texts";

const deleteMutate = vi.fn();
let planData: { id: string } | null | undefined = { id: "pl1" };
let schedulesData: { schedulePlanId: string | null }[] | undefined = [];
// Lot 6, PR 9 — l'annonce servie par `GET /api/calendar_entries/{id}/deletion-impact` (par défaut : rien de fort).
const QUIET_IMPACT: DeletionImpact = { blocked: false, reason: null, lines: [], plans: [], placedFixtures: 0, declaredFixtures: 0, playedFixtures: 0, strong: false, confirmToken: "", lockedSessions: [] };
let impactData: DeletionImpact = QUIET_IMPACT;

vi.mock("./queries", () => ({
  useDeleteEntry: () => ({ mutate: deleteMutate, isPending: false }),
  useSchedulePlanForEntry: (id: string | null) => ({ data: null !== id ? planData : undefined }),
  useCalendarEntryDeletionImpact: (id: string | null) => ({ data: null !== id ? impactData : undefined, isLoading: false, isError: false }),
}));
vi.mock("@/features/planning/queries", () => ({ useSchedules: () => ({ data: schedulesData }) }));
// Chantier Membre (PR 2) : `useCanManage` piloté par cas (gestionnaire par défaut) ; le reste de la session reste réel.
const session = vi.hoisted(() => ({ canManage: true }));
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useCanManage: () => session.canManage,
}));

beforeEach(() => {
  deleteMutate.mockReset();
  planData = { id: "pl1" };
  schedulesData = [];
  impactData = QUIET_IMPACT;
});

describe("DeletePlanningButton", () => {
  it("confirms BEFORE deleting (nothing removed on the first click)", async () => {
    render(<DeletePlanningButton calendarEntryId="e1" title="Vacances Toussaint" />);

    await userEvent.click(screen.getByRole("button", { name: "Supprimer Vacances Toussaint" }));
    expect(deleteMutate).not.toHaveBeenCalled();
    expect(screen.getByText(/Supprimer « Vacances Toussaint » \?/)).toBeInTheDocument();
  });

  it("warns about the cascade when the plan carries generated versions", async () => {
    schedulesData = [{ schedulePlanId: "pl1" }]; // une version pend au plan
    render(<DeletePlanningButton calendarEntryId="e1" title="Gym fermé" />);

    await userEvent.click(screen.getByRole("button", { name: "Supprimer Gym fermé" }));
    expect(screen.getByText(/son plan et toutes ses versions/i)).toBeInTheDocument();
  });

  it("keeps a benign message when the plan carries no version", async () => {
    schedulesData = []; // plan vide
    render(<DeletePlanningButton calendarEntryId="e1" title="Vacances Noël" />);

    await userEvent.click(screen.getByRole("button", { name: "Supprimer Vacances Noël" }));
    expect(screen.getByText(/sera retiré/i)).toBeInTheDocument();
    expect(screen.queryByText(/toutes ses versions/i)).not.toBeInTheDocument();
  });

  it("deletes the calendar entry and fires onDeleted on confirm", async () => {
    deleteMutate.mockImplementation((_vars: { id: string; confirm?: string }, opts?: { onSuccess?: () => void }) => opts?.onSuccess?.());
    const onDeleted = vi.fn();
    render(<DeletePlanningButton calendarEntryId="e1" title="Vacances Toussaint" onDeleted={onDeleted} />);

    await userEvent.click(screen.getByRole("button", { name: "Supprimer Vacances Toussaint" }));
    // Bouton « Supprimer » de la confirmation (le second, dans le dialogue).
    await userEvent.click(screen.getByRole("button", { name: "Supprimer" }));
    expect(deleteMutate).toHaveBeenCalledWith({ id: "e1", confirm: undefined }, expect.anything());
    expect(onDeleted).toHaveBeenCalled();
  });

  /**
   * Lot 6, PR 9 (« Rouvrir » retiré) — supprimer une période au planning VALIDÉ : la fenêtre dit ce que le serveur
   * annonce (le planning validé sera effacé), ne se confirme qu'une fois « supprimer » écrit, et envoie le jeton de
   * l'annonce. Jumeau serveur : `backend/tests/Security/ValidatedPeriodDeletionTest.php` (409 sans jeton, rien d'effacé).
   */
  it("période validée : l'annonce du serveur s'affiche et la suppression part avec son jeton", async () => {
    const user = userEvent.setup();
    impactData = { ...QUIET_IMPACT, strong: true, confirmToken: "jeton-e1", lines: [{ key: "validated_period_plan", count: 1, one: "planning validé effacé", many: "plannings validés effacés" }] };
    render(<DeletePlanningButton calendarEntryId="e1" title="Vacances Toussaint" />);

    await user.click(screen.getByRole("button", { name: COCKPIT_TEXTS.deletePlanningAria("Vacances Toussaint") }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText(/planning validé effacé/)).toBeInTheDocument();
    const confirm = within(dialog).getByRole("button", { name: COCKPIT_TEXTS.delete });
    expect(confirm, "un geste qui efface un planning validé ne se confirme pas d'un clic").toBeDisabled();

    await user.type(within(dialog).getByRole("textbox"), "supprimer");
    await user.click(confirm);
    expect(deleteMutate).toHaveBeenCalledWith({ id: "e1", confirm: "jeton-e1" }, expect.anything());
  });

  /** Lot 6, PR 9 — une période non validée se supprime comme avant : un clic, aucun mot à écrire, aucun jeton envoyé (témoin du cas ci-dessus). */
  it("période non validée : un clic suffit, sans jeton", async () => {
    const user = userEvent.setup();
    render(<DeletePlanningButton calendarEntryId="e1" title="Vacances Noël" />);

    await user.click(screen.getByRole("button", { name: COCKPIT_TEXTS.deletePlanningAria("Vacances Noël") }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).queryByRole("textbox")).not.toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: COCKPIT_TEXTS.delete }));
    expect(deleteMutate).toHaveBeenCalledWith({ id: "e1", confirm: undefined }, expect.anything());
  });

  /** Chantier Membre (PR 2) : un Membre ne supprime aucun planning — le bouton n'existe pas pour lui (témoin : cas ci-dessus). */
  it("Membre : aucun bouton de suppression", () => {
    session.canManage = false;
    try {
      render(<DeletePlanningButton calendarEntryId="e1" title="Vacances Toussaint" />);
      expect(screen.queryByRole("button", { name: "Supprimer Vacances Toussaint" })).not.toBeInTheDocument();
    } finally {
      session.canManage = true;
    }
  });
});
