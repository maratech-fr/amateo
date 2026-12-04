import { act, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { renderWithProviders } from "@/test/utils";

import type { TeamLink } from "@/features/matches/api";
import { MATCHES_TEAM_LINKS_TEXTS } from "@/features/matches/texts/teamLinks";
import type { Team } from "@/shared/structure/teams";

import type { Constraint, SharedTrainingBlock } from "../api";
import { WIZARD_TEXTS } from "../texts";
import { TEAMS_TEXTS } from "../texts/teams";

/**
 * PROMESSE (lot 6, PR 8a, ligne 28 du plan `specs/evolution/lot-conception-6-les-gestes-et-les-ecrans.md`) : une seule
 * étape Équipes pour tous les plannings. Chaque équipe y a sa case « participe » et les colonnes du planning ouvert
 * (séances, plafond par jour), lues et écrites sur SA ligne de ce planning (`/api/plan_teams`) ; le Wizard d'une
 * période fait ce que faisait son écran propre. Ces cas sont ceux de `PeriodTeams.test.tsx`, `PeriodTeams.member.test.tsx`
 * et du volet équipes de `PeriodSteps.test.tsx`, portés sur l'étape unique (le contrat change : la ligne du plan
 * remplace le réglage épars de période).
 *
 * Non portés, et pourquoi : l'amorçage de la sélection (« closure », « already-init », rang hors des rangs chargés) n'existe
 * plus côté écran depuis le lot 4 (la naissance du plan coche, `PlanBirthTeamDefaultTest`) — « ouvrir n'écrit rien » le
 * garde ici. Le store porte le plan (`planId`) ; tant que celui d'une période n'est pas résolu depuis son entrée, l'étape
 * n'offre aucun geste (dernier bloc). L'échec de lecture des lignes : `TeamsStep.test.tsx` (ligne 30 du plan).
 */

const T1 = { id: "t1", name: "SM1", sportCategoryId: "cat1", priorityTierId: 1, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 2, maxSessionsPerDay: 2 } as Team;
const T2 = { id: "t2", name: "U13", sportCategoryId: "cat1", priorityTierId: 2, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 1, maxSessionsPerDay: 1 } as Team;
const T3 = { id: "t3", name: "Loisir", sportCategoryId: "cat1", priorityTierId: 3, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 1, maxSessionsPerDay: 1 } as Team;
const TIERS = [
  { id: 1, label: "S", name: "Fanion", color: null },
  { id: 2, label: "A", name: "Importante", color: null },
  { id: 3, label: "B", name: "Loisir", color: null },
];
const CATEGORIES = [{ id: "cat1", name: "Senior", sortOrder: 1 }];

interface PlanTeamLine { id: string; schedulePlanId: string; teamId: string; participates: boolean; sessionsPerWeek: number; maxSessionsPerDay: number; source: string | null }
const line = (team: Team, planId: string, over: Partial<PlanTeamLine> = {}): PlanTeamLine => ({
  id: `pt-${team.id}`,
  schedulePlanId: planId,
  teamId: team.id,
  participates: true,
  sessionsPerWeek: team.sessionsPerWeek,
  maxSessionsPerDay: team.maxSessionsPerDay ?? 1,
  source: null,
  ...over,
});

const h = vi.hoisted(() => ({
  teams: [] as unknown[],
  lines: [] as unknown[],
  anchor: { value: null as string | null },
  // La résolution du plan d'une période depuis son entrée de calendrier (`usePeriodAnchor`), telle que servie.
  periodAnchor: { value: { state: "period", planId: "plan-1" } as Record<string, unknown> },
  anchorRetry: vi.fn(),
  // La lecture des lignes du plan a échoué sans rien en cache.
  linesFailed: { value: false },
  linesRetry: vi.fn(),
  rerender: { fn: () => {} },
  canManage: { value: true },
  sharedBlocks: [] as unknown[],
  teamLinks: [] as unknown[],
  // Lot 11 : les arguments reçus par `useTeamLinks` — les passerelles se lisent pour le club, jamais pour un planning.
  linksReads: [] as unknown[][],
  // Lot 11, PR 2 : les cases du planning ouvert, et les plannings demandés à `usePlanTeamLinks`.
  planLinks: [] as unknown[],
  planLinksReads: [] as unknown[][],
  deleteLink: vi.fn(),
  constraints: [] as unknown[],
  updatePlanTeam: vi.fn(),
  stbCreate: vi.fn(),
  deleteConstraint: vi.fn(),
  // Les écritures de l'écran d'avant (réglage épars de période) : jamais attendues après la PR 8a.
  createOverride: vi.fn(),
  updateOverride: vi.fn(),
  deleteOverride: vi.fn(),
  updateTeam: vi.fn(),
  // Lot 6, PR 8d : l'annonce « décocher » servie par ligne du plan ; une ligne absente = rien ne concerne l'équipe.
  uncheckImpacts: {} as Record<string, unknown[]>,
  // Lot 6, PR 8d (préréglages) : la lecture de l'annonce d'une ligne à la demande, jeton propre à la ligne.
  fetchUncheckImpact: vi.fn(),
}));

vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useCanManage: () => h.canManage.value,
  useMe: () => ({ data: { club: { id: "club-1" }, seasonPlan: { id: "plan-saison", name: "Saison", chosenScheduleId: "v1", hasFinishedVersion: true } } }),
}));
vi.mock("@/shared/session/canWrite", () => ({ useCanWrite: () => h.canManage.value }));
vi.mock("@/shared/lib/socle", () => ({ useSocleValidated: () => true }));
vi.mock("@/shared/stores/toastStore", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock("@/features/cockpit/queries", () => ({
  usePeriodAnchor: () => h.periodAnchor.value,
  useCalendarEntry: () => ({ data: { id: "e1", periodType: "holiday" }, isLoading: false }),
  useSchedulePlanForEntry: () => ({ data: { id: "plan-1" }, isLoading: false }),
}));
vi.mock("../queries", async () => {
  const { useReducer } = await vi.importActual<typeof import("react")>("react");
  return {
    useSportCategories: () => ({ data: CATEGORIES, isLoading: false }),
    usePriorityTiers: () => ({ data: TIERS }),
    useDeletionImpact: () => ({ data: undefined, isPending: false, isError: false }),
    useReservations: () => ({ data: [] }),
    useDeleteReservation: () => ({ mutate: vi.fn(), isPending: false }),
    useSharedTrainingBlocks: () => ({ data: h.sharedBlocks }),
    useCreateSharedTrainingBlock: () => ({ mutateAsync: h.stbCreate, isPending: false }),
    useUpdateSharedTrainingBlock: () => ({ mutateAsync: vi.fn(() => Promise.resolve({})), isPending: false }),
    useDeleteSharedTrainingBlock: () => ({ mutate: vi.fn() }),
    useEntryConstraints: () => ({ data: h.constraints, isLoading: false, isError: false }),
    useDeleteConstraint: () => ({ mutate: h.deleteConstraint, mutateAsync: h.deleteConstraint, isPending: false }),
    // Contrat PR 8a (plan, §5) : la ligne de chaque équipe dans le planning ouvert. Comme le vrai hook, la liste se
    // relit après une écriture (le double se re-rend sur demande) et l'ancre reçue est capturée.
    usePlanTeams: (planId: string) => {
      const [, rerender] = useReducer((n: number) => n + 1, 0);
      h.rerender.fn = rerender;
      h.anchor.value = planId;
      if (h.linesFailed.value) {
        return { data: undefined, isError: true, isLoading: false, isPending: false, refetch: h.linesRetry };
      }
      return { data: h.lines, isError: false, isLoading: false, isPending: false, refetch: vi.fn() };
    },
    useUpdatePlanTeam: () => ({ mutate: h.updatePlanTeam, mutateAsync: h.updatePlanTeam, isPending: false }),
    // Contrat PR 8d (plan, §5) : l'annonce de la ligne visée, lue seulement quand une ligne est visée.
    usePlanTeamUncheckImpact: (planTeamId: string | null) =>
      null === planTeamId
        ? { data: undefined, isError: false, isLoading: false, isPending: true }
        : { data: { lines: h.uncheckImpacts[planTeamId] ?? [] }, isError: false, isLoading: false, isPending: false },
    // Contrat PR 8d (préréglages) : un lecteur de l'annonce, `(planTeamId) => Promise<UncheckImpact>`, pour lire celle de
    // chaque équipe qu'un préréglage décoche (le hook ci-dessus ne vise qu'une ligne à la fois).
    useFetchPlanTeamUncheckImpact: () => h.fetchUncheckImpact,
    // L'écran d'avant (réglage épars de période) : présent pour que l'étape d'aujourd'hui se rende.
    useTeamPeriodOverrides: () => ({ data: [], isError: false, isLoading: false, refetch: vi.fn() }),
    useCreateTeamPeriodOverride: () => ({ mutate: h.createOverride, mutateAsync: h.createOverride, isPending: false }),
    useUpdateTeamPeriodOverride: () => ({ mutate: h.updateOverride, mutateAsync: h.updateOverride, isPending: false }),
    useDeleteTeamPeriodOverride: () => ({ mutate: h.deleteOverride, mutateAsync: h.deleteOverride, isPending: false }),
  };
});
vi.mock("@/shared/structure/teams", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/teams")>()),
  useTeams: () => ({ data: h.teams }),
  useCreateTeam: () => ({ mutate: vi.fn(), isPending: false }),
  useUpdateTeam: () => ({ mutate: h.updateTeam }),
  useDeleteTeam: () => ({ mutate: vi.fn() }),
  useReorderTeams: () => ({ mutate: vi.fn(), isPending: false }),
}));
vi.mock("@/shared/structure/venues", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/venues")>()),
  useVenues: () => ({ data: [] }),
}));
vi.mock("@/shared/structure/coaches", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/coaches")>()),
  useCoaches: () => ({ data: [] }),
  useTeamCoaches: () => ({ data: [] }),
  useCoachPlayers: () => ({ data: [] }),
}));
vi.mock("@/features/matches/queries", () => ({
  // Lot 11 : une seule liste, celle du club ; le double note ce qu'on lui demande.
  useTeamLinks: (...args: unknown[]) => {
    h.linksReads.push(args);
    return { data: h.teamLinks, isError: false };
  },
  useCreateTeamLink: () => ({ mutate: vi.fn(), isPending: false }),
  useUpdateTeamLink: () => ({ mutate: vi.fn(), isPending: false }),
  useDeleteTeamLink: () => ({ mutate: h.deleteLink, isPending: false }),
  usePlanTeamLinks: (...args: unknown[]) => {
    h.planLinksReads.push(args);
    return { data: h.planLinks, isError: false, isPending: false };
  },
  useUpdatePlanTeamLink: () => ({ mutate: vi.fn(), isPending: false }),
}));
vi.mock("../parcImport/ParcImportModal", () => ({ ParcImportModal: () => null }));

