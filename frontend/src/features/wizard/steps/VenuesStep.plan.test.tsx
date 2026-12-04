import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { Closure } from "@/features/cockpit/api";
import { openListbox, pickListboxOption } from "@/test/pickListboxOption";
import { renderWithProviders } from "@/test/utils";

/**
 * PROMESSE (lot 6, PR 8a, ligne 28 du plan `specs/evolution/lot-conception-6-les-gestes-et-les-ecrans.md`) : une seule
 * étape Gymnases pour tous les plannings. Chaque gymnase y a sa case « participe » dans le planning ouvert, lue et
 * écrite sur SA ligne de ce planning (`/api/plan_venues`), planning de saison compris ; dans une période, l'étape montre
 * et modifie la grille que la période possède (ADR-0002), comme le faisait son écran propre.
 *
 * Les cas du volet gymnases de `PeriodSteps.test.tsx` sont portés ici sur l'étape unique, rendue telle que le Wizard la
 * monte (`<VenuesStep />`, le store ouvert sur le plan de la période) : seuls changent le rendu et, pour l'état
 * « désactivé », le contrat (la case « participe » de la ligne du plan remplace le mode DISABLED du réglage épars).
 * Non porté : « verrouille l'état actif/désactivé pendant la synchro » — sa raison (un second clic repartait en POST
 * create, 422) disparaît avec une ligne qui existe toujours et s'écrit en partie (PUT). « PeriodVenues n'écrit RIEN tant
 * que le plan n'est pas résolu » et les deux « T1 » (échec de l'ancre) : sans objet, le store porte le plan (`planId`).
 */

const createSlot = vi.fn();
const deleteSlot = vi.fn();
const seasonCreateSlot = vi.fn();
// Le masque de jours et la grille d'une période (#8 PR-B, indispo informative) — inchangés par la PR 8a.
const setMode = vi.fn();
const clearMode = vi.fn();
const resetGrid = vi.fn();
const clearGrid = vi.fn();
// Contrat PR 8a (plan, §5) : `usePlanVenues(planId)` / `useUpdatePlanVenue(planId)`.
const updatePlanVenue = vi.fn();
const conflictState: {
  venueIds: string[];
  closures: Closure[];
  fullyClosedVenueIds: string[];
  effectiveClosedWeekdays: Record<string, Record<string, "manual" | "default-incident">>;
  disabledVenueIds: string[];
} = { venueIds: [], closures: [], fullyClosedVenueIds: [], effectiveClosedWeekdays: {}, disabledVenueIds: [] };
const overridesVenueState: { data: Array<{ id: string; schedulePlanId: string; venueId: string; mode: "DISABLED" | "BLANK" | null; dayOverrides?: Record<string, "OPEN" | "CLOSED"> | null }> } = { data: [] };
interface PlanVenueLine { id: string; schedulePlanId: string; venueId: string; participates: boolean; closureLifted: boolean; dayOverrides: Record<string, "OPEN" | "CLOSED"> | null }
/** `null` = une ligne cochée par gymnase du club. */
const planVenuesState: { data: PlanVenueLine[] | null; anchor: string | null; failed: boolean } = { data: null, anchor: null, failed: false };
const retryPlanVenues = vi.fn();
// Le club a-t-il déjà généré (fin du parcours guidé) ? Servi par la session (`seasonPlan.hasFinishedVersion`).
const meState = { hasFinishedVersion: true };
const venueCanSplitState = { value: false };
// Le club n'a QU'UN gymnase par défaut : la plupart des cas portent sur une grille, et un second gymnase changerait ce
// que voient les assertions d'ensemble. Les rares cas qui ont besoin d'en changer l'ajoutent ici.
const extraVenuesState: { value: Array<{ id: string; name: string; color: string | null; canSplit: boolean; isActive: boolean }> } = { value: [] };
const periodSlotOverride: { value: Array<Record<string, unknown>> | null } = { value: null };
const deletePeriodSlotImpl: { value: (...a: unknown[]) => void } = { value: () => {} };
// Fidèle : invoque le onSuccess passé (c'est là que vit le retrait des réservations).
const updateSlot = vi.fn((_body: unknown, opts?: { onSuccess?: () => void }) => opts?.onSuccess?.());
const delReservation = vi.fn();
const reservationsState: { data: Array<{ id: string; venueId: string; dayOfWeek?: number; startTime?: string }> } = { data: [] };
const entryState: { data: { periodType: string } | undefined } = { data: { periodType: "closure" } };
// Les ancres REÇUES par les hooks de la grille : lire par le déclencheur au lieu du plan serait muet pour tsc (deux
// `string`) et l'API répondrait 200 avec une liste vide (lot C2).
const periodSlotsAnchor: { value: string | null } = { value: null };
const periodSlotWriteAnchor: { value: string | null } = { value: null };
const periodSlotsState = { failed: false, retry: vi.fn() };
// Lot 6, PR 2 (A3b) — l'annonce servie pour un créneau (faible par défaut : une réservation, aucune séance verrouillée),
// la grille du planning de saison, et la lecture réseau de l'annonce d'une grille de période.
const quietSlotImpact = (): Record<string, unknown> => ({
  blocked: false,
  reason: null,
  lines: [{ key: "slot_reservation", count: 1, one: "réservation d'équipe", many: "réservations d'équipe" }],
  plans: [],
  placedFixtures: 0,
  declaredFixtures: 0,
  playedFixtures: 0,
  strong: false,
  confirmToken: "",
  lockedSessions: [],
});
const slotImpactState: { value: Record<string, unknown> } = { value: quietSlotImpact() };
/** L'annonce forte d'un créneau qui porte la séance verrouillée des U15M1, mardi 18:00, avec son jeton. */
const strongSlotImpact = (confirmToken: string): Record<string, unknown> => ({
  ...quietSlotImpact(),
  lines: [{ key: "slot_hard_lock", count: 1, one: "séance verrouillée", many: "séances verrouillées" }],
  strong: true,
  confirmToken,
  lockedSessions: [{ teamName: "U15M1", dayOfWeek: 2, startTime: "18:00" }],
});
const seasonSlotsState: { value: Array<Record<string, unknown>> } = { value: [] };
const seasonDeleteSlot = vi.fn();
interface LockedSessionRow { teamName: string; dayOfWeek: number; startTime: string }
const noLockedSession = (): Promise<{ lockedSessions: LockedSessionRow[] }> => Promise.resolve({ lockedSessions: [] });
const fetchGridImpact = vi.fn<(planVenueId: string) => Promise<{ lockedSessions: LockedSessionRow[] }>>(() => noLockedSession());

const venuesOfClub = () => [{ id: "v1", name: "Gymnase A", color: "#ff0000", canSplit: venueCanSplitState.value, isActive: true }, ...extraVenuesState.value];
// Le masque et la fermeture levée d'un gymnase vivent sur sa ligne (lot 6, PR 8c) : `overridesVenueState` les y pose.
const linesOf = (planId: string): PlanVenueLine[] =>
  planVenuesState.data ??
  venuesOfClub().map((v) => {
    const o = overridesVenueState.data.find((x) => x.venueId === v.id);
    return { id: `pv-${v.id}`, schedulePlanId: planId, venueId: v.id, participates: "DISABLED" !== o?.mode, closureLifted: "BLANK" === o?.mode, dayOverrides: o?.dayOverrides ?? null };
  });

vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useCanManage: () => true,
  useMe: () => ({ data: { club: { id: "club-1", postalCode: "69100" }, seasonPlan: { id: "plan-saison", name: "Saison", chosenScheduleId: "v1", hasFinishedVersion: meState.hasFinishedVersion } } }),
  useWorkingSeason: () => undefined,
}));
vi.mock("@/shared/lib/socle", () => ({ useSocleValidated: () => true }));
vi.mock("@/shared/lib/travelStream", () => ({ useTravelStream: () => ({ connected: false, latest: null }) }));
// Lot 6, PR 2 (A3b) — l'annonce d'une grille de période passe par le VRAI hook (`useGridImpact`) : seul l'appel réseau
// est doublé, pour que l'échec, la relecture et l'attente soient ceux de react-query, pas ceux d'un double.
vi.mock("../api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("../api")>()),
  fetchGridImpact: (planVenueId: string) => fetchGridImpact(planVenueId),
}));
vi.mock("../queries", async (importOriginal) => ({
  useGridImpact: (await importOriginal<typeof import("../queries")>()).useGridImpact,
  // Planning de saison : sa grille (vide par défaut — la période en a un, c'est celui que l'étape doit montrer).
  useVenueSlots: () => ({ data: seasonSlotsState.value }),
  useCreateSlot: () => ({ mutate: seasonCreateSlot }),
  useUpdateSlot: () => ({ mutate: updateSlot, isPending: false }),
  useDeleteSlot: () => ({ mutate: seasonDeleteSlot }),
  useVenueOccupancies: () => ({ data: [], refetch: vi.fn() }),
  useCreateVenueOccupancy: () => ({ mutate: vi.fn() }),
  useUpdateVenueOccupancy: () => ({ mutate: vi.fn(), isPending: false }),
  useDeleteVenueOccupancy: () => ({ mutate: vi.fn() }),
  useVenueGeoCheck: () => ({ data: [] }),
  useLocateVenue: () => ({ mutate: vi.fn(), isPending: false }),
  useFfbbSalles: () => ({ data: { salles: [] } }),
  useFfbbSallesProches: () => ({ data: { salles: [] } }),
  useFfbbSallesByName: () => ({ data: { postalCode: null, salles: [] }, isPending: false }),
  // Une période : sa grille, son masque de jours, ses deux actions de grille.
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
  useGridSlots: (anchor: string | null) => {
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
  useUpdatePeriodSlot: () => ({ mutate: updateSlot, isPending: false }),
  useDeletePeriodSlot: () => ({ mutate: (...a: unknown[]) => deletePeriodSlotImpl.value(...a), isPending: false }),
  useVenuePeriodOverrides: () => ({ data: overridesVenueState.data, isFetching: false, isError: false, refetch: vi.fn() }),
  useUpdatePeriodVenueLine: () => ({ mutate: setMode, isPending: false }),
  useResetVenuePeriodGrid: () => ({ mutate: resetGrid, isPending: false }),
  useClearVenuePeriodGrid: () => ({ mutate: clearGrid, isPending: false }),
  usePlanVenues: (planId: string) => {
    planVenuesState.anchor = planId;
    if (planVenuesState.failed) {
      return { data: undefined, isError: true, isLoading: false, isPending: false, refetch: retryPlanVenues };
    }

    return { data: linesOf(planId), isError: false, isLoading: false, isPending: false, refetch: vi.fn() };
  },
  useUpdatePlanVenue: () => ({ mutate: updatePlanVenue, mutateAsync: updatePlanVenue, isPending: false }),
  useReservations: () => ({ data: reservationsState.data }),
  useDeleteReservation: () => ({ mutate: delReservation }),
  // P4-108 — l'impact d'une suppression de créneau vient du SERVEUR. Le mock rend l'épinglage de ce créneau.
  useDeletionImpact: () => ({
    data: slotImpactState.value,
    isPending: false,
    isError: false,
  }),
}));
vi.mock("@/shared/structure/teams", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/teams")>()),
  useTeams: () => ({ data: [] }),
}));
vi.mock("@/shared/structure/coaches", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/coaches")>()),
  useCoaches: () => ({ data: [] }),
}));
vi.mock("@/shared/structure/venues", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/venues")>()),
  useVenues: () => ({ data: venuesOfClub(), isSuccess: true }),
  useCreateVenue: () => ({ mutate: vi.fn(), isPending: false }),
  useUpdateVenue: () => ({ mutate: vi.fn(), isPending: false }),
  useDeleteVenue: () => ({ mutate: vi.fn() }),
}));
vi.mock("@/features/matches/queries", () => ({
  useVenueMatchWindows: () => ({ data: [] }),
  useTeamLinks: () => ({ data: [], isError: false }),
}));
vi.mock("@/features/matches/MatchWindowsEditor", () => ({ MatchWindowsEditor: () => null }));
vi.mock("@/features/cockpit/queries", () => ({
  useEntryConflicts: () => ({ data: { venueIds: conflictState.venueIds, closures: conflictState.closures, fullyClosedVenueIds: conflictState.fullyClosedVenueIds, effectiveClosedWeekdays: conflictState.effectiveClosedWeekdays, disabledVenueIds: conflictState.disabledVenueIds }, isError: false, refetch: vi.fn() }),
  useCalendarEntry: () => ({ data: entryState.data, isLoading: false }),
  useSchedulePlanForEntry: () => ({ data: { id: "plan-1" }, isLoading: false }),
  usePeriodAnchor: () => ({ state: "period", planId: "plan-1" }),
  anchorIsWritable: (a: { state: string }) => "period" === a.state,
}));
vi.mock("../parcImport/ParcImportModal", () => ({ ParcImportModal: () => null }));
vi.mock("./VenueGeocodeField", () => ({ VenueGeocodeField: () => null }));
vi.mock("./TravelMatrixModal", () => ({ TravelMatrixModal: () => null }));
vi.mock("@/shared/stores/toastStore", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

import { toast } from "@/shared/stores/toastStore";

import { useWizardStore } from "../store";
import { DELETE_CONFIRM_TEXTS } from "@/shared/components/ui/delete-confirm-texts";

import { WIZARD_TEXTS } from "../texts";
import { VenuesStep } from "./VenuesStep";

/** Ouvre le Wizard sur un planning (contrat PR 8a : `planId`, null = le planning de saison). */
function openPlanInStore(planId: string | null, calendarEntryId: string | null = null): void {
  useWizardStore.setState({ planId, mode: null === planId ? "season" : "period", calendarEntryId } as never);
}

/** L'étape Gymnases du Wizard ouvert sur la période « plan-1 » (entrée de calendrier « e1 »). */
function renderPeriodStep() {
  openPlanInStore("plan-1", "e1");
  return renderWithProviders(<VenuesStep />);
}

/** Confirme la fenêtre de suppression forte ouverte (la dernière) : écrire « supprimer », puis « Supprimer ». */
async function confirmStrongDeletion(): Promise<void> {
  const user = userEvent.setup();
  const dialogs = screen.getAllByRole("dialog");
  const dialog = dialogs[dialogs.length - 1] as HTMLElement;
  const confirm = within(dialog).getByRole("button", { name: "Supprimer" });
  expect(confirm, "une suppression forte ne se confirme pas sans le mot").toBeDisabled();
  await user.type(within(dialog).getByRole("textbox"), "supprimer");
  await user.click(confirm);
}

/** Confirme « Reprendre » / « Vider » d'une grille de période, une fois l'annonce lue (le bouton l'attend, A3-7). */
async function confirmGridAction(label: "Reprendre" | "Vider"): Promise<void> {
  const button = screen.getByRole("button", { name: label });
  await waitFor(() => expect(button).toBeEnabled());
  await userEvent.setup().click(button);
}

/** Les écritures de ligne envoyées pour un gymnase, corps aplati (`{ id, body }` ou `{ id, …champs }`). */
function venueWrites(venueId: string): Array<Record<string, unknown>> {
  return updatePlanVenue.mock.calls
    .map((call) => {
      const arg = (call as unknown[])[0] as Record<string, unknown> & { body?: Record<string, unknown> };
      return { ...arg, ...(arg.body ?? {}) };
    })
    .filter((w) => w.id === `pv-${venueId}` || w.venueId === venueId);
}

/** Une ligne de plan décochée pour le gymnase « v1 » de la période. */
function v1Sidelined(over: Partial<PlanVenueLine> = {}): PlanVenueLine[] {
  return [{ id: "pv-v1", schedulePlanId: "plan-1", venueId: "v1", participates: false, closureLifted: false, dayOverrides: null, ...over }];
}

afterEach(() => {
  vi.clearAllMocks();
  extraVenuesState.value = [];
  conflictState.venueIds = [];
  conflictState.closures = [];
  conflictState.fullyClosedVenueIds = [];
  conflictState.effectiveClosedWeekdays = {};
  conflictState.disabledVenueIds = [];
  overridesVenueState.data = [];
  planVenuesState.data = null;
  planVenuesState.anchor = null;
  planVenuesState.failed = false;
  meState.hasFinishedVersion = true;
  deletePeriodSlotImpl.value = deleteSlot;
  venueCanSplitState.value = false;
  reservationsState.data = [];
  periodSlotOverride.value = null;
  periodSlotsState.failed = false;
  entryState.data = { periodType: "closure" };
  slotImpactState.value = quietSlotImpact();
  seasonSlotsState.value = [];
  fetchGridImpact.mockReset();
  fetchGridImpact.mockImplementation(() => noLockedSession());
});
// Remis AVANT chaque cas, pas après : l'étape encore montée se re-rendrait hors `act` à la remise du store.
beforeEach(() => openPlanInStore(null));

describe("étape Gymnases unique — la case « participe » de chaque planning", () => {
  it("planning de saison : le gymnase a sa case, lue de sa ligne ; décocher n'écrit que cette ligne, sans toucher à la grille", async () => {
    const user = userEvent.setup();
    openPlanInStore(null);
    planVenuesState.data = [{ id: "pv-v1", schedulePlanId: "plan-saison", venueId: "v1", participates: true, closureLifted: false, dayOverrides: null }];
    renderWithProviders(<VenuesStep />);

    const box = screen.getByRole("checkbox", { name: /^Gymnase A/ });
    expect(box).toBeChecked();
    await user.click(box);

    expect(venueWrites("v1")).toEqual([expect.objectContaining({ participates: false })]);
    expect(seasonCreateSlot).not.toHaveBeenCalled();
    expect(setMode).not.toHaveBeenCalled();
  });

  /**
   * Lot 6, PR 2 (A3b), ligne A3-3 du plan : supprimer un créneau du planning de SAISON qui porte une séance verrouillée
   * demande d'écrire « supprimer » et envoie le jeton de l'annonce (jumeau serveur : plan de scénario A3-2 de
   * `supprimer-emporte-ce-qui-en-depend.feature`). Aujourd'hui l'écran envoie l'identifiant seul : le serveur refuserait.
   */
  it("planning de saison : supprimer un créneau qui porte une séance verrouillée envoie le jeton de l'annonce", async () => {
    const user = userEvent.setup();
    openPlanInStore(null);
    seasonSlotsState.value = [{ id: "s1", venueId: "v1", dayOfWeek: 2, startTime: "18:00:00", durationMinutes: 90, capacity: 1, schedulePlanId: "plan-saison" }];
    slotImpactState.value = strongSlotImpact("jeton-s1");
    renderWithProviders(<VenuesStep />);

    await user.click(screen.getByTitle(/^18:00 .*modifier$/));
    await user.click(screen.getByRole("button", { name: WIZARD_TEXTS.deleteLabel }));
    expect(seasonDeleteSlot, "pas avant confirmation").not.toHaveBeenCalled();
    await confirmStrongDeletion();

    expect(seasonDeleteSlot.mock.calls[0]?.[0]).toEqual(expect.objectContaining({ id: "s1", confirm: "jeton-s1" }));
  });

  it("période : la case se lit sur la ligne du plan de la période", () => {
    planVenuesState.data = v1Sidelined();
    renderPeriodStep();

    expect(planVenuesState.anchor, "les lignes sont lues par le plan de la période").toBe("plan-1");
    expect(screen.getByRole("checkbox", { name: /^Gymnase A/ })).not.toBeChecked();
  });
});

/** Le lien qui mène à « Structure du club » (route `/structure`), s'il est rendu. */
function structureLink(): HTMLElement | undefined {
  return screen.queryAllByRole("link").find((link) => "/structure" === link.getAttribute("href"));
}

describe("étape Gymnases unique — ce que l'étape ne fait pas se fait dans « Structure du club » (lignes 29 et 30 du plan)", () => {
  /**
   * Lot 11, T16, site gymnases (remplace la « corbeille du parcours guidé » du lot 6, ligne 29 ; jumeau équipes :
   * `TeamsStep.test.tsx`, « Wizard de saison, … : les équipes se lisent ») : le Wizard de saison lit les gymnases comme
   * une période, parcours guidé compris — ni ajout, ni renommage, ni corbeille ; l'étape mène à la structure.
   */
  it.each([
    { parcours: "parcours guidé (rien généré)", hasFinishedVersion: false },
    { parcours: "planning déjà généré", hasFinishedVersion: true },
  ])("planning de saison, $parcours : ni création ni renommage de gymnase, l'étape mène à la structure", ({ hasFinishedVersion }) => {
    meState.hasFinishedVersion = hasFinishedVersion;
    renderWithProviders(<VenuesStep />);

    expect(screen.getByRole("textbox", { name: WIZARD_TEXTS.renameVenueLabel }), "témoin : la fiche du gymnase est rendue, en lecture").toBeDisabled();
    expect(screen.queryByText(WIZARD_TEXTS.addVenuesSectionTitle), "aucun ajout de gymnase").toBeNull();
    expect(screen.queryByRole("button", { name: WIZARD_TEXTS.deleteVenueLabel })).toBeNull();
    expect(structureLink(), "créer, renommer, supprimer : l'étape mène à « Structure du club »").toBeDefined();
  });

  /**
   * Ligne 30, site gymnases (jumeau équipes : `TeamsStep.test.tsx`, « dans une période, ni création ni renommage ») :
   * dans le Wizard d'une période, la structure des gymnases se lit — ni ajout, ni renommage, ni corbeille ; l'étape mène
   * à la structure. La grille de la période, elle, reste modifiable (cas de la grille ci-dessous).
   */
  it("période : ni création ni renommage de gymnase, l'étape mène à la structure", () => {
    renderPeriodStep();

    expect(screen.getByRole("textbox", { name: WIZARD_TEXTS.renameVenueLabel }), "témoin : la fiche du gymnase est rendue, en lecture").toBeDisabled();
    expect(screen.queryByText(WIZARD_TEXTS.addVenuesSectionTitle), "aucun ajout de gymnase").toBeNull();
    expect(screen.queryByRole("button", { name: WIZARD_TEXTS.deleteVenueLabel })).toBeNull();
    expect(structureLink(), "créer, renommer, supprimer : l'étape mène à « Structure du club »").toBeDefined();
  });

  /**
   * Ligne 30, sites gymnases (jumeau équipes : `TeamsStep.test.tsx`, « un échec de lecture des lignes du plan ») : sans
   * ses lignes, la case « participe » retomberait sur un défaut crédible ou disparaîtrait en silence ; l'écran dit
   * l'échec et offre de réessayer, sans rendre la case.
   */
  it.each([
    { planning: "planning de saison", open: () => renderWithProviders(<VenuesStep />) },
    { planning: "période", open: renderPeriodStep },
  ])("$planning : un échec de lecture des lignes du plan s'affiche comme un échec, jamais comme une case", async ({ open }) => {
    planVenuesState.failed = true;
    open();

    const retry = screen.getByRole("button", { name: "Réessayer" });
    expect(retry.closest('[role="alert"]'), "l'échec est annoncé").not.toBeNull();
    expect(screen.queryByRole("checkbox", { name: WIZARD_TEXTS.venueParticipatesAria("Gymnase A") }), "aucune case rendue sans sa ligne").toBeNull();
    await userEvent.click(retry);
    expect(retryPlanVenues).toHaveBeenCalled();
    expect(updatePlanVenue).not.toHaveBeenCalled();
  });
});

describe("étape Gymnases unique, période — la grille de la période, gymnase par gymnase", () => {
  it("montre la grille de la période et ajoute un créneau au clic sur une case", async () => {
    renderPeriodStep();
    // Le créneau de la période (Mer 20:00) est dessiné dans la grille.
    expect(screen.getByTitle(/^20:00 .* cliquer pour modifier$/)).toBeInTheDocument();

    await userEvent.click(screen.getByRole("button", { name: "Lun 18:00" }));
    expect(createSlot).toHaveBeenCalledWith(expect.objectContaining({ venueId: "v1", dayOfWeek: 1, startTime: "18:00", capacity: 1 }));
  });

  it("autorise un ajout par clic en soir\u00e9e, comme la grille de saison (pas de borne 22:00)", async () => {
    // Revue #8 PR-B round 2 finding #3 : la saison n'a AUCUNE borne de fin de journ\u00e9e (un
    // 21:00\u201322:30 y est l\u00e9gitime). Ma borne END_MIN rendait la p\u00e9riode plus stricte que
    // la saison et bloquait m\u00eame un simple changement de jour. On l'a retir\u00e9e.
    renderPeriodStep();
    await userEvent.click(screen.getByRole("button", { name: "Mar 21:00" }));
    expect(createSlot).toHaveBeenCalledWith(expect.objectContaining({ venueId: "v1", dayOfWeek: 2, startTime: "21:00" }));
  });

  it("pose un cr\u00e9neau \u00e0 la dur\u00e9e choisie dans la barre \u00ab \u00c0 poser \u00bb (et non 90 min impos\u00e9es)", async () => {
    // P4-43 : la pose \u00e9tait fig\u00e9e \u00e0 90 min quoi qu'on fasse \u2014 un cr\u00e9neau de 2h se posait en
    // deux gestes (poser, puis rouvrir l'\u00e9diteur). La barre de la saison manquait ici.
    const user = userEvent.setup();
    renderPeriodStep();

    await user.selectOptions(screen.getByLabelText("Dur\u00e9e \u00e0 poser"), "120");
    await user.click(screen.getByRole("button", { name: "Lun 18:00" }));

    expect(createSlot).toHaveBeenCalledWith(expect.objectContaining({ venueId: "v1", dayOfWeek: 1, startTime: "18:00", durationMinutes: 120, capacity: 1 }));
  });

  it("la dur\u00e9e \u00e0 poser SURVIT au changement de gymnase (comme en saison)", async () => {
    // L'\u00e9tat vit dans le parent : le panneau est remont\u00e9 par `key={selected.id}`, donc l'y
    // loger remettrait 90 min \u00e0 chaque changement de gymnase \u2014 le gestionnaire qui r\u00e9partit
    // des cr\u00e9neaux de 2h sur trois gymnases le repaierait \u00e0 chaque fois, sans le voir.
    extraVenuesState.value = [{ id: "v2", name: "Gymnase B", color: "#00ff00", canSplit: false, isActive: true }];
    const user = userEvent.setup();
    renderPeriodStep();

    await user.selectOptions(screen.getByLabelText("Dur\u00e9e \u00e0 poser"), "120");
    await pickListboxOption(user, "Gymnase", "Gymnase B");

    expect(screen.getByLabelText("Dur\u00e9e \u00e0 poser")).toHaveValue("120");
  });

  it("REFUSE une pose qui franchirait minuit, en nommant la dur\u00e9e que l'\u00e9cran offre d\u00e9sormais", async () => {
    // Le message de minuit \u00e9tait surcharg\u00e9 ici (\u00ab ajustez-la dans l'\u00e9diteur \u00bb) parce que la
    // pose n'offrait aucun r\u00e9glage. La barre existe : le message par d\u00e9faut, qui NOMME la
    // dur\u00e9e, redevient vrai \u2014 et le point de surcharge de `slotPlacementError` est retir\u00e9.
    const user = userEvent.setup();
    renderPeriodStep();

    await user.selectOptions(screen.getByLabelText("Dur\u00e9e \u00e0 poser"), "150");
    await user.click(screen.getByRole("button", { name: "Lun 22:45" }));

    expect(createSlot).not.toHaveBeenCalled();
    expect(toast.error).toHaveBeenCalledWith(expect.stringMatching(/ne peut pas durer 2h30 .*apr\u00e8s minuit/));
  });

  it("clic sur un cr\u00e9neau ouvre l'\u00e9diteur avec un choix de DUR\u00c9E (r\u00e9gression saison combl\u00e9e)", async () => {
    // Finding #6 : le panneau n'offrait aucun \u00e9diteur, dur\u00e9e fig\u00e9e \u00e0 90 min. On r\u00e9utilise
    // le geste de la saison : clic sur le cr\u00e9neau \u2192 modale jour/heure/dur\u00e9e.
    renderPeriodStep();
    await userEvent.click(screen.getByTitle(/^20:00 .*modifier$/));
    expect(screen.getByRole("dialog")).toBeInTheDocument();
    expect(screen.getByLabelText("Dur\u00e9e")).toBeInTheDocument();
  });

  it("supprimer un cr\u00e9neau passe par une confirmation qui annonce l'impact (jamais en silence)", async () => {
    // Finding #9 : la suppression partait sans confirmation, alors que le m\u00eame geste en
    // saison passe par DeleteConfirm. Invariant n\u00b04.
    const del = vi.fn();
    deletePeriodSlotImpl.value = del;
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));
    await user.click(screen.getByRole("button", { name: "Supprimer" }));
    expect(del).not.toHaveBeenCalled(); // pas avant confirmation
    // Round 2 finding #7 : supprimer un créneau de PÉRIODE ne touche QUE cette période — la
    // confirmation ne doit pas laisser croire qu'elle atteint « les plannings de période ».
    expect(screen.queryByText(/plannings de période/)).toBeNull();
    // La confirmation propose un bouton « Supprimer » définitif.
    const confirmButtons = screen.getAllByRole("button", { name: /Supprimer/ });
    await user.click(confirmButtons[confirmButtons.length - 1]);
    // Lot 6, PR 2 (A3b) : la mutation reçoit `{ id, confirm }` (patron `useDeleteTeam`), le jeton porté à part.
    expect(del).toHaveBeenCalledWith(expect.objectContaining({ id: "ps1" }), expect.anything());
    deletePeriodSlotImpl.value = deleteSlot;
  updateSlot.mockClear();
  delReservation.mockClear();
  venueCanSplitState.value = false;
  reservationsState.data = [];
  periodSlotOverride.value = null;
  });

  /**
   * Lot 6, PR 2 (A3b), ligne A3-3 du plan : supprimer un cr\u00e9neau de P\u00c9RIODE qui porte une s\u00e9ance verrouill\u00e9e envoie le
   * jeton de l'annonce, sans quoi le serveur refuse (409 `impact_to_confirm`). Jumeau serveur : sc\u00e9nario \u00ab \u2026 sans jeton \u00e0
   * jour, la suppression est refus\u00e9e \u00bb de `supprimer-emporte-ce-qui-en-depend.feature`.
   */
  it("supprimer un cr\u00e9neau de p\u00e9riode qui porte une s\u00e9ance verrouill\u00e9e envoie le jeton de l'annonce", async () => {
    const del = vi.fn();
    deletePeriodSlotImpl.value = del;
    slotImpactState.value = strongSlotImpact("jeton-ps1");
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));
    await user.click(screen.getByRole("button", { name: "Supprimer" }));

    await confirmStrongDeletion();

    expect(del.mock.calls[0]?.[0]).toEqual(expect.objectContaining({ id: "ps1", confirm: "jeton-ps1" }));
    deletePeriodSlotImpl.value = deleteSlot;
  });

  it("gymnase d\u00e9coch\u00e9 : la grille est inerte au CLAVIER (fieldset disabled), pas juste \u00e0 la souris", () => {
    // Finding #8 : pointer-events-none ne bloque que la souris. Un <fieldset disabled>
    // sort les boutons de l'ordre de tabulation et les d\u00e9sactive.
    planVenuesState.data = v1Sidelined();
    renderPeriodStep();
    expect(screen.getByRole("button", { name: "Lun 18:00" })).toBeDisabled();
    // La barre « À poser » est DANS le fieldset (revue #351) : laissée dehors, son indice
    // « cliquez la grille » restait lisible en pleine opacité au-dessus d'une grille gelée.
    // Le geste et son réglage s'éteignent ensemble.
    expect(screen.getByLabelText("Durée à poser")).toBeDisabled();
  });

  it("liste TOUS les gymnases interdits, pas seulement celui sélectionné (indicateur d'ensemble)", () => {
    // Revue #8 PR-B round 2 finding #5 : avec un sélecteur (une grille à la fois), le badge
    // par gymnase ne montre que le gymnase choisi ; un gymnase interdit non sélectionné
    // passait inaperçu. Une alerte d'ensemble nomme tous les interdits.
    // D3 (P2-22) — le libellé est désormais au grain JOUR, plus « INTERDIT cette période ».
    conflictState.venueIds = ["v1"];
    conflictState.closures = [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [5, 6, 7] }];
    renderPeriodStep();
    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent(/Gymnase A.*Indispo ven–dim du 1\/5 au 10\/5 — Travaux/);
  });

  // D3 (P2-22) — une fermeture qui ne couvre QUE ven–dim n'est plus présentée comme un
  // interdit « toute la période » : le grain est le JOUR, pris de `weekdays` (serveur).
  it("nomme la fermeture au grain JOUR (« ven–dim »), plus « INTERDIT cette période »", () => {
    conflictState.venueIds = ["v1"];
    conflictState.closures = [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [5, 6, 7] }];
    renderPeriodStep();
    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent("Indispo ven–dim du 1/5 au 10/5 — Travaux");
    expect(alert).not.toHaveTextContent("INTERDIT cette période");
    expect(screen.queryByText(/toute la période/)).toBeNull();
  });

  it("dit « toute la période » quand les 7 jours de la fenêtre sont fermés", () => {
    conflictState.venueIds = ["v1"];
    conflictState.closures = [{ constraintId: "cc", venueId: "v1", title: "Congés", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [1, 2, 3, 4, 5, 6, 7] }];
    renderPeriodStep();
    expect(screen.getByRole("alert")).toHaveTextContent("Indispo toute la période du 1/5 au 10/5 — Congés");
  });

  // Indispo INFORMATIVE (2026-08-18) — le surfaçage P2-37 D6 (interrupteur caché, raison à sa
  // place) est PÉRIMÉ : le serveur accepte désormais le geste. L'interrupteur REVIENT sur un
  // gymnase entièrement fermé ; la raison RESTE affichée (information), pas à la place du geste.
  it("gymnase entièrement fermé : la case REVIENT, la raison reste en information", async () => {
    conflictState.venueIds = ["v1"];
    conflictState.closures = [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [1, 2, 3, 4, 5, 6, 7] }];
    conflictState.fullyClosedVenueIds = ["v1"];
    conflictState.effectiveClosedWeekdays = { v1: { "1": "default-incident", "2": "default-incident", "3": "default-incident", "4": "default-incident", "5": "default-incident", "6": "default-incident", "7": "default-incident" } };
    renderPeriodStep();

    // La case est là et fonctionne (le serveur ne refuse plus).
    await userEvent.click(screen.getByRole("checkbox", { name: /^Gymnase A/ }));
    expect(venueWrites("v1")).toEqual([expect.objectContaining({ participates: false })]);
    // La raison reste dite en clair — information, pas remplacement du geste (bandeau + en-tête).
    expect(screen.getAllByText(/Indispo toute la période du 1\/5 au 10\/5 — Travaux/).length).toBeGreaterThan(0);
  });

  // TÉMOIN (P2-37 D6) — une fermeture PARTIELLE ne change RIEN : le gymnase reste ACTIF, son
  // interrupteur reste là et fonctionne (les jours fermés sont déjà barrés dans la grille depuis
  // P2-22). Ce test échouerait si l'on désactivait un gymnase seulement PARTIELLEMENT fermé.
  it("fermeture PARTIELLE : la case RESTE et s'écrit (témoin)", async () => {
    conflictState.venueIds = ["v1"];
    conflictState.closures = [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [5, 6, 7] }];
    conflictState.fullyClosedVenueIds = []; // partielle : pas entièrement fermé
    renderPeriodStep();

    const box = screen.getByRole("checkbox", { name: /^Gymnase A/ });
    expect(box, "une fermeture partielle ne décoche rien").toBeChecked();
    await userEvent.click(box);
    expect(venueWrites("v1")).toEqual([expect.objectContaining({ participates: false })]);
  });

  it("décocher un gymnase écrit sa ligne, sans toucher à sa grille", async () => {
    renderPeriodStep();

    await userEvent.click(screen.getByRole("checkbox", { name: /^Gymnase A/ }));
    expect(venueWrites("v1")).toEqual([expect.objectContaining({ participates: false })]);
    // Aucune écriture de grille : c'est toute la promesse de la case.
    expect(createSlot).not.toHaveBeenCalled();
    expect(deleteSlot).not.toHaveBeenCalled();
    expect(resetGrid).not.toHaveBeenCalled();
    expect(clearGrid).not.toHaveBeenCalled();
  });

  it("recocher ne détruit RIEN — la grille revient telle quelle", async () => {
    // Arbitrage fondateur : la participation et la source de la grille sont deux contrôles
    // distincts. Recocher ne recopie pas la saison — les épinglages que décocher avait
    // préservés restent (revue #8, round 4).
    planVenuesState.data = v1Sidelined();
    renderPeriodStep();

    await userEvent.click(screen.getByRole("checkbox", { name: /^Gymnase A/ }));
    expect(venueWrites("v1")).toEqual([expect.objectContaining({ participates: true })]);
    expect(resetGrid).not.toHaveBeenCalled();
    expect(deleteSlot).not.toHaveBeenCalled();
  });

  it("préserve la capacité d'un créneau de gymnase divisible à l'édition (pas de downgrade silencieux)", async () => {
    venueCanSplitState.value = true;
    periodSlotOverride.value = [{ id: "ps1", venueId: "v1", dayOfWeek: 3, startTime: "20:00:00", durationMinutes: 90, capacity: 2, schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));
    expect(updateSlot).toHaveBeenCalledWith(expect.objectContaining({ body: expect.objectContaining({ capacity: 2 }) }), expect.anything());
  });

  // Lot A « l'export ne ment plus » (décision fondateur 2026-10-11) : le libellé de groupe
  // appartient au planning de SAISON. En période, le champ n'existe plus — même sur un créneau
  // partageable — et le payload porte toujours `groupLabel: null` (le back le refuserait sinon).
  it("en période, aucun champ de libellé même sur un créneau partageable — le payload porte null", async () => {
    venueCanSplitState.value = true;
    periodSlotOverride.value = [{ id: "ps1", venueId: "v1", dayOfWeek: 3, startTime: "20:00:00", durationMinutes: 90, capacity: 2, schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));
    expect(screen.queryByRole("textbox", { name: "Libellé de groupe" })).toBeNull();
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));
    expect(updateSlot).toHaveBeenCalledWith(expect.objectContaining({ body: expect.objectContaining({ capacity: 2, groupLabel: null }) }), expect.anything());
  });

  it("en période, un créneau legacy portant un libellé n'affiche aucun champ et le payload l'efface", async () => {
    venueCanSplitState.value = true;
    periodSlotOverride.value = [{ id: "ps1", venueId: "v1", dayOfWeek: 3, startTime: "20:00:00", durationMinutes: 90, capacity: 2, groupLabel: "CEC3", schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));
    expect(screen.queryByRole("textbox", { name: "Libellé de groupe" })).toBeNull();
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));
    expect(updateSlot).toHaveBeenCalledWith(expect.objectContaining({ body: expect.objectContaining({ capacity: 2, groupLabel: null }) }), expect.anything());
  });

  // V3 (6A, 2026-10-10) — le back déplace LUI-MÊME les réservations du créneau (P4-44,
  // EntityCascadeDeleter::moveChildrenOfSlot) ; le front ne les supprime plus (ça emporterait
  // leur verrou HARD matérialisé). La confirmation devient informative : « elle suivra ».
  it("déplacer un créneau réservé : la réservation SUIT (un PUT seul, aucun DELETE)", async () => {
    reservationsState.data = [{ id: "r1", venueId: "v1", dayOfWeek: 3, startTime: "20:00:00" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));
    await user.selectOptions(screen.getByLabelText("Jour"), "2");
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));
    // Rien n'est écrit tant que la confirmation n'est pas validée.
    expect(updateSlot).not.toHaveBeenCalled();
    // Le texte annonce que la réservation SUIT le créneau — plus « la retirera ».
    expect(screen.getByText(/elle suivra le créneau/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Déplacer" }));
    // Un PUT seul (le déplacement) ; JAMAIS un DELETE — il emporterait le verrou de la réservation.
    expect(updateSlot).toHaveBeenCalledTimes(1);
    expect(delReservation).not.toHaveBeenCalled();
  });

  it("déplacer un créneau à deux réservations : « elles suivront », un PUT seul, aucun DELETE", async () => {
    reservationsState.data = [
      { id: "r1", venueId: "v1", dayOfWeek: 3, startTime: "20:00:00" },
      { id: "r2", venueId: "v1", dayOfWeek: 3, startTime: "20:00:00" },
    ];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));
    await user.selectOptions(screen.getByLabelText("Jour"), "2");
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));
    // Accord pluriel : « 2 réservations … elles suivront ».
    expect(screen.getByText(/2 réservations d'équipe : elles suivront le créneau/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Déplacer" }));
    expect(updateSlot).toHaveBeenCalledTimes(1);
    expect(delReservation).not.toHaveBeenCalled();
    expect(toast.error).not.toHaveBeenCalled();
  });

  it("autorise l'édition d'un créneau du soir qui finit après 22:00 (pas de borne côté période)", async () => {
    periodSlotOverride.value = [{ id: "ps1", venueId: "v1", dayOfWeek: 1, startTime: "21:00:00", durationMinutes: 90, capacity: 1, schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^21:00 .*modifier$/));
    await user.selectOptions(screen.getByLabelText("Jour"), "3");
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));
    expect(updateSlot).toHaveBeenCalled();
  });

  it("REFUSE d'enregistrer un créneau qui franchirait minuit, et ne l'envoie pas", async () => {
    // ⚠ Ce test garde le CÂBLAGE, pas la règle : `slotPlacementError` a ses propres tests
    // unitaires, mais on pouvait supprimer ses quatre appels sans qu'un seul test rougisse
    // (revue #349 round 2). Il faut donc vérifier ici qu'un geste
    // réel est bloqué, pas seulement qu'une fonction pure rend le bon message.
    periodSlotOverride.value = [{ id: "ps1", venueId: "v1", dayOfWeek: 1, startTime: "20:00:00", durationMinutes: 90, capacity: 1, schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));

    await user.clear(screen.getByLabelText("Début"));
    await user.type(screen.getByLabelText("Début"), "23:30");
    await user.selectOptions(screen.getByLabelText("Durée"), "90");
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));

    expect(updateSlot).not.toHaveBeenCalled();
    expect(screen.getByRole("alert")).toHaveTextContent(/après minuit/);
  });

  it("affiche la durée COURANTE d'un créneau même absente de la liste proposée", async () => {
    // Même règle que le select « Jour » : un select ne peut pas montrer une valeur qu'il
    // n'offre pas. 30 min n'est pas dans `DURATIONS` mais l'API l'accepte (`Range(min: 15)`),
    // et le champ s'ouvrait VIDE — le gestionnaire lisait « pas de durée » sur un créneau
    // qui en a une.
    periodSlotOverride.value = [{ id: "ps1", venueId: "v1", dayOfWeek: 1, startTime: "20:00:00", durationMinutes: 30, capacity: 1, schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));

    expect(screen.getByLabelText("Durée")).toHaveValue("30");
  });

  it("laisse déplacer un créneau AU dimanche depuis la modale d'édition", async () => {
    // ⚠ Le select « Jour » portait sa PROPRE liste amputée du dimanche, distincte de la
    // géométrie de la grille : rendre le dimanche posable au clic l'aurait laissé
    // inatteignable ici, et un créneau du dimanche s'y serait ouvert sur un champ VIDE.
    // La règle « les sept jours » vaut partout où un jour se choisit, pas seulement dans
    // la grille (P4-37 : corriger la RÈGLE, pas le cas).
    periodSlotOverride.value = [{ id: "ps1", venueId: "v1", dayOfWeek: 1, startTime: "20:00:00", durationMinutes: 90, capacity: 1, schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));

    await user.selectOptions(screen.getByLabelText("Jour"), "7");
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));

    expect(updateSlot).toHaveBeenCalledWith(expect.objectContaining({ body: expect.objectContaining({ dayOfWeek: 7 }) }), expect.anything());
  });

  it("ouvre un créneau DU dimanche sur son vrai jour, pas sur un champ vide", async () => {
    periodSlotOverride.value = [{ id: "ps1", venueId: "v1", dayOfWeek: 7, startTime: "20:00:00", durationMinutes: 90, capacity: 1, schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();
    await user.click(screen.getByTitle(/^20:00 .*modifier$/));

    // Sans l'option, le `value={7}` du select ne correspondait à rien : le champ
    // s'affichait vide, et toute autre retouche l'enregistrait sur un jour non lu.
    expect(screen.getByLabelText("Jour")).toHaveValue("7");
  });

  /**
   * CE TEST A CHANGÉ DE SENS (lot 6, PR 2, tranche A3b, ligne A3-3 du plan) : le créneau « hors grille » se supprimait
   * d'un clic ; il passe désormais par la même fenêtre que les autres créneaux, qui annonce ce qui part et, quand il porte
   * une séance verrouillée, demande d'écrire « supprimer » et envoie le jeton de l'annonce (jumeau serveur : scénario
   * « Un créneau qui porte une séance verrouillée se supprime en confirmant… », `supprimer-emporte-ce-qui-en-depend.feature`).
   */
  it("rend visible un créneau sur un jour ABERRANT, et sa suppression passe par la fenêtre qui envoie le jeton", async () => {
    // Round 2 finding #6 : un créneau sur un jour que la grille ne montre pas serait servi
    // au solveur tout en restant invisible. On le montre dans un bandeau d'alerte, avec un
    // bouton Supprimer, plutôt que de le laisser agir en silence.
    // ⚠ Le cas d'origine était le DIMANCHE ; P4-37 a traité la cause (les sept jours sont
    // rendus). Le filet ne rattrape donc plus qu'un jour hors semaine — donnée importée ou
    // dérive — et c'est ce cas-là que ce test garde désormais.
    const del = vi.fn();
    deletePeriodSlotImpl.value = del;
    slotImpactState.value = strongSlotImpact("jeton-odd1");
    periodSlotOverride.value = [{ id: "odd1", venueId: "v1", dayOfWeek: 9, startTime: "10:00:00", durationMinutes: 90, capacity: 1, schedulePlanId: "plan-1" }];
    const user = userEvent.setup();
    renderPeriodStep();

    expect(screen.getByText(/jour non affichable/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: /Supprimer/ }));
    expect(del, "plus aucune suppression d'un clic").not.toHaveBeenCalled();
    await confirmStrongDeletion();
    expect(del.mock.calls[0]?.[0]).toEqual(expect.objectContaining({ id: "odd1", confirm: "jeton-odd1" }));
    deletePeriodSlotImpl.value = deleteSlot;
  });

  // P4-37 — la CAUSE : le dimanche n'était pas affichable, donc un créneau posé ce jour-là
  // n'existait que dans le filet ci-dessus. Il vit maintenant dans la grille.
  it("affiche un créneau du dimanche DANS la grille, plus dans le filet", () => {
    periodSlotOverride.value = [{ id: "sun1", venueId: "v1", dayOfWeek: 7, startTime: "10:00:00", durationMinutes: 90, capacity: 1, schedulePlanId: "plan-1" }];
    renderPeriodStep();

    expect(screen.queryByText(/jour non affichable/)).toBeNull();
  });

  it("gèle les actions de grille d'un gymnase décoché au lieu de les laisser partir", async () => {
    // Décoché, le gymnase garde sa grille (recocher la rend telle quelle) : la reprendre ou la
    // vider pendant qu'il ne participe pas détruirait en silence ce que la coche préserve.
    planVenuesState.data = v1Sidelined();
    renderPeriodStep();

    expect(screen.getByRole("button", { name: /Reprendre la grille/ })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Vider la grille" })).toBeDisabled();
  });

  it("reprendre la grille prévient de ce qu'elle emporte, puis appelle l'action atomique", async () => {
    // « J'informe le gestionnaire qu'un changement de créneau de gymnase va supprimer
    // tous les créneaux réservés du gymnase » (fondateur).
    reservationsState.data = [{ id: "r1", venueId: "v1" }, { id: "r2", venueId: "v1" }];
    const user = userEvent.setup();
    renderPeriodStep();

    await user.click(screen.getByRole("button", { name: /Reprendre la grille/ }));
    expect(screen.getByText(/2 réservations sur ce gymnase seront supprimées/)).toBeInTheDocument();
    expect(resetGrid).not.toHaveBeenCalled(); // rien avant la confirmation

    await confirmGridAction("Reprendre");
    expect(resetGrid).toHaveBeenCalledWith("pv-v1", expect.anything());
  });

  it("vider la grille appelle l'action atomique clear-grid, apr\u00e8s confirmation", async () => {
    // « Vider » est une ACTION, pas un PUT de mode BLANK : router par le mode serait un
    // no-op quand le mode ne change pas (garde d'idempotence), donc un « vidé » mensonger.
    // L'endpoint clear-grid vide \u00e0 chaque appel (revue #8 PR-B, finding #1).
    const user = userEvent.setup();
    renderPeriodStep();

    await user.click(screen.getByRole("button", { name: "Vider la grille" }));
    expect(clearGrid).not.toHaveBeenCalled(); // rien avant confirmation

    await confirmGridAction("Vider");
    expect(clearGrid).toHaveBeenCalledWith("pv-v1", expect.anything());
    expect(setMode).not.toHaveBeenCalled(); // jamais par un mode
  });

  /**
   * Lot 6, PR 2 (A3b), ligne A3-7 du plan : vider la grille d'une période annonce, avant confirmation, chaque séance
   * verrouillée qu'elle emporte — lue au serveur (`GET /api/plan_venues/{id}/grid-impact`) — et dit qu'elle part de
   * toutes les versions ; le bouton attend la lecture. Jumeau serveur : scénario A3-7 de
   * `supprimer-emporte-ce-qui-en-depend.feature`.
   */
  it("vider la grille nomme la séance verrouillée qui part, et n'est confirmable qu'une fois l'annonce lue", async () => {
    const sessions = [{ teamName: "U15M1", dayOfWeek: 2, startTime: "18:00" }];
    let resolve: (value: { lockedSessions: LockedSessionRow[] }) => void = () => {};
    fetchGridImpact.mockImplementation(() => new Promise((r) => (resolve = r)));
    const user = userEvent.setup();
    renderPeriodStep();

    await user.click(screen.getByRole("button", { name: "Vider la grille" }));
    const dialog = screen.getByRole("dialog");
    expect(fetchGridImpact).toHaveBeenCalledWith("pv-v1");
    expect(within(dialog).getByRole("button", { name: "Vider" }), "pas de confirmation à l'aveugle").toBeDisabled();

    resolve({ lockedSessions: sessions });
    await waitFor(() => expect(within(dialog).getByRole("button", { name: "Vider" })).toBeEnabled());
    expect(dialog).toHaveTextContent(WIZARD_TEXTS.gridLockedSessionsLine(sessions));
    expect(dialog).toHaveTextContent(DELETE_CONFIRM_TEXTS.lockedSessionsLeaveEveryVersion(1));

    await user.click(within(dialog).getByRole("button", { name: "Vider" }));
    expect(clearGrid).toHaveBeenCalledWith("pv-v1", expect.anything());
  });

  /** Lot 6, PR 2 (A3b), ligne A3-7 : reprendre la grille nomme CHAQUE séance verrouillée qui part (pluriel). */
  it("reprendre la grille nomme chacune des séances verrouillées qui partent", async () => {
    const sessions = [
      { teamName: "U15M1", dayOfWeek: 2, startTime: "18:00" },
      { teamName: "U13M1", dayOfWeek: 2, startTime: "19:30" },
    ];
    fetchGridImpact.mockImplementation(() => Promise.resolve({ lockedSessions: sessions }));
    const user = userEvent.setup();
    renderPeriodStep();

    await user.click(screen.getByRole("button", { name: /Reprendre la grille/ }));
    const dialog = screen.getByRole("dialog");
    await waitFor(() => expect(dialog).toHaveTextContent(WIZARD_TEXTS.gridLockedSessionsLine(sessions)));
    expect(dialog).toHaveTextContent("U13M1");
    expect(dialog).toHaveTextContent(DELETE_CONFIRM_TEXTS.lockedSessionsLeaveEveryVersion(2));
  });

  /**
   * Lot 6, PR 2 (A3b), ligne A3-7 : une annonce de grille qui n'a pas pu être lue ne se lit jamais comme « rien ne part » —
   * l'échec se dit, avec « Réessayer », et la confirmation reste fermée jusqu'à une lecture réussie.
   */
  it("une annonce de grille illisible se dit, se relit, et ferme la confirmation en attendant", async () => {
    fetchGridImpact
      .mockImplementationOnce(() => Promise.reject(new Error("réseau")))
      .mockImplementation(() => Promise.resolve({ lockedSessions: [{ teamName: "U15M1", dayOfWeek: 2, startTime: "18:00" }] }));
    const user = userEvent.setup();
    renderPeriodStep();

    await user.click(screen.getByRole("button", { name: "Vider la grille" }));
    const dialog = screen.getByRole("dialog");
    const retry = await within(dialog).findByRole("button", { name: "Réessayer" });
    expect(within(dialog).getByRole("alert")).toBeInTheDocument();
    const confirm = within(dialog).getByRole("button", { name: "Vider" });
    expect(confirm, "l'échec de lecture n'ouvre pas la confirmation").toBeDisabled();
    await user.click(confirm);
    expect(clearGrid).not.toHaveBeenCalled();

    await user.click(retry);
    await waitFor(() => expect(within(dialog).getByRole("button", { name: "Vider" })).toBeEnabled());
    expect(fetchGridImpact).toHaveBeenCalledTimes(2);
    expect(dialog).toHaveTextContent("U15M1");
  });

  it("reprendre appelle toujours l'action atomique reset-grid, jamais un enchaînement d'appels", async () => {
    // reset-grid vide ET recopie c\u00f4t\u00e9 serveur en UN appel : jamais la s\u00e9quence « poser
    // VIERGE puis supprimer la ligne », qui laisserait une grille vid\u00e9e si le second
    // \u00e9chouait (revue #8 PR-B). Vrai quel que soit l'\u00e9tat de d\u00e9part.
    overridesVenueState.data = [{ id: "o1", schedulePlanId: "plan-1", venueId: "v1", mode: "BLANK" }];
    const user = userEvent.setup();
    renderPeriodStep();

    await user.click(screen.getByRole("button", { name: /Reprendre la grille/ }));
    await confirmGridAction("Reprendre");
    expect(resetGrid).toHaveBeenCalledWith("pv-v1", expect.anything());
    expect(clearMode).not.toHaveBeenCalled();
  });
});

