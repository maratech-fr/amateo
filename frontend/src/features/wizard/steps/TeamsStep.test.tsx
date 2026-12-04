import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { type ReactNode, useState } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { renderWithProviders } from "@/test/utils";
import { WizardFooterContext } from "../lib/footerSlot";

import type { TeamLink } from "@/features/matches/api";
import { MATCHES_TEAM_LINKS_TEXTS } from "@/features/matches/texts/teamLinks";
import { TeamsEditor } from "@/features/structure/TeamsEditor";

import type { SharedTrainingBlock } from "../api";
import type { Team } from "@/shared/structure/teams";
// D4 — TeamsStep est MIGRÉ : les assertions de texte visent les CLÉS centralisées, jamais une
// phrase recopiée (charte § Sélecteurs front). Module créé par NEO (option A : ROUGE tant qu'absent).
import { TEAMS_TEXTS } from "../texts/teams";

const baseTeam: Team = {
  id: "t1", name: "SM3", sportCategoryId: "cat1", priorityTierId: 5, tierOrder: 0,
  gender: "M", level: "DEPARTEMENTAL", sessionsPerWeek: 1, maxSessionsPerDay: 1,
};
// Mutable : « engagée » vient du serveur, donc les tests le font varier comme lui.
let team: Team = baseTeam;
// P4-36 : le tri et les flèches demandent PLUSIEURS équipes, dans plusieurs rangs et
// plusieurs catégories. `teamsState` remplace la liste quand un cas en a besoin.
const teamsState: { data: Team[] | null } = { data: null };
const CATEGORIES = [
  { id: "catVet", name: "Vétéran", sortOrder: 0 },
  { id: "cat1", name: "Senior", sortOrder: 1 },
  { id: "catU11", name: "U11", sortOrder: 6 },
];
// ⚠ Référence STABLE, comme le fait react-query en prod (le `data` d'une requête ne change
// d'identité que sur refetch). Un tableau littéral recréé à CHAQUE rendu du mock ferait churner
// `tiers` → `toggleSort` (deps) → l'effet qui pousse « Trier » dans le pied → une boucle de rendu
// infinie DÈS que le pied est un vrai setter (harnais `StructureEditorWithFooter`). C'était la cause du
// hang de #7. Hors harnais le pied est un no-op (contexte par défaut), la boucle ne se voit pas.
const PRIORITY_TIERS = [
  { id: 1, label: "S", name: "Elite", color: null },
  { id: 5, label: "D", name: "Bonus", color: null },
];

// P2-51 — les blocs de mutualisation (repère « Mutualisée avec … » par ligne).
const sharedBlocksState: { data: SharedTrainingBlock[] } = { data: [] };
// P2-45 — les passerelles (repère « Passerelle avec … » + la modale Liens ouverte par ligne).
const teamLinksState: { data: TeamLink[] } = { data: [] };
// P2-51 / D13 — la section « Mutualisation » de la modale est SharedTrainingBlockPanel : créer y
// appelle `useCreateSharedTrainingBlock`.
const stbCreate = vi.fn();
const createMut = vi.fn();
const updateMut = vi.fn();
const reorderMut = vi.fn();
const reorderPending = { value: false };
const deleteMut = vi.fn();
// P3-16 — l'impact d'une suppression vient du SERVEUR : le mock le rend tel quel, l'écran
// ne dérive plus aucun compte de son cache.
const DEFAULT_DELETION_IMPACT = {
  blocked: false,
  reason: null as string | null,
  lines: [{ key: "team_reservation", count: 1, one: "créneau réservé", many: "créneaux réservés" }],
  plans: [],
  placedFixtures: 0,
  declaredFixtures: 0,
  playedFixtures: 0,
  strong: false,
  confirmToken: "",
};
const deletionImpact = { value: DEFAULT_DELETION_IMPACT };

// Lot 6, PR 8a — les lignes du plan ouvert (case « participe », séances, plafond), lues par plan (`/api/plan_teams`).
// `data: null` = une ligne cochée par équipe affichée ; `failed` = la lecture a échoué sans rien en cache.
interface PlanTeamLine { id: string; schedulePlanId: string; teamId: string; participates: boolean; sessionsPerWeek: number; maxSessionsPerDay: number; source: string | null }
const planTeamsState: { data: PlanTeamLine[] | null; failed: boolean; anchor: string | null } = { data: null, failed: false, anchor: null };
const retryPlanTeams = vi.fn();
const updatePlanTeam = vi.fn(() => Promise.resolve({}));
// La session : `seasonPlan.hasFinishedVersion` dit si le club a déjà généré (fin du parcours guidé).
const meState: { value: unknown } = { value: undefined };
const seasonMe = (hasFinishedVersion: boolean) => ({
  club: { id: "club-1" },
  seasonPlan: { id: "plan-saison", name: "Saison", chosenScheduleId: hasFinishedVersion ? "v1" : null, hasFinishedVersion },
});

