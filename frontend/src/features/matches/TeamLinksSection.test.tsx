import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { beforeEach, describe, expect, it, vi } from "vitest";

import { listboxTrigger, openListbox, pickListboxOption } from "@/test/pickListboxOption";
import { renderWithProviders } from "@/test/utils";

import type { PriorityTier, TeamLink } from "./api";
import type { Team } from "@/shared/structure/teams";
import { TeamLinksSection } from "./TeamLinksSection";
import { MATCHES_TEAM_LINKS_TEXTS } from "./texts/teamLinks";

const createLink = vi.fn();
const updateLink = vi.fn();
const deleteLink = vi.fn();
const linksState: { data: TeamLink[] } = { data: [] };
// Lot 11 — les arguments reçus par `useTeamLinks` : la section lit les passerelles du club, jamais celles d'un planning.
const linksReads: unknown[][] = [];

// On pilote les hooks, jamais le réseau — même patron que HabitsLinksDialog.test.
vi.mock("./queries", () => ({
  useTeamLinks: (...args: unknown[]) => {
    linksReads.push(args);
    return { data: linksState.data, isError: false };
  },
  useCreateTeamLink: () => ({ mutate: createLink, isPending: false }),
  useUpdateTeamLink: () => ({ mutate: updateLink, isPending: false }),
  useDeleteTeamLink: () => ({ mutate: deleteLink, isPending: false }),
}));
// Chantier Membre (PR 2) : `useCanManage` piloté par cas (gestionnaire par défaut) ; le reste de la session reste réel.
const session = vi.hoisted(() => ({ canManage: true }));
vi.mock("@/shared/session/queries", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/shared/session/queries")>()),
  useCanManage: () => session.canManage,
}));

const team = (id: string, name: string): Team => ({ id, name, sportCategoryId: "cat", level: null, gender: null, priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, maxSessionsPerDay: 1 });
const TEAMS: Team[] = [team("t1", "SM1"), team("t2", "SM2"), team("t3", "SF1")];
const TIERS: PriorityTier[] = [{ id: 1, label: "S", name: "Fanion", color: null }];

const teamLink = (over: Partial<TeamLink> = {}): TeamLink => ({ id: "l1", teamAId: "t1", teamBId: "t2", linkType: "NOT_SIMULTANEOUS", trainingIntensity: "PREFERRED", ...over });

beforeEach(() => {
  createLink.mockClear();
  updateLink.mockClear();
  deleteLink.mockClear();
  linksState.data = [];
  linksReads.length = 0;
});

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
    expect(within(row).getByRole("combobox", { name: "Intensité d'entraînement du lien" })).toBeInTheDocument();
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
 * Lot 11, tranche 1d — une passerelle est un objet de la STRUCTURE du club : elle se crée, se règle et se retire dans
 * « Structure du club » (et l'écran Matchs) ; dans le Wizard d'un planning (`mode="plan"`), la section la LISTE en
 * lecture, même pour un gestionnaire, et dit où elle se crée. Jumeau du côté édition : « éditable (défaut) » ci-dessus.
 */
describe("TeamLinksSection — dans un Wizard, les passerelles du club se lisent (lot 11)", () => {
  it("mode plan, gestionnaire : la passerelle est listée avec son intensité, sans aucun geste d'écriture, et l'écran dit où elle se crée", () => {
    linksState.data = [teamLink({ trainingIntensity: "PREFERRED" })];
    renderWithProviders(<TeamLinksSection mode="plan" planId="plan-1" teams={TEAMS} tiers={TIERS} filterTeamId="t1" />);

    expect(screen.queryByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.add })).toBeNull();
    expect(screen.queryByRole("button", { name: MATCHES_TEAM_LINKS_TEXTS.deleteAria("SM1", "SM2") })).toBeNull();
    expect(screen.queryByLabelText(MATCHES_TEAM_LINKS_TEXTS.intensityAria("SM1", "SM2"))).toBeNull();
    expect(screen.getByText(/SM1 ↔ SM2/)).toBeInTheDocument();
    expect(screen.getByText(MATCHES_TEAM_LINKS_TEXTS.trainingIntensity(MATCHES_TEAM_LINKS_TEXTS.preferred))).toBeInTheDocument();
    expect(screen.getByText(MATCHES_TEAM_LINKS_TEXTS.createdInStructure)).toBeInTheDocument();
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
