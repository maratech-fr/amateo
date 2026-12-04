import { act, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { HTTPError } from "ky";
import { beforeEach, describe, expect, it, vi } from "vitest";

import type { EntryConflictsResponse, SchedulePlan } from "@/features/cockpit/api";
import { COCKPIT_TEXTS } from "@/features/cockpit/texts";
import { frDateNumericNoYear } from "@/shared/lib/date";
import { errorMessage } from "@/shared/lib/errorMessage";
import { SESSION_TEXTS } from "@/shared/session/texts";
import { useToastStore } from "@/shared/stores/toastStore";
import { renderWithProviders, visibleTextOccurrences } from "@/test/utils";

import { stalenessMessage } from "./lib/staleness";
import { placedConflictLabel } from "./lib/placedConflictLabel";
import { placedRelayLabel } from "./lib/placedRelayLabel";
import { applyPendingChanges, createOverlayVersion, EngineTimeoutError, EngineVerificationInterruptedError, fillSchedule, GenerationInProgressError, getDiagnostics, getPendingChanges, getPendingImpact, getPlacedConflicts, getSlots, getSocleDeviation, getStructureHash, getTrainingSlots, listSchedules, loadVersion, lockSlot, moveSlot, MoveRejectedError, placeSlot, removeSlot, reworkSchedule, SlotEditError, TargetLockedError, validateSchedule } from "./api";
import { listTeams, listVenues } from "@/shared/structure/api";
import { regenerate } from "./api";
import type { Schedule } from "./api";
import { PlanningPage } from "./PlanningPage";
import { usePlanningStore } from "./store";
import { useWizardStore } from "@/features/wizard/store";
import { PLANNING_TEXTS } from "./texts";

// The api layer is mocked (not HTTP): ky + jsdom + MSW disagree on AbortSignal,
// so we exercise the screen from the api boundary down — queries, PlanningPage
// logic, the grid + all its panels — with fixture data.
const SID = "sched-1";

/**
 * Lot 2 — déposer une séance sur la case OCCUPÉE de U13 ouvre désormais le MENU à 3 choix (Prendre sa
 * place / Échanger / Mutualiser). Ce helper franchit le menu par « Prendre sa place » pour rejoindre
 * le chemin d'ÉVICTION historique que ces tests exercent (l'occupant U13 est une équipe non
 * verrouillée → le choix est toujours actif).
 */
async function takePlaceOnU13(user: ReturnType<typeof userEvent.setup>): Promise<void> {
  const occupied = screen.getByTitle(/U13 · Gymnase Alpha/);
  await user.click(occupied);
  await user.click(await screen.findByRole("button", { name: "Prendre sa place" }));
}

vi.mock("./api", () => {
  // F2b : mêmes classes réelles pour que `error instanceof …` branche depuis un moveSlot moqué.
  class MoveRejectedError extends Error {
    public violations: { rule: string; message: string; conflictingTeamId?: string | null; teamId?: string | null; coachId?: string | null; venueId?: string | null; dayOfWeek?: number | null; startTime?: string | null }[];

    constructor(violations: { rule: string; message: string; conflictingTeamId?: string | null; teamId?: string | null; coachId?: string | null; venueId?: string | null; dayOfWeek?: number | null; startTime?: string | null }[]) {
      super("move_rejected");
      this.name = "MoveRejectedError";
      this.violations = violations;
    }
  }
  class GenerationInProgressError extends Error {
    constructor() {
      super("generation_in_progress");
      this.name = "GenerationInProgressError";
    }
  }
  // P2-30 : verrou de cible / refus codé — classes RÉELLES pour que `instanceof` branche.
  class TargetLockedError extends Error {
    constructor(message: string) {
      super(message);
      this.name = "TargetLockedError";
    }
  }
  class SlotEditError extends Error {
    public code: string;

    constructor(code: string, message: string) {
      super(message);
      this.name = "SlotEditError";
      this.code = code;
    }
  }
  // Le timeout moteur (504) : classe RÉELLE pour que `error instanceof EngineTimeoutError` branche
  // vers l'état d'échec de la modale d'essai (et le toast nommé du geste réel).
  class EngineTimeoutError extends Error {
    constructor(message: string) {
      super(message);
      this.name = "EngineTimeoutError";
    }
  }
  // La vérification INTERROMPUE côté client (timeout ky / abort) — classe RÉELLE pour que
  // `error instanceof EngineVerificationInterruptedError` branche vers le message honnête.
  class EngineVerificationInterruptedError extends Error {
    constructor() {
      super("verification_interrupted");
      this.name = "EngineVerificationInterruptedError";
    }
  }
  // Lot C PR-2 : l'ABANDON volontaire (sous-classe) — classe RÉELLE pour que le garde
  // `error instanceof VerdictAbandonedError` de doPlace/doMove ne casse pas (instanceof undefined).
  class VerdictAbandonedError extends EngineVerificationInterruptedError {
    constructor() {
      super();
      this.name = "VerdictAbandonedError";
    }
  }
  // Lot 5, PR 6 : classe réelle pour le garde `error instanceof ChangesToConfirmError` des hooks de validation.
  class ChangesToConfirmError extends Error {
    constructor() {
      super("changes_to_confirm");
      this.name = "ChangesToConfirmError";
    }
  }
  return {
  ChangesToConfirmError,
  MoveRejectedError,
  GenerationInProgressError,
  TargetLockedError,
  SlotEditError,
  EngineTimeoutError,
  EngineVerificationInterruptedError,
  VerdictAbandonedError,
  reworkSchedule: vi.fn(() => Promise.resolve({ id: "work-1" })),
  fillSchedule: vi.fn(() => Promise.resolve({ id: "sched-fill" })),
  listSchedules: vi.fn(() => Promise.resolve([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" }])),
  getSlots: vi.fn(() =>
    Promise.resolve([
      { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE", lockOrigin: null, sharedTrainingBlockId: null },
    ]),
  ),
  getConstraints: vi.fn(() => Promise.resolve([])),
  // P2-44 PR-5 : par défaut aucun écart (le panneau ne rend rien) — les cas dédiés surchargent.
  getSocleDeviation: vi.fn(() => Promise.resolve({ socleScheduleId: "socle", window: { startDate: "2026-09-07", endDate: "2026-09-13" }, moved: [], unplaced: [], changedSlotIds: [], teams: [], ranks: [] })),
  // P4-266 — l'empreinte de structure servie par plan. Par défaut `null` : aucune cause de
  // péremption dérivée, « Régénérer » non grisé. Les cas dédiés surchargent.
  getStructureHash: vi.fn(() => Promise.resolve({ currentStructureHash: null, unsavedSettings: false })),
  // Lot 5, PR 5 : ce qui attend la validation du planning de saison. Par défaut rien ; les cas dédiés surchargent.
  getPendingChanges: vi.fn(() => Promise.resolve({ pending: false, hasWorkVersion: false, changes: [], review: null, canApply: false, canRework: false })),
  // P2-52 : par défaut aucun match ne perd sa salle → l'annonce de validation ne s'affiche pas,
  // « Valider » part comme aujourd'hui (les cas dédiés surchargent).
  getValidateImpact: vi.fn(() => Promise.resolve({ orphanedFixtures: 0, declaredOrphanedFixtures: 0, changes: [], changesToken: "jeton", coachChanges: [] })),
  // Restes A5 : l'annonce de « Ne pas retravailler le planning » (un coach changé, aucune incohérence) et le geste.
  getPendingImpact: vi.fn(() => Promise.resolve({ orphanedFixtures: 0, declaredOrphanedFixtures: 0, changes: [{ family: "Constraint", count: 1, cold: true }], changesToken: "jeton", coachChanges: [], incoherences: [], missingSessions: [], checkInconclusive: false, checkPerformed: true })),
  applyPendingChanges: vi.fn(() => Promise.resolve({ id: SID })),
  getDiagnostics: vi.fn(() =>
    Promise.resolve([
      { id: "diag-1", scheduleId: SID, type: "conflict", severity: "ERROR", teamId: null, venueId: "venue-1", coachId: null, dayOfWeek: null, startTime: null, ruleKey: null, message: "Conflit de gymnase.", suggestions: [], causes: [], openCandidates: null },
      // The solver's own "unused_slot" warning for the ts-2 empty window.
      { id: "diag-unused-slot-venue-1-2-19:00", scheduleId: SID, type: "unused_slot", severity: "WARNING", teamId: null, venueId: "venue-1", coachId: null, dayOfWeek: null, startTime: null, ruleKey: null, message: "Créneau disponible non utilisé : Gymnase Alpha (mardi de 19:00 à 20:30).", suggestions: [], causes: [], openCandidates: null },
    ]),
  ),
  // ts-1 matches slot-1 (filled) ; ts-2 is a defined-but-unfilled window → "vide".
  getTrainingSlots: vi.fn(() =>
    Promise.resolve([
      { id: "ts-1", venueId: "venue-1", dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, capacity: 1 },
      { id: "ts-2", venueId: "venue-1", dayOfWeek: 2, startTime: "19:00:00", durationMinutes: 90, capacity: 1 },
    ]),
  ),
  // P4-269 — par défaut aucun conflit « personne à deux endroits » (le bandeau ne rend rien) ;
  // le cas dédié le surcharge.
  getPlacedConflicts: vi.fn(() => Promise.resolve({ clubId: "club-1", seasonId: "s1", seasonPlanChosen: true, conflicts: [] })),
  getCategories: vi.fn(() => Promise.resolve([{ id: "cat-1", name: "U11" }])),
  lockSlot: vi.fn(),
  moveSlot: vi.fn(),
  placeSlot: vi.fn(),
  // F4 — « vider un créneau » : par défaut un essai (dryRun) renvoie les conséquences, un retrait
  // réel renvoie la séance partie. Les cas dédiés surchargent (dryRun vs réel distingué sur l'arg).
  removeSlot: vi.fn((_id: string, opts?: { dryRun?: boolean }) =>
    Promise.resolve({ removed: { slotId: "slot-1", teamId: "team-1", dayOfWeek: 1, startTime: "18:00", venueId: "venue-1", durationMinutes: 90 }, lockLevel: "NONE", unmetPresence: [], ...(true === opts?.dryRun ? { dryRun: true } : {}) }),
  ),
  removeSlotGroup: vi.fn((body: { dryRun?: boolean }) =>
    Promise.resolve({ removedSlotIds: ["slot-1"], removed: [], unmetPresence: [], ...(true === body?.dryRun ? { dryRun: true } : {}) }),
  ),
  generateSchedule: vi.fn(),
  regenerate: vi.fn(() => Promise.resolve({ id: "regen-new", status: "PENDING", sourceScheduleId: "v2" })),
  // V1 — « Régénérer » un overlay crée une nouvelle version puis la génère (useRegenerateOverlay).
  createOverlayVersion: vi.fn(() => Promise.resolve({ id: "ov-new" })),
  // Lot conception 5, PR 3 — « Charger » : une seule route pour tout plan.
  loadVersion: vi.fn(() => Promise.resolve({ id: SID, status: "COMPLETED" })),
  validateSchedule: vi.fn(),
  STATUS_LABELS: { DRAFT: "Brouillon", PENDING: "En attente", GENERATING: "Génération…", COMPLETED: "Terminé", FAILED: "Échec" },
  // P4-119 c bis : EvictConfirmDialog lit cette constante de `./api` pour AFFICHER la borne
  // d'attente. Le mock doit exposer la même surface — sa valeur exacte n'est vérifiée nulle part
  // ici (la parité message⇄constante est gardée par EvictConfirmDialog.test.tsx, non moqué).
  MOVE_VERDICT_TIMEOUT_SECONDS: 45,
  // P4-255 PR 2 (filet) — le rail move-group : par défaut ACCEPTE (le filet de groupe l'exerce en succès).
  moveGroup: vi.fn(() => Promise.resolve({ valid: true, compromises: [] })),
  };
});
vi.mock("@/shared/structure/api", () => ({
  listTeams: vi.fn(() => Promise.resolve([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 }])),
  listVenues: vi.fn(() => Promise.resolve([{ id: "venue-1", name: "Gymnase Alpha", color: "#00aa00", canSplit: false, externalLabels: [] }])),
  listCoaches: vi.fn(() => Promise.resolve([{ id: "coach-1", firstName: "Jean", lastName: "Dupont", email: null, isEmployee: false, isActive: true, maxDaysOverride: null, isVehicled: false }])),
  listTeamCoaches: vi.fn(() => Promise.resolve([{ id: "tc-1", teamId: "team-1", coachId: "coach-1", role: "MAIN", wishRecipient: false }])),
  listCoachPlayers: vi.fn(() => Promise.resolve([])),
}));

const navigate = vi.fn();
vi.mock("react-router", async (orig) => ({ ...(await orig<typeof import("react-router")>()), useNavigate: () => navigate }));

// Le flux Mercure ouvre un `EventSource` (absent de jsdom) dès qu'une génération est
// en vol : on le neutralise pour éprouver GenerationWaiting sans toucher au réseau.
vi.mock("@/features/planning/lib/scheduleStream", () => ({
  useScheduleStream: () => false,
  isScheduleStreamConnected: () => false,
  // P4-168 — le témoin (ScheduleStreamWitness), rendu par PlanningPage, lit ce diagnostic.
  useScheduleStreamDiagnostics: () => ({ connected: false, eventsReceived: 0 }),
}));

const { meState, renameSpy, plansState, conflictsState, reservationsState, teamOverridesState, capacityState, capacityGateEnabled } = vi.hoisted(() => ({
  // Lot 2 PR 4 : les droits de l'offre servis par `/api/me` (`club.entitlements`) ; absents = non résolus.
  meState: { chosenScheduleId: null as string | null, canManage: true, entitlements: undefined as Record<string, unknown> | undefined },
  renameSpy: vi.fn(),
  // Typé sur le VRAI contrat : un type inline recopié laisserait passer un champ ajouté à
  // `SchedulePlan` sans que ces fixtures soient recalées (revue #339 round 3).
  plansState: { plans: [] as SchedulePlan[] },
  // P2-43 volet (v) — l'état de fermeture SERVI (`/calendar-entries/{id}/conflicts`) : c'est
  // désormais LUI qui porte `disabledVenueIds` (plus la re-dérivation des overrides) ET les
  // couples fermés que la grille MARQUE. `data: undefined` = query non résolue (fail-open).
  conflictsState: { data: undefined as EntryConflictsResponse | undefined, isError: false },
  // Réservations servies sur un planning FAILED (pseudo-créneaux lecture seule).
  reservationsState: { rows: [] as { id: string; schedulePlanId: string | null; teamId: string; venueId: string; dayOfWeek: number; startTime: string; durationMinutes: number }[] },
  // P2-30 : les overrides d'équipe de la période (seuil/désactivation de dérive).
  teamOverridesState: { rows: [] as { id: string; schedulePlanId: string; teamId: string; isActive: boolean; sessionsPerWeek: number | null }[] },
  // P2-44 PR-4 : le récap de capacité (compteur de carence). `data` porte `capacity` ou rien.
  capacityState: { data: undefined as { capacity?: { demand: number; offer: number } | null } | undefined },
  // Enregistre les valeurs d'`enabled` reçues par le gate de capacité (preuve d'armement).
  capacityGateEnabled: [] as boolean[],
}));
// PR2 — la saison de travail est-elle archivée (lecture seule) ? Mutable pour prouver le garde
// « jamais en saison archivée » du geste « Modifier les dates » (remise à false en beforeEach).
const { seasonState } = vi.hoisted(() => ({ seasonState: { isReadonly: false } }));

// P4-255 PR 2 (filet surlignage) — les blocs de mutualisation SERVIS : le déplacement de GROUPE
// (rail move-group) en dérive. `[]` par défaut → aucune séance de bloc, comportement inchangé ;
// le seul cas « groupe » du filet les renseigne (et les reremet à `[]` dans son beforeEach).
const { sharedBlocksState } = vi.hoisted(() => ({
  sharedBlocksState: { blocks: [] as { id: string; version: number; createdAt: string; updatedAt: string; schedulePlanId: string | null; teamIds: string[]; commonSessions: number }[] },
}));

// P2-15 : les réglages de gymnases de la période — un gymnase DÉSACTIVÉ garde ses
// créneaux en base, l'écran doit malgré tout cesser de l'afficher.
vi.mock("@/features/wizard/queries", async (orig) => ({
  ...(await orig<typeof import("@/features/wizard/queries")>()),
  useReservations: () => ({ data: reservationsState.rows }),
  // P2-30 : overrides d'équipe de la période (seuil de dérive). `data` défini → readState ready.
  useTeamPeriodOverrides: () => ({ data: teamOverridesState.rows, isError: false }),
  // Le wrap de créneau résout CLUB+tag via ces hooks (mêmes que le wizard) : mockés vides
  // ici, la résolution tag→équipes est gardée par applicableConstraints/SlotDetail.
  useWizardTeamTags: () => ({ data: [] }),
  useWizardTeamTagAssignments: () => ({ data: [] }),
  // P2-44 PR-4 : le gate de capacité. `enabled` reflète l'armement (surface FERMETURE) — on le
  // capture pour prouver que HOLIDAY ne l'arme JAMAIS ; `data` porte la capacité servie.
  useConstraintValidation: (enabled: boolean) => {
    capacityGateEnabled.push(enabled);
    return { data: enabled ? capacityState.data : undefined };
  },
  // P4-255 PR 2 (filet) — les blocs de mutualisation servis : le déplacement de GROUPE en dérive.
  useSharedTrainingBlocks: () => ({ data: sharedBlocksState.blocks }),
}));

// Partiel : seul `useSchedulePlans` est simulé (l'en-tête y lit le nom du plan
// affiché) — le reste du module cockpit reste réel.
vi.mock("@/features/cockpit/queries", async (orig) => ({
  ...(await orig<typeof import("@/features/cockpit/queries")>()),
  useSchedulePlans: () => ({ data: plansState.plans }),
  // P2-43 volet (v) — l'écran lit l'état de fermeture SERVI. Une entrée nulle (socle, ou plan de
  // période pas encore résolu) = pas de données, comme la vraie query désactivée.
  useEntryConflicts: (entryId: string | null) => ({ data: null === entryId ? undefined : conflictsState.data, isError: conflictsState.isError, isFetching: false, refetch: vi.fn() }),
}));

/** Un `EntryConflictsResponse` complet, aux défauts ouverts — les cas ne renseignent que ce qui compte. */
function makeConflicts(partial: Partial<EntryConflictsResponse> = {}): EntryConflictsResponse {
  return {
    entryId: "e",
    venueIds: [],
    conflicts: [],
    closures: [],
    fullyClosedVenueIds: [],
    effectiveClosedWeekdays: {},
    disabledVenueIds: [],
    seasonPlanChosen: true,
    ...partial,
  };
}

vi.mock("@/shared/session/queries", () => ({
  useMe: () => ({
    data: {
      id: "u1", membershipStatus: "active", role: "admin", club: { id: "c", name: "C", entitlements: meState.entitlements },
      seasonPlan: { id: "plan-1", name: "Planning A", chosenScheduleId: meState.chosenScheduleId, hasFinishedVersion: true },
      seasons: [{ id: "sn1", name: "2025-2026", startDate: "2025-09-01", endDate: "2026-06-30", isCurrent: true, isReadonly: false }], currentSeasonId: "sn1",
    },
  }),
  useWorkingSeason: () => ({ id: "sn1", name: "2025-2026", startDate: "2025-09-01", endDate: "2026-06-30", isCurrent: true, isReadonly: seasonState.isReadonly }),
  // Chantier Membre (PR 2) : la question « peut-il modifier ? » pilotée par cas (gestionnaire par défaut).
  useCanManage: () => meState.canManage,
}));
vi.mock("@/features/auth/queries", () => ({
  useRenamePlanning: () => ({ mutate: renameSpy, isPending: false }),
}));

// P2-8 : la toolbar lit les gestes (Valider…) du bloc `capabilities` serveur, plus d'un
// calcul client — une version de travail terminée « ordinaire » est validable.
const workVersion: Schedule[] = [{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", capabilities: { canDelete: false, canValidate: true, canLoad: false, versionsDeletedOnValidate: 0 } }];

beforeEach(() => {
  meState.chosenScheduleId = null;
  meState.canManage = true;
  meState.entitlements = undefined;
  renameSpy.mockClear();
  plansState.plans = [];
  conflictsState.data = undefined;
  conflictsState.isError = false;
  reservationsState.rows = [];
  teamOverridesState.rows = [];
  capacityState.data = undefined;
  capacityGateEnabled.length = 0;
  // Ré-armement explicite : ces trois-là sont réécrits par des cas (couche de période,
  // gymnase désactivé) et `mockResolvedValue` SURVIT au test suivant — une fuite qui
  // rendrait un échec ultérieur incompréhensible.
  vi.mocked(getSlots).mockResolvedValue([
    { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE", lockOrigin: null, sharedTrainingBlockId: null },
  ]);
  vi.mocked(listVenues).mockResolvedValue([{ id: "venue-1", name: "Gymnase Alpha", color: "#00aa00", canSplit: false, externalLabels: [] }]);
  vi.mocked(getTrainingSlots).mockResolvedValue([
    { id: "ts-1", venueId: "venue-1", dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, capacity: 1 },
    { id: "ts-2", venueId: "venue-1", dayOfWeek: 2, startTime: "19:00:00", durationMinutes: 90, capacity: 1 },
  ]);
  // Default: an editable work version. Re-armed per test so a case that swaps in
  // an in-force version (read-only → panels hidden) cannot leak into the next.
  vi.mocked(listSchedules).mockResolvedValue(workVersion);
  // Ré-armement explicite : le cas « masque les diagnostics (aucune ERREUR) » réécrit
  // getDiagnostics en WARNING-only ; `mockResolvedValue` SURVIT au test suivant (même
  // piège que ci-dessus). Sans ce reset, « groups diagnostics » et le cas ERREUR
  // perdraient leur « Conflit de gymnase » (ERROR) et rougiraient sans rapport.
  vi.mocked(getDiagnostics).mockResolvedValue([
    { id: "diag-1", scheduleId: SID, type: "conflict", severity: "ERROR", teamId: null, venueId: "venue-1", coachId: null, dayOfWeek: null, startTime: null, ruleKey: null, message: "Conflit de gymnase.", suggestions: [], causes: [], openCandidates: null },
    { id: "diag-unused-slot-venue-1-2-19:00", scheduleId: SID, type: "unused_slot", severity: "WARNING", teamId: null, venueId: "venue-1", coachId: null, dayOfWeek: null, startTime: null, ruleKey: null, message: "Créneau disponible non utilisé : Gymnase Alpha (mardi de 19:00 à 20:30).", suggestions: [], causes: [], openCandidates: null },
  ]);
  // P2-44 PR-5 : ré-armement (mockResolvedValue survit) — défaut « aucun écart », les cas surchargent.
  vi.mocked(getSocleDeviation).mockResolvedValue({ socleScheduleId: "socle", window: { startDate: "2026-09-07", endDate: "2026-09-13" }, moved: [], unplaced: [], changedSlotIds: [], teams: [], ranks: [] });
  // P4-269 : ré-armement — défaut « aucun conflit de personne », le cas dédié surcharge.
  vi.mocked(getPlacedConflicts).mockResolvedValue({ clubId: "club-1", seasonId: "s1", seasonPlanChosen: true, absences: [], conflicts: [] });
  // Lot 5, PR 5 : ré-armement — défaut « rien n'attend la validation », les cas dédiés surchargent.
  vi.mocked(getPendingChanges).mockResolvedValue({ pending: false, hasWorkVersion: false, changes: [], review: null, canApply: false, canRework: false });
  navigate.mockClear();
  seasonState.isReadonly = false;
  usePlanningStore.setState({ viewMode: "gymnase", selectedScheduleId: null, selectedSlotId: null, resourceFilter: [] });
});

describe("PlanningPage (integration)", () => {
  // The "validate to unlock the cockpit" banner moved to the cockpit itself
  // (state 2) — PlanningPage no longer carries it (see CockpitPage.test).

  it("renders the base planning grid: team + coach on the slot, on an editable work version", async () => {
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    // D5 (lot 2) — la tuile (90 min, gridRowSpan ≥ 2) coupe le coach en deux lignes :
    // prénom puis nom plus petit dessous. « Jean Dupont » ne vit donc plus en un seul nœud.
    expect(await screen.findByText("Jean")).toBeInTheDocument();
    expect(screen.getByText("Dupont")).toBeInTheDocument();
    // Standalone /planning (consultation) hides the toolbar's version SELECTOR — see
    // PlanningToolbar.test (le badge de statut, lui, s'affiche désormais en standalone).
    // ⚠ L'assertion sur le score a été retirée ici : P4-39 l'ayant supprimé partout, elle
    // ne distinguait plus rien (elle serait restée verte même si le standalone se mettait
    // à tout afficher). Le score est gardé là où il vivait, dans PlanningToolbar.test.
    expect(screen.queryByRole("combobox", { name: /version du planning/i })).not.toBeInTheDocument();
    // La pastille qualifie LE planning de la saison — elle s'affiche donc aussi sur une
    // version de travail. Nouveau contrat (2026-08-20) : sur /planning autonome, les gestes
    // de TRAVAIL (Valider/Régénérer/Supprimer/sélecteur) vivent au wizard ; cette version
    // n'est pas en vigueur, donc pas de Rouvrir non plus — d'où l'absence de Valider ici.
    // Nom unique (décision fondateur a) : la pastille dit « saison », plus « principal » — le seul
    // mot recopié ici, car la décision PORTE sur ce mot (le garde de nommage interdit « principal »).
    expect(screen.getByText(PLANNING_TEXTS.seasonPlanBadge)).toHaveTextContent(/^saison$/);
    expect(screen.queryByRole("button", { name: /valider/i })).not.toBeInTheDocument();
  });

  // Revue sécu — l'id remonté est ÉPHÉMÈRE : il alimente le « Signaler » de l'en-tête du wizard
  // (étape Génération) tant que le planning embarqué est à l'écran. Au démontage (sortie de l'étape,
  // bascule de période, autre club sans rechargement), il DOIT être effacé, sinon le signalement
  // joindrait un id périmé.
  it("embarqué (wizard) : remonte l'id affiché, puis l'EFFACE au démontage", async () => {
    const onDisplayedScheduleChange = vi.fn();
    const { unmount } = renderWithProviders(<PlanningPage embedded onDisplayedScheduleChange={onDisplayedScheduleChange} />);

    // Écran monté : l'id de la version affichée (SID, la version en portée) est remonté au store.
    expect(await screen.findByText("U11")).toBeInTheDocument();
    await waitFor(() => expect(onDisplayedScheduleChange).toHaveBeenCalledWith(SID));

    // Démontage : le nettoyage de l'effet remet l'id à null (porte « Signaler » purgée).
    onDisplayedScheduleChange.mockClear();
    unmount();
    expect(onDisplayedScheduleChange).toHaveBeenLastCalledWith(null);
  });

  it("P4-269 — affiche le bandeau « personne à deux endroits » sur la version EN VIGUEUR", async () => {
    // Version pointée (en vigueur) → le radar du planning en vigueur est montré sur /planning.
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true }]);
    vi.mocked(getPlacedConflicts).mockResolvedValue({
      clubId: "club-1",
      seasonId: "s1",
      seasonPlanChosen: true,
      absences: [],
      conflicts: [{
        personId: "anna",
        personName: "Anna Dupont",
        dayOfWeek: 2,
        first: { teamId: "tA", teamName: "U13F", venueId: "vB", venueName: "Gymnase B", startTime: "18h00" },
        second: { teamId: "tB", teamName: "U11M1", venueId: "vA", venueName: "Gymnase A", startTime: "18h00" },
      }],
    });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("Anna Dupont est à deux endroits le mardi à 18h00 (U13F · Gymnase B / U11M1 · Gymnase A)")).toBeInTheDocument();
  });

  it("chantier H — affiche un RELAIS en avertissement, sans le compter comme un conflit", async () => {
    // Le radar sert un `relays` (retard toléré ouvert par un adjoint) : il s'AFFICHE en avertissement
    // (« Sébastien arrivera ~30 min en retard aux U21 : Jules (adjoint) ouvre la séance. »), MAIS il
    // n'est PAS un conflit « personne à deux endroits » — zéro conflit ici, donc aucun bandeau de conflit.
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true }]);
    vi.mocked(getPlacedConflicts).mockResolvedValue({
      clubId: "club-1",
      seasonId: "s1",
      seasonPlanChosen: true,
      absences: [],
      conflicts: [],
      relays: [{
        personId: "sebastien",
        personName: "Sébastien",
        lateMinutes: 30,
        adjointName: "Jules",
        dayOfWeek: 2,
        first: { teamId: "tM", teamName: "SENIORS", venueId: "vMB", venueName: "Mont Blanc", startTime: "19h00" },
        second: { teamId: "tU", teamName: "U21", venueId: "vLB", venueName: "Louison Bobet", startTime: "20h00" },
      }],
    });
    renderWithProviders(<PlanningPage />);

    // Le relais est AFFICHÉ (nomme la personne, le retard, l'équipe rejointe et l'adjoint qui ouvre).
    expect(await screen.findByText(/Sébastien arrivera.*30.*en retard aux U21.*Jules.*adjoint.*ouvre la séance/i)).toBeInTheDocument();
    // …mais il n'est JAMAIS compté comme un conflit « à deux endroits ».
    expect(screen.queryByText(/à deux endroits/i)).toBeNull();
  });

  it("lit les créneaux du SOCLE quand la version affichée est celle de la saison", async () => {
    // Revue #8 round 4 — l'écran calculait ses cases vides sur la grille de SAISON quelle
    // que soit la version affichée, alors que l'export PDF remis aux coachs lit celle de
    // la version affichée. Deux vues du même planning qui ne coïncidaient pas, alors que
    // le code affirme qu'elles montrent la même chose.
    vi.mocked(getTrainingSlots).mockClear();
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    expect(vi.mocked(getTrainingSlots)).toHaveBeenCalledWith("plan-1");
  });

  it("lit la grille DE LA PÉRIODE quand la version affichée est un planning de période", async () => {
    vi.mocked(getTrainingSlots).mockClear();
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Toussaint V1", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "toussaint-plan" },
    ]);
    // Le cockpit navigue vers un planning de période avec la version en sélection —
    // l'atterrissage par défaut, lui, vise le socle.
    usePlanningStore.setState({ selectedScheduleId: SID });
    renderWithProviders(<PlanningPage />);

    // La couche du socle peut être demandée le temps que la liste des versions arrive ;
    // ce qui compte est celle sur laquelle l'écran se STABILISE.
    await vi.waitFor(() => expect(vi.mocked(getTrainingSlots).mock.lastCall).toEqual(["toussaint-plan"]));
  });

  // P2-20 (retour fondateur 2026-07-31) — LE défaut : le stylo « Renommer » passait
  // `me.seasonPlan.id` EN DUR (PlanningPage.tsx), donc renommer un planning de période
  // renommait le planning de la SAISON. Le fondateur a renommé sa reprise du 17 août et
  // a retrouvé son planning de saison rebaptisé. ADR-0002 inv. 12 : le nom vit sur LE
  // plan — celui de la version affichée.
  it("renomme le plan de la PÉRIODE affichée, jamais celui de la saison", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Version de période", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Reprise d'été S1", startDate: "2026-08-17", calendarEntryId: "e-ete", chosenScheduleId: null }];
    usePlanningStore.setState({ selectedScheduleId: SID });
    renderWithProviders(<PlanningPage />);

    // Le titre montre le nom du PLAN de période — il affichait « Planning A » (la saison).
    expect(await screen.findByRole("heading", { name: "Reprise d'été S1" })).toBeInTheDocument();

    await userEvent.click(screen.getByRole("button", { name: /renommer le planning/i }));
    const field = screen.getByRole("textbox", { name: /nom du planning/i });
    // Le champ se pré-remplissait du nom de la SAISON : on prouve qu'il porte celui du plan affiché.
    expect(field).toHaveValue("Reprise d'été S1");
    await userEvent.clear(field);
    await userEvent.type(field, "Reprise d'été S2{Enter}");

    expect(renameSpy).toHaveBeenCalledWith({ planId: "ete-plan", name: "Reprise d'été S2" });
  });

  // Promesse : « Charger » une version de PÉRIODE passe par la même route et le même dialogue qu'en saison —
  // le bouton offert par le serveur (capabilities.canLoad) ouvre la confirmation qui dit l'effet, puis
  // charge (loadVersion) sans générer. Jumeau saison, avec l'avertissement : le cas qui suit.
  it("charge une version de période : la confirmation dit l'effet, puis la version se charge", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      {
        id: SID, name: "Version de période", status: "COMPLETED", score: null,
        createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z",
        planType: "HOLIDAY", schedulePlanId: "ete-plan", isChosen: false,
        capabilities: { canDelete: true, canValidate: false, canLoad: true, versionsDeletedOnValidate: 0 },
      },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Reprise d'été S1", startDate: "2026-08-17", calendarEntryId: "e-ete", chosenScheduleId: null }];
    usePlanningStore.setState({ selectedScheduleId: SID });
    renderWithProviders(<PlanningPage />);

    await userEvent.click(await screen.findByRole("button", { name: /charger cette version/i }));

    // Lot 5, PR 3 : une seule définition de « Charger », un seul dialogue — il dit l'effet, période comme saison.
    expect(await screen.findByText(PLANNING_TEXTS.loadVersionDescription)).toBeInTheDocument();

    await userEvent.click(screen.getByRole("button", { name: PLANNING_TEXTS.load }));
    expect(vi.mocked(loadVersion)).toHaveBeenCalledWith(SID);
  });

  // Lot conception 5, PR 3 (ligne 16 du plan, décision 3 du fondateur) — charger une version alors que des
  // réglages ont changé depuis la génération de la version chargée : le dialogue prévient qu'ils seront
  // perdus, puis charge. Sans réglage en attente, il ne prévient pas.
  // Lot 12, PR 1 (ligne 6 du plan) : « en attente » = `unsavedSettings` servi par le serveur (un réglage du planning
  // diffère de la copie de la version chargée), jamais l'écart d'empreinte : une structure changée seule (coach, équipe
  // créée) change l'empreinte sans rien faire perdre. Les cas serveur : `charger-une-version-ramene-son-etat.feature`.
  it.each([
    { currentStructureHash: "H2-modifiée", unsavedSettings: true, warns: true },
    { currentStructureHash: "H2-modifiée", unsavedSettings: false, warns: false },
    { currentStructureHash: "H2", unsavedSettings: false, warns: false },
  ])("charger une version : prévient que les réglages non générés seront perdus ($warns, structure changée : $currentStructureHash), puis charge", async ({ currentStructureHash, unsavedSettings, warns }) => {
    vi.mocked(loadVersion).mockClear();
    vi.mocked(listSchedules).mockResolvedValue([
      { id: "v1", name: "Planning A", status: "COMPLETED", score: 10, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", snapshotHash: "H1", isLiveContext: false, capabilities: { canDelete: true, canValidate: false, canLoad: true, loadBlockedReason: null, versionsDeletedOnValidate: 0 } },
      { id: "v2", name: "Planning A", status: "COMPLETED", score: 11, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", snapshotHash: "H2", isLiveContext: true, capabilities: { canDelete: true, canValidate: true, canLoad: false, loadBlockedReason: null, versionsDeletedOnValidate: 0 } },
    ] as Schedule[]);
    vi.mocked(getStructureHash).mockResolvedValue({ currentStructureHash, unsavedSettings });
    usePlanningStore.setState({ selectedScheduleId: "v1" });
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage />);

    await user.click(await screen.findByRole("button", { name: PLANNING_TEXTS.loadVersion }));

    const dialog = await screen.findByRole("dialog", { name: PLANNING_TEXTS.loadVersionTitle });
    expect(within(dialog).getByText(PLANNING_TEXTS.loadVersionDescription, { exact: false })).toBeInTheDocument();
    if (warns) {
      expect(within(dialog).getByText(PLANNING_TEXTS.loadVersionUnsavedLost, { exact: false })).toBeInTheDocument();
    } else {
      expect(within(dialog).queryByText(PLANNING_TEXTS.loadVersionUnsavedLost, { exact: false })).not.toBeInTheDocument();
    }
    await user.click(within(dialog).getByRole("button", { name: PLANNING_TEXTS.load }));
    expect(vi.mocked(loadVersion)).toHaveBeenCalledWith("v1");
  });

  it("renomme bien le plan de SAISON quand c'est lui qui est affiché", async () => {
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByRole("heading", { name: "Planning A" })).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: /renommer le planning/i }));
    await userEvent.clear(screen.getByRole("textbox", { name: /nom du planning/i }));
    await userEvent.type(screen.getByRole("textbox", { name: /nom du planning/i }), "Saison 26-27{Enter}");

    expect(renameSpy).toHaveBeenCalledWith({ planId: "plan-1", name: "Saison 26-27" });
  });

  /**
   * Chantier Membre (PR 2) : le Planning se LIT par un Membre (grille, nom du planning) sans bannière
   * de consultation (plan §3.2 : pas sur Planning) et sans geste — le planning ne se renomme pas.
   * Témoin gestionnaire : le cas précédent renomme sur le même décor.
   */
  it("Membre : lit la grille et le nom du planning, sans le renommer ni bannière", async () => {
    meState.canManage = false;
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    expect(screen.getByRole("heading", { name: "Planning A" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /renommer le planning/i })).not.toBeInTheDocument();
    expect(screen.queryByText(SESSION_TEXTS.readOnlyNotice)).not.toBeInTheDocument();
  });

  // Retour fondateur : « quand l'écran charge pour le planning overlay il y a une
  // application qui mouline » — la grille restait affichée telle quelle, rien ne disait
  // que ça travaillait. On bascule d'une version à l'autre : les créneaux de la 2e sont
  // EN VOL (promesse non résolue), la grille reste visible mais VOILÉE (indicateur +
  // aria-busy), puis nette une fois les créneaux arrivés.
  it("voile la zone de grille pendant le (re)chargement des créneaux d'une version, puis le retire", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
      { id: "sched-2", name: "Toussaint V1", status: "COMPLETED", score: 8000, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "toussaint-plan" },
    ]);
    let releaseSecond: (rows: unknown[]) => void = () => {};
    const secondSlots = new Promise<unknown[]>((resolve) => {
      releaseSecond = resolve;
    });
    vi.mocked(getSlots).mockImplementation((id: string) =>
      "sched-2" === id
        ? (secondSlots as Promise<Awaited<ReturnType<typeof getSlots>>>)
        : Promise.resolve([{ id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE", lockOrigin: null, sharedTrainingBlockId: null }]),
    );

    renderWithProviders(<PlanningPage />);
    // La version initiale est affichée : la grille montre l'équipe.
    expect(await screen.findByText("U11")).toBeInTheDocument();
    // Rien ne mouline au repos.
    expect(screen.queryByText(/chargement des créneaux/i)).not.toBeInTheDocument();

    // Bascule vers la 2e version : ses créneaux sont en vol.
    act(() => usePlanningStore.setState({ selectedScheduleId: "sched-2" }));

    // La grille reste affichée (ancien contenu) MAIS voilée : indicateur + aria-busy.
    expect(await screen.findByText(/chargement des créneaux/i)).toBeInTheDocument();
    expect(screen.getByText("U11")).toBeInTheDocument();
    expect(document.querySelector('[aria-busy="true"]')).not.toBeNull();

    // Les créneaux arrivent : le voile disparaît, la grille redevient nette.
    await act(async () => {
      releaseSecond([{ id: "slot-2", scheduleId: "sched-2", teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 3, startTime: "17:00:00", durationMinutes: 90, lockLevel: "NONE", lockOrigin: null, sharedTrainingBlockId: null }]);
      await secondSlots;
    });
    await waitFor(() => expect(screen.queryByText(/chargement des créneaux/i)).not.toBeInTheDocument());
    expect(document.querySelector('[aria-busy="true"]')).toBeNull();
  });

  // L'écran d'attente de génération a son propre rendu : le voile de chargement des
  // créneaux (qui, lui, s'attache à la GRILLE) ne doit pas s'y superposer.
  it("n'ajoute PAS le voile de chargement par-dessus l'écran d'attente de génération", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Planning A", status: "PENDING", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
    ]);
    // Les créneaux d'un planning en génération sont en vol : sans garde, le voile s'y collerait.
    vi.mocked(getSlots).mockImplementation(() => new Promise(() => {}));

    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(/génération du planning/i)).toBeInTheDocument();
    expect(screen.queryByText(/chargement des créneaux/i)).not.toBeInTheDocument();
  });

  // Retour coordinateur : au PREMIER chargement d'une version (aucune donnée précédente),
  // l'écran affichait « Planning vide » PENDANT le fetch — un message FAUX. Tant que les
  // créneaux sont en vol sans données, on montre l'état de chargement, jamais « vide ».
  it("premier chargement (créneaux en vol, aucune donnée) : état de chargement, PAS « Planning vide »", async () => {
    vi.mocked(getSlots).mockImplementation(() => new Promise(() => {}));

    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(/chargement des créneaux/i)).toBeInTheDocument();
    expect(screen.queryByText(/planning vide/i)).not.toBeInTheDocument();
  });

  // Une fois la réponse arrivée et RÉELLEMENT vide, « Planning vide » revient (le vrai vide).
  it("réponse arrivée réellement vide → « Planning vide »", async () => {
    vi.mocked(getSlots).mockResolvedValue([]);

    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(/planning vide/i)).toBeInTheDocument();
    expect(screen.queryByText(/chargement des créneaux/i)).not.toBeInTheDocument();
  });

  // Revue #339 : un club qui n'a JAMAIS généré n'a aucune version, donc aucun plan
  // « affiché » — l'en-tête perdait le nom du planning de saison ET son stylo, si bien que
  // le gestionnaire ne pouvait plus le nommer avant d'avoir généré. Le contexte par défaut
  // EST la saison. PREUVE DE CHUTE : sans le repli, le titre vaut « Planning ».
  it("garde le nom et le stylo du plan de saison quand le club n'a aucune version", async () => {
    vi.mocked(listSchedules).mockResolvedValue([]);
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByRole("heading", { name: "Planning A" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /renommer le planning/i })).toBeInTheDocument();
  });

  // Un nom vidé n'est pas un renommage : on n'écrase pas une identité par du vide (la
  // colonne est NOT NULL). Le champ se referme, le titre reste — c'est le retour.
  it("n'écrit rien quand on valide un nom vidé", async () => {
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByRole("heading", { name: "Planning A" })).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: /renommer le planning/i }));
    await userEvent.clear(screen.getByRole("textbox", { name: /nom du planning/i }));
    await userEvent.type(screen.getByRole("textbox", { name: /nom du planning/i }), "{Enter}");

    expect(renameSpy).not.toHaveBeenCalled();
    expect(screen.getByRole("heading", { name: "Planning A" })).toBeInTheDocument();
  });

  // Le plan d'une période pas encore chargé (collection en vol) : on ne propose pas un
  // geste dont on n'a pas la cible — c'est cette absence de cible qui faisait retomber
  // l'écriture sur le plan de saison.
  it("masque le stylo tant que le plan de la période affichée n'est pas résolu", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Version de période", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    usePlanningStore.setState({ selectedScheduleId: SID });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /renommer le planning/i })).not.toBeInTheDocument();
  });

  // P2-15 (retour fondateur) : « à la génération je vois TOUS les gymnases alors que je ne
  // travaille qu'avec un seul, ça fait du bruit pour rien ». Un gymnase désactivé pour la
  // période garde ses créneaux en base — le backend les écarte du payload, il ne les
  // supprime pas — donc l'écran doit filtrer à la SOURCE.
  // P2-15 round 2 — on filtre ce qui est OFFERT, jamais ce qui EXISTE. Une séance déjà
  // placée dans un gymnase depuis désactivé reste à l'écran ET dans l'export (rendu côté
  // serveur, il ne connaît pas ce filtre) : la cacher faisait diverger le PDF remis aux
  // coachs de ce que le gestionnaire voyait, et rendait une grille blanche sans un mot
  // quand toute la version y était placée. On l'annonce, on n'escamote pas.
  it("garde les séances déjà placées dans un gymnase désactivé, et le dit", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Période", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Été", startDate: "2026-08-17", calendarEntryId: "e", chosenScheduleId: null }];
    // La séance par défaut (slot-1) est placée dans venue-1, que l'on désactive ensuite.
    conflictsState.data = makeConflicts({ disabledVenueIds: ["venue-1"] });
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(/1 séance\(s\) de ce planning sont placées dans un gymnase désactivé/)).toBeInTheDocument();
    // La séance est TOUJOURS là : l'export la contient, l'écran ne doit pas la nier.
    expect(screen.getByText("Gymnase Alpha")).toBeInTheDocument();
  });

  // Génération en ÉCHEC : « par défaut il y a au moins les créneaux réservés qui
  // doivent s'afficher » (fondateur 2026-08-05). Les réservations sont des verrous
  // posés par le gestionnaire — elles existent indépendamment du résultat du solveur.
  it("affiche les créneaux réservés (lecture seule) quand la génération est en échec", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Planning A", status: "FAILED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
    ]);
    vi.mocked(getSlots).mockResolvedValue([]); // l'échec ne produit AUCUN créneau
    reservationsState.rows = [
      { id: "res-1", schedulePlanId: null, teamId: "team-1", venueId: "venue-1", dayOfWeek: 1, startTime: "18:00", durationMinutes: 90 },
    ];
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "equipe" });
    renderWithProviders(<PlanningPage />);

    // La réservation s'affiche dans la grille (équipe résolue), et le bandeau dit que
    // ce ne sont QUE les réservations — pas un planning généré, et l'export est vide.
    expect(await screen.findByText("U11")).toBeInTheDocument();
    expect(screen.getByText(/La génération a échoué/)).toBeInTheDocument();
    expect(screen.getByText(/Seuls vos créneaux réservés sont affichés/)).toBeInTheDocument();
    expect(screen.queryByText(PLANNING_TEXTS.emptyPlanningTitle)).not.toBeInTheDocument();
  });

  it("échec SANS réservation : état vide dédié, pas « Planning vide »", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Planning A", status: "FAILED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
    ]);
    vi.mocked(getSlots).mockResolvedValue([]);
    usePlanningStore.setState({ selectedScheduleId: SID });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(PLANNING_TEXTS.generationFailed)).toBeInTheDocument();
    expect(screen.queryByText(PLANNING_TEXTS.emptyPlanningTitle)).not.toBeInTheDocument();
  });

  it("une réservation d'un gymnase désactivé pour la période ne s'affiche pas sur un échec", async () => {
    // Miroir du payload : `reservationsInScope` écarte les réservations d'un gymnase
    // désactivé — l'écran ne doit pas montrer un créneau que le solveur n'a jamais vu.
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Période", status: "FAILED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Été", startDate: "2026-08-17", calendarEntryId: "e", chosenScheduleId: null }];
    vi.mocked(getSlots).mockResolvedValue([]);
    conflictsState.data = makeConflicts({ disabledVenueIds: ["venue-1"] });
    reservationsState.rows = [
      { id: "res-1", schedulePlanId: "ete-plan", teamId: "team-1", venueId: "venue-1", dayOfWeek: 1, startTime: "18:00", durationMinutes: 90 },
    ];
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "equipe" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(PLANNING_TEXTS.generationFailed)).toBeInTheDocument();
    expect(screen.queryByText("U11")).not.toBeInTheDocument();
  });

  it("n'affiche pas un gymnase désactivé pour la période", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Période", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Été", startDate: "2026-08-17", calendarEntryId: "e", chosenScheduleId: null }];
    // DEUX gymnases : sans un gymnase qui RESTE, la grille est vide et l'assertion
    // négative passerait pour la mauvaise raison (rien ne s'affiche).
    vi.mocked(listVenues).mockResolvedValue([
      { id: "venue-1", name: "Gymnase Alpha", color: "#00aa00", canSplit: false, externalLabels: [] },
      { id: "venue-2", name: "Gymnase Beta", color: "#0000aa", canSplit: false, externalLabels: [] },
    ]);
    vi.mocked(getTrainingSlots).mockResolvedValue([
      { id: "ts-1", venueId: "venue-1", dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, capacity: 1 },
      { id: "ts-3", venueId: "venue-2", dayOfWeek: 3, startTime: "17:00:00", durationMinutes: 90, capacity: 1 },
    ]);
    // La séance placée est déplacée sur le gymnase qui RESTE : ce test épingle le sort des
    // FENÊTRES LIBRES d'un gymnase désactivé (le bruit du retour terrain), pas celui des
    // séances déjà placées — c'est le test au-dessus qui les garde.
    vi.mocked(getSlots).mockResolvedValue([
      { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-2", coachId: null, dayOfWeek: 3, startTime: "17:00:00", durationMinutes: 90, lockLevel: "NONE", lockOrigin: null, sharedTrainingBlockId: null },
    ]);
    conflictsState.data = makeConflicts({ disabledVenueIds: ["venue-1"] });
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);

    // ⚠ On ATTEND d'abord que l'écran soit chargé (une assertion négative passe sinon dès
    // le premier tick, sur le spinner — ce test était un FAUX VERT, il restait vert avec le
    // filtre supprimé : constaté en revue #342). On s'ancre sur un contenu qui ne dépend
    // PAS du gymnase, puis on affirme l'absence.
    // Le gymnase ACTIF s'affiche — c'est lui qui prouve que l'écran a bien chargé (une
    // assertion négative seule passerait dès le premier tick, sur le spinner : ce test
    // était un FAUX VERT, vert même avec le filtre supprimé — constaté en revue #342).
    expect(await screen.findByText("Gymnase Beta")).toBeInTheDocument();
    expect(screen.queryByText("Gymnase Alpha")).not.toBeInTheDocument();
  });

  it("standalone /planning : sur la version EN VIGUEUR, offre « Rouvrir » et le badge, jamais « Valider »", async () => {
    // Nouveau contrat (2026-08-20) : /planning est l'écran de la version en vigueur —
    // il porte le badge de statut et « Rouvrir » (qui mène au wizard étape Génération).
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true }]);
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    // Being pointed at IS being validated: the only way forward is « Rouvrir ».
    expect(screen.queryByRole("button", { name: /valider/i })).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Retravailler" })).toBeInTheDocument();
    expect(screen.getByText("Terminé")).toBeInTheDocument();
  });

  /**
   * Lot 5, PR 5, ligne 33 du plan : l'écran dit quand des modifications attendent la validation du planning de saison
   * (servi par `GET /api/schedule_plans/{id}/pending-changes`), et ne dit rien quand rien n'attend. Jumeau Behat, cité :
   * `chaque-planning-vit-dans-sa-bulle.feature`, « L'écran sait quand des modifications attendent la validation ».
   */
  /**
   * Restes A5-1 — la structure décide, le planning suit : sur le planning de saison en vigueur, un changement en
   * attente n'offre que deux gestes, « Ne pas retravailler le planning » et « Retravailler » ; aucun bouton du
   * planning ne l'annule (ni « Revenir au planning en vigueur », ni « Régénérer »). Jumeaux serveur, cités :
   * `valider-des-modifications-sans-regenerer.feature:46-56` et `Security/StructureDecidesPlanningFollowsTest`.
   */
  it("Restes A5-1 — un changement en attente, sans version de travail : le bandeau n'offre que « Ne pas retravailler » et « Retravailler »", async () => {
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true, isLiveContext: true }]);
    vi.mocked(getPendingChanges).mockResolvedValue({ pending: true, hasWorkVersion: false, changes: [{ family: "Constraint", count: 1, cold: true }], review: "settings", canApply: true, canRework: true });
    renderWithProviders(<PlanningPage />);

    const banner = (await screen.findByText(PLANNING_TEXTS.pendingChangesBanner)).closest("[role='status']") as HTMLElement;
    expect(banner).not.toBeNull();
    // Exactement deux gestes, dans cet ordre : le bandeau ne porte aucun autre bouton.
    expect(within(banner).getAllByRole("button").map((button) => button.textContent)).toEqual([PLANNING_TEXTS.applyPendingChanges, PLANNING_TEXTS.rework]);
  });

  it("Restes A5-1 — une version de travail est chargée : le planning en vigueur ne montre que le second bandeau, sans geste sur le changement", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true },
      { id: "work-1", name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isLiveContext: true },
    ]);
    // Du froid attend ET une version de travail est ouverte : c'est elle qui portera le changement.
    vi.mocked(getPendingChanges).mockResolvedValue({ pending: true, hasWorkVersion: true, changes: [{ family: "Constraint", count: 1, cold: true }], review: null, canApply: false, canRework: false });
    usePlanningStore.setState({ selectedScheduleId: SID });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(PLANNING_TEXTS.inForceWithWorkVersionNotice)).toBeInTheDocument();
    expect(screen.queryByText(PLANNING_TEXTS.pendingChangesBanner)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: PLANNING_TEXTS.applyPendingChanges })).not.toBeInTheDocument();
  });

  /**
   * Restes A5-2 — après un refus de « Ne pas retravailler le planning » (409 `work_version_open` : un autre onglet a
   * ouvert une version de travail), l'écran se remet à jour : le message du serveur s'affiche, la fenêtre se ferme,
   * `pending-changes` et `schedules` sont relus, et le bandeau à deux boutons laisse la place au second bandeau.
   * Le refus lui-même est prouvé côté serveur : `valider-des-modifications-sans-regenerer.feature:56`.
   */
  it("Restes A5-2 — « Ne pas retravailler » refusé (version de travail ouverte ailleurs) : message du serveur, fenêtre fermée, écran relu", async () => {
    const inForce = { id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true } as const;
    vi.mocked(listSchedules).mockResolvedValue([{ ...inForce, isLiveContext: true }]);
    vi.mocked(getPendingChanges).mockResolvedValue({ pending: true, hasWorkVersion: false, changes: [{ family: "Constraint", count: 1, cold: true }], review: "settings", canApply: true, canRework: true });
    const refusal = new HTTPError(
      new Response(JSON.stringify({ code: "work_version_open", error: "Une version de travail est ouverte : validez-la ou supprimez-la." }), { status: 409, headers: { "content-type": "application/json" } }),
      new Request("http://localhost/api/schedule_plans/season-plan/apply-pending-changes"),
      {} as never,
    );
    vi.mocked(applyPendingChanges).mockRejectedValue(refusal);
    useToastStore.setState({ toasts: [] });
    usePlanningStore.setState({ selectedScheduleId: SID });
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage />);

    const banner = (await screen.findByText(PLANNING_TEXTS.pendingChangesBanner)).closest("[role='status']") as HTMLElement;
    await user.click(within(banner).getByRole("button", { name: PLANNING_TEXTS.applyPendingChanges }));
    const dialog = await screen.findByRole("dialog", { name: PLANNING_TEXTS.applyPendingChangesTitle });
    const confirm = within(dialog).getByRole("button", { name: PLANNING_TEXTS.applyPendingChanges });
    await waitFor(() => expect(confirm).toBeEnabled());

    // Ce que le serveur sait déjà : l'autre onglet a ouvert une version de travail.
    vi.mocked(listSchedules).mockResolvedValue([inForce, { ...inForce, id: "work-1", isChosen: false, isLiveContext: true, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z" }]);
    vi.mocked(getPendingChanges).mockResolvedValue({ pending: true, hasWorkVersion: true, changes: [{ family: "Constraint", count: 1, cold: true }], review: null, canApply: false, canRework: false });
    const pendingReads = vi.mocked(getPendingChanges).mock.calls.length;
    const scheduleReads = vi.mocked(listSchedules).mock.calls.length;
    await user.click(confirm);

    const message = await errorMessage(refusal);
    await waitFor(() => expect(useToastStore.getState().toasts.some((t) => "error" === t.variant && message === t.message)).toBe(true));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: PLANNING_TEXTS.applyPendingChangesTitle })).not.toBeInTheDocument());
    await waitFor(() => expect(vi.mocked(getPendingChanges).mock.calls.length).toBeGreaterThan(pendingReads));
    await waitFor(() => expect(vi.mocked(listSchedules).mock.calls.length).toBeGreaterThan(scheduleReads));
    expect(await screen.findByText(PLANNING_TEXTS.inForceWithWorkVersionNotice)).toBeInTheDocument();
    expect(screen.queryByText(PLANNING_TEXTS.pendingChangesBanner)).not.toBeInTheDocument();
  });

  /**
   * Lot 12, PR 2 (plan §6, ligne 18) — UN seul bandeau « à revoir » : son message suit `review` servi par
   * `pending-changes` (structure ou réglages), ses gestes suivent `canApply` / `canRework` servis, sur saison, période
   * et planning en préparation. Une copie de travail ouverte, un Membre ou une saison en lecture seule : le message
   * seul. Jumeaux serveur, cités : `valider-des-modifications-sans-regenerer.feature` (lignes 10-11 du plan) et
   * `ApplyPendingChangesGuardsTest` (ligne 13).
   */
  describe("lot 12 — le bandeau unique « à revoir »", () => {
    const inForceSeason = { id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true, isLiveContext: true } as const;
    const bannerOf = async (message: string) => (await screen.findByText(message)).closest("[role='status']") as HTMLElement;
    const buttonsOf = (banner: HTMLElement) => within(banner).queryAllByRole("button").map((button) => button.textContent);

    it("saison validée marquée : le message de structure, « Ne pas retravailler » et « Retravailler », jamais « J'ai vu » ni un second bandeau", async () => {
      vi.mocked(listSchedules).mockResolvedValue([inForceSeason]);
      vi.mocked(getPendingChanges).mockResolvedValue({ pending: true, hasWorkVersion: false, changes: [{ family: "Constraint", count: 1, cold: true }], review: "structure", canApply: true, canRework: true });
      renderWithProviders(<PlanningPage />);

      const banner = await bannerOf(PLANNING_TEXTS.structureChangedNotice);
      expect(banner).not.toBeNull();
      expect(buttonsOf(banner)).toEqual([PLANNING_TEXTS.applyPendingChanges, PLANNING_TEXTS.rework]);
      expect(screen.queryByText(PLANNING_TEXTS.pendingChangesBanner)).not.toBeInTheDocument();
      expect(screen.queryByRole("button", { name: COCKPIT_TEXTS.seen })).not.toBeInTheDocument();
    });

    it("la marque se lit dans `pending-changes`, plus sur la liste des plans : `review` nul, aucun bandeau", async () => {
      vi.mocked(listSchedules).mockResolvedValue([inForceSeason]);
      plansState.plans = [{ id: "season-plan", type: "SEASON", name: "Planning A", startDate: "2025-09-01", calendarEntryId: null, chosenScheduleId: SID, structureChanged: true }];
      renderWithProviders(<PlanningPage />);

      expect(await screen.findByText("U11")).toBeInTheDocument();
      await waitFor(() => expect(getPendingChanges).toHaveBeenCalled());
      expect(screen.queryByText(PLANNING_TEXTS.structureChangedNotice)).not.toBeInTheDocument();
    });

    it("planning en préparation marqué : seul « Ne pas retravailler » ; la fenêtre et le geste visent CE plan", async () => {
      vi.mocked(listSchedules).mockResolvedValue([{ ...workVersion[0], name: "Février V1", planType: "HOLIDAY", schedulePlanId: "ete-plan" }]);
      plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Février", startDate: "2026-02-14", calendarEntryId: "e-fev", chosenScheduleId: null }];
      vi.mocked(getPendingChanges).mockResolvedValue({ pending: false, hasWorkVersion: false, changes: [], review: "structure", canApply: true, canRework: false });
      vi.mocked(applyPendingChanges).mockResolvedValue({ id: SID });
      // Les appels d'un cas précédent ne comptent pas : seuls ceux de ce rendu prouvent le plan visé.
      vi.mocked(getPendingChanges).mockClear();
      vi.mocked(getPendingImpact).mockClear();
      vi.mocked(applyPendingChanges).mockClear();
      usePlanningStore.setState({ selectedScheduleId: SID });
      const user = userEvent.setup();
      renderWithProviders(<PlanningPage />);

      const banner = await bannerOf(PLANNING_TEXTS.structureChangedNotice);
      expect(buttonsOf(banner)).toEqual([PLANNING_TEXTS.applyPendingChanges]);
      expect(getPendingChanges).toHaveBeenCalledWith("ete-plan");

      await user.click(within(banner).getByRole("button", { name: PLANNING_TEXTS.applyPendingChanges }));
      const dialog = await screen.findByRole("dialog", { name: PLANNING_TEXTS.applyPendingChangesTitle });
      await waitFor(() => expect(getPendingImpact).toHaveBeenCalledWith("ete-plan"));
      const confirm = within(dialog).getByRole("button", { name: PLANNING_TEXTS.applyPendingChanges });
      await waitFor(() => expect(confirm).toBeEnabled());
      await user.click(confirm);
      await waitFor(() => expect(applyPendingChanges).toHaveBeenCalledWith("ete-plan", "jeton"));
    });

    it("copie de travail ouverte (« Retravailler » fait directement) : le message de structure reste, sans bouton", async () => {
      vi.mocked(listSchedules).mockResolvedValue([
        { ...inForceSeason, isLiveContext: false },
        { ...inForceSeason, id: "work-1", isChosen: false, isLiveContext: true, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z" },
      ]);
      vi.mocked(getPendingChanges).mockResolvedValue({ pending: false, hasWorkVersion: true, changes: [], review: "structure", canApply: false, canRework: false });
      usePlanningStore.setState({ selectedScheduleId: "work-1" });
      renderWithProviders(<PlanningPage />);

      const banner = await bannerOf(PLANNING_TEXTS.structureChangedNotice);
      expect(buttonsOf(banner)).toEqual([]);
    });

    it.each([
      ["un Membre", "structure", () => { meState.canManage = false; }],
      ["un Membre", "settings", () => { meState.canManage = false; }],
      ["une saison en lecture seule", "structure", () => { seasonState.isReadonly = true; }],
      ["une saison en lecture seule", "settings", () => { seasonState.isReadonly = true; }],
    ] as const)("%s lit le message (review « %s ») sans aucun bouton", async (_who, review, arrange) => {
      arrange();
      vi.mocked(listSchedules).mockResolvedValue([inForceSeason]);
      vi.mocked(getPendingChanges).mockResolvedValue({ pending: true, hasWorkVersion: false, changes: [{ family: "Constraint", count: 1, cold: true }], review, canApply: true, canRework: true });
      renderWithProviders(<PlanningPage />);

      const banner = await bannerOf("structure" === review ? PLANNING_TEXTS.structureChangedNotice : PLANNING_TEXTS.pendingChangesBanner);
      expect(buttonsOf(banner)).toEqual([]);
    });
  });

  it("lot 5 — rien n'attend la validation : aucune annonce", async () => {
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true }]);
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    await waitFor(() => expect(getPendingChanges).toHaveBeenCalled());
    expect(screen.queryByText(PLANNING_TEXTS.pendingChangesBanner)).not.toBeInTheDocument();
  });

  it("embarqué (wizard) : sur la version EN VIGUEUR, n'offre PLUS « Rouvrir » (déplacé sur /planning) ni « Valider »", async () => {
    // La falsification symétrique : en embedded, la version en vigueur ne montre ni
    // Valider (no-op) ni Rouvrir (le geste vit désormais sur /planning autonome).
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true }]);
    renderWithProviders(<PlanningPage embedded />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /valider/i })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /rouvrir/i })).not.toBeInTheDocument();
  });

  // P4-266 — le planning se dit PÉRIMÉ (pas faux) quand sa STRUCTURE a changé : l'empreinte servie
  // par plan (structure-hash) diverge du snapshot figé de la version. Une seule bannière, qui nomme
  // la cause et propose de régénérer pour SAVOIR. Sur un plan MODIFIABLE (non validé).
  it("shows the stale banner when the structure hash diverges from the version snapshot, on an editable plan", async () => {
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", snapshotHash: "OLD" }]);
    vi.mocked(getStructureHash).mockResolvedValue({ currentStructureHash: "NEW", unsavedSettings: false });
    renderWithProviders(<PlanningPage />);

    const banner = await screen.findByText(/vos données ont changé/i);
    expect(banner).toBeInTheDocument();
    // Modifiable → « Régénérez », et le mot est « périmé », jamais « faux ».
    expect(banner).toHaveTextContent(/Régénérez/);
    expect(banner).toHaveTextContent(/périmé/);
    expect(banner).toHaveTextContent(/pas forcément faux/);
  });

  // P4-266 décision 3 — un planning VALIDÉ (en vigueur, lecture seule) est MUET : aucune bannière
  // « à régénérer », même quand l'empreinte diverge (c'est le calendrier qui fait foi ; on rouvre
  // avant de régénérer, le signal ne crie pas sur lui).
  it("is MUTE on a validated (in-force) plan even when the structure hash diverges", async () => {
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true, snapshotHash: "OLD" }]);
    vi.mocked(getStructureHash).mockResolvedValue({ currentStructureHash: "NEW", unsavedSettings: false });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    expect(screen.queryByText(/vos données ont changé/i)).not.toBeInTheDocument();
    expect(screen.queryByText(/périmé/i)).not.toBeInTheDocument();
  });

  // Lot 12, PR 2 (plan §6, ligne 18) — un plan marqué et « périmé » n'a qu'UN bandeau qui dit le changement de données : celui
  // de la structure, dont la marque se lit désormais dans `pending-changes` (`review: "structure"`) ; le bandeau « périmé »
  // ne dit plus « vos données ont changé ». La règle pure est prouvée par `lib/staleness.test.ts:40-49` ; ici, le câblage.
  it("un plan marqué (review « structure ») et périmé n'a qu'un bandeau qui dit le changement : celui de la structure", async () => {
    vi.mocked(listSchedules).mockResolvedValue([{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", snapshotHash: "OLD" }]);
    vi.mocked(getStructureHash).mockResolvedValue({ currentStructureHash: "NEW", unsavedSettings: false });
    vi.mocked(getPendingChanges).mockResolvedValue({ pending: false, hasWorkVersion: false, changes: [], review: "structure", canApply: true, canRework: false });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(PLANNING_TEXTS.structureChangedNotice)).toBeInTheDocument();
    expect(screen.getAllByText(PLANNING_TEXTS.structureChangedNotice)).toHaveLength(1);
    expect(screen.queryByText(stalenessMessage({ manuallyEdited: false, structureChanged: true, readOnly: false }) as string)).not.toBeInTheDocument();
    expect(screen.queryByText(/vos données ont changé/i)).not.toBeInTheDocument();
  });

  // P4-266 décision 6 — « Régénérer » est grisé quand l'empreinte ÉGALE le snapshot, PÉRIODE
  // INCLUSE (plus de garde `isSeasonPlanType`) : une version de plan de période (CLOSURE) dont la
  // structure n'a pas bougé propose un « Régénérer » honnêtement grisé.
  it("greys « Régénérer » on a PERIOD plan whose structure hash equals the snapshot (no SEASON guard)", async () => {
    vi.mocked(listSchedules).mockResolvedValue([{ id: "ov-1", name: "Ajustement", status: "COMPLETED", score: 10, createdAt: "2026-09-10T00:00:00Z", updatedAt: "2026-09-10T00:00:00Z", planType: "CLOSURE", schedulePlanId: "ete-plan", snapshotHash: "SAME" }]);
    vi.mocked(getStructureHash).mockResolvedValue({ currentStructureHash: "SAME", unsavedSettings: false });
    plansState.plans = [{ id: "ete-plan", type: "CLOSURE", name: "Ajustement gymnase", startDate: "2026-09-07", calendarEntryId: "e-ete", chosenScheduleId: null }];
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);

    const regen = await screen.findByRole("button", { name: /Régénérer/i });
    expect(regen).toBeDisabled();
  });

  // Décision fondateur 2026-10-30 — « Régénérer » n'est grisé que si l'empreinte est égale ET que le
  // planning n'a pas été modifié à la main : le bandeau ne dit jamais « Régénérez » sur un bouton grisé.
  describe("« Régénérer » suit l'empreinte ET la retouche à la main", () => {
    const version = (over: { snapshotHash: string; manuallyEditedSinceGeneration: boolean }) => ({
      id: "ov-1",
      name: "Ajustement",
      status: "COMPLETED",
      score: 10,
      createdAt: "2026-09-10T00:00:00Z",
      updatedAt: "2026-09-10T00:00:00Z",
      planType: "CLOSURE",
      schedulePlanId: "ete-plan",
      ...over,
    });

    const renderVersion = async (over: { snapshotHash: string; manuallyEditedSinceGeneration: boolean }) => {
      vi.mocked(listSchedules).mockResolvedValue([version(over)] as never);
      vi.mocked(getStructureHash).mockResolvedValue({ currentStructureHash: "SAME", unsavedSettings: false });
      plansState.plans = [{ id: "ete-plan", type: "CLOSURE", name: "Ajustement gymnase", startDate: "2026-09-07", calendarEntryId: "e-ete", chosenScheduleId: null }];
      renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);
      await screen.findByRole("button", { name: /Régénérer/i });
    };
    const regenerate = () => screen.getByRole("button", { name: /Régénérer/i });

    it("rien n'a bougé : grisé, aucun bandeau", async () => {
      await renderVersion({ snapshotHash: "SAME", manuallyEditedSinceGeneration: false });

      await waitFor(() => expect(regenerate()).toBeDisabled());
      expect(screen.queryByText(/il est périmé/)).not.toBeInTheDocument();
    });

    it("structure changée : actif, et le bandeau dit pourquoi", async () => {
      await renderVersion({ snapshotHash: "OLD", manuallyEditedSinceGeneration: false });

      expect(await screen.findByText(stalenessMessage({ manuallyEdited: false, structureChanged: true, readOnly: false }) as string)).toBeInTheDocument();
      expect(regenerate()).toBeEnabled();
    });

    it("séance déplacée à la main, structure inchangée : actif, le bandeau et le bouton disent la même chose", async () => {
      await renderVersion({ snapshotHash: "SAME", manuallyEditedSinceGeneration: true });

      expect(await screen.findByText(stalenessMessage({ manuallyEdited: true, structureChanged: false, readOnly: false }) as string)).toBeInTheDocument();
      await waitFor(() => expect(regenerate()).toBeEnabled());
    });
  });

  // V1 — « Régénérer » un overlay repart TOUJOURS des DONNÉES EN COURS (la version SOURCE des
  // verrous). Quand on REGARDE DÉJÀ la source, la nouvelle version part sans confirmation.
  it("overlay « Régénérer » en regardant la version SOURCE : mutation directe, aucune confirmation", async () => {
    const user = userEvent.setup();
    vi.mocked(listSchedules).mockResolvedValue([
      { id: "ov-src", name: "Ajustement", status: "COMPLETED", score: 10, createdAt: "2026-09-12T00:00:00Z", updatedAt: "2026-09-12T00:00:00Z", planType: "CLOSURE", schedulePlanId: "ete-plan", isLockSource: true, hardLockCount: 2 },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "CLOSURE", name: "Ajustement gymnase", startDate: "2026-09-07", calendarEntryId: "e-ete", chosenScheduleId: null }];
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);

    await user.click(await screen.findByRole("button", { name: /^Régénérer/i }));

    // Aucune confirmation : la régénération part directement (de la source = le plan).
    expect(screen.queryByText(/les données en cours sont celles de la version/i)).not.toBeInTheDocument();
    await waitFor(() => expect(vi.mocked(createOverlayVersion)).toHaveBeenCalledWith("ete-plan"));
  });

  // V1 — régénérer en regardant une ANCIENNE version : confirmation que ça repartira des données en
  // cours (la version SOURCE), avec son nombre de verrous — et rien ne part avant de confirmer.
  it("overlay « Régénérer » en regardant une ANCIENNE version : confirme avant de repartir de la source", async () => {
    const user = userEvent.setup();
    vi.mocked(listSchedules).mockResolvedValue([
      { id: "ov-old", name: "Ajustement", status: "COMPLETED", score: 10, createdAt: "2026-09-10T00:00:00Z", updatedAt: "2026-09-10T00:00:00Z", planType: "CLOSURE", schedulePlanId: "ete-plan", isLockSource: false, hardLockCount: 0 },
      { id: "ov-src", name: "Ajustement", status: "COMPLETED", score: 12, createdAt: "2026-09-12T00:00:00Z", updatedAt: "2026-09-12T00:00:00Z", planType: "CLOSURE", schedulePlanId: "ete-plan", isLockSource: true, hardLockCount: 3 },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "CLOSURE", name: "Ajustement gymnase", startDate: "2026-09-07", calendarEntryId: "e-ete", chosenScheduleId: null }];
    // On REGARDE la version la plus ancienne (non source) — posée avant le rendu.
    usePlanningStore.setState({ selectedScheduleId: "ov-old" });
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);

    await user.click(await screen.findByRole("button", { name: /^Régénérer/i }));

    // La confirmation nomme les données en cours + le nombre de verrous de la source ; rien n'est
    // encore régénéré.
    expect(await screen.findByText(/les données en cours sont celles de la version/i)).toBeInTheDocument();
    expect(screen.getByText(/3 verrous/)).toBeInTheDocument();
    expect(vi.mocked(createOverlayVersion)).not.toHaveBeenCalled();

    // Confirmer : la régénération part (depuis le plan = la source).
    await user.click(screen.getByRole("button", { name: /Régénérer depuis la version/i }));
    await waitFor(() => expect(vi.mocked(createOverlayVersion)).toHaveBeenCalledWith("ete-plan"));
  });

  it("switches to the coach view (coach resolved from the team)", async () => {
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage />);
    await screen.findByText("U11");

    await user.click(screen.getByRole("button", { name: "Par coach" }));

    // The coach becomes a column header; the slot's secondary line is now the venue.
    expect(await screen.findAllByText("Jean Dupont")).not.toHaveLength(0);
    expect(await screen.findByText("Gymnase Alpha")).toBeInTheDocument();
  });

  // P2-33 — la 4e vue « Par jour » : les gymnases restent en colonnes, et le changement de
  // vue applique la RÈGLE COMMUNE (setViewMode remet selectedSlotId + resourceFilter à zéro,
  // exactement comme gymnase/coach/équipe) — le détail ouvert se referme, ce n'est pas une
  // incohérence propre à cette vue.
  it("bascule en vue « Par jour » : grille conservée, et le créneau sélectionné se referme (règle commune)", async () => {
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage />);
    // Ouvrir le détail d'un créneau…
    await user.click(await screen.findByText("U11"));
    expect(await screen.findByText(/1h30/)).toBeInTheDocument();

    // …puis passer en vue jour : le détail se referme (selectedSlotId remis à zéro par
    // setViewMode, comme pour tout changement de vue), la grille reste affichée.
    await user.click(screen.getByRole("button", { name: "Par jour" }));
    expect(screen.queryByText(/1h30/)).not.toBeInTheDocument();
    expect(await screen.findByText("U11")).toBeInTheDocument();
    // Les gymnases restent en colonnes (au moins un en-tête « Gymnase Alpha »).
    expect((await screen.findAllByText("Gymnase Alpha")).length).toBeGreaterThan(0);
  });

  it("opens the slot detail on click", async () => {
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage />);
    await user.click(await screen.findByText("U11"));

    // Le panneau ouvert affiche la sous-ligne compacte (B1) : catégorie · durée · Coach.
    expect(await screen.findByText(/1h30/)).toBeInTheDocument();
  });

  // Retour fondateur : « quand je sélectionne un créneau, réduire automatiquement le panel de
  // diagnostique (sinon c'est impossible de le relancer) ». On REPLIE (pas masque) : la barre
  // repliée garde le compte + la sévérité max visibles, rouvre d'un clic, et se restaure à la
  // fermeture du créneau. Rien n'est enterré.
  it("REPLIE les diagnostics à la sélection d'un créneau — la barre garde compte + sévérité — et les RESTAURE à la fermeture", async () => {
    const user = userEvent.setup();
    // Que des ALERTES : le cas ERREUR (exception d'hier retirée) est traité par le test suivant.
    vi.mocked(getDiagnostics).mockResolvedValue([
      { id: "w1", scheduleId: SID, type: "unused_slot", severity: "WARNING", teamId: null, venueId: "venue-1", coachId: null, dayOfWeek: null, startTime: null, ruleKey: null, message: "Créneau libre.", suggestions: [], causes: [], openCandidates: null },
    ]);
    renderWithProviders(<PlanningPage />);
    await screen.findByText("U11");
    // Déplier les diagnostics (repliés par défaut en boucle de travail).
    await user.click(screen.getByRole("button", { name: /Diagnostics du système/ }));
    expect(await screen.findByRole("heading", { name: "Diagnostics du système" })).toBeInTheDocument();

    // Sélection d'un créneau → le PANNEAU se replie (plus de heading), le détail prend la place…
    await user.click(screen.getByText("U11"));
    expect(await screen.findByText(/1h30/)).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Diagnostics du système" })).not.toBeInTheDocument();
    // …mais la BARRE repliée garde l'essentiel VISIBLE : le compte et la sévérité la plus haute.
    const bar = screen.getByRole("button", { name: /Diagnostics du système/ });
    expect(bar).toHaveTextContent("(1)");
    expect(bar).toHaveTextContent("1 alerte");

    // Fermeture du créneau → le panneau REVIENT (état d'avant restauré, rien perdu).
    await user.click(screen.getByRole("button", { name: /Fermer/ }));
    expect(await screen.findByRole("heading", { name: "Diagnostics du système" })).toBeInTheDocument();
  });

  it("REPLIE AUSSI quand il reste une ERREUR — l'exception ERROR d'hier est retirée — mais la barre la signale", async () => {
    const user = userEvent.setup();
    // La fixture par défaut porte une ERREUR (« Conflit de gymnase »).
    renderWithProviders(<PlanningPage />);
    await screen.findByText("U11");
    await user.click(screen.getByRole("button", { name: /Diagnostics du système/ }));
    expect(await screen.findByRole("heading", { name: "Diagnostics du système" })).toBeInTheDocument();

    await user.click(screen.getByText("U11"));
    expect(await screen.findByText(/1h30/)).toBeInTheDocument();
    // Plus d'exception : le panneau se replie même avec une ERREUR…
    expect(screen.queryByRole("heading", { name: "Diagnostics du système" })).not.toBeInTheDocument();
    // …mais l'erreur reste SIGNALÉE dans la barre (rien n'est enterré, elle reste atteignable).
    expect(screen.getByRole("button", { name: /Diagnostics du système/ })).toHaveTextContent("1 erreur");
  });

  it("groups diagnostics by severity", async () => {
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage />);
    // Diagnostics collapsed by default → open the panel first (user request).
    await user.click(await screen.findByRole("button", { name: /Diagnostics du système/ }));
    const group = await screen.findByRole("button", { name: /Erreurs/ });
    expect(within(group).getByText("1")).toBeInTheDocument();
  });

  // P4-95 — un diagnostic `conflict` PORTANT (gymnase, jour, heure) devient cliquable jusqu'au
  // créneau fautif : il OUVRE le créneau (SlotDetail) et l'amène à l'écran (scrollIntoView).
  it("cliquer un conflict ciblé OUVRE le créneau fautif et l'amène à l'écran", async () => {
    const user = userEvent.setup();
    const raf = vi.spyOn(window, "requestAnimationFrame").mockImplementation((cb) => (cb(0), 0));
    const scrolled: Element[] = [];
    const originalScroll = Element.prototype.scrollIntoView;
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolled.push(this);
    };
    // Un conflict désignant slot-1 (venue-1, lundi 18:00).
    vi.mocked(getDiagnostics).mockResolvedValue([
      { id: "cf", scheduleId: SID, type: "conflict", severity: "ERROR", teamId: null, venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00", ruleKey: null, message: "Conflit ciblé.", suggestions: [], causes: [], openCandidates: null },
    ]);
    renderWithProviders(<PlanningPage />);
    await screen.findByText("U11");

    // Ouvrir le panneau, déplier le groupe Erreurs, cliquer le diagnostic.
    await user.click(screen.getByRole("button", { name: /Diagnostics du système/ }));
    await user.click(await screen.findByRole("button", { name: /Erreurs/ }));
    await user.click(screen.getByText("Conflit ciblé."));

    // Le créneau fautif est SÉLECTIONNÉ → SlotDetail s'ouvre…
    expect(await screen.findByText(/1h30/)).toBeInTheDocument();
    // …et sa cellule (data-slot-id) a été amenée à l'écran.
    expect(scrolled.some((el) => "slot-1" === el.getAttribute("data-slot-id"))).toBe(true);

    Element.prototype.scrollIntoView = originalScroll;
    raf.mockRestore();
  });

  // Retour fondateur 2026-08-15 — le chemin SURLIGNAGE (diagnostics sans jour/heure : warnings,
  // infos) illuminait les créneaux concernés SANS amener la grille dessus : « je dois chercher
  // pour le trouver ». Le premier créneau surligné est désormais centré, même recette que le
  // clic-conflict.
  it("cliquer un diagnostic à surlignage CENTRE le premier créneau concerné", async () => {
    const user = userEvent.setup();
    const raf = vi.spyOn(window, "requestAnimationFrame").mockImplementation((cb) => (cb(0), 0));
    const scrolled: Element[] = [];
    const originalScroll = Element.prototype.scrollIntoView;
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolled.push(this);
    };
    // Un warning SANS jour/heure : il ne peut que surligner (rapprochement par équipe).
    vi.mocked(getDiagnostics).mockResolvedValue([
      { id: "wa", scheduleId: SID, type: "constraint_not_honored", severity: "WARNING", teamId: "team-1", venueId: null, coachId: null, dayOfWeek: null, startTime: null, ruleKey: null, message: "Règle non honorée.", suggestions: [], causes: [], openCandidates: null },
    ]);
    renderWithProviders(<PlanningPage />);
    await screen.findByText("U11");

    await user.click(screen.getByRole("button", { name: /Diagnostics du système/ }));
    await user.click(await screen.findByRole("button", { name: /Alertes/ }));
    await user.click(screen.getByText("Règle non honorée."));

    // La cellule surlignée (data-slot-id) a été amenée à l'écran.
    expect(scrolled.some((el) => null !== el.getAttribute("data-slot-id"))).toBe(true);

    Element.prototype.scrollIntoView = originalScroll;
    raf.mockRestore();
  });

  it("ouvre les diagnostics au sortir du WIZARD, et les laisse repliés en boucle de travail (P4-40)", async () => {
    // Retour terrain : « sinon on risque de ne pas le voir si on n'est pas familier avec
    // l'écran génération ». La règle est CONTEXTUELLE — elle ne contredit pas la demande
    // d'origine (replié par défaut), elle nomme un contexte qu'elle n'avait pas distingué.
    // ⚠ On teste le CÂBLAGE : `DiagnosticsPanel` a ses propres tests, mais rien ne
    // garantissait que `PlanningPage` lui passe bien le contexte.
    renderWithProviders(<PlanningPage embedded />);

    // Panneau déplié : son titre est un en-tête, pas le bouton de la barre repliée.
    expect(await screen.findByRole("heading", { name: "Diagnostics du système" })).toBeInTheDocument();

    // ⚠ ET le groupe le plus sévère est DÉPLIÉ. Sans cette seconde assertion, le test
    // restait vert en supprimant `openMostSevere` : le titre du panneau est rendu quoi
    // qu'il arrive, donc il ne prouvait que le repli de l'aside, pas le câblage qu'il
    // prétendait garder (revue #350). C'est le message d'un diagnostic qui le prouve.
    expect(await screen.findByText("Conflit de gymnase.")).toBeInTheDocument();
  });

  it("laisse l'aside REPLIÉ en embedded quand la génération est PROPRE", async () => {
    // Ouvrir l'aside sans rien à montrer volait 20rem de largeur à la grille, dans une
    // hauteur embarquée déjà courte, pour afficher « le planning est propre » (revue #350).
    // ⚠ L'amorce est indexée sur la VERSION : elle referme aussi bien qu'elle ouvre.
    vi.mocked(getDiagnostics).mockResolvedValueOnce([]);
    renderWithProviders(<PlanningPage embedded />);

    // La grille est bien là — donc la page a fini de charger…
    expect(await screen.findByText("U11")).toBeInTheDocument();
    // …et l'aside est resté la barre compacte, pas le panneau.
    expect(screen.queryByRole("heading", { name: "Diagnostics du système" })).not.toBeInTheDocument();
  });

  it("laisse les diagnostics REPLIÉS en boucle de travail", async () => {
    renderWithProviders(<PlanningPage />);

    // Barre compacte : un bouton qui rouvre, pas le panneau lui-même.
    expect(await screen.findByRole("button", { name: /Diagnostics du système/ })).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Diagnostics du système" })).not.toBeInTheDocument();
  });

  it("renders defined-but-unfilled windows as 'vide' cells alongside the solver's unused_slot warning", async () => {
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage />);
    // ts-2 (Gymnase Alpha, Mardi 19:00) has no placement → a `vide` cell in the grid.
    expect(await screen.findByText("vide")).toBeInTheDocument();
    // The solver's own unused_slot warning is listed under "Alertes" (panel opened).
    await user.click(await screen.findByRole("button", { name: /Diagnostics du système/ }));
    const warnGroup = await screen.findByRole("button", { name: /Alertes/ });
    expect(within(warnGroup).getByText("1")).toBeInTheDocument();
  });

  // P2-43 volet (v) — la vue planning d'une PÉRIODE ne doit plus OFFRIR ce que le moteur
  // refuse : une fenêtre vide sur un couple (gymnase, jour) FERMÉ (état effectif SERVI) est
  // MARQUÉE « fermé » (inerte + nommée), jamais rendue « vide » offrable. Grain JOUR : c'est le
  // seul mardi de venue-1 qui est fermé, pas le gymnase entier.
  it("marque « fermé » (inerte) une fenêtre vide sur un couple gymnase/jour FERMÉ d'une période, au lieu de l'offrir « vide »", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Période", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Été", startDate: "2026-08-17", calendarEntryId: "e", chosenScheduleId: null }];
    // venue-1 est fermé le MARDI (jour ISO 2) — la fenêtre ts-2 (mardi 19:00) tombe dessus.
    conflictsState.data = makeConflicts({ effectiveClosedWeekdays: { "venue-1": { "2": "default-incident" } } });
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);

    // La séance placée du lundi prouve que la grille a chargé (ancre non-fermée).
    expect(await screen.findByText("U11")).toBeInTheDocument();
    // La fenêtre du mardi n'est plus OFFERTE (« vide ») — elle est MARQUÉE « fermé » et nommée.
    expect(screen.queryByText("vide")).not.toBeInTheDocument();
    const closed = await screen.findByTitle(/Fermé —/);
    expect(closed).toHaveTextContent(/fermé/i);
    expect(closed.getAttribute("title")).toMatch(/mardi est fermé/);
  });

  // planning lifecycle (§7.1) — lot 5 : le planning de saison en vigueur ne se rouvre plus, il se
  // RETRAVAILLE ; depuis le lot 6 (PR 9) une période validée aussi (dernier cas du bloc). « Rouvrir » n'existe plus
  // (serveur : `Security/SeasonPlanInForceTest::testReopenNoLongerExists`).
  describe("retravailler le plan en vigueur, socle ou période", () => {
    const validated: Schedule[] = [{ id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true }];

    beforeEach(() => {
      vi.mocked(reworkSchedule).mockReset();
    });

    // NR (défaut 3, axe planning lifecycle) : toute navigation vers /wizard DÉCLARE son mode ;
    // aucun héritage du localStorage. Retravailler la SAISON repasse en mode saison même si un
    // mode période traînait. Falsification : sans exitPeriodMode, la période persistée resterait
    // et le wizard s'ouvrirait sur la mauvaise portée.
    it("« Retravailler » le SOCLE confirme, crée la copie, puis déclare le mode SAISON — une période persistée ne survit pas", async () => {
      const user = userEvent.setup();
      // Un mode période traîne du localStorage/écran précédent : le piège exact.
      useWizardStore.getState().startPeriodMode("stale-entry");
      vi.mocked(listSchedules).mockResolvedValue(validated);
      vi.mocked(reworkSchedule).mockResolvedValueOnce({ id: "work-1" });
      renderWithProviders(<PlanningPage />);
      await screen.findByText("U11");

      await user.click(screen.getByRole("button", { name: PLANNING_TEXTS.rework }));
      const dialog = await screen.findByRole("dialog");
      expect(vi.mocked(reworkSchedule)).not.toHaveBeenCalled();
      await user.click(within(dialog).getByRole("button", { name: PLANNING_TEXTS.rework }));

      await waitFor(() => expect(navigate).toHaveBeenCalledWith("/wizard"));
      expect(vi.mocked(reworkSchedule)).toHaveBeenCalledTimes(1);
      expect(vi.mocked(reworkSchedule).mock.calls[0]?.[0]).toBe(SID);
      expect(useWizardStore.getState().mode).toBe("season");
      expect(useWizardStore.getState().calendarEntryId).toBeNull();
      expect(useWizardStore.getState().stepId).toBe("generate");
    });

    // Lot 6, PR 9, ligne 38 (axe planning lifecycle) : une PÉRIODE validée se RETRAVAILLE comme le socle — le geste
    // crée la copie de travail (jamais « Rouvrir », qui n'existe plus), puis déclare le mode PÉRIODE ancré sur
    // l'entrée DE CE plan (schedulePlanId → plan → calendarEntryId), jamais la saison (NR défaut 3, le revers du cas
    // précédent). Jumeau serveur : `Security/LoadedVersionIsTheOnlyEditableTest` (période retravaillée).
    it("« Retravailler » une PÉRIODE validée confirme, crée la copie, puis déclare le mode PÉRIODE sur l'entrée de CE plan", async () => {
      const user = userEvent.setup();
      // On part en mode saison pour prouver le passage EN période (et la bonne entrée).
      useWizardStore.getState().exitPeriodMode();
      const overlayValidated: Schedule[] = [{ id: "ov-1", name: "Ajustement", status: "COMPLETED", score: null, createdAt: "2026-09-10T00:00:00Z", updatedAt: "2026-09-10T00:00:00Z", planType: "CLOSURE", schedulePlanId: "ete-plan", isChosen: true }];
      vi.mocked(listSchedules).mockResolvedValue(overlayValidated);
      plansState.plans = [{ id: "ete-plan", type: "CLOSURE", name: "Ajustement gymnase", startDate: "2026-09-07", calendarEntryId: "e-ete", chosenScheduleId: "ov-1" }];
      vi.mocked(reworkSchedule).mockResolvedValueOnce({ id: "work-ov" });
      renderWithProviders(<PlanningPage scopePlanId="ete-plan" />); // le geste vit sur /planning autonome

      await user.click(await screen.findByRole("button", { name: PLANNING_TEXTS.rework }));
      const dialog = await screen.findByRole("dialog");
      await user.click(within(dialog).getByRole("button", { name: PLANNING_TEXTS.rework }));

      await waitFor(() => expect(navigate).toHaveBeenCalledWith("/wizard"));
      expect(vi.mocked(reworkSchedule)).toHaveBeenCalledTimes(1);
      expect(vi.mocked(reworkSchedule).mock.calls[0]?.[0]).toBe("ov-1");
      expect(useWizardStore.getState().mode).toBe("period");
      expect(useWizardStore.getState().calendarEntryId).toBe("e-ete");
      expect(useWizardStore.getState().stepId).toBe("generate");
    });
  });

  it("« Valider » atterrit sur /planning — la sortie de l'espace de travail vers l'écran en vigueur", async () => {
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage embedded />); // Valider vit dans le wizard (embedded), sa SORTIE est /planning
    await screen.findByText("U11");

    // Toolbar "Valider" opens the confirm dialog; confirm inside it.
    await user.click(screen.getByRole("button", { name: /valider/i }));
    // P2-52 : le confirm attend l'impact (jamais confirmer sur un impact inconnu) — ici {0,0}.
    const confirm = within(screen.getByRole("dialog")).getByRole("button", { name: "Valider" });
    await waitFor(() => expect(confirm).toBeEnabled());
    await user.click(confirm);
    // Nouveau contrat (2026-08-20) : le succès NAVIGUE vers /planning — le socle validé
    // devient la version en vigueur, consultable, portant le badge et « Rouvrir » (journey e2e).
    await waitFor(() => expect(vi.mocked(validateSchedule)).toHaveBeenCalled());
    expect(navigate).toHaveBeenCalledWith("/planning");
  });

  // F2b — retouche du rail : le geste PARLE (toast + surlignage du conflit) et déverrouiller
  // une RÉSERVATION demande confirmation.
  describe("retouche : feedback des gestes", () => {
    beforeEach(() => {
      useToastStore.setState({ toasts: [] });
      vi.mocked(moveSlot).mockReset();
      vi.mocked(placeSlot).mockReset();
      vi.mocked(lockSlot).mockReset();
    });

    // P2-30 — mode cible click-click : sélectionne le créneau, ARME « Déplacer », puis clique la
    // fenêtre VIDE (ts-2, Gymnase Alpha Mardi 19:00) comme cible.
    async function requestMove(user: ReturnType<typeof userEvent.setup>): Promise<void> {
      await user.click(await screen.findByText("U11"));
      await user.click(screen.getByRole("button", { name: /Déplacer/ }));
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));
    }

    it("un déplacement REFUSÉ surligne le créneau de l'équipe en conflit (conflictingTeamId)", async () => {
      const user = userEvent.setup();
      // Deux équipes placées : l'une est déplacée, l'autre (team-2) est nommée par le verdict.
      vi.mocked(listTeams).mockResolvedValue([
        { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
        { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
      ]);
      vi.mocked(getSlots).mockResolvedValue([
        { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE", lockOrigin: null, sharedTrainingBlockId: null },
        // slot-2 sur MERCREDI (jour 3) : team-2 doit juste exister pour être NOMMÉE par le verdict et
        // surlignée. On l'écarte de la fenêtre VIDE cible ts-2 (venue-1 mardi 19:00-20:30) : une séance
        // 18:00-19:30 le mardi la CHEVAUCHERAIT, donc la remplirait (règle de chevauchement lot 3a) et
        // la cible « Placer ici » disparaîtrait.
        { id: "slot-2", scheduleId: SID, teamId: "team-2", venueId: "venue-1", coachId: null, dayOfWeek: 3, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE", lockOrigin: null, sharedTrainingBlockId: null },
      ]);
      vi.mocked(moveSlot).mockRejectedValue(
        new MoveRejectedError([{ rule: "coach_double_booking", message: "le coach a déjà les U13 ici.", conflictingTeamId: "team-2" }]),
      );
      const { container } = renderWithProviders(<PlanningPage />);
      await requestMove(user);

      // Le refus s'affiche…
      expect(await screen.findByText(/Déplacement refusé/)).toBeInTheDocument();
      // …et la grille met en avant slot-2 (équipe en conflit) en estompant les AUTRES cases.
      await vi.waitFor(() => {
        const slot1 = container.querySelector('[data-slot-id="slot-1"]');
        const slot2 = container.querySelector('[data-slot-id="slot-2"]');
        expect(slot2?.className).not.toContain("grayscale");
        expect(slot1?.className).toContain("grayscale");
      });
      // P2-30 — le mode cible RESTE armé pour réessayer (le panneau montre la consigne de choix).
      expect(screen.getByRole("button", { name: /Choisir la case cible/ })).toBeInTheDocument();
    });

    it("un déplacement ACCEPTÉ affiche un toast de succès et rafraîchit les diagnostics", async () => {
      const user = userEvent.setup();
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, compromises: [] });
      renderWithProviders(<PlanningPage />);
      await screen.findByText("U11");
      const diagBefore = vi.mocked(getDiagnostics).mock.calls.length;

      await requestMove(user);

      await vi.waitFor(() => expect(useToastStore.getState().toasts.some((t) => "success" === t.variant)).toBe(true));
      await vi.waitFor(() => expect(vi.mocked(getDiagnostics).mock.calls.length).toBeGreaterThan(diagBefore));
    });

    it("un verrouillage qui ÉCHOUE affiche un toast d'erreur", async () => {
      const user = userEvent.setup();
      vi.mocked(lockSlot).mockRejectedValue(new Error("boom"));
      renderWithProviders(<PlanningPage />);

      await user.click(await screen.findByText("U11"));
      // Nom EXACT « Verrouiller » = le bouton du PANNEAU ; le cadenas de la grille nomme
      // l'équipe (« Verrouiller U11 ») — la regex en attraperait deux depuis PR 2.
      await user.click(await screen.findByRole("button", { name: "Verrouiller" }));

      await vi.waitFor(() => expect(useToastStore.getState().toasts.some((t) => "error" === t.variant)).toBe(true));
    });

    it("déverrouiller une RÉSERVATION demande confirmation avant de muter", async () => {
      const user = userEvent.setup();
      vi.mocked(lockSlot).mockResolvedValue({});
      vi.mocked(getSlots).mockResolvedValue([
        { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "HARD", lockOrigin: "RESERVATION", sharedTrainingBlockId: null },
      ]);
      renderWithProviders(<PlanningPage />);

      await user.click(await screen.findByText("U11"));
      // Nom EXACT = le bouton du PANNEAU (le cadenas de la grille nomme l'équipe depuis PR 2).
      await user.click(await screen.findByRole("button", { name: "Déverrouiller" }));

      // Un dialogue s'interpose — rien n'est muté tant qu'on n'a pas confirmé.
      const dialog = await screen.findByRole("dialog");
      expect(vi.mocked(lockSlot)).not.toHaveBeenCalled();

      await user.click(within(dialog).getByRole("button", { name: /Déverrouiller/ }));
      await vi.waitFor(() => expect(vi.mocked(lockSlot)).toHaveBeenCalledWith("slot-1", "NONE"));
    });

    it("déverrouiller un épinglage MANUEL mute directement, sans dialogue", async () => {
      const user = userEvent.setup();
      vi.mocked(lockSlot).mockResolvedValue({});
      vi.mocked(getSlots).mockResolvedValue([
        { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "HARD", lockOrigin: "MANUAL", sharedTrainingBlockId: null },
      ]);
      renderWithProviders(<PlanningPage />);

      await user.click(await screen.findByText("U11"));
      // Nom EXACT = le bouton du PANNEAU (le cadenas de la grille nomme l'équipe depuis PR 2).
      await user.click(await screen.findByRole("button", { name: "Déverrouiller" }));

      await vi.waitFor(() => expect(vi.mocked(lockSlot)).toHaveBeenCalledWith("slot-1", "NONE"));
      expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    });

    // Le cadenas de la GRILLE (PR 2) partage EXACTEMENT le handler du panneau : même bascule
    // directe, même ConfirmDialog RÉSERVATION — écrit une seule fois.
    it("cadenas de la GRILLE : bascule directe un créneau non verrouillé SANS ouvrir le panneau", async () => {
      const user = userEvent.setup();
      vi.mocked(lockSlot).mockResolvedValue({});
      renderWithProviders(<PlanningPage />);
      await screen.findByText("U11");

      // Le cadenas de la grille nomme l'équipe (« Verrouiller U11 ») — distinct du bouton du
      // panneau (« Verrouiller » seul), qui n'est pas ouvert ici.
      await user.click(screen.getByRole("button", { name: "Verrouiller U11" }));

      await vi.waitFor(() => expect(vi.mocked(lockSlot)).toHaveBeenCalledWith("slot-1", "HARD"));
      // Un clic sur le cadenas ne SÉLECTIONNE pas : pas de panneau de détail (pas de « Déplacer »).
      expect(screen.queryByRole("button", { name: /Déplacer/ })).not.toBeInTheDocument();
    });

    it("cadenas de la GRILLE sur une RÉSERVATION : MÊME ConfirmDialog, mutation après confirmation seulement", async () => {
      const user = userEvent.setup();
      vi.mocked(lockSlot).mockResolvedValue({});
      vi.mocked(getSlots).mockResolvedValue([
        { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "HARD", lockOrigin: "RESERVATION", sharedTrainingBlockId: null },
      ]);
      renderWithProviders(<PlanningPage />);
      await screen.findByText("U11");

      await user.click(screen.getByRole("button", { name: "Déverrouiller U11" }));

      const dialog = await screen.findByRole("dialog");
      expect(vi.mocked(lockSlot)).not.toHaveBeenCalled();

      await user.click(within(dialog).getByRole("button", { name: /Déverrouiller/ }));
      await vi.waitFor(() => expect(vi.mocked(lockSlot)).toHaveBeenCalledWith("slot-1", "NONE"));
    });
  });

  // P2-30 PR B — mode cible click-click, éviction (D6), bandeau dérive (placement), undo.
  describe("P2-30 : mode cible, éviction, dérive, undo", () => {
    const twoTeams = [
      { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
      { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
    ];
    // Source (slot-1, lundi 18:00) + occupant (slot-2, U13, mercredi 18:00) — cible d'éviction.
    const twoSlots = [
      { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
      { id: "slot-2", scheduleId: SID, teamId: "team-2", venueId: "venue-1", coachId: null, dayOfWeek: 3, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
    ];
    const evictedBlock = { slotId: "slot-2", teamId: "team-2", dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", durationMinutes: 90 };

    beforeEach(() => {
      useToastStore.setState({ toasts: [] });
      vi.mocked(moveSlot).mockReset();
      vi.mocked(placeSlot).mockReset();
    });

    async function armMoveFrom(user: ReturnType<typeof userEvent.setup>, label: string): Promise<void> {
      await user.click(await screen.findByText(label));
      await user.click(screen.getByRole("button", { name: /Déplacer/ }));
    }

    it("clic sur une case VIDE → moveSlot SANS evict", async () => {
      const user = userEvent.setup();
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, compromises: [] });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

      await vi.waitFor(() => expect(vi.mocked(moveSlot)).toHaveBeenCalledWith("slot-1", { dayOfWeek: 2, startTime: "19:00", venueId: "venue-1" }, expect.any(AbortSignal)));
    });

    it("clic sur une case OCCUPÉE → modale (essai dryRun), puis move RÉEL AVEC evictSlotId à la confirmation SEULEMENT", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      // Essai accepté puis move réel accepté (mêmes valeurs — l'essai a `dryRun`, le réel non).
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, dryRun: true, compromises: [], evicted: evictedBlock });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");

      await takePlaceOnU13(user);
      // D6 : une modale s'interpose (VÉRIFICATION → verdict), NOMMANT l'occupant. Seul l'ESSAI
      // (dryRun) part avant la confirmation.
      const dialog = await screen.findByRole("dialog");
      // Le nom de l'occupant est mis en emphase (span) — on attend le libellé porteur.
      expect(await within(dialog).findByText(/Ce créneau est occupé par/i)).toBeInTheDocument();
      expect(within(dialog).getByText("U13")).toBeInTheDocument();
      await vi.waitFor(() => expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(1));
      expect(vi.mocked(moveSlot).mock.calls[0]).toEqual(["slot-1", { dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", evictSlotId: "slot-2", dryRun: true }, expect.any(AbortSignal)]);

      await user.click(await within(dialog).findByRole("button", { name: /Déplacer et évincer/ }));
      // Le move réel (sans dryRun) n'a lieu qu'à la confirmation.
      await vi.waitFor(() => expect(vi.mocked(moveSlot)).toHaveBeenCalledWith("slot-1", { dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", evictSlotId: "slot-2" }, expect.any(AbortSignal)));
    });

    it("après éviction, le raccourci REMET l'évincée sur la case libérée par la source (placeSlot)", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, compromises: [], evicted: evictedBlock });
      vi.mocked(placeSlot).mockResolvedValue({ valid: true, slotId: "new", compromises: [] });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);
      await user.click(await within(await screen.findByRole("dialog")).findByRole("button", { name: /Déplacer et évincer/ }));

      // Le raccourci propose de remettre U13 sur l'ANCIENNE case de la source (lundi 18:00, venue-1).
      const shortcut = await screen.findByRole("button", { name: /Remettre U13/ });
      await user.click(shortcut);
      await vi.waitFor(() => expect(vi.mocked(placeSlot)).toHaveBeenCalledWith(SID, { teamId: "team-2", dayOfWeek: 1, startTime: "18:00", venueId: "venue-1" }, expect.any(AbortSignal)));
    });

    // Un refus lié à la CIBLE laisse le mode armé : on réessaie ailleurs sans réarmer. Où le motif se
    // lit (fiche, toast) est une question de placement, prouvée par capture, pas ici.
    it("cible verrouillée concurremment → 422 target_locked pendant l'essai : modale fermée, aucun move réel, mode cible ARMÉ", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      // La cible n'était pas verrouillée en cache (donc cliquable) mais l'est côté serveur : le
      // verrou (D3) est tranché AVANT le moteur, donc l'ESSAI lui-même échoue.
      vi.mocked(moveSlot).mockRejectedValue(new TargetLockedError("Ce créneau est verrouillé — déverrouillez-le d'abord."));
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);

      await vi.waitFor(() => expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(1));
      await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
      // Seul l'essai est parti : aucun move réel.
      expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(1);
      expect(vi.mocked(moveSlot).mock.calls[0][1]).toMatchObject({ dryRun: true });
      expect(screen.getByRole("button", { name: /Choisir la case cible/ })).toBeInTheDocument();
    });

    // P4-474 — ce que devient le mode « Choisir la case cible » après un refus codé d'un déplacement.
    describe("mode cible après un refus codé", () => {
      const moveToEmptyCase = async (user: ReturnType<typeof userEvent.setup>, refusal: Error): Promise<void> => {
        vi.mocked(moveSlot).mockRejectedValue(refusal);
        renderWithProviders(<PlanningPage />);
        await armMoveFrom(user, "U11");
        await user.click(await screen.findByRole("button", { name: /Placer ici/ }));
        await vi.waitFor(() => expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(1));
      };

      it("refus lié à la cible (jour déjà pris) : le mode reste armé pour choisir une autre case", async () => {
        const user = userEvent.setup();
        await moveToEmptyCase(user, new SlotEditError("team_already_trains_that_day", "U11 s'entraîne déjà le mardi : une seule séance par jour."));

        expect(screen.getByRole("button", { name: /Choisir la case cible/ })).toBeInTheDocument();
        expect(screen.getAllByRole("button", { name: /Placer ici/ }).length).toBeGreaterThan(0);
      });

      it("séance tenue par une réservation (source_reserved) : aucune autre case n'y changera rien, le mode se désarme", async () => {
        const user = userEvent.setup();
        await moveToEmptyCase(user, new SlotEditError("source_reserved", "U11 tient ce créneau par une réservation de gymnase : il ne se déplace pas depuis le planning."));

        await waitFor(() => expect(screen.queryByRole("button", { name: /Choisir la case cible/ })).not.toBeInTheDocument());
        expect(screen.queryAllByRole("button", { name: /Placer ici/ })).toHaveLength(0);
      });

      it("version plus chargée (409 not_loaded_version) : le motif reste un seul toast, hors de la page, et le mode se désarme", async () => {
        const user = userEvent.setup();
        const motive = "Chargez cette version pour la modifier.";
        await moveToEmptyCase(user, new SlotEditError("not_loaded_version", motive));

        await waitFor(() => expect(screen.queryByRole("button", { name: /Choisir la case cible/ })).not.toBeInTheDocument());
        expect(useToastStore.getState().toasts.filter((t) => "error" === t.variant && motive === t.message)).toHaveLength(1);
        expect(screen.queryByText(motive)).not.toBeInTheDocument();
      });
    });

    it("bandeau dérive → arme le PLACEMENT → clic case vide → placeSlot pour l'équipe", async () => {
      const user = userEvent.setup();
      // U11 attend 2 séances, n'en a qu'une (slot-1) → dérive de 1.
      vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
      vi.mocked(placeSlot).mockResolvedValue({ valid: true, slotId: "n", compromises: [] });
      renderWithProviders(<PlanningPage />);

      const banner = await screen.findByRole("region", { name: /séances à replacer/i });
      // Un seul bouton dans le bandeau (U11) — il libelle « U11 · 1 séance à replacer ».
      const driftButton = within(banner).getByRole("button");
      expect(driftButton).toHaveTextContent(/U11 .* à replacer/);
      await user.click(driftButton);
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

      await vi.waitFor(() => expect(vi.mocked(placeSlot)).toHaveBeenCalledWith(SID, { teamId: "team-1", dayOfWeek: 2, startTime: "19:00", venueId: "venue-1" }, expect.any(AbortSignal)));
    });

    it("P2-44 comblement : une version de PÉRIODE à la dérive offre « Combler automatiquement » → fillSchedule sur SA version", async () => {
      const user = userEvent.setup();
      vi.mocked(listSchedules).mockResolvedValue([
        { id: SID, name: "Reprise été V1", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
      ]);
      plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Reprise d'été", startDate: "2026-08-17", calendarEntryId: "e-ete", chosenScheduleId: null }];
      // U11 attend 2 séances, n'en a qu'une (slot-1) → 1 à replacer : le prédicat SERVI de la dérive.
      vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
      vi.mocked(fillSchedule).mockResolvedValue({ id: "sched-fill" });
      usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
      renderWithProviders(<PlanningPage />);

      await screen.findByText("U11"); // la grille a chargé (séance placée) — ancre stable
      const fillButton = await screen.findByRole("button", { name: /Combler automatiquement/i });
      await user.click(fillButton);

      await vi.waitFor(() => expect(vi.mocked(fillSchedule)).toHaveBeenCalledWith(SID));
    });

    it("P2-44 : « Combler automatiquement » n'apparaît PAS sur le socle (saison), même à la dérive", async () => {
      // Socle par défaut (SEASON) : U11 attend 2, n'en a qu'une → le bandeau dérive s'affiche, mais
      // le comblement est un geste de PÉRIODE — jamais offert sur la saison (qui se régénère).
      vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
      renderWithProviders(<PlanningPage />);

      await screen.findByRole("region", { name: /séances à replacer/i });
      expect(screen.queryByRole("button", { name: /Combler automatiquement/i })).not.toBeInTheDocument();
    });

    it("P2-44 : sans séance à replacer, une version de période n'offre PAS le comblement", async () => {
      vi.mocked(listSchedules).mockResolvedValue([
        { id: SID, name: "Reprise été V1", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
      ]);
      plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Reprise d'été", startDate: "2026-08-17", calendarEntryId: "e-ete", chosenScheduleId: null }];
      // U11 attend 1 séance et l'a (slot-1 par défaut) → aucune à replacer → rien à combler.
      vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 }]);
      usePlanningStore.setState({ selectedScheduleId: SID });
      renderWithProviders(<PlanningPage />);

      // L'en-tête porte le nom du PLAN de période affiché : ancrage stable que l'écran a chargé.
      await screen.findByRole("heading", { name: "Reprise d'été" });
      expect(screen.queryByRole("button", { name: /Combler automatiquement/i })).not.toBeInTheDocument();
    });

    it("le bandeau dérive n'apparaît PAS hors planning COMPLETED", async () => {
      // Même sous-dotation (attendu 2, placé 1), mais la génération a ÉCHOUÉ → pas de dérive.
      vi.mocked(listSchedules).mockResolvedValue([
        { id: SID, name: "Planning A", status: "FAILED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
      ]);
      vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
      vi.mocked(getSlots).mockResolvedValue([]);
      renderWithProviders(<PlanningPage />);

      expect(await screen.findByText(PLANNING_TEXTS.generationFailed)).toBeInTheDocument();
      expect(screen.queryByRole("region", { name: /séances à replacer/i })).not.toBeInTheDocument();
    });

    it("undo d'un move simple = move inverse (position d'origine)", async () => {
      const user = userEvent.setup();
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, compromises: [] });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

      // Le bouton d'annulation apparaît après un geste réussi.
      const undoButton = await screen.findByRole("button", { name: /Annuler le dernier geste/ });
      await user.click(undoButton);

      // Le 2e appel remet slot-1 à SA position d'origine (lundi 18:00, venue-1).
      await vi.waitFor(() => expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(2));
      expect(vi.mocked(moveSlot).mock.calls[1]).toEqual(["slot-1", { dayOfWeek: 1, startTime: "18:00", venueId: "venue-1" }, expect.any(AbortSignal)]);
    });

    it("undo d'une éviction : move inverse PUIS replacement ; échec partiel = message honnête", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      // 1er move = ESSAI (dryRun, porte `evicted`) ; 2e = move réel d'éviction ; 3e = inverse (undo).
      vi.mocked(moveSlot)
        .mockResolvedValueOnce({ valid: true, dryRun: true, compromises: [], evicted: evictedBlock })
        .mockResolvedValueOnce({ valid: true, compromises: [], evicted: evictedBlock })
        .mockResolvedValueOnce({ valid: true, compromises: [] });
      // Le replacement de l'évincée ÉCHOUE → échec partiel.
      vi.mocked(placeSlot).mockRejectedValue(new MoveRejectedError([{ rule: "coach_double_booking", message: "conflit." }]));
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);
      await user.click(await within(await screen.findByRole("dialog")).findByRole("button", { name: /Déplacer et évincer/ }));

      await user.click(await screen.findByRole("button", { name: /Annuler le dernier geste/ }));

      // Inverse tenté, replacement tenté, et le message dit la vérité : la source est revenue,
      // l'évincée reste à replacer.
      await vi.waitFor(() => expect(vi.mocked(placeSlot)).toHaveBeenCalledWith(SID, { teamId: "team-2", dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", durationMinutes: 90 }, expect.any(AbortSignal)));
      await vi.waitFor(() => expect(useToastStore.getState().toasts.some((t) => "error" === t.variant && /U11 est revenue/.test(t.message) && /U13 reste à replacer/.test(t.message))).toBe(true));
    });
  });

  // P4-119 (d) — le mode cible (déplacer/placer) SUIT son ancre : le panneau du créneau source
  // pour un déplacement, l'entrée de dérive pour un placement. Fermer le panneau, changer de vue
  // ou de version = geste ANNULÉ. Avant ce correctif, l'armement survivait à son panneau et chaque
  // clic devenait une nouvelle tentative de déplacement — l'utilisateur piégé (fondateur 2026-08-19).
  describe("P4-119 : le mode cible suit son ancre", () => {
    const OTHER = "22222222-2222-2222-2222-222222222222";

    beforeEach(() => {
      useToastStore.setState({ toasts: [] });
      vi.mocked(moveSlot).mockReset();
      vi.mocked(placeSlot).mockReset();
      // Repartir d'une vue et d'une sélection neutres (le store persiste `viewMode`).
      usePlanningStore.setState({ viewMode: "gymnase", selectedScheduleId: null, selectedSlotId: null });
    });

    async function armMove(user: ReturnType<typeof userEvent.setup>): Promise<void> {
      await user.click(await screen.findByText("U11"));
      await user.click(screen.getByRole("button", { name: /Déplacer/ }));
      // Armé : le bouton bascule et les fenêtres vides deviennent des cibles « Placer ici »
      // (rendu STRICTEMENT gouverné par l'état armé — cf. WeekGrid `targetActive`).
      expect(await screen.findByRole("button", { name: /Choisir la case cible/ })).toBeInTheDocument();
      expect(await screen.findByRole("button", { name: /Placer ici/ })).toBeInTheDocument();
    }

    it("fermer le panneau du créneau source ANNULE le déplacement", async () => {
      const user = userEvent.setup();
      renderWithProviders(<PlanningPage />);
      await armMove(user);
      await user.click(screen.getByRole("button", { name: "Fermer" }));
      // Désarmé : plus AUCUNE cible « Placer ici », donc aucune tentative possible au clic suivant.
      await waitFor(() => expect(screen.queryByRole("button", { name: /Placer ici/ })).not.toBeInTheDocument());
      expect(vi.mocked(moveSlot)).not.toHaveBeenCalled();
    });

    it("changer de vue ANNULE le déplacement", async () => {
      const user = userEvent.setup();
      renderWithProviders(<PlanningPage />);
      await armMove(user);
      await user.click(screen.getByRole("button", { name: "Par équipe" }));
      await user.click(screen.getByRole("button", { name: "Par gymnase" }));
      await waitFor(() => expect(screen.queryByRole("button", { name: /Placer ici/ })).not.toBeInTheDocument());
      expect(vi.mocked(moveSlot)).not.toHaveBeenCalled();
    });

    it("changer de version ANNULE le déplacement", async () => {
      const user = userEvent.setup();
      vi.mocked(listSchedules).mockResolvedValue([
        { id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
        { id: OTHER, name: "Planning B", status: "COMPLETED", score: 9100, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
      ]);
      usePlanningStore.setState({ selectedScheduleId: SID });
      renderWithProviders(<PlanningPage />);
      await armMove(user);
      usePlanningStore.setState({ selectedScheduleId: OTHER });
      await waitFor(() => expect(screen.queryByRole("button", { name: /Placer ici/ })).not.toBeInTheDocument());
      expect(vi.mocked(moveSlot)).not.toHaveBeenCalled();
    });

    it("Échap ANNULE le déplacement (a11y — le raccourci existant est préservé)", async () => {
      const user = userEvent.setup();
      renderWithProviders(<PlanningPage />);
      await armMove(user);
      await user.keyboard("{Escape}");
      await waitFor(() => expect(screen.queryByRole("button", { name: /Placer ici/ })).not.toBeInTheDocument());
      expect(vi.mocked(moveSlot)).not.toHaveBeenCalled();
    });

    it("changer de version ANNULE le placement d'une équipe à la dérive", async () => {
      const user = userEvent.setup();
      // U11 attend 2 séances, n'en a qu'une → dérive : le bandeau « séances à replacer » l'affiche.
      vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
      vi.mocked(listSchedules).mockResolvedValue([
        { id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
        { id: OTHER, name: "Planning B", status: "COMPLETED", score: 9100, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
      ]);
      usePlanningStore.setState({ selectedScheduleId: SID });
      renderWithProviders(<PlanningPage />);
      const banner = await screen.findByRole("region", { name: /séances à replacer/i });
      await user.click(within(banner).getByRole("button"));
      // Armé : les fenêtres vides deviennent des cibles « Placer ici ».
      expect(await screen.findByRole("button", { name: /Placer ici/ })).toBeInTheDocument();
      usePlanningStore.setState({ selectedScheduleId: OTHER });
      await waitFor(() => expect(screen.queryByRole("button", { name: /Placer ici/ })).not.toBeInTheDocument());
      expect(vi.mocked(placeSlot)).not.toHaveBeenCalled();
    });

    it("changer de vue ANNULE le placement d'une équipe à la dérive", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
      renderWithProviders(<PlanningPage />);
      const banner = await screen.findByRole("region", { name: /séances à replacer/i });
      await user.click(within(banner).getByRole("button"));
      expect(await screen.findByRole("button", { name: /Placer ici/ })).toBeInTheDocument();
      await user.click(screen.getByRole("button", { name: "Par équipe" }));
      await user.click(screen.getByRole("button", { name: "Par gymnase" }));
      await waitFor(() => expect(screen.queryByRole("button", { name: /Placer ici/ })).not.toBeInTheDocument());
      expect(vi.mocked(placeSlot)).not.toHaveBeenCalled();
    });
  });

  // P4-119 (b) — l'abandon/timeout CÔTÉ CLIENT (le front raccroche avant la réponse serveur) ne
  // doit JAMAIS s'afficher « le moteur est indisponible » : c'est un mensonge (le moteur répondait
  // `valid` une seconde après le raccroché, nginx 499). On NOMME l'interruption. « Indisponible »
  // reste réservé à une vraie panne réseau/5xx du backend.
  describe("P4-119 : abandon client ≠ moteur indisponible (message honnête)", () => {
    const twoTeams = [
      { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
      { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
    ];
    const twoSlots = [
      { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
      { id: "slot-2", scheduleId: SID, teamId: "team-2", venueId: "venue-1", coachId: null, dayOfWeek: 3, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
    ];

    beforeEach(() => {
      useToastStore.setState({ toasts: [] });
      vi.mocked(moveSlot).mockReset();
      vi.mocked(placeSlot).mockReset();
    });

    async function armMoveFrom(user: ReturnType<typeof userEvent.setup>, label: string): Promise<void> {
      await user.click(await screen.findByText(label));
      await user.click(screen.getByRole("button", { name: /Déplacer/ }));
    }

    it("essai (case occupée) INTERROMPU côté client → la modale NOMME l'interruption, jamais « indisponible »", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      vi.mocked(moveSlot).mockRejectedValueOnce(new EngineVerificationInterruptedError());
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);

      const dialog = await screen.findByRole("dialog");
      expect(await within(dialog).findByText(/interrompue avant la réponse/i)).toBeInTheDocument();
      // Le mensonge d'origine ne doit PLUS apparaître. Motif sans le sujet (« moteur » devient « le
      // système », UXS-17) : la négation mord quel que soit le mot employé.
      expect(within(dialog).queryByText(/est indisponible/i)).not.toBeInTheDocument();
      // Rien n'est tranché : ni oui (pas d'éviction), et [Réessayer] reste offert.
      expect(await within(dialog).findByRole("button", { name: /Réessayer/ })).toBeInTheDocument();
      expect(within(dialog).queryByRole("button", { name: /Déplacer et évincer/ })).not.toBeInTheDocument();
    });

    it("déplacement (case vide) INTERROMPU côté client → le panneau NOMME l'interruption, jamais « indisponible »", async () => {
      const user = userEvent.setup();
      vi.mocked(moveSlot).mockRejectedValueOnce(new EngineVerificationInterruptedError());
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

      // Le panneau du créneau source (toujours ouvert) porte le verdict : interruption NOMMÉE.
      expect(await screen.findByText(/interrompue avant la réponse/i)).toBeInTheDocument();
      expect(screen.queryByText(/est indisponible/i)).not.toBeInTheDocument();
    });

    it("placement d'une équipe à la dérive INTERROMPU côté client → toast « interrompue », jamais « indisponible »", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
      vi.mocked(placeSlot).mockRejectedValueOnce(new EngineVerificationInterruptedError());
      renderWithProviders(<PlanningPage />);
      const banner = await screen.findByRole("region", { name: /séances à replacer/i });
      await user.click(within(banner).getByRole("button"));
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

      await waitFor(() => expect(useToastStore.getState().toasts.some((t) => /interrompue avant la réponse/i.test(t.message))).toBe(true));
      expect(useToastStore.getState().toasts.every((t) => !/indisponible/i.test(t.message))).toBe(true);
    });
  });

  // P2-32 — l'essai (dry-run) qui remplit la modale d'éviction, et les compromis nommés
  // affichés après un geste ÉCRIT accepté (toast suffixé + bandeau dismissible).
  describe("P2-32 : compromis nommés + essai (dry-run)", () => {
    const twoTeams = [
      { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
      { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
    ];
    const twoSlots = [
      { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
      { id: "slot-2", scheduleId: SID, teamId: "team-2", venueId: "venue-1", coachId: null, dayOfWeek: 3, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
    ];
    const evictedBlock = { slotId: "slot-2", teamId: "team-2", dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", durationMinutes: 90 };
    const brokenGained = [
      { family: "coach_rest", effect: "broken" as const, message: "le coach Martin enchaîne deux séances." },
      { family: "venue_pref", effect: "gained" as const, message: "les U11 retrouvent leur gymnase habituel." },
    ];

    beforeEach(() => {
      useToastStore.setState({ toasts: [] });
      vi.mocked(moveSlot).mockReset();
      vi.mocked(placeSlot).mockReset();
    });

    async function armMoveFrom(user: ReturnType<typeof userEvent.setup>, label: string): Promise<void> {
      await user.click(await screen.findByText(label));
      await user.click(screen.getByRole("button", { name: /Déplacer/ }));
    }

    it("clic occupé → la modale s'ouvre en VÉRIFICATION pendant l'essai (pas de bouton confirmer)", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      let resolveDry: (v: unknown) => void = () => {};
      vi.mocked(moveSlot).mockReturnValueOnce(new Promise((r) => (resolveDry = r)) as never);
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);

      const dialog = await screen.findByRole("dialog");
      expect(within(dialog).getByText(/Vérification/)).toBeInTheDocument();
      expect(within(dialog).queryByRole("button", { name: /Déplacer et évincer/ })).not.toBeInTheDocument();

      resolveDry({ valid: true, dryRun: true, compromises: [], evicted: evictedBlock });
      await within(dialog).findByRole("button", { name: /Déplacer et évincer/ });
    });

    it("clic occupé → essai accepté LISTE les compromis → confirmer déclenche le move RÉEL sans dryRun", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      vi.mocked(moveSlot)
        .mockResolvedValueOnce({ valid: true, dryRun: true, compromises: brokenGained, evicted: evictedBlock })
        .mockResolvedValueOnce({ valid: true, compromises: brokenGained, evicted: evictedBlock });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);

      // L'essai part AUSSITÔT, en dryRun.
      await vi.waitFor(() =>
        expect(vi.mocked(moveSlot)).toHaveBeenCalledWith("slot-1", { dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", evictSlotId: "slot-2", dryRun: true }, expect.any(AbortSignal)),
      );
      const dialog = await screen.findByRole("dialog");
      // Les compromis nommés s'affichent dans la modale (cassé ET rétabli).
      expect(await within(dialog).findByText(/le coach Martin enchaîne deux séances/)).toBeInTheDocument();
      expect(within(dialog).getByText(/les U11 retrouvent leur gymnase habituel/)).toBeInTheDocument();
      // Rien d'écrit tant qu'on n'a pas confirmé : un seul appel (l'essai).
      expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(1);

      await user.click(within(dialog).getByRole("button", { name: /Déplacer et évincer/ }));
      // Le move RÉEL part, SANS dryRun.
      await vi.waitFor(() =>
        expect(vi.mocked(moveSlot)).toHaveBeenCalledWith("slot-1", { dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", evictSlotId: "slot-2" }, expect.any(AbortSignal)),
      );
    });

    it("essai accepté SANS compromis → la modale le dit (« Aucun compromis détecté. »)", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, dryRun: true, compromises: [], evicted: evictedBlock });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);

      const dialog = await screen.findByRole("dialog");
      expect(await within(dialog).findByText(/Aucun compromis détecté/)).toBeInTheDocument();
    });

    it("essai REFUSÉ (200 valid:false) → modale de refus SANS bouton confirmer, mode cible ARMÉ", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      vi.mocked(moveSlot).mockResolvedValueOnce({
        valid: false,
        dryRun: true,
        violations: [{ rule: "coach_double_booking", message: "le coach Dupont a déjà les U13 à 18h.", conflictingTeamId: "team-2" }],
        compromises: [],
      });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);

      const dialog = await screen.findByRole("dialog");
      expect(await within(dialog).findByText(/le coach Dupont a déjà les U13/)).toBeInTheDocument();
      // Un refus n'a rien à confirmer.
      expect(within(dialog).queryByRole("button", { name: /Déplacer et évincer/ })).not.toBeInTheDocument();
      // Aucun move réel.
      expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(1);

      await user.click(within(dialog).getByRole("button", { name: /Fermer/ }));
      // Le mode reste armé pour réessayer ailleurs.
      expect(screen.getByRole("button", { name: /Choisir la case cible/ })).toBeInTheDocument();
    });

    it("timeout moteur pendant l'essai → la modale RESTE ouverte et NOMME l'échec (pas un numéro nu), avec Réessayer", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      // Le moteur a été trop lent : le geste était peut-être légal, mais le backend a abandonné.
      vi.mocked(moveSlot).mockRejectedValueOnce(new EngineTimeoutError("Le moteur n'a pas répondu à temps — réessayez."));
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);

      // La modale NE se ferme PAS : elle dit ce qui s'est passé (demande fondateur).
      const dialog = await screen.findByRole("dialog");
      expect(await within(dialog).findByRole("button", { name: /Réessayer/ })).toBeInTheDocument();
      // Le message NOMME la cause (pas un numéro nu) — phrase unique au corps, pas au titre.
      expect(within(dialog).getByText(/n'a pas répondu à temps/i)).toBeInTheDocument();
      // Un échec n'est ni un « oui » (pas de [Déplacer et évincer]) ni un refus métier.
      expect(within(dialog).queryByRole("button", { name: /Déplacer et évincer/ })).not.toBeInTheDocument();
    });

    it("Réessayer depuis l'état d'échec REJOUE l'essai sur la MÊME cible → verdict rendu", async () => {
      const user = userEvent.setup();
      vi.mocked(listTeams).mockResolvedValue(twoTeams);
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
      // 1er essai : timeout ; 2e essai (Réessayer) : accepté.
      vi.mocked(moveSlot)
        .mockRejectedValueOnce(new EngineTimeoutError("Le moteur n'a pas répondu à temps — réessayez."))
        .mockResolvedValueOnce({ valid: true, dryRun: true, compromises: [], evicted: evictedBlock });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await takePlaceOnU13(user);

      const dialog = await screen.findByRole("dialog");
      await user.click(await within(dialog).findByRole("button", { name: /Réessayer/ }));

      // Le second essai porte le MÊME dryRun sur la MÊME cible, et le verdict s'affiche.
      await within(dialog).findByRole("button", { name: /Déplacer et évincer/ });
      expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(2);
      expect(vi.mocked(moveSlot).mock.calls[1]).toEqual(["slot-1", { dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", evictSlotId: "slot-2", dryRun: true }, expect.any(AbortSignal)]);
    });

    it("case VIDE → AUCUN essai : moveSlot appelé une seule fois, SANS dryRun (D-8)", async () => {
      const user = userEvent.setup();
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, compromises: [] });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

      await vi.waitFor(() => expect(vi.mocked(moveSlot)).toHaveBeenCalledTimes(1));
      expect(vi.mocked(moveSlot).mock.calls[0][1]).not.toHaveProperty("dryRun");
    });

    it("geste écrit accepté avec compromis → toast suffixé « — N compromis » + bandeau nommé", async () => {
      const user = userEvent.setup();
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, compromises: brokenGained });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

      await vi.waitFor(() => expect(useToastStore.getState().toasts.some((t) => "success" === t.variant && /2 compromis/.test(t.message))).toBe(true));
      expect(await screen.findByText(/le coach Martin enchaîne deux séances/)).toBeInTheDocument();
      expect(screen.getByText(/les U11 retrouvent leur gymnase habituel/)).toBeInTheDocument();
    });

    it("geste écrit accepté SANS compromis → toast simple, PAS de bandeau", async () => {
      const user = userEvent.setup();
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, compromises: [] });
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

      await vi.waitFor(() => expect(useToastStore.getState().toasts.some((t) => "success" === t.variant)).toBe(true));
      const success = useToastStore.getState().toasts.find((t) => "success" === t.variant);
      expect(success?.message).not.toMatch(/compromis/);
      expect(screen.queryByText(/compromis/i)).not.toBeInTheDocument();
    });

    it("le bandeau de compromis est purgé au changement de version", async () => {
      const user = userEvent.setup();
      const OTHER = "22222222-2222-2222-2222-222222222222";
      vi.mocked(listSchedules).mockResolvedValue([
        { id: SID, name: "Planning A", status: "COMPLETED", score: 9051, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
        { id: OTHER, name: "Planning B", status: "COMPLETED", score: 9100, createdAt: "2026-01-02T00:00:00Z", updatedAt: "2026-01-02T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan" },
      ]);
      vi.mocked(moveSlot).mockResolvedValue({ valid: true, compromises: brokenGained });
      usePlanningStore.setState({ selectedScheduleId: SID }); // partir de la version A, sans ambiguïté
      renderWithProviders(<PlanningPage />);
      await armMoveFrom(user, "U11");
      await user.click(await screen.findByRole("button", { name: /Placer ici/ }));
      expect(await screen.findByText(/le coach Martin enchaîne deux séances/)).toBeInTheDocument();

      // Changer de version affichée purge tout état éphémère de retouche, bandeau compris.
      usePlanningStore.setState({ selectedScheduleId: OTHER });
      await vi.waitFor(() => expect(screen.queryByText(/le coach Martin enchaîne deux séances/)).not.toBeInTheDocument());
    });
  });

  // PR 3 — « Verrous lisibles » : compteur + panneau latéral des verrous MANUELS, et la
  // lentille (surbrillance de la grille par origine de verrou).
  describe("verrous lisibles : panneau + lentille", () => {
    beforeEach(() => {
      vi.mocked(listTeams).mockResolvedValue([
        { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
        { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
      ]);
      // Un verrou MANUEL, une RÉSERVATION : seul le MANUEL doit compter et peupler le panneau.
      vi.mocked(getSlots).mockResolvedValue([
        { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "HARD", lockOrigin: "MANUAL", sharedTrainingBlockId: null },
        { id: "slot-2", scheduleId: SID, teamId: "team-2", venueId: "venue-1", coachId: null, dayOfWeek: 2, startTime: "18:00:00", durationMinutes: 90, lockLevel: "HARD", lockOrigin: "RESERVATION", sharedTrainingBlockId: null },
      ]);
    });

    it("compte les seuls MANUAL, ouvre le panneau qui liste le créneau, et se ferme proprement", async () => {
      const user = userEvent.setup();
      renderWithProviders(<PlanningPage />);
      await screen.findByText("U11");

      // Compteur = 1 (le MANUEL seul ; la RÉSERVATION ne compte pas).
      const counter = screen.getByRole("button", { name: /verrous manuels \(1\)/i });
      await user.click(counter);

      // Le panneau liste l'équipe du verrou manuel (U11), pas celle de la réservation (U13).
      const panel = await screen.findByRole("region", { name: /verrous manuels/i });
      expect(within(panel).getByText("U11")).toBeInTheDocument();
      expect(within(panel).queryByText("U13")).not.toBeInTheDocument();

      // Repli propre (même affordance que Diagnostics) : le panneau disparaît,
      // le bouton de la barre revient.
      await user.click(within(panel).getByRole("button", { name: /réduire les verrous manuels/i }));
      expect(screen.queryByRole("region", { name: /verrous manuels/i })).not.toBeInTheDocument();
      expect(screen.getByRole("button", { name: /verrous manuels \(1\)/i })).toBeInTheDocument();
    });

    it("la lentille s'active depuis le panneau, colore la grille, et s'éteint à la fermeture", async () => {
      const user = userEvent.setup();
      const { container } = renderWithProviders(<PlanningPage />);
      await screen.findByText("U11");

      await user.click(screen.getByRole("button", { name: /verrous manuels \(1\)/i }));
      const panel = await screen.findByRole("region", { name: /verrous manuels/i });

      // Avant activation : aucune surbrillance de lentille.
      expect(container.querySelector('[data-lens="MANUAL"]')).toBeNull();

      await user.click(within(panel).getByRole("button", { name: /voir sur la grille/i }));
      // La grille distingue le MANUEL et la RÉSERVATION.
      await vi.waitFor(() => expect(container.querySelector('[data-lens="MANUAL"]')).not.toBeNull());
      expect(container.querySelector('[data-lens="RESERVATION"]')).not.toBeNull();

      // Replier le panneau coupe la lentille — pas d'état fantôme.
      await user.click(within(panel).getByRole("button", { name: /réduire les verrous manuels/i }));
      await vi.waitFor(() => expect(container.querySelector('[data-lens="MANUAL"]')).toBeNull());
    });
  });
});

// bug fondateur 2026-08-19 — l'écran EMBARQUÉ (étape Génération) d'une adaptation de période
// affichait le plan de SAISON (titre, badge « principal », versions de saison) au lieu de la
// période : `pickLandingScheduleId` retombait sur le socle, et une sélection laissée par un
// autre écran survivait. La PORTÉE (`scopePlanId`) corrige cela : l'écran ne connaît QUE les
// versions de ce plan, y atterrit, en tire titre/toolbar, et ne retombe JAMAIS sur la saison.
describe("PlanningPage — portée période (embedded + scopePlanId)", () => {
  const seasonV = (id: string, over: Partial<Schedule> = {}): Schedule => ({ id, name: "Planning A", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", ...over });
  const overlayV = (id: string, createdAt: string, over: Partial<Schedule> = {}): Schedule => ({ id, name: "Ajustement", status: "COMPLETED", score: null, createdAt, updatedAt: createdAt, planType: "CLOSURE", schedulePlanId: "ete-plan", ...over });
  const etePlan: SchedulePlan = { id: "ete-plan", type: "CLOSURE", name: "Ajustement gymnase", startDate: "2026-09-07", calendarEntryId: "e-ete", chosenScheduleId: null };

  it("une sélection de SAISON périmée dans le planningStore ne survit PAS — atterrit dans la période, titre = période, sans badge « saison »", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("season-v1"),
      overlayV("ov-1", "2026-09-10T00:00:00Z"),
      overlayV("ov-2", "2026-09-11T00:00:00Z"),
    ]);
    plansState.plans = [etePlan];
    // Sélection de saison laissée par un autre écran (le cœur du bug).
    usePlanningStore.setState({ selectedScheduleId: "season-v1" });
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);

    // Le titre est celui de la PÉRIODE, jamais « Planning A » (la saison)…
    expect(await screen.findByRole("heading", { name: "Ajustement gymnase" })).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Planning A" })).not.toBeInTheDocument();
    // …le badge « saison » (réservé au socle) ne peut pas apparaître…
    expect(screen.queryByText(PLANNING_TEXTS.seasonPlanBadge)).not.toBeInTheDocument();
    // …et la sélection périmée a bien été remplacée par une version DE LA PÉRIODE.
    await waitFor(() => expect(["ov-1", "ov-2"]).toContain(usePlanningStore.getState().selectedScheduleId));
  });

  it("les 2 versions COMPLETED de la période sont listées (V1, V2), la plus récente affichée, et AUCUNE version de saison", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("season-v1"),
      overlayV("ov-1", "2026-09-10T00:00:00Z"),
      overlayV("ov-2", "2026-09-11T00:00:00Z"),
    ]);
    plansState.plans = [etePlan];
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);

    const select = await screen.findByRole("combobox", { name: /version du planning/i });
    // Deux versions, celles de la période — pas la version de saison (3e schedule).
    const options = within(select).getAllByRole("option");
    expect(options).toHaveLength(2);
    expect(options.map((o) => o.textContent)).toEqual([expect.stringMatching(/^V1 — /), expect.stringMatching(/^V2 — /)]);
    // La plus récente (ov-2) est affichée par défaut.
    await waitFor(() => expect(select).toHaveValue("ov-2"));
  });

  it("plan de période SANS version : état vide EXPLICITE, jamais une version de saison", async () => {
    // La période n'a aucune version ; la saison en a une (le repli fautif d'avant).
    vi.mocked(listSchedules).mockResolvedValue([seasonV("season-v1")]);
    plansState.plans = [etePlan];
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);

    expect(await screen.findByText(/Aucune version pour cette période/i)).toBeInTheDocument();
    // Ni la grille de saison, ni son titre.
    expect(screen.queryByText("U11")).not.toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Planning A" })).not.toBeInTheDocument();
  });
});