import { toast } from "@/shared/stores/toastStore";

import { useWizardStore } from "../store";
import { TeamsStep } from "./TeamsStep";

/** Ouvre le Wizard sur un planning (contrat PR 8a : `planId`, null = le planning de saison). */
function openPlanInStore(planId: string | null, calendarEntryId: string | null = null): void {
  useWizardStore.setState({ planId, mode: null === planId ? "season" : "period", calendarEntryId } as never);
}

/** Ouvre la période « plan-1 » (vacances, entrée de calendrier « e1 »). */
function openPeriod(): void {
  openPlanInStore("plan-1", "e1");
}

/** Les écritures de ligne envoyées pour une équipe, corps aplati (`{ id, body }` ou `{ id, …champs }`). */
function writesFor(team: Team): Array<Record<string, unknown>> {
  return h.updatePlanTeam.mock.calls
    .map((call) => {
      const arg = (call as unknown[])[0] as Record<string, unknown> & { body?: Record<string, unknown> };
      return { ...arg, ...(arg.body ?? {}) };
    })
    .filter((w) => w.id === `pt-${team.id}` || w.teamId === team.id);
}

/** Le repère « N/jour » rendu pour une valeur, trouvé par son nom accessible (clé centralisée). */
function markerShown(n: number): boolean {
  const name = TEAMS_TEXTS.dailyCapMarkerAria(n);
  return screen.queryAllByLabelText(name).length + screen.queryAllByText(name).length > 0;
}