describe("étape Gymnases unique, période — coches jour (indispo informative, 2026-08-18)", () => {
  it("montre une rangée de 7 coches jour, cochées quand le jour est ouvert", () => {
    renderPeriodStep();
    expect(screen.getByRole("checkbox", { name: "Lundi — Gymnase A" })).toBeChecked();
    expect(screen.getByRole("checkbox", { name: "Dimanche — Gymnase A" })).toBeChecked();
  });

  it("un jour fermé par l'indisponibilité déclarée est décoché, avec sa provenance", () => {
    conflictState.effectiveClosedWeekdays = { v1: { "6": "default-incident" } };
    renderPeriodStep();
    const sat = screen.getByRole("checkbox", { name: "Samedi — Gymnase A" });
    expect(sat).not.toBeChecked();
    expect(sat.getAttribute("title")).toMatch(/indisponibilité déclarée/);
  });

  it("un jour décoché à la main porte la provenance « décoché manuellement »", () => {
    conflictState.effectiveClosedWeekdays = { v1: { "6": "manual" } };
    renderPeriodStep();
    const sat = screen.getByRole("checkbox", { name: "Samedi — Gymnase A" });
    expect(sat).not.toBeChecked();
    expect(sat.getAttribute("title")).toMatch(/décoché manuellement/);
  });

  it("un jour rouvert malgré l'indisponibilité est coché, avec sa provenance", () => {
    overridesVenueState.data = [{ id: "o1", schedulePlanId: "plan-1", venueId: "v1", mode: null, dayOverrides: { "6": "OPEN" } }];
    renderPeriodStep();
    const sat = screen.getByRole("checkbox", { name: "Samedi — Gymnase A" });
    expect(sat).toBeChecked();
    expect(sat.getAttribute("title")).toMatch(/réactivé malgré/);
  });

  it("décocher un jour ouvert écrit CLOSED dans le masque", async () => {
    renderPeriodStep();
    await userEvent.click(screen.getByRole("checkbox", { name: "Samedi — Gymnase A" }));
    expect(setMode).toHaveBeenCalledWith({ id: "pv-v1", body: { dayOverrides: { 6: "CLOSED" } } });
  });

  it("cocher un jour fermé par l'incident écrit OPEN dans le masque", async () => {
    conflictState.effectiveClosedWeekdays = { v1: { "6": "default-incident" } };
    renderPeriodStep();
    await userEvent.click(screen.getByRole("checkbox", { name: "Samedi — Gymnase A" }));
    expect(setMode).toHaveBeenCalledWith({ id: "pv-v1", body: { dayOverrides: { 6: "OPEN" } } });
  });

  it("recliquer un jour vers son défaut EFFACE le masque de la ligne quand il redevient vide", async () => {
    overridesVenueState.data = [{ id: "o1", schedulePlanId: "plan-1", venueId: "v1", mode: null, dayOverrides: { "6": "OPEN" } }];
    renderPeriodStep();
    // Le jour est ouvert (réactivé) : le recliquer retire l'entrée OPEN → masque vide → effacé sur la ligne.
    await userEvent.click(screen.getByRole("checkbox", { name: "Samedi — Gymnase A" }));
    expect(setMode).toHaveBeenCalledWith({ id: "pv-v1", body: { dayOverrides: null } });
  });

  it("« Réactiver malgré l'indisponibilité » ouvre les 7 jours (masque OPEN×7)", async () => {
    conflictState.venueIds = ["v1"];
    conflictState.closures = [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [1, 2, 3, 4, 5, 6, 7] }];
    conflictState.fullyClosedVenueIds = ["v1"];
    conflictState.effectiveClosedWeekdays = { v1: { "1": "default-incident", "2": "default-incident", "3": "default-incident", "4": "default-incident", "5": "default-incident", "6": "default-incident", "7": "default-incident" } };
    renderPeriodStep();
    await userEvent.click(screen.getByRole("button", { name: /Réactiver malgré/ }));
    expect(setMode).toHaveBeenCalledWith({ id: "pv-v1", body: { dayOverrides: { 1: "OPEN", 2: "OPEN", 3: "OPEN", 4: "OPEN", 5: "OPEN", 6: "OPEN", 7: "OPEN" } } });
  });

  it("« Revenir au défaut » efface le masque et la fermeture levée de la ligne", async () => {
    overridesVenueState.data = [{ id: "o1", schedulePlanId: "plan-1", venueId: "v1", mode: null, dayOverrides: { "6": "CLOSED" } }];
    conflictState.effectiveClosedWeekdays = { v1: { "6": "manual" } };
    renderPeriodStep();
    await userEvent.click(screen.getByRole("button", { name: "Revenir au défaut" }));
    expect(setMode).toHaveBeenCalledWith({ id: "pv-v1", body: { closureLifted: false, dayOverrides: null } });
  });

  it("gymnase DÉCOCHÉ : la rangée de jours est grisée et conserve les coches", () => {
    planVenuesState.data = v1Sidelined({ dayOverrides: { "6": "CLOSED" } });
    overridesVenueState.data = [{ id: "o1", schedulePlanId: "plan-1", venueId: "v1", mode: null, dayOverrides: { "6": "CLOSED" } }];
    renderPeriodStep();
    expect(screen.getByRole("checkbox", { name: "Samedi — Gymnase A" })).toBeDisabled();
  });

  it("le bandeau d'ensemble liste aussi les jours décochés à la main", () => {
    conflictState.effectiveClosedWeekdays = { v1: { "6": "manual" } };
    renderPeriodStep();
    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent(/décoché/);
  });
});

