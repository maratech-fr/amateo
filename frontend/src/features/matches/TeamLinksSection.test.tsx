import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { listboxTrigger, openListbox, pickListboxOption } from "@/test/pickListboxOption";
import { renderWithProviders } from "@/test/utils";

import type { PlanTeamLink, PriorityTier, TeamLink } from "./api";
import type { Team } from "@/shared/structure/teams";
import { TeamLinksSection } from "./TeamLinksSection";
import { MATCHES_TEAM_LINKS_TEXTS } from "./texts/teamLinks";

const createLink = vi.fn();
const updateLink = vi.fn();
const deleteLink = vi.fn();
const updatePlanLink = vi.fn();
const linksState: { data: TeamLink[] } = { data: [] };
// Lot 11, PR 2 — les cases du planning ouvert (`/api/plan_team_links`), une par passerelle du club.
const planLinksState: { data: PlanTeamLink[] } = { data: [] };
// Lot 11 — les arguments reçus par `useTeamLinks` : la section lit les passerelles du club, jamais celles d'un planning.
const linksReads: unknown[][] = [];
// Lot 11, PR 2 — les arguments reçus par `usePlanTeamLinks` : les cases lues sont celles du planning ouvert.
const planLinksReads: unknown[][] = [];

// On pilote les hooks, jamais le réseau — même patron que HabitsLinksDialog.test.
vi.mock("./queries", () => ({
  useTeamLinks: (...args: unknown[]) => {
    linksReads.push(args);
    return { data: linksState.data, isError: false };
  },
  useCreateTeamLink: () => ({ mutate: createLink, isPending: false }),
  useUpdateTeamLink: () => ({ mutate: updateLink, isPending: false }),
  useDeleteTeamLink: () => ({ mutate: deleteLink, isPending: false }),
  usePlanTeamLinks: (...args: unknown[]) => {
    planLinksReads.push(args);
    return { data: planLinksState.data, isError: false, isPending: false };
  },
  useUpdatePlanTeamLink: () => ({ mutate: updatePlanLink, isPending: false }),
}));
// Chantier Membre (PR 2) : `useCanManage` piloté par cas (gestionnaire par défaut) ; le reste de la session reste réel.
// Lot 11, PR 2 : `useMe` piloté aussi — le corps de la confirmation de suppression dépend du planning de saison validé
// (`seasonPlan.chosenScheduleId` non nul), pas d'une génération finie (`hasFinishedVersion`).
const session = vi.hoisted(() => ({ canManage: true, me: undefined as unknown }));
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useCanManage: () => session.canManage,
  useMe: () => ({ data: session.me }),
}));
const meWithSeasonPlan = (validated: boolean) => ({
  club: { id: "club-1" },
  seasonPlan: { id: "plan-saison", name: "Saison", chosenScheduleId: validated ? "v1" : null, hasFinishedVersion: true },
});

const team = (id: string, name: string): Team => ({ id, name, sportCategoryId: "cat", level: null, gender: null, priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, maxSessionsPerDay: 1 });
const TEAMS: Team[] = [team("t1", "SM1"), team("t2", "SM2"), team("t3", "SF1")];
const TIERS: PriorityTier[] = [{ id: 1, label: "S", name: "Fanion", color: null }];