beforeEach(() => {
  vi.clearAllMocks();
  for (const fn of [h.updatePlanTeam, h.stbCreate, h.deleteConstraint, h.createOverride, h.updateOverride, h.deleteOverride]) {
    fn.mockImplementation(() => Promise.resolve({}));
  }
  h.canManage.value = true;
  h.teams = [T1, T2];
  h.lines = [line(T1, "plan-1"), line(T2, "plan-1")];
  h.anchor.value = null;
  h.periodAnchor.value = { state: "period", planId: "plan-1" };
  h.linesFailed.value = false;
  h.sharedBlocks = [];
  h.teamLinks = [];
  h.linksReads.length = 0;
  h.planLinks = [];
  h.planLinksReads.length = 0;
  h.deleteLink.mockClear();
  h.constraints = [];
  h.uncheckImpacts = {};
  h.fetchUncheckImpact.mockImplementation((planTeamId: string) => Promise.resolve({ lines: h.uncheckImpacts[planTeamId] ?? [], confirmToken: `tok-${planTeamId}` }));
  openPlanInStore(null);
});

describe("étape Équipes unique — la case « participe » de chaque planning", () => {
  it("planning de saison : chaque équipe a sa case, lue de sa ligne ; décocher n'écrit que cette ligne", async () => {
    const user = userEvent.setup();
    h.lines = [line(T1, "plan-saison"), line(T2, "plan-saison", { participates: false })];
    renderWithProviders(<TeamsStep />);

    expect(screen.getByRole("checkbox", { name: /^SM1/ })).toBeChecked();
    expect(screen.getByRole("checkbox", { name: /^U13/ })).not.toBeChecked();

    await user.click(screen.getByRole("checkbox", { name: /^SM1/ }));
    expect(writesFor(T1)).toEqual([expect.objectContaining({ participates: false })]);
    expect(writesFor(T2)).toEqual([]);
    // Chaque planning a sa case : aucune autre écriture, ni sur l'équipe, ni sur un réglage de période.
    expect(h.updateTeam).not.toHaveBeenCalled();
    expect(h.createOverride).not.toHaveBeenCalled();
  });

  /**
   * Lot 6, PR 8d (ligne 55 du plan) : décocher une équipe que quelque chose concerne dans ce planning ouvre la fenêtre de
   * l'annonce, et rien ne s'écrit avant « Décocher » (« Annuler » laisse la case cochée) ; une équipe que rien ne concerne
   * se décoche sans fenêtre. La fenêtre elle-même : `UncheckTeamDialog.test.tsx`.
   */
  it.each([
    ["planning de saison", null, "plan-saison"],
    ["période", "plan-1", "plan-1"],
  ])("%s : la fenêtre s'ouvre si quelque chose concerne l'équipe, la case se décoche sans fenêtre sinon", async (_label, planId, linePlan) => {
    const user = userEvent.setup();
    if (null !== planId) {
      openPeriod();
    }
    h.lines = [line(T1, linePlan), line(T2, linePlan)];
    h.uncheckImpacts = { "pt-t1": [{ key: "plan_team_reservation", count: 1, one: "créneau réservé", many: "créneaux réservés", effect: "removed" }] };
    renderWithProviders(<TeamsStep />);

    await user.click(screen.getByRole("checkbox", { name: /^SM1/ }));
    const dialog = await screen.findByRole("dialog");
    expect(writesFor(T1), "rien ne s'écrit avant « Décocher »").toEqual([]);
    await user.click(within(dialog).getByRole("button", { name: TEAMS_TEXTS.uncheckCancel }));
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    expect(writesFor(T1), "« Annuler » n'écrit rien").toEqual([]);

    await user.click(screen.getByRole("checkbox", { name: /^SM1/ }));
    await user.click(within(await screen.findByRole("dialog")).getByRole("button", { name: TEAMS_TEXTS.uncheckConfirm }));
    expect(writesFor(T1)).toEqual([expect.objectContaining({ participates: false })]);

    await user.click(screen.getByRole("checkbox", { name: /^U13/ }));
    expect(screen.queryByRole("dialog"), "rien ne concerne U13 : pas de fenêtre").not.toBeInTheDocument();
    expect(writesFor(T2)).toEqual([expect.objectContaining({ participates: false })]);
  });

  it("période : la case se lit et s'écrit sur la ligne du plan de la période", async () => {
    const user = userEvent.setup();
    openPeriod();
    renderWithProviders(<TeamsStep />);

    expect(h.anchor.value, "les lignes sont lues par le plan de la période").toBe("plan-1");
    await user.click(screen.getByRole("checkbox", { name: /^U13/ }));
    expect(writesFor(T2)).toEqual([expect.objectContaining({ participates: false })]);
    expect(h.createOverride).not.toHaveBeenCalled();
  });

  /** Porté de `PeriodTeams.test.tsx` (PR 1a, plafond par jour) ; jumeau logique de la ligne écrite en partie : `PlanLinesApiTest`. */
  it("période : décocher puis recocher garde le plafond du plan (3), et le repère montre 3, pas la valeur de l'équipe (2)", async () => {
    const user = userEvent.setup();
    openPeriod();
    h.lines = [line(T1, "plan-1", { maxSessionsPerDay: 3 }), line(T2, "plan-1")];
    renderWithProviders(<TeamsStep />);

    expect(markerShown(3), "le repère dit le plafond que le plan applique").toBe(true);
    expect(markerShown(2), "jamais le plafond de l'équipe hors de ce plan").toBe(false);

    await user.click(screen.getByRole("checkbox", { name: /^SM1/ }));
    h.lines = [line(T1, "plan-1", { maxSessionsPerDay: 3, participates: false }), line(T2, "plan-1")];
    act(() => h.rerender.fn());
    await user.click(screen.getByRole("checkbox", { name: /^SM1/ }));

    const writes = writesFor(T1);
    expect(writes.map((w) => w.participates)).toEqual([false, true]);
    for (const w of writes) {
      expect([undefined, 3], "une coche n'écrase jamais le plafond du plan").toContain(w.maxSessionsPerDay);
    }
  });

  /** Porté de `PeriodTeams.test.tsx` (lot 4, PR 3a) : la sélection des vacances est posée à la naissance du plan. */
  it("période : ouvrir l'étape n'écrit rien, même avec une équipe décochée par la naissance du plan", async () => {
    openPeriod();
    h.teams = [T1, T2, T3];
    h.lines = [line(T1, "plan-1"), line(T2, "plan-1"), line(T3, "plan-1", { participates: false })];
    renderWithProviders(<TeamsStep />);

    expect(await screen.findByRole("checkbox", { name: /^Loisir/ }), "témoin : la case reflète la ligne servie").not.toBeChecked();
    await act(async () => {
      await Promise.resolve();
    });
    expect(h.updatePlanTeam).not.toHaveBeenCalled();
    expect(h.createOverride).not.toHaveBeenCalled();
  });

  /** Porté de `PeriodTeams.member.test.tsx` : un Membre lit la sélection et n'écrit nulle part. */
  it("période, Membre : la sélection se lit, la case est inerte, rien ne s'écrit", async () => {
    const user = userEvent.setup();
    h.canManage.value = false;
    openPeriod();
    renderWithProviders(<TeamsStep />);

    const box = screen.getByRole("checkbox", { name: /^SM1/ });
    expect(box).toBeChecked();
    expect(box).toBeDisabled();
    await user.click(box);
    expect(h.updatePlanTeam).not.toHaveBeenCalled();
  });

  /**
   * Ligne 30, site période (jumeau planning de saison : `TeamsStep.test.tsx`, « un échec de lecture des lignes du
   * plan ») : sans ses lignes, chaque case disparaîtrait en silence ; l'écran dit l'échec et offre de réessayer.
   */
  it("période : un échec de lecture des lignes du plan s'affiche comme un échec, jamais comme des cases", async () => {
    const user = userEvent.setup();
    h.linesFailed.value = true;
    openPeriod();
    renderWithProviders(<TeamsStep />);

    const retry = screen.getByRole("button", { name: "Réessayer" });
    expect(retry.closest('[role="alert"]'), "l'échec est annoncé").not.toBeNull();
    expect(screen.queryAllByRole("checkbox"), "aucune case rendue sans sa ligne").toHaveLength(0);
    await user.click(retry);
    expect(h.linesRetry).toHaveBeenCalled();
    expect(h.updatePlanTeam).not.toHaveBeenCalled();
  });
});

