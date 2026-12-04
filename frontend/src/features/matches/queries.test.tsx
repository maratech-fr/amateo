import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, renderHook, waitFor as rtlWaitFor } from "@testing-library/react";
import { HTTPError, TimeoutError } from "ky";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { teamsKey } from "@/shared/structure/teams";
import * as structureApi from "@/shared/structure/api";
import * as matchesApi from "./api";
import { MATCHES_EXPORT_TEXTS } from "./texts/export";
import {
  useExportFixturesPdf,
  useAnalyzeFbiFixtures,
  useApplyFfbbRencontres,
  useAttachVenueLabel,
  useClearConflictResolution,
  useCompetitions,
  useConflicts,
  useCreateTeamMatchHabit,
  useDeadlineOutlook,
  useCreateVenueMatchWindow,
  useDeleteFixture,
  useDeleteVenueMatchWindow,
  useDetachVenueLabel,
  useFfbbSalles,
  useFixtures,
  useImportFbiFixtures,
  useLatestFbiIngestion,
  useLeagueValidationOutlook,
  useOpponentTravel,
  usePlaceFixture,
  usePlaceMatches,
  usePlacementRun,
  useResolveOpponentTravel,
  useAddOpponentVenue,
  useDeleteVenueLink,
  usePairOpponentVenueLabel,
  useRepointVenueLink,
  useSetConflictResolution,
  useSetEntryDeadlines,
  useVenueSuggestions,
  useSportCategoryDurations,
  useSwapFixtures,
  useTeamMatchHabits,
  useUpdateOpponents,
  useUpdateSportCategoryDuration,
  useVenueMatchWindows,
  useVenueLabelInventory,
  useCreateTeamLink,
  usePlanTeamLinks,
  useTeamLinks,
  useUpdatePlanTeamLink,
} from "./queries";
import { useVenues } from "@/shared/structure/venues";

// FRT-20 (2ᵉ tranche) — on n'exerce QUE `queries.ts` : le module voisin `./api` est le SEUL
// double (patron vivant du dépôt, cf. wizard/queries.test.tsx & cockpit/queries.test.tsx). Les
// VRAIS hooks sont montés sur un vrai QueryClient : pour la classe de bug qu'on chasse
// (invalidation qui n'atteint pas le lecteur réel), un espion sur `invalidateQueries` ne suffit
// pas — il prouve l'appel, pas l'EFFET. Donc ici la majorité des cas montent le lecteur (la
// query) ET la mutation sur le MÊME client, déclenchent la mutation, et assertent que le
// lecteur REFETCHE (sa fn `./api` est rappelée une 2ᵉ fois). L'espion ne sert qu'aux clés
// secondaires (p. ex. `teamsKey`, dont aucun lecteur ne vit dans ce module).
vi.mock("./api", () => ({
  getFixtures: vi.fn().mockResolvedValue([]),
  getConflicts: vi.fn().mockResolvedValue({ clubId: "c", seasonId: null, conflicts: [], seasonPlanChosen: true }),
  getCompetitions: vi.fn().mockResolvedValue([]),
  getOpponentTravel: vi.fn().mockResolvedValue({ clubGeolocated: true, opponents: [] }),
  getTeamMatchHabits: vi.fn().mockResolvedValue([]),
  getLatestFbiIngestion: vi.fn().mockResolvedValue({ latest: null }),
  getVenueMatchWindows: vi.fn().mockResolvedValue([]),
  getSportCategoryDurations: vi.fn().mockResolvedValue([]),
  listFfbbSalles: vi.fn().mockResolvedValue({ postalCode: null, salles: [] }),
  getVenueSuggestions: vi.fn().mockResolvedValue([]),
  getLeagueValidationOutlook: vi.fn().mockResolvedValue({ matured: [], toTreat: [], missingDeadline: [], totalValidatable: 0, swept: 0 }),
  getDeadlineOutlook: vi.fn().mockResolvedValue({ windows: [], fbiTodo: { toEnter: 0, toCorrect: 0 }, toConfirmCount: 0, swept: 0 }),

  deleteFixture: vi.fn().mockResolvedValue(undefined),
  placeFixture: vi.fn().mockResolvedValue({}),
  placeMatches: vi.fn().mockResolvedValue({ accepted: true, runId: "run-1", status: "PENDING" }),
  getPlacementRun: vi.fn().mockResolvedValue({ run: null }),
  addOpponentVenue: vi.fn().mockResolvedValue({ id: "l1", opponentOrganismeCode: "ORG9", fbiLabel: "SALLE X", label: "Salle X", externalRef: null, source: "MANUAL", travelMinutes: 10, targetFixtureCount: 1 }),
  pairOpponentVenueLabel: vi.fn().mockResolvedValue({ id: "l2", opponentOrganismeCode: "ORG9", fbiLabel: "SALLE Y", label: "Salle Y", externalRef: null, source: "MANUAL", travelMinutes: 10, targetFixtureCount: 1 }),
  repointVenueLink: vi.fn().mockResolvedValue({ id: "l1", opponentOrganismeCode: "ORG9", fbiLabel: "SALLE X", label: "Salle Z", externalRef: null, source: "MANUAL", travelMinutes: 10, targetFixtureCount: 2 }),
  deleteVenueLink: vi.fn().mockResolvedValue(null),
  resolveOpponentTravel: vi.fn().mockResolvedValue({ queued: true, alreadyRunning: false }),
  resolveOpponents: vi.fn().mockResolvedValue({ resolved: 12, unresolved: [], skipped: 0, stamped: 40 }),
  refreshOpponents: vi.fn().mockResolvedValue({
    codes: { resolved: 12, unresolved: [], skipped: 0, stamped: 40 },
    autoLocated: { located: 8, ambiguous: 0, unmatched: 0, skipped: 0 },
    travel: { queued: true, alreadyRunning: false, pending: 40 },
    failedSteps: [],
  }),
  createTeamMatchHabit: vi.fn().mockResolvedValue({ id: "h1", teamId: "t", dayOfWeek: 6, kickoffTime: "18:00", venueId: null, week: "A" }),
  setEntryDeadlines: vi.fn().mockResolvedValue({ updated: [], deadline: null }),
  swapFixtures: vi.fn().mockResolvedValue(undefined),
  analyzeFbiFixtures: vi.fn().mockResolvedValue({ divisions: [], totalRows: 0, exempted: 0, errors: [], deviations: [] }),
  importFbiFixtures: vi.fn().mockResolvedValue({
    message: "", created: 0, updated: 0, unchanged: 0, restored: 0, exempted: 0, errors: [], warnings: [], unmappedDivisions: [], completeness: [], unresolvedDeviations: [], leagueValidated: 0, depositedAt: "2026-08-28",
  }),
  applyFfbbRencontres: vi.fn().mockResolvedValue({ created: 0, updated: 0, unresolvedDeviations: [], depositedAt: "2026-08-28" }),
  updateSportCategoryDuration: vi.fn().mockResolvedValue({ id: "s1", sportId: "sp", name: "U11", matchMinutes: 40, warmupMinutes: 10, defaultMatchMinutes: 40, defaultWarmupMinutes: 10 }),
  createVenueMatchWindow: vi.fn().mockResolvedValue({ id: "w1", venueId: "v", dayOfWeek: 6, startTime: "14:00", endTime: "20:00" }),
  deleteVenueMatchWindow: vi.fn().mockResolvedValue(undefined),
  attachVenueLabel: vi.fn().mockResolvedValue({ venueId: "v1", label: "GYMNASE MATEO", attached: 1 }),
  detachVenueLabel: vi.fn().mockResolvedValue(undefined),
  getVenueLabelInventory: vi.fn().mockResolvedValue([]),
  putConflictResolution: vi.fn().mockResolvedValue({ fingerprint: "fp-1", resolution: { status: "DEROGATION_REQUESTED", note: null, updatedAt: "2026-10-03T20:45:00+02:00" } }),
  deleteConflictResolution: vi.fn().mockResolvedValue(undefined),
  exportFixturesPdf: vi.fn(),
  getTeamLinks: vi.fn().mockResolvedValue([]),
  createTeamLink: vi.fn().mockResolvedValue({ id: "l1", teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED" }),
  getPlanTeamLinks: vi.fn().mockResolvedValue([]),
  updatePlanTeamLink: vi.fn().mockResolvedValue({ id: "pl1", schedulePlanId: "plan-1", teamLinkId: "l1", participates: false, trainingIntensity: "PREFERRED" }),
}));
vi.mock("@/shared/structure/api", () => ({
  listVenues: vi.fn().mockResolvedValue([]),
}));

// La barre de toasts est mockée pour ces cas (aucun autre test du fichier ne l'asserte) :
// « Mettre à jour les adversaires » résume ses étapes réussies dans UN toast de succès, et
// signale l'échec d'une étape sans interrompre la suivante.
const toastMock = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock("@/shared/stores/toastStore", () => ({ toast: toastMock }));

const downloadBlobMock = vi.hoisted(() => vi.fn());
vi.mock("@/shared/lib/download", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/lib/download")>()),
  downloadBlob: downloadBlobMock,
}));