// Règle ARBITRÉE fondateur (2026-08-19) : l'écran EMBARQUÉ de l'étape Génération atterrit sur la
// version la plus RÉCENTE du plan en portée (en vol comprise) — le gestionnaire doit revoir la
// génération qu'il vient de lancer. Le POINTEUR ne l'emporte que sur `/planning` autonome et au
// cockpit (non embarqué). Le seed BCCL (V1 transcrite POINTÉE) rendait le bug visible : toute
// retombée « pointeur d'abord » ramenait la V1, jamais la V2 fraîche.
describe("PlanningPage — atterrissage EMBARQUÉ = version la plus récente, pas le pointeur", () => {
  const seasonV = (id: string, createdAt: string, over: Partial<Schedule> = {}): Schedule => ({ id, name: "Planning A", status: "COMPLETED", score: null, createdAt, updatedAt: createdAt, planType: "SEASON", schedulePlanId: "season-plan", ...over });
  const overlayV = (id: string, createdAt: string, over: Partial<Schedule> = {}): Schedule => ({ id, name: "Ajustement", status: "COMPLETED", score: null, createdAt, updatedAt: createdAt, planType: "CLOSURE", schedulePlanId: "ete-plan", ...over });
  const etePlan: SchedulePlan = { id: "ete-plan", type: "CLOSURE", name: "Ajustement gymnase", startDate: "2026-09-07", calendarEntryId: "e-ete", chosenScheduleId: null };

  it("SAISON embarquée : une V1 POINTÉE plus ancienne cède la place à la V2 plus récente", async () => {
    // RED avant le fix : l'embarqué saison atterrissait via `pickLandingScheduleId` (pointeur
    // d'abord) → la V1 `isChosen`. La génération fraîche ne s'affichait jamais.
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("s-v1", "2026-01-01T00:00:00Z", { isChosen: true }),
      seasonV("s-v2", "2026-02-01T00:00:00Z"),
    ]);
    renderWithProviders(<PlanningPage embedded />);

    await waitFor(() => expect(usePlanningStore.getState().selectedScheduleId).toBe("s-v2"));
  });

  it("PÉRIODE embarquée : une version POINTÉE plus ancienne cède la place à la plus récente", async () => {
    // RED avant le fix : la portée atterrissait via `planRepresentative` (pointeur d'abord) → ov-1.
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("s-v1", "2026-01-01T00:00:00Z"),
      overlayV("ov-1", "2026-09-10T00:00:00Z", { isChosen: true }),
      overlayV("ov-2", "2026-09-11T00:00:00Z"),
    ]);
    plansState.plans = [etePlan];
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);

    await waitFor(() => expect(usePlanningStore.getState().selectedScheduleId).toBe("ov-2"));
  });

  it("NON embarqué (`/planning` autonome) : le POINTEUR gagne — comportement inchangé (frontière NR)", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("s-v1", "2026-01-01T00:00:00Z", { isChosen: true }),
      seasonV("s-v2", "2026-02-01T00:00:00Z"),
    ]);
    renderWithProviders(<PlanningPage />);

    await waitFor(() => expect(usePlanningStore.getState().selectedScheduleId).toBe("s-v1"));
  });
});

