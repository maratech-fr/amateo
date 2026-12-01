import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import type { Closure } from "@/features/cockpit/api";
import type { TeamLink } from "@/features/matches/api";

import type { Constraint, PeriodConstraintOverride, SharedTrainingBlock } from "../api";

const createOverride = vi.fn();
const updateOverride = vi.fn();
const deleteOverride = vi.fn();
const createSlot = vi.fn();
const deleteSlot = vi.fn();
// #8 PR-B : les gestes de mode et de grille par gymnase.
const setMode = vi.fn();
const clearMode = vi.fn();
const resetGrid = vi.fn();
const clearGrid = vi.fn();
const updateConstraintOverride = vi.fn();
const deleteConstraintImpl = vi.fn();
const overridesState: { data: Array<{ id: string; teamId: string; isActive: boolean; sessionsPerWeek: number | null; schedulePlanId: string }> } = { data: [] };
// Le VRAI type, pas une copie étroite : une seconde description du même objet finit
// toujours par diverger — celle d'avant ignorait family/config/isActive, que les tests
// envoient pourtant. Le helper porte les défauts, chaque test ne dit que ce qui compte.
const constraintsState: { data: Constraint[]; isLoading: boolean; isError: boolean } = { data: [], isLoading: false, isError: false };

// Bulle, PR 3b : la route des règles d'une période sert ses copies, une ligne par copie, avec les champs de la règle.
const constraintOverridesState: { data: PeriodConstraintOverride[] } = { data: [] };
const periodCopy = (over: Partial<PeriodConstraintOverride> & Pick<PeriodConstraintOverride, "id" | "constraintId" | "name">): PeriodConstraintOverride => ({
  schedulePlanId: "plan-1",
  isActive: true,
  scope: "CLUB",
  scopeTargetId: null,
  family: "TIME",
  ruleType: "PREFERRED",
  config: {},
  ...over,
});
const tagsState: { data: Array<{ id: string; name: string; color: string | null; isSystem: boolean; axis: "GENRE" | "NIVEAU" | "AGE" | null }> } = { data: [] };
const tagsLoadingState = { value: false };
const tagAssignmentsState: { data: Array<{ id: string; teamId: string; tagId: string; seasonId: string }> } = { data: [] };
const teamOverridesLoadingState = { value: false };
const teamOverridesErrorState = { value: false };
const constraintOverridesLoadingState = { value: false };
const constraintOverridesErrorState = { value: false };
const conflictState: {
  venueIds: string[];
  closures: Closure[];
  fullyClosedVenueIds: string[];
  effectiveClosedWeekdays: Record<string, Record<string, "manual" | "default-incident">>;
  disabledVenueIds: string[];
} = { venueIds: [], closures: [], fullyClosedVenueIds: [], effectiveClosedWeekdays: {}, disabledVenueIds: [] };
const overridesVenueState: { data: Array<{ id: string; schedulePlanId: string; venueId: string; mode: "DISABLED" | "BLANK" | null; dayOverrides?: Record<string, "OPEN" | "CLOSED"> | null }> } = { data: [] };
const overridesFetchingState = { value: false };
const venueCanSplitState = { value: false };
// Le club n'a QU'UN gymnase par défaut : la plupart des tests portent sur une grille, et
// un second gymnase changerait ce que voient les assertions d'ensemble (« TOUS les
// gymnases interdits »). Les rares tests qui ont besoin d'en changer l'ajoutent ici.
const extraVenuesState: { value: Array<{ id: string; name: string; color: string | null; canSplit: boolean; isActive: boolean }> } = { value: [] };
const periodSlotOverride: { value: Array<Record<string, unknown>> | null } = { value: null };
const deletePeriodSlotImpl: { value: (...a: unknown[]) => void } = { value: () => {} };
// Fidèle : invoque le onSuccess passé (c'est là que vit le retrait des réservations).
const updateSlot = vi.fn((_body: unknown, opts?: { onSuccess?: () => void }) => opts?.onSuccess?.());
const delReservation = vi.fn();
const reservationsState: { data: Array<{ id: string; venueId: string; dayOfWeek?: number; startTime?: string }> } = { data: [] };
const venuePeriodOverridesAnchor: { value: string | null } = { value: null };
const entryState: { data: { periodType: string } | undefined } = { data: { periodType: "closure" } };
// ADR-0002 lot C: le garde de seed vit sur le PLAN, pas sur l'événement calendrier.
// Les ancres REÇUES par les hooks de lecture. Sans les capturer, aucun test ne peut voir
// qu'un composant lit par le déclencheur au lieu du plan : les deux sont des `string`, tsc
// est muet, et l'API répondrait 200 avec une liste vide — panne silencieuse (lot C2).
const teamOverridesAnchor: { value: string | null } = { value: null };
const periodSlotsAnchor: { value: string | null } = { value: null };
const periodSlotWriteAnchor: { value: string | null } = { value: null };
const constraintOverridesAnchor: { value: string | null } = { value: null };
const periodSlotsState = { failed: false, retry: vi.fn() };
const planState: { data: { id: string } | null | undefined; failed: boolean; retry: () => void } = {
  data: { id: "plan-1" },
  failed: false,
  retry: vi.fn(),
};