// P2-43 volet (ii) — le sélecteur de gymnase TAISAIT l'état : un gymnase DÉSACTIVÉ (mode) était
// invisible, une fermeture partielle indistincte d'une totale. Chaque option porte désormais son
// état effectif SERVI (désactivé / indisponible toute la période / fermé {jours} / rien).
describe("étape Gymnases unique, période — le sélecteur de gymnase porte l'état effectif (P2-43 volet ii)", () => {
  // L'état effectif vit désormais en SOUS-LIGNE de l'option (Listbox, P4-164 PR-2), le NOM reste
  // intact — on ouvre la liste et on lit le texte de l'option (nom + sous-ligne).
  it("annonce « désactivé » (mode DISABLED — invisible auparavant)", async () => {
    extraVenuesState.value = [{ id: "v2", name: "Gymnase B", color: null, canSplit: false, isActive: true }];
    conflictState.disabledVenueIds = ["v2"];
    const user = userEvent.setup();
    renderPeriodStep();

    const opt = within(await openListbox(user, "Gymnase")).getByRole("option", { name: "Gymnase B" });
    expect(opt).toHaveTextContent("désactivé");
  });

  it("annonce « indisponible toute la période » (gymnase entièrement fermé)", async () => {
    conflictState.fullyClosedVenueIds = ["v1"];
    conflictState.effectiveClosedWeekdays = { v1: { "1": "default-incident", "2": "default-incident", "3": "default-incident", "4": "default-incident", "5": "default-incident", "6": "default-incident", "7": "default-incident" } };
    const user = userEvent.setup();
    renderPeriodStep();

    const opt = within(await openListbox(user, "Gymnase")).getByRole("option", { name: "Gymnase A" });
    expect(opt).toHaveTextContent("indisponible toute la période");
  });

  it("annonce « fermé {jours} » (fermeture partielle — masque manuel OU indispo déclarée)", async () => {
    conflictState.effectiveClosedWeekdays = { v1: { "6": "default-incident", "7": "manual" } };
    const user = userEvent.setup();
    renderPeriodStep();

    const opt = within(await openListbox(user, "Gymnase")).getByRole("option", { name: "Gymnase A" });
    expect(opt).toHaveTextContent("fermé samedi, dimanche");
  });

  it("rien pour un gymnase OUVERT (pas de bruit)", async () => {
    const user = userEvent.setup();
    renderPeriodStep();

    const opt = within(await openListbox(user, "Gymnase")).getByRole("option", { name: "Gymnase A" });
    expect(opt).toHaveTextContent("Gymnase A");
    expect(opt).not.toHaveTextContent("désactivé");
    expect(opt).not.toHaveTextContent("fermé");
    expect(opt).not.toHaveTextContent("indisponible");
  });
});