/**
 * P2-44 (PR-2) — surfaçage de la transcription depuis le socle. Sur l'écran de génération d'une
 * période (embarqué + porté), la liste « à replacer » SERVIE par la route s'affiche (le front ne
 * redérive rien), un bouton ouvre la comparaison avec le socle, et les vides sont mis en évidence.
 */
describe("PlanningPage — transcription depuis le socle (P2-44)", () => {
  const seasonV: Schedule = { id: "season-v1", name: "Planning A", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true };
  const overlayV: Schedule = { id: "ov-1", name: "Toussaint", status: "COMPLETED", score: null, createdAt: "2026-09-10T00:00:00Z", updatedAt: "2026-09-10T00:00:00Z", planType: "CLOSURE", schedulePlanId: "ete-plan" };
  const toReplace = [{ teamId: "team-1", dayOfWeek: 3, startTime: "18:00:00", venueId: "venue-1", reason: "venue_closed" }];

  beforeEach(() => {
    vi.mocked(listSchedules).mockResolvedValue([seasonV, overlayV]);
  });

  it("affiche le panneau « à replacer » (équipe, gymnase, RAISON en clair) servi par la route", async () => {
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" toReplace={toReplace} />);

    const region = await screen.findByRole("region", { name: /non reprises/i });
    expect(within(region).getByText("U11")).toBeInTheDocument();
    expect(within(region).getByText(/Gymnase Alpha/)).toBeInTheDocument();
    expect(within(region).getByText("Fermeture du gymnase")).toBeInTheDocument();
  });

  it("« Comparer avec la saison » ouvre une modale de consultation du socle", async () => {
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" toReplace={toReplace} />);

    const btn = await screen.findByRole("button", { name: /Comparer avec la saison/i });
    await userEvent.click(btn);
    expect(await screen.findByRole("dialog", { name: /saison/i })).toBeInTheDocument();
  });

  it("hors écran de génération de période (page autonome) : ni panneau ni bouton de comparaison", async () => {
    vi.mocked(listSchedules).mockResolvedValue([seasonV]);
    renderWithProviders(<PlanningPage />);

    await screen.findByText("Planning A");
    expect(screen.queryByRole("region", { name: /non reprises/i })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Comparer avec la saison/i })).not.toBeInTheDocument();
  });
});

