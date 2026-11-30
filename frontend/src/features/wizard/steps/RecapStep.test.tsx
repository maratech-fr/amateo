import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { renderWithProviders } from "@/test/utils";
import { WIZARD_TEXTS } from "../texts";
import { dayLabelLong } from "@/shared/lib/days";

import type { ImplicitRuleKey, SharedTrainingBlock } from "../api";
import { WELLBEING_RULES } from "../lib/implicitRules";

const h = { reservations: [] as Array<Record<string, unknown>> };
// P2-27 — les groupes de mutualisation affichés au récap.
const sharedBlocksState: { data: SharedTrainingBlock[] } = { data: [] };

type TeamRow = { id: string; name: string; sportCategoryId: string; priorityTierId: number; tierOrder: number; gender: null; level: null; sessionsPerWeek: number; isActive: boolean };
const team = (id: string, name: string, tier: number): TeamRow => ({ id, name, sportCategoryId: "c", priorityTierId: tier, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 2, isActive: true });

// P2-15 : la COUCHE que le récap décrit — période (équipes/gymnases actifs) ou socle.
const deleteReservationMock = vi.hoisted(() => vi.fn());
// P2-62 — le retrait EN LOT d'un entraînement mutualisé passe par `mutateAsync` (N DELETE séquentiels).
const deleteReservationAsyncMock = vi.hoisted(() => vi.fn(() => Promise.resolve()));
const { recapLayer, anchorState, storeState, constraintsState, constraintsArg, constraintsByEntry, calendarEntryState, calendarEntryById, conflictsState } = vi.hoisted(() => ({
  anchorState: { value: { state: "period", planId: "plan-1" } as { state: string; planId: string | null } },
  storeState: { value: { mode: "season", calendarEntryId: null } as { mode: string; calendarEntryId: string | null } },
  // P2-22 / P2-59 — les contraintes affichées (D4) + le dernier id passé à useWizardConstraints.
  constraintsState: { data: [] as Array<Record<string, unknown>> },
  constraintsArg: { value: undefined as string | null | undefined },
  // P2-59 — genèses/faits lus PAR entrée : la semaine pour ses genèses, la mère pour ses faits.
  // Vide → repli sur `constraintsState.data`.
  constraintsByEntry: { map: {} as Record<string, Array<Record<string, unknown>>> },
  calendarEntryState: { data: { parentEntryId: null } as { parentEntryId: string | null } | undefined },
  // P2-59 — les entrées de calendrier par id (la mère porte son parentEntryId null).
  calendarEntryById: { map: {} as Record<string, { parentEntryId: string | null; title?: string }> },
  // P2-37 D5/D6 + indispo INFORMATIVE (2026-08-18) — les fermetures servies par /conflicts :
  // `closures` porte le motif, `fullyClosedVenueIds` un gymnase entièrement fermé, et
  // `effectiveClosedWeekdays` l'ÉTAT EFFECTIF jour par jour (un jour rouvert n'y figure PAS).
  conflictsState: { data: { closures: [], fullyClosedVenueIds: [], effectiveClosedWeekdays: {}, disabledVenueIds: [] } as Record<string, unknown> },
  recapLayer: {
    teams: [] as unknown[],
    pausedIds: [] as string[],
    venues: [] as unknown[],
    slots: [] as unknown[],
    teamsRead: "ready" as "loading" | "failed" | "ready",
    venuesRead: "ready" as "loading" | "failed" | "ready",
  },
}));

// Le plan de la période : ancre des réservations depuis le lot C3 (inv. 5).
vi.mock("@/features/cockpit/queries", () => ({
  useSchedulePlanForEntry: () => ({ data: { id: "plan-1" }, isLoading: false }),
  usePeriodAnchor: () => anchorState.value,
  anchorIsWritable: (a: { state: string }) => "period" === a.state || "base" === a.state,
  useCalendarEntry: (id: string | null) => ({ data: null != id && id in calendarEntryById.map ? calendarEntryById.map[id] : calendarEntryState.data }),
  useEntryConflicts: () => ({ data: conflictsState.data, isError: false, refetch: vi.fn() }),
}));
vi.mock("../queries", () => ({
  // P2-15 : le récap compte la COUCHE courante (période ou socle).
  useActiveVenues: () => ({ venues: recapLayer.venues, disabledIds: new Set<string>(), layerRead: recapLayer.venuesRead }),
  useActiveTeams: () => ({ teams: recapLayer.teams, pausedIds: new Set(recapLayer.pausedIds), layerRead: recapLayer.teamsRead }),
  useGridSlots: () => ({ data: recapLayer.slots }),
  useVenueSlots: () => ({ data: [] }),
  useWizardConstraints: (entryId?: string | null, enabled = true) => {
    constraintsArg.value = entryId;
    if (false === enabled) {
      return { data: [] };
    }
    if (null != entryId && entryId in constraintsByEntry.map) {
      return { data: constraintsByEntry.map[entryId] };
    }
    return { data: constraintsState.data };
  },
  useWizardTeamTags: () => ({ data: [] }),
  // P4-44 — le récap peut retirer une réservation orpheline (seul écran capable de la montrer).
  useDeleteReservation: () => ({ mutate: deleteReservationMock, mutateAsync: deleteReservationAsyncMock, isPending: false }),
  useReservations: () => ({ data: h.reservations }),
  useSharedTrainingBlocks: () => ({ data: sharedBlocksState.data }),
  usePriorityTiers: () => ({
    data: [
      { id: 1, label: "S", name: "Fanion", color: null },
      { id: 3, label: "B", name: "Moyenne", color: null },
    ],
  }),
}));
vi.mock("@/shared/structure/coaches", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/coaches")>()),
  useCoaches: () => ({ data: [] }),
  useCoachPlayers: () => ({ data: [] }),
  useTeamCoaches: () => ({ data: [] }),
}));
vi.mock("@/shared/structure/teams", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/teams")>()),
  useTeams: () => ({
    data: [
      { id: "t1", name: "SM1", sportCategoryId: "c", priorityTierId: 3, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 2, isActive: true },
      { id: "t2", name: "Fanion", sportCategoryId: "c", priorityTierId: 1, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 2, isActive: true },
    ],
  }),
}));
vi.mock("@/shared/structure/venues", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/venues")>()),
  useVenues: () => ({ data: [{ id: "v1", name: "Gymnase A", color: null, isActive: true }] }),
}));
// D2/D3 (lot 2) — le verdict du récap porte désormais `errors` (blocages), `warnings` et des
// notices TYPÉES (créneaux partagés). RecapStep les rend dans l'accordéon d'alertes en haut.
const validationState = vi.hoisted(() => ({ value: { errors: [], warnings: [], notices: [] } as { errors: string[]; warnings: string[]; notices: Array<{ key: string; tone: "warning" | "muted"; place: string; message: string }>; doubledReservationIds?: string[]; overlappingReservationIds?: string[]; ignoredRules?: ImplicitRuleKey[] } }));
vi.mock("../lib/useStepValidation", () => ({ useStepValidation: () => validationState.value }));
vi.mock("../store", () => ({ useWizardStore: (sel: (s: { mode: string; calendarEntryId: string | null }) => unknown) => sel(storeState.value) }));
vi.mock("@/shared/stores/toastStore", () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
// Chantier Membre (PR 2) : `useCanManage` piloté par cas (gestionnaire par défaut) ; le reste de la session reste réel.
const session = vi.hoisted(() => ({ canManage: true }));
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useCanManage: () => session.canManage,
}));