const teamLink = (over: Partial<TeamLink> = {}): TeamLink => ({ id: "l1", teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED", ...over });

beforeEach(() => {
  createLink.mockClear();
  updateLink.mockClear();
  deleteLink.mockClear();
  updatePlanLink.mockClear();
  linksState.data = [];
  planLinksState.data = [];
  linksReads.length = 0;
  planLinksReads.length = 0;
  session.canManage = true;
  session.me = meWithSeasonPlan(false);
});

const planLink = (over: Partial<PlanTeamLink> = {}): PlanTeamLink => ({ id: "pl1", schedulePlanId: "plan-1", teamLinkId: "l1", participates: true, trainingIntensity: "PREFERRED", ...over });

/** La phrase d'exemple parle des équipes du club, jamais de SM1 et SM2 quand le club n'en a pas. */
describe("TeamLinksSection — la phrase d'introduction", () => {
  const intro = (expected: string) => screen.getByText((_, el) => "P" === el?.tagName && true === el.textContent?.startsWith(expected));

  it("ouverte depuis une équipe : cette équipe et la première autre", () => {
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t3" />);
    expect(intro("Si SF1 et SM1 partagent des joueurs, déclarez une passerelle.")).toBeInTheDocument();
  });

  it("sans équipe d'ouverture : les deux premières du club", () => {
    renderWithProviders(<TeamLinksSection mode="structure" teams={[team("t8", "U11F"), team("t9", "U13F")]} tiers={TIERS} />);
    expect(intro("Si U11F et U13F partagent des joueurs, déclarez une passerelle.")).toBeInTheDocument();
  });

  it.each([
    ["une seule équipe", [team("t8", "U11F")]],
    ["aucune équipe", []],
  ])("%s : la phrase reste générale", (_label, teams) => {
    renderWithProviders(<TeamLinksSection mode="structure" teams={teams} tiers={TIERS} />);
    expect(intro("Si deux équipes partagent des joueurs, déclarez une passerelle.")).toBeInTheDocument();
  });
});

describe("TeamLinksSection — filtrage et pré-remplissage (filterTeamId)", () => {
  it("ne montre que les passerelles nommant l'équipe filtrée", () => {
    linksState.data = [teamLink({ id: "l1", teamAId: "t1", teamBId: "t2" }), teamLink({ id: "l2", teamAId: "t2", teamBId: "t3" })];
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);

    // La passerelle SM1↔SM2 nomme t1 ; SM2↔SF1 non → absente.
    expect(screen.getByText(/SM1 ↔ SM2/)).toBeInTheDocument();
    expect(screen.queryByText(/SM2 ↔ SF1/)).toBeNull();
  });

  it("FIGE l'équipe A en texte quand ancrée : le nom s'affiche, le sélecteur A disparaît", () => {
    // Comportement changé (fondateur) : ancrée à SM1, A n'est plus un champ modifiable mais un
    // FAIT affiché en texte. Un sélecteur A laisserait créer un lien qui ne concerne pas SM1.
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);
    expect(screen.queryByRole("button", { name: /Première équipe du lien/ })).toBeNull();
    expect(screen.getByText("SM1")).toBeInTheDocument();
  });

  it("SANS filterTeamId (depuis /matchs), le sélecteur A EST là (comportement inchangé)", () => {
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} />);
    expect(listboxTrigger("Première équipe du lien")).toBeInTheDocument();
  });
});

describe("TeamLinksSection — équipe B filtrée UNIQUEMENT dans la modale ancrée (2026-08-23)", () => {
  it("ancrée : B ne propose plus une équipe DÉJÀ liée à A, ni A elle-même ; les autres restent", async () => {
    // Lien SM1↔SM2 en état → SM2 absente du sélecteur B ; SF1 présente ; SM1 (=A) absente.
    linksState.data = [teamLink({ id: "l1", teamAId: "t1", teamBId: "t2" })];
    const user = userEvent.setup();
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);

    const bList = await openListbox(user, "Seconde équipe du lien");
    expect(within(bList).queryByRole("option", { name: "SM2" })).toBeNull();
    expect(within(bList).queryByRole("option", { name: "SM1" })).toBeNull();
    expect(within(bList).getByRole("option", { name: "SF1" })).toBeInTheDocument();
  });

  it("SANS filterTeamId : B n'est PAS filtrée — SM2 reste proposée même liée (décision fondateur)", async () => {
    linksState.data = [teamLink({ id: "l1", teamAId: "t1", teamBId: "t2" })];
    const user = userEvent.setup();
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} />);

    const bList = await openListbox(user, "Seconde équipe du lien");
    expect(within(bList).getByRole("option", { name: "SM2" })).toBeInTheDocument();
    expect(within(bList).getByRole("option", { name: "SM1" })).toBeInTheDocument();
  });

  it("ancrée, une SEULE équipe (aucune autre à lier) : garde le formulaire, PAS la phrase « déjà liées »", () => {
    // Cas limite distinct : B vide parce qu'il n'y a pas d'autre équipe, pas parce qu'elles sont
    // toutes liées. Le formulaire reste (bouton présent, inerte), aucune phrase mensongère.
    renderWithProviders(<TeamLinksSection mode="structure" teams={[team("t1", "SM1")]} tiers={TIERS} filterTeamId="t1" />);
    expect(screen.getByRole("button", { name: "Ajouter la passerelle" })).toBeInTheDocument();
    expect(screen.queryByText(/Toutes les équipes sont déjà liées/)).toBeNull();
  });

  it("ancrée, toutes les équipes déjà liées à A : pas de sélecteur B, une phrase d'état", () => {
    linksState.data = [teamLink({ id: "l1", teamAId: "t1", teamBId: "t2" }), teamLink({ id: "l2", teamAId: "t1", teamBId: "t3" })];
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);

    expect(screen.queryByLabelText("Seconde équipe du lien")).toBeNull();
    expect(screen.getByText(/Toutes les équipes sont déjà liées à SM1/)).toBeInTheDocument();
  });
});