describe("PlanningPage — le bilan par rang vs le socle (P2-44 PR-5, fermetures PR A)", () => {
  const seasonV: Schedule = { id: "season-v1", name: "Planning A", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "SEASON", schedulePlanId: "season-plan", isChosen: true };
  const closureV: Schedule = { id: "ov-1", name: "Toussaint", status: "COMPLETED", score: null, createdAt: "2026-09-10T00:00:00Z", updatedAt: "2026-09-10T00:00:00Z", planType: "CLOSURE", schedulePlanId: "ete-plan" };
  const toReplace = [{ teamId: "team-1", dayOfWeek: 3, startTime: "18:00:00", venueId: "venue-1", reason: "venue_closed" }];
  const WINDOW = { startDate: "2026-09-07", endDate: "2026-09-13" };
  // Évalué DANS chaque test (jamais à la collecte) : une clé absente rougit le test, pas le fichier.
  const title = (): string => PLANNING_TEXTS.rankReportTitleWeek(frDateNumericNoYear(WINDOW.startDate));
  const u11 = { teamId: "team-1", tierLabel: "S", tierWeight: 100, tierOrder: 0, paused: false, socleSessions: 3, keptSessions: 2, lost: 0, reducedByChoice: 1, movedSessions: 1, newSessions: 0, chosenSessions: 2, daysKept: false, changed: true, sharedKept: 0, sharedWith: [] as string[] };
  const rankS = { tierLabel: "S", tierWeight: 100, teams: 1, socleSessions: 3, keptSessions: 2, lost: 0, chosenReductions: 1, newSessions: 0, paused: 0, unchanged: 0 };
  // U11 : sa séance du mardi est passée au mercredi (slot-2, la seule séance qui a changé) ; celle du
  // lundi (slot-1) est restée ; celle du vendredi est retirée par choix.
  const deviation = {
    socleScheduleId: "socle",
    window: WINDOW,
    moved: [{ teamId: "team-1", from: { dayOfWeek: 2, startTime: "18:30", venueId: "venue-1", sharedWith: [] as string[] }, to: { dayOfWeek: 3, startTime: "18:00", venueId: "venue-1", slotId: "slot-2", sharedWith: [] as string[] } }],
    unplaced: [{ teamId: "team-1", dayOfWeek: 5, startTime: "20:00", venueId: "venue-1", reason: "team_reduced", sharedWith: [] as string[] }],
    changedSlotIds: ["slot-2"],
    teams: [u11],
    ranks: [rankS],
  };
  const twoSlots = [
    { id: "slot-1", scheduleId: "ov-1", teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
    { id: "slot-2", scheduleId: "ov-1", teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 3, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
  ];
  const shownSlotIds = (container: HTMLElement): string[] => [...container.querySelectorAll("[data-slot-id]")].map((el) => el.getAttribute("data-slot-id") ?? "").sort();
  const card = (container: HTMLElement, slotId: string): HTMLElement => {
    const button = container.querySelector(`[data-slot-id="${slotId}"] > button`);
    expect(button, `la carte ${slotId} est affichée`).not.toBeNull();
    return button as HTMLElement;
  };
  const httpError = (status: number, data: unknown): HTTPError => {
    const error = new HTTPError(new Response(JSON.stringify(data), { status }), new Request("http://localhost/api/schedules/ov-1/socle-deviation"), {} as never);
    (error as unknown as { data: unknown }).data = data;
    return error;
  };

  beforeEach(() => {
    vi.mocked(listSchedules).mockResolvedValue([seasonV, closureV]);
    vi.mocked(getSocleDeviation).mockClear();
    vi.mocked(getSocleDeviation).mockResolvedValue(deviation);
  });

  it("sur une FERMETURE embarquée + COMPLETED : le bilan par rang et le panneau « à replacer » coexistent", async () => {
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod toReplace={toReplace} />);

    // Le bilan (rang, puis équipe), SERVI par la route.
    const bilan = await screen.findByRole("region", { name: title() });
    expect(within(bilan).getByText(PLANNING_TEXTS.rankReportLine(rankS))).toBeInTheDocument();
    // Rang sans perte : replié par défaut (Q7) — on le déplie pour lire la ligne d'équipe.
    await userEvent.click(within(bilan).getByRole("button", { name: PLANNING_TEXTS.rankReportLine(rankS) }));
    expect(within(bilan).getByText(PLANNING_TEXTS.teamReportLine("U11", u11, []))).toBeVisible();
    // L'ANCIEN panneau « à replacer » reste rendu, distinct (les deux affichés).
    expect(screen.getByRole("region", { name: /non reprises/i })).toBeInTheDocument();
    expect(vi.mocked(getSocleDeviation)).toHaveBeenCalledWith("ov-1");
  });

  it("Q7 — l'état déplié est remis à zéro quand on change de version affichée", async () => {
    const user = userEvent.setup();
    const closureV2: Schedule = { ...closureV, id: "ov-2", createdAt: "2026-09-11T00:00:00Z", updatedAt: "2026-09-11T00:00:00Z" };
    vi.mocked(listSchedules).mockResolvedValue([seasonV, closureV, closureV2]);
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod />);

    const rankToggle = await screen.findByRole("button", { name: PLANNING_TEXTS.rankReportLine(rankS) });
    expect(rankToggle).toHaveAttribute("aria-expanded", "false");
    await user.click(rankToggle);
    expect(screen.getByRole("button", { name: PLANNING_TEXTS.rankReportLine(rankS) })).toHaveAttribute("aria-expanded", "true");

    await user.selectOptions(screen.getByRole("combobox", { name: /version du planning/i }), "ov-1");
    await waitFor(() => expect(usePlanningStore.getState().selectedScheduleId).toBe("ov-1"));
    await waitFor(() => expect(vi.mocked(getSocleDeviation)).toHaveBeenCalledWith("ov-1"));
    expect(await screen.findByRole("button", { name: PLANNING_TEXTS.rankReportLine(rankS) })).toHaveAttribute("aria-expanded", "false");
  });

  it("sur une VACANCE (isClosurePeriod faux) : la route socle-deviation n'est JAMAIS appelée", async () => {
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" toReplace={toReplace} />);

    // Le panneau « à replacer » (PR-2) reste, PR-2 inchangée à l'octet.
    await screen.findByRole("region", { name: /non reprises/i });
    // Sans appel, aucune donnée de bilan : le panneau ne peut pas naître.
    expect(vi.mocked(getSocleDeviation)).not.toHaveBeenCalled();
  });

  it("sur /planning autonome, une version de SAISON : ni bilan ni appel de la route (frontière gardée)", async () => {
    vi.mocked(listSchedules).mockResolvedValue([seasonV]);
    renderWithProviders(<PlanningPage />);

    await screen.findByText("Planning A");
    expect(vi.mocked(getSocleDeviation)).not.toHaveBeenCalled();
  });

  // D11 (P4-490) — une version de FERMETURE terminée se lit aussi depuis `/planning` (DayDialog,
  // RadarPanel y mènent) : le bilan y est armé par le TYPE de la version affichée.
  it("sur /planning autonome, une version de FERMETURE terminée : le bilan est lu et affiché", async () => {
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByRole("region", { name: title() })).toBeInTheDocument();
    expect(vi.mocked(getSocleDeviation)).toHaveBeenCalledWith("ov-1");
  });

  it("sur /planning autonome, un MEMBRE lit le bilan d'une version de fermeture (lecture ouverte)", async () => {
    meState.canManage = false;
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByRole("region", { name: title() })).toBeInTheDocument();
    expect(vi.mocked(getSocleDeviation)).toHaveBeenCalledWith("ov-1");
  });

  it.each([
    ["une version de VACANCES terminée", { ...closureV, id: "hol-1", planType: "HOLIDAY" as const }],
    ["une version de FERMETURE en échec", { ...closureV, id: "ov-failed", status: "FAILED" as const }],
  ])("sur /planning autonome, %s : la route n'est JAMAIS appelée", async (_label, version) => {
    vi.mocked(listSchedules).mockResolvedValue([seasonV, version]);
    usePlanningStore.setState({ selectedScheduleId: version.id });
    renderWithProviders(<PlanningPage />);

    // L'écran affiche CETTE version (son nom en titre, pas « Planning A ») : l'armement a été évalué
    // sur elle.
    expect(await screen.findByRole("heading", { level: 1, name: version.name })).toBeInTheDocument();
    expect(usePlanningStore.getState().selectedScheduleId).toBe(version.id);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(vi.mocked(getSocleDeviation)).not.toHaveBeenCalled();
  });

  // D8 — l'échec se dit DANS le panneau, jamais en toast (le toast générique est désarmé par
  // `meta.ownsError`, prouvé sur le vrai client dans useSocleDeviation.test.tsx).
  it("un 409 dit le message SERVEUR dans le panneau, sans « Réessayer » (le geste est ailleurs)", async () => {
    const error = httpError(409, { error: "Message serveur de test." });
    vi.mocked(getSocleDeviation).mockRejectedValue(error);
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage />);

    const alert = (await screen.findByText(await errorMessage(error))).closest("[role='alert']");
    expect(alert).not.toBeNull();
    expect(within(alert as HTMLElement).queryByRole("button", { name: "Réessayer" })).not.toBeInTheDocument();
    expect(screen.queryByText(PLANNING_TEXTS.rankReportFailed)).not.toBeInTheDocument();
  });

  it("une autre panne dit « Le bilan n'a pas pu être lu. » AVEC « Réessayer », qui relit la route", async () => {
    vi.mocked(getSocleDeviation).mockRejectedValue(httpError(500, {}));
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage />);

    const alert = (await screen.findByText(PLANNING_TEXTS.rankReportFailed)).closest("[role='alert']");
    expect(alert).not.toBeNull();
    const before = vi.mocked(getSocleDeviation).mock.calls.length;
    vi.mocked(getSocleDeviation).mockResolvedValue(deviation);
    await userEvent.click(within(alert as HTMLElement).getByRole("button", { name: "Réessayer" }));
    await waitFor(() => expect(vi.mocked(getSocleDeviation).mock.calls.length).toBeGreaterThan(before));
    expect(await screen.findByRole("region", { name: title() })).toBeInTheDocument();
  });

  describe("D10 — « Seulement les séances qui ont changé »", () => {
    beforeEach(() => {
      vi.mocked(getSlots).mockResolvedValue(twoSlots);
    });

    it("n'apparaît que si le bilan est lu ET qu'au moins une équipe a changé", async () => {
      vi.mocked(getSocleDeviation).mockResolvedValue({ ...deviation, teams: [{ ...u11, changed: false, movedSessions: 0, reducedByChoice: 0, keptSessions: 3 }], changedSlotIds: [], moved: [], unplaced: [] });
      const { unmount } = renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod />);
      await screen.findByRole("region", { name: title() });
      expect(screen.queryByRole("checkbox", { name: PLANNING_TEXTS.changesOnly })).not.toBeInTheDocument();
      unmount();

      vi.mocked(getSocleDeviation).mockResolvedValue(deviation);
      renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod />);
      expect(await screen.findByRole("checkbox", { name: PLANNING_TEXTS.changesOnly })).not.toBeChecked();
    });

    it("cochée : la grille ne montre que les séances déplacées ou nouvelles, sans fenêtres vides ; décochée : tout revient", async () => {
      const user = userEvent.setup();
      const { container } = renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod />);
      const toggle = await screen.findByRole("checkbox", { name: PLANNING_TEXTS.changesOnly });
      await waitFor(() => expect(shownSlotIds(container)).toEqual(["slot-1", "slot-2"]));
      expect(screen.getAllByTitle(/^Créneau vide/).length).toBeGreaterThan(0);

      await user.click(toggle);
      await waitFor(() => expect(shownSlotIds(container)).toEqual(["slot-2"]));
      expect(screen.queryAllByTitle(/^Créneau vide/)).toHaveLength(0);

      await user.click(toggle);
      await waitFor(() => expect(shownSlotIds(container)).toEqual(["slot-1", "slot-2"]));
    });

    it("cochée alors que rien n'est déplacé ni nouveau (seulement des perdues) : l'état vide le DIT", async () => {
      const user = userEvent.setup();
      vi.mocked(getSocleDeviation).mockResolvedValue({ ...deviation, moved: [], changedSlotIds: [], teams: [{ ...u11, movedSessions: 0, lost: 1, keptSessions: 1 }] });
      const { container } = renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod />);
      await user.click(await screen.findByRole("checkbox", { name: PLANNING_TEXTS.changesOnly }));

      expect(await screen.findByText(PLANNING_TEXTS.changesOnlyEmpty)).toBeInTheDocument();
      expect(shownSlotIds(container)).toEqual([]);
    });

    it("cocher efface une sélection que le filtre cache", async () => {
      const user = userEvent.setup();
      const { container } = renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod />);
      const toggle = await screen.findByRole("checkbox", { name: PLANNING_TEXTS.changesOnly });
      await waitFor(() => expect(shownSlotIds(container)).toContain("slot-1"));
      await user.click(card(container, "slot-1"));
      await waitFor(() => expect(usePlanningStore.getState().selectedSlotId).toBe("slot-1"));

      await user.click(toggle);
      await waitFor(() => expect(usePlanningStore.getState().selectedSlotId).toBeNull());
    });

    it("armer un geste (Déplacer) remet le filtre à faux — la cible se choisit sur la grille entière", async () => {
      const user = userEvent.setup();
      const { container } = renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod />);
      const toggle = await screen.findByRole("checkbox", { name: PLANNING_TEXTS.changesOnly });
      await user.click(toggle);
      await waitFor(() => expect(shownSlotIds(container)).toEqual(["slot-2"]));

      await user.click(card(container, "slot-2"));
      await user.click(await screen.findByRole("button", { name: /Déplacer/ }));
      await waitFor(() => expect(screen.getByRole("checkbox", { name: PLANNING_TEXTS.changesOnly })).not.toBeChecked());
      await waitFor(() => expect(shownSlotIds(container)).toEqual(["slot-1", "slot-2"]));
    });

    it("changer de version remet le filtre à faux", async () => {
      const user = userEvent.setup();
      const closureV2: Schedule = { ...closureV, id: "ov-2", createdAt: "2026-09-11T00:00:00Z", updatedAt: "2026-09-11T00:00:00Z" };
      vi.mocked(listSchedules).mockResolvedValue([seasonV, closureV, closureV2]);
      renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" isClosurePeriod />);
      await user.click(await screen.findByRole("checkbox", { name: PLANNING_TEXTS.changesOnly }));
      expect(screen.getByRole("checkbox", { name: PLANNING_TEXTS.changesOnly })).toBeChecked();

      await user.selectOptions(screen.getByRole("combobox", { name: /version du planning/i }), "ov-1");
      await waitFor(() => expect(usePlanningStore.getState().selectedScheduleId).toBe("ov-1"));
      expect(await screen.findByRole("checkbox", { name: PLANNING_TEXTS.changesOnly })).not.toBeChecked();
    });
  });
});