/** Une HTTPError ky d'un statut donné portant `data` = le corps parsé (ce que lit `errorMessage`). */
function httpError(status: number, data: unknown): HTTPError {
  return Object.assign(Object.create(HTTPError.prototype) as HTTPError, {
    data,
    response: { status, headers: new Headers() } as Response,
  });
}

function makeClient(): QueryClient {
  return new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
}

/**
 * `renderHook` ne touche pas le DOM : `waitFor` n'est réveillé que par son sondage, 50 ms par
 * défaut, et chaque attente qui ne passe pas du premier coup coûte ce pas. Sondage à 5 ms, même
 * délai maximal : l'assertion attendue est la même, elle est constatée plus tôt.
 */
const waitFor: typeof rtlWaitFor = (callback, options) => rtlWaitFor(callback, { interval: 5, ...options });

function wrapperFor(client: QueryClient) {
  return ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  vi.clearAllMocks();
});

// ─────────────────────────────────────────────────────────────────────────────
// 1. EFFET RÉEL — le radar de conflits est bien ATTEINT par les écritures qui le nourrissent
//
// `useConflicts` lit ['fixtures','conflicts']. TanStack invalide PAR PRÉFIXE : invalider
// ['fixtures'] atteint donc AUSSI ['fixtures','conflicts'] (préfixe plus court → query plus
// longue). C'est le sens qui compte, on le PROUVE en montant le vrai lecteur, pas en supposant.
// ─────────────────────────────────────────────────────────────────────────────

