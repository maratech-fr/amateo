import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter } from "react-router";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { CalendarEntry, PlannedWindow, SchedulePlan, SchoolHoliday } from "./api";
import { setTodayOverride } from "@/shared/lib/clock";
import { SESSION_TEXTS } from "@/shared/session/texts";

import { addDays, frDateShort, frDateShortNoYear, mondayOf, todayISO } from "./lib/date";
import { usePlanningStore } from "@/features/planning/store";
import { useWizardStore } from "@/features/wizard/store";
import { RadarPanel } from "./RadarPanel";
import { COCKPIT_TEXTS } from "./texts";

/**
 * Le texte (élément feuille) qui CONTIENT `fragment` — la ligne d'impact d'une carte de fermeture est
 * composée de plusieurs clés (D2 « nom unique » : « N séances à replacer · <suite> »), on la retrouve
 * par sa première clé puis on vérifie la suite par la sienne, sans recopier le séparateur.
 */
function textContaining(fragment: string): HTMLElement {
  return screen.getByText((_, el) => null !== el && 0 === el.children.length && (el.textContent ?? "").includes(fragment));
}

const createHolidayMutate = vi.fn();
const createHolidayMutateAsync = vi.fn();
const createWeekChildrenMutate = vi.fn();
// #5 gating : socle (plan de saison) validé par défaut — les tests d'ajustement
// existants cliquent « Adapter ». Un test dédié le passe à null.
let meData: { seasonPlan: { chosenScheduleId: string | null } } = { seasonPlan: { chosenScheduleId: "s-season" } };
let conflictsData: { conflicts: { dates: string[] }[]; seasonPlanChosen?: boolean } | undefined;
let conflictsPending = false;
// ADR-0002 lot D-b : le radar dérive « version active » du plan de la période
// (chosenScheduleId), plus d'un pointeur sur l'entrée.
// undefined = plans pas encore résolus (aucune donnée). Le fail-closed du radar clé sur la
// PRÉSENCE de donnée, pas sur le statut (une donnée périmée après un refetch en échec reste
// affichable).
let plansData: SchedulePlan[] | undefined = [];
// P4-9 — les séances du socle EN VIGUEUR (useSlots) : l'impact d'un férié se compte dessus.
let seasonSlotsData: Array<{ id: string; dayOfWeek: number }> = [];
const plansState = { failed: false };
// Versions existantes par plan (retour fondateur 2026-07-18 : « planning en cours »
// = plan avec versions mais sans version validée → carte toujours visible).
let schedulesData: { id?: string; schedulePlanId: string; status?: string }[] | undefined = [];
// P2-36 — la découpe destructive (état « bloc » du picker) supprime les versions via
// useDeleteSchedule, une par une. Spy partagé : les tests dédiés vérifient les ids supprimés.
const deleteScheduleMutateAsync = vi.fn().mockResolvedValue(undefined);
// #10 C2 — les campagnes de doléances, indexées par période. Mockées ici parce qu'une
// vacance qui en porte une ÉCHAPPE à l'horizon 30 j (revue #344 : cette carte est la seule
// surface qui rende le badge « x à traiter »).
let campaignsData: unknown[] | undefined = [];
// P4-68 — indispos gymnase (carte du radar) + leur impact serveur. Vides par défaut :
// les cas existants ne doivent voir aucune carte de plus.
const createVenueClosureMutate = vi.fn();
// P2-36 (tranche 2) — une indispo MULTI-SEMAINES matérialise la fermeture SEULEMENT à la
// confirmation du picker (chemin « entrée pas encore née », partagé avec les vacances) : la
// création passe alors par mutateAsync, qui résout l'entrée créée pour enchaîner adaptBlock.
const createVenueClosureMutateAsync = vi.fn().mockResolvedValue({
  id: "created-closure",
  kind: "period",
  periodType: "closure",
  title: "Armand indisponible (travaux)",
  startDate: "2999-01-05",
  endDate: "2999-01-18",
  isDisruptive: false,
  schoolHolidayId: null,
  parentEntryId: null,
  status: "active",
  createdBy: null,
});
// Promesse 5 — le feed des fermetures servies AVEC leur gymnase ({venueId}). C'est la SEULE source,
// côté front, du gymnase d'une fermeture (une `CalendarEntry` n'en porte pas). Vide par défaut :
// les cas existants ne voient aucun masquage de plus.
let venueClosuresData: { venueId: string; startDate: string; endDate: string }[] = [];
// P2-40 — le hook useWeekAdapt source les fenêtres de vacances (feed scolaire + entrées calendrier)
// pour EXCLURE de l'offre d'une fermeture les semaines sous vacances. Vides par défaut : les cas
// existants (fermeture sans vacances) ne voient aucun changement.
let schoolHolidaysData: { zone: string | null; items: SchoolHoliday[] } | undefined = { zone: "A", items: [] };
let calendarEntriesData: CalendarEntry[] | undefined = [];
// P2-38 (prévention) — les fenêtres déjà planifiées SERVIES, que useWeekAdapt lit pour RETIRER
// leurs semaines de l'offre du picker et les NOMMER. Vide par défaut : les cas existants (aucune
// fenêtre en conflit) restent inchangés. `data: []` = verdict RÉSOLU (pas de « chargement »).
let plannedWindowsData: PlannedWindow[] = [];
// Fermetures PR 1 (C4/C5) — impact servi d'une fermeture (governingPlans, fullyGoverned).
let entryImpactData: Record<string, unknown> | undefined;
// P4-503 — « J'ai vu » sur une alerte de plan de période. `mutate` et `mutateAsync` pointent sur le
// MÊME espion : le test garde la variable `{planId, kind}`, pas le choix du verbe.
const markPlanAlertSeen = vi.fn();

vi.mock("./queries", () => ({
  useMarkPlanAlertSeen: () => ({ mutate: markPlanAlertSeen, mutateAsync: markPlanAlertSeen, isPending: false }),
  // Lot 12 : le hook disparaît avec la carte « J'ai vu » ; ce bouchon garde le rouge sur une ASSERTION tant que la prod l'appelle (neo le retire avec le hook).
  useMarkStructureSeen: () => ({ mutate: vi.fn(), mutateAsync: vi.fn(), isPending: false }),
  useCreateHolidayPeriod: () => ({ mutate: createHolidayMutate, mutateAsync: createHolidayMutateAsync, isPending: false }),
  useCreateWeekChildren: () => ({ mutate: createWeekChildrenMutate, isPending: false }),
  useCreatePeriodPlan: () => ({ mutateAsync: vi.fn().mockResolvedValue({}), isPending: false }),
  useSchoolHolidays: () => ({ data: schoolHolidaysData }),
  useCalendarEntries: () => ({ data: calendarEntriesData }),
  useEntryConflicts: () => ({ data: conflictsData }),
  // Le parent lit l'impact de TOUTES les fermetures pour masquer celles qui ne
  // demandent rien — même donnée que la carte enfant (le cache dédoublonne).
  useEntryConflictsList: (ids: string[]) => ids.map(() => ({ data: conflictsData, isPending: conflictsPending })),
  useSchedulePlans: () => ({ data: plansState.failed ? undefined : plansData, isError: plansState.failed }),
  useCreateVenueClosure: () => ({ mutate: createVenueClosureMutate, mutateAsync: createVenueClosureMutateAsync, isPending: false }),
  usePlannedWindows: () => ({ data: plannedWindowsData, isError: false }),
  // Fermetures PR 1 (C4/C5) — l'impact d'une fermeture SERVI par `/calendar-entries/{id}/impact`
  // (même chiffre que l'aperçu). undefined par défaut : les cas existants ne voient rien de plus.
  useEntryImpact: () => ({ data: entryImpactData, isPending: false }),
  useEntryImpactList: (ids: string[]) => ids.map(() => ({ data: entryImpactData, isPending: false })),
}));
vi.mock("@/features/matches/queries", () => ({
  // Promesse 5 — le feed des fermetures (gymnase d'une closure) consommé par RadarPanel ; vide par
  // défaut, aucun changement pour les cas existants.
  useVenueClosures: () => ({ data: venueClosuresData }),
}));
vi.mock("@/shared/structure/venues", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/venues")>()),
  useVenues: () => ({ data: [{ id: "gym-1", name: "Armand" }] }),
}));
vi.mock("@/features/planning/queries", () => ({
  useSchedules: () => ({ data: schedulesData }),
  useSlots: () => ({ data: seasonSlotsData, isLoading: false }),
  useDeleteSchedule: () => ({ mutateAsync: deleteScheduleMutateAsync, isPending: false }),
}));
vi.mock("@/features/coach-wishes/campaignQueries", () => ({ useCoachWishCampaigns: () => ({ data: campaignsData, isError: false }) }));
// Saison de travail couvrant les fixtures FUTURE (2999) : le clamp saison des
// créations de vacances (revue #260 round 1) laisse passer les dates de test.
// Chantier Membre (PR 2) : `useCanManage` piloté par cas (gestionnaire par défaut).
let canManage = true;
vi.mock("@/shared/session/queries", () => ({
  useWorkingSeason: () => ({ id: "sn1", name: "2998-2999", startDate: "2998-08-01", endDate: "2999-07-31", isCurrent: true, isReadonly: false }),
  useMe: () => ({ data: meData }),
  useCanManage: () => canManage,
}));

/** Un plan de période VALIDÉ (chosenScheduleId non-null) pour l'entrée donnée. */
const validatedPlan = (calendarEntryId: string, chosenScheduleId: string): SchedulePlan => ({
  id: `pl-${calendarEntryId}`,
  type: "CLOSURE",
  name: "Plan",
  startDate: FUTURE,
  calendarEntryId,
  chosenScheduleId,
});

const FUTURE = "2999-01-05";
const FUTURE_END = "2999-01-18";

const holiday: SchoolHoliday = { id: "h1", label: "Vacances de Noël", holidayType: "noel", startDate: FUTURE, endDate: FUTURE_END, schoolYear: "2998-2999" };

const closure = (overrides: Partial<CalendarEntry>): CalendarEntry => ({
  id: "c1",
  kind: "period",
  title: "Gym Barros fermé",
  startDate: FUTURE,
  endDate: FUTURE_END,
  isDisruptive: false,
  periodType: "closure",
  schoolHolidayId: null,
  parentEntryId: null,
  status: "active",
  createdBy: null,
  redatable: false, redateNeedsPreview: false,
  ...overrides,
});

function renderRadar(props: Partial<Parameters<typeof RadarPanel>[0]> = {}) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <RadarPanel entries={[]} holidays={[]} publicHolidays={[]} zone="A" {...props} />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

/**
 * P3-13 (d) — la carte de COUVERTURE est la seule repliée par défaut (ses N puces de
 * semaine sont ce qui allonge le radar). Ses puces se lisent donc après dépliage ; le
 * titre et le compteur « x/y couvertes », eux, restent visibles sans un clic.
 */
const expandCard = async (user: ReturnType<typeof userEvent.setup>, title: string) => {
  await user.click(screen.getByRole("button", { name: `Déplier ${title}` }));
};

