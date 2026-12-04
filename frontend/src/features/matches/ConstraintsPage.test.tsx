import { fireEvent, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { SESSION_TEXTS } from "@/shared/session/texts";
import { useSeasonStore } from "@/shared/stores/seasonStore";
import { renderWithProviders } from "@/test/utils";

import type { ClubLeagueWindow, LeagueWindowsResponse, MatchConstraint, MatchConstraintCoherence, PriorityTier } from "./api";
import type { Coach } from "@/shared/structure/coaches";
import type { Team } from "@/shared/structure/teams";
import type { Venue } from "@/shared/structure/venues";
import { ConstraintsPage } from "./ConstraintsPage";
import { MATCHES_TEXTS } from "./texts";

const createWindow = vi.fn();
const updateWindow = vi.fn();
const deleteWindow = vi.fn();
const windowsState: { data: ClubLeagueWindow[] | undefined; isError: boolean } = { data: [], isError: false };
// Lot 7 PR 5 — le repli de ligue vient du SERVEUR (`GET /api/league-match-windows`, `leagueFallback`).
const leagueWindowsState: { data: LeagueWindowsResponse | undefined; isError: boolean } = {
  data: { league: "AURA", items: [], resolvedTeamWindows: {}, leagueFallback: null },
  isError: false,
};
const createRule = vi.fn();
const updateRule = vi.fn();
const deleteRule = vi.fn();
const rulesState: { data: MatchConstraint[] | undefined; isError: boolean } = { data: [], isError: false };
const coherenceState: { data: MatchConstraintCoherence } = { data: { byRule: [], byHabit: [] } };
const teamsState: { data: Team[] | undefined; isError: boolean } = { data: [], isError: false };
const venuesState: { data: Venue[] | undefined; isError: boolean } = { data: [], isError: false };
// Les paliers de rang alimentent le groupage du `TeamSelect` de la ligne d'ajout ; une liste
// vide ⇒ liste plate (aucun groupe), ce qui suffit ici — on n'y teste que la valeur choisie.
const tiersState: { data: PriorityTier[] | undefined; isError: boolean } = { data: [], isError: false };
const coachesState: { data: Coach[] | undefined; isError: boolean } = { data: [], isError: false };
// ALIGN-19 — liens équipe⇄coach (rôle) : sert à savoir si un coach n'est qu'adjoint.
const teamCoachesState: { data: { id: string; teamId: string; coachId: string; role: "MAIN" | "ASSISTANT" }[] | undefined; isError: boolean } = { data: [], isError: false };
// P4-271 — le réglage d'affichage A/B vient de la session (`me.club.weekendAlternates`).
// Chantier Membre (PR 2) : `role` piloté par cas (gestionnaire par défaut), `useCanManage` le suit.
// Lot 6 Restes, B2-2 : club et saison de travail pilotés par cas (« J'ai vérifié » est retenu par club, saison et ligue de référence).
const meState: { weekendAlternates: boolean; role: string; clubId: string; seasonId: string } = { weekendAlternates: true, role: "admin", clubId: "club-1", seasonId: "season-1" };
const meSeason = (id: string) => ({ id, name: id, startDate: "2026-09-01", endDate: "2027-06-30", isCurrent: true });

vi.mock("@/shared/session/queries", () => ({
  useMe: () => ({
    data: {
      role: meState.role,
      membershipStatus: "active",
      club: { id: meState.clubId, weekendAlternates: meState.weekendAlternates },
      seasons: [meSeason(meState.seasonId)],
      currentSeasonId: meState.seasonId,
    },
  }),
  useCanManage: () => "admin" === meState.role,
  useWorkingSeason: () => meSeason(meState.seasonId),
}));

// On pilote les hooks (miroir de la copie stockée), jamais le réseau. Le badge et
// l'alerte de cohérence viennent du SERVEUR : l'écran les affiche, on ne les recalcule pas ici.
vi.mock("./queries", () => ({
  useClubLeagueWindows: () => ({ ...windowsState, refetch: vi.fn() }),
  useLeagueWindows: () => ({ ...leagueWindowsState, refetch: vi.fn() }),
  useCreateClubLeagueWindow: () => ({ mutate: createWindow, isPending: false }),
  useUpdateClubLeagueWindow: () => ({ mutate: updateWindow, isPending: false }),
  useDeleteClubLeagueWindow: () => ({ mutate: deleteWindow, isPending: false }),
  // Bloc « Plages suggérées » : neutre ici (instance null → rien rendu). Testé
  // séparément dans LeagueSuggestions.test.tsx.
  useLeagueWindowSuggestions: () => ({ data: { instance: null, items: [] } }),
  useApplyLeagueWindowSuggestions: () => ({ mutate: vi.fn(), isPending: false }),
  // Section Club (P4-272 ③).
  useMatchConstraints: () => ({ ...rulesState, refetch: vi.fn() }),
  useMatchConstraintCoherence: () => ({ data: coherenceState.data }),
  useCreateMatchConstraint: () => ({ mutate: createRule, isPending: false }),
  useUpdateMatchConstraint: () => ({ mutate: updateRule, isPending: false }),
  useDeleteMatchConstraint: () => ({ mutate: deleteRule, isPending: false }),
  usePriorityTiers: () => ({ ...tiersState, refetch: vi.fn() }),
}));
vi.mock("@/shared/structure/coaches", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/coaches")>()),
  // Section Coachs (P4-272 ⑤) : entraîneurs pour le sélecteur d'indisponibilité.
  useCoaches: () => ({ ...coachesState, refetch: vi.fn() }),
  // ALIGN-19 : liens équipe⇄coach (rôle) pour repérer un coach uniquement adjoint.
  useTeamCoaches: () => ({ ...teamCoachesState, refetch: vi.fn() }),
}));
vi.mock("@/shared/structure/teams", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/teams")>()),
  // Section Équipes (P4-272 ④) : équipes + gymnases + paliers pour les sélecteurs d'interdiction.
  useTeams: () => ({ ...teamsState, refetch: vi.fn() }),
}));
vi.mock("@/shared/structure/venues", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/venues")>()),
  useVenues: () => ({ ...venuesState, refetch: vi.fn() }),
}));