describe("matches queries — le radar de conflits est réellement rafraîchi (effet, pas espion)", () => {
  it("une écriture de rencontre (useDeleteFixture) refetche la LISTE ['fixtures'] ET le radar ['fixtures','conflicts'] (préfixe), + engage la clé des équipes", async () => {
    const client = makeClient();
    const spy = vi.spyOn(client, "invalidateQueries");
    const { result } = renderHook(
      () => ({ fixtures: useFixtures(), conflicts: useConflicts(), del: useDeleteFixture() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.conflicts.isSuccess).toBe(true));
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(1);
    expect(matchesApi.getConflicts).toHaveBeenCalledTimes(1);

    result.current.del.mutate("f1");

    await waitFor(() => expect(result.current.del.isSuccess).toBe(true));
    // Les DEUX lecteurs vivants refetchent : la liste ET le radar. Si `invalidateFixtures`
    // n'invalidait que le radar (ou une clé fantôme), l'un des deux resterait à 1.
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(2));
    // L'engagement d'équipe (isEngaged) ne voyage QUE dans la liste des équipes (`teamsKey`) — aucun lecteur
    // de ce module ne l'expose, donc c'est le seul cas où l'espion est la bonne preuve.
    expect(spy).toHaveBeenCalledWith({ queryKey: teamsKey });
  });

  it("usePlaceMatches (rail async) invalide le RUN de placement — le lecteur du run refetche (l'écran passe en « en cours »)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ run: usePlacementRun(), place: usePlaceMatches() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.run.isSuccess).toBe(true));
    expect(matchesApi.getPlacementRun).toHaveBeenCalledTimes(1);

    result.current.place.mutate(undefined as never);

    // onSettled invalide ['fixtures','placement-run'] : le lecteur du run relit (2ᵉ appel).
    await waitFor(() => expect(result.current.place.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getPlacementRun).toHaveBeenCalledTimes(2));
  });
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. EFFET RÉEL — le radar SPATIAL (trajet adverse) : les 3 chemins atteignent la même donnée
//    (zone à risque #4 : « un seul qui oublie et la carte ment »).
// ─────────────────────────────────────────────────────────────────────────────

describe("matches queries — trajet adverse : les 3 écritures rafraîchissent trajet ET conflits", () => {
  it("useAddOpponentVenue refetche ['opponents','travel'] ET les fixtures (le chip du calendrier)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ travel: useOpponentTravel(), fixtures: useFixtures(), add: useAddOpponentVenue() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.travel.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));

    const input = { code: "ORG9", venueLabel: "Salle X", venueExternalRef: null, latitude: 45.7, longitude: 4.8 };
    result.current.add.mutate(input);

    await waitFor(() => expect(result.current.add.isSuccess).toBe(true));
    expect(matchesApi.addOpponentVenue).toHaveBeenCalledWith(input);
    await waitFor(() => expect(matchesApi.getOpponentTravel).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
  });

  it("usePairOpponentVenueLabel invalide AUSSI les suggestions partagées du code", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ suggestions: useVenueSuggestions("ORG9"), pair: usePairOpponentVenueLabel() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.suggestions.isSuccess).toBe(true));
    expect(matchesApi.getVenueSuggestions).toHaveBeenCalledTimes(1);

    result.current.pair.mutate({ code: "ORG9", fbiLabel: "SALLE Y", venueLabel: "Salle Y", venueExternalRef: null, latitude: 45.7, longitude: 4.8 });

    await waitFor(() => expect(result.current.pair.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getVenueSuggestions).toHaveBeenCalledTimes(2));
  });

  it("useRepointVenueLink (fusion) refetche trajet + suggestions du code servi par la réponse", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ travel: useOpponentTravel(), suggestions: useVenueSuggestions("ORG9"), repoint: useRepointVenueLink() }),
      { wrapper: wrapperFor(client) },
    );
    await waitFor(() => expect(result.current.travel.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.suggestions.isSuccess).toBe(true));

    result.current.repoint.mutate({ id: "l1", venueLabel: "Salle Z", venueExternalRef: null, latitude: 45.7, longitude: 4.8 });

    await waitFor(() => expect(result.current.repoint.isSuccess).toBe(true));
    expect(matchesApi.repointVenueLink).toHaveBeenCalled();
    await waitFor(() => expect(matchesApi.getOpponentTravel).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getVenueSuggestions).toHaveBeenCalledTimes(2));
  });

  it("useDeleteVenueLink retire le lien puis refetche trajet + adversaires", async () => {
    const client = makeClient();
    const { result } = renderHook(() => ({ travel: useOpponentTravel(), del: useDeleteVenueLink() }), { wrapper: wrapperFor(client) });
    await waitFor(() => expect(result.current.travel.isSuccess).toBe(true));

    result.current.del.mutate("l1");

    await waitFor(() => expect(result.current.del.isSuccess).toBe(true));
    expect(matchesApi.deleteVenueLink).toHaveBeenCalledWith("l1");
    await waitFor(() => expect(matchesApi.getOpponentTravel).toHaveBeenCalledTimes(2));
  });

  it("useResolveOpponentTravel (C6 : dispatch async) refetche trajet ET radar, annonce un calcul LANCÉ", async () => {
    toastMock.success.mockClear();
    const client = makeClient();
    const { result } = renderHook(
      () => ({ travel: useOpponentTravel(), conflicts: useConflicts(), resolve: useResolveOpponentTravel() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.travel.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.conflicts.isSuccess).toBe(true));

    result.current.resolve.mutate(undefined as never);

    await waitFor(() => expect(result.current.resolve.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getOpponentTravel).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(2));
    // C6 — le POST est async (`{queued}`) : on annonce que le CALCUL est LANCÉ, jamais un compte
    // de trajets « recalculés » qu'on n'a pas encore.
    expect(toastMock.success).toHaveBeenCalledWith("Calcul des trajets manquants lancé.");
  });

  it("useUpdateOpponents (PR 2b) : UN seul appel refreshOpponents, refetche fixtures + trajet, UN toast à trois passes", async () => {
    toastMock.success.mockClear();
    toastMock.error.mockClear();
    const client = makeClient();
    const { result } = renderHook(
      () => ({ fixtures: useFixtures(), travel: useOpponentTravel(), update: useUpdateOpponents() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.travel.isSuccess).toBe(true));

    act(() => result.current.update.run());

    await waitFor(() => expect("idle" === result.current.update.step).toBe(true));
    // UN SEUL appel serveur remplace les deux gestes de la PR 2a.
    expect(matchesApi.refreshOpponents).toHaveBeenCalledTimes(1);
    expect(matchesApi.resolveOpponents).not.toHaveBeenCalled();
    expect(matchesApi.resolveOpponentTravel).not.toHaveBeenCalled();
    // Les lecteurs réels ont refetché (fixtures estampillées + trajet).
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getOpponentTravel).toHaveBeenCalledTimes(2));
    // UN seul toast de succès, résumant les TROIS passes.
    expect(toastMock.success).toHaveBeenCalledTimes(1);
    expect(toastMock.success).toHaveBeenCalledWith("12 codes retrouvés · 8 gymnases localisés · calcul de 40 trajets lancé");
  });

  it("useUpdateOpponents : une passe en échec (failedSteps) → toast d'erreur parlant, aucun succès, données rafraîchies quand même", async () => {
    toastMock.success.mockClear();
    toastMock.error.mockClear();
    vi.mocked(matchesApi.refreshOpponents).mockResolvedValueOnce({
      codes: { resolved: 0, unresolved: [], skipped: 0, stamped: 0 },
      autoLocated: { located: 0, ambiguous: 0, unmatched: 0, skipped: 0 },
      travel: { queued: true, alreadyRunning: false, pending: 0 },
      failedSteps: ["codes"],
    });
    const client = makeClient();
    const invalidate = vi.spyOn(client, "invalidateQueries");
    const { result } = renderHook(() => ({ update: useUpdateOpponents() }), { wrapper: wrapperFor(client) });

    act(() => result.current.update.run());

    await waitFor(() => expect("idle" === result.current.update.step).toBe(true));
    // 200 mensonger évité : l'étape échouée est nommée en clair, aucun succès.
    expect(toastMock.error).toHaveBeenCalledTimes(1);
    expect(toastMock.error).toHaveBeenCalledWith("Mise à jour interrompue à l'étape codes — réessayez.");
    expect(toastMock.success).not.toHaveBeenCalled();
    // Le serveur a pu écrire partiellement : on invalide quand même.
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ["fixtures"] });
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ["opponents"] });
  });

  it("useUpdateOpponents : des CODES non retrouvés s'annoncent « (m en échec) » dans le toast de succès", async () => {
    toastMock.success.mockClear();
    toastMock.error.mockClear();
    vi.mocked(matchesApi.refreshOpponents).mockResolvedValueOnce({
      codes: { resolved: 5, unresolved: ["Adverse X"], skipped: 0, stamped: 5 },
      autoLocated: { located: 3, ambiguous: 0, unmatched: 0, skipped: 0 },
      // C6 — les trajets partent au worker : leur échec se lit ensuite dans `travelStatus`,
      // plus dans ce toast synchrone. Seuls les CODES non retrouvés y comptent (1).
      travel: { queued: true, alreadyRunning: false, pending: 4 },
      failedSteps: [],
    });
    const { result } = renderHook(() => ({ update: useUpdateOpponents() }), { wrapper: wrapperFor(makeClient()) });

    act(() => result.current.update.run());

    await waitFor(() => expect("idle" === result.current.update.step).toBe(true));
    expect(toastMock.success).toHaveBeenCalledWith("5 codes retrouvés (1 en échec) · 3 gymnases localisés · calcul de 4 trajets lancé");
    expect(toastMock.error).not.toHaveBeenCalled();
  });

  it("useUpdateOpponents : un échec du refresh remonte un toast d'erreur, sans toast de succès, mais invalide quand même", async () => {
    toastMock.success.mockClear();
    toastMock.error.mockClear();
    vi.mocked(matchesApi.refreshOpponents).mockRejectedValueOnce(new Error("refresh KO"));
    const client = makeClient();
    const invalidate = vi.spyOn(client, "invalidateQueries");
    const { result } = renderHook(() => ({ update: useUpdateOpponents() }), { wrapper: wrapperFor(client) });

    act(() => result.current.update.run());

    await waitFor(() => expect("idle" === result.current.update.step).toBe(true));
    expect(toastMock.error).toHaveBeenCalledTimes(1);
    expect(toastMock.success).not.toHaveBeenCalled();
    // Les invalidations tournent même sur échec (le serveur a pu écrire partiellement).
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ["fixtures"] });
    expect(invalidate).toHaveBeenCalledWith({ queryKey: ["opponents"] });
  });
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. EFFET RÉEL — les surfaces d'alerte multiples (habitude ; la fermeture vit dans cockpit/queries.test.tsx)
// ─────────────────────────────────────────────────────────────────────────────