describe("étape Équipes unique — les séances du planning ouvert", () => {
  /** Porté de « PeriodTeams — session guard » (`PeriodSteps.test.tsx`). */
  it("période : les séances sont celles de la ligne du plan ; un champ vidé n'écrit rien, une valeur s'écrit sur la ligne", async () => {
    const user = userEvent.setup();
    openPeriod();
    h.lines = [line(T1, "plan-1", { sessionsPerWeek: 1 }), line(T2, "plan-1")];
    renderWithProviders(<TeamsStep />);

    const sessions = screen.getByRole("spinbutton", { name: /SM1/ });
    expect(sessions, "la valeur du plan (1), pas celle de l'équipe (2)").toHaveValue(1);

    await user.clear(sessions);
    await user.tab();
    expect(writesFor(T1), "un champ vidé ne part jamais à 0").toEqual([]);

    await user.type(sessions, "3");
    await user.tab();
    expect(writesFor(T1).at(-1)).toEqual(expect.objectContaining({ sessionsPerWeek: 3 }));
    expect(h.updateTeam).not.toHaveBeenCalled();
  });

  /** Porté de « PeriodTeams — repère de mutualisation (P2-51 + #11) » ; jumeau saison : `TeamsStep.test.tsx`. */
  it("période : la mutualisation se rapporte aux séances du plan (1 sur 1), pas à celles de l'équipe", () => {
    openPeriod();
    h.lines = [line(T1, "plan-1", { sessionsPerWeek: 1 }), line(T2, "plan-1")];
    h.sharedBlocks = [
      { id: "b1", version: 1, createdAt: "2026-08-31T00:00:00+00:00", updatedAt: "2026-08-31T00:00:00+00:00", schedulePlanId: "plan-1", teamIds: ["t1", "t2"], commonSessions: 1, label: null, sessions: [] } satisfies SharedTrainingBlock,
    ];
    renderWithProviders(<TeamsStep />);

    expect(screen.getByText(/Mutualisée : 1 séance sur 1 avec U13/)).toBeInTheDocument();
  });
});