describe("PlanningPage — compteur de carence (P2-44 PR-4)", () => {
  const closureV: Schedule = { id: "ov-1", name: "Toussaint", status: "COMPLETED", score: null, createdAt: "2026-09-10T00:00:00Z", updatedAt: "2026-09-10T00:00:00Z", planType: "CLOSURE", schedulePlanId: "ete-plan" };

  beforeEach(() => {
    vi.mocked(listSchedules).mockResolvedValue([closureV]);
  });

  it("FERMETURE, sous-capacité : phrase factuelle « il manque », pluriel correct", async () => {
    capacityState.data = { capacity: { demand: 5, offer: 3 } };
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" calendarEntryId="e-p" isClosurePeriod />);

    expect(await screen.findByText("5 séances demandées pour 3 places disponibles — il manque 2 places.")).toBeInTheDocument();
  });

  it("FERMETURE, singulier : « 1 séance demandée … il manque 1 place »", async () => {
    capacityState.data = { capacity: { demand: 1, offer: 0 } };
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" calendarEntryId="e-p" isClosurePeriod />);

    expect(await screen.findByText("1 séance demandée pour 0 places disponibles — il manque 1 place.")).toBeInTheDocument();
  });

  it("FERMETURE, offre ≥ demande : la phrase ne parle PAS de manque", async () => {
    capacityState.data = { capacity: { demand: 2, offer: 4 } };
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" calendarEntryId="e-p" isClosurePeriod />);

    expect(await screen.findByText("2 séances demandées pour 4 places disponibles.")).toBeInTheDocument();
    expect(screen.queryByText(/il manque/)).not.toBeInTheDocument();
  });

  it("capacité inconnue (aucun payload) : rien ne s'affiche", async () => {
    capacityState.data = { capacity: null };
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" calendarEntryId="e-p" isClosurePeriod />);

    await screen.findByText("U11");
    expect(screen.queryByText(/places disponibles/)).not.toBeInTheDocument();
  });

  it("VACANCE (isClosurePeriod faux) : le gate n'est JAMAIS armé, aucune phrase", async () => {
    capacityState.data = { capacity: { demand: 5, offer: 3 } };
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" calendarEntryId="e-p" />);

    await screen.findByText("U11");
    expect(capacityGateEnabled.some((v) => v)).toBe(false);
    expect(screen.queryByText(/places disponibles/)).not.toBeInTheDocument();
  });
});