describe("matches queries — surfaces d'alerte multiples", () => {
  it("useCreateTeamMatchHabit refetche les habitudes ET le radar (l'estimation away déplace un conflit)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ habits: useTeamMatchHabits(), conflicts: useConflicts(), create: useCreateTeamMatchHabit() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.habits.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.conflicts.isSuccess).toBe(true));

    result.current.create.mutate({ teamId: "t", dayOfWeek: 6, kickoffTime: "18:00" });

    await waitFor(() => expect(result.current.create.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getTeamMatchHabits).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(2));
  });
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. EFFET RÉEL — les imports/applications en masse (les plus coûteux à laisser périmés, zone #2)
// ─────────────────────────────────────────────────────────────────────────────

describe("matches queries — imports/applications en masse", () => {
  it("useImportFbiFixtures refetche fixtures + radar + compétitions + fraîcheur FBI, et applique le défaut decisions=[]", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({
        fixtures: useFixtures(),
        conflicts: useConflicts(),
        competitions: useCompetitions(),
        latest: useLatestFbiIngestion(),
        importFbi: useImportFbiFixtures(),
      }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.conflicts.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.competitions.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.latest.isSuccess).toBe(true));

    const file = new File(["x"], "fbi.xlsx");
    // `decisions`/`venueMappings`/`venueChoices` OMIS → le hook DOIT passer [] à l'API (les
    // `?? []` de queries.ts) : sans eux, le multipart n'ajoute pas la clé et le backend traite
    // « aucune décision / aucune salle » — comportement voulu, mais c'est queries.ts qui pose le défaut.
    result.current.importFbi.mutate({ file, mappings: [] });

    await waitFor(() => expect(result.current.importFbi.isSuccess).toBe(true));
    expect(matchesApi.importFbiFixtures).toHaveBeenCalledWith(file, [], [], [], []);
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getCompetitions).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getLatestFbiIngestion).toHaveBeenCalledTimes(2));
  });

  it("useApplyFfbbRencontres refetche fixtures + radar + compétitions, et transmet (decisions, creations)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ fixtures: useFixtures(), conflicts: useConflicts(), competitions: useCompetitions(), apply: useApplyFfbbRencontres() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.conflicts.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.competitions.isSuccess).toBe(true));

    const decisions = [{ fixtureId: "f1", field: "date" as const, choice: "take_file" as const }];
    const creations = [{ rencontreId: "r1", teamId: "t1" }];
    result.current.apply.mutate({ decisions, creations });

    await waitFor(() => expect(result.current.apply.isSuccess).toBe(true));
    expect(matchesApi.applyFfbbRencontres).toHaveBeenCalledWith(decisions, creations);
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getCompetitions).toHaveBeenCalledTimes(2));
  });

  it("useSetEntryDeadlines refetche les compétitions et pose deadline=null EXPLICITE (effacer, positionnel)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ competitions: useCompetitions(), setDeadlines: useSetEntryDeadlines() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.competitions.isSuccess).toBe(true));

    result.current.setDeadlines.mutate({ competitionIds: ["c1", "c2"], deadline: null });

    await waitFor(() => expect(result.current.setDeadlines.isSuccess).toBe(true));
    // Contrat positionnel (ids, deadline) — un null explicite EFFACE, il ne doit pas devenir undefined.
    expect(matchesApi.setEntryDeadlines).toHaveBeenCalledWith(["c1", "c2"], null);
    await waitFor(() => expect(matchesApi.getCompetitions).toHaveBeenCalledTimes(2));
  });
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. EFFET RÉEL — les cas « en BOTH outcomes » et « dry-run »
// ─────────────────────────────────────────────────────────────────────────────

