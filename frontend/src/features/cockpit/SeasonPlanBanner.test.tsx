import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter } from "react-router";
import { describe, expect, it, vi } from "vitest";

import type { Schedule } from "@/features/planning/api";

// Stub the modal (its own deps — ExportMenu/useVenues/store — are tested apart).
vi.mock("./SeasonSchedulesModal", () => ({
  SeasonSchedulesModal: ({ onClose }: { onClose: () => void }) => (
    <div role="dialog">
      Plannings de la saison
      <button onClick={onClose}>Fermer</button>
    </div>
  ),
}));
// Compte des plannings pilotable par cas (D4 « nom unique ») ; 2 plannings dont 1 de période par défaut.
const counts = vi.hoisted(() => ({ value: { total: 2, overlays: 1, openOverlays: 0 } }));
vi.mock("./seasonPlannings", () => ({ seasonPlanCounts: () => counts.value }));
let plansData: unknown[] = [];
vi.mock("./queries", () => ({ useSchedulePlans: () => ({ data: plansData }) }));
// P4-269 — le bandeau résume le radar « personne à deux endroits » du planning en vigueur.
let placedConflictsData: { conflicts: { personId: string }[]; relays?: { personId: string; personName: string; lateMinutes: number; adjointName: string }[] } | undefined = { conflicts: [] };
// Lot 5, PR 5 : ce qui attend la validation du planning de saison (`GET /api/schedule_plans/{id}/pending-changes`).
let pendingChangesData: { pending: boolean; hasWorkVersion: boolean; changes: { family: string; count: number; cold: boolean }[]; review?: "structure" | "settings" | null; canApply?: boolean; canRework?: boolean } | undefined = { pending: false, hasWorkVersion: false, changes: [] };
vi.mock("@/features/planning/queries", () => ({ usePlacedConflicts: () => ({ data: placedConflictsData }), usePendingChanges: () => ({ data: pendingChangesData }) }));
// Le bandeau lit le NOM du plan sur me.seasonPlan (retour fondateur 2026-07-18).
// Chantier Membre (PR 2) : `useCanManage` piloté par cas (gestionnaire par défaut).
const session = vi.hoisted(() => ({ canManage: true }));
vi.mock("@/shared/session/queries", () => ({
  useMe: () => ({ data: { seasonPlan: { name: "Planning de la saison 2026-2027" } } }),
  useCanManage: () => session.canManage,
}));

const navigate = vi.fn();
vi.mock("react-router", async (orig) => ({ ...(await orig<typeof import("react-router")>()), useNavigate: () => navigate }));

const chosen: Schedule = { id: "b1", name: "Socle", status: "COMPLETED", score: 9011, createdAt: "", updatedAt: "", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true };

import { SeasonPlanBanner } from "./SeasonPlanBanner";
import { COCKPIT_TEXTS } from "./texts";
import { useWizardStore } from "@/features/wizard/store";

function renderBanner(socleValidated = true) {
  return render(
    <MemoryRouter>
      <SeasonPlanBanner schedules={[chosen]} socleValidated={socleValidated} />
    </MemoryRouter>,
  );
}