// Teams + tiers stateful : le défaut d'équipes E3 (reprise = 2 premiers rangs, fermeture =
// tout le club) ne se prouve qu'avec un rang SOUS les importantes → certains tests ajoutent
// un tier B/t3. Défaut = 2 rangs (S, A) / 2 équipes, inchangé pour les tests existants.
const T1 = { id: "t1", name: "SM1", sportCategoryId: "c", priorityTierId: 1, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 2, isActive: true };
const T2 = { id: "t2", name: "U13", sportCategoryId: "c", priorityTierId: 2, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 1, isActive: true };
const teamsState: { data: Array<typeof T1> } = { data: [T1, T2] };
const tiersState: { data: Array<{ id: number; label: string; name: string; color: string | null }> } = {
  data: [{ id: 1, label: "S", name: "Fanion", color: null }, { id: 2, label: "A", name: "Importante", color: null }],
};
// P2-51 — les blocs de mutualisation de la période (défaut vide : aucun repère). La sous-ligne
// « Mutualisée avec … » les lit.
const sharedBlocksState: { data: SharedTrainingBlock[] } = { data: [] };
// P2-45 — mutualisation ouverte depuis la modale Liens ; passerelles servies par le module matchs.
// P2-51 / D13 — la section « Mutualisation » de la modale est SharedTrainingBlockPanel : créer y
// appelle `useCreateSharedTrainingBlock`.
const stbCreate = vi.fn();
const teamLinksState: { data: TeamLink[] } = { data: [] };