describe("RadarPanel", () => {
  // P3-13 — l'horloge injectable, dès son premier usage. Les fixtures sont ancrées en
  // 2999 pour ne jamais périmer ; sans horloge pilotable, l'horizon 30 j les masquerait
  // TOUTES et il faudrait repasser les dates en relatif — donc des tests dont on ne peut
  // plus lire la situation. Ici on déplace « aujourd'hui » à 21 jours des vacances.
  beforeEach(() => {
    setTodayOverride("2998-12-15");
    createHolidayMutate.mockReset();
    createHolidayMutateAsync.mockReset();
    createWeekChildrenMutate.mockReset();
    meData = { seasonPlan: { chosenScheduleId: "s-season" } };
    conflictsData = undefined;
    conflictsPending = false;
    plansData = [];
    seasonSlotsData = [];
    schedulesData = [];
    campaignsData = [];
    plansState.failed = false;
    createVenueClosureMutate.mockReset();
    createVenueClosureMutateAsync.mockClear();
    venueClosuresData = [];
    schoolHolidaysData = { zone: "A", items: [] };
    calendarEntriesData = [];
    plannedWindowsData = [];
    entryImpactData = undefined;
    deleteScheduleMutateAsync.mockClear();
  });
  afterEach(() => setTodayOverride(null));

  it("a HOLIDAY period whose plan has versions but no validated one shows an always-on « en cours » card", async () => {
    const user = userEvent.setup();
    const started = new Date();
    started.setDate(started.getDate() - 2);
    const startedIso = started.toISOString().slice(0, 10);
    // Période DÉJÀ COMMENCÉE (startDate < today) : le filtre « à venir » l'écarterait —
    // la carte « en cours » doit survivre tant que la période n'est pas finie.
    plansData = [{ id: "pl-h1", type: "HOLIDAY", name: "Plan", startDate: FUTURE, calendarEntryId: "h1", chosenScheduleId: null }];
    schedulesData = [{ schedulePlanId: "pl-h1" }];
    renderRadar({ entries: [closure({ id: "h1", periodType: "holiday", title: "Vacances de Noël", startDate: startedIso, endDate: addDays(todayISO(), 3) })] });
    expect(screen.getByText(COCKPIT_TEXTS.resumePlanning)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Reprendre" }));
  });

  // NR #5 / revue F3 : le gating bloque la CRÉATION, pas la REPRISE. « Reprendre » un
  // planning EN COURS reste actif même quand le plan de saison n'est pas validé
  // (sinon on figerait un travail commencé si la saison est rouverte).
  it("keeps « Reprendre » enabled on an in-progress planning even when the season plan is not validated", () => {
    meData = { seasonPlan: { chosenScheduleId: null } };
    const started = new Date();
    started.setDate(started.getDate() - 2);
    plansData = [{ id: "pl-h1", type: "HOLIDAY", name: "Plan", startDate: FUTURE, calendarEntryId: "h1", chosenScheduleId: null }];
    schedulesData = [{ schedulePlanId: "pl-h1" }];
    renderRadar({ entries: [closure({ id: "h1", periodType: "holiday", title: "Vacances de Noël", startDate: started.toISOString().slice(0, 10), endDate: addDays(todayISO(), 3) })] });

    expect(screen.getByRole("button", { name: "Reprendre" })).toBeEnabled();
  });

  // B1 (retour fondateur 2026-07-19) : une vacance ajustée « d'un bloc » mais PAS
  // encore générée (0 version) doit rester visible « en cours » — sinon le
  // gestionnaire ne peut plus la reprendre.
  it("a whole-block holiday plan with ZERO generated version still shows an « en cours » card", () => {
    plansData = [{ id: "pl-h1", type: "HOLIDAY", name: "Plan", startDate: FUTURE, calendarEntryId: "h1", chosenScheduleId: null }];
    schedulesData = []; // aucune version générée
    renderRadar({ entries: [closure({ id: "h1", periodType: "holiday", title: "Vacances de Noël", startDate: todayISO(), endDate: addDays(todayISO(), 5) })] });

    expect(screen.getByText(COCKPIT_TEXTS.resumePlanning)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Reprendre" })).toBeInTheDocument();
  });

  // Revue B1 F1 : « Reprendre » d'une carte 0 version reste GATÉ tant que la saison
  // n'est pas validée (démarrer un secondaire = interdit) ; un plan AVEC versions,
  // lui, reste reprenable (couvert par le test « keeps Reprendre enabled » plus haut).
  it("disables « Reprendre » on a ZERO-version card while the season plan is not validated", () => {
    meData = { seasonPlan: { chosenScheduleId: null } };
    plansData = [{ id: "pl-h1", type: "HOLIDAY", name: "Plan", startDate: FUTURE, calendarEntryId: "h1", chosenScheduleId: null }];
    schedulesData = []; // 0 version
    renderRadar({ entries: [closure({ id: "h1", periodType: "holiday", title: "Vacances de Noël", startDate: todayISO(), endDate: addDays(todayISO(), 5) })] });

    // Désactivé mais DÉCOUVRABLE (A11Y-30, `disabledReason`) : aria-disabled, pas le `disabled` natif.
    expect(screen.getByRole("button", { name: "Reprendre" })).toHaveAttribute("aria-disabled", "true");
  });

  it("a CLOSURE with an in-progress plan keeps its rich impact card (sessions count) with « Reprendre »", () => {
    // La carte générique gommerait le détail des séances touchées (revue #260) :
    // la fermeture garde ClosureRadarItem, marquée « en cours », CTA Reprendre.
    plansData = [{ id: "pl-c1", type: "CLOSURE", name: "Plan", startDate: FUTURE, calendarEntryId: "c1", chosenScheduleId: null }];
    schedulesData = [{ schedulePlanId: "pl-c1" }];
    conflictsData = { conflicts: [{ dates: ["2999-01-06", "2999-01-07"] }], seasonPlanChosen: true };
    renderRadar({ entries: [closure({})] });
    expect(textContaining(COCKPIT_TEXTS.sessionsToReplace(2))).toHaveTextContent(COCKPIT_TEXTS.planningInProgressTail);
    expect(screen.getByRole("button", { name: "Reprendre" })).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.resumePlanning)).not.toBeInTheDocument();
  });

  it("no « en cours » card when the plan is validated or has no versions (fail-closed on missing data)", () => {
    // Plan validé → carte « en cours » absente (le flux normal Voir/Adapter prend le relais).
    plansData = [validatedPlan("c1", "s1")];
    schedulesData = [{ schedulePlanId: "pl-c1" }];
    conflictsData = { conflicts: [], seasonPlanChosen: true };
    renderRadar({ entries: [closure({})] });
    expect(screen.queryByText(COCKPIT_TEXTS.resumePlanning)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Reprendre" })).not.toBeInTheDocument();
  });

  // Revue C F1 : une vacance démarrant vendredi écarte sa semaine partielle de
  // début — MAIS un enfant DÉJÀ créé sur cette semaine (données existantes / adapt
  // d'un bloc) doit rester visible/gérable (filet #262), jamais disparaître.
  it("keeps an existing week-child on a holiday's skipped partial first week visible in the coverage card", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-15"); // lundi
    const w2s = addDays(w1s, 7);
    const friday = addDays(w1s, 4); // vendredi de la 1ʳᵉ semaine
    renderRadar({
      entries: [
        // Mère VACANCE démarrant vendredi, couvrant 2 semaines calendaires.
        closure({ id: "hm", periodType: "holiday", title: "Toussaint", startDate: friday, endDate: addDays(w2s, 1) }),
        closure({ id: "w1", periodType: "holiday", title: "S1", parentEntryId: "hm", startDate: w1s, endDate: addDays(w1s, 6) }),
        closure({ id: "w2", periodType: "holiday", title: "S2", parentEntryId: "hm", startDate: w2s, endDate: addDays(w2s, 6) }),
      ],
    });
    // Les DEUX semaines-enfants restent affichées (la partielle n'est pas masquée).
    await expandCard(user, "Toussaint");
    expect(screen.getAllByRole("button", { name: /sem\. du/ })).toHaveLength(2);
  });

  // P2-5 E1 : une période DÉCOUPÉE porte une carte de COUVERTURE (chips par
  // semaine), et sa carte classique disparaît. Semaines ALIGNÉES sur le vrai
  // calendrier (mondayOf) : la carte calcule les slots via weeksCovering.
  it("a split mother shows one coverage card with per-week chips, no classic closure card", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-15");
    const w2s = addDays(w1s, 7);
    plansData = [
      { id: "pl-w1", type: "CLOSURE", name: "S1", startDate: FUTURE, calendarEntryId: "w1", chosenScheduleId: "ov1" },
      { id: "pl-w2", type: "CLOSURE", name: "S2", startDate: FUTURE, calendarEntryId: "w2", chosenScheduleId: null },
    ];
    renderRadar({
      entries: [
        // Mère du jeudi S1 au mardi S2 → weeksCovering rend exactement 2 semaines.
        closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 3), endDate: addDays(w2s, 1) }),
        closure({ id: "w1", title: "S1", parentEntryId: "m1", startDate: w1s, endDate: addDays(w1s, 6) }),
        closure({ id: "w2", title: "S2", parentEntryId: "m1", startDate: w2s, endDate: addDays(w2s, 6) }),
      ],
    });
    expect(screen.getByText(COCKPIT_TEXTS.weeksCoveredCount(1, 2))).toBeInTheDocument();
    // Semaine validée → ✅ (Voir) ; à faire → Reprendre (adapt).
    await expandCard(user, "Barros en travaux");
    expect(screen.getByRole("button", { name: /✅/ })).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: /· à faire/ }));
    // Une seule carte pour la mère : pas de ClosureRadarItem classique en plus.
    expect(screen.queryByText(/à replacer/)).not.toBeInTheDocument();
  });

  // P2-41 — un enfant-SEGMENT couvrant N semaines est retrouvé une fois par semaine ; la carte le
  // rend en UNE seule puce (« du X au Y »), pas N puces répétées. Le compte « N/M » reste au niveau
  // semaine (les deux semaines sont couvertes).
  it("groupe un enfant-segment de 2 semaines en UNE puce, sans dédoubler la couverture", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-15");
    const w2s = addDays(w1s, 7);
    // Enfant PAS encore généré (aucun plan) : la carte reste (une mère entièrement couverte quitte
    // le radar) — ce qui nous laisse voir son unique puce.
    plansData = [];
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 3), endDate: addDays(w2s, 1) }),
        // UN enfant unique couvrant les DEUX semaines (segment).
        closure({ id: "seg1", title: "Barros — bloc", parentEntryId: "m1", startDate: w1s, endDate: addDays(w2s, 6) }),
      ],
    });
    // Le compte reste au niveau semaine : 0 couverte sur 2 (l'enfant existe mais n'est pas généré).
    expect(screen.getByText(COCKPIT_TEXTS.weeksCoveredCount(0, 2))).toBeInTheDocument();
    await expandCard(user, "Barros en travaux");
    // Une seule puce, libellée « du X au Y » — pas deux puces répétées pour le même enfant.
    expect(screen.getAllByRole("button", { name: /sem\. du .+ au .+· à faire/ })).toHaveLength(1);
  });

  // A11Y-18 — l'état validé d'une chip de semaine porte un TEXTE (« validée »), de même nature que
  // « · en cours »/« · à faire », et cohérent avec la même chip du DayDialog. Un ✅ nu est
  // muet/aléatoire au lecteur d'écran selon la plateforme.
  it("annonce « validée » par un texte sur la chip de couverture, pas le seul ✅", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-15");
    const w2s = addDays(w1s, 7);
    plansData = [
      { id: "pl-w1", type: "CLOSURE", name: "S1", startDate: FUTURE, calendarEntryId: "w1", chosenScheduleId: "ov1" },
      { id: "pl-w2", type: "CLOSURE", name: "S2", startDate: FUTURE, calendarEntryId: "w2", chosenScheduleId: null },
    ];
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 3), endDate: addDays(w2s, 1) }),
        closure({ id: "w1", title: "S1", parentEntryId: "m1", startDate: w1s, endDate: addDays(w1s, 6) }),
        closure({ id: "w2", title: "S2", parentEntryId: "m1", startDate: w2s, endDate: addDays(w2s, 6) }),
      ],
    });
    await expandCard(user, "Barros en travaux");
    expect(screen.getByRole("button", { name: /validée/ })).toBeInTheDocument();
  });

  // Une semaine DÉCOCHÉE au picker (ou perdue sur échec partiel) reste
  // planifiable : chip « + créer » (dead-end de la revue #262 round 1).
  it("a missing week shows a « + créer » chip on the coverage card", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-15");
    plansData = [
      { id: "pl-w1", type: "CLOSURE", name: "S1", startDate: FUTURE, calendarEntryId: "w1", chosenScheduleId: "ov1" },
    ];
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 3), endDate: addDays(w1s, 8) }),
        closure({ id: "w1", title: "S1", parentEntryId: "m1", startDate: w1s, endDate: addDays(w1s, 6) }),
        // Semaine 2 jamais créée — décochée au picker.
      ],
    });
    expect(screen.getByText(COCKPIT_TEXTS.weeksCoveredCount(1, 2))).toBeInTheDocument();
    await expandCard(user, "Barros en travaux");
    expect(screen.getByRole("button", { name: /\+ sem\. du/ })).toBeInTheDocument();
  });

  it("a fully covered split mother leaves the radar (to-do, not inventory)", () => {
    const w1s = mondayOf("2999-01-15");
    plansData = [
      { id: "pl-w1", type: "CLOSURE", name: "S1", startDate: FUTURE, calendarEntryId: "w1", chosenScheduleId: "ov1" },
    ];
    conflictsData = { conflicts: [], seasonPlanChosen: true };
    renderRadar({
      entries: [
        // Mère entièrement DANS la semaine 1 → une seule semaine, couverte + validée.
        closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 1), endDate: addDays(w1s, 4) }),
        closure({ id: "w1", title: "S1", parentEntryId: "m1", startDate: w1s, endDate: addDays(w1s, 6) }),
      ],
    });
    expect(screen.queryByText(/semaines? à venir couverte/)).not.toBeInTheDocument();
    expect(screen.getByText(/Rien à l'horizon/)).toBeInTheDocument();
  });

  // ── P3-13 (retour terrain 2026-07-31) : le radar ne montre que l'avenir ACTIONNABLE ──

  // (a) « En été, Noël et la Toussaint apparaissent alors que c'est TROP loin pour que je
  // m'en occupe de suite. » Les fériés avaient un horizon depuis toujours, les vacances non.
  it("masque une vacance au-delà de l'horizon, garde celle qui approche", () => {
    setTodayOverride("2998-10-01"); // à 96 j des vacances fixture
    renderRadar({ holidays: [holiday] });
    expect(screen.queryByText("Vacances de Noël")).not.toBeInTheDocument();
    expect(screen.getByText(/Rien à l'horizon/)).toBeInTheDocument();

    cleanup();
    setTodayOverride("2998-12-15"); // à 21 j
    renderRadar({ holidays: [holiday] });
    expect(screen.getByText("Vacances de Noël")).toBeInTheDocument();
  });

  // B5 (fondateur 2026-08-19) — l'horizon des vacances scolaires est ramené à 30 j : une vacance
  // à 45 j n'apparaît plus au radar (l'ancien horizon de 60 j la laissait passer).
  it("masque une vacance à 45 j — horizon ramené à 30 j", () => {
    setTodayOverride("2998-10-01");
    // startDate à 45 j : au-delà des 30 j retenus, en deçà des anciens 60 j.
    const at45: SchoolHoliday = { id: "h45", label: "Vacances à 45 j", holidayType: "noel", startDate: "2998-11-15", endDate: "2998-11-29", schoolYear: "2998-2999" };
    renderRadar({ holidays: [at45] });
    expect(screen.queryByText("Vacances à 45 j")).not.toBeInTheDocument();
    expect(screen.getByText(/Rien à l'horizon/)).toBeInTheDocument();
  });

  // (b) AUD-UXS-04 — le REVERS de l'horizon ci-dessus. Une vacance déjà commencée reste
  // affichée volontairement (elle demande toujours un geste), mais « Dans N j » devient
  // alors NÉGATIF : le cockpit annonçait « Vacances d'Été · Dans -35 j » sur des données
  // réelles. Défaut trouvé en NAVIGATEUR, invisible à quatre éditions d'audit au grep.
  // La formulation reprise est celle que la carte des indisponibilités utilise déjà.
  it("dit « En cours jusqu'au … » sur une vacance commencée, jamais un nombre de jours négatif", () => {
    setTodayOverride("2999-01-10"); // dans la fenêtre : 5 j après le début, 8 j avant la fin
    renderRadar({ holidays: [holiday] });

    expect(screen.getByText(/En cours jusqu'au 18 janv\. 2999/)).toBeInTheDocument();
    expect(screen.queryByText(/Dans -\d+ j/)).not.toBeInTheDocument();
  });

  // La non-régression qui compte : l'horizon ne masque que les vacances INTACTES. Dès
  // qu'un plan existe, la période est un travail commencé — la cacher ferait perdre au
  // gestionnaire ce qu'il a déjà entamé, ce qui serait bien pire que le bruit corrigé.
  it("garde une vacance lointaine dès que son planning est commencé", () => {
    setTodayOverride("2998-10-01"); // hors horizon
    plansData = [{ id: "pl-h1", type: "HOLIDAY", name: "Plan", startDate: FUTURE, calendarEntryId: "h1", chosenScheduleId: null }];
    schedulesData = [{ schedulePlanId: "pl-h1" }];
    renderRadar({
      holidays: [holiday],
      entries: [closure({ id: "h1", periodType: "holiday", title: "Vacances de Noël", schoolHolidayId: "h1", startDate: FUTURE, endDate: FUTURE_END })],
    });

    expect(screen.getByText(COCKPIT_TEXTS.resumePlanning)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Reprendre" })).toBeInTheDocument();
  });

  // Défaut 4 (doublon « Vacances d'été ») : le radar dédoublonne le feed scolaire d'une
  // vacance dès qu'une ENTRÉE calendrier porte SON lien (`schoolHolidayId`). C'est ce lien
  // que le seed et le serveur posent désormais (côté backend) ; ici on garde qu'AVEC lui il
  // n'y a qu'UNE carte, et que SANS lui le doublon revient — falsifiable dans les deux sens.
  describe("dédoublonnage feed scolaire ⇄ entrée matérialisée (schoolHolidayId)", () => {
    // Une entrée vacances matérialisée (plan en cours) → carte « en cours » (Reprendre) ;
    // le feed scolaire de la MÊME vacance → carte « Adapter ». Le lien fusionne les deux.
    const pendingHolidayPlan: SchedulePlan = { id: "pl-h1", type: "HOLIDAY", name: "Plan", startDate: FUTURE, calendarEntryId: "e-ete", chosenScheduleId: null };

    it("AVEC le lien : le feed est dédoublonné — UNE seule carte pour la vacance", () => {
      plansData = [pendingHolidayPlan];
      renderRadar({
        holidays: [holiday], // h1, fenêtre FUTURE..FUTURE_END
        entries: [closure({ id: "e-ete", periodType: "holiday", title: "Vacances de Noël", schoolHolidayId: "h1", startDate: FUTURE, endDate: FUTURE_END })],
      });
      // La carte de l'entrée matérialisée reste ; celle du feed scolaire (« Adapter ») disparaît.
      expect(screen.getByText(COCKPIT_TEXTS.resumePlanning)).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: "Adapter" })).not.toBeInTheDocument();
    });

    it("SANS le lien : le doublon revient — DEUX cartes (feed scolaire + entrée)", () => {
      plansData = [pendingHolidayPlan];
      renderRadar({
        holidays: [holiday],
        entries: [closure({ id: "e-ete", periodType: "holiday", title: "Vacances de Noël", schoolHolidayId: null, startDate: FUTURE, endDate: FUTURE_END })],
      });
      // L'entrée matérialisée ET le feed scolaire (« Adapter ») coexistent : c'est le doublon.
      expect(screen.getByText(COCKPIT_TEXTS.resumePlanning)).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "Adapter" })).toBeInTheDocument();
    });
  });

  // (b) « 0/7 semaines couvertes alors que 3 sont derrière — on gère l'avenir, pas le
  // présent. » Les semaines RÉVOLUES sortent du dénominateur ; la semaine ENTAMÉE y reste,
  // il lui reste des jours (revue #344 : « commencé » n'est pas « fini »).
  it("sort les semaines révolues du compte, garde celle qui est entamée", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-04"); // lundi
    const weeks = [0, 1, 2, 3].map((i) => addDays(w1s, 7 * i));
    // « Aujourd'hui » = mercredi de la 2ᵉ semaine : S1 est révolue, S2 en cours,
    // S3 et S4 à venir → 2 semaines gérables, pas 4.
    setTodayOverride(addDays(weeks[1], 2));
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Barros en travaux", startDate: w1s, endDate: addDays(weeks[3], 6) }),
        ...weeks.map((monday, i) => closure({ id: `w${i}`, title: `S${i}`, parentEntryId: "m1", startDate: monday, endDate: addDays(monday, 6) })),
      ],
    });

    // S1 est révolue ; S2 (en cours), S3 et S4 restent — pas 4, pas 2.
    expect(screen.getByText(COCKPIT_TEXTS.weeksCoveredCount(0, 3))).toBeInTheDocument();
    await expandCard(user, "Barros en travaux");
    expect(screen.getAllByRole("button", { name: /sem\. du/ })).toHaveLength(3);
  });

  // A3 (P2-40) — une fermeture qui chevauche des vacances : les semaines gouvernées par les
  // vacances ne sont PAS ajustables par la fermeture (le picker les écarte déjà via
  // closureWeeksOffer). Le compte de couverture ne doit donc porter QUE les semaines ajustables
  // (« 0/4 », pas « 0/7 »), et les semaines sous vacances s'affichent GRISÉES avec leur raison,
  // jamais cliquables.
  it("compte les seules semaines ajustables et grise celles gouvernées par des vacances", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-04"); // lundi
    const weeks = [0, 1, 2, 3, 4, 5, 6].map((i) => addDays(w1s, 7 * i));
    setTodayOverride(w1s); // les 7 semaines sont à venir
    // Vacances d'été gouvernant les 3 premières semaines (lun→dim pleines).
    schoolHolidaysData = { zone: "A", items: [{ id: "ete", label: "Vacances d'été", holidayType: "ete", startDate: weeks[0], endDate: addDays(weeks[2], 6), schoolYear: "2998-2999" }] };
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Matéo indisponible", startDate: w1s, endDate: addDays(weeks[6], 6) }),
        // Un segment-enfant (non validé) couvre les 4 semaines ajustables (S4→S7).
        closure({ id: "seg", title: "Matéo — bloc", parentEntryId: "m1", startDate: weeks[3], endDate: addDays(weeks[6], 6) }),
      ],
    });

    // Le dénominateur exclut les 3 semaines de vacances : 4 ajustables, pas 7.
    expect(screen.getByText(COCKPIT_TEXTS.weeksCoveredCount(0, 4))).toBeInTheDocument();

    await expandCard(user, "Matéo indisponible");
    // Les 3 semaines sous vacances sont grisées avec leur raison, et jamais cliquables.
    expect(screen.getAllByText(/gérée par Vacances d'été/)).toHaveLength(3);
    expect(screen.queryByRole("button", { name: /gérée par/ })).toBeNull();
  });

  it("efface la carte de couverture quand toutes ses semaines sont derrière", () => {
    const w1s = mondayOf("2999-01-04");
    setTodayOverride(addDays(w1s, 21)); // trois semaines plus tard
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Barros en travaux", startDate: w1s, endDate: addDays(w1s, 13) }),
        closure({ id: "w0", title: "S0", parentEntryId: "m1", startDate: w1s, endDate: addDays(w1s, 6) }),
      ],
    });

    expect(screen.queryByText(/semaines? à venir couverte/)).not.toBeInTheDocument();
    expect(screen.getByText(/Rien à l'horizon/)).toBeInTheDocument();
  });

  // (d) « Le radar devient très long » — repli CIBLÉ (arbitrage fondateur 2026-08-01) :
  // seule la carte à détail volumineux démarre repliée ; une carte à une action garde son
  // bouton, sinon chaque geste du radar coûterait un clic de plus.
  it("replie la carte de couverture par défaut, mais pas l'action d'une carte simple", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-15");
    renderRadar({
      holidays: [holiday],
      entries: [
        closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 3), endDate: addDays(w1s, 8) }),
        closure({ id: "w1", title: "S1", parentEntryId: "m1", startDate: w1s, endDate: addDays(w1s, 6) }),
      ],
    });

    // Carte simple : son action est là, sans clic.
    expect(screen.getByRole("button", { name: "Adapter" })).toBeInTheDocument();
    // Carte de couverture : l'en-tête parle, les puces attendent.
    expect(screen.getByText(/semaines? à venir couverte/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /sem\. du/ })).toBeNull();

    await expandCard(user, "Barros en travaux");
    expect(screen.getAllByRole("button", { name: /sem\. du/ }).length).toBeGreaterThan(0);
  });

  // ── Revue #344 : les pièges que « la semaine a commencé » avait ouverts ──

  // Une fermeture qui démarre MERCREDI devenait implanifiable dès le lundi : la puce
  // « + créer » de sa semaine disparaissait, et le DayDialog ne reproduit ces puces que
  // pour les vacances. Une semaine entamée porte encore du travail.
  it("garde la puce « + créer » d'une semaine entamée dont la fermeture est encore devant", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-04");
    setTodayOverride(w1s); // le lundi même ; la fermeture ne commence que le mercredi
    plansData = [{ id: "pl-w2", type: "CLOSURE", name: "S2", startDate: FUTURE, calendarEntryId: "w2", chosenScheduleId: "ov" }];
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 2), endDate: addDays(w1s, 9) }),
        // Seule la 2ᵉ semaine existe : celle du lundi courant est MANQUANTE (décochée).
        closure({ id: "w2", title: "S2", parentEntryId: "m1", startDate: addDays(w1s, 7), endDate: addDays(w1s, 13) }),
      ],
    });

    await expandCard(user, "Barros en travaux");
    expect(screen.getByRole("button", { name: /\+ sem\. du/ })).toBeInTheDocument();
  });

  // Le pire des deux : masquer la tâche était la décision du fondateur, AFFIRMER « tout
  // roule » par-dessus ne l'était pas. Une semaine orpheline encore en cours et non
  // validée doit garder sa carte — sa « seule surface » (revue #262).
  it("n'affirme jamais « Tout roule » sur une semaine en cours non validée", () => {
    const w1s = mondayOf("2999-01-04");
    setTodayOverride(addDays(w1s, 2)); // mercredi de cette semaine
    renderRadar({
      // Mère absente du radar (ignorée) → l'enfant est orphelin d'affichage.
      entries: [closure({ id: "w1", title: "S1", parentEntryId: "absente", startDate: w1s, endDate: addDays(w1s, 6) })],
    });

    expect(screen.getByText(COCKPIT_TEXTS.weekPlanningToFinalize)).toBeInTheDocument();
    expect(screen.queryByText(/Rien à l'horizon/)).not.toBeInTheDocument();
  });

  // L'horizon vacances effaçait la SEULE surface qui rende le badge « x à traiter » et le
  // bouton « Solliciter les coachs » — or la collecte vit précisément du délai.
  it("garde une vacance lointaine qui porte déjà une campagne de doléances", () => {
    setTodayOverride("2998-10-01"); // à 96 j : hors horizon
    campaignsData = [{ id: "camp1", calendarEntryId: "h1", deadline: "2998-12-01", weeks: [], teamIds: [], totalCoachCount: 4, respondedCoachCount: 1, openWishCount: 2, lastReminderAt: null, coaches: [] }];
    renderRadar({
      holidays: [holiday],
      entries: [closure({ id: "h1", periodType: "holiday", title: "Vacances de Noël", schoolHolidayId: "h1", startDate: FUTURE, endDate: FUTURE_END })],
    });

    // ⚠ On épingle le BADGE de suivi (StatusPill), pas le titre : l'exemption d'horizon existe
    // pour lui, et un test sur le titre resterait vert si la carte survivait sans son suivi
    // (revue #344 round 2). Depuis la fusion de la fenêtre (2026-10-09), l'ouverture passe par
    // l'unique bouton « Doléances » ; le badge « X/Y ont répondu · N à traiter » reste hors du repli.
    expect(screen.getByText("Vacances de Noël")).toBeInTheDocument();
    expect(screen.getByText(/1\/4 coachs ont répondu · 2 à traiter/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Doléances/ })).toBeInTheDocument();
  });

  // Le badge de suivi n'existe nulle part ailleurs : le replier le rendait invisible, et
  // le gestionnaire refermait le cockpit en croyant n'avoir rien à traiter.
  it("laisse « Doléances » hors du repli sur la carte de couverture", () => {
    const w1s = mondayOf("2999-01-15");
    renderRadar({
      entries: [
        closure({ id: "hm", periodType: "holiday", title: "Toussaint", startDate: addDays(w1s, 3), endDate: addDays(w1s, 8) }),
        closure({ id: "w1", periodType: "holiday", title: "S1", parentEntryId: "hm", startDate: w1s, endDate: addDays(w1s, 6) }),
      ],
    });

    // Carte repliée (les puces sont absentes) mais l'action de suivi est là.
    expect(screen.queryByRole("button", { name: /sem\. du/ })).toBeNull();
    expect(screen.getByRole("button", { name: /Doléances/ })).toBeInTheDocument();
  });

  // ── Revue #344 round 2 : la règle vaut à TOUS ses sites, pas seulement là où je l'ai vue ──

  // Le picker offrait — et cochait — les semaines révolues. La semaine ainsi créée était
  // ensuite filtrée partout par le radar : un plan sans carte, sans puce, sans retour.
  it("n'offre pas une semaine révolue dans le picker de semaines", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-04");
    // Vacance sur 3 semaines ; « aujourd'hui » = lundi de la 2ᵉ → la 1ʳᵉ est révolue.
    setTodayOverride(addDays(w1s, 7));
    renderRadar({ holidays: [{ id: "h9", label: "Vacances longues", holidayType: "noel", startDate: w1s, endDate: addDays(w1s, 20), schoolYear: "2998-2999" }] });

    await user.click(screen.getByRole("button", { name: "Adapter" }));
    expect(screen.getByText(COCKPIT_TEXTS.whichWeeksToAdjust)).toBeInTheDocument();
    expect(screen.queryByText(new RegExp(`du ${frDateShort(w1s)} `))).toBeNull();
    // P2-64 — pour une VACANCE, les deux semaines restantes (la révolue écartée) sont ÉCLATÉES en
    // semaines individuelles. A2 — la fenêtre tient dans la saison → le libellé omet l'année.
    expect(screen.getByText(`Semaine du ${frDateShortNoYear(addDays(w1s, 7))}`)).toBeInTheDocument();
    expect(screen.getByText(`Semaine du ${frDateShortNoYear(addDays(w1s, 14))}`)).toBeInTheDocument();
  });

  // P2-38 (prévention) — une semaine qu'un AUTRE plan gouverne déjà (fenêtre SERVIE par le backend)
  // est RETIRÉE des cases à cocher du picker, et NOMMÉE dans un encart portant la `reason` servie
  // telle quelle + « Ouvrir le planning en place ». Bout-en-bout : useWeekAdapt soustrait, la modale
  // rend l'encart. Le 409 reste la garde ; ceci est la prévention.
  it("retire du picker une semaine déjà planifiée et affiche l'encart servi (P2-38)", async () => {
    const user = userEvent.setup();
    const w1s = mondayOf("2999-01-04"); // lundi
    setTodayOverride(w1s); // les 3 semaines de la vacance sont à venir
    // Un autre plan gouverne la 2ᵉ semaine (07→13). La reason est COMPOSÉE SERVEUR : le front l'affiche telle quelle.
    plannedWindowsData = [{ entryId: "reprise-42", title: "Reprise", startDate: addDays(w1s, 7), endDate: addDays(w1s, 13), label: "semaine du 11 janv.", reason: "Ces dates sont déjà planifiées par « Reprise » (semaine du 11 janv.)." }];
    renderRadar({ holidays: [{ id: "h9", label: "Vacances longues", holidayType: "noel", startDate: w1s, endDate: addDays(w1s, 20), schoolYear: "2998-2999" }] });

    await user.click(screen.getByRole("button", { name: "Adapter" }));
    expect(screen.getByText(COCKPIT_TEXTS.whichWeeksToAdjust)).toBeInTheDocument();
    // L'encart servi, tel quel, avec le raccourci d'ouverture.
    expect(screen.getByText(/déjà planifiées par « Reprise » \(semaine du 11 janv\.\)/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /ouvrir le planning en place/i })).toBeInTheDocument();
    // La 2ᵉ semaine est RETIRÉE : la 1ʳᵉ et la 3ᵉ restent, séparées par le trou → deux segments.
    expect(screen.getAllByRole("checkbox")).toHaveLength(2);
  });

  // « Commencé » n'est pas « fini », à l'échelle VACANCE aussi : le filtre de période
  // gardait `startDate >= today` et faisait disparaître, dès le samedi de son début, le
  // seul point d'entrée vers « Adapter » et « Solliciter les coachs ».
  it("garde la carte d'une vacance déjà commencée dont les jours restent devant", () => {
    setTodayOverride(addDays(FUTURE, 2)); // deux jours après le début, la vacance dure 13 j
    renderRadar({ holidays: [holiday] });

    expect(screen.getByText("Vacances de Noël")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Adapter" })).toBeInTheDocument();
  });

  // Le cap borne le BRUIT, pas ce qu'on a décidé de garder : trié par date, la vacance
  // exemptée est toujours la dernière, donc la première coupée — le cap annulait
  // silencieusement l'exemption qu'il côtoie.
  it("ne laisse pas le cap de 3 vacances manger celle qui porte une campagne", () => {
    setTodayOverride("2998-12-01");
    const near = [0, 1, 2].map((i) => ({ id: `n${i}`, label: `Proche ${i}`, holidayType: "noel", startDate: addDays("2998-12-05", i), endDate: addDays("2998-12-12", i), schoolYear: "2998-2999" }));
    campaignsData = [{ id: "camp1", calendarEntryId: "h1", deadline: "2999-01-01", weeks: [], teamIds: [], totalCoachCount: 4, respondedCoachCount: 1, openWishCount: 2, lastReminderAt: null, coaches: [] }];
    renderRadar({
      holidays: [...near, holiday], // + la lointaine, exemptée par sa campagne
      entries: [closure({ id: "h1", periodType: "holiday", title: "Vacances de Noël", schoolHolidayId: "h1", startDate: FUTURE, endDate: FUTURE_END })],
    });

    expect(screen.getByText("Vacances de Noël")).toBeInTheDocument();
  });

  // Une lecture RATÉE n'est ni « ça charge » ni « tout roule » : le squelette bâti sur
  // « pas de donnée » transformait un échec en « Chargement… » perpétuel.
  it("dit l'échec au lieu de charger indéfiniment quand une lecture a échoué", () => {
    plansState.failed = true;
    renderRadar({});

    expect(screen.getByRole("alert")).toHaveTextContent(/Impossible de charger les éléments à traiter/);
    expect(screen.queryByText(/Chargement des éléments à traiter/)).toBeNull();
    expect(screen.queryByText(/Rien à l'horizon/)).toBeNull();
  });

  // L'exemption fait dépendre l'EXISTENCE d'une carte de la lecture des campagnes : tant
  // qu'elle n'a pas répondu, « Tout roule » serait un vide crédible.
  it("n'affirme pas « Tout roule » tant que les campagnes ne sont pas lues", () => {
    campaignsData = undefined;
    renderRadar({});

    expect(screen.queryByText(/Rien à l'horizon/)).toBeNull();
  });

  // P3-11 : le panneau restait NU pendant que les plans arrivaient — un cadre « À traiter »
  // vide se lit comme « rien à faire ». Le squelette dit la seule chose vraie : on ne sait
  // pas encore. Et il ne coexiste JAMAIS avec « Tout roule ».
  it("montre un squelette tant que les lectures sont en vol, jamais « Tout roule »", () => {
    plansData = undefined;
    renderRadar({});

    expect(screen.getByText(/Chargement des éléments à traiter/)).toBeInTheDocument();
    expect(screen.queryByText(/Rien à l'horizon/)).not.toBeInTheDocument();
  });

  it("asks for the school zone when unknown", () => {
    renderRadar({ zone: null });
    expect(screen.getByText(COCKPIT_TEXTS.schoolZoneToSet)).toBeInTheDocument();
  });

  it("does not flash the zone card while holidays are loading", () => {
    renderRadar({ zone: null, zoneLoading: true });
    expect(screen.queryByText(COCKPIT_TEXTS.schoolZoneToSet)).not.toBeInTheDocument();
  });

  // NR #1 (retour fondateur 2026-07-19) : adapter une vacance MULTI-SEMAINES ouvre
  // le picker SANS matérialiser la mère — annuler ne doit laisser AUCUN événement
  // fantôme. La mère naît seulement à la confirmation des semaines.
  it("a multi-week holiday opens the week picker WITHOUT creating any entry, and cancelling leaves nothing", async () => {
    const user = userEvent.setup();
    // FUTURE → FUTURE_END (5 → 18 janv.) couvre plusieurs semaines calendaires.
    renderRadar({ holidays: [holiday] });

    expect(screen.getByText("Vacances de Noël")).toBeInTheDocument();
    expect(screen.getByText(/pas de planning/)).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Adapter" }));
    // Le picker s'ouvre…
    expect(screen.getByText(COCKPIT_TEXTS.whichWeeksToAdjust)).toBeInTheDocument();
    // …mais RIEN n'a été créé (ni mère, ni semaines).
    expect(createHolidayMutate).not.toHaveBeenCalled();
    expect(createHolidayMutateAsync).not.toHaveBeenCalled();
    expect(createWeekChildrenMutate).not.toHaveBeenCalled();

    // Annuler → toujours rien.
    await user.click(screen.getByRole("button", { name: /fermer/i }));
    expect(createHolidayMutateAsync).not.toHaveBeenCalled();
    expect(createWeekChildrenMutate).not.toHaveBeenCalled();
  });

  it("a single-week holiday materialises the period then adapts directly (no picker)", async () => {
    const user = userEvent.setup();
    const mon = mondayOf("2999-01-15");
    // Lundi → mercredi : une seule semaine calendaire → pas de picker.
    const oneWeek: SchoolHoliday = { id: "h2", label: "Pont", holidayType: "noel", startDate: mon, endDate: addDays(mon, 2), schoolYear: "2998-2999" };
    renderRadar({ holidays: [oneWeek] });

    await user.click(screen.getByRole("button", { name: "Adapter" }));
    expect(screen.queryByText(COCKPIT_TEXTS.whichWeeksToAdjust)).not.toBeInTheDocument();
    expect(createHolidayMutate).toHaveBeenCalledWith({ schoolHolidayId: "h2", label: "Pont", startDate: mon, endDate: addDays(mon, 2) }, expect.anything());
  });

  // NR #5 : plan de saison non validé → encart rouge + ajustements désactivés.
  it("blocks adjustments and shows a red banner while the season plan is not validated", () => {
    meData = { seasonPlan: { chosenScheduleId: null } };
    renderRadar({ holidays: [holiday] });

    expect(screen.getByText(COCKPIT_TEXTS.seasonPlanToValidate)).toBeInTheDocument();
    // Désactivé mais DÉCOUVRABLE (A11Y-30, `disabledReason`) : aria-disabled, pas le `disabled` natif.
    expect(screen.getByRole("button", { name: "Adapter" })).toHaveAttribute("aria-disabled", "true");
  });

  it("counts the sessions to replace on a closure without overlay", () => {
    conflictsData = { conflicts: [{ dates: [FUTURE, "2999-01-12"] }, { dates: ["2999-01-06"] }], seasonPlanChosen: true };
    renderRadar({ entries: [closure({})] });

    // D2 « nom unique » : la carte dit « planning de période absent », jamais « secondaire ».
    expect(textContaining(COCKPIT_TEXTS.sessionsToReplace(3))).toHaveTextContent(COCKPIT_TEXTS.periodPlanAbsentTail);
    expect(screen.getByRole("button", { name: "Adapter" })).toBeInTheDocument();
  });

  it("shows the season plan as incomplete when it points at nothing", () => {
    // Le serveur ne rend AUCUN conflit faute de calendrier à comparer. Sans
    // distinguer ce cas de « zéro conflit », le gestionnaire déclare une fermeture
    // de gymnase, lit que tout va bien, et n'adapte rien.
    conflictsData = { conflicts: [], seasonPlanChosen: false };
    renderRadar({ entries: [closure({})] });

    expect(screen.getByText(COCKPIT_TEXTS.seasonPlanIncompleteImpact)).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.nothingToReport)).not.toBeInTheDocument();
  });

  it("never announces « tout roule » while a closure's impact is still loading", () => {
    // Masquer une carte parce qu'on ne sait pas ENCORE, tout en annonçant que tout va
    // bien, c'est le silence qui ment — juste déplacé du libellé vers le filtre.
    conflictsPending = true;
    conflictsData = undefined;
    renderRadar({ entries: [closure({ title: "Gymnase fermé" })] });

    expect(screen.queryByText("Gymnase fermé")).not.toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.allClear)).not.toBeInTheDocument();
  });

  it("surfaces a closure whose impact could NOT be read (failed request) instead of silently dropping it", () => {
    // Requête en échec : `data` reste undefined pour toujours. La masquer cacherait
    // définitivement une fermeture qui, en vrai, tombe sur 6 séances.
    conflictsPending = false;
    conflictsData = undefined;
    renderRadar({ entries: [closure({ title: "Gymnase fermé" })] });

    expect(screen.getByText("Gymnase fermé")).toBeInTheDocument();
    // …et sans PRÉTENDRE savoir pourquoi : « planning incomplet » serait affirmer un
    // fait sur le plan qu'on n'a justement pas pu vérifier.
    expect(screen.getByText(COCKPIT_TEXTS.impactNotAssessedRetry)).toBeInTheDocument();
    expect(screen.queryByText(/Planning de la saison incomplet/)).not.toBeInTheDocument();
  });

  it("hides a closure that hits nothing on a validated plan — the radar is a to-do list, not an inventory", () => {
    // Décision fondateur : « un planning sans conflit qui a été validé, je veux rien
    // voir ». Le radar montre ce qui CHANGE par rapport au quotidien.
    conflictsData = { conflicts: [], seasonPlanChosen: true };
    renderRadar({ entries: [closure({ title: "Gymnase fermé" })] });

    expect(screen.queryByText("Gymnase fermé")).not.toBeInTheDocument();
    // …et le panneau redevient franchement vide, au lieu d'un cadre « À traiter » désert.
    expect(screen.getByText(COCKPIT_TEXTS.allClear)).toBeInTheDocument();
  });

  it("fail-closed: while plans are unresolved (no data yet), neither flashes the all-clear nor offers a misleading 'Adapter'", () => {
    // État d'une période INCONNU tant qu'on n'a pas les plans (1er chargement, ou 1er échec sans
    // donnée) : ne pas dire « tout roule » (masquerait une fermeture validée) ni proposer
    // « Adapter » (régénérerait un plan validé).
    plansData = undefined;
    renderRadar({ entries: [closure({ title: "Gymnase fermé" })] });

    expect(screen.queryByText(COCKPIT_TEXTS.allClear)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Adapter" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Voir le planning" })).not.toBeInTheDocument();
  });

  it("keeps rendering stale plans after a background refetch error (keys on data presence, not query status)", () => {
    // TanStack passe en error sur un refetch d'arrière-plan tout en gardant la donnée : le radar
    // ne doit PAS disparaître — la donnée présente reste affichable (« Voir le planning »).
    plansData = [validatedPlan("c1", "ov1")];
    renderRadar({ entries: [closure({})] });

    expect(screen.getByRole("button", { name: "Voir le planning" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Adapter" })).not.toBeInTheDocument();
  });

  // P4-266 — la pastille « à régénérer » du radar a été RETIRÉE : la péremption se dérive de
  // l'empreinte de structure servie par plan (route structure-hash), affichée sur l'écran Planning,
  // plus sur une pastille du cockpit. Les ex-tests P4-173 de pastille sont supprimés avec elle.

  it("switches to consult/adjust once the plan is validated", () => {
    // ADR-0002 lot D-b : « l'overlay existe » = le plan de la période est VALIDÉ.
    plansData = [validatedPlan("c1", "ov1")];
    renderRadar({ entries: [closure({})] });

    expect(screen.getByText(COCKPIT_TEXTS.periodPlanValidated)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Voir le planning" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Ajuster" })).toBeInTheDocument();
  });

  it("shows the all-clear when there is nothing to handle", () => {
    renderRadar();
    expect(screen.getByText(COCKPIT_TEXTS.allClear)).toBeInTheDocument();
  });

  it("shows an upcoming cutoff as a plain reminder without any CTA", () => {
    renderRadar({ entries: [closure({ id: "cut1", periodType: "cutoff", title: "Coupure de Noël" })] });

    expect(screen.getByText("Coupure de Noël")).toBeInTheDocument();
    expect(screen.getByText(/aucun entraînement/)).toBeInTheDocument();
    // Reminder only: no plan to prepare for a cutoff (no Adapter / Voir le planning).
    expect(screen.queryByRole("button", { name: "Adapter" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Voir le planning" })).not.toBeInTheDocument();
  });

  it("formats cutoff dates in short French, never raw ISO", () => {
    renderRadar({ entries: [closure({ id: "cut1", periodType: "cutoff", title: "Coupure de Noël" })] });

    // FUTURE window = 2999-01-05 → 2999-01-18: rendered as French short dates.
    expect(screen.getByText(/Du 5 janv\. 2999 au 18 janv\. 2999 · aucun entraînement/)).toBeInTheDocument();
    expect(screen.queryByText(/2999-01-05/)).not.toBeInTheDocument();
  });

  it("does not flash the all-clear while public holidays are still loading", () => {
    renderRadar({ publicHolidaysLoading: true });

    expect(screen.queryByText(COCKPIT_TEXTS.allClear)).not.toBeInTheDocument();
  });

  it("P4-9 — un férié n'a de carte que s'il TOMBE un jour d'entraînement, et la carte dit l'impact", () => {
    // Décision fondateur 2026-08-04 : « 14 juillet · jour férié » sans impact ne
    // dit rien à faire. La carte n'existe que si le planning EN VIGUEUR a des
    // séances ce jour-là, et elle les COMPTE.
    const today = todayISO();
    const nearDate = addDays(today, 10);
    const isoDay = ((d: string) => { const w = new Date(`${d}T00:00:00Z`).getUTCDay(); return 0 === w ? 7 : w; })(nearDate);
    plansData = [{ id: "pl-season", type: "SEASON", name: "Saison", startDate: today, calendarEntryId: null, chosenScheduleId: "sched-1" }];
    seasonSlotsData = [
      { id: "sl1", dayOfWeek: isoDay },
      { id: "sl2", dayOfWeek: isoDay },
      { id: "sl3", dayOfWeek: (isoDay % 7) + 1 }, // un autre jour — ne compte pas
    ];
    renderRadar({
      publicHolidays: [
        { id: "ph1", date: nearDate, label: "Férié proche", national: true },
        { id: "ph2", date: addDays(today, 60), label: "Férié lointain", national: true },
      ],
    });

    expect(screen.getByText("Férié proche")).toBeInTheDocument();
    expect(screen.getByText(/2 séances ce jour-là/)).toBeInTheDocument();
    expect(screen.queryByText("Férié lointain")).not.toBeInTheDocument();
  });

  // Les cartes « indisponibilité de gymnase » (P4-68, P2-36, P2-40, promesse 5 du masquage) sont
  // parties avec l'indisponibilité séparée (plan fermetures C1 : un gymnase qui ferme = UN fait, la
  // fermeture du calendrier, qui a sa propre carte). Filets : impact chiffré / non lu → ce fichier,
  // « counts the sessions to replace on a closure without overlay » et « surfaces a closure whose
  // impact could NOT be read » ; choix des semaines, exclusion des vacances, « Consigner », fenêtre
  // déjà planifiée → `WeekPickerDialog.test.tsx` (« prechecks every segment… », « affiche la ligne
  // d'info… », « 100 % sous vacances… », « D — 100 % déjà planifiée… ») et `DayDialog.test.tsx`
  // (picker sur plusieurs semaines, adaptation directe sur une seule) ; même chiffre que l'aperçu →
  // describe « fermeture gouvernée par un plan de période (C4/C5) » plus bas.

  it("P4-9 — un férié SANS séance ce jour-là disparaît (rien à protéger)", () => {
    const today = todayISO();
    const nearDate = addDays(today, 10);
    const isoDay = ((d: string) => { const w = new Date(`${d}T00:00:00Z`).getUTCDay(); return 0 === w ? 7 : w; })(nearDate);
    plansData = [{ id: "pl-season", type: "SEASON", name: "Saison", startDate: today, calendarEntryId: null, chosenScheduleId: "sched-1" }];
    seasonSlotsData = [{ id: "sl1", dayOfWeek: (isoDay % 7) + 1 }]; // séances un AUTRE jour
    renderRadar({ publicHolidays: [{ id: "ph1", date: nearDate, label: "Férié sans séance", national: true }] });

    expect(screen.queryByText("Férié sans séance")).not.toBeInTheDocument();
  });

  // ── P2-36 : plus de bascule silencieuse en bloc ; le picker s'ouvre et NOMME l'état ──

  // Une fermeture multi-semaines dont le plan de bloc porte déjà une version : AVANT, cliquer
  // « Reprendre » repartait en bloc SANS un mot ; MAINTENANT le picker s'ouvre et nomme le fait.
  it("ne bascule plus en bloc en silence : une fermeture déjà générée d'un bloc ouvre le picker qui le NOMME", async () => {
    const user = userEvent.setup();
    plansData = [{ id: "pl-c1", type: "CLOSURE", name: "Plan", startDate: FUTURE, calendarEntryId: "c1", chosenScheduleId: null }];
    schedulesData = [{ id: "sv1", schedulePlanId: "pl-c1", status: "COMPLETED" }];
    conflictsData = { conflicts: [{ dates: [FUTURE] }], seasonPlanChosen: true };
    renderRadar({ entries: [closure({})] });

    await user.click(screen.getByRole("button", { name: "Reprendre" }));
    expect(screen.getByText(COCKPIT_TEXTS.whichWeeksToAdjust)).toBeInTheDocument();
    expect(screen.getByText(/déjà été adaptée d'un bloc — 1 version/)).toBeInTheDocument();
    // Le repli « d'un bloc » reste offert.
    expect(screen.getByRole("button", { name: /Continuer d'un bloc/i })).toBeInTheDocument();
  });

  // La chaîne destructive n'orchestre que des DELETE de version, une par une (jamais le plan).
  it("découpe destructive : supprime chaque version du plan de bloc, une par une", async () => {
    const user = userEvent.setup();
    plansData = [{ id: "pl-c1", type: "CLOSURE", name: "Plan", startDate: FUTURE, calendarEntryId: "c1", chosenScheduleId: null }];
    schedulesData = [
      { id: "sv1", schedulePlanId: "pl-c1", status: "COMPLETED" },
      { id: "sv2", schedulePlanId: "pl-c1", status: "COMPLETED" },
    ];
    conflictsData = { conflicts: [{ dates: [FUTURE] }], seasonPlanChosen: true };
    renderRadar({ entries: [closure({})] });

    await user.click(screen.getByRole("button", { name: "Reprendre" }));
    await user.click(screen.getByRole("button", { name: /Supprimer les versions et découper en semaines/i }));
    // La confirmation nomme la portée.
    expect(screen.getByText(/supprime 2 versions déjà générées/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Supprimer et découper" }));

    expect(deleteScheduleMutateAsync).toHaveBeenCalledWith("sv1");
    expect(deleteScheduleMutateAsync).toHaveBeenCalledWith("sv2");
    expect(deleteScheduleMutateAsync).toHaveBeenCalledTimes(2);
  });

  // Bloc VALIDÉ : pas de découpe destructive ici (chaîne non atomique) — la raison est dite.
  it("bloc VALIDÉ : le picker n'offre PAS la découpe destructive, il renvoie aux gestes existants", async () => {
    const user = userEvent.setup();
    plansData = [validatedPlan("c1", "sv1")]; // chosenScheduleId non-null → validé
    schedulesData = [{ id: "sv1", schedulePlanId: "pl-c1", status: "COMPLETED" }];
    conflictsData = { conflicts: [{ dates: [FUTURE] }], seasonPlanChosen: true };
    renderRadar({ entries: [closure({})] });

    await user.click(screen.getByRole("button", { name: "Ajuster" }));
    expect(screen.getByText(/déjà été adaptée d'un bloc/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Supprimer les versions et découper/i })).not.toBeInTheDocument();
    expect(screen.getByText(COCKPIT_TEXTS.blockValidatedHint)).toBeInTheDocument();
  });

  // Une version EN GÉNÉRATION : la découpe est désactivée avec sa raison.
  it("génération en vol : la découpe destructive est désactivée", async () => {
    const user = userEvent.setup();
    plansData = [{ id: "pl-c1", type: "CLOSURE", name: "Plan", startDate: FUTURE, calendarEntryId: "c1", chosenScheduleId: null }];
    schedulesData = [{ id: "sv1", schedulePlanId: "pl-c1", status: "GENERATING" }];
    conflictsData = { conflicts: [{ dates: [FUTURE] }], seasonPlanChosen: true };
    renderRadar({ entries: [closure({})] });

    await user.click(screen.getByRole("button", { name: "Reprendre" }));
    expect(screen.getByRole("button", { name: /Supprimer les versions et découper/i })).toBeDisabled();
  });
});

/**
 * Promesse (chantier « Fermetures de gymnase », PR 1, C4 + C5) : le radar dit le MÊME chiffre que
 * l'aperçu de la fermeture (il lit `/impact`, gardé côté serveur par
 * `ClosureImpactSaysTheSameEverywhereTest`) et, quand la fermeture tombe sur un plan de période qui
 * la GOUVERNE entièrement (`fullyGoverned`), il n'offre plus « Adapter » (qui créerait un plan
 * concurrent → 409) mais « Ouvrir le plan » ; un plan gouvernant rendu périmé a sa propre carte.
 */
describe("RadarPanel — fermeture gouvernée par un plan de période (C4/C5)", () => {
  const marsPlan = {
    entryId: "e-mars",
    title: "Vacances de mars",
    startDate: FUTURE,
    endDate: FUTURE_END,
    chosenScheduleId: "s-mars",
    loadedScheduleId: "s-mars",
    hasVersions: true,
    sessions: [{ teamId: "t-sm1", teamName: "SM1", date: "2999-01-06", venueId: "v-mistral" }],
    toRemove: { locks: 0, reservations: [] },
    regeneratedWithout: false,
  };
  const impactOf = (over: Record<string, unknown> = {}) => ({
    venueIds: ["v-mistral"],
    startDate: "2999-01-06",
    endDate: "2999-01-06",
    seasonPlanChosen: true,
    teams: [{ teamId: "t-sm1", teamName: "SM1", tierLabel: "S", tierWeight: 100, occurrences: 1 }],
    trainingOccurrences: 1,
    trainingSlotCount: 1,
    matchesToMove: [],
    governingPlans: [marsPlan],
    fullyGoverned: true,
    closedSessions: [],
    ...over,
  });

  beforeEach(() => {
    setTodayOverride("2998-12-15");
    meData = { seasonPlan: { chosenScheduleId: "s-season" } };
    plansData = [];
    schedulesData = [];
    campaignsData = [];
    plansState.failed = false;
    venueClosuresData = [];
    schoolHolidaysData = { zone: "A", items: [] };
    calendarEntriesData = [];
    plannedWindowsData = [];
    // L'ancienne lecture (`/conflicts`) dit « 1 séance » aussi : la carte reste visible quel que
    // soit le câblage — c'est le BOUTON et la carte de plan qui portent la promesse.
    conflictsData = { conflicts: [{ dates: ["2999-01-06"] }], seasonPlanChosen: true };
    conflictsPending = false;
  });
  afterEach(() => setTodayOverride(null));

  it("fermeture entièrement gouvernée : « Ouvrir le plan » remplace « Adapter » et vise la version du plan", async () => {
    const user = userEvent.setup();
    entryImpactData = impactOf();
    // Témoin : sans la clé, `{ name: undefined }` matcherait N'IMPORTE quel bouton (vert à tort).
    expect(typeof COCKPIT_TEXTS.openPlanCta).toBe("string");
    renderRadar({ entries: [closure({ title: "Mistral indisponible" })] });

    expect(screen.getAllByRole("button", { name: COCKPIT_TEXTS.openPlanCta }).length).toBeGreaterThan(0);
    expect(screen.queryByRole("button", { name: COCKPIT_TEXTS.adapt })).not.toBeInTheDocument();
    await user.click(screen.getAllByRole("button", { name: COCKPIT_TEXTS.openPlanCta })[0]);
    expect(usePlanningStore.getState().selectedScheduleId).toBe("s-mars");
  });

  it("fermeture à cheval (pas entièrement gouvernée) : « Adapter » reste offert", () => {
    entryImpactData = impactOf({ fullyGoverned: false });
    renderRadar({ entries: [closure({ title: "Mistral indisponible" })] });

    expect(screen.getByRole("button", { name: COCKPIT_TEXTS.adapt })).toBeInTheDocument();
  });

  it("le plan gouvernant périmé a sa carte, nommée par son titre", () => {
    entryImpactData = impactOf();
    renderRadar({ entries: [closure({ title: "Mistral indisponible" })] });

    expect(screen.getByText("Vacances de mars")).toBeInTheDocument();
  });

  /**
   * Défaut relevé par SWITCH (`fermetures/11a-radar-adapter-ouvrir-le-plan-cockpit-complet.png`) : la
   * carte d'une fermeture GOUVERNÉE par un plan de période disait « planning … absent » — faux, un
   * plan existe et c'est lui qu'on ouvre. Elle nomme ce plan.
   */
  it("fermeture gouvernée : la carte ne dit jamais « planning de période absent », elle nomme le plan qui gouverne", () => {
    entryImpactData = impactOf();
    renderRadar({ entries: [closure({ title: "Mistral indisponible" })] });

    const card = screen.getByText("Mistral indisponible").parentElement as HTMLElement;
    expect(card).not.toHaveTextContent(COCKPIT_TEXTS.periodPlanAbsentTail);
    expect(card).toHaveTextContent(/Vacances de mars/);
  });

  /**
   * Défaut relevé par SWITCH (`fermetures/11b-radar-apres-plans.png`) : une fois le plan régénéré sans
   * le gymnase, l'impact SERVI ne compte plus aucune séance et aucun plan périmé — il n'y a plus rien à
   * traiter, donc plus de carte (le radar est une liste de choses à faire). La visibilité lit `/impact`
   * (même vérité que l'aperçu), pas l'ancien `/conflicts`, qui compte encore une date ici.
   */
  it("plus rien à traiter selon /impact (aucune séance, aucun plan périmé) : ni carte de fermeture, ni carte de plan", () => {
    entryImpactData = impactOf({ trainingOccurrences: 0, teams: [], governingPlans: [{ ...marsPlan, sessions: [] }] });
    renderRadar({ entries: [closure({ title: "Mistral indisponible" })] });

    expect(screen.queryByText("Mistral indisponible")).not.toBeInTheDocument();
    expect(screen.queryByText("Vacances de mars")).not.toBeInTheDocument();
  });

  /**
   * Défaut relevé par SWITCH (`fermetures/11c-radar-carte-plan-perime-hiver.png`) : la carte du plan
   * périmé disait un générique « une fermeture touche ses séances ». Elle dit, avec les MÊMES mots que
   * la bannière de l'écran du plan (`PLANNING_TEXTS.staleByClosure`), quel gymnase est fermé, quand,
   * et quelles équipes y ont une séance.
   */
  it("la carte du plan périmé nomme le gymnase, les dates et les équipes, comme la bannière", () => {
    entryImpactData = impactOf({ governingPlans: [{ ...marsPlan, sessions: [{ teamId: "t-sm1", teamName: "SM1", date: "2999-01-06", venueId: "gym-1" }] }] });
    renderRadar({ entries: [closure({ title: "Mistral indisponible" })] });

    const card = screen.getByText("Vacances de mars").parentElement as HTMLElement;
    expect(card).toHaveTextContent(/Armand est fermé le 6\/1 \(SM1 y a une séance\)/);
  });

  it("le CHIFFRE de la carte vient de /impact (même chiffre que l'aperçu), pas de /conflicts", () => {
    // /conflicts dit 1 séance ; /impact (la vérité de l'aperçu, jours rouverts et capture inversée
    // compris) en dit 3. Le radar affiche 3.
    entryImpactData = impactOf({ fullyGoverned: false, governingPlans: [], trainingOccurrences: 3 });
    renderRadar({ entries: [closure({ title: "Mistral indisponible" })] });

    expect(screen.getByText(/3 séances à replacer/)).toBeInTheDocument();
  });
});

describe("RadarPanel — échec de lecture jamais « Tout roule » (UXS-09)", () => {
  // L'horloge n'importe pas ici : on exerce les drapeaux d'échec passés en prop par le cockpit.
  beforeEach(() => setTodayOverride("2998-12-15"));
  afterEach(() => setTodayOverride(null));

  it("entriesFailed → bandeau « liste peut-être incomplète », jamais « Rien à l'horizon »", () => {
    renderRadar({ entriesFailed: true });

    expect(screen.getByText(/Impossible de charger les éléments à traiter/)).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.allClear)).not.toBeInTheDocument();
  });

  it("publicHolidaysFailed → bandeau d'échec, jamais « Rien à l'horizon »", () => {
    renderRadar({ publicHolidaysFailed: true });

    expect(screen.getByText(/Impossible de charger les éléments à traiter/)).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.allClear)).not.toBeInTheDocument();
  });

  it("entriesLoading → squelette, ni « Rien à l'horizon » ni bandeau d'échec", () => {
    renderRadar({ entriesLoading: true });

    expect(screen.getByText(COCKPIT_TEXTS.loadingItemsToHandle)).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.allClear)).not.toBeInTheDocument();
    expect(screen.queryByText(/Impossible de charger les éléments à traiter/)).not.toBeInTheDocument();
  });

  /**
   * Chantier Membre (PR 2) : l'Accueil d'un Membre est SANS GESTES — le radar se lit (la vacance
   * à venir est nommée) mais n'offre ni « Adapter » ni « Reprendre » ; pas de bannière de
   * consultation sur l'Accueil (plan §3.2). Témoin gestionnaire : le cas « replie la carte de
   * couverture… » ci-dessus voit « Adapter » sur le même décor.
   */
  describe("Membre (consultation)", () => {
    beforeEach(() => {
      meData = { seasonPlan: { chosenScheduleId: "s-season" } };
      conflictsData = undefined;
      conflictsPending = false;
      plansData = [];
      seasonSlotsData = [];
      schedulesData = [];
      campaignsData = [];
      plansState.failed = false;
      venueClosuresData = [];
      schoolHolidaysData = { zone: "A", items: [] };
      calendarEntriesData = [];
      plannedWindowsData = [];
    });
    afterEach(() => {
      canManage = true;
    });

    it("lit le radar sans aucun geste, sans bannière de consultation", () => {
      canManage = false;
      const w1s = mondayOf("2999-01-15");
      renderRadar({
        holidays: [holiday],
        entries: [
          closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 3), endDate: addDays(w1s, 8) }),
          closure({ id: "w1", title: "S1", parentEntryId: "m1", startDate: w1s, endDate: addDays(w1s, 6) }),
        ],
      });
      expect(screen.getByText(/semaines? à venir couverte/)).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: "Adapter" })).not.toBeInTheDocument();
      expect(screen.queryByRole("button", { name: "Reprendre" })).not.toBeInTheDocument();
      expect(screen.queryByText(SESSION_TEXTS.readOnlyNotice)).not.toBeInTheDocument();
    });
  });
});

