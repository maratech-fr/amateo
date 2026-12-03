import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";

import { PLANNING_TEXTS } from "./texts";
import { ApplyPendingChangesDialog, type OrphanImpact, ValidateDialog } from "./ValidateDialog";

const readyImpact = (over: Partial<OrphanImpact> = {}): OrphanImpact => ({
  orphanCount: 0,
  declaredCount: 0,
  loading: false,
  failed: false,
  onRetry: vi.fn(),
  ...over,
});

function renderDialog(orphan: OrphanImpact, over: { busy?: boolean; onConfirm?: () => void } = {}) {
  const onConfirm = over.onConfirm ?? vi.fn();
  render(<ValidateDialog hasAlerts={false} missingSessions={[]} siblingCount={0} busy={over.busy ?? false} orphan={orphan} onConfirm={onConfirm} onCancel={vi.fn()} />);
  return { onConfirm };
}

describe("ValidateDialog — l'annonce « salle perdue » (P2-52)", () => {
  it("N=0 : AUCUNE annonce de salle perdue, et Valider est actif — le geste part comme aujourd'hui", () => {
    renderDialog(readyImpact({ orphanCount: 0 }));
    // Falsification : pas un mot de perte de salle quand rien n'est concerné (aucun bruit préventif).
    expect(screen.queryByText(/perdr(a|ont)/)).toBeNull();
    const valider = screen.getByRole("button", { name: "Valider" });
    expect(valider).toBeEnabled();
  });

  it("N>0 : l'annonce apparaît, avec le nombre et le sous-ensemble déjà déclaré", () => {
    renderDialog(readyImpact({ orphanCount: 3, declaredCount: 2 }));
    expect(screen.getByText(/3 matchs perdront leur gymnase/)).toBeInTheDocument();
    expect(screen.getByText(/dont 2 déjà déclarés à la fédération/)).toBeInTheDocument();
    // La phrase PARTAGÉE de re-soumission (composant `DeclaredFixturesNotice`) — unique.
    expect(screen.getByText(/matchs déjà déclarés à la fédération devront être re-soumis/)).toBeInTheDocument();
    // Récupérable : le ton reste « à placer », horaire conservé.
    expect(screen.getByText(/repasseront « à placer », leur horaire conservé/)).toBeInTheDocument();
  });

  it("N>0 sans match déclaré : l'annonce n'ajoute jamais « dont 0 »", () => {
    renderDialog(readyImpact({ orphanCount: 1, declaredCount: 0 }));
    expect(screen.getByText(/1 match perdra son gymnase\./)).toBeInTheDocument();
    expect(screen.queryByText(/déjà déclaré/)).toBeNull();
  });

  it("impact EN VOL : Valider est désactivé et la vérification est annoncée", () => {
    renderDialog(readyImpact({ loading: true }));
    expect(screen.getByRole("button", { name: "Valider" })).toBeDisabled();
    expect(screen.getByText(/Vérification des matchs concernés…/)).toBeInTheDocument();
  });

  it("impact EN ÉCHEC : Valider reste désactivé, l'échec est dit, et Réessayer relance", async () => {
    const user = userEvent.setup();
    const onRetry = vi.fn();
    renderDialog(readyImpact({ failed: true, onRetry }));
    expect(screen.getByRole("button", { name: "Valider" })).toBeDisabled();
    expect(screen.getByText(/Vérification impossible pour l'instant/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Réessayer" }));
    expect(onRetry).toHaveBeenCalledOnce();
  });

  it("ne laisse JAMAIS confirmer sur un impact inconnu — le clic Valider n'appelle rien en vol", async () => {
    const user = userEvent.setup();
    const { onConfirm } = renderDialog(readyImpact({ loading: true }));
    await user.click(screen.getByRole("button", { name: "Valider" }));
    expect(onConfirm).not.toHaveBeenCalled();
  });
});

/**
 * Lot 11, tranche 1d — le bandeau « ce qui change » nomme un changement de passerelle d'un planning (famille servie
 * `PlanTeamLink` : case cochée, décochée, retirée, intensité) ; il ne tombe jamais dans la ligne générique qui le
 * dirait « réglage de bien-être ». Le libellé lui-même se prouve par captures (plan §6).
 */
describe("ValidateDialog — la ligne d'une passerelle du planning (lot 11)", () => {
  it.each([1, 3])("famille PlanTeamLink, %i changement(s) : sa propre ligne, jamais la ligne générique", (count) => {
    render(
      <ValidateDialog
        hasAlerts={false}
        missingSessions={[]}
        siblingCount={0}
        busy={false}
        orphan={readyImpact()}
        announcement={{ changes: [{ family: "PlanTeamLink", count, cold: false }], coachChanges: [] }}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );

    const line = screen.getByRole("listitem");
    expect(line.textContent).not.toBe(PLANNING_TEXTS.validateChangeLine("famille-sans-ligne", count));
  });
});

/**
 * Lot 12, PR 2 (plan §6) — les lignes de coach disent combien de séances changent de coach, une par ligne servie
 * (`coachChanges` = `SessionCoaches::gapOf`), même quand aucune ligne de réglage ne change : elles ne dépendent plus d'une
 * ligne `TeamCoach`. Dialogue « Valider » (saison comme période) et fenêtre « Ne pas retravailler le planning ».
 * Jumeau serveur, cité : `valider-des-modifications-sans-regenerer.feature` (ligne 10 du plan). Le libellé exact se
 * prouve par captures ; ici, la ligne de la clé s'affiche et la clé porte le compte.
 */
describe("ValidateDialog — les lignes de coach comptées en séances (lot 12)", () => {
  // Noms en un mot : l'écran insère une espace insécable dans un nom composé.
  const coachChanges = [
    { teamId: "t-u11f", teamName: "U11F", coachId: "c-paulette", coachName: "Paulette", sessions: 4 },
    { teamId: "t-u11f", teamName: "U11F", coachId: "c-marc", coachName: "Marc", sessions: 1 },
    { teamId: "t-u13m", teamName: "U13M", coachId: null, coachName: null, sessions: 2 },
  ];

  it("la clé d'une ligne de coach porte le nombre de séances", () => {
    expect(PLANNING_TEXTS.coachTakesOver("U11F", "Paulette", 1)).not.toBe(PLANNING_TEXTS.coachTakesOver("U11F", "Paulette", 3));
    expect(PLANNING_TEXTS.coachTakesOver("U11F", "Paulette", 3)).toContain("3");
    expect(PLANNING_TEXTS.noMainCoachAnyMore("U11F", 1)).not.toBe(PLANNING_TEXTS.noMainCoachAnyMore("U11F", 3));
    expect(PLANNING_TEXTS.noMainCoachAnyMore("U11F", 3)).toContain("3");
  });

  it.each([true, false])("dialogue « Valider » (saison : %s) : une ligne par coach servi, sans ligne TeamCoach", (isSeason) => {
    render(
      <ValidateDialog
        hasAlerts={false}
        missingSessions={[]}
        siblingCount={0}
        busy={false}
        orphan={readyImpact()}
        isSeason={isSeason}
        announcement={{ changes: [], coachChanges }}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );

    expect(screen.getByText(PLANNING_TEXTS.validateChangesHeader)).toBeInTheDocument();
    expect(screen.getByText(PLANNING_TEXTS.coachTakesOver("U11F", "Paulette", 4))).toBeInTheDocument();
    expect(screen.getByText(PLANNING_TEXTS.coachTakesOver("U11F", "Marc", 1))).toBeInTheDocument();
    expect(screen.getByText(PLANNING_TEXTS.noMainCoachAnyMore("U13M", 2))).toBeInTheDocument();
  });

  it("fenêtre « Ne pas retravailler le planning » : une ligne par coach servi, sans ligne TeamCoach", () => {
    render(
      <ApplyPendingChangesDialog
        impact={{ orphanedFixtures: 0, declaredOrphanedFixtures: 0, changes: [], changesToken: "jeton", coachChanges, incoherences: [], missingSessions: [], checkInconclusive: false, checkPerformed: true }}
        loading={false}
        failed={false}
        busy={false}
        onRetry={vi.fn()}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );

    const dialog = screen.getByRole("dialog", { name: PLANNING_TEXTS.applyPendingChangesTitle });
    expect(within(dialog).getByText(PLANNING_TEXTS.coachTakesOver("U11F", "Paulette", 4))).toBeInTheDocument();
    expect(within(dialog).getByText(PLANNING_TEXTS.coachTakesOver("U11F", "Marc", 1))).toBeInTheDocument();
    expect(within(dialog).getByText(PLANNING_TEXTS.noMainCoachAnyMore("U13M", 2))).toBeInTheDocument();
  });
});