describe("étape Équipes unique — ce que la période faisait déjà", () => {
  /** Porté de « PeriodTeams — liens par équipe » (falsification #2). */
  it("période : un groupe créé depuis « Liens » s'ancre sur le plan de la période", async () => {
    const user = userEvent.setup();
    openPeriod();
    renderWithProviders(<TeamsStep />);

    await user.click(screen.getByRole("button", { name: TEAMS_TEXTS.linksOfTeam("SM1") }));
    await user.click(screen.getByRole("tab", { name: "Mutualisation" }));
    await user.click(screen.getByRole("button", { name: "Nouveau groupe" }));
    await user.click(within(screen.getByRole("dialog")).getByRole("checkbox", { name: "U13" }));
    await user.click(screen.getByRole("button", { name: "Créer le groupe" }));

    expect(h.stbCreate).toHaveBeenCalledOnce();
    expect(h.stbCreate.mock.calls[0][0]).toMatchObject({ schedulePlanId: "plan-1" });
  });

  /**
   * Lot 11 — une passerelle est un objet de la structure du club (plus de copie par période) : l'étape Équipes d'une
   * période et sa fenêtre « Liens » lisent les passerelles du CLUB, avec leur intensité, sans jamais demander celles du
   * planning ouvert ; la fenêtre les liste sans ajout ni suppression, dit où elles se créent, et (PR 2) porte la case
   * de la PÉRIODE ouverte (`linksPlanId` → modale → section).
   */
  it("période : les passerelles du club se lisent avec leur intensité et la case de la période, sans ajout ni suppression", async () => {
    const user = userEvent.setup();
    openPeriod();
    // Une troisième équipe, non liée : l'absence d'ajout ne doit rien à « toutes les équipes sont déjà liées ».
    h.teams = [T1, T2, T3];
    h.lines = [line(T1, "plan-1"), line(T2, "plan-1"), line(T3, "plan-1")];
    h.teamLinks = [{ id: "l1", teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED" }] satisfies TeamLink[];
    h.planLinks = [{ id: "pl1", schedulePlanId: "plan-1", teamLinkId: "l1", participates: true, trainingIntensity: "HARD" }];
    renderWithProviders(<TeamsStep />);

    expect(screen.getByText(/Passerelle avec U13 \(Préféré\)/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: TEAMS_TEXTS.linksOfTeam("SM1") }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).queryByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.deleteAria("SM1", "U13") })).toBeNull();
    expect(within(dialog).queryByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.add })).toBeNull();
    expect(within(dialog).getByText(MATCHES_TEAM_LINKS_TEXTS.createdInStructure)).toBeInTheDocument();
    expect(h.linksReads.length).toBeGreaterThan(0);
    expect(h.linksReads.every((args) => 0 === args.length)).toBe(true);
    expect(within(dialog).getByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM1", "U13") })).toBeChecked();
    expect(within(dialog).getByRole("combobox", { name: MATCHES_TEAM_LINKS_TEXTS.planIntensityAria("SM1", "U13") })).toHaveValue("HARD");
    expect(h.planLinksReads.length).toBeGreaterThan(0);
    expect(h.planLinksReads.every((args) => "plan-1" === args[0])).toBe(true);
  });

  /** Porté de « PeriodTeams — garder ses créneaux de saison » (PR 6 / lot 8, décision 9 A). */
  it("période : « garde ses créneaux de saison » se voit pour la seule équipe concernée et se retire après confirmation", async () => {
    const user = userEvent.setup();
    openPeriod();
    h.constraints = [
      { id: "ss-t1", name: "Garder les créneaux de saison", scope: "TEAM", scopeTargetId: "t1", family: "SEASON_SLOTS", ruleType: "PREFERRED", config: {}, isActive: true } satisfies Constraint,
    ];
    renderWithProviders(<TeamsStep />);

    expect(screen.queryByRole("button", { name: "Ne plus garder les créneaux de saison de U13" })).toBeNull();
    await user.click(screen.getByRole("button", { name: "Ne plus garder les créneaux de saison de SM1" }));
    expect(h.deleteConstraint).not.toHaveBeenCalled();
    await user.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Confirmer" }));
    expect(h.deleteConstraint).toHaveBeenCalledWith("ss-t1");
  });

  /** Porté de « PeriodTeams — default team selection (E3) + toggles » (« Tout le club », ramp sans effet). */
  it("période : « Tout le club » coche les seules équipes décochées ; sans rien à cocher, rien ne s'écrit ni ne se dit « appliqué »", async () => {
    const user = userEvent.setup();
    openPeriod();
    h.teams = [T1, T2, T3];
    h.lines = [line(T1, "plan-1"), line(T2, "plan-1", { participates: false }), line(T3, "plan-1")];
    const first = renderWithProviders(<TeamsStep />);

    await user.click(screen.getByRole("button", { name: "Tout le club" }));
    expect(writesFor(T2)).toEqual([expect.objectContaining({ participates: true })]);
    expect(writesFor(T1)).toEqual([]);
    expect(writesFor(T3)).toEqual([]);
    first.unmount();

    h.updatePlanTeam.mockClear();
    vi.mocked(toast.success).mockClear();
    h.lines = [line(T1, "plan-1"), line(T2, "plan-1"), line(T3, "plan-1")];
    renderWithProviders(<TeamsStep />);
    await user.click(screen.getByRole("button", { name: "Tout le club" }));
    expect(h.updatePlanTeam).not.toHaveBeenCalled();
    expect(toast.success).not.toHaveBeenCalledWith("Sélection appliquée");
  });

  /**
   * Lot 6, PR 8d (décision préréglages) : un préréglage qui décoche au moins une équipe à qui quelque chose sera RETIRÉ
   * ouvre UNE fenêtre récapitulative — chaque équipe concernée nommée avec ses lignes d'annonce, rien d'écrit avant
   * « Décocher », « Annuler » n'écrit rien, « Décocher » envoie chaque écriture avec le jeton de SA ligne (sans jeton, le
   * serveur refuse 409 `impact_to_confirm`). Jumeau serveur du refus sans jeton : `backend/tests/Api/PlanLinesApiTest.php::testUncheckingATeamThatLosesAReservationRequiresTheAnnouncementToken`
   * (et sans jeton pour le seul sommeil : `::testUncheckingATeamThatOnlyHasDormantThingsNeedsNoToken`). La fenêtre d'une seule équipe : le test « la fenêtre s'ouvre si quelque chose
   * concerne l'équipe » plus haut.
   */
  it("période : « Fanion seul » qui retire des réservations ouvre une seule fenêtre, n'écrit qu'à « Décocher », chaque ligne avec son jeton", async () => {
    const user = userEvent.setup();
    openPeriod();
    h.teams = [T1, T2, T3];
    h.lines = [line(T1, "plan-1"), line(T2, "plan-1"), line(T3, "plan-1")];
    h.uncheckImpacts = {
      "pt-t2": [{ key: "plan_team_reservation", count: 2, one: "créneau réservé (t2)", many: "créneaux réservés (t2)", effect: "removed" }],
      "pt-t3": [
        { key: "plan_team_locked_session", count: 1, one: "séance verrouillée (t3)", many: "séances verrouillées (t3)", effect: "removed" },
        { key: "plan_team_rule", count: 1, one: "règle en sommeil (t3)", many: "règles en sommeil (t3)", effect: "dormant" },
      ],
    };
    renderWithProviders(<TeamsStep />);

    await user.click(screen.getByRole("button", { name: TEAMS_TEXTS.rampFanion }));
    const dialog = await screen.findByRole("dialog");
    expect(screen.getAllByRole("dialog"), "une seule fenêtre pour tout le préréglage").toHaveLength(1);
    expect(within(dialog).getAllByText(/U13/).length, "U13 nommée").toBeGreaterThan(0);
    expect(within(dialog).getAllByText(/Loisir/).length, "Loisir nommée").toBeGreaterThan(0);
    expect(within(dialog).getByText(/2 créneaux réservés \(t2\)/)).toBeInTheDocument();
    expect(within(dialog).getByText(/1 séance verrouillée \(t3\)/)).toBeInTheDocument();
    expect(within(dialog).getByText(/1 règle en sommeil \(t3\)/)).toBeInTheDocument();
    expect(h.updatePlanTeam, "rien ne s'écrit avant « Décocher »").not.toHaveBeenCalled();

    await user.click(within(dialog).getByRole("button", { name: TEAMS_TEXTS.uncheckCancel }));
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    expect(h.updatePlanTeam, "« Annuler » n'écrit rien").not.toHaveBeenCalled();

    await user.click(screen.getByRole("button", { name: TEAMS_TEXTS.rampFanion }));
    await user.click(within(await screen.findByRole("dialog")).getByRole("button", { name: TEAMS_TEXTS.uncheckConfirm }));
    await waitFor(() => expect(writesFor(T2)).toEqual([expect.objectContaining({ participates: false, confirmToken: "tok-pt-t2" })]));
    expect(writesFor(T3)).toEqual([expect.objectContaining({ participates: false, confirmToken: "tok-pt-t3" })]);
    expect(writesFor(T1), "le Fanion reste coché").toEqual([]);
  });

  /**
   * Lot 6, PR 8d (décision préréglages) : une annonce illisible ne vaut jamais « rien ne la concerne » — la fenêtre
   * s'ouvre, dit l'échec, « Décocher » reste inactif et rien ne s'écrit. Même promesse pour une seule équipe :
   * `UncheckTeamDialog.test.tsx` (« un échec de lecture de l'annonce se dit »).
   */
  it("période : « Fanion seul » dont une annonce est illisible dit l'échec, « Décocher » reste inactif, rien ne s'écrit", async () => {
    const user = userEvent.setup();
    openPeriod();
    h.teams = [T1, T2, T3];
    h.lines = [line(T1, "plan-1"), line(T2, "plan-1"), line(T3, "plan-1")];
    h.fetchUncheckImpact.mockImplementation((planTeamId: string) =>
      "pt-t3" === planTeamId ? Promise.reject(new Error("annonce illisible")) : Promise.resolve({ lines: [], confirmToken: `tok-${planTeamId}` }),
    );
    renderWithProviders(<TeamsStep />);

    await user.click(screen.getByRole("button", { name: TEAMS_TEXTS.rampFanion }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText(TEAMS_TEXTS.uncheckRampImpactLoadError)).toBeInTheDocument();
    expect(within(dialog).getByRole("button", { name: TEAMS_TEXTS.uncheckConfirm })).toBeDisabled();
    expect(h.updatePlanTeam, "rien ne s'écrit sur une annonce illisible").not.toHaveBeenCalled();
  });

  /** Lot 6, PR 8d (décision préréglages) : rien à retirer (lignes en sommeil seulement, ou aucune) = le préréglage s'applique sans fenêtre, comme avant. */
  it("période : « Fanion seul » sans rien à retirer s'applique directement, sans fenêtre", async () => {
    const user = userEvent.setup();
    openPeriod();
    h.teams = [T1, T2, T3];
    h.lines = [line(T1, "plan-1"), line(T2, "plan-1"), line(T3, "plan-1")];
    h.uncheckImpacts = { "pt-t2": [{ key: "plan_team_link", count: 1, one: "passerelle en sommeil", many: "passerelles en sommeil", effect: "dormant" }] };
    renderWithProviders(<TeamsStep />);

    await user.click(screen.getByRole("button", { name: TEAMS_TEXTS.rampFanion }));
    await waitFor(() => expect(writesFor(T2)).toEqual([expect.objectContaining({ participates: false })]));
    expect(writesFor(T3)).toEqual([expect.objectContaining({ participates: false })]);
    expect(screen.queryByRole("dialog"), "rien à retirer : pas de fenêtre").not.toBeInTheDocument();
  });
});

