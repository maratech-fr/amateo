import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";

import type { UncheckImpact } from "../api";
import { TEAMS_TEXTS } from "../texts/teams";
import { UncheckTeamDialog } from "./UncheckTeamDialog";

/**
 * PROMESSE (lot 6, PR 8d, ligne 55 du plan `specs/evolution/lot-conception-6-les-gestes-et-les-ecrans.md`) : la fenêtre
 * « décocher une équipe » ne laisse jamais décocher à l'aveugle — « Décocher » reste inactif tant que l'annonce du serveur
 * (`GET /api/plan_teams/{id}/uncheck-impact`) n'a pas répondu, et un échec de lecture se dit au lieu de passer pour
 * « rien ne la concerne ». Ce que l'annonce compte est prouvé côté serveur
 * (`backend/features/chaque-planning-vit-dans-sa-bulle.feature`, « Décocher une équipe annonce… ») ; que la fenêtre ne
 * s'ouvre que si quelque chose concerne l'équipe : `TeamsStep.plan.test.tsx` (troisième cas de la ligne 55).
 */

const impact = (lines: UncheckImpact["lines"]): UncheckImpact => ({ lines });
const reservation = { key: "plan_team_reservation", count: 1, one: "créneau réservé", many: "créneaux réservés", effect: "removed" as const };
const rule = { key: "plan_team_rule", count: 2, one: "règle", many: "règles", effect: "dormant" as const };

describe("UncheckTeamDialog", () => {
  it("« Décocher » est inactif tant que l'annonce n'a pas répondu, puis décoche ce qu'elle a annoncé", async () => {
    const user = userEvent.setup();
    const onConfirm = vi.fn();
    const { rerender } = render(<UncheckTeamDialog open teamName="U17F1" impactLoading onConfirm={onConfirm} onCancel={vi.fn()} />);

    const confirm = screen.getByRole("button", { name: TEAMS_TEXTS.uncheckConfirm });
    expect(confirm).toBeDisabled();
    await user.click(confirm);
    expect(onConfirm).not.toHaveBeenCalled();

    rerender(<UncheckTeamDialog open teamName="U17F1" impact={impact([reservation, rule])} onConfirm={onConfirm} onCancel={vi.fn()} />);

    // Les lignes et leurs libellés viennent du serveur, au singulier ou au pluriel selon le compte.
    expect(screen.getByText(/1 créneau réservé/)).toBeInTheDocument();
    expect(screen.getByText(/2 règles/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: TEAMS_TEXTS.uncheckConfirm }));
    expect(onConfirm).toHaveBeenCalledOnce();
  });

  it("un échec de lecture de l'annonce se dit, et « Décocher » reste inactif", async () => {
    const onConfirm = vi.fn();
    render(<UncheckTeamDialog open teamName="U17F1" impactFailed onConfirm={onConfirm} onCancel={vi.fn()} />);

    expect(screen.getByText(TEAMS_TEXTS.uncheckImpactLoadError)).toBeInTheDocument();
    const confirm = screen.getByRole("button", { name: TEAMS_TEXTS.uncheckConfirm });
    expect(confirm).toBeDisabled();
    await userEvent.click(confirm);
    expect(onConfirm).not.toHaveBeenCalled();
  });
});