/**
 * Lot C, PR-1 (défaut terrain fondateur 2026-08-21) — « quand je lance une génération sur un
 * overlay, un petit chargement mouline au lieu du MÊME écran qu'en saison ». Cause 1 : `isGenerating`
 * dérive de la SEULE sélection (:480). Au lancement, une nouvelle version PENDING naît alors que la
 * sélection embarquée pointe encore l'ancienne COMPLETED → `isGenerating` faux → on tombait sur le
 * voile « Chargement des créneaux… » de la branche `slotsBusy`.
 *
 * Règle posée (maison unique ici) : l'écran de génération s'affiche dès qu'une version DU PLAN EN
 * PORTÉE est en vol — saison comme période. La portée est une VRAIE borne : une version en vol d'un
 * autre plan ne la déclenche pas.
 */
describe("PlanningPage — écran de génération dès qu'une version EN PORTÉE est en vol (lot C)", () => {
  const seasonV = (id: string, status: Schedule["status"], createdAt: string): Schedule => ({ id, name: "Planning A", status, score: null, createdAt, updatedAt: createdAt, planType: "SEASON", schedulePlanId: "season-plan" });
  const overlayV = (id: string, status: Schedule["status"], createdAt: string): Schedule => ({ id, name: "Fermeture", status, score: null, createdAt, updatedAt: createdAt, planType: "CLOSURE", schedulePlanId: "plan-p" });
  const closurePlan: SchedulePlan = { id: "plan-p", type: "CLOSURE", name: "Fermeture", startDate: "2026-09-10", calendarEntryId: "e-p", chosenScheduleId: null };

  // DÉCISION FONDATEUR 2026-08-21 (assumée) : pendant une régénération de saison, sélectionner
  // manuellement une ancienne version COMPLETED montre malgré tout l'écran d'attente jusqu'à la
  // fin du vol — c'est la lettre de la règle (« une version du plan en portée est en vol »).
  it("standalone saison : une version en vol affiche l'attente même si la sélection pointe une ancienne COMPLETED", async () => {
    vi.mocked(listSchedules).mockResolvedValue([seasonV("v1", "COMPLETED", "2026-01-01T00:00:00Z"), seasonV("v2", "PENDING", "2026-01-02T00:00:00Z")]);
    usePlanningStore.setState({ selectedScheduleId: "v1" });
    renderWithProviders(<PlanningPage />);

    // RED avant le fix : `isGenerating` (faux sur la COMPLETED sélectionnée) laissait la grille.
    expect(await screen.findByText(/génération du planning/i)).toBeInTheDocument();
  });

  it("falsification saison : une version de PÉRIODE en vol ne déclenche PAS l'attente (la portée est une borne)", async () => {
    vi.mocked(listSchedules).mockResolvedValue([seasonV("v1", "COMPLETED", "2026-01-01T00:00:00Z"), overlayV("ov-pending", "PENDING", "2026-01-02T00:00:00Z")]);
    usePlanningStore.setState({ selectedScheduleId: "v1" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    expect(screen.queryByText(/génération du planning/i)).not.toBeInTheDocument();
  });

  it("période portée : une version du plan en vol affiche l'attente même sur une ancienne COMPLETED sélectionnée", async () => {
    vi.mocked(listSchedules).mockResolvedValue([overlayV("ov-1", "COMPLETED", "2026-09-10T00:00:00Z"), overlayV("ov-2", "PENDING", "2026-09-11T00:00:00Z")]);
    plansState.plans = [closurePlan];
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage embedded scopePlanId="plan-p" calendarEntryId="e-p" />);

    expect(await screen.findByText(/génération du planning/i)).toBeInTheDocument();
  });

  /**
   * Retour fondateur 2026-08-21, en relisant PR-1 : l'écran d'attente REMPLACE le contenu — les
   * bannières et les gestes ne doivent pas flotter au-dessus. Toutes les gardes qui se taisent
   * « pendant une génération » lisent donc `showGenerationWaiting`, pas `isGenerating` seul.
   *
   * ⚠ Le premier test est le TÉMOIN : sans lui, le second serait vide de sens (une bannière absente
   * parce qu'elle n'aurait de toute façon jamais eu de quoi s'afficher).
   */
  function twoTeamsOneUnplaced(): void {
    vi.mocked(listTeams).mockResolvedValue([
      { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
      { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
    ]);
    vi.mocked(getSlots).mockResolvedValue([
      { id: "slot-1", scheduleId: "ov-1", teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE", lockOrigin: null, sharedTrainingBlockId: null },
    ]);
  }

  it("TÉMOIN — sans version en vol, la bannière de dérive s'affiche bien (sinon le test suivant ne prouverait rien)", async () => {
    twoTeamsOneUnplaced();
    vi.mocked(listSchedules).mockResolvedValue([overlayV("ov-1", "COMPLETED", "2026-09-10T00:00:00Z")]);
    plansState.plans = [closurePlan];
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage embedded scopePlanId="plan-p" calendarEntryId="e-p" />);

    expect(await screen.findByRole("region", { name: "Séances à replacer" })).toBeInTheDocument();
  });

  it("l'écran d'attente REMPLACE le contenu : aucune bannière de dérive ne flotte au-dessus", async () => {
    twoTeamsOneUnplaced();
    vi.mocked(listSchedules).mockResolvedValue([overlayV("ov-1", "COMPLETED", "2026-09-10T00:00:00Z"), overlayV("ov-2", "PENDING", "2026-09-11T00:00:00Z")]);
    plansState.plans = [closurePlan];
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage embedded scopePlanId="plan-p" calendarEntryId="e-p" />);

    expect(await screen.findByText(/génération du planning/i)).toBeInTheDocument();
    expect(screen.queryByRole("region", { name: "Séances à replacer" })).not.toBeInTheDocument();
  });

  it("falsification période : en portée période, une génération de SAISON en vol ne déclenche PAS l'attente", async () => {
    vi.mocked(listSchedules).mockResolvedValue([overlayV("ov-1", "COMPLETED", "2026-09-10T00:00:00Z"), seasonV("s-pending", "PENDING", "2026-09-11T00:00:00Z")]);
    plansState.plans = [closurePlan];
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage embedded scopePlanId="plan-p" calendarEntryId="e-p" />);

    expect(await screen.findByText("U11")).toBeInTheDocument();
    expect(screen.queryByText(/génération du planning/i)).not.toBeInTheDocument();
  });
});

// P4-255 PR 2 — LE FILET DU SURLIGNAGE, posé AVANT d'en refaire la conception (rien ne l'exerçait :
// `PlanningPage.test.tsx` ne portait aucune occurrence de « highlight »). Ces tests épinglent
// l'EFFET (classes de la grille), jamais un espion : la cellule surlignée d'une carte OCCUPÉE est la
// SEULE non estompée (`grayscale`) tandis que les autres le sont — le marquage `border-warning`
// n'apparaît, lui, que sur une case VIDE flaggée (WeekGrid). « Surlignage effacé » = plus aucune
// carte estompée. Vue par défaut = « gymnase » → WeekGrid (cf. beforeEach global).
describe("PlanningPage — filet du surlignage (P4-255 PR 2)", () => {
  const twoTeams = [
    { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
    { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
  ];
  const twoSlots = [
    { id: "slot-1", scheduleId: SID, teamId: "team-1", venueId: "venue-1", coachId: null, dayOfWeek: 1, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
    { id: "slot-2", scheduleId: SID, teamId: "team-2", venueId: "venue-1", coachId: null, dayOfWeek: 3, startTime: "18:00:00", durationMinutes: 90, lockLevel: "NONE" as const, lockOrigin: null, sharedTrainingBlockId: null },
  ];
  // Un bloc de mutualisation à UNE équipe (team-1) : dégénéré mais structurellement valide, il suffit
  // à faire de slot-1 une « séance de bloc » sans co-localisation (donc rendu en carte normale).
  const soloBlock = { id: "blk-1", version: 1, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", schedulePlanId: null, teamIds: ["team-1"], commonSessions: 1 };

  const gray = (container: HTMLElement, slotId: string): boolean => (container.querySelector(`[data-slot-id="${slotId}"]`)?.className ?? "").includes("grayscale");

  beforeEach(() => {
    useToastStore.setState({ toasts: [] });
    vi.mocked(moveSlot).mockReset();
    vi.mocked(placeSlot).mockReset();
    sharedBlocksState.blocks = [];
  });

  async function armMoveFrom(user: ReturnType<typeof userEvent.setup>, label: string): Promise<void> {
    await user.click(await screen.findByText(label));
    await user.click(screen.getByRole("button", { name: /Déplacer/ }));
  }

  // 1 — un déplacement REFUSÉ marque la carte de l'équipe en conflit (la SEULE non estompée) et
  //     estompe les autres. (chemin highlightViolations)
  it("un déplacement refusé marque le créneau en conflit et estompe les autres", async () => {
    const user = userEvent.setup();
    vi.mocked(listTeams).mockResolvedValue(twoTeams);
    vi.mocked(getSlots).mockResolvedValue(twoSlots);
    vi.mocked(moveSlot).mockRejectedValue(new MoveRejectedError([{ rule: "coach_double_booking", message: "le coach a déjà les U13 ici.", conflictingTeamId: "team-2" }]));
    const { container } = renderWithProviders(<PlanningPage />);
    await armMoveFrom(user, "U11");
    await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

    await vi.waitFor(() => {
      expect(gray(container, "slot-2")).toBe(false); // l'équipe en conflit reste nette
      expect(gray(container, "slot-1")).toBe(true); // les autres s'estompent
    });
  });

  // 2 — changer de créneau SÉLECTIONNÉ après un rejet EFFACE le surlignage (jamais couvert).
  //     (chemin clearHighlight, via le bloc de rendu de rejet)
  it("changer de créneau sélectionné après un rejet efface le surlignage", async () => {
    const user = userEvent.setup();
    vi.mocked(listTeams).mockResolvedValue(twoTeams);
    vi.mocked(getSlots).mockResolvedValue(twoSlots);
    vi.mocked(moveSlot).mockRejectedValue(new MoveRejectedError([{ rule: "coach_double_booking", message: "conflit.", conflictingTeamId: "team-2" }]));
    const { container } = renderWithProviders(<PlanningPage />);
    await armMoveFrom(user, "U11");
    await user.click(await screen.findByRole("button", { name: /Placer ici/ }));
    // Le surlignage est bien posé (slot-1 estompé).
    await vi.waitFor(() => expect(gray(container, "slot-1")).toBe(true));

    // Sortir du mode cible (Échap), puis SÉLECTIONNER un autre créneau : le verdict du geste
    // précédent se réinitialise et le surlignage s'efface.
    await user.keyboard("{Escape}");
    await user.click(screen.getByText("U13"));

    await vi.waitFor(() => {
      expect(gray(container, "slot-1")).toBe(false);
      expect(gray(container, "slot-2")).toBe(false);
    });
  });

  // 3 — un PLACEMENT refusé (équipe à la dérive) surligne le conflit. (chemin highlightViolations)
  it("un placement refusé surligne le créneau en conflit", async () => {
    const user = userEvent.setup();
    vi.mocked(listTeams).mockResolvedValue([
      { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 },
      { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
    ]);
    vi.mocked(getSlots).mockResolvedValue(twoSlots);
    vi.mocked(placeSlot).mockRejectedValue(new MoveRejectedError([{ rule: "coach_double_booking", message: "conflit.", conflictingTeamId: "team-2" }]));
    const { container } = renderWithProviders(<PlanningPage />);

    // Attendre que la grille ait chargé les DEUX séances : la dérive recalculée ne retient alors
    // que U11 (team-2 est placée). Sinon, tant que les créneaux sont en vol, les deux équipes
    // « dérivent » (aucune séance vue) et le bandeau porte deux boutons.
    await screen.findByTitle(/U13 · Gymnase Alpha/);
    const banner = await screen.findByRole("region", { name: /séances à replacer/i });
    await user.click(within(banner).getByRole("button", { name: /U11/ }));
    await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

    await vi.waitFor(() => {
      expect(gray(container, "slot-2")).toBe(false);
      expect(gray(container, "slot-1")).toBe(true);
    });
  });

  // 4 — un ESSAI à blanc (dry-run d'éviction) REFUSÉ surligne le conflit. (chemin highlightViolations)
  it("un essai à blanc refusé surligne le créneau en conflit", async () => {
    const user = userEvent.setup();
    vi.mocked(listTeams).mockResolvedValue(twoTeams);
    vi.mocked(getSlots).mockResolvedValue(twoSlots);
    vi.mocked(moveSlot).mockResolvedValueOnce({ valid: false, dryRun: true, violations: [{ rule: "coach_double_booking", message: "le coach a déjà les U13.", conflictingTeamId: "team-2" }], compromises: [] });
    const { container } = renderWithProviders(<PlanningPage />);
    await armMoveFrom(user, "U11");
    await takePlaceOnU13(user);

    // La modale de refus s'ouvre ET la grille surligne le conflit (derrière la modale).
    expect(await screen.findByRole("dialog")).toBeInTheDocument();
    await vi.waitFor(() => {
      expect(gray(container, "slot-2")).toBe(false);
      expect(gray(container, "slot-1")).toBe(true);
    });
  });

  // 5 — un PLACEMENT réussi APRÈS un surlignage l'efface. (chemin clearHighlight, doPlace onSuccess)
  it("un placement réussi après un surlignage l'efface", async () => {
    const user = userEvent.setup();
    vi.mocked(listTeams).mockResolvedValue([
      { id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 },
      { id: "team-2", name: "U13", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 1, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 },
    ]);
    vi.mocked(getSlots).mockResolvedValue(twoSlots);
    // 1er placement refusé (pose le surlignage), 2e accepté (l'efface).
    vi.mocked(placeSlot)
      .mockRejectedValueOnce(new MoveRejectedError([{ rule: "coach_double_booking", message: "conflit.", conflictingTeamId: "team-2" }]))
      .mockResolvedValue({ valid: true, slotId: "new", compromises: [] });
    const { container } = renderWithProviders(<PlanningPage />);

    // cf. test « placement refusé » : attendre le chargement des créneaux pour que seule U11 dérive.
    await screen.findByTitle(/U13 · Gymnase Alpha/);
    const banner = await screen.findByRole("region", { name: /séances à replacer/i });
    await user.click(within(banner).getByRole("button", { name: /U11/ }));
    await user.click(await screen.findByRole("button", { name: /Placer ici/ }));
    await vi.waitFor(() => expect(gray(container, "slot-1")).toBe(true)); // surlignage posé

    // Le mode placement reste armé : un 2e essai réussit et efface le surlignage.
    await user.click(await screen.findByRole("button", { name: /Placer ici/ }));
    await vi.waitFor(() => {
      expect(gray(container, "slot-1")).toBe(false);
      expect(gray(container, "slot-2")).toBe(false);
    });
  });

  // 6 — cliquer un diagnostic marque/estompe la grille (câblage page ↔ panneau). (chemin highlightSlots)
  it("cliquer un diagnostic marque la grille et estompe le reste", async () => {
    const user = userEvent.setup();
    vi.mocked(listTeams).mockResolvedValue(twoTeams);
    vi.mocked(getSlots).mockResolvedValue(twoSlots);
    // Un warning rattaché à team-1 : cliqué, il surligne les créneaux de team-1 (slot-1).
    vi.mocked(getDiagnostics).mockResolvedValue([
      { id: "wa", scheduleId: SID, type: "constraint_not_honored", severity: "WARNING", teamId: "team-1", venueId: null, coachId: null, dayOfWeek: null, startTime: null, ruleKey: null, message: "Règle non honorée.", suggestions: [], causes: [], openCandidates: null },
    ]);
    const { container } = renderWithProviders(<PlanningPage />);
    await screen.findByText("U11");

    await user.click(screen.getByRole("button", { name: /Diagnostics du système/ }));
    await user.click(await screen.findByRole("button", { name: /Alertes/ }));
    await user.click(screen.getByText("Règle non honorée."));

    await vi.waitFor(() => {
      expect(gray(container, "slot-1")).toBe(false); // le créneau nommé reste net
      expect(gray(container, "slot-2")).toBe(true); // les autres s'estompent
    });
  });

  // 7 — un déplacement de GROUPE réussi efface le surlignage (chemin jamais exercé : `grep moveGroup`
  //     = 0). Surlignage posé par un diagnostic, puis un move-group accepté (mock par défaut) l'efface.
  //     (chemin clearHighlight, doMoveGroup onSuccess)
  it("un déplacement de groupe réussi efface le surlignage", async () => {
    const user = userEvent.setup();
    vi.mocked(listTeams).mockResolvedValue(twoTeams);
    vi.mocked(getSlots).mockResolvedValue(twoSlots);
    sharedBlocksState.blocks = [soloBlock]; // slot-1 devient une séance de bloc (déplaçable en groupe)
    vi.mocked(getDiagnostics).mockResolvedValue([
      { id: "wa", scheduleId: SID, type: "constraint_not_honored", severity: "WARNING", teamId: "team-1", venueId: null, coachId: null, dayOfWeek: null, startTime: null, ruleKey: null, message: "Règle non honorée.", suggestions: [], causes: [], openCandidates: null },
    ]);
    const { container } = renderWithProviders(<PlanningPage />);
    await screen.findByText("U11");

    // Poser un surlignage via le diagnostic (team-1 net, le reste estompé).
    await user.click(screen.getByRole("button", { name: /Diagnostics du système/ }));
    await user.click(await screen.findByRole("button", { name: /Alertes/ }));
    await user.click(screen.getByText("Règle non honorée."));
    await vi.waitFor(() => expect(gray(container, "slot-2")).toBe(true));

    // Sélectionner la séance de bloc, armer « Déplacer le groupe », choisir une case libre.
    await user.click(screen.getByText("U11"));
    await user.click(await screen.findByRole("button", { name: /Déplacer le groupe/ }));
    await user.click(await screen.findByRole("button", { name: /Placer ici/ }));

    // Le déplacement de groupe réussit → le surlignage est effacé.
    await vi.waitFor(() => {
      expect(gray(container, "slot-1")).toBe(false);
      expect(gray(container, "slot-2")).toBe(false);
    });
  });
});

// P4-98 — « Vous regardez une version antérieure du planning » : quand la version affichée n'est
// PAS la dernière COMPLETED de SON plan, un bandeau le dit + « Ouvrir la dernière version »
// SÉLECTIONNE localement la dernière (aucune écriture serveur, aucune redirection). Le bandeau se
// tait pendant une génération (showGenerationWaiting). La version en vigueur reste le calendrier.
describe("PlanningPage — version antérieure (P4-98)", () => {
  const seasonV = (id: string, createdAt: string, extra: Partial<Schedule> = {}): Schedule => ({
    id, name: "Planning A", status: "COMPLETED", score: null, createdAt, updatedAt: createdAt,
    planType: "SEASON", schedulePlanId: "season-plan", ...extra,
  });

  it("affiche le bandeau quand la version en vigueur (isChosen) est plus ancienne que la dernière COMPLETED", async () => {
    // Chemin réel : `pickLandingScheduleId` atterrit sur la version EN VIGUEUR (isChosen), qui
    // peut être plus ANCIENNE que la dernière COMPLETED du même plan de saison.
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("old", "2026-01-01T00:00:00Z", { isChosen: true }),
      seasonV("new", "2026-06-01T00:00:00Z"),
    ]);
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(/Vous regardez une version antérieure du planning/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Ouvrir la dernière version/ })).toBeInTheDocument();
  });

  it("n'affiche PAS le bandeau quand on regarde la dernière version COMPLETED du plan", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("old", "2026-01-01T00:00:00Z"),
      seasonV("new", "2026-06-01T00:00:00Z"),
    ]);
    usePlanningStore.setState({ selectedScheduleId: "new" });
    renderWithProviders(<PlanningPage />);

    await screen.findByText("U11"); // la grille est rendue (l'écran a dépassé le chargement)
    expect(screen.queryByText(/version antérieure du planning/)).not.toBeInTheDocument();
  });

  it("se tait pendant une génération en vol (showGenerationWaiting)", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("old", "2026-01-01T00:00:00Z"),
      seasonV("new", "2026-06-01T00:00:00Z"),
      seasonV("running", "2026-07-01T00:00:00Z", { status: "GENERATING" }),
    ]);
    usePlanningStore.setState({ selectedScheduleId: "old" });
    renderWithProviders(<PlanningPage />);

    // Une version du plan en portée est en vol → l'écran d'attente REMPLACE le contenu…
    expect(await screen.findByText("Génération du planning…")).toBeInTheDocument();
    // …et le bandeau « version antérieure » se tait (il flotterait sinon au-dessus de l'attente).
    expect(screen.queryByText(/version antérieure du planning/)).not.toBeInTheDocument();
  });

  it("« Ouvrir la dernière version » sélectionne LOCALEMENT la dernière — sans écriture ni redirection", async () => {
    const user = userEvent.setup();
    vi.mocked(listSchedules).mockResolvedValue([
      seasonV("old", "2026-01-01T00:00:00Z", { isChosen: true }),
      seasonV("new", "2026-06-01T00:00:00Z"),
    ]);
    renderWithProviders(<PlanningPage />);

    const openButton = await screen.findByRole("button", { name: /Ouvrir la dernière version/ });
    // Ces mocks sont partagés au niveau module (des cas plus haut valident/rouvrent) : on remet
    // leur historique à zéro pour prouver que c'est CE clic, et lui seul, qui n'écrit rien.
    vi.mocked(validateSchedule).mockClear();
    await user.click(openButton);

    // Sélection LOCALE de la dernière version…
    expect(usePlanningStore.getState().selectedScheduleId).toBe("new");
    // …aucune écriture serveur (la version en vigueur reste le calendrier)…
    expect(validateSchedule).not.toHaveBeenCalled();
    // …et aucune redirection (jamais de navigate automatique).
    expect(navigate).not.toHaveBeenCalled();
  });
});