/** Ouvre le Wizard d'une période par son entrée « e1 », son plan pas encore résolu (le store n'a pas de `planId`). */
function openPeriodUnresolved(): void {
  useWizardStore.setState({ planId: null, mode: "period", calendarEntryId: "e1" });
}

describe("étape Équipes unique — le Wizard d'une période avant que son plan soit résolu", () => {
  /**
   * Le Wizard d'une période s'ouvre par son entrée de calendrier ; le plan de l'entrée se résout d'abord
   * (`PeriodPlanOpener`). Tant qu'il ne l'est pas, l'étape n'offre aucun geste d'écriture (aucune ne viserait le bon
   * plan) et dit où en est la résolution : chargement, échec avec « Réessayer », période sans espace de travail. Jumeau
   * navigateur du cas résolu : `tests/e2e/wizard-plan.spec.ts` (entrée par « Ajuster », lignes de la période écrites).
   */
  it.each([
    {
      cas: "chargement",
      anchor: { state: "loading", planId: null },
      dit: async () => {
        expect(screen.getByText(WIZARD_TEXTS.periodPlanLoading)).toBeInTheDocument();
      },
    },
    {
      cas: "échec",
      anchor: { state: "failed", planId: null, retry: h.anchorRetry },
      dit: async () => {
        const retry = screen.getByRole("button", { name: "Réessayer" });
        expect(retry.closest('[role="alert"]'), "l'échec est annoncé").not.toBeNull();
        expect(screen.getByText(WIZARD_TEXTS.periodPlanLoadError)).toBeInTheDocument();
        await userEvent.click(retry);
        expect(h.anchorRetry).toHaveBeenCalledOnce();
      },
    },
    {
      cas: "pas d'espace de travail",
      anchor: { state: "absent", planId: null },
      dit: async () => {
        // Un état réglé, jamais un chargement sans fin ; le libellé de la porte n'a pas de clé centralisée.
        expect(screen.queryByText(WIZARD_TEXTS.periodPlanLoading)).toBeNull();
        expect(screen.getByText(/espace de travail/)).toBeInTheDocument();
      },
    },
  ])("plan non résolu ($cas) : aucun geste d'écriture, l'état de la résolution est dit", async ({ anchor, dit }) => {
    h.periodAnchor.value = anchor;
    openPeriodUnresolved();
    renderWithProviders(<TeamsStep />);
    await act(async () => {
      await Promise.resolve();
    });

    await dit();
    expect(screen.queryAllByRole("checkbox"), "aucune case à cocher").toHaveLength(0);
    expect(screen.queryByRole("button", { name: TEAMS_TEXTS.rampAll })).toBeNull();
    expect(h.anchor.value, "aucune ligne lue, sur aucun plan").toBeNull();
    expect(useWizardStore.getState().planId, "aucun plan ouvert").toBeNull();
    expect(h.updatePlanTeam).not.toHaveBeenCalled();
  });

  it("plan résolu (témoin) : le Wizard s'ouvre sur le plan de l'entrée et l'étape en lit les lignes", async () => {
    openPeriodUnresolved();
    renderWithProviders(<TeamsStep />);

    expect(await screen.findByRole("checkbox", { name: /^SM1/ })).toBeChecked();
    expect(useWizardStore.getState().planId).toBe("plan-1");
    expect(h.anchor.value).toBe("plan-1");
  });
});