describe("TeamLinksSection — ligne d'ajout sur une seule rangée (correctif 4)", () => {
  it("les 4 champs (A · B · Matchs · Entraînement) + le bouton Ajouter vivent dans le MÊME conteneur de ligne", () => {
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} />);
    const row = screen.getByRole("button", { name: "Ajouter la passerelle" }).parentElement as HTMLElement;
    expect(row).not.toBeNull();
    expect(within(row).getByRole("button", { name: /Première équipe du lien/ })).toBeInTheDocument();
    expect(within(row).getByRole("button", { name: /Seconde équipe du lien/ })).toBeInTheDocument();
    expect(within(row).getByRole("combobox", { name: "Type de lien côté matchs" })).toBeInTheDocument();
    // Lot 11, PR 2 : l'intensité saisie à la création est l'intensité « de départ » de chaque planning.
    expect(within(row).getByRole("combobox", { name: MATCHES_TEAM_LINKS_TEXTS.startIntensityLabel })).toBeInTheDocument();
  });
});

describe("TeamLinksSection — lecture seule vs édition (P2-45, tranchage A)", () => {
  it("readOnly : liste + intensité EN TEXTE, aucun contrôle d'édition, raison affichée", () => {
    linksState.data = [teamLink({ trainingIntensity: "PREFERRED" })];
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t1" readOnly />);

    // La raison est DITE (jamais une section grisée muette).
    expect(screen.getByText(/se déclarent au niveau de la saison/)).toBeInTheDocument();
    // L'intensité s'affiche en texte, pas via un Select.
    expect(screen.getByText(/Entraînement\s*:\s*Préféré/)).toBeInTheDocument();
    expect(screen.queryByLabelText(/Intensité d'entraînement, passerelle/)).toBeNull();
    // Aucun geste d'écriture.
    expect(screen.queryByRole("button", { name: "Ajouter la passerelle" })).toBeNull();
    expect(screen.queryByRole("button", { name: /Supprimer la passerelle/ })).toBeNull();
  });

  it("éditable (défaut) : les contrôles SONT là — le contrôle d'intensité et l'ajout", () => {
    linksState.data = [teamLink({ trainingIntensity: "PREFERRED" })];
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);

    expect(screen.getByLabelText("Intensité d'entraînement, passerelle SM1 – SM2")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Ajouter la passerelle" })).toBeInTheDocument();
    // Pas de phrase de lecture seule quand on peut éditer.
    expect(screen.queryByText(/se déclarent au niveau de la saison/)).toBeNull();
  });

  /**
   * Chantier Membre (PR 2) : un Membre LIT les passerelles (intensité en texte) sans aucun contrôle
   * d'édition — même sans `readOnly` passé par l'écran : la session suffit. Témoin : « éditable
   * (défaut) : les contrôles SONT là » ci-dessus, même décor.
   */
  it("Membre : passerelles lisibles, aucun ajout, aucune suppression, intensité non modifiable", () => {
    session.canManage = false;
    try {
      linksState.data = [teamLink({ trainingIntensity: "PREFERRED" })];
      renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);
      expect(screen.getAllByText(/SM2/).length).toBeGreaterThan(0);
      expect(screen.queryByLabelText("Intensité d'entraînement, passerelle SM1 – SM2")).toBeNull();
      expect(screen.queryByRole("button", { name: "Ajouter la passerelle" })).toBeNull();
      expect(screen.queryByRole("button", { name: /Supprimer la passerelle/ })).toBeNull();
    } finally {
      session.canManage = true;
    }
  });

  it("readOnly, aucune passerelle : le dit clairement pour l'équipe, sans contrôle", () => {
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t3" readOnly />);
    expect(screen.getByText(/Aucune passerelle pour cette équipe/)).toBeInTheDocument();
  });

  it("éditable : supprimer une passerelle appelle la mutation", async () => {
    const user = userEvent.setup();
    linksState.data = [teamLink()];
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} />);

    await user.click(screen.getByRole("button", { name: "Supprimer la passerelle SM1 – SM2" }));
    // N2 : la suppression passe désormais par une confirmation (ConfirmDialog).
    expect(deleteLink).not.toHaveBeenCalled();
    await user.click(screen.getByRole("button", { name: "Supprimer" }));
    expect(deleteLink).toHaveBeenCalledWith("l1");
  });

  it("éditable : créer une passerelle avec l'équipe A pré-remplie", async () => {
    const user = userEvent.setup();
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);

    await pickListboxOption(user, "Seconde équipe du lien", "SM2"); // t2
    await user.click(screen.getByRole("button", { name: "Ajouter la passerelle" }));

    expect(createLink).toHaveBeenCalledWith({ teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED" });
  });
});