describe("PlanningPage — échec de lecture jamais rendu comme du vide (UXS-09)", () => {
  it("schedules en échec → « Le chargement a échoué » (jamais « Aucun planning » qui renvoie au wizard)", async () => {
    vi.mocked(listSchedules).mockRejectedValue(new Error("boom"));
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("Le chargement a échoué.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Réessayer" })).toBeInTheDocument();
    expect(screen.queryByText(PLANNING_TEXTS.noPlanning)).not.toBeInTheDocument();
  });

  it("slots en échec → « Le chargement a échoué » à la place de « Planning vide »", async () => {
    vi.mocked(getSlots).mockRejectedValue(new Error("boom"));
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText("Le chargement a échoué.")).toBeInTheDocument();
    expect(screen.queryByText(PLANNING_TEXTS.emptyPlanningTitle)).not.toBeInTheDocument();
  });
});

// F4 — « Vider un créneau » : le retrait passe par un ConfirmDialog OBLIGATOIRE, alimenté par un
// essai (dryRun) qui ne touche à RIEN. On prouve : (1) le clic « Retirer » ne retire pas tout de
// suite — il ouvre la confirmation ; (2) confirmer lance le retrait réel et annonce « à replacer » ;
// (3) la présence SEASON_SLOTS non honorée s'affiche verbatim ; (4) une génération en cours bloque.
describe("PlanningPage — retirer une séance placée (F4)", () => {
  beforeEach(() => {
    useToastStore.setState({ toasts: [] });
    // Isoler des fuites inter-describe non couvertes par le beforeEach global : un test « groupe »
    // laisse `sharedBlocksState` peuplé (slot-1 deviendrait une séance de bloc → « Retirer le
    // groupe »), et un test move réécrit `listTeams`. On repose les défauts « séance simple ».
    sharedBlocksState.blocks = [];
    vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 }]);
    // Défaut : un essai (dryRun) renvoie les conséquences, un retrait réel la séance partie. Les
    // cas surchargent via mockImplementation/mockRejectedValue.
    vi.mocked(removeSlot).mockImplementation((_id: string, opts?: { dryRun?: boolean }) =>
      Promise.resolve({ removed: { slotId: "slot-1", teamId: "team-1", dayOfWeek: 1, startTime: "18:00", venueId: "venue-1", durationMinutes: 90 }, lockLevel: "NONE", unmetPresence: [], ...(true === opts?.dryRun ? { dryRun: true } : {}) }),
    );
  });

  async function openSlotAndClickRemove(user: ReturnType<typeof userEvent.setup>): Promise<void> {
    await user.click(await screen.findByText("U11"));
    await user.click(await screen.findByRole("button", { name: "Retirer" }));
  }

  it("le clic « Retirer » ne retire PAS tout de suite — il lance un essai (dryRun) et OUVRE la confirmation", async () => {
    const user = userEvent.setup();
    vi.mocked(removeSlot).mockImplementation((_id: string, opts?: { dryRun?: boolean }) =>
      Promise.resolve({ removed: { slotId: "slot-1", teamId: "team-1", dayOfWeek: 1, startTime: "18:00", venueId: "venue-1", durationMinutes: 90 }, lockLevel: "NONE", unmetPresence: [], ...(true === opts?.dryRun ? { dryRun: true } : {}) }),
    );
    renderWithProviders(<PlanningPage />);
    await openSlotAndClickRemove(user);

    // L'essai (dryRun) est parti ; AUCUN retrait réel encore (une seule confirmation en attente).
    await waitFor(() => expect(removeSlot).toHaveBeenCalledWith("slot-1", { dryRun: true }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText(/Retirer cette séance/)).toBeInTheDocument();
    expect(vi.mocked(removeSlot).mock.calls.filter(([, opts]) => true !== opts?.dryRun)).toHaveLength(0);

    // Confirmer → le retrait RÉEL part (sans dryRun) et la séance passe « à replacer ».
    await user.click(within(dialog).getByRole("button", { name: "Retirer" }));
    await waitFor(() => expect(vi.mocked(removeSlot).mock.calls.some(([, opts]) => true !== opts?.dryRun)).toBe(true));
    expect(await screen.findByText(/est à replacer/)).toBeInTheDocument();
  });

  it("annule : « Annuler » ferme la confirmation sans aucun retrait réel", async () => {
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage />);
    await openSlotAndClickRemove(user);

    const dialog = await screen.findByRole("dialog");
    await user.click(within(dialog).getByRole("button", { name: "Annuler" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    // Jamais de retrait réel : seul l'essai (dryRun) a eu lieu.
    expect(vi.mocked(removeSlot).mock.calls.every(([, opts]) => true === opts?.dryRun)).toBe(true);
  });

  it("séance verrouillée : la confirmation annonce que le verrou sera perdu", async () => {
    const user = userEvent.setup();
    vi.mocked(removeSlot).mockImplementation((_id: string, opts?: { dryRun?: boolean }) =>
      Promise.resolve({ removed: { slotId: "slot-1", teamId: "team-1", dayOfWeek: 1, startTime: "18:00", venueId: "venue-1", durationMinutes: 90 }, lockLevel: "HARD", unmetPresence: [], ...(true === opts?.dryRun ? { dryRun: true } : {}) }),
    );
    renderWithProviders(<PlanningPage />);
    await openSlotAndClickRemove(user);

    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText(PLANNING_TEXTS.lockWillBeLost)).toBeInTheDocument();
  });

  it("affiche VERBATIM la présence de saison que le retrait n'honore plus", async () => {
    const user = userEvent.setup();
    const message = "U11 : la demande « garder les créneaux de saison » n'est plus honorée, sa séance ayant été retirée.";
    vi.mocked(removeSlot).mockImplementation((_id: string, opts?: { dryRun?: boolean }) =>
      Promise.resolve({ removed: { slotId: "slot-1", teamId: "team-1", dayOfWeek: 1, startTime: "18:00", venueId: "venue-1", durationMinutes: 90 }, lockLevel: "NONE", unmetPresence: [{ family: "SEASON_SLOTS", teamId: "team-1", message }], ...(true === opts?.dryRun ? { dryRun: true } : {}) }),
    );
    renderWithProviders(<PlanningPage />);
    await openSlotAndClickRemove(user);

    const dialog = await screen.findByRole("dialog");
    // Le texte de la confirmation nomme déjà la conséquence…
    expect(within(dialog).getByText(message)).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Retirer" }));
    // …et le bandeau post-retrait l'affiche VERBATIM (message serveur, jamais redérivé).
    await waitFor(() => expect(screen.getAllByText(message).length).toBeGreaterThan(0));
  });

  it("une génération en cours bloque le retrait (bandeau « génération »), sans confirmation", async () => {
    const user = userEvent.setup();
    vi.mocked(removeSlot).mockRejectedValue(new GenerationInProgressError());
    renderWithProviders(<PlanningPage />);
    await openSlotAndClickRemove(user);

    // Pas de confirmation (l'essai a été refusé) ; le panneau montre le bandeau « bloqué » (le MÊME
    // que le déplacement). Texte EXACT : le bandeau « planning périmé » contient aussi « génération ».
    await waitFor(() => expect(screen.getByText("Une génération est en cours pour ce club — réessayez le déplacement une fois qu’elle est terminée.")).toBeInTheDocument());
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
  });
});

/*
 * Tests ROUGES PR2 — bouton « Modifier les dates » sur la PAGE du planning (axe planning lifecycle).
 *
 * PROMESSE : quand on REGARDE le planning d'une FERMETURE modifiable, l'en-tête offre le même geste
 * « Modifier les dates de {closureTitle} » qu'au cockpit — MAIS il disparaît dès qu'un garde tombe :
 * saison archivée (lecture seule), génération en vol, ou vue EMBARQUÉE dans le wizard (le geste vit
 * au cockpit/sur la page autonome, jamais dans l'étape Génération). Le front LIT `windowEditable`
 * servi (règle d'or), il ne décide pas « est-ce modifiable ».
 *
 * Niveau Vitest : état d'un bouton d'en-tête selon le plan affiché + 3 gardes = jsdom (charte §2).
 */
describe("PlanningPage — geste « Modifier les dates » d'une fermeture (PR2)", () => {
  const CLO_TITLE = "Gymnase Matéo indisponible";
  const datesName = new RegExp(`Modifier les dates de.*${CLO_TITLE}`, "i");
  // Format API réel (FrontMockDateFormatMatchesContractTest) : *Date → Y-m-d. `as unknown as`
  // tant que NEO n'a pas élargi `SchedulePlan` (windowEditable/windowLockedReason/minEndDate/closureTitle).
  const CLOSURE_PLAN = {
    id: "clo-plan",
    type: "CLOSURE",
    name: CLO_TITLE,
    startDate: "2026-11-16",
    endDate: "2026-11-27",
    minEndDate: "2026-11-02",
    closureTitle: CLO_TITLE,
    windowEditable: true,
    windowLockedReason: null,
    calendarEntryId: "e-clo",
    chosenScheduleId: "ov-1",
  } as unknown as SchedulePlan;
  const closureVersion = (over: Partial<Schedule> = {}): Schedule => ({
    id: "ov-1", name: CLO_TITLE, status: "COMPLETED", score: 10, createdAt: "2026-11-05T00:00:00Z", updatedAt: "2026-11-05T00:00:00Z", planType: "CLOSURE", schedulePlanId: "clo-plan", isChosen: true, ...over,
  });

  it("affiche « Modifier les dates de {closureTitle} » en regardant une fermeture modifiable (page autonome)", async () => {
    vi.mocked(listSchedules).mockResolvedValue([closureVersion()]);
    plansState.plans = [CLOSURE_PLAN];
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByRole("button", { name: datesName })).toBeInTheDocument();
  });

  it("ne l'affiche PAS sur le planning de SAISON (plan non-fermeture)", async () => {
    // Le plan de SAISON affiché (me.seasonPlan.id = "plan-1") servi windowEditable:true à DESSEIN :
    // seul le garde de TYPE (displayedClosurePlan ne retient qu'un plan CLOSURE) doit l'écarter. Sans
    // ce plan en state, displayedClosurePlan restait null quoi qu'il arrive et le test était vacuum
    // (falsifié : filtre de type retiré, test resté VERT) — il ne prouvait pas la discrimination.
    plansState.plans = [{ id: "plan-1", type: "SEASON", name: "Planning A", startDate: "2025-09-01", calendarEntryId: null, chosenScheduleId: null, windowEditable: true, windowLockedReason: null }];
    renderWithProviders(<PlanningPage />); // défaut = workVersion SEASON
    await screen.findByText("U11");
    expect(screen.queryByRole("button", { name: /^Modifier les dates/i })).not.toBeInTheDocument();
  });

  it("ne l'affiche PAS en vue EMBARQUÉE (le geste vit au cockpit / page autonome)", async () => {
    vi.mocked(listSchedules).mockResolvedValue([closureVersion({ isChosen: false })]);
    plansState.plans = [CLOSURE_PLAN];
    renderWithProviders(<PlanningPage embedded scopePlanId="clo-plan" />);
    await screen.findByText("U11");
    expect(screen.queryByRole("button", { name: /^Modifier les dates/i })).not.toBeInTheDocument();
  });

  it("ne l'affiche PAS quand la saison est ARCHIVÉE (lecture seule)", async () => {
    seasonState.isReadonly = true;
    vi.mocked(listSchedules).mockResolvedValue([closureVersion()]);
    plansState.plans = [CLOSURE_PLAN];
    usePlanningStore.setState({ selectedScheduleId: "ov-1" });
    renderWithProviders(<PlanningPage />);
    await screen.findByText("U11");
    expect(screen.queryByRole("button", { name: /^Modifier les dates/i })).not.toBeInTheDocument();
  });

  it("ne l'affiche PAS pendant une génération en vol (écran d'attente)", async () => {
    vi.mocked(listSchedules).mockResolvedValue([closureVersion({ id: "ov-gen", status: "GENERATING", isChosen: false })]);
    plansState.plans = [CLOSURE_PLAN];
    usePlanningStore.setState({ selectedScheduleId: "ov-gen" });
    renderWithProviders(<PlanningPage />);
    await screen.findByText(/Génération du planning/i);
    expect(screen.queryByRole("button", { name: /^Modifier les dates/i })).not.toBeInTheDocument();
  });
});

// Décision fondateur 2026-10-30 — le dialogue de validation NOMME ce qui manque (« U15 : 1 séance non
// placée »), y compris quand le manque vit dans un gymnase masqué de la période, où le panneau de
// diagnostics ne le montre pas. La validation reste permise : on assume en connaissance de cause.
describe("PlanningPage — le dialogue de validation nomme ce qui manque", () => {
  const blocked = (venueId: string) => ({ id: "blocked", scheduleId: SID, type: "blocked_by_reservation", severity: "WARNING" as const, teamId: "team-1", venueId, coachId: null, dayOfWeek: 5, startTime: "18:00", ruleKey: null, message: "Séance non placée.", suggestions: [], causes: [], openCandidates: null });

  beforeEach(() => {
    vi.mocked(listSchedules).mockResolvedValue(workVersion);
    vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U15", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
    vi.mocked(listVenues).mockResolvedValue([
      { id: "venue-1", name: "Gymnase Alpha", color: "#00aa00", canSplit: false, externalLabels: [] },
      { id: "venue-2", name: "Gymnase Beta", color: "#0000aa", canSplit: false, externalLabels: [] },
    ]);
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
  });

  async function openDialog(scopePlanId?: string) {
    const user = userEvent.setup();
    renderWithProviders(<PlanningPage embedded scopePlanId={scopePlanId} />);
    await user.click(await screen.findByRole("button", { name: "Valider" }));
    return within(await screen.findByRole("dialog", { name: "Valider le planning" }));
  }

  it("nomme l'équipe et le nombre de séances manquantes, et laisse valider", async () => {
    vi.mocked(getDiagnostics).mockResolvedValue([blocked("venue-1")]);

    const dialog = await openDialog();

    expect(dialog.getByText(/U15\s*:\s*1 séance non placée/)).toBeInTheDocument();
    expect(dialog.getByRole("button", { name: "Valider" })).toBeEnabled();
  });

  it("nomme aussi le manque d'un gymnase masqué pour la période", async () => {
    vi.mocked(listSchedules).mockResolvedValue([{ ...workVersion[0], name: "Période", planType: "HOLIDAY", schedulePlanId: "ete-plan" }]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Été", startDate: "2026-08-17", calendarEntryId: "e", chosenScheduleId: null }];
    conflictsState.data = makeConflicts({ disabledVenueIds: ["venue-2"] });
    vi.mocked(getDiagnostics).mockResolvedValue([blocked("venue-2")]);

    const dialog = await openDialog("ete-plan");

    expect(dialog.getByText(/U15\s*:\s*1 séance non placée/)).toBeInTheDocument();
    expect(dialog.getByRole("button", { name: "Valider" })).toBeEnabled();
  });

  it("TÉMOIN : une équipe qui a toutes ses séances n'est pas citée, même avec une alerte", async () => {
    vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U15", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, gender: null, level: null, maxSessionsPerDay: 1 }]);
    vi.mocked(getDiagnostics).mockResolvedValue([blocked("venue-1")]);

    const dialog = await openDialog();

    expect(dialog.queryByText(/non placée/)).not.toBeInTheDocument();
  });
});

/** Promesse : la version affichée, de travail ou de période, dit ses séances sans coach ; la page embarquée ne le répète pas. */
describe("PlanningPage — séances sans coach sur la version affichée", () => {
  const absence = { scheduleId: SID, dayOfWeek: 1, startTime: "18:00", venueName: "Nord", teamNames: ["U15"], coachNames: ["Anna Martin"] };
  const radar = { clubId: "club-1", seasonId: "s1", seasonPlanChosen: false, conflicts: [], relays: [], absences: [absence] };

  it("sur une version de travail non pointée : demandée pour CETTE version, et dite", async () => {
    vi.mocked(getPlacedConflicts).mockResolvedValue(radar);
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(PLANNING_TEXTS.absenceLine(absence))).toBeInTheDocument();
    expect(vi.mocked(getPlacedConflicts)).toHaveBeenCalledWith(SID);
  });

  it("sur une version de période : même bandeau", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Toussaint V1", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    vi.mocked(getPlacedConflicts).mockResolvedValue(radar);
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(PLANNING_TEXTS.absenceLine(absence))).toBeInTheDocument();
  });

  it("embarquée sur une période non pointée (seul chemin vers cette version) : même bandeau", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Toussaint V1", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    vi.mocked(getPlacedConflicts).mockResolvedValue(radar);
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);

    expect(await screen.findByText(PLANNING_TEXTS.absenceLine(absence))).toBeInTheDocument();
    expect(vi.mocked(getPlacedConflicts)).toHaveBeenCalledWith(SID);
  });

  it("témoin : aucune absence, aucun bandeau", async () => {
    vi.mocked(getPlacedConflicts).mockResolvedValue({ ...radar, absences: [] });
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);

    await vi.waitFor(() => expect(vi.mocked(getPlacedConflicts)).toHaveBeenCalled());
    expect(screen.queryByText(/sans coach/)).not.toBeInTheDocument();
  });
});

/**
 * Promesse (lot 12 PR 3) : hors de la version en vigueur, l'écran dit les conflits et les relais de la version
 * AFFICHÉE, pas ceux de la version en vigueur. Jumeau serveur : `TrainingPlacedConflictsApiTest::testConflictsAreThoseOfTheRequestedVersion`.
 */
describe("PlanningPage — conflits et relais de la version affichée", () => {
  const side = (team: string, venue: string) => ({ teamId: `t-${team}`, teamName: team, venueId: `v-${venue}`, venueName: venue, startTime: "18h00" });
  const ofWork = { personId: "anna", personName: "Anna Dupont", dayOfWeek: 2, first: side("U13F", "Gymnase B"), second: side("U11M1", "Gymnase A") };
  const ofInForce = { personId: "bob", personName: "Bob Martin", dayOfWeek: 4, first: side("U15", "Nord"), second: side("U17", "Sud") };
  const relay = { personId: "jules", personName: "Jules", lateMinutes: 30, adjointName: "Paul", dayOfWeek: 2, first: side("SENIORS", "Mont Blanc"), second: side("U21", "Louison Bobet") };
  const radarOf = (conflicts: typeof ofWork[], relays: typeof relay[]) => ({ clubId: "club-1", seasonId: "s1", seasonPlanChosen: true, absences: [], conflicts, relays });

  it("sur une version de travail : ses conflits et ses relais sont dits, ceux de la version en vigueur non", async () => {
    vi.mocked(getPlacedConflicts).mockImplementation((scheduleId?: string) => Promise.resolve(SID === scheduleId ? radarOf([ofWork], [relay]) : radarOf([ofInForce], [])));
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(placedConflictLabel(ofWork))).toBeInTheDocument();
    expect(screen.getByText(placedRelayLabel(relay))).toBeInTheDocument();
    expect(screen.queryByText(placedConflictLabel(ofInForce))).not.toBeInTheDocument();
  });

  it("sur une version de période : ses conflits sont dits", async () => {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Toussaint V1", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    vi.mocked(getPlacedConflicts).mockImplementation((scheduleId?: string) => Promise.resolve(SID === scheduleId ? radarOf([ofWork], []) : radarOf([], [])));
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);

    expect(await screen.findByText(placedConflictLabel(ofWork))).toBeInTheDocument();
  });
});

/**
 * Promesse (lot 2 PR 4) : le comblement est une sortie payante en Découverte — son bouton porte le
 * solde servi (« Combler automatiquement (N) »), à 0 il est désactivé et dit pourquoi ; hors
 * Découverte bridée (offre payante, bêta, démo : `creditsMax` nul), aucun compteur. Solde et verdict
 * viennent du SERVEUR (`/api/me`) ; le refus 403 reste la garde (`PlanEntitlementsTest`).
 */