/**
 * P4-503 — un planning de période commencé se valide seul (7 jours après le début de la période).
 * Le serveur CALCULE l'alerte (`alert`) et la mise en sourdine (`radarDismissed`) de chaque plan
 * (plan §4, D8) ; le radar ne dérive rien, il LIT ces deux champs : une carte d'alerte par plan
 * qui en porte une (titrée du nom du plan servi), et une période « vue » sort du radar jusqu'à sa
 * fin (cartes génériques, semaine orpheline, couverture de la mère, carte de fermeture). Les
 * gestes « J'ai vu » et « Reprendre » sont des ÉCRITURES : réservés aux gestionnaires (C2).
 * Jumeau serveur : `backend/tests/Integration/Api/SchedulePlanAlertSeenTest.php` (route + champs servis).
 */
describe("RadarPanel — alerte d'un planning de période commencé (P4-503)", () => {
  const TODAY = "2998-12-15";
  const STARTED = "2998-12-08";
  const ENDS = "2998-12-20";

  /** Une période de vacances COMMENCÉE (racine), sans enfant. */
  const startedHoliday = (id: string, title: string): CalendarEntry => closure({ id, periodType: "holiday", title, startDate: STARTED, endDate: ENDS });

  /** Un plan de période tel que le sert `SchedulePlanResource` après P4-503. */
  const periodPlan = (calendarEntryId: string, over: Partial<SchedulePlan>): SchedulePlan => ({
    id: `pl-${calendarEntryId}`,
    type: "HOLIDAY",
    name: "Plan",
    startDate: STARTED,
    calendarEntryId,
    chosenScheduleId: null,
    autoValidated: false,
    alert: null,
    radarDismissed: false,
    ...over,
  });

  beforeEach(() => {
    setTodayOverride(TODAY);
    meData = { seasonPlan: { chosenScheduleId: "s-season" } };
    conflictsData = undefined;
    conflictsPending = false;
    plansData = [];
    seasonSlotsData = [];
    schedulesData = [];
    campaignsData = [];
    plansState.failed = false;
    venueClosuresData = [];
    schoolHolidaysData = { zone: "A", items: [] };
    calendarEntriesData = [];
    plannedWindowsData = [];
    entryImpactData = undefined;
    markPlanAlertSeen.mockReset();
    usePlanningStore.getState().setSelectedScheduleId(null);
  });
  afterEach(() => {
    setTodayOverride(null);
    canManage = true;
  });

  /** Une période validée automatiquement avec des versions gardées a SA carte, titrée du nom du plan, qui dit la version retenue et combien d'autres sont gardées. */
  it("montre une carte « validée automatiquement » par plan, titrée du nom du plan, avec le détail version/gardées", () => {
    plansData = [
      periodPlan("h1", { name: "Noël — planning", chosenScheduleId: "s-v2", autoValidated: true, alert: { kind: "auto_validated", chosenVersionNumber: 2, keptVersionCount: 1 } }),
      periodPlan("h2", { name: "Hiver — planning", chosenScheduleId: "s-w3", autoValidated: true, alert: { kind: "auto_validated", chosenVersionNumber: 3, keptVersionCount: 2 } }),
    ];
    schedulesData = [{ schedulePlanId: "pl-h1" }, { schedulePlanId: "pl-h2" }];
    renderRadar({ entries: [startedHoliday("h1", "Vacances de Noël"), startedHoliday("h2", "Vacances d'hiver")] });

    expect(screen.getByText("Noël — planning")).toBeInTheDocument();
    expect(screen.getByText(COCKPIT_TEXTS.autoValidatedDetail(2, 1))).toBeInTheDocument();
    expect(screen.getByText("Hiver — planning")).toBeInTheDocument();
    expect(screen.getByText(COCKPIT_TEXTS.autoValidatedDetail(3, 2))).toBeInTheDocument();
    expect(screen.getByRole("button", { name: COCKPIT_TEXTS.seenFor("Noël — planning") })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: COCKPIT_TEXTS.seenFor("Hiver — planning") })).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.allClear)).not.toBeInTheDocument();
  });

  /** « J'ai vu » sur une carte « validée automatiquement » envoie la vue de CE plan et de CE type d'alerte ; « Voir le planning » ouvre la version validée. */
  it("« J'ai vu » marque l'alerte du plan, « Voir le planning » ouvre la version retenue", async () => {
    const user = userEvent.setup();
    plansData = [periodPlan("h1", { name: "Noël — planning", chosenScheduleId: "s-v2", autoValidated: true, alert: { kind: "auto_validated", chosenVersionNumber: 2, keptVersionCount: 1 } })];
    schedulesData = [{ schedulePlanId: "pl-h1" }];
    renderRadar({ entries: [startedHoliday("h1", "Vacances de Noël")] });

    await user.click(screen.getByRole("button", { name: COCKPIT_TEXTS.seenFor("Noël — planning") }));
    expect(markPlanAlertSeen).toHaveBeenCalledTimes(1);
    expect(markPlanAlertSeen.mock.calls[0][0]).toEqual({ planId: "pl-h1", kind: "auto_validated" });

    await user.click(screen.getByRole("button", { name: COCKPIT_TEXTS.viewPlanning }));
    expect(usePlanningStore.getState().selectedScheduleId).toBe("s-v2");
  });

  /** Une période commencée sans version terminée a la carte « sans planning » avec « Reprendre » et « J'ai vu », À LA PLACE de la carte générique « à finaliser ». */
  it("une période commencée sans planning a sa carte d'alerte, jamais la carte générique « en cours »", async () => {
    const user = userEvent.setup();
    plansData = [periodPlan("h1", { name: "Noël — planning", alert: { kind: "started_without_plan" } })];
    schedulesData = [];
    renderRadar({ entries: [startedHoliday("h1", "Vacances de Noël")] });

    expect(screen.getByText(COCKPIT_TEXTS.periodStartedWithoutPlan)).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.resumePlanning)).not.toBeInTheDocument();
    // Un seul « Reprendre » : celui de la carte d'alerte (la carte générique en portait un aussi).
    expect(screen.getAllByRole("button", { name: COCKPIT_TEXTS.resume })).toHaveLength(1);

    await user.click(screen.getByRole("button", { name: COCKPIT_TEXTS.seenFor("Noël — planning") }));
    expect(markPlanAlertSeen.mock.calls[0][0]).toEqual({ planId: "pl-h1", kind: "started_without_plan" });

    await user.click(screen.getByRole("button", { name: COCKPIT_TEXTS.resume }));
    expect(useWizardStore.getState().calendarEntryId).toBe("h1");
  });

  /** Une période « vue » (`radarDismissed`) sort du radar jusqu'à sa fin : ni alerte, ni carte « à finaliser » — le radar redevient « Tout roule ». */
  it("une période vue (radarDismissed) n'a plus aucune carte au radar", () => {
    plansData = [periodPlan("h1", { name: "Noël — planning", radarDismissed: true })];
    schedulesData = [];
    renderRadar({ entries: [startedHoliday("h1", "Vacances de Noël")] });

    expect(screen.queryByText(COCKPIT_TEXTS.resumePlanning)).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: COCKPIT_TEXTS.resume })).not.toBeInTheDocument();
    expect(screen.getByText(COCKPIT_TEXTS.allClear)).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.periodStartedWithoutPlan)).not.toBeInTheDocument();
  });

  /** Une semaine-enfant « vue » ne maintient plus la carte de couverture de sa mère quand c'était la seule semaine restant à couvrir. */
  it("une semaine-enfant vue ne maintient pas la carte de couverture de sa mère", () => {
    const w1s = mondayOf("2999-01-15");
    const w2s = addDays(w1s, 7);
    plansData = [
      periodPlan("w1", { type: "CLOSURE", name: "S1", chosenScheduleId: "ov1" }),
      periodPlan("w2", { type: "CLOSURE", name: "S2", radarDismissed: true }),
    ];
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Barros en travaux", startDate: addDays(w1s, 3), endDate: addDays(w2s, 1) }),
        closure({ id: "w1", title: "S1", parentEntryId: "m1", startDate: w1s, endDate: addDays(w1s, 6) }),
        closure({ id: "w2", title: "S2", parentEntryId: "m1", startDate: w2s, endDate: addDays(w2s, 6) }),
      ],
    });

    expect(screen.queryByRole("button", { name: "Déplier Barros en travaux" })).not.toBeInTheDocument();
  });

  /** Une semaine ORPHELINE (mère écartée) « vue » n'a plus sa carte dédiée. */
  it("une semaine orpheline vue n'a plus de carte « à finaliser »", () => {
    plansData = [periodPlan("w1", { type: "CLOSURE", name: "S1", radarDismissed: true })];
    renderRadar({
      entries: [
        closure({ id: "m1", title: "Barros en travaux", status: "ignored", startDate: STARTED, endDate: ENDS }),
        closure({ id: "w1", title: "S1", parentEntryId: "m1", startDate: STARTED, endDate: ENDS }),
      ],
    });

    expect(screen.queryByText(COCKPIT_TEXTS.weekPlanningToFinalize)).not.toBeInTheDocument();
    expect(screen.getByText(COCKPIT_TEXTS.allClear)).toBeInTheDocument();
  });

  /** Une FERMETURE commencée et « vue » sort aussi du radar : sa carte d'impact (ClosureRadarItem) disparaît avec l'alerte. */
  it("une fermeture commencée vue n'a plus de carte, carte d'impact comprise", () => {
    plansData = [periodPlan("c1", { type: "CLOSURE", name: "Fermeture — planning", radarDismissed: true })];
    conflictsData = { conflicts: [{ dates: ["2998-12-16", "2998-12-17"] }], seasonPlanChosen: true };
    renderRadar({ entries: [closure({ startDate: STARTED, endDate: ENDS })] });

    expect(screen.queryByText("Gym Barros fermé")).not.toBeInTheDocument();
    expect(screen.getByText(COCKPIT_TEXTS.allClear)).toBeInTheDocument();
  });

  /** Une fermeture commencée qui porte une alerte (non vue) garde sa carte d'impact : l'alerte s'AJOUTE. */
  it("une fermeture commencée en alerte garde sa carte d'impact en plus de la carte d'alerte", () => {
    plansData = [periodPlan("c1", { type: "CLOSURE", name: "Fermeture — planning", alert: { kind: "started_without_plan" } })];
    conflictsData = { conflicts: [{ dates: ["2998-12-16", "2998-12-17"] }], seasonPlanChosen: true };
    renderRadar({ entries: [closure({ startDate: STARTED, endDate: ENDS })] });

    expect(screen.getByText(COCKPIT_TEXTS.periodStartedWithoutPlan)).toBeInTheDocument();
    expect(textContaining(COCKPIT_TEXTS.sessionsToReplace(2))).toBeInTheDocument();
  });

  /**
   * Une fermeture validée AUTOMATIQUEMENT (alerte non vue) n'apparaît qu'UNE fois dans « À traiter » :
   * la carte d'alerte REMPLACE la carte générique « Planning de période validé » de la même entrée ;
   * une fois l'alerte vue (alert null, plan toujours validé), la carte générique revient.
   * Distinct du cas « commencée sans planning » ci-dessus, où la carte d'impact s'AJOUTE à l'alerte.
   */
  it("une fermeture validée automatiquement n'a que sa carte d'alerte, la carte générique revient une fois l'alerte vue", () => {
    const autoValidated = periodPlan("c1", {
      type: "CLOSURE",
      name: "Fermeture — planning",
      chosenScheduleId: "s-v1",
      autoValidated: true,
      alert: { kind: "auto_validated", chosenVersionNumber: 1, keptVersionCount: 1 },
    });
    plansData = [autoValidated];
    schedulesData = [{ schedulePlanId: "pl-c1" }];
    const entries = [closure({ startDate: STARTED, endDate: ENDS })];
    const first = renderRadar({ entries });

    expect(screen.getByText(COCKPIT_TEXTS.autoValidatedDetail(1, 1))).toBeInTheDocument();
    expect(screen.queryByText(COCKPIT_TEXTS.periodPlanValidated)).not.toBeInTheDocument();
    expect(screen.queryByText("Gym Barros fermé")).not.toBeInTheDocument();
    first.unmount();

    plansData = [{ ...autoValidated, alert: null }];
    renderRadar({ entries });

    expect(screen.queryByText(COCKPIT_TEXTS.autoValidatedDetail(1, 1))).not.toBeInTheDocument();
    expect(screen.getByText(COCKPIT_TEXTS.periodPlanValidated)).toBeInTheDocument();
    expect(screen.getByText("Gym Barros fermé")).toBeInTheDocument();
  });

  /** C2 — un Membre lit la carte d'alerte, mais n'a ni « J'ai vu » ni « Reprendre » (deux écritures) ; « Voir le planning » lui reste. */
  it("en Membre : la carte d'alerte se lit, sans « J'ai vu » ni « Reprendre »", () => {
    canManage = false;
    plansData = [
      periodPlan("h1", { name: "Noël — planning", chosenScheduleId: "s-v2", autoValidated: true, alert: { kind: "auto_validated", chosenVersionNumber: 2, keptVersionCount: 1 } }),
      periodPlan("h2", { name: "Hiver — planning", alert: { kind: "started_without_plan" } }),
    ];
    schedulesData = [{ schedulePlanId: "pl-h1" }];
    renderRadar({ entries: [startedHoliday("h1", "Vacances de Noël"), startedHoliday("h2", "Vacances d'hiver")] });

    expect(screen.getByText(COCKPIT_TEXTS.autoValidatedDetail(2, 1))).toBeInTheDocument();
    expect(screen.getByText(COCKPIT_TEXTS.periodStartedWithoutPlan)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: COCKPIT_TEXTS.viewPlanning })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: COCKPIT_TEXTS.seenFor("Noël — planning") })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: COCKPIT_TEXTS.seenFor("Hiver — planning") })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: COCKPIT_TEXTS.resume })).not.toBeInTheDocument();
  });

  /**
   * Lot 12, PR 2 (plan §6) — un planning marqué par le serveur (`structureChanged`) a sa carte à l'accueil, planning de
   * saison validé compris ; la carte n'a plus « J'ai vu » (seuls « Ne pas retravailler » et une génération réussie
   * éteignent la marque) : son geste est « Voir le planning », qui ouvre la version retenue de CE plan, Membre compris.
   * Jumeau serveur du refus du `kind` `structure_changed` : `backend/tests/Integration/Api/SchedulePlanAlertSeenTest.php`.
   */
  it.each([true, false])("un planning marqué « à revoir » a sa carte, saison comprise ; « Voir le planning » l'ouvre, jamais « J'ai vu » (gestionnaire : %s)", async (manager) => {
    canManage = manager;
    try {
      const user = userEvent.setup();
      plansData = [
        { id: "pl-season", type: "SEASON", name: "Planning de la saison", startDate: "2998-08-01", calendarEntryId: null, chosenScheduleId: "s-season", structureChanged: true },
        periodPlan("h1", { name: "Hiver — planning", chosenScheduleId: "s-w1", structureChanged: true }),
      ];
      schedulesData = [{ schedulePlanId: "pl-h1" }, { schedulePlanId: "pl-season" }];
      renderRadar({ entries: [startedHoliday("h1", "Vacances d'hiver")] });

      const cards = screen.getAllByText(COCKPIT_TEXTS.structureChangedNotice).map((notice) => notice.closest("div.rounded-md") as HTMLElement);
      expect(cards).toHaveLength(2);
      expect(screen.queryByText(COCKPIT_TEXTS.allClear)).not.toBeInTheDocument();
      expect(screen.queryByRole("button", { name: COCKPIT_TEXTS.seenFor("Planning de la saison") })).not.toBeInTheDocument();
      expect(screen.queryByRole("button", { name: COCKPIT_TEXTS.seenFor("Hiver — planning") })).not.toBeInTheDocument();

      const seasonCard = cards.find((card) => within(card).queryByText("Planning de la saison")) as HTMLElement;
      await user.click(within(seasonCard).getByRole("button", { name: COCKPIT_TEXTS.viewPlanning }));
      expect(usePlanningStore.getState().selectedScheduleId).toBe("s-season");
    } finally {
      canManage = true;
    }
  });
});