// P2-43 volet (i) — la modale d'édition d'un créneau sur un jour fermé ne le disait pas. Décision
// fondateur (a) : poser reste PERMIS, l'éditeur doit seulement LE DIRE. Aucun blocage nouveau.
describe("étape Gymnases unique, période — l’éditeur de créneau dit qu'un créneau tombe un jour fermé (P2-43 volet i)", () => {
  const openEditor = async () => {
    renderPeriodStep();
    await userEvent.click(screen.getByTitle(/^20:00 .*modifier$/));
    return screen.getByRole("dialog");
  };

  it("indisponibilité déclarée : « Créneau inactif — le mercredi est fermé (indisponibilité déclarée…) »", async () => {
    // ps1 est un MERCREDI (jour 3) : on ferme le mercredi (indisponibilité déclarée).
    conflictState.effectiveClosedWeekdays = { v1: { "3": "default-incident" } };
    conflictState.closures = [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [3] }];
    const dialog = await openEditor();

    expect(within(dialog).getByText(/Créneau inactif — le mercredi est fermé/)).toBeInTheDocument();
    expect(within(dialog).getByText(/indisponibilité déclarée/)).toBeInTheDocument();
    // Aucun blocage : « Enregistrer » reste actif.
    expect(within(dialog).getByRole("button", { name: "Enregistrer" })).toBeEnabled();
  });

  it("décoché à la main : la cause le dit (« décoché manuellement »)", async () => {
    conflictState.effectiveClosedWeekdays = { v1: { "3": "manual" } };
    const dialog = await openEditor();

    expect(within(dialog).getByText(/Créneau inactif — le mercredi est fermé/)).toBeInTheDocument();
    expect(within(dialog).getByText(/décoché manuellement/)).toBeInTheDocument();
  });

  it("jour OUVERT : aucune mention (pas de bruit, pas de blocage)", async () => {
    const dialog = await openEditor();

    expect(within(dialog).queryByText(/Créneau inactif/)).not.toBeInTheDocument();
  });
});