// Chantier Membre (PR 2) : les cas de ce fichier sont joués en gestionnaire (`useCanManage`).
vi.mock("@/shared/session/queries", async (importOriginal) => ({ ...(await importOriginal<typeof import("@/shared/session/queries")>()), useCanManage: () => true }));
vi.mock("../queries", () => ({
  usePriorityTiers: () => ({ data: tiersState.data }),
  useTeamPeriodOverrides: (anchor: string | null) => {
    teamOverridesAnchor.value = anchor;

    // readState : un échec « sans rien à montrer » se signale par `data: undefined`
    // (une donnée en cache, même périmée, reste exploitable).
    return {
      data: teamOverridesErrorState.value || teamOverridesLoadingState.value ? undefined : overridesState.data,
      isLoading: teamOverridesLoadingState.value,
      isError: teamOverridesErrorState.value,
      refetch: vi.fn(),
    };
  },
  useCreateTeamPeriodOverride: () => ({ mutate: createOverride, mutateAsync: createOverride, isPending: false }),
  useUpdateTeamPeriodOverride: () => ({ mutate: updateOverride, mutateAsync: updateOverride, isPending: false }),
  useDeleteTeamPeriodOverride: () => ({ mutate: deleteOverride, mutateAsync: deleteOverride, isPending: false }),
  useVenueSlots: () => ({ data: [] }),
  useVenueOccupancies: () => ({ data: [], refetch: vi.fn() }),
  useCreateVenueOccupancy: () => ({ mutate: vi.fn() }),
  usePeriodSlots: (anchor: string | null) => {
    periodSlotsAnchor.value = anchor;

    return {
      data: periodSlotsState.failed
        ? undefined
        : (periodSlotOverride.value ?? [{ id: "ps1", venueId: "v1", dayOfWeek: 3, startTime: "20:00:00", durationMinutes: 90, capacity: 1, schedulePlanId: "plan-1" }]),
      isError: periodSlotsState.failed,
      refetch: periodSlotsState.retry,
    };
  },
  useCreatePeriodSlot: (anchor: string | null) => {
    periodSlotWriteAnchor.value = anchor;

    return { mutate: createSlot, isPending: false };
  },
  useDeletePeriodSlot: () => ({ mutate: (...a: unknown[]) => deletePeriodSlotImpl.value(...a), isPending: false }),
  useVenuePeriodOverrides: (anchor: string | null) => {
    venuePeriodOverridesAnchor.value = anchor;

    return { data: overridesVenueState.data, isFetching: overridesFetchingState.value, isError: false, refetch: vi.fn() };
  },
  useSetVenuePeriodMode: () => ({ mutate: setMode, isPending: false }),
  useUpdatePeriodSlot: () => ({ mutate: updateSlot, isPending: false }),
  // P4-108 — l'impact d'une suppression de créneau vient du SERVEUR (il voit les verrous
  // HARD que l'écran ne pouvait pas compter). Le mock rend l'épinglage de ce créneau.
  useDeletionImpact: () => ({
    data: { blocked: false, reason: null, lines: [{ key: "slot_reservation", count: 1, one: "réservation d'équipe", many: "réservations d'équipe" }], plans: [], placedFixtures: 0, declaredFixtures: 0 },
    isPending: false,
    isError: false,
  }),
  useClearVenuePeriodMode: () => ({ mutate: clearMode, isPending: false }),
  useResetVenuePeriodGrid: () => ({ mutate: resetGrid, isPending: false }),
  useClearVenuePeriodGrid: () => ({ mutate: clearGrid, isPending: false }),
  useReservations: () => ({ data: reservationsState.data }),
  useDeleteReservation: () => ({ mutate: delReservation }),
  useWizardConstraints: () => ({ data: constraintsState.data, isLoading: constraintsState.isLoading, isError: constraintsState.isError }),
  useDeleteConstraint: () => ({ mutate: deleteConstraintImpl, mutateAsync: deleteConstraintImpl, isPending: false }),
  usePeriodConstraintOverrides: (anchor: string | null) => {
    constraintOverridesAnchor.value = anchor;

    return { data: constraintOverridesState.data, isLoading: constraintOverridesLoadingState.value, isError: constraintOverridesErrorState.value };
  },
  useWizardTeamTags: () => ({ data: tagsState.data, isLoading: tagsLoadingState.value, isError: false }),
  useWizardTeamTagAssignments: () => ({ data: tagAssignmentsState.data, isLoading: tagsLoadingState.value, isError: false }),
  useUpdatePeriodConstraintOverride: () => ({ mutate: updateConstraintOverride, isPending: false }),
  // P2-51 / D13 — la modale Liens de période rend la section « Mutualisation » via
  // SharedTrainingBlockPanel ; la sous-ligne « Mutualisée avec … » lit ces blocs.
  useSharedTrainingBlocks: () => ({ data: sharedBlocksState.data }),
  useCreateSharedTrainingBlock: () => ({ mutateAsync: stbCreate, isPending: false }),
  useUpdateSharedTrainingBlock: () => ({ mutateAsync: vi.fn(() => Promise.resolve({})), isPending: false }),
  useDeleteSharedTrainingBlock: () => ({ mutate: vi.fn() }),
}));
vi.mock("@/shared/structure/teams", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/teams")>()),
  useTeams: () => ({ data: teamsState.data }),
  // D4 — la modale Liens ouverte depuis PeriodTeams monte désormais l'onglet « Entente (CTC) »
  // (TeamCtcPanel), qui appelle useUpdateTeam : le mock doit l'exposer (adaptation mécanique).
  useUpdateTeam: () => ({ mutate: vi.fn() }),
}));
vi.mock("@/shared/structure/venues", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/venues")>()),
  useVenues: () => ({ data: [{ id: "v1", name: "Gymnase A", color: "#ff0000", canSplit: venueCanSplitState.value, isActive: true }, ...extraVenuesState.value] }),
}));
// P2-45 — passerelles SERVIES par le module matchs (lecture seule en période). On pilote ses hooks.
vi.mock("@/features/matches/queries", () => ({
  useTeamLinks: () => ({ data: teamLinksState.data, isError: false }),
  useCreateTeamLink: () => ({ mutate: vi.fn(), isPending: false }),
  useUpdateTeamLink: () => ({ mutate: vi.fn(), isPending: false }),
  useDeleteTeamLink: () => ({ mutate: vi.fn(), isPending: false }),
}));
vi.mock("@/features/cockpit/queries", () => ({
  useEntryConflicts: () => ({ data: { venueIds: conflictState.venueIds, closures: conflictState.closures, fullyClosedVenueIds: conflictState.fullyClosedVenueIds, effectiveClosedWeekdays: conflictState.effectiveClosedWeekdays, disabledVenueIds: conflictState.disabledVenueIds }, isError: false, refetch: vi.fn() }),
  useCalendarEntry: () => ({ data: entryState.data, isLoading: false }),
  useSchedulePlanForEntry: () => ({ data: planState.data, isLoading: false }),
  // Dérivé de planState : un test qui met planState.data à undefined simule le plan pas
  // encore résolu, et `ready` bascule — c'est ce que le NR d'écriture exerce.
  // Union discriminée (P4-20) : `planState.failed` simule un GET du plan en ÉCHEC,
  // distinct de « pas encore résolu » (data undefined) que le NR d'écriture exerce.
  usePeriodAnchor: (calendarEntryId: string | null) => {
    const planId = planState.data?.id ?? null;

    if (null === calendarEntryId) {
      return { state: "base", planId: null };
    }
    if (null !== planId) {
      return { state: "period", planId };
    }
    if (planState.failed) {
      return { state: "failed", planId: null, retry: planState.retry };
    }

    return { state: "loading", planId: null };
  },
  anchorIsWritable: (a: { state: string }) => "period" === a.state || "base" === a.state,
}));
vi.mock("@/shared/stores/toastStore", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

import { PeriodConstraints } from "./PeriodConstraints";

afterEach(() => {
  // Les vi.fn() ACCUMULENT leurs appels d'un test à l'autre : sans ça, un
  // `not.toHaveBeenCalled` voit l'appel d'un test précédent et échoue à tort (ou pire,
  // un `toHaveBeenCalled` passe grâce à lui).
  vi.clearAllMocks();
  sharedBlocksState.data = [];
  teamLinksState.data = [];
  extraVenuesState.value = [];
  overridesState.data = [];
  constraintsState.data = [];
  constraintsState.isLoading = false;
  constraintsState.isError = false;
  constraintOverridesState.data = [];
  tagsState.data = [];
  tagsLoadingState.value = false;
  tagAssignmentsState.data = [];
  teamOverridesLoadingState.value = false;
  teamOverridesErrorState.value = false;
  constraintOverridesLoadingState.value = false;
  constraintOverridesErrorState.value = false;
  conflictState.venueIds = [];
  conflictState.closures = [];
  conflictState.fullyClosedVenueIds = [];
  conflictState.effectiveClosedWeekdays = {};
  conflictState.disabledVenueIds = [];
  overridesVenueState.data = [];
  overridesFetchingState.value = false;
  deletePeriodSlotImpl.value = deleteSlot;
  updateSlot.mockClear();
  delReservation.mockClear();
  venueCanSplitState.value = false;
  reservationsState.data = [];
  periodSlotOverride.value = null;
  reservationsState.data = [];
  setMode.mockClear();
  clearMode.mockClear();
  resetGrid.mockClear();
  clearGrid.mockClear();
  stbCreate.mockClear();
  entryState.data = { periodType: "closure" };
    planState.data = { id: "plan-1" };
  teamsState.data = [T1, T2];
  tiersState.data = [{ id: 1, label: "S", name: "Fanion", color: null }, { id: 2, label: "A", name: "Importante", color: null }];
  createOverride.mockClear();
  updateOverride.mockClear();
  deleteOverride.mockClear();
  createSlot.mockClear();
  deleteSlot.mockClear();
  updateConstraintOverride.mockClear();
  deleteConstraintImpl.mockClear();
});

describe("PeriodStructure — l'ancre des réglages (ADR-0002 inv. 5, lot C2)", () => {
  // CE test est celui qui manquait : les composants lisaient par le DÉCLENCHEUR
  // pendant qu'ils écrivaient par le PLAN. Les deux ids sont des `string` → tsc muet,
  // et l'API répond 200 avec une liste vide → checklist silencieusement fausse, cases
  // qui reviennent au rechargement, 422 au re-clic. Aucun test ne pouvait le voir : les
  // mocks jetaient leur argument. (Équipes et gymnases : `TeamsStep.plan.test.tsx`, `VenuesStep.plan.test.tsx`.)
  it("PeriodConstraints lit ses deux jeux de réglages par le PLAN", () => {
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(constraintOverridesAnchor.value).toBe("plan-1");
    expect(teamOverridesAnchor.value).toBe("plan-1");
  });

  // ── NR P4-20 / P4-1 — un écran qui échoue le DIT, et donne une issue ───────────
  it("T1 — PeriodConstraints dit l'échec plutôt que d'offrir des gestes muets", () => {
    planState.data = undefined;
    planState.failed = true;

    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.getByRole("alert")).toHaveTextContent(/ne seraient pas enregistrées/);

    planState.failed = false;
    planState.data = { id: "plan-1" };
  });
});

