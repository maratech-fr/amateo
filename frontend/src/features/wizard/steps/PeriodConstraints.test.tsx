import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import type { Constraint, PeriodConstraintOverride } from "../api";

/**
 * Promesse (chantier « bulle », PR 3b, ligne 32 du plan) : l'écran des règles d'une période affiche les copies que la
 * route de la période sert, à la coche servie, sans recalculer le défaut de la nature ni relire les règles du planning
 * de saison ; cocher ou décocher publie sur la copie.
 */

const update = vi.fn();
const entry: { data: { periodType: "closure" | "holiday" } } = { data: { periodType: "holiday" } };
const seasonRules: { data: Constraint[] } = { data: [] };
const copies: { data: PeriodConstraintOverride[] } = { data: [] };

const copy = (over: Partial<PeriodConstraintOverride> & Pick<PeriodConstraintOverride, "id" | "constraintId" | "name" | "isActive">): PeriodConstraintOverride => ({
  schedulePlanId: "plan-1",
  scope: "CLUB",
  scopeTargetId: null,
  family: "TIME",
  ruleType: "PREFERRED",
  config: {},
  ...over,
});

const seasonRule = (over: Partial<Constraint> & Pick<Constraint, "id" | "name">): Constraint => ({
  scope: "CLUB",
  scopeTargetId: null,
  family: "TIME",
  ruleType: "PREFERRED",
  config: {},
  isActive: true,
  ...over,
});

vi.mock("../queries", () => ({
  usePeriodConstraintOverrides: () => ({ data: copies.data, isLoading: false, isError: false }),
  useUpdatePeriodConstraintOverride: () => ({ mutate: update, isPending: false }),
  useWizardConstraints: () => ({ data: seasonRules.data, isLoading: false, isError: false }),
  useWizardTeamTags: () => ({ data: [], isLoading: false, isError: false }),
  useWizardTeamTagAssignments: () => ({ data: [], isLoading: false, isError: false }),
  useTeamPeriodOverrides: () => ({ data: [], isLoading: false, isError: false }),
}));
vi.mock("@/shared/structure/teams", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/teams")>()),
  useTeams: () => ({ data: [{ id: "t1", name: "SM1" }] }),
}));
vi.mock("@/features/cockpit/queries", () => ({
  useCalendarEntry: () => ({ data: entry.data, isLoading: false }),
  usePeriodAnchor: () => ({ state: "period", planId: "plan-1" }),
  anchorIsWritable: () => true,
}));

import { PeriodConstraints } from "./PeriodConstraints";

afterEach(() => {
  vi.clearAllMocks();
  entry.data = { periodType: "holiday" };
  seasonRules.data = [];
  copies.data = [];
});

describe("PeriodConstraints — les copies de la période", () => {
  it("affiche chaque copie à la coche servie, sans recalculer le défaut des vacances, et publie la coche sur la copie", async () => {
    // Des vacances : le défaut de leur nature cocherait la règle de club et décocherait celle d'équipe ; la route sert l'inverse.
    copies.data = [
      copy({ id: "cp-club", constraintId: "r-club", name: "Pas après 20h", scope: "CLUB", isActive: false }),
      copy({ id: "cp-team", constraintId: "r-team", name: "SM1 pas le lundi", scope: "TEAM", scopeTargetId: "t1", family: "DAY", isActive: true }),
    ];

    render(<PeriodConstraints calendarEntryId="e1" />);

    expect(screen.getByRole("checkbox", { name: /Pas après 20h/ })).not.toBeChecked();
    expect(screen.getByRole("checkbox", { name: /SM1 pas le lundi/ })).toBeChecked();

    await userEvent.click(screen.getByRole("checkbox", { name: /SM1 pas le lundi/ }));
    expect(update).toHaveBeenCalledTimes(1);
    expect(update).toHaveBeenCalledWith(expect.objectContaining({ id: "cp-team", body: expect.objectContaining({ isActive: false }) }), expect.anything());
  });

  it("n'affiche pas une règle du planning de saison que la route de la période ne sert pas", () => {
    entry.data = { periodType: "closure" };
    seasonRules.data = [seasonRule({ id: "r-friday", name: "Pas le vendredi", family: "DAY" })];
    copies.data = [copy({ id: "cp-20h", constraintId: "r-20h", name: "Pas après 20h", isActive: true })];

    render(<PeriodConstraints calendarEntryId="e1" />);

    expect(screen.getByRole("checkbox", { name: /Pas après 20h/ })).toBeChecked();
    expect(screen.queryByRole("checkbox", { name: /Pas le vendredi/ })).toBeNull();
  });
});