const window = (over: Partial<ClubLeagueWindow> = {}): ClubLeagueWindow => ({
  id: "w1",
  version: 1,
  league: "AURA",
  category: "Seniors",
  level: "REGIONAL",
  gender: null,
  dayOfWeek: 6,
  kickoffMin: "14:00",
  kickoffMax: "16:00",
  badge: null,
  ...over,
});

function openLigue(): void {
  renderWithProviders(<ConstraintsPage />, { route: "/matchs/contraintes?section=ligue" });
}

const rule = (over: Partial<MatchConstraint> = {}): MatchConstraint => ({
  id: "r1",
  version: 1,
  scope: "CLUB",
  scopeTargetId: null,
  ruleType: "HARD",
  daysOfWeek: [6],
  kickoffMin: null,
  kickoffMax: "21:00",
  venueId: null,
  ...over,
});

function openClub(): void {
  renderWithProviders(<ConstraintsPage />, { route: "/matchs/contraintes?section=club" });
}

function openEquipes(): void {
  renderWithProviders(<ConstraintsPage />, { route: "/matchs/contraintes?section=equipes" });
}

function openCoachs(): void {
  renderWithProviders(<ConstraintsPage />, { route: "/matchs/contraintes?section=coachs" });
}

const coachOf = (id: string, firstName: string, lastName: string): Coach => ({ id, firstName, lastName, gender: "UNSPECIFIED", email: null, isEmployee: false, isActive: true, maxDaysOverride: null, isVehicled: false });

beforeEach(() => {
  createWindow.mockClear();
  updateWindow.mockClear();
  deleteWindow.mockClear();
  windowsState.data = [];
  windowsState.isError = false;
  leagueWindowsState.data = { league: "AURA", items: [], resolvedTeamWindows: {}, leagueFallback: null };
  leagueWindowsState.isError = false;
  createRule.mockClear();
  updateRule.mockClear();
  deleteRule.mockClear();
  rulesState.data = [];
  rulesState.isError = false;
  coherenceState.data = { byRule: [], byHabit: [] };
  meState.weekendAlternates = true;
  meState.clubId = "club-1";
  meState.seasonId = "season-1";
  useSeasonStore.setState({ selectedSeasonId: "season-1" });
  localStorage.clear();
  teamsState.data = [];
  teamsState.isError = false;
  venuesState.data = [];
  venuesState.isError = false;
  coachesState.data = [];
  coachesState.isError = false;
  teamCoachesState.data = [];
  teamCoachesState.isError = false;
});