vi.mock("../queries", () => ({
  useSportCategories: () => ({ data: CATEGORIES }),
  usePriorityTiers: () => ({ data: PRIORITY_TIERS }),
  // P4-44 — le récap peut retirer une réservation orpheline (seul écran capable de la montrer).
  useDeleteReservation: () => ({ mutate: vi.fn(), isPending: false }),
  useReservations: () => ({ data: [{ id: "r1", teamId: "t1", venueId: "v1", dayOfWeek: 2, startTime: "20:30", durationMinutes: 90, calendarEntryId: null }] }),
  // P2-51 / D13 — la modale Liens rend la section « Mutualisation » via SharedTrainingBlockPanel ;
  // la sous-ligne « Mutualisée avec … » lit ces blocs.
  useSharedTrainingBlocks: () => ({ data: sharedBlocksState.data }),
  useCreateSharedTrainingBlock: () => ({ mutateAsync: stbCreate, isPending: false }),
  useUpdateSharedTrainingBlock: () => ({ mutateAsync: vi.fn(() => Promise.resolve({})), isPending: false }),
  useDeleteSharedTrainingBlock: () => ({ mutate: vi.fn() }),
  useTeamPeriodOverrides: () => ({ data: [] }),
  // P3-16 — l'impact d'une suppression est calculé par le SERVEUR : le mock rend une
  // réponse résolue et vide, l'écran n'en dérive plus aucun compte.
  useDeletionImpact: () => ({ data: deletionImpact.value, isPending: false, isError: false }),
  // Lot 6, PR 8a — contrat `usePlanTeams(planId)` / `useUpdatePlanTeam(planId)` (plan, §5).
  usePlanTeams: (planId: string) => {
    planTeamsState.anchor = planId;
    if (planTeamsState.failed) {
      return { data: undefined, isError: true, isLoading: false, isPending: false, refetch: retryPlanTeams };
    }
    const data = planTeamsState.data ?? (teamsState.data ?? [team]).map((t) => ({ id: `pt-${t.id}`, schedulePlanId: planId, teamId: t.id, participates: true, sessionsPerWeek: t.sessionsPerWeek, maxSessionsPerDay: t.maxSessionsPerDay ?? 1, source: null }));
    return { data, isError: false, isLoading: false, isPending: false, refetch: retryPlanTeams };
  },
  useUpdatePlanTeam: () => ({ mutate: updatePlanTeam, mutateAsync: updatePlanTeam, isPending: false }),
  // Lot 6, PR 8d : l'annonce « décocher » (rien ne concerne l'équipe ; la fenêtre : `TeamsStep.plan.test.tsx`).
  usePlanTeamUncheckImpact: (planTeamId: string | null) =>
    null === planTeamId ? { data: undefined, isError: false, isLoading: false } : { data: { lines: [] }, isError: false, isLoading: false },
  useFetchPlanTeamUncheckImpact: () => () => Promise.resolve({ lines: [] }),
  // Une période lit aussi ses règles datées (« garder ses créneaux de saison ») : aucune ici.
  useEntryConstraints: () => ({ data: [] }),
  useDeleteConstraint: () => ({ mutate: vi.fn() }),
}));
vi.mock("@/shared/structure/coaches", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/coaches")>()),
  useCoaches: () => ({ data: [] }),
  useTeamCoaches: () => ({ data: [] }),
  useCoachPlayers: () => ({ data: [] }),
}));
vi.mock("@/shared/structure/teams", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/teams")>()),
  useTeams: () => ({ data: teamsState.data ?? [team] }),
  useCreateTeam: () => ({ mutate: createMut, isPending: false }),
  useUpdateTeam: () => ({ mutate: updateMut }),
  useDeleteTeam: () => ({ mutate: deleteMut }),
  useReorderTeams: () => ({ mutate: reorderMut, isPending: reorderPending.value }),
}));
vi.mock("@/shared/structure/venues", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/structure/venues")>()),
  // NEO a câblé l'import du parc par IA dans TeamsStep (prompt pré-rempli du périmètre) : cette
  // lecture et celle des coachs doivent exister dans le mock, sinon TeamsStep plante au rendu (hooks undefined).
  useVenues: () => ({ data: [] }),
}));

// P2-45 — les passerelles sont SERVIES par le module matchs. La modale Liens rend la section
// passerelles (matchs) : on pilote ses hooks, jamais le réseau.
const createLinkMut = vi.fn();
const updateLinkMut = vi.fn();
const deleteLinkMut = vi.fn();
// Lot 11, PR 2 — les cases du planning ouvert ; le double note le planning demandé.
const planLinksState: { data: unknown[]; reads: unknown[][] } = { data: [], reads: [] };
vi.mock("@/features/matches/queries", () => ({
  useTeamLinks: () => ({ data: teamLinksState.data, isError: false }),
  useCreateTeamLink: () => ({ mutate: createLinkMut, isPending: false }),
  useUpdateTeamLink: () => ({ mutate: updateLinkMut, isPending: false }),
  useDeleteTeamLink: () => ({ mutate: deleteLinkMut, isPending: false }),
  usePlanTeamLinks: (...args: unknown[]) => {
    planLinksState.reads.push(args);
    return { data: planLinksState.data, isError: false, isPending: false };
  },
  useUpdatePlanTeamLink: () => ({ mutate: vi.fn(), isPending: false }),
}));
// Décision fondateur 2026-09-28 — « Modifier les données du club » : socle validé ⇒ le nombre de
// séances d'une équipe EXISTANTE est verrouillé. Le prédicat est SERVI (chosenScheduleId du socle) ;
// on le pilote ici comme un état mutable, jamais un vrai fetch.
const socleState = { validated: false };
vi.mock("@/shared/lib/socle", () => ({
  useSocleValidated: () => socleState.validated,
}));
// La modale d'import du parc n'est pas rendue ici (parcOpen reste faux) ; on la neutralise pour
// isoler TeamsStep de tout le graphe de modules de parcImport.
vi.mock("../parcImport/ParcImportModal", () => ({ ParcImportModal: () => null }));
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useCanManage: () => true,
  useMe: () => ({ data: meState.value }),
}));

import { TeamsStep } from "./TeamsStep";
import { useWizardStore } from "../store";

/**
 * Ouvre le Wizard sur un planning (contrat PR 8a : `planId` dans le store, null = le planning de saison). Une période
 * garde aussi son entrée de calendrier tant que le store la porte ; le `as never` tient le temps que le type gagne
 * `planId`.
 */
function openPlanInStore(planId: string | null, calendarEntryId: string | null = null): void {
  useWizardStore.setState({ planId, mode: null === planId ? "season" : "period", calendarEntryId } as never);
}

/** Le lien qui mène à « Structure du club » (route `/structure`), s'il est rendu. */
function structureLink(): HTMLElement | undefined {
  return screen.queryAllByRole("link").find((link) => "/structure" === link.getAttribute("href"));
}

/**
 * Lot 11, T16 — créer, renommer, importer, supprimer et ranger une équipe ne se fait plus que dans « Structure du
 * club » (`TeamsEditor structure="edit"`) ; ces promesses se prouvent donc sur l'éditeur tel que l'ouvre la structure.
 */
const renderStructureEditor = () => renderWithProviders(<TeamsEditor structure="edit" canDelete />);

/**
 * Le bouton « Trier » vit dans le PIED du wizard (`setFooterExtra`, slot `WizardFooterContext`), rendu par
 * `WizardLayout` — absent d'un rendu nu de l'éditeur. Ce harnais capture ce que l'éditeur injecte dans le pied et le
 * rend, pour qu'un test puisse entrer en mode « Trier » (puis en sortir) sans monter tout le wizard.
 */
function StructureEditorWithFooter() {
  const [extra, setExtra] = useState<ReactNode>(null);
  return (
    <WizardFooterContext.Provider value={{ setFooterExtra: setExtra, setSuppressScrollJump: () => {} }}>
      <TeamsEditor structure="edit" canDelete />
      <div>{extra}</div>
    </WizardFooterContext.Provider>
  );
}