describe("PlanningPage — « Combler automatiquement » porte le solde de crédits", () => {
  const decouverte = (used: number) => ({ planCode: "decouverte", planName: "Découverte", maxTeams: null, teamsUsed: 1, creditsMax: 10, creditsUsed: used, canGenerate: used < 10, canPlaceMatches: used < 10, canExportPdf: used < 10, seasonTransition: false });

  function renderPeriodAdrift() {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Reprise été V1", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Reprise d'été", startDate: "2026-08-17", calendarEntryId: "e-ete", chosenScheduleId: null }];
    vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
    vi.mocked(fillSchedule).mockResolvedValue({ id: "sched-fill" });
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    renderWithProviders(<PlanningPage />);
  }

  it("Découverte, 3 crédits restants : « Combler automatiquement (3) », actif", async () => {
    const user = userEvent.setup();
    meState.entitlements = decouverte(7);
    renderPeriodAdrift();

    const button = await screen.findByRole("button", { name: `${PLANNING_TEXTS.fillAutomatically} (3)` });
    expect(screen.getByText(PLANNING_TEXTS.fillHint)).toBeVisible();
    await user.click(button);

    await vi.waitFor(() => expect(vi.mocked(fillSchedule)).toHaveBeenCalledWith(SID));
  });

  it("Découverte, 0 crédit : « Combler automatiquement (0) » désactivé, la raison dite", async () => {
    const user = userEvent.setup();
    meState.entitlements = decouverte(10);
    renderPeriodAdrift();

    const button = await screen.findByRole("button", { name: `${PLANNING_TEXTS.fillAutomatically} (0)` });
    expect(button).toHaveAttribute("aria-disabled", "true");
    expect(button).toHaveAccessibleDescription(PLANNING_TEXTS.fillNoCreditLeft);
    await user.click(button);

    expect(vi.mocked(fillSchedule)).not.toHaveBeenCalled();
  });

  /**
   * Contrôle visuel lot 2 PR 4 — la raison du blocage s'écrit EN CLAIR à côté du bouton, pas
   * seulement au survol (`title`) ni pour un lecteur d'écran (le `<span sr-only>` de
   * `disabledReason`, que ce test écarte) ; le texte d'aide du cas nominal lui laisse la place.
   */
  it("Découverte, 0 crédit : la raison se lit à côté du bouton, à la place du texte d'aide", async () => {
    meState.entitlements = decouverte(10);
    renderPeriodAdrift();

    await screen.findByRole("button", { name: `${PLANNING_TEXTS.fillAutomatically} (0)` });
    const shown = screen.getAllByText(PLANNING_TEXTS.fillNoCreditLeft).filter((el) => !el.classList.contains("sr-only"));
    expect(shown).toHaveLength(1);
    expect(shown[0]).toBeVisible();
    expect(screen.queryByText(PLANNING_TEXTS.fillHint)).not.toBeInTheDocument();
  });

  it("offre payante, bêta ou démo (aucun pool) : le bouton n'a pas de compteur", async () => {
    meState.entitlements = { ...decouverte(0), planCode: "essentiel", planName: "Essentiel", creditsMax: null };
    renderPeriodAdrift();

    expect(await screen.findByRole("button", { name: PLANNING_TEXTS.fillAutomatically })).toBeEnabled();
    expect(screen.getByText(PLANNING_TEXTS.fillHint)).toBeVisible();
    expect(screen.queryByText(PLANNING_TEXTS.fillNoCreditLeft)).not.toBeInTheDocument();
  });
});

/** Promesse : un comblement refusé dit pourquoi, là où on l'a demandé, et mène au Récap ; jamais un toast qui disparaît. */
describe("PlanningPage — comblement refusé par un blocage", () => {
  const MOTIF = "Groupe U15, U13 : réservé sur 2 cases pour 1 séance commune — la génération échouera.";

  const rejection = (body: Record<string, unknown>) => {
    const error = new HTTPError(new Response(JSON.stringify(body), { status: 422, headers: { "content-type": "application/json" } }), new Request("http://localhost/api/schedules/x/fill"), {} as never);
    (error as unknown as { data?: unknown }).data = body;
    return Promise.reject(error);
  };

  async function clickFill(user: ReturnType<typeof userEvent.setup>) {
    await user.click(await screen.findByRole("button", { name: /Combler automatiquement/i }));
  }

  function renderPeriodAdrift() {
    vi.mocked(listSchedules).mockResolvedValue([
      { id: SID, name: "Reprise été V1", status: "COMPLETED", score: null, createdAt: "2026-01-01T00:00:00Z", updatedAt: "2026-01-01T00:00:00Z", planType: "HOLIDAY", schedulePlanId: "ete-plan" },
    ]);
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Reprise d'été", startDate: "2026-08-17", calendarEntryId: "e-ete", chosenScheduleId: null }];
    vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
    usePlanningStore.setState({ selectedScheduleId: SID, viewMode: "gymnase" });
    useToastStore.setState({ toasts: [] });
    renderWithProviders(<PlanningPage />);
  }

  it("Récap vert mais épingles bloquantes : bandeau avec le motif et le lien, pas de toast", async () => {
    const user = userEvent.setup();
    vi.mocked(fillSchedule).mockImplementation(() => rejection({ error: MOTIF, blocker: true }));
    renderPeriodAdrift();

    await clickFill(user);

    expect(await screen.findByText(PLANNING_TEXTS.fillBlocked(MOTIF))).toBeInTheDocument();
    expect(useToastStore.getState().toasts).toEqual([]);
  });

  it("le lien ouvre le Récap de CETTE période", async () => {
    const user = userEvent.setup();
    vi.mocked(fillSchedule).mockImplementation(() => rejection({ error: MOTIF, blocker: true }));
    renderPeriodAdrift();
    await clickFill(user);

    await user.click(await screen.findByRole("button", { name: PLANNING_TEXTS.seeRecap }));

    expect(useWizardStore.getState().calendarEntryId).toBe("e-ete");
    expect(navigate).toHaveBeenCalledWith("/wizard?step=recap");
  });

  it("un nouveau clic efface le motif précédent", async () => {
    const user = userEvent.setup();
    vi.mocked(fillSchedule).mockImplementationOnce(() => rejection({ error: MOTIF, blocker: true }));
    renderPeriodAdrift();
    await clickFill(user);
    await screen.findByText(PLANNING_TEXTS.fillBlocked(MOTIF));

    vi.mocked(fillSchedule).mockImplementation(() => new Promise(() => {}));
    await clickFill(user);

    await waitFor(() => expect(screen.queryByText(PLANNING_TEXTS.fillBlocked(MOTIF))).not.toBeInTheDocument());
  });

  it("témoin : un 422 sans blocage toaste encore, sans bandeau", async () => {
    const user = userEvent.setup();
    vi.mocked(fillSchedule).mockImplementation(() => rejection({ error: "Génération bloquée : trop de équipes (900, limite 200)." }));
    renderPeriodAdrift();

    await clickFill(user);

    await vi.waitFor(() => expect(useToastStore.getState().toasts.some((t) => "error" === t.variant)).toBe(true));
    expect(screen.queryByRole("button", { name: /Récapitulatif/ })).not.toBeInTheDocument();
  });
});

// Plan « version chargée » : une version non chargée se consulte, ne se modifie pas. Le serveur décide
// (`capabilities.canEdit`), la page affiche ; capacité absente = aucun motif, le serveur refusera seul.
describe("PlanningPage — version chargée", () => {
  const CAPS = { canDelete: false, canValidate: true, canLoad: true, versionsDeletedOnValidate: 0 };
  const LOADED_CAPS = { ...CAPS, canEdit: true, editBlockedReason: null };
  const NOT_LOADED_CAPS = { ...CAPS, canValidate: false, canEdit: false, editBlockedReason: "not_loaded_version" };
  const version = (id: string, createdAt: string, extra: Partial<Schedule> = {}): Schedule => ({ id, name: "Planning A", status: "COMPLETED", score: null, createdAt, updatedAt: createdAt, planType: "SEASON", schedulePlanId: "season-plan", ...extra });
  const older = (extra: Partial<Schedule> = {}) => version("v1", "2026-01-01T00:00:00Z", { capabilities: NOT_LOADED_CAPS, ...extra } as Partial<Schedule>);
  const loaded = (extra: Partial<Schedule> = {}) => version("v2", "2026-02-01T00:00:00Z", { isLiveContext: true, capabilities: LOADED_CAPS, ...extra } as Partial<Schedule>);

  const open = async (schedules: Schedule[], selected: string, embedded = true) => {
    vi.mocked(listSchedules).mockResolvedValue(schedules);
    usePlanningStore.setState({ selectedScheduleId: selected });
    renderWithProviders(<PlanningPage embedded={embedded} />);
    await screen.findByText("U11");
  };

  it("une version non chargée porte la bannière, et « Ouvrir la version chargée » y mène", async () => {
    const user = userEvent.setup();
    await open([older(), loaded()], "v1");

    expect(screen.getByText(PLANNING_TEXTS.notLoadedBanner("V1", "V2", true))).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: PLANNING_TEXTS.openLoadedVersion }));
    expect(usePlanningStore.getState().selectedScheduleId).toBe("v2");
  });

  it("version impossible à charger : la bannière dit le motif réel servi par le serveur", async () => {
    await open([older({ capabilities: { ...NOT_LOADED_CAPS, canLoad: false, loadBlockedReason: "Pas de photo." } } as Partial<Schedule>), loaded()], "v1");
    const banner = PLANNING_TEXTS.notLoadedBanner("V1", "V2", false, "Pas de photo.");
    expect(banner).toContain("Pas de photo.");
    expect(screen.getByText(banner)).toBeInTheDocument();
  });

  // Règle du fondateur : un geste grisé dit son motif en clair, sans survol. `title` et `sr-only` ne
  // comptent pas (visibleTextOccurrences). Une seule ligne par zone : la barre, puis la fiche.
  describe("le motif en clair", () => {
    const unloadable = () => older({ capabilities: { ...NOT_LOADED_CAPS, canLoad: false, loadBlockedReason: "Pas de photo." } } as Partial<Schedule>);

    it("version non chargée : la barre et la fiche disent chacune pourquoi leurs gestes sont grisés", async () => {
      const user = userEvent.setup();
      await open([older(), loaded()], "v1");
      expect(visibleTextOccurrences(PLANNING_TEXTS.notLoadedToolbarLine)).toHaveLength(1);

      await user.click(screen.getByText("U11"));
      await screen.findByRole("button", { name: /Déplacer/ });
      expect(visibleTextOccurrences(PLANNING_TEXTS.gesturesBlockedNotLoaded)).toHaveLength(1);
      expect(visibleTextOccurrences(PLANNING_TEXTS.notLoadedToolbarLine)).toHaveLength(1);
    });

    it("version impossible à charger : la fiche ne demande pas de la charger, elle dit le motif", async () => {
      const user = userEvent.setup();
      await open([unloadable(), loaded()], "v1");
      const line = PLANNING_TEXTS.cannotLoadLine("Pas de photo.");
      expect(visibleTextOccurrences(line)).toHaveLength(1);

      await user.click(screen.getByText("U11"));
      const move = await screen.findByRole("button", { name: /Déplacer/ });
      expect(move).toHaveAttribute("title", line);
      expect(visibleTextOccurrences(line)).toHaveLength(2);
      expect(screen.queryAllByText(PLANNING_TEXTS.gesturesBlockedNotLoaded)).toHaveLength(0);
    });

    it("« Combler » sur une période non source : la ligne de la barre le couvre, sans deuxième texte", async () => {
      await open(periodAdrift(), "p1");
      await screen.findByRole("button", { name: PLANNING_TEXTS.fillAutomatically });
      expect(visibleTextOccurrences(PLANNING_TEXTS.notLoadedToolbarLine)).toHaveLength(1);
      expect(visibleTextOccurrences(PLANNING_TEXTS.gesturesBlockedNotLoaded)).toHaveLength(0);
    });

    it("version chargée : aucune de ces lignes, ni dans la barre ni dans la fiche", async () => {
      const user = userEvent.setup();
      await open([older(), loaded()], "v2");
      await user.click(screen.getByText("U11"));
      await screen.findByRole("button", { name: /Déplacer/ });
      expect(visibleTextOccurrences(PLANNING_TEXTS.notLoadedToolbarLine)).toHaveLength(0);
      expect(visibleTextOccurrences(PLANNING_TEXTS.gesturesBlockedNotLoaded)).toHaveLength(0);
    });
  });

  // Plan de période : même bannière neutre qu'en saison, plus de « version antérieure ». Le mot suit
  // le titre de la page, « (V2 source) ».
  describe("version non source d'une période", () => {
    const NOT_SOURCE_CAPS = { ...NOT_LOADED_CAPS, canLoad: true };
    const period = (id: string, createdAt: string, extra: Record<string, unknown>) => version(id, createdAt, { planType: "CLOSURE", schedulePlanId: "ete-plan", ...extra } as Partial<Schedule>);
    const openPeriod = async (selected: string) => {
      vi.mocked(listSchedules).mockResolvedValue([
        period("p1", "2026-01-01T00:00:00Z", { capabilities: NOT_SOURCE_CAPS }),
        period("p2", "2026-02-01T00:00:00Z", { isLockSource: true, capabilities: LOADED_CAPS }),
        period("p3", "2026-03-01T00:00:00Z", { capabilities: NOT_SOURCE_CAPS }),
      ]);
      usePlanningStore.setState({ selectedScheduleId: selected });
      renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);
      await screen.findByText("U11");
    };

    it.each([
      ["antérieure à la source", "p1", "V1"],
      ["plus récente que la source", "p3", "V3"],
    ])("version %s : la bannière de consultation, et l'action ouvre la source", async (_case, selected, label) => {
      const user = userEvent.setup();
      await openPeriod(selected);

      expect(screen.getByText(PLANNING_TEXTS.notSourceBanner(label, "V2", true))).toBeInTheDocument();
      expect(screen.queryByText(PLANNING_TEXTS.earlierVersionNotice)).not.toBeInTheDocument();
      expect(screen.queryByRole("button", { name: PLANNING_TEXTS.openLatestVersion })).not.toBeInTheDocument();

      await user.click(screen.getByRole("button", { name: PLANNING_TEXTS.openSourceVersion }));
      expect(usePlanningStore.getState().selectedScheduleId).toBe("p2");
    });

    it("sur la version source : aucune bannière, même si une version plus récente existe", async () => {
      await openPeriod("p2");
      expect(screen.queryByRole("button", { name: PLANNING_TEXTS.openSourceVersion })).not.toBeInTheDocument();
      expect(screen.queryByText(PLANNING_TEXTS.earlierVersionNotice)).not.toBeInTheDocument();
      expect(screen.queryByRole("button", { name: PLANNING_TEXTS.openLatestVersion })).not.toBeInTheDocument();
      expect(visibleTextOccurrences(PLANNING_TEXTS.notLoadedToolbarLine)).toHaveLength(0);
    });
  });

  it("aucune bannière sur la version chargée", async () => {
    await open([older(), loaded()], "v2");
    expect(screen.queryByRole("button", { name: PLANNING_TEXTS.openLoadedVersion })).not.toBeInTheDocument();
  });

  it("aucune bannière de consultation sur une version en échec", async () => {
    await open([loaded(), version("v3", "2026-03-01T00:00:00Z", { status: "FAILED", capabilities: NOT_LOADED_CAPS } as Partial<Schedule>)], "v2");
    act(() => usePlanningStore.setState({ selectedScheduleId: "v3" }));
    await waitFor(() => expect(screen.queryByRole("button", { name: PLANNING_TEXTS.openLoadedVersion })).not.toBeInTheDocument());
  });

  it("« Ouvrir la dernière version » disparaît sur la version chargée, même plus ancienne", async () => {
    await open([version("v0", "2026-01-01T00:00:00Z", { isLiveContext: true, capabilities: LOADED_CAPS } as Partial<Schedule>), version("v9", "2026-06-01T00:00:00Z", { capabilities: NOT_LOADED_CAPS } as Partial<Schedule>)], "v0");
    expect(screen.queryByRole("button", { name: PLANNING_TEXTS.openLatestVersion })).not.toBeInTheDocument();
  });

  it("le signal « périmé » se tait sur une version non chargée", async () => {
    await open([older({ manuallyEditedSinceGeneration: true }), loaded()], "v1");
    expect(screen.queryByText(/il est périmé/)).not.toBeInTheDocument();
  });

  // « Combler » dérive une version : il suit la règle des autres gestes. Jumeau serveur :
  // LoadedVersionIsTheOnlyEditableTest::testFillingAPeriodVersionOtherThanTheSourceIsRefused.
  const periodAdrift = () => {
    plansState.plans = [{ id: "ete-plan", type: "HOLIDAY", name: "Reprise d'été", startDate: "2026-08-17", calendarEntryId: "e-ete", chosenScheduleId: null }];
    vi.mocked(listTeams).mockResolvedValue([{ id: "team-1", name: "U11", sportCategoryId: "cat-1", priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 2, gender: null, level: null, maxSessionsPerDay: 1 }]);
    vi.mocked(fillSchedule).mockClear();
    vi.mocked(fillSchedule).mockResolvedValue({ id: "sched-fill" });
    return [
      version("p1", "2026-01-01T00:00:00Z", { planType: "HOLIDAY", schedulePlanId: "ete-plan", capabilities: NOT_LOADED_CAPS } as Partial<Schedule>),
      version("p2", "2026-02-01T00:00:00Z", { planType: "HOLIDAY", schedulePlanId: "ete-plan", isLockSource: true, capabilities: LOADED_CAPS } as Partial<Schedule>),
    ];
  };

  it("« Combler » est grisé avec son motif sur une version de période non source, et n'appelle rien", async () => {
    const user = userEvent.setup();
    await open(periodAdrift(), "p1");

    const fill = await screen.findByRole("button", { name: PLANNING_TEXTS.fillAutomatically });
    expect(fill).toHaveAttribute("aria-disabled", "true");
    expect(fill).toHaveAttribute("title", PLANNING_TEXTS.gesturesBlockedNotLoaded);
    await user.click(fill);
    expect(vi.mocked(fillSchedule)).not.toHaveBeenCalled();
  });

  it("« Combler » reste actif sur la version source de la période", async () => {
    const user = userEvent.setup();
    await open(periodAdrift(), "p2");

    const fill = await screen.findByRole("button", { name: PLANNING_TEXTS.fillAutomatically });
    expect(fill).not.toHaveAttribute("aria-disabled");
    await user.click(fill);
    await vi.waitFor(() => expect(vi.mocked(fillSchedule)).toHaveBeenCalledWith("p2"));
  });

  it("les gestes de la fiche sont grisés sur une version non chargée, avec le motif", async () => {
    const user = userEvent.setup();
    await open([older(), loaded()], "v1");

    await user.click(screen.getByText("U11"));

    const move = await screen.findByRole("button", { name: /Déplacer/ });
    expect(move).toHaveAttribute("aria-disabled", "true");
    expect(move).toHaveAttribute("title", PLANNING_TEXTS.gesturesBlockedNotLoaded);
  });

  it("capacité absente : aucun motif inventé, les gestes restent offerts", async () => {
    const user = userEvent.setup();
    await open([older({ capabilities: null }), loaded()], "v1");

    await user.click(screen.getByText("U11"));

    expect(await screen.findByRole("button", { name: /Déplacer/ })).not.toHaveAttribute("aria-disabled");
  });

  describe("regenerateDisabled lit la version chargée", () => {
    const regenerateButton = () => screen.getByRole("button", { name: /^Régénérer/ });

    it("données identiques à la chargée : grisé, même si la version regardée diverge", async () => {
      vi.mocked(getStructureHash).mockResolvedValue({ currentStructureHash: "same", unsavedSettings: false });
      await open([older({ snapshotHash: "other" }), loaded({ snapshotHash: "same" })], "v1");
      await waitFor(() => expect(regenerateButton()).toBeDisabled());
    });

    it("données différentes de la chargée : actif, même si la version regardée coïncide", async () => {
      vi.mocked(getStructureHash).mockResolvedValue({ currentStructureHash: "same", unsavedSettings: false });
      await open([older({ snapshotHash: "same" }), loaded({ snapshotHash: "other" })], "v1");
      await waitFor(() => expect(vi.mocked(getStructureHash)).toHaveBeenCalled());
      expect(regenerateButton()).toBeEnabled();
    });
  });

  it("le titre nomme la version chargée, en saison", async () => {
    expect(PLANNING_TEXTS.loadedVersionSuffix("V2")).toBe("(V2 chargée)");
    await open([older(), loaded()], "v1");
    expect(screen.getByRole("heading", { level: 1, name: new RegExp(PLANNING_TEXTS.loadedVersionSuffix("V2").replace(/[()]/g, "\\$&")) })).toBeInTheDocument();
  });

  it("le titre nomme la version source, en période", async () => {
    expect(PLANNING_TEXTS.sourceVersionSuffix("V2")).toBe("(V2 source)");
    const period = (id: string, createdAt: string, extra: Partial<Schedule>) => version(id, createdAt, { planType: "CLOSURE", schedulePlanId: "ete-plan", ...extra });
    vi.mocked(listSchedules).mockResolvedValue([period("p1", "2026-01-01T00:00:00Z", { capabilities: NOT_LOADED_CAPS } as Partial<Schedule>), period("p2", "2026-02-01T00:00:00Z", { isLockSource: true, capabilities: LOADED_CAPS } as Partial<Schedule>)]);
    usePlanningStore.setState({ selectedScheduleId: "p1" });
    renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);
    await screen.findByText("U11");
    expect(screen.getByRole("heading", { level: 1, name: new RegExp(PLANNING_TEXTS.sourceVersionSuffix("V2").replace(/[()]/g, "\\$&")) })).toBeInTheDocument();
  });

  describe("Régénérer depuis une autre version que la chargée", () => {
    it.each([
      [{ hardLockCount: 2, canLoad: true }],
      [{ hardLockCount: 0, canLoad: true }],
      [{ hardLockCount: 2, canLoad: false }],
      [{ hardLockCount: 0, canLoad: false }],
    ])("le dialogue dit la version de départ : %j", async ({ hardLockCount, canLoad }) => {
      const user = userEvent.setup();
      await open([older({ hardLockCount, capabilities: { ...NOT_LOADED_CAPS, canLoad } } as Partial<Schedule>), loaded({ hardLockCount: 3, snapshotHash: "x" })], "v1");

      await user.click(screen.getByRole("button", { name: /^Régénérer/ }));

      expect(await screen.findByText(PLANNING_TEXTS.regenerateFromLoadedDescription({ viewed: "V1", loaded: "V2", lockCount: 3, viewedHasLocks: hardLockCount > 0, canLoad }))).toBeInTheDocument();
      expect(vi.mocked(regenerate)).not.toHaveBeenCalled();
    });

    it("confirmer lance, annonce la version de départ et retient le lancement pour la session", async () => {
      const user = userEvent.setup();
      vi.mocked(regenerate).mockClear();
      await open([older(), loaded({ hardLockCount: 3 })], "v1");

      await user.click(screen.getByRole("button", { name: /^Régénérer/ }));
      await user.click(await screen.findByRole("button", { name: PLANNING_TEXTS.regenerateFromLoadedConfirm("V2") }));

      await waitFor(() => expect(vi.mocked(regenerate)).toHaveBeenCalled());
      await waitFor(() => expect(useToastStore.getState().toasts.map((t) => t.message)).toContain(PLANNING_TEXTS.regenerateFromLoadedToast("V2")));
      expect(usePlanningStore.getState().sessionLaunchedScheduleId).toBe("regen-new");
    });

    it("sur la version chargée, pas de dialogue", async () => {
      const user = userEvent.setup();
      vi.mocked(regenerate).mockClear();
      await open([older(), loaded()], "v2");

      await user.click(screen.getByRole("button", { name: /^Régénérer/ }));

      await waitFor(() => expect(vi.mocked(regenerate)).toHaveBeenCalled());
    });
  });

  // D1 — « Régénérer » prévient avant de perdre des retouches : la version de DÉPART (saison : la chargée ;
  // période : la source) est marquée « modifiée à la main » → un dialogue, jamais un lancement direct.
  // Non marquée → appel direct (témoin : « sur la version chargée, pas de dialogue » ci-dessus).
  describe("Régénérer une version de départ modifiée à la main", () => {
    // Dans ces décors, aucun autre dialogue ne s'ouvre au clic sur « Régénérer » : le seul dialogue est l'avertissement.
    const editedDialog = () => screen.findByRole("dialog");
    // Le dialogue a deux boutons : « Annuler » (libellé par défaut de ConfirmDialog) et la confirmation.
    const confirmIn = (dialog: HTMLElement): HTMLElement => {
      const confirm = within(dialog).getAllByRole("button").find((button) => "Annuler" !== button.textContent);
      if (undefined === confirm) {
        throw new Error("le dialogue n'offre aucune confirmation");
      }
      return confirm;
    };

    beforeEach(() => {
      vi.mocked(regenerate).mockClear();
      vi.mocked(createOverlayVersion).mockClear();
    });

    it("saison : le dialogue s'ouvre, « Annuler » ne lance rien", async () => {
      const user = userEvent.setup();
      await open([older(), loaded({ manuallyEditedSinceGeneration: true })], "v2");

      await user.click(screen.getByRole("button", { name: /^Régénérer/ }));
      const dialog = await editedDialog();
      expect(vi.mocked(regenerate)).not.toHaveBeenCalled();

      await user.click(within(dialog).getByRole("button", { name: "Annuler" }));
      await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
      expect(vi.mocked(regenerate)).not.toHaveBeenCalled();
    });

    it("saison : « Régénérer quand même » lance la régénération une fois", async () => {
      const user = userEvent.setup();
      await open([older(), loaded({ manuallyEditedSinceGeneration: true })], "v2");

      await user.click(screen.getByRole("button", { name: /^Régénérer/ }));
      await user.click(confirmIn(await editedDialog()));

      await waitFor(() => expect(vi.mocked(regenerate)).toHaveBeenCalledTimes(1));
      expect(vi.mocked(regenerate)).toHaveBeenCalledWith("v2");
    });

    it("saison, version en échec regardée : le marqueur lu est celui de la chargée, que le dialogue nomme", async () => {
      const user = userEvent.setup();
      await open([older(), loaded({ manuallyEditedSinceGeneration: true }), version("v3", "2026-03-01T00:00:00Z", { status: "FAILED", capabilities: NOT_LOADED_CAPS } as Partial<Schedule>)], "v2");
      act(() => usePlanningStore.setState({ selectedScheduleId: "v3" }));

      await user.click(await screen.findByRole("button", { name: /^Régénérer/ }));

      const dialog = await editedDialog();
      // La version nommée est la version de départ (V2, chargée), jamais la version regardée (V3, en échec).
      expect(within(dialog).getAllByText(/\bV2\b/).length).toBeGreaterThan(0);
      expect(within(dialog).queryByText(/\bV3\b/)).not.toBeInTheDocument();
      expect(vi.mocked(regenerate)).not.toHaveBeenCalled();

      // Confirmer lance l'appel d'aujourd'hui, depuis la version regardée (le serveur repart de la chargée).
      await user.click(confirmIn(dialog));
      await waitFor(() => expect(vi.mocked(regenerate)).toHaveBeenCalledTimes(1));
      expect(vi.mocked(regenerate)).toHaveBeenCalledWith("v3");
    });

    it("saison, version en échec regardée, chargée NON marquée : appel direct, sans dialogue", async () => {
      const user = userEvent.setup();
      await open([older(), loaded(), version("v3", "2026-03-01T00:00:00Z", { status: "FAILED", manuallyEditedSinceGeneration: true, capabilities: NOT_LOADED_CAPS } as Partial<Schedule>)], "v2");
      act(() => usePlanningStore.setState({ selectedScheduleId: "v3" }));

      await user.click(await screen.findByRole("button", { name: /^Régénérer/ }));

      await waitFor(() => expect(vi.mocked(regenerate)).toHaveBeenCalledTimes(1));
      // Lancé depuis la version regardée (v3) : le marqueur de v3 n'a pas compté, celui de la chargée seul.
      expect(vi.mocked(regenerate)).toHaveBeenCalledWith("v3");
      expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    });

    describe("période", () => {
      const period = (id: string, createdAt: string, extra: Record<string, unknown>) => version(id, createdAt, { planType: "CLOSURE", schedulePlanId: "ete-plan", ...extra } as Partial<Schedule>);
      const openSource = async () => {
        vi.mocked(listSchedules).mockResolvedValue([period("p1", "2026-01-01T00:00:00Z", { isLockSource: true, manuallyEditedSinceGeneration: true, capabilities: LOADED_CAPS })]);
        plansState.plans = [{ id: "ete-plan", type: "CLOSURE", name: "Ajustement gymnase", startDate: "2026-09-07", calendarEntryId: "e-ete", chosenScheduleId: null }];
        usePlanningStore.setState({ selectedScheduleId: "p1" });
        renderWithProviders(<PlanningPage embedded scopePlanId="ete-plan" />);
        await screen.findByText("U11");
      };

      it("source marquée : le dialogue s'ouvre, « Annuler » ne lance rien", async () => {
        const user = userEvent.setup();
        await openSource();

        await user.click(screen.getByRole("button", { name: /^Régénérer/ }));
        const dialog = await editedDialog();
        await user.click(within(dialog).getByRole("button", { name: "Annuler" }));

        await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
        expect(vi.mocked(createOverlayVersion)).not.toHaveBeenCalled();
      });

      it("source marquée : « Régénérer quand même » lance la régénération de la période une fois", async () => {
        const user = userEvent.setup();
        await openSource();

        await user.click(screen.getByRole("button", { name: /^Régénérer/ }));
        await user.click(confirmIn(await editedDialog()));

        await waitFor(() => expect(vi.mocked(createOverlayVersion)).toHaveBeenCalledTimes(1));
        expect(vi.mocked(createOverlayVersion)).toHaveBeenCalledWith("ete-plan");
      });
    });
  });

  it("le dialogue « Charger » a toujours une description, même sans compte d'équipes", async () => {
    const user = userEvent.setup();
    await open([older({ generatedTeamCount: null } as Partial<Schedule>), loaded()], "v1");

    await user.click(screen.getByRole("button", { name: /Charger cette version/ }));

    expect(await screen.findByText(PLANNING_TEXTS.loadVersionDescription)).toBeInTheDocument();
  });
});