describe("SeasonPlanBanner", () => {
  // Décision fondateur 2026-09-28 : le bandeau offre « Modifier les données du club » DÈS QUE le
  // socle est validé — compléter le modèle (coachs tardifs, équipes, gymnases) sans « Rouvrir ».
  it("offers « Modifier les données du club » when the socle is validated", () => {
    renderBanner();
    expect(screen.getByRole("button", { name: "Ouvrir" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Modifier les données du club" })).toBeInTheDocument();
  });

  it("hides « Modifier les données du club » while the socle is NOT validated (still edited in the wizard)", () => {
    renderBanner(false);
    expect(screen.getByRole("button", { name: "Ouvrir" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Modifier les données/ })).not.toBeInTheDocument();
  });

  it("« Modifier les données du club » opens the wizard on the Équipes step, out of any period mode", async () => {
    // Un mode période résiduel ferait éditer la PÉRIODE, pas la saison : le geste sort du mode
    // période et vise l'étape Équipes (décision fondateur), puis ouvre le wizard.
    useWizardStore.setState({ mode: "period", calendarEntryId: "entry-x", stepId: "constraints" });
    renderBanner();
    await userEvent.click(screen.getByRole("button", { name: "Modifier les données du club" }));
    expect(navigate).toHaveBeenCalledWith("/wizard");
    expect(useWizardStore.getState().mode).toBe("season");
    expect(useWizardStore.getState().stepId).toBe("teams");
  });

  it("n'affiche PAS le score du solveur (P4-39, décision fermée)", () => {
    // La fixture porte `score: 9011` : si le bandeau le remettait, ce test le verrait.
    // Sans lui, le retrait n'était gardé nulle part — une décision fermée que rien
    // n'empêchait de défaire par accident (revue #350).
    renderBanner();

    expect(screen.queryByText(/score/i)).not.toBeInTheDocument();
    expect(screen.queryByText(/9011/)).not.toBeInTheDocument();
    // …et le statut, lui, reste : on retire le score, pas la ligne qui le portait.
    expect(screen.getByText(/Terminé/)).toBeInTheDocument();
  });

  it("titles the strip with the plan's REAL name, not a generic label", () => {
    renderBanner();
    expect(screen.getByText("Planning de la saison 2026-2027")).toBeInTheDocument();
    expect(screen.queryByText("Planning de saison")).not.toBeInTheDocument();
  });

  /**
   * D4 « nom unique » : le sous-titre compte les « plannings de période » (pluriel et « en cours »
   * portés par la clé), jamais des « plannings secondaires » ; à zéro, il n'en dit rien.
   */
  it("compte les plannings de période dans le sous-titre, sous leur seul nom", () => {
    try {
      counts.value = { total: 3, overlays: 2, openOverlays: 1 };
      const { unmount } = renderBanner();
      expect(document.body).toHaveTextContent(COCKPIT_TEXTS.periodPlanCount(2, 1));
      expect(document.body).not.toHaveTextContent(/secondaire/i);
      unmount();

      counts.value = { total: 1, overlays: 0, openOverlays: 0 };
      renderBanner();
      expect(document.body).not.toHaveTextContent(/planning de période|plannings de période/);
    } finally {
      counts.value = { total: 2, overlays: 1, openOverlays: 0 };
    }
  });

  it("la clé du compte accorde le pluriel et nomme les plannings « de période »", () => {
    expect(COCKPIT_TEXTS.periodPlanCount(1, 0)).toMatch(/\b1 planning de période\b/);
    expect(COCKPIT_TEXTS.periodPlanCount(1, 0)).not.toMatch(/en cours/);
    expect(COCKPIT_TEXTS.periodPlanCount(2, 1)).toMatch(/\b2 plannings de période \(1 en cours\)/);
  });

  it("« Ouvrir » navigates to the planning (validated socle)", async () => {
    renderBanner();
    await userEvent.click(screen.getByRole("button", { name: "Ouvrir" }));
    expect(navigate).toHaveBeenCalledWith("/planning");
  });

  it("« Tous les plannings (N) » opens the plannings modal, counting distinct plannings", async () => {
    plansData = [];
    renderBanner();
    await userEvent.click(screen.getByRole("button", { name: /Tous les plannings \(2\)/ }));
    expect(screen.getByRole("dialog")).toHaveTextContent("Plannings de la saison");
  });

  // P4-266 — la pastille « à régénérer » du bandeau a été RETIRÉE : la péremption se dérive de
  // l'empreinte de structure servie par plan (affichée sur l'écran Planning). Ses ex-tests P4-173
  // sont supprimés avec elle.

  it("P4-269 — shows a pill counting the DISTINCT people caught in a live conflict", () => {
    // Deux conflits mais UNE seule personne (elle est prise dans les deux) → « 1 personne ».
    placedConflictsData = { conflicts: [{ personId: "anna" }, { personId: "anna" }, { personId: "bob" }] };
    renderBanner();
    expect(screen.getByText("2 personnes à deux endroits")).toBeInTheDocument();
    placedConflictsData = { conflicts: [] };
  });

  it("P4-269 — no pill when nobody is double-booked", () => {
    placedConflictsData = { conflicts: [] };
    renderBanner();
    expect(screen.queryByText(/à deux endroits/)).not.toBeInTheDocument();
  });

  it("chantier H — surface les RELAIS d'adjoint, sans les compter comme des conflits", () => {
    // Un relais (retard toléré ouvert par un adjoint) : le bandeau le signale, MAIS il n'entre PAS
    // dans le compte des conflits « à deux endroits » (zéro conflit ici → aucune pastille conflit).
    placedConflictsData = { conflicts: [], relays: [{ personId: "sebastien", personName: "Sébastien", lateMinutes: 30, adjointName: "Jules" }] };
    renderBanner();
    expect(screen.queryByText(/à deux endroits/)).not.toBeInTheDocument();
    expect(screen.getByText(/relais/i)).toBeInTheDocument();
    placedConflictsData = { conflicts: [] };
  });

  /**
   * Lot 5, PR 5, ligne 33 du plan : le bandeau du cockpit dit quand des modifications attendent la validation du
   * planning de saison, et ne dit rien quand rien n'attend. Jumeau Behat, cité : `chaque-planning-vit-dans-sa-bulle.feature`,
   * « L'écran sait quand des modifications attendent la validation ».
   */
  it("lot 5 — signale les modifications en attente de validation, et seulement quand il y en a", () => {
    try {
      pendingChangesData = { pending: true, hasWorkVersion: true, changes: [] };
      const { unmount } = renderBanner();
      expect(screen.getByText(COCKPIT_TEXTS.pendingChangesPill)).toBeInTheDocument();
      unmount();

      pendingChangesData = { pending: false, hasWorkVersion: false, changes: [] };
      renderBanner();
      expect(screen.queryByText(COCKPIT_TEXTS.pendingChangesPill)).not.toBeInTheDocument();
    } finally {
      pendingChangesData = { pending: false, hasWorkVersion: false, changes: [] };
    }
  });

  /**
   * Lot 12, PR 2 (plan §6) — l'accueil dit « À revoir » quand `pending-changes` sert un `review` (structure ou réglages),
   * à la place de la pastille « en attente » ; sans `review`, la pastille « en attente » reste pour `pending`.
   */
  it.each(["structure", "settings"] as const)("lot 12 — review « %s » : la pastille « À revoir », pas « en attente »", (review) => {
    try {
      pendingChangesData = { pending: true, hasWorkVersion: false, changes: [], review, canApply: true, canRework: true };
      renderBanner();
      expect(screen.getByText(COCKPIT_TEXTS.toReviewPill)).toBeInTheDocument();
      expect(screen.queryByText(COCKPIT_TEXTS.pendingChangesPill)).not.toBeInTheDocument();
    } finally {
      pendingChangesData = { pending: false, hasWorkVersion: false, changes: [] };
    }
  });

  it("lot 12 — sans review, « en attente » pour pending et jamais « À revoir »", () => {
    try {
      pendingChangesData = { pending: true, hasWorkVersion: true, changes: [], review: null, canApply: false, canRework: false };
      renderBanner();
      expect(screen.getByText(COCKPIT_TEXTS.pendingChangesPill)).toBeInTheDocument();
      expect(screen.queryByText(COCKPIT_TEXTS.toReviewPill)).not.toBeInTheDocument();
    } finally {
      pendingChangesData = { pending: false, hasWorkVersion: false, changes: [] };
    }
  });

  /**
   * Chantier Membre (PR 2) : un Membre OUVRE le planning de la saison (lecture) mais ne se voit
   * jamais offrir « Modifier les données du club » (témoin : premier cas du fichier, socle validé).
   */
  it("Membre : « Ouvrir » reste, « Modifier les données du club » disparaît", () => {
    session.canManage = false;
    try {
      renderBanner();
      expect(screen.getByRole("button", { name: "Ouvrir" })).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: "Modifier les données du club" })).not.toBeInTheDocument();
    } finally {
      session.canManage = true;
    }
  });
});