describe("matches queries — rattacher un libellé de salle (P4-187b)", () => {
  it("useAttachVenueLabel refetche ['fixtures'] (suggestion + backfill) ET ['venues'] (nouvel alias)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ fixtures: useFixtures(), venues: useVenues(), attach: useAttachVenueLabel() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.venues.isSuccess).toBe(true));
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(1);
    expect(structureApi.listVenues).toHaveBeenCalledTimes(1);

    result.current.attach.mutate({ venueId: "v1", label: "GYMNASE MATEO" });

    await waitFor(() => expect(result.current.attach.isSuccess).toBe(true));
    // Les DEUX lecteurs vivants refetchent : un rattachement pose un venueId (fixtures)
    // ET ajoute un externalLabels (venues). Si l'un manquait, il resterait à 1.
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(structureApi.listVenues).toHaveBeenCalledTimes(2));
  });

  it("useAttachVenueLabel refetche AUSSI l'inventaire ['venue-label-inventory'] (bandeau + écran d'appariement)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ inventory: useVenueLabelInventory(), attach: useAttachVenueLabel() }),
      { wrapper: wrapperFor(client) },
    );
    await waitFor(() => expect(result.current.inventory.isSuccess).toBe(true));
    expect(matchesApi.getVenueLabelInventory).toHaveBeenCalledTimes(1);

    result.current.attach.mutate({ venueId: "v1", label: "GYMNASE MATEO" });

    await waitFor(() => expect(result.current.attach.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getVenueLabelInventory).toHaveBeenCalledTimes(2));
  });

  it("useAttachVenueLabel avec reassign passe le drapeau à l'API et refetche l'inventaire", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ inventory: useVenueLabelInventory(), attach: useAttachVenueLabel() }),
      { wrapper: wrapperFor(client) },
    );
    await waitFor(() => expect(result.current.inventory.isSuccess).toBe(true));

    result.current.attach.mutate({ venueId: "v2", label: "GYMNASE MATEO", reassign: true });

    await waitFor(() => expect(result.current.attach.isSuccess).toBe(true));
    expect(matchesApi.attachVenueLabel).toHaveBeenCalledWith({ venueId: "v2", label: "GYMNASE MATEO", reassign: true });
    await waitFor(() => expect(matchesApi.getVenueLabelInventory).toHaveBeenCalledTimes(2));
  });

  it("useImportFbiFixtures refetche l'inventaire (des libellés de salle naissent d'un import)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ inventory: useVenueLabelInventory(), importFbi: useImportFbiFixtures() }),
      { wrapper: wrapperFor(client) },
    );
    await waitFor(() => expect(result.current.inventory.isSuccess).toBe(true));
    expect(matchesApi.getVenueLabelInventory).toHaveBeenCalledTimes(1);

    result.current.importFbi.mutate({ file: new File(["x"], "fbi.xlsx"), mappings: [] });

    await waitFor(() => expect(result.current.importFbi.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getVenueLabelInventory).toHaveBeenCalledTimes(2));
  });
});

describe("matches queries — retirer un libellé de salle (P4-196)", () => {
  it("useDetachVenueLabel refetche ['venues'] ET ['fixtures'] MÊME quand le DELETE échoue (onSettled, pas onSuccess)", async () => {
    // Un 404 « gymnase supprimé entre-temps » ne doit pas laisser la liste (staleTime 300 s)
    // menteuse : le `suggestedVenueId` dérivé des alias et l'`externalLabels` du gymnase
    // doivent se recaler dans les DEUX issues. Un onSuccess laisserait ici un cache périmé.
    vi.mocked(matchesApi.detachVenueLabel).mockRejectedValueOnce(new Error("404 gymnase disparu"));
    const client = makeClient();
    const { result } = renderHook(
      () => ({ fixtures: useFixtures(), venues: useVenues(), detach: useDetachVenueLabel() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.venues.isSuccess).toBe(true));
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(1);
    expect(structureApi.listVenues).toHaveBeenCalledTimes(1);

    result.current.detach.mutate({ venueId: "v1", label: "gymnase mateo" });

    await waitFor(() => expect(result.current.detach.isError).toBe(true));
    // L'échec n'a PAS empêché le rafraîchissement des deux lecteurs vivants.
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(structureApi.listVenues).toHaveBeenCalledTimes(2));
  });
});

