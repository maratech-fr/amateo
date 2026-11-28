import { fireEvent, screen } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import type { RuleIntensity } from "@/shared/lib/ruleIntensity";
import { renderWithProviders } from "@/test/utils";

import type { VenueTravelRuleSetting, VenueTravelTime } from "../api";
import { IMPLICIT_RULES_TEXTS as T } from "../texts/implicitRules";

const matrixState: { data: VenueTravelTime[] } = { data: [] };
// La règle du planning de saison (`settingState`) et celle du plan de période affiché (`periodSettingState`).
const settingState: { data: VenueTravelRuleSetting | undefined } = { data: undefined };
const periodSettingState: { data: VenueTravelRuleSetting | undefined } = { data: undefined };
const readonlyState: { value: boolean } = { value: false };
const canManageState: { value: boolean } = { value: true };
// Le plan que chaque lecture de la règle demande : le mock HONORE son argument, sans quoi « l'encart lit la règle du
// plan affiché » serait inobservable.
const travelReads: unknown[] = [];
const updateMutate = vi.fn();

vi.mock("../queries", () => ({
  useVenueTravelTimes: () => ({ data: matrixState.data }),
  // `enabled` est ignoré ici : le test pilote directement les deux états.
  useTravelRuleSetting: (schedulePlanId?: unknown) => {
    travelReads.push(schedulePlanId);
    return { data: "string" === typeof schedulePlanId ? periodSettingState.data : settingState.data };
  },
  useUpdateTravelRuleSetting: () => ({ mutate: updateMutate, isPending: false }),
}));

vi.mock("@/shared/session/queries", () => ({ useCanManage: () => canManageState.value,
  useWorkingSeason: () => ({ isReadonly: readonlyState.value }),
}));

import { TravelRuleNotice } from "./ImplicitRulesPanel";

const row: VenueTravelTime = { id: "r1", venueAId: "v1", venueBId: "v2", drivingMinutes: 15, walkingMinutes: null, drivingSource: "AUTO", walkingSource: null };
const setting = (intensity: RuleIntensity, tolerance = 20, def = 20): VenueTravelRuleSetting => ({
  ruleKey: "travelTime",
  intensity,
  toleranceMinutes: tolerance,
  defaultMinutes: def,
  isDefault: "PREFERRED" === intensity && 20 === tolerance && 20 === def,
});

beforeEach(() => {
  matrixState.data = [];
  settingState.data = undefined;
  periodSettingState.data = undefined;
  readonlyState.value = false;
  canManageState.value = true;
  travelReads.length = 0;
  updateMutate.mockClear();
});

// Lot 9, PR 3 (ligne 21 du plan) : la règle de trajet est propre à chaque plan ; l'encart règle celle du plan affiché.
describe("TravelRuleNotice — la règle du plan affiché", () => {
  it("dans des vacances, lit et écrit la règle de leur plan, pas celle du planning de saison", () => {
    matrixState.data = [row];
    settingState.data = setting("HARD");
    periodSettingState.data = setting("PREFERRED");
    renderWithProviders(<TravelRuleNotice schedulePlanId="plan-noel" />);

    expect(travelReads).toContain("plan-noel");
    expect(screen.getByRole("button", { name: T.travelCranOf(T.cranPreferred) })).toHaveAttribute("aria-pressed", "true");
    fireEvent.click(screen.getByRole("button", { name: T.travelCranOf(T.cranMandatory) }));
    expect(updateMutate).toHaveBeenCalledWith({ intensity: "HARD", toleranceMinutes: 20, defaultMinutes: 20, schedulePlanId: "plan-noel" });
  });

  it("dans des vacances, montre en repère la règle du planning de saison ; dans le planning de saison, aucun repère", () => {
    matrixState.data = [row];
    settingState.data = setting("HARD", 10, 15);
    periodSettingState.data = setting("PREFERRED");
    const { unmount } = renderWithProviders(<TravelRuleNotice schedulePlanId="plan-noel" />);
    expect(screen.getByText(T.travelSeasonReference(T.cranMandatory, 10, 15))).toBeInTheDocument();
    unmount();

    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    expect(screen.queryByText(T.travelSeasonReference(T.cranMandatory, 10, 15))).toBeNull();
  });

  it("Membre : dans des vacances, la règle se lit et ne se règle pas", () => {
    matrixState.data = [row];
    settingState.data = setting("PREFERRED");
    periodSettingState.data = setting("HARD", 10, 15);
    canManageState.value = false;
    renderWithProviders(<TravelRuleNotice schedulePlanId="plan-noel" />);

    for (const cran of [T.cranMandatory, T.cranPreferred, T.cranIgnored]) {
      expect(screen.getByRole("button", { name: T.travelCranOf(cran) })).toBeDisabled();
    }
    expect(screen.getByRole("spinbutton", { name: T.travelToleranceAria })).toBeDisabled();
    expect(screen.getByRole("spinbutton", { name: T.travelDefaultAria })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: T.travelCranOf(T.cranPreferred) }));
    expect(updateMutate).not.toHaveBeenCalled();
  });
});