/** Porté de « PeriodStructure — l'ancre des réglages » (ADR-0002 inv. 5, lots C2 et C3, NR P4-1). */
describe("étape Gymnases unique — la grille d'une période est celle de son plan", () => {
  it("compte les créneaux de LA PÉRIODE par gymnase, pas ceux du planning de saison", () => {
    // La saison n'a aucun créneau et la période en a un : le compte annoncé est celui qu'on servira.
    renderPeriodStep();
    expect(screen.getByText("1 créneau")).toBeInTheDocument();
  });

  it("lit et écrit les créneaux de sa grille par le PLAN de la période, jamais sur le planning de saison", async () => {
    renderPeriodStep();
    expect(periodSlotsAnchor.value).toBe("plan-1");

    await userEvent.click(screen.getByRole("button", { name: "Lun 18:00" }));
    expect(createSlot).toHaveBeenCalled();
    expect(periodSlotWriteAnchor.value).toBe("plan-1");
    expect(seasonCreateSlot).not.toHaveBeenCalled();
  });

  it("une grille de période qui n'a pas chargé ne se rend PAS comme une grille vide", async () => {
    const user = userEvent.setup();
    // Coercés en `[]`, les créneaux afficheraient « 0 créneau » : le gestionnaire re-dessine sa semaine → doublons.
    periodSlotsState.failed = true;
    renderPeriodStep();

    expect(screen.getByRole("alert")).toHaveTextContent(/Impossible de charger la grille/);
    expect(screen.queryByRole("button", { name: "Lun 18:00" })).toBeNull();
    await user.click(screen.getByRole("button", { name: "Réessayer" }));
    expect(periodSlotsState.retry).toHaveBeenCalled();
  });
});