describe("matches queries — onSettled (échange) et dry-run", () => {
  it("useSwapFixtures refetche la grille MÊME quand le 2ᵉ PUT échoue (onSettled, pas onSuccess)", async () => {
    // Le 2ᵉ PUT a pu échouer APRÈS que le 1ᵉʳ a bougé : l'état serveur est mixte. C'est
    // exactement pourquoi l'invalidation est en onSettled — la grille doit montrer le réel
    // dans les DEUX issues. Un onSuccess laisserait ici une grille menteuse.
    vi.mocked(matchesApi.swapFixtures).mockRejectedValueOnce(new Error("2e PUT KO"));
    const client = makeClient();
    const { result } = renderHook(
      () => ({ fixtures: useFixtures(), swap: useSwapFixtures() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(1);

    result.current.swap.mutate({ a: {} as never, b: {} as never });

    await waitFor(() => expect(result.current.swap.isError).toBe(true));
    // L'échec n'a PAS empêché le rafraîchissement : la grille refetche.
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
  });

  it("useAnalyzeFbiFixtures est un DRY-RUN : il n'invalide RIEN (la grille ne refetche pas)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ fixtures: useFixtures(), analyze: useAnalyzeFbiFixtures() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(1);

    result.current.analyze.mutate(new File(["x"], "fbi.xlsx"));

    await waitFor(() => expect(result.current.analyze.isSuccess).toBe(true));
    // Un dry-run n'écrit rien serveur : aucune invalidation. La grille reste à 1 appel.
    // (temporisation courte pour laisser une éventuelle invalidation fautive se manifester)
    await new Promise((r) => setTimeout(r, 40));
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(1);
  });

  it("useUpdateSportCategoryDuration refetche la liste des durées et transmet (category, input)", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ durations: useSportCategoryDurations(), update: useUpdateSportCategoryDuration() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.durations.isSuccess).toBe(true));

    const category = { id: "s1", sportId: "sp", name: "U11", matchMinutes: null, warmupMinutes: null, defaultMatchMinutes: 40, defaultWarmupMinutes: 10 };
    const input = { matchMinutes: 30, warmupMinutes: 5 };
    result.current.update.mutate({ category, input });

    await waitFor(() => expect(result.current.update.isSuccess).toBe(true));
    expect(matchesApi.updateSportCategoryDuration).toHaveBeenCalledWith(category, input);
    await waitFor(() => expect(matchesApi.getSportCategoryDurations).toHaveBeenCalledTimes(2));
  });

  it("useCreateVenueMatchWindow / useDeleteVenueMatchWindow refetchent la liste ET le radar", async () => {
    // Le radar est la moitié qui manquait : `ACCESS_WINDOW_LOST` est dérivé des fenêtres d'accès,
    // et ces deux écritures étaient les SEULES nourrissant le radar à ne pas l'invalider (leurs
    // quatre frères le font). Le gestionnaire éditait ses fenêtres dans Configuration, revenait
    // dans les 10 s (staleTime) sur la boucle de travail, et lisait un radar périmé : accès perdu
    // en faux vert, ou conflit déjà résolu encore affiché.
    const client = makeClient();
    const { result } = renderHook(
      () => ({
        windows: useVenueMatchWindows(),
        conflicts: useConflicts(),
        create: useCreateVenueMatchWindow(),
        remove: useDeleteVenueMatchWindow(),
      }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.windows.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.conflicts.isSuccess).toBe(true));
    expect(matchesApi.getConflicts).toHaveBeenCalledTimes(1);

    result.current.create.mutate({ venueId: "v", dayOfWeek: 6, startTime: "14:00", endTime: "20:00" });
    await waitFor(() => expect(result.current.create.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getVenueMatchWindows).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(2));

    result.current.remove.mutate("w1");
    await waitFor(() => expect(result.current.remove.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getVenueMatchWindows).toHaveBeenCalledTimes(3));
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(3));
  });
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Clé de query COMPOSÉE — deux portées sous le même client ne partagent pas leur cache (zone #5)
// ─────────────────────────────────────────────────────────────────────────────

describe("matches queries — useFfbbSalles : la clé est scopée par code postal", () => {
  it("deux codes postaux distincts → deux fetches distincts, données non mélangées ; un code invalide reste idle", async () => {
    vi.mocked(matchesApi.listFfbbSalles).mockImplementation((pc: string) => Promise.resolve({ postalCode: pc, salles: [] }));
    const client = makeClient();
    const wrapper = wrapperFor(client);

    const lyon = renderHook(() => useFfbbSalles("69100"), { wrapper });
    const paris = renderHook(() => useFfbbSalles("75001"), { wrapper });

    await waitFor(() => expect(lyon.result.current.isSuccess).toBe(true));
    await waitFor(() => expect(paris.result.current.isSuccess).toBe(true));

    // Chaque portée a son propre appel ET son propre cache — pas de contamination.
    expect(matchesApi.listFfbbSalles).toHaveBeenCalledWith("69100");
    expect(matchesApi.listFfbbSalles).toHaveBeenCalledWith("75001");
    expect(lyon.result.current.data?.postalCode).toBe("69100");
    expect(paris.result.current.data?.postalCode).toBe("75001");

    // Garde `enabled` : un code non conforme (pas 5 chiffres) ne déclenche AUCUN fetch.
    const bad = renderHook(() => useFfbbSalles("abc"), { wrapper });
    expect(bad.result.current.fetchStatus).toBe("idle");
    expect(matchesApi.listFfbbSalles).not.toHaveBeenCalledWith("abc");
  });
});

describe("résolution des conflits (P4-207) — l'écriture rafraîchit le radar", () => {
  it("useSetConflictResolution refetche le radar ['fixtures','conflicts'] (effet réel)", async () => {
    const client = makeClient();
    const { result } = renderHook(() => ({ conflicts: useConflicts(), setRes: useSetConflictResolution() }), { wrapper: wrapperFor(client) });

    await waitFor(() => expect(result.current.conflicts.isSuccess).toBe(true));
    expect(matchesApi.getConflicts).toHaveBeenCalledTimes(1);

    result.current.setRes.mutate({ fingerprint: "fp-1", status: "DEROGATION_REQUESTED" });

    await waitFor(() => expect(result.current.setRes.isSuccess).toBe(true));
    expect(matchesApi.putConflictResolution).toHaveBeenCalledWith("fp-1", { status: "DEROGATION_REQUESTED", note: undefined });
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(2));
  });

  it("useClearConflictResolution efface (DELETE) et refetche le radar", async () => {
    const client = makeClient();
    const { result } = renderHook(() => ({ conflicts: useConflicts(), clearRes: useClearConflictResolution() }), { wrapper: wrapperFor(client) });

    await waitFor(() => expect(result.current.conflicts.isSuccess).toBe(true));

    result.current.clearRes.mutate("fp-1");

    await waitFor(() => expect(result.current.clearRes.isSuccess).toBe(true));
    expect(matchesApi.deleteConflictResolution).toHaveBeenCalledWith("fp-1");
    await waitFor(() => expect(matchesApi.getConflicts).toHaveBeenCalledTimes(2));
  });
});