import { RecapStep } from "./RecapStep";
import { toast } from "@/shared/stores/toastStore";

/** Un bloc de mutualisation de la portée courante (P2-51) — forme minimale pour le récap. */
const recapBlock = (teamIds: string[]): SharedTrainingBlock =>
  ({ id: "g", version: 1, createdAt: "2026-08-31T00:00:00+00:00", updatedAt: "2026-08-31T00:00:00+00:00", schedulePlanId: null, teamIds, commonSessions: 1, label: null, sessions: [] });

describe("RecapStep — read-only summary", () => {
  beforeEach(() => {
    h.reservations = [];
    sharedBlocksState.data = [];
    conflictsState.data = { closures: [], fullyClosedVenueIds: [] };
    deleteReservationMock.mockClear();
    deleteReservationAsyncMock.mockClear();
    vi.mocked(toast.success).mockClear();
    // Défaut : la couche décrit les mêmes équipes que la liste de saison, aucune en pause.
    recapLayer.teams = [team("t1", "SM1", 3), team("t2", "Fanion", 1)];
    recapLayer.pausedIds = [];
    recapLayer.venues = [{ id: "v1", name: "Gymnase A", color: null, isActive: true }];
    recapLayer.slots = [];
    recapLayer.teamsRead = "ready";
    recapLayer.venuesRead = "ready";
    anchorState.value = { state: "period", planId: "plan-1" };
    storeState.value = { mode: "season", calendarEntryId: null };
    validationState.value = { errors: [], warnings: [], notices: [] };
  });

  // D3 (lot 2) — l'accordéon d'alertes vit EN HAUT, ouvert par défaut ; le bas ne porte plus
  // qu'une ligne d'état courte. Blocages + notices + warnings y sont réunis.
  describe("accordéon d'alertes en haut (D3)", () => {
    it("sans aucune alerte : pas d'accordéon, et le bas dit « Tout est prêt »", async () => {
      renderWithProviders(<RecapStep />);
      expect(await screen.findByText(/Tout est prêt/)).toBeInTheDocument();
      expect(screen.queryByText(WIZARD_TEXTS.toFixBeforeGenerating)).toBeNull();
    });

    it("avec un blocage : l'accordéon le montre en haut et le bas renvoie au détail", async () => {
      validationState.value = { errors: ["Ajoutez au moins une équipe."], warnings: [], notices: [] };
      renderWithProviders(<RecapStep />);
      expect(await screen.findByText(WIZARD_TEXTS.toFixBeforeGenerating)).toBeInTheDocument();
      expect(screen.getByText("Ajoutez au moins une équipe.")).toBeInTheDocument();
      expect(screen.getByText(/détail en haut de page/)).toBeInTheDocument();
      expect(screen.queryByText(/Tout est prêt/)).toBeNull();
    });

    it("une notice de créneau partagé partiel remonte dans l'accordéon (avertissement)", async () => {
      validationState.value = {
        errors: [],
        warnings: [],
        notices: [{ key: "s1", tone: "warning", place: "Gymnase A · Lun 18:00", message: "1 équipe(s) réservée(s) sur 2 places — la place restante restera vide." }],
      };
      renderWithProviders(<RecapStep />);
      expect(await screen.findByText(/la place restante restera vide/)).toBeInTheDocument();
      expect(screen.getByText("Gymnase A · Lun 18:00")).toBeInTheDocument();
    });

    // Une mention informe sans rien demander : elle s'affiche, mais n'est jamais comptée comme une alerte.
    describe("mention ou alerte", () => {
      const mention = { key: "m1", tone: "muted" as const, place: "Gymnase A · Sam 14:00", message: "créneau sans réservation." };
      const alert = { key: "w1", tone: "warning" as const, place: "Gymnase A · Lun 18:00", message: "la place restante restera vide." };

      it("une mention seule : affichée, sans en-tête d'alerte ni icône orange, et tout reste prêt", async () => {
        validationState.value = { errors: [], warnings: [], notices: [mention] };
        const { container } = renderWithProviders(<RecapStep />);

        expect(await screen.findByText(/créneau sans réservation/)).toBeInTheDocument();
        expect(screen.queryByRole("button", { name: /alerte\(s\) à vérifier/ })).toBeNull();
        expect(container.querySelector("svg.text-warning")).toBeNull();
        expect(screen.getByText(WIZARD_TEXTS.allReady)).toBeInTheDocument();
      });

      it("une notice warning est comptée, avec l'icône orange", async () => {
        validationState.value = { errors: [], warnings: [], notices: [alert] };
        const { container } = renderWithProviders(<RecapStep />);

        expect(await screen.findByRole("button", { name: /^1 alerte\(s\) à vérifier/ })).toBeInTheDocument();
        expect(container.querySelector("svg.text-warning")).not.toBeNull();
      });

      it("mention et alertes mêlées : la mention reste affichée mais hors du compte", async () => {
        validationState.value = { errors: [], warnings: ["Un avertissement."], notices: [mention, alert] };
        renderWithProviders(<RecapStep />);

        expect(await screen.findByRole("button", { name: /^2 alerte\(s\) à vérifier/ })).toBeInTheDocument();
        expect(screen.getByText(/créneau sans réservation/)).toBeInTheDocument();
      });
    });
  });

  /**
   * PR 1b — les règles du club réglées sur « Ignorée » s'annoncent au Récap dans un bandeau neutre,
   * à partir de la liste que le serveur renvoie (`ignoredRules`) ; ce bandeau informe, il n'est jamais
   * compté parmi les alertes. Jumeau serveur : `ValidateConstraintsTest::testTheRecapListsTheIgnoredRulesOfTheSeason`.
   */
  describe("règles ignorées (PR 1b)", () => {
    const ageTitle = WELLBEING_RULES.find((r) => "ageAscending" === r.ruleKey)?.title ?? "";

    it("le bandeau nomme la règle que le serveur dit ignorée, hors du compte des alertes", async () => {
      validationState.value = { errors: [], warnings: [], notices: [], ignoredRules: ["ageAscending"] };
      renderWithProviders(<RecapStep />);

      expect(await screen.findByText(WIZARD_TEXTS.ignoredRules([ageTitle]), { exact: false })).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: /alerte\(s\) à vérifier/ })).toBeNull();
      expect(screen.getByText(WIZARD_TEXTS.allReady)).toBeInTheDocument();
    });

    it("sans règle ignorée, aucun bandeau", async () => {
      validationState.value = { errors: [], warnings: [], notices: [], ignoredRules: [] };
      renderWithProviders(<RecapStep />);

      expect(await screen.findByText(WIZARD_TEXTS.allReady)).toBeInTheDocument();
      expect(screen.queryByText(WIZARD_TEXTS.ignoredRules([ageTitle]), { exact: false })).toBeNull();
    });
  });

  // P2-15 (retour fondateur) — LE symptôme : « je sélectionne 6 équipes sur l'overlay, il
  // me dit 49 équipes ». Le compteur décrit ce qui sera GÉNÉRÉ, donc la couche courante.
  it("compte les équipes de la PÉRIODE, pas celles du club", async () => {
    recapLayer.teams = [team("t1", "SM1", 3)];
    recapLayer.pausedIds = ["t2"];
    renderWithProviders(<RecapStep />);

    // La carte compteur du haut : sa valeur est le nombre qui sera GÉNÉRÉ.
    const card = (await screen.findAllByText(WIZARD_TEXTS.teams))[0];
    expect(card.previousElementSibling).toHaveTextContent("1");
  });

  // … et une équipe en pause reste VISIBLE, barrée : le récap sert à vérifier ce qu'on va
  // générer, y compris ce qu'on a délibérément mis de côté (décision fondateur).
  it("montre une équipe en pause, barrée, sans la compter", async () => {
    recapLayer.teams = [team("t1", "SM1", 3)];
    recapLayer.pausedIds = ["t2"];
    renderWithProviders(<RecapStep />);

    const card = (await screen.findAllByText(WIZARD_TEXTS.teams))[0];
    expect(card.previousElementSibling).toHaveTextContent("1");
    // Le détail est dans un accordéon FERMÉ par défaut : on l'ouvre pour lire la liste.
    await userEvent.click(screen.getAllByRole("button", { name: /Équipes/ })[0]);
    // L'équipe en pause y reste LISTÉE, barrée — on doit voir ce qu'on a mis de côté.
    expect(screen.getByText("Fanion")).toHaveClass("line-through");
    expect(screen.getByText(/en pause pour cette période/)).toBeInTheDocument();
  });

  // Mode période dont l'ancre n'est pas résolue : les listes lues sont celles de la
  // SAISON. Les présenter comme celles de la période serait le mensonge que ce lot
  // corrige — on l'annonce (revue #342, trouvé en appliquant la règle à TOUS ses sites).
  it("annonce que les chiffres sont ceux de la saison tant que l'ancre n'est pas résolue", async () => {
    storeState.value = { mode: "period", calendarEntryId: "entry-1" };
    anchorState.value = { state: "loading", planId: null };
    renderWithProviders(<RecapStep />);

    expect(await screen.findByText(/ne sont pas encore chargés/)).toBeInTheDocument();
  });

  // FAIL-CLOSED (P4-20/P4-1) : sur une lecture ratée on ne masque RIEN, et on le DIT.
  // Masquer en silence ferait croire à une période plus petite qu'elle n'est.
  it("ne masque rien et l'annonce quand les réglages de la période sont illisibles", async () => {
    recapLayer.teamsRead = "failed";
    renderWithProviders(<RecapStep />);

    expect(await screen.findByText(/n'a pas pu être lue/)).toBeInTheDocument();
  });

  // CHARGER ≠ ÉCHOUER (revue #342 round 2). Le premier jet repliait `loading` sur `failed` :
  // le récap d'une période affichait « n'a pas pu être lue » à CHAQUE ouverture, sur une
  // requête simplement en vol. Un bandeau d'alerte qui se déclenche en régime normal
  // apprend au gestionnaire à l'ignorer — précisément le jour où la lecture échoue.
  it("dit « en cours de lecture » — pas « échec » — pendant le premier chargement", async () => {
    recapLayer.teamsRead = "loading";
    renderWithProviders(<RecapStep />);

    expect(await screen.findByText(/est en cours de lecture/)).toBeInTheDocument();
    expect(screen.queryByText(/n'a pas pu être lue/)).not.toBeInTheDocument();
  });

  it("lists reservations by team rank (fanion before B) with NO delete button (read-only)", async () => {
    // Server order puts the rank-B team first; the accordion must show rank-S first.
    h.reservations = [
      { id: "rB", calendarEntryId: null, teamId: "t1", venueId: "v1", dayOfWeek: 2, startTime: "20:30", durationMinutes: 120 },
      { id: "rS", calendarEntryId: null, teamId: "t2", venueId: "v1", dayOfWeek: 3, startTime: "18:00", durationMinutes: 90 },
    ];
    // P4-44 : leurs créneaux EXISTENT — sinon elles seraient orphelines et ce cas
    // mesurerait l'exception au lieu de la règle (lecture seule sur les saines).
    recapLayer.slots = [
      { id: "sB", venueId: "v1", dayOfWeek: 2, startTime: "20:30", durationMinutes: 120, capacity: 1 },
      { id: "sS", venueId: "v1", dayOfWeek: 3, startTime: "18:00", durationMinutes: 90, capacity: 1 },
    ];
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    await user.click(screen.getByRole("button", { name: /Réservations/ }));

    // Rank order: the Fanion (S) row precedes the SM1 (B) row in the DOM.
    const rows = screen.getAllByText(/^(Fanion|SM1)$/).map((el) => el.textContent);
    expect(rows.indexOf("Fanion")).toBeLessThan(rows.indexOf("SM1"));

    // Le récap reste en LECTURE SEULE sur les réservations SAINES : leur geste vit à
    // l'étape « Réserver », pas ici.
    expect(screen.queryByRole("button", { name: /Retirer la réservation/ })).not.toBeInTheDocument();
  });

  /**
   * P4-44 (décision fondateur 2026-08-07) — L'UNIQUE exception à la lecture seule.
   * Une réservation ORPHELINE (créneau déplacé ou supprimé) n'a AUCUNE case où
   * s'afficher à l'étape « Réserver » : sa grille boucle sur les créneaux. Le récap
   * est donc le seul écran capable de la montrer, et le serveur BLOQUE la génération
   * dessus — un blocage sans recours atteignable enfermerait le gestionnaire (P3-20).
   */
  it("signale une réservation orpheline et permet de la retirer — seul écran qui le peut", async () => {
    // La grille n'ouvre le gymnase qu'à 18h30 ; la réservation pointe 18h00.
    recapLayer.slots = [{ id: "s1", venueId: "v1", dayOfWeek: 2, startTime: "18:30", durationMinutes: 90, capacity: 1 }];
    h.reservations = [{ id: "rOrpheline", calendarEntryId: null, teamId: "t1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90 }];
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    await user.click(screen.getByRole("button", { name: /Réservations/ }));

    expect(screen.getByText(/créneau supprimé ou déplacé/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Retirer la réservation/ })).toBeInTheDocument();
  });

  /**
   * P2-37 D5 — le prédicat LARGE : une réservation dont le gymnase est FERMÉ (ici ce jour-là)
   * devient non servie même si son créneau EXISTE encore. Le récap la nomme AVEC son motif
   * « gymnase fermé — {titre} », distinct du motif orphelin (créneau supprimé/déplacé). Et il
   * n'efface RIEN d'office (décision fondateur : on alerte) — seule la poubelle, à la main.
   */
  it("nomme l'équipe ET le motif « gymnase fermé » d'une réservation non servie, sans rien supprimer", async () => {
    // Le créneau EXISTE (donc pas orphelin ÉTROIT) — c'est la fermeture qui le rend non servi.
    recapLayer.slots = [{ id: "s1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90, capacity: 1 }];
    h.reservations = [{ id: "rFermee", calendarEntryId: null, teamId: "t1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90 }];
    // Indispo INFORMATIVE : le motif se lit de l'ÉTAT EFFECTIF servi (le jour 2 est fermé), pas
    // des fermetures brutes. `closures` reste le porteur du TITRE affiché.
    conflictsState.data = { closures: [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [2] }], fullyClosedVenueIds: [], effectiveClosedWeekdays: { v1: { "2": "default-incident" } }, disabledVenueIds: [] };
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    await user.click(screen.getByRole("button", { name: /Réservations/ }));

    // L'équipe est NOMMÉE, et le motif dit « gymnase fermé — {titre} » (pas « supprimé/déplacé »).
    expect(screen.getByText(/SM1 — gymnase fermé — Travaux/)).toBeInTheDocument();
    expect(screen.queryByText(/créneau supprimé ou déplacé/)).toBeNull();
    // Aucune suppression passive : la poubelle est là, mais rien n'a été retiré au rendu.
    expect(screen.getByRole("button", { name: /Retirer la réservation de SM1/ })).toBeInTheDocument();
    expect(deleteReservationMock).not.toHaveBeenCalled();
  });

  /**
   * Chantier Membre (PR 2) : le Récap d'un Membre NOMME la réservation non servie et son motif
   * (lecture) mais n'offre pas la poubelle. Témoin gestionnaire : le cas précédent, même décor.
   */
  it("Membre : lit la réservation non servie et son motif, sans « Retirer »", async () => {
    session.canManage = false;
    try {
      recapLayer.slots = [{ id: "s1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90, capacity: 1 }];
      h.reservations = [{ id: "rFermee", calendarEntryId: null, teamId: "t1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90 }];
      conflictsState.data = { closures: [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [2] }], fullyClosedVenueIds: [], effectiveClosedWeekdays: { v1: { "2": "default-incident" } }, disabledVenueIds: [] };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      expect(screen.getByText(/SM1 — gymnase fermé — Travaux/)).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: /Retirer la réservation de SM1/ })).not.toBeInTheDocument();
    } finally {
      session.canManage = true;
    }
  });

  // Indispo INFORMATIVE (2026-08-18) — item 7 : le récap lit l'ÉTAT EFFECTIF, pas les fermetures
  // brutes. Un jour ROUVERT (masque OPEN) n'apparaît PAS dans `effectiveClosedWeekdays`, donc une
  // réservation ce jour-là n'est plus annoncée fermée alors qu'une fermeture brute la couvrait.
  it("n'annonce PAS fermée une réservation sur un jour rouvert malgré l'indisponibilité (état effectif)", async () => {
    recapLayer.slots = [{ id: "s1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90, capacity: 1 }];
    h.reservations = [{ id: "rReouvert", calendarEntryId: null, teamId: "t1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90 }];
    // La fermeture BRUTE couvre le jour 2, mais l'état EFFECTIF ne le liste pas (rouvert) :
    // le récap ne doit rien annoncer de fermé sur cette réservation.
    conflictsState.data = { closures: [{ constraintId: "cc", venueId: "v1", title: "Travaux", startDate: "2026-05-01", endDate: "2026-05-10", weekdays: [2] }], fullyClosedVenueIds: [], effectiveClosedWeekdays: {}, disabledVenueIds: [] };
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    await user.click(screen.getByRole("button", { name: /Réservations/ }));

    expect(screen.queryByText(/gymnase fermé/)).toBeNull();
    expect(screen.queryByRole("button", { name: /Retirer la réservation de SM1/ })).toBeNull();
  });

  // Une seule séance par jour : le serveur désigne les réservations à retirer, elles sont pourtant bien servies.
  describe("réservations de la même équipe le même jour", () => {
    const tuesdayWindows = [
      { id: "s1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90, capacity: 2 },
      { id: "s2", venueId: "v1", dayOfWeek: 2, startTime: "20:30", durationMinutes: 90, capacity: 2 },
    ];
    const at = (id: string, teamId: string, startTime: string) => ({ id, calendarEntryId: null, teamId, venueId: "v1", dayOfWeek: 2, startTime, durationMinutes: 90 });

    it("donne une poubelle à chaque ligne désignée, et le retrait vise cette ligne", async () => {
      recapLayer.slots = tuesdayWindows;
      h.reservations = [at("r1", "t1", "18:00"), at("r2", "t1", "20:30")];
      validationState.value = { errors: ["SM1 est réservée deux fois"], warnings: [], notices: [], doubledReservationIds: ["r1", "r2"] };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      const removes = screen.getAllByRole("button", { name: /^Retirer la réservation de SM1/ });
      expect(removes).toHaveLength(2);

      await user.click(removes[1]);
      await user.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Retirer" }));
      expect(deleteReservationMock).toHaveBeenCalledTimes(1);
      expect(deleteReservationMock.mock.calls[0][0]).toBe("r2");
    });

    it("TÉMOIN : une ligne servie non désignée reste en lecture seule, sans motif", async () => {
      recapLayer.slots = tuesdayWindows;
      h.reservations = [at("r1", "t1", "18:00"), at("r2", "t2", "20:30")];
      validationState.value = { errors: [], warnings: [], notices: [], doubledReservationIds: ["r1"] };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      expect(screen.getByRole("button", { name: /^Retirer la réservation de SM1/ })).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: /^Retirer la réservation de Fanion/ })).toBeNull();
      expect(screen.getAllByText(WIZARD_TEXTS.tooManySessionsSameDay(dayLabelLong(2)), { exact: false })).toHaveLength(1);
    });

    // A30 (avenant du plan 1a) : la ligne bloquée porte le motif que le SERVEUR donne, lu dans l'une
    // des deux listes ; l'écran ne déduit jamais un chevauchement des heures. Jumeau serveur :
    // `RecapRefusesASecondSessionSameDayTest::testEachBlockedLineCarriesOneCauseInBothResponseBodies`.
    it("chaque ligne bloquée dit la cause que le serveur donne : trop de séances, ou chevauche", async () => {
      recapLayer.slots = tuesdayWindows;
      // Mêmes heures que le témoin, disjointes : seul le serveur dit que r2 chevauche (l'écran ne recalcule rien).
      h.reservations = [at("r1", "t1", "18:00"), at("r2", "t1", "20:30")];
      validationState.value = { errors: ["SM1 est réservée deux fois"], warnings: [], notices: [], doubledReservationIds: ["r1"], overlappingReservationIds: ["r2"] };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      expect(screen.getAllByRole("button", { name: /^Retirer la réservation de SM1/ })).toHaveLength(2);
      expect(screen.getAllByText(WIZARD_TEXTS.tooManySessionsSameDay(dayLabelLong(2)), { exact: false })).toHaveLength(1);
      expect(screen.getAllByText(WIZARD_TEXTS.overlappingSessionSameDay(dayLabelLong(2)), { exact: false })).toHaveLength(1);
    });

    it("un groupe désigné se retire en lot, case par case : on ne casse jamais le groupe", async () => {
      recapLayer.slots = tuesdayWindows;
      h.reservations = [at("a1", "t1", "18:00"), at("b1", "t2", "18:00"), at("a2", "t1", "20:30"), at("b2", "t2", "20:30")];
      sharedBlocksState.data = [recapBlock(["t1", "t2"])];
      validationState.value = { errors: ["réservées deux fois"], warnings: [], notices: [], doubledReservationIds: ["a1", "b1", "a2", "b2"] };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      expect(screen.getAllByRole("button", { name: /^Retirer l'entraînement mutualisé SM1 \+ Fanion/ })).toHaveLength(2);
      expect(screen.queryByRole("button", { name: /^Retirer la réservation de SM1/ })).toBeNull();
    });

    // Le gestionnaire doit savoir POURQUOI une ligne bien servie porte une poubelle, et laquelle il retire.
    it("chaque ligne désignée dit son motif : la deuxième séance du jour", async () => {
      recapLayer.slots = tuesdayWindows;
      h.reservations = [at("r1", "t1", "18:00"), at("r2", "t1", "20:30")];
      validationState.value = { errors: ["SM1 est réservée deux fois"], warnings: [], notices: [], doubledReservationIds: ["r1", "r2"] };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      expect(screen.getAllByText(WIZARD_TEXTS.tooManySessionsSameDay(dayLabelLong(2)), { exact: false })).toHaveLength(2);
    });

    it("chaque poubelle désignée a un nom accessible distinct : jour, gymnase, heure", async () => {
      recapLayer.slots = tuesdayWindows;
      h.reservations = [at("r1", "t1", "18:00"), at("r2", "t1", "20:30")];
      validationState.value = { errors: ["SM1 est réservée deux fois"], warnings: [], notices: [], doubledReservationIds: ["r1", "r2"] };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      const names = screen.getAllByRole("button", { name: /^Retirer la réservation de SM1/ }).map((button) => button.getAttribute("aria-label") ?? button.textContent ?? "");
      expect(new Set(names).size).toBe(2);
      for (const [name, hour] of [[names[0], "18:00"], [names[1], "20:30"]]) {
        expect(name).toMatch(/\bmar/i);
        expect(name).toContain("Gymnase A");
        expect(name).toContain(hour);
      }
    });

    it("chaque ligne de groupe désignée dit son motif et a un nom accessible distinct", async () => {
      recapLayer.slots = tuesdayWindows;
      h.reservations = [at("a1", "t1", "18:00"), at("b1", "t2", "18:00"), at("a2", "t1", "20:30"), at("b2", "t2", "20:30")];
      sharedBlocksState.data = [recapBlock(["t1", "t2"])];
      validationState.value = { errors: ["réservées deux fois"], warnings: [], notices: [], doubledReservationIds: ["a1", "b1", "a2", "b2"] };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      expect(screen.getAllByText(WIZARD_TEXTS.tooManySessionsSameDay(dayLabelLong(2)), { exact: false })).toHaveLength(2);
      const names = screen.getAllByRole("button", { name: /^Retirer l'entraînement mutualisé SM1 \+ Fanion/ }).map((button) => button.getAttribute("aria-label") ?? "");
      expect(new Set(names).size).toBe(2);
      expect(names.every((name) => /\bmar/i.test(name) && name.includes("Gymnase A"))).toBe(true);
      expect(names.some((name) => name.includes("18:00")) && names.some((name) => name.includes("20:30"))).toBe(true);
    });

    // Réservation de SAISON : la confirmation nomme la séance retirée, et ne parle pas d'une période.
    it.each([
      ["une réservation", [at("r1", "t1", "18:00"), at("r2", "t1", "20:30")], ["r1", "r2"], [] as SharedTrainingBlock[], /^Retirer la réservation de SM1/],
      ["un groupe", [at("a1", "t1", "18:00"), at("b1", "t2", "18:00"), at("a2", "t1", "20:30"), at("b2", "t2", "20:30")], ["a1", "b1", "a2", "b2"], [recapBlock(["t1", "t2"])], /^Retirer l'entraînement mutualisé SM1 \+ Fanion/],
    ])("la confirmation du retrait d'%s nomme le jour et le gymnase, sans dire « période »", async (_, reservations, doubled, blocks, removeName) => {
      recapLayer.slots = tuesdayWindows;
      h.reservations = reservations;
      sharedBlocksState.data = blocks;
      validationState.value = { errors: ["deux fois le mardi"], warnings: [], notices: [], doubledReservationIds: doubled };
      const user = userEvent.setup();
      renderWithProviders(<RecapStep />);

      await user.click(screen.getByRole("button", { name: /Réservations/ }));
      await user.click(screen.getAllByRole("button", { name: removeName })[0]);
      const dialog = screen.getByRole("dialog");
      expect(dialog.textContent).toMatch(/\bmar/i);
      expect(dialog.textContent).toContain("Gymnase A");
      expect(dialog.textContent).not.toMatch(/période/i);
    });
  });

  // P2-62 — on ne retire pas une équipe d'un groupe, on retire le groupe : les réservations
  // NON SERVIES d'une même case formant un entraînement mutualisé se fondent en UNE ligne de lot.
  it("fond les réservations non servies d'un entraînement mutualisé en UNE ligne, retirée en lot", async () => {
    recapLayer.slots = [{ id: "s1", venueId: "v1", dayOfWeek: 2, startTime: "18:30", durationMinutes: 90, capacity: 1 }];
    h.reservations = [
      { id: "rA", calendarEntryId: null, teamId: "t1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90 },
      { id: "rB", calendarEntryId: null, teamId: "t2", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90 },
    ];
    sharedBlocksState.data = [recapBlock(["t1", "t2"])];
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    await user.click(screen.getByRole("button", { name: /Réservations/ }));

    // UNE ligne de lot (membres nommés), UN bouton — pas deux verrous individuels.
    const remove = screen.getByRole("button", { name: /^Retirer l'entraînement mutualisé SM1 \+ Fanion/ });
    expect(screen.queryByRole("button", { name: /^Retirer la réservation de SM1/ })).toBeNull();
    expect(screen.queryByRole("button", { name: /^Retirer la réservation de Fanion/ })).toBeNull();

    await user.click(remove);

    // N2 (PR 5/7) — le retrait passe désormais par une confirmation : rien n'est supprimé au
    // premier clic, il faut confirmer « Retirer » dans la ConfirmDialog.
    expect(deleteReservationAsyncMock).not.toHaveBeenCalled();
    await user.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Retirer" }));

    // N DELETE séquentiels (mutateAsync) puis un toast de succès nommant le lot.
    expect(deleteReservationAsyncMock).toHaveBeenCalledTimes(2);
    expect(deleteReservationAsyncMock).toHaveBeenCalledWith("rA");
    expect(deleteReservationAsyncMock).toHaveBeenCalledWith("rB");
    expect(toast.success).toHaveBeenCalledWith("Entraînement mutualisé SM1 + Fanion retiré");
  });

  it("deux réservations non servies sur la même case SANS bloc restent DEUX lignes", async () => {
    recapLayer.slots = [{ id: "s1", venueId: "v1", dayOfWeek: 2, startTime: "18:30", durationMinutes: 90, capacity: 1 }];
    h.reservations = [
      { id: "rA", calendarEntryId: null, teamId: "t1", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90 },
      { id: "rB", calendarEntryId: null, teamId: "t2", venueId: "v1", dayOfWeek: 2, startTime: "18:00", durationMinutes: 90 },
    ];
    sharedBlocksState.data = []; // aucun bloc : aucune fusion, chacune sa ligne.
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    await user.click(screen.getByRole("button", { name: /Réservations/ }));

    expect(screen.getByRole("button", { name: /^Retirer la réservation de SM1/ })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /^Retirer la réservation de Fanion/ })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /entraînement mutualisé/ })).toBeNull();
  });

  it("shows the team tiers open by default (ranks visible at first glance)", async () => {
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    // Open the outer "Équipes" accordion; the tier groups inside must be OPEN
    // (their team rows visible) with their rank labels shown, S before B.
    const equipesHeaders = screen.getAllByRole("button", { name: /Équipes/ });
    await user.click(equipesHeaders[0]);

    const sHeader = screen.getByRole("button", { name: /S · Fanion/ });
    expect(sHeader).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /B · Moyenne/ })).toBeInTheDocument();
    // defaultOpen: the S tier's team row is already visible without a click.
    expect(within(sHeader.parentElement as HTMLElement).getByText("Fanion")).toBeInTheDocument();
  });
});

/**
 * Décision P3-8 (2026-08-04) — le récap avertit sur les créneaux PARTAGÉS sans bloquer.
 * La règle vit en fonction pure (`sharedSlotStatuses`, testée à part) ; ici on garde le
 * CÂBLAGE : l'écran rend bien les deux messages, nommés par gymnase · jour · heure.
 */
// D2/D3 (lot 2) — les notices de créneau partagé sont désormais CALCULÉES par le verdict
// (`useStepValidation`, couvert par `reservationSlots.test.ts` + `useStepValidation.hook.test.tsx`)
// et RENDUES par le récap dans l'accordéon d'alertes, EN HAUT (revirement 2026-10-09 de la
// décision « en bas » du 2026-08-04). Ces tests ne vérifient plus que le RENDU et sa place.
describe("RecapStep — créneaux partagés (notices du verdict, D2/D3)", () => {
  beforeEach(() => {
    recapLayer.teams = [team("t1", "SM1", 3), team("t2", "Fanion", 1)];
    recapLayer.pausedIds = [];
    recapLayer.venues = [{ id: "v1", name: "Gymnase A", color: null, isActive: true, canSplit: true }];
    recapLayer.slots = [];
    recapLayer.teamsRead = "ready";
    recapLayer.venuesRead = "ready";
    anchorState.value = { state: "period", planId: "plan-1" };
    storeState.value = { mode: "season", calendarEntryId: null };
    validationState.value = { errors: [], warnings: [], notices: [] };
  });

  it("rend une notice d'information (créneau partagé sans réservation) venue du verdict", () => {
    validationState.value = { errors: [], warnings: [], notices: [{ key: "sl1", tone: "muted", place: "Gymnase A · Sam 14:00", message: "créneau partagé (2 places) sans réservation — le système associera les équipes lui-même." }] };
    renderWithProviders(<RecapStep />);
    expect(screen.getByText(/le système associera les équipes lui-même/)).toBeInTheDocument();
    expect(screen.getByText(/Gymnase A · Sam 14:00/)).toBeInTheDocument();
  });

  it("place l'accordéon d'alertes EN HAUT, avant les compteurs (D3, revirement 2026-10-09)", () => {
    validationState.value = { errors: [], warnings: [], notices: [{ key: "sl1", tone: "muted", place: "Gymnase A · Sam 14:00", message: "créneau partagé (2 places) sans réservation." }] };
    renderWithProviders(<RecapStep />);
    const notice = screen.getByText(/Gymnase A · Sam 14:00/);
    const counters = screen.getAllByText(WIZARD_TEXTS.teams)[0];
    // PRECEDING = l'accordéon vient AVANT les compteurs dans le DOM (il est en haut de page).
    expect(counters.compareDocumentPosition(notice) & Node.DOCUMENT_POSITION_PRECEDING).toBeTruthy();
  });

  it("avertit qu'un créneau partagé PARTIELLEMENT réservé gardera sa place vide (ALIGN-07)", () => {
    validationState.value = { errors: [], warnings: [], notices: [{ key: "sl1", tone: "warning", place: "Gymnase A · Sam 14:00", message: "1 équipe(s) réservée(s) sur 2 places — le système ne complétera pas ce créneau, la place restante restera vide." }] };
    renderWithProviders(<RecapStep />);
    expect(screen.getByText(/le système ne complétera pas ce créneau/)).toBeInTheDocument();
  });
});

/**
 * D4/D5 (P2-22) — une fermeture de gymnase (venue_closed) se range sous SON gymnase et
 * affiche ses dates ; et une semaine enfant lit ses datées par la MÈRE.
 */
describe("RecapStep — fermetures de gymnase et semaine enfant", () => {
  beforeEach(() => {
    h.reservations = [];
    conflictsState.data = { closures: [], fullyClosedVenueIds: [] };
    deleteReservationMock.mockClear();
    recapLayer.teams = [team("t1", "SM1", 3), team("t2", "Fanion", 1)];
    recapLayer.pausedIds = [];
    recapLayer.venues = [{ id: "v1", name: "Gymnase A", color: null, isActive: true }];
    recapLayer.slots = [];
    recapLayer.teamsRead = "ready";
    recapLayer.venuesRead = "ready";
    anchorState.value = { state: "period", planId: "plan-1" };
    storeState.value = { mode: "season", calendarEntryId: null };
    constraintsState.data = [];
    constraintsByEntry.map = {};
    calendarEntryById.map = {};
    calendarEntryState.data = { parentEntryId: null };
  });

  it("range une fermeture sous son gymnase et affiche ses dates en meta (D4)", async () => {
    constraintsState.data = [{ id: "cc", name: "Gymnase A fermé", scope: "FACILITY", scopeTargetId: "v1", family: "FACILITY", ruleType: "HARD", config: { type: "venue_closed", startDate: "2026-05-01", endDate: "2026-05-10" }, isActive: true }];
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    await user.click(screen.getByRole("button", { name: /Contraintes/ }));
    expect(screen.getByText("Gymnase A fermé")).toBeInTheDocument();
    // Le nom porte déjà le titre ; la meta porte les dates (format fr), pas l'enum de règle.
    expect(screen.getByText(/du 1 mai 2026 au 10 mai 2026/)).toBeInTheDocument();
  });

  // P2-59 — le récap d'une semaine enfant affiche l'UNION genèses (datées de la semaine) ∪
  // faits (datés de la mère), miroir de CalendarEntry::datedConstraintSourceIds. Read-only ici.
  it("affiche l'union genèses (semaine) ∪ faits (mère) depuis une semaine enfant (P2-59)", async () => {
    storeState.value = { mode: "period", calendarEntryId: "child-week" };
    calendarEntryState.data = { parentEntryId: "mother-1" };
    calendarEntryById.map = { "mother-1": { parentEntryId: null, title: "Vacances d'été" } };
    constraintsByEntry.map = {
      "child-week": [{ id: "g1", name: "Genèse de la semaine", scope: "CLUB", scopeTargetId: null, family: "DAY", ruleType: "HARD", config: { forbiddenDays: [1] }, isActive: true }],
      "mother-1": [{ id: "f1", name: "Fait de la mère", scope: "CLUB", scopeTargetId: null, family: "DAY", ruleType: "HARD", config: { forbiddenDays: [7] }, isActive: true }],
    };
    const user = userEvent.setup();
    renderWithProviders(<RecapStep />);

    await user.click(screen.getByRole("button", { name: /Contraintes/ }));
    expect(screen.getByText("Genèse de la semaine")).toBeInTheDocument();
    expect(screen.getByText("Fait de la mère")).toBeInTheDocument();
  });

  // P2-51 — une section « Mutualisation » à côté des réservations : une ligne par bloc de la
  // portée courante, nommé avec le libellé partagé.
  it("liste les blocs de mutualisation de la portée courante", async () => {
    sharedBlocksState.data = [
      { id: "g1", version: 1, createdAt: "2026-08-17T00:00:00+00:00", updatedAt: "2026-08-17T00:00:00+00:00", schedulePlanId: "plan-1", teamIds: ["t1", "t2"], commonSessions: 1, label: null, sessions: [] },
    ];
    renderWithProviders(<RecapStep />);

    await userEvent.click(screen.getByRole("button", { name: /Mutualisation/ }));
    expect(screen.getByText("SM1 + Fanion — 1 séance commune")).toBeInTheDocument();
  });
});