describe("ConstraintsPage — section Ligue (P4-272 ①)", () => {
  it("affiche le bandeau « aucune règle fédérale » quand la copie est vide", () => {
    windowsState.data = [];
    openLigue();
    expect(screen.getByText(/Aucune fenêtre ligue — le placement n'applique plus de règle fédérale\./)).toBeInTheDocument();
  });

  it("affiche le badge « modifié »/« ajouté » calculé par le serveur (jamais redérivé)", () => {
    windowsState.data = [window({ id: "w1", category: "Seniors", badge: "modified" }), window({ id: "w2", category: "Poussins", badge: "added" })];
    openLigue();
    expect(screen.getByText("Modifié")).toBeInTheDocument();
    expect(screen.getByText("Ajouté")).toBeInTheDocument();
  });

  it("ajoute une fenêtre via l'API (genre « Tous » → null)", async () => {
    const user = userEvent.setup();
    windowsState.data = [];
    openLigue();

    // La ligne d'ajout (bordée en pointillés) porte le bouton « Ajouter ».
    const addRow = screen.getByRole("button", { name: "Ajouter" }).closest("div") as HTMLElement;
    fireEvent.change(within(addRow).getByLabelText("Catégorie"), { target: { value: "U13" } });
    await user.selectOptions(within(addRow).getByLabelText("Niveau"), "DEPARTEMENTAL");
    await user.selectOptions(within(addRow).getByLabelText("Jour"), "7");
    fireEvent.change(within(addRow).getByLabelText("De"), { target: { value: "10:00" } });
    fireEvent.change(within(addRow).getByLabelText("À"), { target: { value: "11:30" } });

    await user.click(screen.getByRole("button", { name: "Ajouter" }));

    expect(createWindow).toHaveBeenCalledWith(
      { category: "U13", level: "DEPARTEMENTAL", gender: null, dayOfWeek: 7, kickoffMin: "10:00", kickoffMax: "11:30" },
      expect.anything(),
    );
  });

  it("enregistre une correction de fenêtre via l'API (PUT id + input) après avoir déplié la ligne", async () => {
    const user = userEvent.setup();
    windowsState.data = [window({ id: "w1", kickoffMax: "16:00" })];
    openLigue();

    // Au repos, la ligne est compacte (résumé + ✎) — on la déplie.
    await user.click(screen.getByRole("button", { name: /^Modifier la fenêtre/ }));
    // Le bouton reste inerte tant que rien n'a changé.
    expect(screen.getByRole("button", { name: "Enregistrer" })).toBeDisabled();
    // La ligne d'édition rend AVANT la ligne d'ajout → le premier champ « À » est le sien.
    fireEvent.change(screen.getAllByLabelText("À")[0], { target: { value: "17:30" } });
    expect(screen.getByRole("button", { name: "Enregistrer" })).toBeEnabled();
    await user.click(screen.getByRole("button", { name: "Enregistrer" }));

    expect(updateWindow).toHaveBeenCalledWith(
      {
        id: "w1",
        input: { category: "Seniors", level: "REGIONAL", gender: null, dayOfWeek: 6, kickoffMin: "14:00", kickoffMax: "17:30" },
      },
      expect.anything(),
    );
  });

  // Lot 7 PR 5 — le repli de ligue est dit : le bandeau suit `leagueFallback` servi par le
  // serveur (jamais redérivé), nomme la ligue de référence servie, et se tait au catalogue.
  it("affiche le bandeau de repli de ligue quand le serveur sert leagueFallback, et seulement alors", () => {
    windowsState.data = [window()];
    leagueWindowsState.data = {
      league: "AURA",
      items: [],
      resolvedTeamWindows: {},
      leagueFallback: { clubLeague: "BOFC", referenceLeagueLabel: "Ligue de référence servie" },
    };
    const { unmount } = renderWithProviders(<ConstraintsPage />, { route: "/matchs/contraintes?section=ligue" });
    expect(screen.getByText(MATCHES_TEXTS.leagueFallbackNotice("Ligue de référence servie"))).toBeInTheDocument();
    unmount();

    leagueWindowsState.data = { league: "AURA", items: [], resolvedTeamWindows: {}, leagueFallback: null };
    openLigue();
    expect(screen.queryByText(MATCHES_TEXTS.leagueFallbackNotice("Ligue de référence servie"))).not.toBeInTheDocument();
  });

  /**
   * Lot 6 Restes, B2-2 : « J'ai vérifié » retire le bandeau de repli de ligue, qui ne revient pas au rechargement
   * pour le même club, la même saison et la même ligue de référence (clé du navigateur), et revient pour une autre saison.
   */
  it("« J'ai vérifié » retire le bandeau de repli, qui ne revient qu'à une autre saison", async () => {
    const user = userEvent.setup();
    const notice = MATCHES_TEXTS.leagueFallbackNotice("Ligue de référence servie");
    windowsState.data = [window()];
    leagueWindowsState.data = {
      league: "AURA",
      items: [],
      resolvedTeamWindows: {},
      leagueFallback: { clubLeague: "BOFC", referenceLeagueLabel: "Ligue de référence servie" },
    };

    const first = renderWithProviders(<ConstraintsPage />, { route: "/matchs/contraintes?section=ligue" });
    const banner = screen.getByText(notice).closest("[role=status]") as HTMLElement;
    await user.click(within(banner).getByRole("button", { name: MATCHES_TEXTS.leagueFallbackChecked }));
    expect(screen.queryByText(notice)).not.toBeInTheDocument();
    first.unmount();

    // Rechargement : même club, même saison, même ligue de référence → le bandeau ne revient pas.
    const reloaded = renderWithProviders(<ConstraintsPage />, { route: "/matchs/contraintes?section=ligue" });
    expect(screen.queryByText(notice)).not.toBeInTheDocument();
    reloaded.unmount();

    // Une autre saison : le bandeau revient.
    meState.seasonId = "season-2";
    useSeasonStore.setState({ selectedSeasonId: "season-2" });
    openLigue();
    expect(screen.getByText(notice)).toBeInTheDocument();
  });
});

describe("ConstraintsPage — section Club (P4-272 ③)", () => {
  it("indique l'absence de règle quand la liste est vide", () => {
    rulesState.data = [];
    openClub();
    expect(screen.getByText(/Aucune règle de club/)).toBeInTheDocument();
  });

  it("ajoute une règle « pas après 21:00 » le samedi via l'API (bornes nullables)", async () => {
    const user = userEvent.setup();
    rulesState.data = [];
    openClub();

    // La ligne d'ajout par défaut a samedi déjà coché ; on renseigne « Pas après ».
    fireEvent.change(screen.getByLabelText("Pas après (heure de fin)"), { target: { value: "21:00" } });
    await user.click(screen.getByRole("button", { name: "Ajouter" }));

    expect(createRule).toHaveBeenCalledWith(
      { ruleType: "HARD", daysOfWeek: [6], kickoffMin: null, kickoffMax: "21:00" },
      expect.anything(),
    );
  });

  it("affiche l'alerte de cohérence (calculée serveur) sous la règle qui heurte un créneau idéal", () => {
    rulesState.data = [rule({ id: "r1", kickoffMax: "21:00" })];
    coherenceState.data = {
      byRule: [{ ruleId: "r1", habits: [{ teamId: "t1", teamName: "U13M", week: "A", dayOfWeek: 6, kickoff: "21:30" }] }],
      byHabit: [],
    };
    openClub();

    expect(screen.getByText("Cette règle heurte le créneau idéal des U13M (semaine A) : samedi 21:30.")).toBeInTheDocument();
  });

  it("omet « (semaine …) » quand le club n'alterne pas (weekendAlternates faux)", () => {
    meState.weekendAlternates = false;
    rulesState.data = [rule({ id: "r1", kickoffMax: "21:00" })];
    coherenceState.data = {
      byRule: [{ ruleId: "r1", habits: [{ teamId: "t2", teamName: "SM1", week: "A", dayOfWeek: 7, kickoff: "21:45" }] }],
      byHabit: [],
    };
    openClub();

    expect(screen.getByText("Cette règle heurte le créneau idéal des SM1 : dimanche 21:45.")).toBeInTheDocument();
  });

  it("ne montre PAS les interdictions de gymnase (scope TEAM) dans la section Club", () => {
    // Une interdiction TEAM et une règle CLUB partagent la même collection ; la section
    // Club ne rend QUE la règle CLUB (l'interdiction vit dans « Équipes »).
    rulesState.data = [rule({ id: "r1", scope: "CLUB", kickoffMax: "21:00" }), rule({ id: "b1", scope: "TEAM", scopeTargetId: "t1", venueId: "v1", daysOfWeek: [], kickoffMax: null })];
    openClub();
    // Au repos, chaque règle CLUB porte un ✎ « Modifier » ; l'interdiction TEAM n'ajoute
    // pas de seconde ligne (une seule règle CLUB → un seul « Modifier »).
    expect(screen.getAllByRole("button", { name: /^Modifier la règle de club/ })).toHaveLength(1);
    expect(screen.queryByText(/Aucune règle de club/)).not.toBeInTheDocument();
  });
});

const teamOf = (id: string, name: string): Team => ({ id, name }) as Team;
const venueOf = (id: string, name: string): Venue => ({ id, name, color: null, externalLabels: [], canSplit: false }) as Venue;

describe("ConstraintsPage — section Équipes (P4-272 ④)", () => {
  it("indique l'absence d'interdiction quand la liste est vide", () => {
    rulesState.data = [];
    teamsState.data = [teamOf("t1", "SM1")];
    venuesState.data = [venueOf("v1", "Gymnase A")];
    openEquipes();
    expect(screen.getByText(/Aucune interdiction/)).toBeInTheDocument();
  });

  it("crée une interdiction de gymnase via l'API (scope TEAM, HARD, sans jour ni horaire)", async () => {
    const user = userEvent.setup();
    rulesState.data = [];
    teamsState.data = [teamOf("t1", "SM1")];
    venuesState.data = [venueOf("v1", "Gymnase A")];
    openEquipes();

    // Équipe et gymnase passent par TeamSelect/VenueSelect (Listbox) : on ouvre le trigger de la
    // ligne d'ajout puis on clique l'option (le panneau est porté sur `document.body`).
    const addRow = screen.getByRole("button", { name: "Interdire" }).closest("div") as HTMLElement;
    await user.click(within(addRow).getByRole("button", { name: /Équipe/ }));
    await user.click(within(screen.getByRole("listbox")).getByRole("option", { name: "SM1" }));
    await user.click(within(addRow).getByRole("button", { name: /Gymnase interdit/ }));
    await user.click(within(screen.getByRole("listbox")).getByRole("option", { name: "Gymnase A" }));
    await user.click(screen.getByRole("button", { name: "Interdire" }));

    expect(createRule).toHaveBeenCalledWith(
      { scope: "TEAM", scopeTargetId: "t1", venueId: "v1", ruleType: "HARD", daysOfWeek: [], kickoffMin: null, kickoffMax: null },
      expect.anything(),
    );
  });

  it("affiche une interdiction existante (équipe → gymnase) et la lève via l'API", async () => {
    const user = userEvent.setup();
    rulesState.data = [rule({ id: "b1", scope: "TEAM", scopeTargetId: "t1", venueId: "v1", daysOfWeek: [], kickoffMax: null })];
    teamsState.data = [teamOf("t1", "SM1")];
    venuesState.data = [venueOf("v1", "Gymnase A")];
    openEquipes();

    // « SM1 »/« Gymnase A » figurent AUSSI dans les <option> des sélecteurs d'ajout, et
    // « ne joue jamais à » dans le libellé de la ligne d'ajout : on cible la LIGNE
    // d'interdiction par son texte COMPLET (unique) et on vérifie son contenu.
    const banRow = screen.getByText((_, el) => "SPAN" === el?.tagName && "SM1 ne joue jamais à Gymnase A" === el.textContent);
    expect(banRow).toHaveTextContent("SM1");
    expect(banRow).toHaveTextContent("Gymnase A");

    await user.click(screen.getByRole("button", { name: /^Supprimer la règle/ }));
    await user.click(screen.getByRole("button", { name: "Lever l'interdiction" }));

    expect(deleteRule).toHaveBeenCalledWith("b1");
  });
});

/**
 * Chantier Membre (PR 2) : Matchs › Contraintes se LIT par un Membre, sous la bannière de
 * consultation — fenêtres ligue et interdictions visibles, aucun ajout, aucune levée.
 * Témoins gestionnaire : « ajoute une fenêtre via l'API » et « …la lève via l'API » ci-dessus.
 */
describe("ConstraintsPage — Membre (consultation)", () => {
  it("lit les fenêtres ligue sous la bannière, sans « Ajouter »", () => {
    meState.role = "member";
    try {
      windowsState.data = [window({ id: "w1", category: "Seniors" })];
      openLigue();
      expect(screen.getByText(SESSION_TEXTS.readOnlyNotice)).toBeInTheDocument();
      expect(screen.getAllByText(/Seniors/).length).toBeGreaterThan(0);
      expect(screen.queryByRole("button", { name: "Ajouter" })).not.toBeInTheDocument();
    } finally {
      meState.role = "admin";
    }
  });

  it("lit une interdiction de gymnase sans pouvoir la lever", () => {
    meState.role = "member";
    try {
      rulesState.data = [rule({ id: "b1", scope: "TEAM", scopeTargetId: "t1", venueId: "v1", daysOfWeek: [], kickoffMax: null })];
      teamsState.data = [teamOf("t1", "SM1")];
      venuesState.data = [venueOf("v1", "Gymnase A")];
      openEquipes();
      expect(screen.getByText((_, el) => "SPAN" === el?.tagName && "SM1 ne joue jamais à Gymnase A" === el.textContent)).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: /^Supprimer la règle/ })).not.toBeInTheDocument();
      expect(screen.queryByRole("button", { name: "Interdire" })).not.toBeInTheDocument();
    } finally {
      meState.role = "admin";
    }
  });
});