/**
 * Lot 11 — une passerelle est un objet de la STRUCTURE du club : elle se crée et se retire dans « Structure du club »
 * (et l'écran Matchs). Dans le Wizard d'un planning (`mode="plan"`, PR 2), chaque passerelle du club porte la CASE de
 * ce planning et son intensité : un gestionnaire coche, décoche et règle l'intensité ; il n'y crée ni n'y supprime
 * rien. Jumeau côté serveur : le scénario Behat de la tranche 2a (`PlanTeamLinkResource`). Jumeau côté édition de la
 * structure : « éditable (défaut) » ci-dessus.
 */
describe("TeamLinksSection — dans un Wizard, chaque passerelle du club porte la case du planning (lot 11, PR 2)", () => {
  const twoLinks = () => {
    linksState.data = [teamLink({ id: "l1", teamAId: "t1", teamBId: "t2" }), teamLink({ id: "l2", teamAId: "t2", teamBId: "t3" })];
    planLinksState.data = [
      planLink({ id: "pl1", teamLinkId: "l1", participates: true, trainingIntensity: "HARD" }),
      planLink({ id: "pl2", teamLinkId: "l2", participates: false, trainingIntensity: "PREFERRED" }),
    ];
  };

  it("mode plan : une case par passerelle, qui reflète la case du planning", () => {
    twoLinks();
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    expect(screen.getByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM1", "SM2") })).toBeChecked();
    expect(screen.getByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM2", "SF1") })).not.toBeChecked();
  });

  it("mode plan : l'intensité du planning n'est réglable que sur une passerelle cochée, et montre celle du planning", () => {
    twoLinks();
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    expect(screen.getByRole("combobox", { name: MATCHES_TEAM_LINKS_TEXTS.planIntensityAria("SM1", "SM2") })).toHaveValue("HARD");
    expect(screen.queryByRole("combobox", { name: MATCHES_TEAM_LINKS_TEXTS.planIntensityAria("SM2", "SF1") })).toBeNull();
  });

  it("mode plan : décocher et cocher écrivent la case du planning", async () => {
    const user = userEvent.setup();
    twoLinks();
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    await user.click(screen.getByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM1", "SM2") }));
    expect(updatePlanLink).toHaveBeenCalledWith({ id: "pl1", participates: false });
    await user.click(screen.getByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM2", "SF1") }));
    expect(updatePlanLink).toHaveBeenCalledWith({ id: "pl2", participates: true });
    // La passerelle du club n'est jamais réécrite depuis un planning.
    expect(updateLink).not.toHaveBeenCalled();
  });

  it("mode plan : changer l'intensité écrit celle du planning, jamais celle de la structure", async () => {
    const user = userEvent.setup();
    twoLinks();
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    await user.selectOptions(screen.getByRole("combobox", { name: MATCHES_TEAM_LINKS_TEXTS.planIntensityAria("SM1", "SM2") }), "PREFERRED");
    expect(updatePlanLink).toHaveBeenCalledWith({ id: "pl1", trainingIntensity: "PREFERRED" });
    expect(updateLink).not.toHaveBeenCalled();
  });

  it("mode plan : la section lit les cases du planning ouvert", () => {
    twoLinks();
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    expect(planLinksReads.length).toBeGreaterThan(0);
    expect(planLinksReads.every((args) => "plan-1" === args[0])).toBe(true);
  });

  it("mode plan, gestionnaire : ni ajout ni suppression, et l'en-tête dit où se crée une passerelle et ce que fait la case", () => {
    twoLinks();
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);

    expect(screen.queryByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.add })).toBeNull();
    expect(screen.queryByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.deleteAria("SM1", "SM2") })).toBeNull();
    expect(screen.queryByRole("combobox", { name: MATCHES_TEAM_LINKS_TEXTS.intensityAria("SM1", "SM2") })).toBeNull();
    expect(screen.getByText(MATCHES_TEAM_LINKS_TEXTS.createdInStructure)).toBeInTheDocument();
    // Ancrée à SM1 : la passerelle SM2 ↔ SF1 n'a pas de case ici.
    expect(screen.queryByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM2", "SF1") })).toBeNull();
  });

  it("mode plan, aucune passerelle dans la structure : le dit, sans case", () => {
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    expect(screen.getByText(MATCHES_TEAM_LINKS_TEXTS.noneInStructure)).toBeInTheDocument();
    expect(screen.queryByRole("checkbox")).toBeNull();
  });

  /** Un Membre lit la case et l'intensité du planning, sans pouvoir les écrire. Témoin : les cas gestionnaire ci-dessus. */
  it("mode plan, Membre : la passerelle se lit, la case ne s'écrit pas", async () => {
    const user = userEvent.setup();
    session.canManage = false;
    twoLinks();
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    expect(screen.getAllByText(/SM1 ↔ SM2/).length).toBeGreaterThan(0);
    for (const box of screen.queryAllByRole("checkbox")) {
      expect(box).toBeDisabled();
      await user.click(box);
    }
    for (const select of screen.queryAllByRole("combobox")) {
      expect(select).toBeDisabled();
    }
    expect(updatePlanLink).not.toHaveBeenCalled();
  });

  /**
   * Un Membre ne peut rien cocher : l'en-tête ne l'invite pas à cocher (une phrase d'information la remplace).
   * Témoin : « mode plan, gestionnaire : … l'en-tête dit … ce que fait la case » ci-dessus, même décor.
   */
  it("mode plan, Membre : l'en-tête ne l'invite pas à cocher les passerelles", () => {
    session.canManage = false;
    twoLinks();
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    expect(screen.getAllByText(/SM1 ↔ SM2/).length).toBeGreaterThan(0);
    expect(screen.queryByText(MATCHES_TEAM_LINKS_TEXTS.createdInStructure)).toBeNull();
  });

  /**
   * Cocher ou décocher ne déplace pas la passerelle sous le pointeur : la liste garde le même ordre quel que soit
   * l'ordre renvoyé par l'API et l'état des cases. La section ne garde aucun état : la relecture après l'écriture se
   * joue en remontant la section sur les données relues.
   */
  it("mode plan : décocher une passerelle ne change pas son rang, même si l'API renvoie la liste dans un autre ordre", async () => {
    const user = userEvent.setup();
    const l1 = teamLink({ id: "l1", teamAId: "t1", teamBId: "t2" });
    const l2 = teamLink({ id: "l2", teamAId: "t2", teamBId: "t3" });
    const l3 = teamLink({ id: "l3", teamAId: "t1", teamBId: "t3" });
    linksState.data = [l2, l1, l3];
    planLinksState.data = [
      planLink({ id: "pl2", teamLinkId: "l2", participates: true }),
      planLink({ id: "pl1", teamLinkId: "l1", participates: true }),
      planLink({ id: "pl3", teamLinkId: "l3", participates: true }),
    ];
    const order = (): string[] => screen.getAllByRole("checkbox").map((box) => box.getAttribute("aria-label") ?? "");

    const first = renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);
    const before = order();
    await user.click(screen.getByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM1", "SM2") }));
    expect(updatePlanLink).toHaveBeenCalledWith({ id: "pl1", participates: false });
    first.unmount();

    // Relecture après l'écriture : la case décochée, et les deux listes dans un autre ordre.
    linksState.data = [l3, l2, l1];
    planLinksState.data = [
      planLink({ id: "pl1", teamLinkId: "l1", participates: false }),
      planLink({ id: "pl3", teamLinkId: "l3", participates: true }),
      planLink({ id: "pl2", teamLinkId: "l2", participates: true }),
    ];
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    expect(screen.getByRole("checkbox", { name: MATCHES_TEAM_LINKS_TEXTS.planCheckAria("SM1", "SM2") })).not.toBeChecked();
    expect(order()).toEqual(before);
  });

  it("mode plan : la section lit les passerelles du CLUB, jamais celles du planning ouvert", () => {
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);

    expect(linksReads.length).toBeGreaterThan(0);
    expect(linksReads.every((args) => 0 === args.length)).toBe(true);
  });

  it("mode structure : la section lit les passerelles du club, sans planning", () => {
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} />);

    expect(linksReads.length).toBeGreaterThan(0);
    expect(linksReads.every((args) => 0 === args.length)).toBe(true);
  });
});