describe("useExportFixturesPdf — un échec se dit, sans exposer le serveur", () => {
  const input = { from: "2026-11-09", to: "2026-11-15", teamId: null, homeOnly: false, groupBy: "team" as const };

  it("un succès télécharge le fichier sous le nom demandé", async () => {
    const blob = new Blob(["%PDF"]);
    vi.mocked(matchesApi.exportFixturesPdf).mockResolvedValueOnce(blob);
    const { result } = renderHook(() => useExportFixturesPdf(), { wrapper: wrapperFor(makeClient()) });

    act(() => result.current.run(input, "matchs-club.pdf"));

    await waitFor(() => expect(downloadBlobMock).toHaveBeenCalledWith(blob, "matchs-club.pdf"));
    await waitFor(() => expect(result.current.busy).toBe(false));
    expect(toastMock.error).not.toHaveBeenCalled();
  });

  it("une panne serveur (502) rend le texte fixe, jamais le corps de la réponse", async () => {
    vi.mocked(matchesApi.exportFixturesPdf).mockRejectedValueOnce(httpError(502, { error: "détail interne" }));
    const { result } = renderHook(() => useExportFixturesPdf(), { wrapper: wrapperFor(makeClient()) });

    act(() => result.current.run(input, "matchs-club.pdf"));

    await waitFor(() => expect(toastMock.error).toHaveBeenCalledWith(MATCHES_EXPORT_TEXTS.generationFailed));
    expect(downloadBlobMock).not.toHaveBeenCalled();
  });

  it("un délai dépassé rend son propre texte fixe", async () => {
    vi.mocked(matchesApi.exportFixturesPdf).mockRejectedValueOnce(new TimeoutError(new Request("http://x")));
    const { result } = renderHook(() => useExportFixturesPdf(), { wrapper: wrapperFor(makeClient()) });

    act(() => result.current.run(input, "matchs-club.pdf"));

    await waitFor(() => expect(toastMock.error).toHaveBeenCalledWith(MATCHES_EXPORT_TEXTS.timedOut));
  });

  it("un refus 4xx (quota, crédits) reprend le message du serveur", async () => {
    vi.mocked(matchesApi.exportFixturesPdf).mockRejectedValueOnce(httpError(429, { detail: "Quota du club atteint pour cette opération." }));
    const { result } = renderHook(() => useExportFixturesPdf(), { wrapper: wrapperFor(makeClient()) });

    act(() => result.current.run(input, "matchs-club.pdf"));

    await waitFor(() => expect(toastMock.error).toHaveBeenCalledWith("Quota du club atteint pour cette opération."));
  });
});

describe("matches queries — le refus serveur 422 est RESTITUÉ (le message meurt sinon)", () => {
  it("usePlaceFixture : un 422 du serveur remonte le MESSAGE du corps dans le toast, pas un générique", async () => {
    // D2 — le placement refusé (hors fenêtre d'accès match / indisponibilité) porte un
    // message parlant en violations : il doit atteindre l'utilisateur, pas « Placement
    // impossible ». La cause meurt sinon (matches/queries.ts, point bloquant du lot).
    const message =
      "Coup d'envoi hors fenêtre d'accès match (14:00–18:00) le samedi à Gymnase Matéo : le match ne peut pas y être placé. Choisissez une heure dans la fenêtre, ou ajustez l'accès match dans Configuration.";
    vi.mocked(matchesApi.placeFixture).mockRejectedValueOnce(httpError(422, { violations: [{ message }], detail: message }));
    const { result } = renderHook(() => usePlaceFixture(), { wrapper: wrapperFor(makeClient()) });

    result.current.mutate({ fixture: {} as never, input: {} as never });

    await waitFor(() => expect(result.current.isError).toBe(true));
    await waitFor(() => expect(toastMock.error).toHaveBeenCalledWith(message));
  });
});

// ─────────────────────────────────────────────────────────────────────────────
// EFFET RÉEL — une LECTURE qui a fait passer des rencontres « Déjà dans FBI » (`swept` > 0)
// rafraîchit les rencontres et sa lecture sœur, sinon le Calendrier monté en parallèle garde
// « N à placer » jusqu'à 30 s. Une lecture qui n'a rien basculé (`swept` 0) ne rafraîchit rien —
// et la relecture, qui rend `swept` 0, ne boucle pas.
// ─────────────────────────────────────────────────────────────────────────────

/** Laisse retomber les refetchs éventuels avant d'asserter une ABSENCE d'appel. */
async function settle(): Promise<void> {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 50));
  });
}