describe("TravelRuleNotice — cran + battement toléré + temps par défaut", () => {
  it("ABSENTE tant qu'aucune ligne de matrice n'existe", () => {
    matrixState.data = [];
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    expect(screen.queryByText("Trajet entre gymnases")).toBeNull();
    expect(screen.queryByLabelText("Niveau de la règle de trajet entre gymnases")).toBeNull();
  });

  it("PRÉSENTE dès qu'une ligne existe — trois crans, pastille « Active », champs à 20/20", () => {
    matrixState.data = [row];
    settingState.data = setting("PREFERRED");
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    expect(screen.getByText("Trajet entre gymnases")).toBeInTheDocument();
    expect(screen.getByLabelText("Ignorée — trajet entre gymnases")).toHaveAttribute("aria-pressed", "false");
    expect(screen.getByLabelText("Souhaitée — trajet entre gymnases")).toHaveAttribute("aria-pressed", "true");
    expect(screen.getByLabelText("Obligatoire — trajet entre gymnases")).toHaveAttribute("aria-pressed", "false");
    expect(screen.getByText("Active")).toBeInTheDocument();
    expect(screen.getByLabelText<HTMLInputElement>("Battement toléré, en minutes").value).toBe("20");
    expect(screen.getByLabelText<HTMLInputElement>("Temps par défaut pour un couple de gymnases sans temps, en minutes").value).toBe("20");
  });

  it("la pastille « Active » n'a pas `text-accent` sur son texte (repli AA, StatusPill accent, P4-178)", () => {
    matrixState.data = [row];
    settingState.data = setting("PREFERRED");
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    const active = screen.getByText("Active");
    expect(active).not.toHaveClass("text-accent");
  });

  it("reflète l'intensité stockée HARD sur le cran « Obligatoire »", () => {
    matrixState.data = [row];
    settingState.data = setting("HARD");
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    expect(screen.getByLabelText("Obligatoire — trajet entre gymnases")).toHaveAttribute("aria-pressed", "true");
  });

  it("OFF : pastille « Ignorée » (pas « Active »), cran pressé, champs minutes désactivés", () => {
    matrixState.data = [row];
    settingState.data = setting("OFF");
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    // Le mot « Ignorée » apparaît aussi sur le cran et dans l'aide : on prouve l'état OFF par
    // l'ABSENCE de la pastille « Active » + le cran pressé.
    expect(screen.queryByText("Active")).toBeNull();
    expect(screen.getByLabelText("Ignorée — trajet entre gymnases")).toHaveAttribute("aria-pressed", "true");
    expect(screen.getByLabelText<HTMLInputElement>("Battement toléré, en minutes").disabled).toBe(true);
    expect(screen.getByLabelText<HTMLInputElement>("Temps par défaut pour un couple de gymnases sans temps, en minutes").disabled).toBe(true);
  });

  it("cliquer un cran ÉCRIT le payload complet (mute la prod, pas le mock)", () => {
    matrixState.data = [row];
    settingState.data = setting("PREFERRED", 20, 20);
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    fireEvent.click(screen.getByLabelText("Obligatoire — trajet entre gymnases"));
    expect(updateMutate).toHaveBeenCalledWith({ intensity: "HARD", toleranceMinutes: 20, defaultMinutes: 20 });
  });

  it("passer Ignorée écrit OFF", () => {
    matrixState.data = [row];
    settingState.data = setting("PREFERRED");
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    fireEvent.click(screen.getByLabelText("Ignorée — trajet entre gymnases"));
    expect(updateMutate).toHaveBeenCalledWith({ intensity: "OFF", toleranceMinutes: 20, defaultMinutes: 20 });
  });

  it("éditer le battement toléré et quitter le champ ÉCRIT la nouvelle valeur (bornée)", () => {
    matrixState.data = [row];
    settingState.data = setting("PREFERRED", 20, 20);
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    const field = screen.getByLabelText<HTMLInputElement>("Battement toléré, en minutes");
    fireEvent.change(field, { target: { value: "10" } });
    fireEvent.blur(field);
    expect(updateMutate).toHaveBeenCalledWith({ intensity: "PREFERRED", toleranceMinutes: 10, defaultMinutes: 20 });
  });

  it("une valeur hors bornes est ramenée dans les bornes avant l'écriture (100 → 60)", () => {
    matrixState.data = [row];
    settingState.data = setting("PREFERRED", 20, 20);
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    const field = screen.getByLabelText<HTMLInputElement>("Battement toléré, en minutes");
    fireEvent.change(field, { target: { value: "100" } });
    fireEvent.blur(field);
    expect(updateMutate).toHaveBeenCalledWith({ intensity: "PREFERRED", toleranceMinutes: 60, defaultMinutes: 20 });
  });

  it("saison archivée : les crans sont désactivés", () => {
    matrixState.data = [row];
    settingState.data = setting("HARD");
    readonlyState.value = true;
    renderWithProviders(<TravelRuleNotice schedulePlanId={null} />);
    expect(screen.getByLabelText<HTMLButtonElement>("Souhaitée — trajet entre gymnases").disabled).toBe(true);
  });
});