/**
 * Lot 11, PR 2 — dans « Structure du club » (`mode="structure"`), la passerelle se crée, se modifie et se supprime ; elle
 * n'y porte aucune case de planning. L'écran dit ce que vaut une passerelle neuve pour les plannings, et la confirmation
 * de suppression dit, quand le planning de saison est validé (`seasonPlan.chosenScheduleId`), que ses séances ne bougent
 * pas. Jumeau côté serveur : le scénario Behat C3 (suppression, planning de saison validé → bandeau).
 */
describe("TeamLinksSection — dans la structure, la passerelle se crée et se supprime sans case (lot 11, PR 2)", () => {
  it("mode structure : aucune case de planning, et l'écran dit ce que vaut une passerelle neuve pour les plannings", () => {
    linksState.data = [teamLink()];
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} />);

    expect(screen.queryByRole("checkbox")).toBeNull();
    expect(screen.getByText(MATCHES_TEAM_LINKS_TEXTS.structureAddHelp)).toBeInTheDocument();
    expect(screen.getByText(MATCHES_TEAM_LINKS_TEXTS.startIntensityHelp)).toBeInTheDocument();
  });

  it("mode structure : modifier l'intensité écrit la passerelle du club, jamais une case", async () => {
    const user = userEvent.setup();
    linksState.data = [teamLink({ trainingIntensity: "PREFERRED" })];
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} />);

    await user.selectOptions(screen.getByRole("combobox", { name: MATCHES_TEAM_LINKS_TEXTS.intensityAria("SM1", "SM2") }), "HARD");
    expect(updateLink).toHaveBeenCalledOnce();
    expect(updatePlanLink).not.toHaveBeenCalled();
  });

  it("mode plan : le texte d'aide de la création n'apparaît pas", () => {
    linksState.data = [teamLink()];
    planLinksState.data = [planLink()];
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} />);

    expect(screen.queryByText(MATCHES_TEAM_LINKS_TEXTS.structureAddHelp)).toBeNull();
  });

  it.each([
    ["planning de saison non validé", false, "deleteDescription", "deleteDescriptionSeasonValidated"],
    ["planning de saison validé", true, "deleteDescriptionSeasonValidated", "deleteDescription"],
  ] as const)("supprimer, %s : la confirmation dit ce que la suppression emporte", async (_label, validated, shown, hidden) => {
    const user = userEvent.setup();
    session.me = meWithSeasonPlan(validated);
    linksState.data = [teamLink()];
    renderWithProviders(<TeamLinksSection mode="structure" teams={TEAMS} tiers={TIERS} />);

    await user.click(screen.getByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.deleteAria("SM1", "SM2") }));
    const dialog = screen.getByRole("dialog");
    expect(within(dialog).getByText(MATCHES_TEAM_LINKS_TEXTS.deleteTitle)).toBeInTheDocument();
    expect(within(dialog).getByText(MATCHES_TEAM_LINKS_TEXTS[shown]("SM1", "SM2"))).toBeInTheDocument();
    expect(within(dialog).queryByText(MATCHES_TEAM_LINKS_TEXTS[hidden]("SM1", "SM2"))).toBeNull();
  });
});