describe("matches queries — une lecture qui a basculé « Déjà dans FBI » rafraîchit les rencontres", () => {
  it("la vue « Déjà dans FBI » rend swept > 0 → les rencontres ET l'accueil refetchent, une seule fois", async () => {
    vi.mocked(matchesApi.getLeagueValidationOutlook).mockResolvedValueOnce({ matured: [], toTreat: [], missingDeadline: [], totalValidatable: 0, swept: 3 });
    const client = makeClient();
    const { result } = renderHook(
      () => ({ league: useLeagueValidationOutlook(), fixtures: useFixtures(), home: useDeadlineOutlook() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.league.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getDeadlineOutlook).toHaveBeenCalledTimes(2));
    await settle();
    // Pas de boucle : la relecture (sous ['fixtures']) rend swept 0 et s'arrête là.
    expect(matchesApi.getLeagueValidationOutlook).toHaveBeenCalledTimes(2);
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2);
  });

  it("la vue « Déjà dans FBI » rend swept 0 → rien n'est rafraîchi", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ league: useLeagueValidationOutlook(), fixtures: useFixtures(), home: useDeadlineOutlook() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.league.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    await settle();
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(1);
    expect(matchesApi.getDeadlineOutlook).toHaveBeenCalledTimes(1);
  });

  it("l'accueil rend swept > 0 → les rencontres ET la vue « Déjà dans FBI » refetchent, une seule fois", async () => {
    vi.mocked(matchesApi.getDeadlineOutlook).mockResolvedValueOnce({ windows: [], fbiTodo: { toEnter: 0, toCorrect: 0 }, toConfirmCount: 0, swept: 12 });
    const client = makeClient();
    const { result } = renderHook(
      () => ({ home: useDeadlineOutlook(), fixtures: useFixtures(), league: useLeagueValidationOutlook() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.home.isSuccess).toBe(true));
    await waitFor(() => expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(matchesApi.getLeagueValidationOutlook).toHaveBeenCalledTimes(2));
    await settle();
    expect(matchesApi.getDeadlineOutlook).toHaveBeenCalledTimes(1);
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(2);
  });

  it("l'accueil rend swept 0 → rien n'est rafraîchi", async () => {
    const client = makeClient();
    const { result } = renderHook(
      () => ({ home: useDeadlineOutlook(), fixtures: useFixtures(), league: useLeagueValidationOutlook() }),
      { wrapper: wrapperFor(client) },
    );

    await waitFor(() => expect(result.current.home.isSuccess).toBe(true));
    await waitFor(() => expect(result.current.fixtures.isSuccess).toBe(true));
    await settle();
    expect(matchesApi.getFixtures).toHaveBeenCalledTimes(1);
    expect(matchesApi.getLeagueValidationOutlook).toHaveBeenCalledTimes(1);
  });
});

/**
 * Lot 11, tranche 1d — une passerelle appartient à la structure du club, jamais à un planning : la création n'envoie
 * aucun planning, même quand la session connaît le planning de saison (le serveur refuse un plan envoyé, 422), et la
 * liste des passerelles du club se relit après la création.
 */
describe("matches queries — une passerelle se crée pour le club, sans planning (lot 11)", () => {
  it("useCreateTeamLink n'envoie aucun schedulePlanId, et le lecteur des passerelles du club refetche", async () => {
    const client = makeClient();
    client.setQueryData(["me"], { seasonPlan: { id: "plan-saison", hasFinishedVersion: true } });
    const { result } = renderHook(() => ({ links: useTeamLinks(), create: useCreateTeamLink() }), { wrapper: wrapperFor(client) });

    await waitFor(() => expect(result.current.links.isSuccess).toBe(true));
    expect(matchesApi.getTeamLinks).toHaveBeenCalledTimes(1);

    result.current.create.mutate({ teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS" });

    await waitFor(() => expect(result.current.create.isSuccess).toBe(true));
    expect(vi.mocked(matchesApi.createTeamLink).mock.calls[0][0]).not.toHaveProperty("schedulePlanId");
    await waitFor(() => expect(matchesApi.getTeamLinks).toHaveBeenCalledTimes(2));
  });
});

/**
 * Lot 11, PR 2 — la case d'une passerelle appartient à UN planning : on lit les cases du planning ouvert, on écrit une
 * case par son identifiant ; après l'écriture, les cases de ce planning se relisent (effet, pas espion) et les
 * changements en attente du planning (`["pending-changes", …]`, bandeau du planning de saison validé) aussi.
 */
describe("matches queries — la case d'une passerelle s'écrit dans son planning (lot 11, PR 2)", () => {
  it("usePlanTeamLinks lit les cases du planning nommé", async () => {
    const client = makeClient();
    const { result } = renderHook(() => usePlanTeamLinks("plan-1"), { wrapper: wrapperFor(client) });

    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(matchesApi.getPlanTeamLinks).toHaveBeenCalledWith("plan-1");
  });

  it("useUpdatePlanTeamLink écrit la case par son identifiant, puis les cases du planning et ses changements en attente se relisent", async () => {
    const client = makeClient();
    const spy = vi.spyOn(client, "invalidateQueries");
    const { result } = renderHook(() => ({ cases: usePlanTeamLinks("plan-1"), update: useUpdatePlanTeamLink("plan-1") }), { wrapper: wrapperFor(client) });

    await waitFor(() => expect(result.current.cases.isSuccess).toBe(true));
    expect(matchesApi.getPlanTeamLinks).toHaveBeenCalledTimes(1);

    result.current.update.mutate({ id: "pl1", participates: false });

    await waitFor(() => expect(result.current.update.isSuccess).toBe(true));
    expect(matchesApi.updatePlanTeamLink).toHaveBeenCalledWith("pl1", { participates: false });
    await waitFor(() => expect(matchesApi.getPlanTeamLinks).toHaveBeenCalledTimes(2));
    expect(spy).toHaveBeenCalledWith(expect.objectContaining({ queryKey: expect.arrayContaining(["pending-changes"]) }));
  });
});