describe("ConstraintsPage — section Coachs (P4-272 ⑤)", () => {
  it("indique l'absence d'indisponibilité quand la liste est vide", () => {
    rulesState.data = [];
    coachesState.data = [coachOf("c1", "Anna", "Martin")];
    openCoachs();
    expect(screen.getByText(/Aucune indisponibilité/)).toBeInTheDocument();
  });

  it("crée une indisponibilité via l'API (scope COACH, toujours PREFERRED, bornes nullables)", async () => {
    const user = userEvent.setup();
    rulesState.data = [];
    coachesState.data = [coachOf("c1", "Anna", "Martin")];
    openCoachs();

    // La ligne d'ajout par défaut a samedi coché ; on choisit l'entraîneur et « Indisponible de ».
    // Disposition en DEUX rangées (uniformité PR 7/7) : l'entraîneur est en rangée 1 et « Indisponible de »
    // en rangée 2 — on scope au bloc d'ajout ENTIER (bordure pointillée), pas au seul parent du bouton.
    const addRow = screen.getByRole("button", { name: "Ajouter" }).closest(".border-dashed") as HTMLElement;
    await user.selectOptions(within(addRow).getByLabelText("Coach"), "c1");
    fireEvent.change(within(addRow).getByLabelText("Indisponible de (début de la plage)"), { target: { value: "14:00" } });
    await user.click(screen.getByRole("button", { name: "Ajouter" }));

    expect(createRule).toHaveBeenCalledWith(
      { scope: "COACH", scopeTargetId: "c1", ruleType: "PREFERRED", daysOfWeek: [6], kickoffMin: "14:00", kickoffMax: null },
      expect.anything(),
    );
  });

  it("chantier H — une indisponibilité d'un coach UNIQUEMENT adjoint affiche la phrase « ne bloque jamais un match »", () => {
    // Écran MATCHS : le mot juste est « match », pas « séance » ; et on dit que ça pèse PEU au
    // placement (l'adjoint n'est qu'un appoint), jamais un blocage.
    rulesState.data = [rule({ id: "u1", scope: "COACH", scopeTargetId: "c1", daysOfWeek: [6], kickoffMin: "14:00", kickoffMax: null })];
    coachesState.data = [coachOf("c1", "Anna", "Martin")];
    // c1 est ADJOINT sur son unique équipe (jamais principal).
    teamCoachesState.data = [{ id: "tc1", teamId: "t1", coachId: "c1", role: "ASSISTANT" }];
    openCoachs();
    expect(screen.getByText("l'indisponibilité d'un adjoint ne bloque jamais un match — elle pèse peu au placement")).toBeInTheDocument();
  });

  it("chantier H — un coach PRINCIPAL ne déclenche pas la phrase (son indisponibilité, elle, ferme)", () => {
    rulesState.data = [rule({ id: "u1", scope: "COACH", scopeTargetId: "c1", daysOfWeek: [6], kickoffMin: "14:00", kickoffMax: null })];
    coachesState.data = [coachOf("c1", "Anna", "Martin")];
    teamCoachesState.data = [{ id: "tc1", teamId: "t1", coachId: "c1", role: "MAIN" }];
    openCoachs();
    expect(screen.queryByText("l'indisponibilité d'un adjoint ne bloque jamais un match — elle pèse peu au placement")).not.toBeInTheDocument();
  });

  it("ne montre PAS les règles CLUB ni les interdictions TEAM dans la section Coachs", () => {
    // Les trois scopes partagent la même collection ; la section Coachs ne rend QUE le scope COACH.
    rulesState.data = [
      rule({ id: "r1", scope: "CLUB", kickoffMax: "21:00" }),
      rule({ id: "b1", scope: "TEAM", scopeTargetId: "t1", venueId: "v1", daysOfWeek: [], kickoffMax: null }),
      rule({ id: "u1", scope: "COACH", scopeTargetId: "c1", daysOfWeek: [6], kickoffMin: "14:00", kickoffMax: null }),
    ];
    coachesState.data = [coachOf("c1", "Anna", "Martin")];
    openCoachs();
    // Une seule indisponibilité (scope COACH) au repos → un seul « Modifier » (ni la règle CLUB ni l'interdiction TEAM).
    expect(screen.getAllByRole("button", { name: /^Modifier l'indisponibilité/ })).toHaveLength(1);
    expect(screen.queryByText(/Aucune indisponibilité/)).not.toBeInTheDocument();
  });

  it("résume une indisponibilité dans le bon sens (ALIGN-17) : « à partir de » et « jusqu'à »", () => {
    // kickoffMin seul = indisponible À PARTIR DE ; kickoffMax seul = indisponible JUSQU'À.
    // Le résumé NOMME la plage dans le sens de la disponibilité du coach (plus de « pas avant »).
    rulesState.data = [
      rule({ id: "u1", scope: "COACH", scopeTargetId: "c1", daysOfWeek: [6], kickoffMin: "14:00", kickoffMax: null }),
      rule({ id: "u2", scope: "COACH", scopeTargetId: "c1", daysOfWeek: [6], kickoffMin: null, kickoffMax: "14:00" }),
    ];
    coachesState.data = [coachOf("c1", "Anna", "Martin")];
    openCoachs();
    // Résumés EXACTS (préfixe coach + jour) — l'intro contient aussi « indisponible jusqu'à 14:00 ».
    expect(screen.getByText("Anna Martin · Sam · indisponible à partir de 14:00")).toBeInTheDocument();
    expect(screen.getByText("Anna Martin · Sam · indisponible jusqu'à 14:00")).toBeInTheDocument();
  });

  it("supprime une indisponibilité existante via l'API", async () => {
    const user = userEvent.setup();
    rulesState.data = [rule({ id: "u1", scope: "COACH", scopeTargetId: "c1", daysOfWeek: [6], kickoffMin: "14:00", kickoffMax: null })];
    coachesState.data = [coachOf("c1", "Anna", "Martin")];
    openCoachs();

    await user.click(screen.getByRole("button", { name: /^Supprimer l'indisponibilité/ }));
    // Le bouton de ligne porte désormais un nom contextualisé (A11Y-28) ; la confirmation
    // de la modale reste le « Supprimer » nu, désormais unique à l'écran.
    await user.click(screen.getByRole("button", { name: "Supprimer" }));

    expect(deleteRule).toHaveBeenCalledWith("u1");
  });
});