describe("TeamsStep", () => {
  beforeEach(() => {
    // Le store est réel (zustand persist) : on le remet en mode saison entre les cas,
    // sinon un test « mode période » contaminerait les suivants.
    openPlanInStore(null);
    team = baseTeam;
    planTeamsState.data = null;
    planTeamsState.failed = false;
    planTeamsState.anchor = null;
    retryPlanTeams.mockClear();
    updatePlanTeam.mockClear();
    meState.value = seasonMe(false);
    deletionImpact.value = DEFAULT_DELETION_IMPACT;
    teamsState.data = null;
    socleState.validated = false;
    sharedBlocksState.data = [];
    teamLinksState.data = [];
    planLinksState.data = [];
    planLinksState.reads = [];
    stbCreate.mockClear();
    reorderMut.mockClear();
    reorderPending.value = false;
    createMut.mockClear();
    updateMut.mockClear();
    deleteMut.mockClear();
  });

  // ── P3-7 : l'affordance d'import FBI, SAISON SEULE ──

  it("offre « Importer depuis FBI » sur l'étape saison, liste pleine", () => {
    renderStructureEditor();
    expect(screen.getByRole("button", { name: "Importer depuis FBI" })).toBeInTheDocument();
  });

  it("offre « Importer depuis FBI » même quand aucune équipe n'existe encore", () => {
    teamsState.data = [];
    renderStructureEditor();
    expect(screen.getByRole("button", { name: "Importer depuis FBI" })).toBeInTheDocument();
  });

  it("deleting a team confirms the impact first, then deletes on confirm", async () => {
    const user = userEvent.setup();
    renderStructureEditor();

    // The row's Trash button (aria-label "Supprimer") opens the confirmation.
    await user.click(screen.getByRole("button", { name: "Supprimer l'équipe SM3" }));
    const dialog = screen.getByRole("dialog");
    // P3-16 — la ligne d'impact vient du SERVEUR (libellé compris), plus du cache de l'écran.
    expect(within(dialog).getByText("1 créneau réservé")).toBeInTheDocument();
    expect(deleteMut).not.toHaveBeenCalled();

    await user.click(within(dialog).getByRole("button", { name: "Supprimer" }));
    expect(deleteMut).toHaveBeenCalledWith(expect.objectContaining({ id: "t1" }));
  });

  /** La ligne de l'équipe — le formulaire d'ajout porte les mêmes libellés. */
  const teamRow = (): HTMLElement => screen.getByRole("button", { name: "Supprimer l'équipe SM3" }).closest("div") as HTMLElement;

  /**
   * CE TEST A CHANGÉ DE SENS (lot 6, PR 2, ligne 9 du plan ; ADR-0008, décision 4) : une équipe engagée se supprime, en
   * confirmant. Sa corbeille est active ; son niveau, lui, reste grisé (le serveur le refuse toujours). La suppression,
   * forte, demande d'écrire « supprimer » et part avec le jeton de l'annonce (jumeau serveur :
   * `backend/tests/Security/EngagedTeamGuardTest.php`, `testAnEngagedTeamIsDeletedOnlyByConfirmingWhatGoesWithIt`).
   */
  it("une équipe engagée se supprime en confirmant ; son niveau reste grisé", async () => {
    const user = userEvent.setup();
    team = { ...baseTeam, isEngaged: true };
    deletionImpact.value = {
      ...deletionImpact.value,
      lines: [{ key: "team_fixture", count: 3, one: "match", many: "matchs" }],
      strong: true,
      confirmToken: "jeton-sm3",
    };
    renderStructureEditor();
    const row = teamRow();

    expect(within(row).getByRole("combobox", { name: "Niveau de jeu" })).toBeDisabled();
    // Ce qui reste libre le reste : le nom et les créneaux ne dépendent pas de la fédé.
    expect(within(row).getByRole("textbox", { name: "Nom" })).toBeEnabled();
    // Le cadenas sur LA ligne (P4-375) dit le niveau verrouillé : la raison est son nom accessible.
    expect(within(row.parentElement as HTMLElement).getByRole("img", { name: TEAMS_TEXTS.engagedRowMarker })).toBeInTheDocument();

    const trash = within(row).getByRole("button", { name: "Supprimer l'équipe SM3" });
    expect(trash).toBeEnabled();
    await user.click(trash);
    const dialog = screen.getByRole("dialog");
    const confirm = within(dialog).getByRole("button", { name: "Supprimer" });
    expect(confirm).toBeDisabled();
    await user.type(within(dialog).getByRole("textbox"), "supprimer");
    await user.click(confirm);
    expect(deleteMut).toHaveBeenCalledWith(expect.objectContaining({ id: "t1", confirm: "jeton-sm3" }));
  });

  it("no lock on a team that is not engaged (P4-375)", () => {
    renderStructureEditor();

    expect(within(teamRow().parentElement as HTMLElement).queryByRole("img", { name: TEAMS_TEXTS.engagedRowMarker })).not.toBeInTheDocument();
  });

  it("leaves both open on a team that does not play yet", () => {
    renderStructureEditor();
    const row = teamRow();

    expect(within(row).getByRole("button", { name: "Supprimer l'équipe SM3" })).toBeEnabled();
    expect(within(row).getByRole("combobox", { name: "Niveau de jeu" })).toBeEnabled();
    expect(screen.queryByText(/joue en compétition/)).not.toBeInTheDocument();
    expect(screen.queryByText(/Engagée en compétition/)).not.toBeInTheDocument();
  });

  // ── Lot 5, PR 5 : « Modifier les données du club » (socle en vigueur) ; lot 11, Q3 = A ──
  // Le planning validé reste en vigueur pendant qu'on modifie : le nombre de séances par semaine
  // d'une équipe EXISTANTE se modifie (il attend la validation). Lot 11 : il se règle dans la colonne
  // « séances par semaine » du Wizard de saison (ligne du planning, `PUT /api/plan_teams`) et quitte
  // la ligne de « Structure du club ». Jumeau serveur, cité : `TeamSessionsUnderValidatedSocleTest`.

  /** Lot 11 (plan, l.316) : la ligne d'une équipe de « Structure du club » ne porte plus le nombre de séances. */
  it("Structure du club : la ligne d'une équipe ne porte plus le nombre de séances ; niveau et rang restent modifiables", () => {
    socleState.validated = true;
    renderStructureEditor();
    const row = teamRow();

    expect(within(row).getByRole("combobox", { name: "Niveau de jeu" }), "témoin : la ligne est rendue et éditable").toBeEnabled();
    expect(within(row).getByRole("button", { name: /Descendre SM3/ })).toBeInTheDocument();
    expect(within(row).queryByRole("spinbutton", { name: "Séances/sem" }), "les séances se règlent dans le Wizard de saison").toBeNull();
  });

  /**
   * Lot 11, T16 / Q3 = A : le Wizard de saison règle le nombre de séances par semaine de chaque équipe dans SA colonne,
   * écrite sur la ligne de l'équipe dans le planning de saison (`PUT /api/plan_teams`, le champ que la période écrit
   * déjà) — parcours guidé ou non, socle en vigueur ou non. Jumeau période : `TeamsStep.plan.test.tsx` (« période : les
   * séances sont celles de la ligne du plan … »).
   */
  it.each([
    { cas: "parcours guidé, socle non validé", hasFinishedVersion: false, validated: false },
    { cas: "planning généré, socle en vigueur", hasFinishedVersion: true, validated: true },
  ])("Wizard de saison ($cas) : la colonne « séances par semaine » écrit la ligne du planning", async ({ hasFinishedVersion, validated }) => {
    const user = userEvent.setup();
    meState.value = seasonMe(hasFinishedVersion);
    socleState.validated = validated;
    team = { ...baseTeam, sessionsPerWeek: 2 };
    renderWithProviders(<TeamsStep />);

    const sessions = screen.getByRole("spinbutton", { name: TEAMS_TEXTS.planSessionsAria("SM3") });
    expect(sessions).toHaveValue(2);
    expect(sessions).toBeEnabled();
    await user.clear(sessions);
    await user.type(sessions, "3");
    await user.tab();

    const writes = updatePlanTeam.mock.calls.map((call) => (call as unknown[])[0]);
    expect(writes, "la ligne de SM3 dans le planning de saison, jamais l'équipe").toEqual([{ id: "pt-t1", body: { sessionsPerWeek: 3 } }]);
    expect(updateMut).not.toHaveBeenCalled();
  });

  /**
   * Lot 11, PR 3 (plan v4, T16 : « colonne séances par semaine ») : dans le Wizard de saison, les séances ont un
   * EN-TÊTE de colonne qui dit « par semaine » — hors de toute ligne, pas le seul petit libellé de la cellule — et le
   * champ de chaque ligne garde son nom accessible. Contrôle visuel du 2026-12-03 : la colonne n'avait qu'un libellé
   * « séances » devant le champ. La période partage les mêmes en-têtes (`PlanHeaders`, `TeamsStep.plan.test.tsx`).
   */
  it("Wizard de saison : la colonne des séances a un en-tête « par semaine » ; le champ de la ligne garde son nom", () => {
    renderWithProviders(<TeamsStep />);

    expect(typeof TEAMS_TEXTS.planSessionsColumn, "la clé de l'en-tête de colonne existe").toBe("string");
    expect(TEAMS_TEXTS.planSessionsColumn).toMatch(/par semaine/i);
    const field = screen.getByRole("spinbutton", { name: TEAMS_TEXTS.planSessionsAria("SM3") });
    const headers = screen.getAllByText(TEAMS_TEXTS.planSessionsColumn).filter((el) => !el.closest("label"));
    expect(headers, "un en-tête de colonne, hors de la cellule de la ligne").toHaveLength(1);
    expect(headers[0].contains(field)).toBe(false);
  });


  it("laisse CRÉER une équipe avec son nombre de séances même socle en vigueur (le verrou porte sur l'édition)", async () => {
    socleState.validated = true;
    const user = userEvent.setup();
    renderStructureEditor();

    // Le champ « Séances/sem » du FORMULAIRE d'ajout ([0], avant la ligne) reste éditable.
    const addSessions = screen.getAllByRole("spinbutton", { name: "Séances/sem" })[0];
    expect(addSessions).not.toHaveAttribute("readonly");
    await user.clear(addSessions);
    await user.type(addSessions, "3");

    await user.type(screen.getByLabelText("Nom de l'équipe"), "SF1");
    await user.selectOptions(screen.getAllByLabelText("Catégorie")[0], "cat1");
    await user.click(screen.getByRole("button", { name: "Ajouter l'équipe" }));

    expect(createMut).toHaveBeenCalledOnce();
    expect(createMut.mock.calls[0][0].sessionsPerWeek).toBe(3);
  });

  // P2-27 — le repère « mutualisée » sur la ligne, nommant les co-équipières (jamais un simple
  // pictogramme). Les groupes du SOCLE (l'éditeur de saison ne travaille jamais une période).
  // P2-51 — la sous-ligne de mutualisation lit les blocs ; une équipe membre d'un BLOC nomme ses
  // co-équipières.
  // #11 (améliorations légères, retour Rillieux) — la sous-ligne nomme le NOMBRE de séances
  // mutualisées rapporté au total de l'équipe (« 1 séance sur 2 avec SM4 »), pas un simple
  // « Mutualisée avec … ». En saison le total M est la valeur de saison (team.sessionsPerWeek).
  it("marks a team mutualised through a block, naming the co-team AND the shared-session count", () => {
    teamsState.data = [
      { ...baseTeam, sessionsPerWeek: 2 },
      { ...baseTeam, id: "t2", name: "SM4", sessionsPerWeek: 2 },
    ];
    sharedBlocksState.data = [
      { id: "b1", version: 1, createdAt: "2026-08-31T00:00:00+00:00", updatedAt: "2026-08-31T00:00:00+00:00", schedulePlanId: null, teamIds: ["t1", "t2"], commonSessions: 1, label: null, sessions: [] },
    ];
    renderWithProviders(<TeamsStep />);

    expect(screen.getByText("Mutualisée : 1 séance sur 2 avec SM4")).toBeInTheDocument();
  });

  it("leaves a team with neither group nor bridge unmarked (P2-45 : ni Mutualisée ni Passerelle)", () => {
    renderWithProviders(<TeamsStep />);
    expect(screen.queryByText(/Mutualisée/)).not.toBeInTheDocument();
    expect(screen.queryByText(/Passerelle avec/)).not.toBeInTheDocument();
  });

  // P2-45 — la sous-ligne s'ÉTEND aux passerelles, avec l'INTENSITÉ (donnée SERVIE, régime 1).
  it("marks a bridged team, naming the partner AND its intensity", () => {
    teamsState.data = [baseTeam, { ...baseTeam, id: "t2", name: "SM4" }];
    teamLinksState.data = [{ id: "l1", teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED" }];
    renderWithProviders(<TeamsStep />);

    expect(screen.getByText(/Passerelle avec SM4 \(Préféré\)/)).toBeInTheDocument();
  });

  // P2-45 — l'affordance par équipe : un bouton-icône muet nommé « Liens de {équipe} » par ligne.
  it("offers a per-row « Liens de … » affordance", () => {
    renderWithProviders(<TeamsStep />);
    expect(screen.getByRole("button", { name: "Liens de SM3" })).toBeInTheDocument();
  });

  // P2-45 (falsification #2) — depuis TeamsEditor (SAISON), la mutualisation écrit sur le SOCLE
  // (schedulePlanId null). C'est la maison qui reprend le test supprimé de ConstraintsStep.
  it("creating a group from the season Teams step anchors it on the socle (schedulePlanId null)", async () => {
    const user = userEvent.setup();
    teamsState.data = [baseTeam, { ...baseTeam, id: "t2", name: "SM4" }];
    renderWithProviders(<TeamsStep />);

    await user.click(screen.getByRole("button", { name: "Liens de SM3" }));
    // #10 — la modale a désormais deux ONGLETS (Passerelles · Mutualisation) ; la mutualisation
    // vit dans son panneau, atteignable en activant l'onglet « Mutualisation ».
    await user.click(screen.getByRole("tab", { name: "Mutualisation" }));
    // SM3 est pré-cochée (initialTeamId), on ajoute SM4 puis on crée. D13 — la « Mutualisation »
    // est rendue par SharedTrainingBlockPanel : créer écrit un « bloc ».
    await user.click(screen.getByRole("button", { name: "Nouveau groupe" }));
    await user.click(screen.getByRole("checkbox", { name: "SM4" }));
    await user.click(screen.getByRole("button", { name: "Créer le groupe" }));

    expect(stbCreate).toHaveBeenCalledOnce();
    const arg = stbCreate.mock.calls[0][0] as { schedulePlanId: string | null; teamIds: string[] };
    expect(arg.schedulePlanId).toBeNull();
    expect([...arg.teamIds].sort()).toEqual(["t1", "t2"]);
  });

  /**
   * Lot 11 — une passerelle est un objet de la structure du club : dans le Wizard du planning de saison, la fenêtre
   * « Liens » liste les passerelles du club, sans ajout ni suppression, dit où elles se créent, et (PR 2) porte la case
   * du planning de SAISON (`TeamsStep` → `TeamsEditor.linksPlanId` → modale → section). Jumeau côté « Structure du
   * club » (édition) : le cas suivant.
   */
  it("Wizard de saison : la fenêtre Liens liste les passerelles du club avec la case du planning de saison, sans ajout ni suppression", async () => {
    const user = userEvent.setup();
    // Une troisième équipe, non liée : l'absence d'ajout ne doit rien à « toutes les équipes sont déjà liées ».
    teamsState.data = [baseTeam, { ...baseTeam, id: "t2", name: "SM4" }, { ...baseTeam, id: "t3", name: "SM5" }];
    teamLinksState.data = [{ id: "l1", teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED" }];
    planLinksState.data = [{ id: "pl1", schedulePlanId: "plan-saison", teamLinkId: "l1", participates: false, trainingIntensity: "PREFERRED" }];
    renderWithProviders(<TeamsStep />);

    await user.click(screen.getByRole("button", { name: "Liens de SM3" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).queryByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.add })).toBeNull();
    expect(within(dialog).queryByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.deleteAria("SM3", "SM4") })).toBeNull();
    expect(within(dialog).getByText(/SM3 ↔ SM4/)).toBeInTheDocument();
    expect(within(dialog).getByText(MATCHES_TEAM_LINKS_TEXTS.createdInStructure)).toBeInTheDocument();
    expect(within(dialog).getByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM3", "SM4") })).not.toBeChecked();
    expect(planLinksState.reads.length).toBeGreaterThan(0);
    expect(planLinksState.reads.every((args) => "plan-saison" === args[0])).toBe(true);
    // Jamais un dialog dans le dialog : « Gérer les passerelles » est masqué.
    expect(screen.queryByRole("button", { name: "Gérer les passerelles" })).toBeNull();
  });

  /** Lot 11, tranche 1d — hors Wizard (« Structure du club » monte l'éditeur sans planning), la passerelle s'édite. */
  it("Structure du club : la fenêtre Liens garde la création et la suppression des passerelles", async () => {
    const user = userEvent.setup();
    // Une troisième équipe, non liée : sans elle, SM3 serait liée à toutes et l'ajout céderait la place à la phrase d'état.
    teamsState.data = [baseTeam, { ...baseTeam, id: "t2", name: "SM4" }, { ...baseTeam, id: "t3", name: "SM5" }];
    teamLinksState.data = [{ id: "l1", teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED" }];
    renderWithProviders(<TeamsEditor structure="edit" canDelete />);

    await user.click(screen.getByRole("button", { name: "Liens de SM3" }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.add })).toBeInTheDocument();
    expect(within(dialog).getByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.deleteAria("SM3", "SM4") })).toBeInTheDocument();
  });

  it("keeps the gender select (categories are ungendered now)", () => {
    renderWithProviders(<TeamsStep />);
    expect(screen.getAllByLabelText("Genre").length).toBeGreaterThan(0);
  });

  it("warns when a competitive team is ranked Bonus (D)", () => {
    renderWithProviders(<TeamsStep />);
    // team t1 = DEPARTEMENTAL (competitive) + tier 5 (D) → warning.
    expect(screen.getByText(/en compétition classée Bonus/i)).toBeInTheDocument();
  });

  it("no warning for a loisir team ranked Bonus", () => {
    team.level = "LOISIR_ADULTE";
    renderWithProviders(<TeamsStep />);
    expect(screen.queryByText(/en compétition classée Bonus/i)).toBeNull();
    team.level = "DEPARTEMENTAL"; // restore
  });

  it("shows a required-name error (and does not create) when adding with an empty name", async () => {
    const user = userEvent.setup();
    renderStructureEditor();
    await user.click(screen.getByRole("button", { name: "Ajouter l'équipe" }));
    expect(screen.getByText(/nom de l'équipe est obligatoire/i)).toBeInTheDocument();
    expect(createMut).not.toHaveBeenCalled();
    // Typing clears the error.
    await user.type(screen.getByLabelText("Nom de l'équipe"), "SF1");
    expect(screen.queryByText(/nom de l'équipe est obligatoire/i)).toBeNull();
  });

  /**
   * AUD-A11Y-13 — le message d'erreur doit être RELIÉ au champ, pas seulement affiché.
   *
   * `aria-invalid` disait « ce champ est fautif » sans jamais dire pourquoi : le motif
   * vivait dans un `<p role="alert">` voisin, annoncé UNE fois par interruption puis perdu.
   * Un lecteur d'écran qui revient sur le champ apprend qu'il est invalide et rien d'autre.
   *
   * ⚠ Ce test regarde le LIEN (`aria-describedby` → l'id du message), pas la présence du
   * texte : celle-ci était déjà vérifiée plus haut, et elle passait pendant que le champ
   * restait muet.
   */
  it("links the error message to the field it describes", async () => {
    const user = userEvent.setup();
    renderStructureEditor();
    await user.click(screen.getByRole("button", { name: "Ajouter l'équipe" }));

    const field = screen.getByLabelText("Nom de l'équipe");
    expect(field).toHaveAttribute("aria-invalid", "true");

    const describedBy = field.getAttribute("aria-describedby");
    expect(describedBy).toBeTruthy();
    expect(document.getElementById(describedBy ?? "")).toHaveTextContent(/nom de l'équipe est obligatoire/i);
  });

  it("sends the play level when changed on a row", async () => {
    const user = userEvent.setup();
    renderStructureEditor();
    const rowLevel = screen.getAllByLabelText("Niveau de jeu")[1]; // [0] = add form, [1] = row
    await user.selectOptions(rowLevel, "REGIONAL");
    expect(updateMut).toHaveBeenCalled();
    const body = updateMut.mock.calls[0][0].body;
    expect(body.level).toBe("REGIONAL");
  });

  // ── P4-36 (retour terrain 2026-07-31) ──

  // (a) L'en-tête ne vivait QUE dans la branche « au moins une équipe », alors que le
  // formulaire d'ajout est AU-DESSUS : un club neuf saisissait sa première équipe à
  // l'aveugle, avec des placeholders pour seuls repères.
  it("nomme les colonnes du formulaire même quand aucune équipe n'existe", () => {
    teamsState.data = [];
    renderStructureEditor();

    expect(screen.getByText("Aucune équipe pour le moment.")).toBeInTheDocument();
    expect(screen.getByText("Niveau de jeu")).toBeInTheDocument();
    expect(screen.getByText("Séances")).toBeInTheDocument();
  });

  // (b) Le rang n'était qu'un titre de section : invisible dès qu'on trie autrement.
  it("affiche le rang sur chaque ligne, et les flèches hors du mode Trier", () => {
    renderStructureEditor();

    // « D » est le label du rang de l'équipe fixture (priorityTierId 5).
    expect(screen.getByTitle("D · Bonus")).toHaveTextContent("D");
    expect(screen.getByRole("button", { name: /Monter SM3/ })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Descendre SM3/ })).toBeInTheDocument();
  });

  // Les flèches persistent l'ordre COMPLET, comme la sortie du mode « Trier » — un envoi
  // partiel laisserait des équipes sans `tierOrder` explicite.
  it("déplace une équipe dans son rang et persiste l'ordre entier", async () => {
    teamsState.data = [
      { ...baseTeam, id: "a", name: "Alpha", tierOrder: 0 },
      { ...baseTeam, id: "b", name: "Bravo", tierOrder: 1 },
    ];
    const user = userEvent.setup();
    renderStructureEditor();

    await user.click(screen.getByRole("button", { name: /Descendre Alpha/ }));
    expect(reorderMut).toHaveBeenCalledWith([
      { id: "b", priorityTierId: 5, tierOrder: 0 },
      { id: "a", priorityTierId: 5, tierOrder: 1 },
    ]);
  });

  it("désactive la flèche qui sortirait du rang", () => {
    teamsState.data = [
      { ...baseTeam, id: "a", name: "Alpha", tierOrder: 0 },
      { ...baseTeam, id: "b", name: "Bravo", tierOrder: 1 },
    ];
    renderStructureEditor();

    expect(screen.getByRole("button", { name: /Monter Alpha/ })).toBeDisabled();
    expect(screen.getByRole("button", { name: /Descendre Bravo/ })).toBeDisabled();
  });

  // (c) Trier par une autre colonne bascule en LISTE PLATE : appliquer le tri à l'intérieur
  // de chaque section donnerait cinq listes triées séparément, ce qui ne répond pas à
  // « je veux voir mes équipes par catégorie ».
  it("bascule en liste plate au clic d'une colonne, et revient aux sections sur Rang", async () => {
    teamsState.data = [
      { ...baseTeam, id: "a", name: "Alpha", priorityTierId: 1, sportCategoryId: "catU11" },
      { ...baseTeam, id: "b", name: "Bravo", priorityTierId: 5, sportCategoryId: "catVet" },
    ];
    const user = userEvent.setup();
    renderStructureEditor();

    // Par défaut : sections de rang, une par rang présent.
    expect(screen.getByRole("heading", { name: "S · Fanion" })).toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: /Trier par catégorie/ }));
    expect(screen.queryByRole("heading", { name: "S · Fanion" })).toBeNull();
    // Vétéran (sortOrder 0) passe devant U11 (6) : c'est l'ordre SERVI, pas l'alphabet.
    const names = screen.getAllByLabelText("Nom").map((input) => (input as HTMLInputElement).value);
    expect(names).toEqual(["Bravo", "Alpha"]);

    await user.click(screen.getByRole("button", { name: /Trier par rang/ }));
    expect(screen.getByRole("heading", { name: "S · Fanion" })).toBeInTheDocument();
  });

  // Les flèches déplacent AU SEIN d'un rang : hors ordre par rang, ce geste n'a plus de
  // sens. Absentes plutôt qu'inertes — un bouton désactivé sans raison lisible est pire.
  it("retire les flèches quand la liste n'est plus triée par rang", async () => {
    const user = userEvent.setup();
    renderStructureEditor();

    await user.click(screen.getByRole("button", { name: /Trier par catégorie/ }));
    expect(screen.queryByRole("button", { name: /Monter SM3/ })).toBeNull();
    // …mais le rang reste LISIBLE sur la ligne, sinon la bascule perdrait l'information.
    expect(screen.getByTitle("D · Bonus")).toHaveTextContent("D");
  });

  // ── Revue #347 ──

  // Le défaut valait `categories[0]`, que le catalogue réordonné transforme en « Vétéran »
  // pour TOUS les clubs : vingt équipes de jeunes saisies d'affilée y tombaient toutes.
  it("exige une catégorie explicite au lieu d'en présumer une", async () => {
    const user = userEvent.setup();
    renderStructureEditor();

    // [0] = le formulaire d'ajout, [1] = la ligne de l'équipe fixture (même nom accessible).
    expect((screen.getAllByLabelText("Catégorie")[0] as HTMLSelectElement).value).toBe("");
    await user.type(screen.getByLabelText("Nom de l'équipe"), "SF1");
    await user.click(screen.getByRole("button", { name: "Ajouter l'équipe" }));

    expect(createMut).not.toHaveBeenCalled();
    expect(screen.getByText(/Choisissez la catégorie/i)).toBeInTheDocument();
  });

  // Le niveau se trie sur la HIÉRARCHIE affichée, pas sur le code de l'enum : l'alphabet
  // plaçait Départemental avant Élite, et les équipes sans niveau en tête.
  it("trie le niveau sur la hiérarchie sportive, sans niveau en fin", async () => {
    teamsState.data = [
      { ...baseTeam, id: "a", name: "Depart", level: "DEPARTEMENTAL" },
      { ...baseTeam, id: "b", name: "Elite", level: "ELITE" },
      { ...baseTeam, id: "c", name: "Vide", level: null },
    ];
    const user = userEvent.setup();
    renderStructureEditor();

    await user.click(screen.getByRole("button", { name: /Trier par niveau de jeu/ }));
    const names = screen.getAllByLabelText("Nom").map((input) => (input as HTMLInputElement).value);
    expect(names).toEqual(["Elite", "Depart", "Vide"]);
  });

  // Un second clic sur « Rang » peignait une flèche descendante et n'inversait RIEN :
  // l'écran affirmait avoir obéi.
  it("inverse aussi les sections au second clic sur Rang", async () => {
    teamsState.data = [
      { ...baseTeam, id: "a", name: "Fanion", priorityTierId: 1 },
      { ...baseTeam, id: "b", name: "Bonus", priorityTierId: 5 },
    ];
    const user = userEvent.setup();
    renderStructureEditor();

    const headings = () => screen.getAllByRole("heading", { level: 3 }).map((h) => h.textContent);
    expect(headings()).toEqual(["S · Fanion", "D · Bonus"]);

    await user.click(screen.getByRole("button", { name: /Trier par rang/ }));
    expect(headings()).toEqual(["D · Bonus", "S · Fanion"]);
  });

  // Une équipe au rang DÉRIVÉ était visible en liste plate puis s'évanouissait au retour
  // sur « Rang » — ni supprimable ni reclassable depuis l'écran qui en a la charge.
  it("ne perd jamais une équipe dont le rang est inconnu", () => {
    teamsState.data = [{ ...baseTeam, id: "x", name: "Orpheline", priorityTierId: 99 }];
    renderWithProviders(<TeamsStep />);

    expect(screen.getByDisplayValue("Orpheline")).toBeInTheDocument();
  });

  // Les flèches se taisent pendant qu'un ordre est en vol : sinon un clic juste après
  // « Terminer le tri » repart d'un cache périmé et annule le glisser-déposer.
  it("désarme les flèches tant qu'un ordre est en vol", () => {
    reorderPending.value = true;
    teamsState.data = [
      { ...baseTeam, id: "a", name: "Alpha", tierOrder: 0 },
      { ...baseTeam, id: "b", name: "Bravo", tierOrder: 1 },
    ];
    renderStructureEditor();

    expect(screen.getByRole("button", { name: /Descendre Alpha/ })).toBeDisabled();
  });

  // ── #7 (améliorations légères, retour Rillieux 2026-10-21) ──
  // Trier une à une est pénible : en mode « Trier », chaque ZONE DE RANG porte un bouton
  // « Inverser l'ordre » qui inverse l'ordre des équipes DE CETTE ZONE SEULEMENT (pas toute la
  // liste), via le mécanisme existant (lanes locales → flushSort à la sortie, comme le
  // glisser-déposer). L'inversion est persistée par l'ordre COMPLET, le rang voisin intact.
  // Garde-fou : plafond à 10 s (sous le testTimeout de 15 s). La cause du hang (références de mock
  // instables → boucle de rendu infinie via le pied, cf. PRIORITY_TIERS plus haut) est corrigée ;
  // ce plafond fait ÉCHOUER vite toute régression de stabilité au lieu de pendre.
  it("inverse l'ordre d'une SEULE zone de rang (pas toute la liste) et persiste l'ordre complet", async () => {
    teamsState.data = [
      { ...baseTeam, id: "a", name: "Alpha", priorityTierId: 1, tierOrder: 0 },
      { ...baseTeam, id: "b", name: "Bravo", priorityTierId: 1, tierOrder: 1 },
      { ...baseTeam, id: "c", name: "Charlie", priorityTierId: 5, tierOrder: 0 },
      { ...baseTeam, id: "d", name: "Delta", priorityTierId: 5, tierOrder: 1 },
    ];
    const user = userEvent.setup();
    renderWithProviders(<StructureEditorWithFooter />);

    // Entrer en mode « Trier » (le bouton vit dans le pied, rendu par le harnais).
    await user.click(screen.getByRole("button", { name: "Trier" }));

    // Le bouton d'inversion est NOMMÉ par sa zone (nom accessible contextualisé, A11Y-28) : on
    // n'inverse QUE le rang S, jamais le rang D.
    await user.click(screen.getByRole("button", { name: /Inverser l'ordre du rang S/ }));

    // L'ordre se persiste à la sortie (flushSort), comme le glisser-déposer.
    await user.click(screen.getByRole("button", { name: "Terminer le tri" }));

    // Rang S inversé (b avant a) ; rang D INTACT (c puis d) — la preuve que l'inversion est « par
    // zone, pas toute la liste ».
    expect(reorderMut).toHaveBeenCalledWith([
      { id: "b", priorityTierId: 1, tierOrder: 0 },
      { id: "a", priorityTierId: 1, tierOrder: 1 },
      { id: "c", priorityTierId: 5, tierOrder: 0 },
      { id: "d", priorityTierId: 5, tierOrder: 1 },
    ]);
  }, 10_000);

  // ── Chantier D (CTC) D4 — la saisie de l'entente vit dans la modale Liens (`TeamLinksModal.test.tsx`) ;
  // la ligne n'en garde que le REPÈRE : le picto CtcMark devant le nom + un segment en tête de la sous-ligne.

  it("affiche le repère CtcMark DEVANT le nom sur la ligne d'une équipe en entente", () => {
    team = { ...baseTeam, isCtc: true, ctcPartner: "AS Voisine" };
    renderStructureEditor();
    // Le repère partagé (role="img") porte le partenaire dans son nom accessible (contrat CtcMark).
    expect(within(teamRow()).getByRole("img", { name: /Entente \(CTC\) avec AS Voisine/ })).toBeInTheDocument();
  });

  it("met le segment d'entente EN TÊTE de la sous-ligne (avant la passerelle)", () => {
    // CTC + une passerelle : la sous-ligne combine les deux, l'entente en premier (décision D4).
    teamsState.data = [
      { ...baseTeam, isCtc: true, ctcPartner: "AS Voisine" },
      { ...baseTeam, id: "t2", name: "SM4" },
    ];
    teamLinksState.data = [{ id: "l1", teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED" }];
    renderWithProviders(<TeamsStep />);

    // La sous-ligne COMMENCE par le segment d'entente (clé TEAMS_TEXTS) ; le « · » prouve qu'un
    // second segment (la passerelle) suit — donc l'entente est bien EN TÊTE, pas la seule.
    expect(screen.getByText((content) => content.startsWith(`${TEAMS_TEXTS.ctcSublineWith("AS Voisine")} · `))).toBeInTheDocument();
  });

  it("n'affiche ni segment ni repère d'entente pour une équipe SANS entente", () => {
    renderWithProviders(<TeamsStep />); // baseTeam : isCtc absent
    expect(screen.queryByText((content) => content.startsWith(TEAMS_TEXTS.ctcSubline))).toBeNull();
    expect(screen.queryByRole("img", { name: /Entente \(CTC\)/ })).toBeNull();
  });
  // ── Lot 6, PR 8a — un seul Wizard (lignes 29 et 30 du plan `lot-conception-6-les-gestes-et-les-ecrans.md`) ──

  /**
   * Lot 11, T16 (remplace la « corbeille du parcours guidé » du lot 6, ligne 29) : le Wizard de saison lit la
   * structure comme une période, parcours guidé compris — ni ajout, ni import, ni renommage, ni corbeille ; l'étape
   * mène à « Structure du club ». Jumeau navigateur : `tests/e2e/journey.spec.ts` (le club neuf crée ses équipes dans
   * `/structure` avant de passer au planning de saison).
   */
  it.each([
    { parcours: "parcours guidé (rien généré)", hasFinishedVersion: false },
    { parcours: "planning déjà généré", hasFinishedVersion: true },
  ])("Wizard de saison, $parcours : les équipes se lisent, l'étape mène à la structure", ({ hasFinishedVersion }) => {
    meState.value = seasonMe(hasFinishedVersion);
    teamsState.data = [baseTeam, { ...baseTeam, id: "t2", name: "U13" }];
    renderWithProviders(<TeamsStep />);

    const names = screen.getAllByRole("textbox", { name: TEAMS_TEXTS.colNameAria });
    expect(names, "témoin : les deux équipes du club sont listées").toHaveLength(2);
    for (const name of names) {
      expect(name, "le renommage se fait dans « Structure du club »").toBeDisabled();
    }
    expect(screen.queryByRole("button", { name: TEAMS_TEXTS.addTeam })).toBeNull();
    expect(screen.queryByRole("button", { name: TEAMS_TEXTS.importFromFbi })).toBeNull();
    expect(screen.queryByRole("button", { name: TEAMS_TEXTS.deleteTeam("SM3") })).toBeNull();
    expect(structureLink(), "créer, renommer, importer, supprimer : l'étape mène à « Structure du club »").toBeDefined();
  });

  /**
   * Ligne 30 (1/2) : dans le Wizard d'une période, la structure se lit — ni ajout, ni import, ni renommage, ni corbeille
   * (ADR-0008, décision 2 : un planning de période ne change jamais la structure) ; l'étape mène à « Structure du
   * club ». Le serveur ne refuse rien de plus : c'est l'écran qui n'offre pas le geste.
   */
  it("dans une période, ni création ni renommage : les équipes se lisent, l'étape mène à la structure", () => {
    teamsState.data = [baseTeam, { ...baseTeam, id: "t2", name: "U13" }];
    openPlanInStore("plan-hiver", "ce1");
    renderWithProviders(<TeamsStep />);

    const names = screen.getAllByRole("textbox", { name: TEAMS_TEXTS.colNameAria });
    expect(names, "témoin : les deux équipes du club sont listées").toHaveLength(2);
    for (const name of names) {
      expect(name).toBeDisabled();
    }
    expect(screen.queryByRole("button", { name: TEAMS_TEXTS.addTeam })).toBeNull();
    expect(screen.queryByRole("button", { name: TEAMS_TEXTS.importFromFbi })).toBeNull();
    expect(screen.queryByRole("button", { name: TEAMS_TEXTS.deleteTeam("SM3") })).toBeNull();
    expect(structureLink(), "créer, renommer, supprimer : l'étape mène à « Structure du club »").toBeDefined();
  });

  /**
   * Ligne 30 (2/2) : un échec de lecture des lignes du plan n'est jamais du vide (`shared/lib/readState.ts`, trois
   * états). Sans les lignes, chaque case retomberait sur un défaut crédible (« participe ») et un clic écrirait contre
   * un état faux ; l'écran le dit et offre de réessayer, sans rendre une seule case.
   */
  it("un échec de lecture des lignes du plan s'affiche comme un échec, jamais comme des cases par défaut", async () => {
    const user = userEvent.setup();
    planTeamsState.failed = true;
    renderWithProviders(<TeamsStep />);

    // L'issue offerte vit dans l'annonce d'échec (`LoadErrorHint`, rôle `alert`) — la ligne SM3 en porte une autre
    // (compétition classée Bonus), d'où la recherche par le bouton.
    const retry = screen.getByRole("button", { name: "Réessayer" });
    expect(retry.closest('[role="alert"]'), "l'échec est annoncé").not.toBeNull();
    expect(screen.queryByRole("checkbox", { name: /^SM3/ }), "aucune case rendue sans sa ligne").toBeNull();
    await user.click(retry);
    expect(retryPlanTeams).toHaveBeenCalled();
    expect(updatePlanTeam).not.toHaveBeenCalled();
  });
});