describe("PeriodConstraints — inherited constraints toggle", () => {
  // Chantier « bulle », PR 3b : la liste est celle des COPIES que la route de la période sert (une ligne par copie, à sa
  // coche) ; l'écran ne relit plus les règles du planning de saison et ne recalcule aucun défaut. Une coche se publie sur
  // la copie (PUT), jamais par une création ni une suppression.
  // ── Fondateur 2026-07-24 (#9) : la section vit DANS l'onglet de sa famille ──
  it("family filter: only shows inherited constraints of the given family tab", () => {
    constraintOverridesState.data = [
      periodCopy({ id: "ckt", constraintId: "kt", name: "Pas après 20h", family: "TIME" }),
      periodCopy({ id: "ckd", constraintId: "kd", name: "Pas le dimanche", family: "DAY" }),
    ];
    render(<PeriodConstraints calendarEntryId="e1" family="TIME" />);
    expect(screen.getByRole("checkbox", { name: "Pas après 20h appliquée cette période" })).toBeInTheDocument();
    expect(screen.queryByRole("checkbox", { name: "Pas le dimanche appliquée cette période" })).toBeNull();
  });

  it("family filter: renders NOTHING (not an empty section) when the tab has no inherited constraint", () => {
    constraintOverridesState.data = [periodCopy({ id: "ckt", constraintId: "kt", name: "Pas après 20h", family: "TIME" })];
    const { container } = render(<PeriodConstraints calendarEntryId="e1" family="COACH_AVAILABILITY" />);
    expect(container).toBeEmptyDOMElement();
  });

  // Revue #284 : sur ERREUR on rend le panneau AVEC un message d'erreur explicite. Le
  // masquer, ou pire afficher « Aucune contrainte permanente », laisserait le gestionnaire
  // conclure que rien n'est hérité et valider la période à tort (P4-1). Bulle, PR 3b : la
  // source est la liste des copies de la période ; sur son erreur, aucune case n'est offerte.
  it("family filter: on a period-rules ERROR, renders the panel and says so — never 'aucune contrainte', no toggle", () => {
    constraintOverridesErrorState.value = true;
    render(<PeriodConstraints calendarEntryId="e1" family="TIME" />);
    expect(screen.getByText("Contraintes du planning de saison")).toBeInTheDocument();
    expect(screen.getByText(/Impossible de charger les contraintes/)).toBeInTheDocument();
    expect(screen.queryByText("Aucune contrainte permanente.")).toBeNull();
    expect(screen.queryByRole("checkbox")).toBeNull();
  });

  // Revue #284 round 2 : la présence de la section attend que la liste soit RÉSOLUE — sinon
  // le cadre titré apparaît puis disparaît. Données NON VIDES : sans ça le test passerait
  // aussi sans la garde.
  it("family filter: renders nothing WHILE the period rules are loading, even with data pending", () => {
    constraintOverridesState.data = [periodCopy({ id: "ckt", constraintId: "kt", name: "Pas après 20h", family: "TIME" })];
    constraintOverridesLoadingState.value = true;
    const { container } = render(<PeriodConstraints calendarEntryId="e1" family="TIME" />);
    expect(container).toBeEmptyDOMElement();
  });

  // Revue #284 round 2 : `hidden()` dépend de la résolution des TAGS — décider la présence
  // avant qu'ils n'arrivent ferait apparaître une contrainte taguée puis la retirer.
  it("family filter: renders nothing while the TAG queries are still resolving (hidden() depends on them)", () => {
    constraintOverridesState.data = [periodCopy({ id: "ckt", constraintId: "kt", name: "Pas après 20h pour les féminines", family: "TIME", config: { targetTag: "FEMININE" } })];
    tagsLoadingState.value = true;
    const { container } = render(<PeriodConstraints calendarEntryId="e1" family="TIME" />);
    expect(container).toBeEmptyDOMElement();
  });

  it("closure: lists the period's copies at their served state, writes nothing", () => {
    constraintOverridesState.data = [periodCopy({ id: "ck1", constraintId: "k1", name: "Pas après 20h" })];
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.getByRole("checkbox", { name: "Pas après 20h appliquée cette période" })).toBeChecked();
    expect(updateConstraintOverride).not.toHaveBeenCalled();
  });

  it("toggling a copy off publishes the copy unticked", async () => {
    constraintOverridesState.data = [periodCopy({ id: "ck1", constraintId: "k1", name: "Pas après 20h" })];
    render(<PeriodConstraints calendarEntryId="e1" />);
    await userEvent.click(screen.getByRole("checkbox", { name: "Pas après 20h appliquée cette période" }));
    expect(updateConstraintOverride).toHaveBeenCalledWith(expect.objectContaining({ id: "ck1", body: expect.objectContaining({ isActive: false }) }), expect.anything());
  });

  it("toggling an unticked copy back on publishes the copy ticked", async () => {
    constraintOverridesState.data = [periodCopy({ id: "ck1", constraintId: "k1", name: "Pas après 20h", isActive: false })];
    render(<PeriodConstraints calendarEntryId="e1" />);
    await userEvent.click(screen.getByRole("checkbox", { name: "Pas après 20h appliquée cette période" }));
    expect(updateConstraintOverride).toHaveBeenCalledWith(expect.objectContaining({ id: "ck1", body: expect.objectContaining({ isActive: true }) }), expect.anything());
  });

  it("a rapid second click does NOT fire a duplicate write (in-flight guard)", async () => {
    constraintOverridesState.data = [periodCopy({ id: "ck1", constraintId: "k1", name: "Pas après 20h" })];
    render(<PeriodConstraints calendarEntryId="e1" />);
    const checkbox = screen.getByRole("checkbox", { name: "Pas après 20h appliquée cette période" });
    // The mock mutate never calls onSettled, so the write stays "in flight": the
    // optimistic state disables the box and a second click is swallowed.
    await userEvent.click(checkbox);
    await userEvent.click(checkbox);
    expect(updateConstraintOverride).toHaveBeenCalledTimes(1);
  });

  it("blocks a second constraint's toggle while the first write is in flight (one mutation at a time)", async () => {
    constraintOverridesState.data = [
      periodCopy({ id: "ck1", constraintId: "k1", name: "Pas après 20h" }),
      periodCopy({ id: "ck2", constraintId: "k2", name: "Jamais le lundi", ruleType: "HARD" }),
    ];
    render(<PeriodConstraints calendarEntryId="e1" />);
    await userEvent.click(screen.getByRole("checkbox", { name: "Pas après 20h appliquée cette période" }));
    expect(screen.getByRole("checkbox", { name: "Jamais le lundi appliquée cette période" })).toBeDisabled();
    await userEvent.click(screen.getByRole("checkbox", { name: "Jamais le lundi appliquée cette période" }));
    expect(updateConstraintOverride).toHaveBeenCalledTimes(1);
  });

  // Bulle, PR 3b : le défaut de la nature (vacances : seules les règles de tout le club) est posé par le SERVEUR à la
  // naissance de la copie ; l'écran montre la coche servie, quelle que soit la portée.
  it("reprise (holiday): shows each copy at its served state — no default recomputed by scope", () => {
    entryState.data = { periodType: "holiday" };
    constraintOverridesState.data = [
      periodCopy({ id: "ckc", constraintId: "kc", name: "Club rule", scope: "CLUB", isActive: false }),
      periodCopy({ id: "ckf", constraintId: "kf", name: "Gym rule", scope: "FACILITY", scopeTargetId: "v1", isActive: true }),
      periodCopy({ id: "ckco", constraintId: "kco", name: "Coach rule", scope: "COACH", scopeTargetId: "c1", isActive: false }),
    ];
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.getByRole("checkbox", { name: "Club rule appliquée cette période" })).not.toBeChecked();
    expect(screen.getByRole("checkbox", { name: "Gym rule appliquée cette période" })).toBeChecked();
    expect(screen.getByRole("checkbox", { name: "Coach rule appliquée cette période" })).not.toBeChecked();
  });

  it("reprise: a warning banner counts the period's unticked copies", () => {
    entryState.data = { periodType: "holiday" };
    constraintOverridesState.data = [
      periodCopy({ id: "ckc", constraintId: "kc", name: "Club rule", scope: "CLUB" }),
      periodCopy({ id: "ckt1", constraintId: "kt1", name: "SM1 rule", scope: "TEAM", scopeTargetId: "t1", isActive: false }),
      periodCopy({ id: "ckco", constraintId: "kco", name: "Coach rule", scope: "COACH", scopeTargetId: "c1", isActive: false }),
    ];
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.getByText(/2 contraintes du planning de saison sont désactivées pour cette période/)).toBeInTheDocument();
  });

  it("reprise: the banner does not count a copy the manager re-ticked", () => {
    entryState.data = { periodType: "holiday" };
    constraintOverridesState.data = [
      periodCopy({ id: "ckt1", constraintId: "kt1", name: "SM1 rule", scope: "TEAM", scopeTargetId: "t1", isActive: true }),
      periodCopy({ id: "ckco", constraintId: "kco", name: "Coach rule", scope: "COACH", scopeTargetId: "c1", isActive: false }),
    ];
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.getByText(/1 contrainte du planning de saison est désactivée pour cette période/)).toBeInTheDocument();
  });

  it("closure: no 'disabled by default' banner", () => {
    constraintOverridesState.data = [periodCopy({ id: "ckt1", constraintId: "kt1", name: "SM1 rule", scope: "TEAM", scopeTargetId: "t1" })];
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.queryByText(/du planning de saison (?:sont désactivées|est désactivée) pour cette période/)).toBeNull();
  });

  it("reprise: waits for team overrides before rendering (no non-applicable flash)", () => {
    entryState.data = { periodType: "holiday" };
    teamOverridesLoadingState.value = true; // team overrides still fetching
    constraintOverridesState.data = [periodCopy({ id: "ckt", constraintId: "kt", name: "U13 rule", scope: "TEAM", scopeTargetId: "t2" })];
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.queryByRole("checkbox", { name: "U13 rule appliquée cette période" })).not.toBeInTheDocument();
  });

  it("locks only TEAM constraints on a team-overrides fetch error (non-TEAM stay usable)", () => {
    teamOverridesErrorState.value = true; // can't tell which teams are paused
    constraintOverridesState.data = [
      periodCopy({ id: "ckt", constraintId: "kt", name: "U13 rule", scope: "TEAM", scopeTargetId: "t2" }),
      periodCopy({ id: "ckc", constraintId: "kc", name: "Club rule", scope: "CLUB" }),
    ];
    render(<PeriodConstraints calendarEntryId="e1" />); // closure
    expect(screen.getByRole("checkbox", { name: "U13 rule appliquée cette période" })).toBeDisabled();
    expect(screen.getByRole("checkbox", { name: "Club rule appliquée cette période" })).not.toBeDisabled();
  });

  it("a TEAM constraint of a paused team is non-applicable (disabled, struck, never toggled)", async () => {
    overridesState.data = [{ id: "to1", teamId: "t2", isActive: false, sessionsPerWeek: null, schedulePlanId: "plan-1" }]; // t2 en pause
    constraintOverridesState.data = [periodCopy({ id: "ckt2", constraintId: "kt2", name: "U13 rule", scope: "TEAM", scopeTargetId: "t2" })];
    render(<PeriodConstraints calendarEntryId="e1" />); // closure by default
    const checkbox = screen.getByRole("checkbox", { name: "U13 rule appliquée cette période" });
    expect(checkbox).toBeDisabled();
    expect(checkbox).not.toBeChecked();
    expect(screen.getByText("(équipe en pause)")).toBeInTheDocument();
    await userEvent.click(checkbox);
    expect(updateConstraintOverride).not.toHaveBeenCalled();
  });

  it("hides a CLUB+targetTag constraint when every tagged team is paused", () => {
    entryState.data = { periodType: "holiday" };
    tagsState.data = [{ id: "tag-adu", name: "ADULTE", color: null, isSystem: true, axis: "AGE" }];
    tagAssignmentsState.data = [{ id: "a1", teamId: "t2", tagId: "tag-adu", seasonId: "s1" }];
    overridesState.data = [{ id: "to1", teamId: "t2", isActive: false, sessionsPerWeek: null, schedulePlanId: "plan-1" }];
    constraintOverridesState.data = [periodCopy({ id: "ccg", constraintId: "cg", name: "Groupe Adulte (+ de 18) · pas après 21:00", scope: "CLUB", family: "TIME", config: { targetTag: "ADULTE" } })];

    render(<PeriodConstraints calendarEntryId="e1" />);

    expect(screen.queryByRole("checkbox", { name: "Groupe Adulte (+ de 18) · pas après 21:00 appliquée cette période" })).not.toBeInTheDocument();
  });

  // P2-29 — la cible peut être « (∩ targetTags) − (∪ excludeTags) » : on la masque quand la
  // résolution sur les équipes ACTIVES est vide, comme le backend saute la contrainte.
  it("hides a CLUB constraint with targetTags when its resolved ACTIVE set is empty", () => {
    entryState.data = { periodType: "holiday" };
    tagsState.data = [
      { id: "tag-adu", name: "ADULTE", color: null, isSystem: true, axis: "AGE" },
      { id: "tag-comp", name: "COMPETITION", color: null, isSystem: true, axis: "NIVEAU" },
    ];
    tagAssignmentsState.data = [
      { id: "a1", teamId: "t1", tagId: "tag-adu", seasonId: "s1" },
      { id: "a2", teamId: "t1", tagId: "tag-comp", seasonId: "s1" },
    ];
    overridesState.data = [{ id: "to1", teamId: "t1", isActive: false, sessionsPerWeek: null, schedulePlanId: "plan-1" }];
    constraintOverridesState.data = [periodCopy({ id: "ccc", constraintId: "cc", name: "Groupe combiné", scope: "CLUB", family: "TIME", config: { targetTags: ["ADULTE", "COMPETITION"] } })];

    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.queryByRole("checkbox", { name: "Groupe combiné appliquée cette période" })).not.toBeInTheDocument();
  });

  it("keeps a CLUB constraint with targetTags visible while a resolved team stays active (P2-29)", () => {
    entryState.data = { periodType: "holiday" };
    tagsState.data = [
      { id: "tag-adu", name: "ADULTE", color: null, isSystem: true, axis: "AGE" },
      { id: "tag-comp", name: "COMPETITION", color: null, isSystem: true, axis: "NIVEAU" },
    ];
    tagAssignmentsState.data = [
      { id: "a1", teamId: "t1", tagId: "tag-adu", seasonId: "s1" },
      { id: "a2", teamId: "t1", tagId: "tag-comp", seasonId: "s1" },
    ];
    overridesState.data = []; // t1 actif
    constraintOverridesState.data = [periodCopy({ id: "ccc", constraintId: "cc", name: "Groupe combiné", scope: "CLUB", family: "TIME", config: { targetTags: ["ADULTE", "COMPETITION"] } })];

    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.getByRole("checkbox", { name: "Groupe combiné appliquée cette période" })).toBeInTheDocument();
  });

  it("does not render on a non-overlay period type (cutoff)", () => {
    entryState.data = { periodType: "cutoff" };
    constraintOverridesState.data = [periodCopy({ id: "ck1", constraintId: "k1", name: "Pas après 20h" })];
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.queryByRole("checkbox", { name: "Pas après 20h appliquée cette période" })).not.toBeInTheDocument();
  });

  it("does not render while the calendar entry is still loading (no holiday flash)", () => {
    entryState.data = undefined; // entry not resolved yet
    constraintOverridesState.data = [periodCopy({ id: "ck1", constraintId: "k1", name: "Pas après 20h" })];
    render(<PeriodConstraints calendarEntryId="e1" />);
    expect(screen.queryByRole("checkbox", { name: "Pas après 20h appliquée cette période" })).not.toBeInTheDocument();
  });
});
