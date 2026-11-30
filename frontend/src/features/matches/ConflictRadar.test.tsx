import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import type { ReactElement } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import type { Conflict } from "./api";
import type { Coach } from "@/shared/structure/coaches";
import type { Team } from "@/shared/structure/teams";
import type { Venue } from "@/shared/structure/venues";
import { ConflictRadar } from "./ConflictRadar";
import { useMatchesStore } from "./store";

// Le radar lit `me` (rôle) pour décider s'il propose l'éditeur de traitement (P4-207).
// Ici : membre (aucun rôle) → pastilles/éditeur absents, le radar rend ses lignes nues.
vi.mock("@/shared/session/queries", () => ({ useMe: () => ({ data: undefined }) }));

/** Le radar monte des mutations react-query (l'éditeur de traitement) → il lui faut un client. */
function renderRadar(ui: ReactElement) {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={queryClient}>{ui}</QueryClientProvider>);
}

const teams = new Map<string, Team>([
  ["team-1", { id: "team-1", name: "U13", sportCategoryId: "c", level: null, gender: null, priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, maxSessionsPerDay: 1 }],
  ["team-2", { id: "team-2", name: "Seniors", sportCategoryId: "c", level: null, gender: null, priorityTierId: 1, tierOrder: 0, sessionsPerWeek: 1, maxSessionsPerDay: 1 }],
]);
const coaches = new Map<string, Coach>();
const venues = new Map<string, Venue>();

function side(fixtureId: string, teamId: string, matchDate: string) {
  return { fixtureId, teamId, homeAway: "HOME" as const, matchDate, kickoffTime: "16:00", windowStart: "", windowEnd: "" };
}

// Two VENUE_OVERLAP conflicts (severity 1, unfolded) with stable fingerprints.
function conflictsFixture(): Conflict[] {
  return [
    {
      type: "VENUE_OVERLAP",
      severity: 1, resolution: null,
      fingerprint: "fp-new",
      left: side("fx-1", "team-1", "2026-10-03"),
      right: side("fx-2", "team-2", "2026-10-03"),
    },
    {
      type: "VENUE_OVERLAP",
      severity: 1, resolution: null,
      fingerprint: "fp-old",
      left: side("fx-3", "team-2", "2026-10-04"),
      right: side("fx-4", "team-1", "2026-10-04"),
    },
  ];
}

describe("ConflictRadar — chip « Nouveau » (RMM-3, ornement pur)", () => {
  it("un conflit dont l'empreinte ∈ la liste porte une chip « Nouveau »", () => {
    renderRadar(<ConflictRadar conflicts={conflictsFixture()} teams={teams} coaches={coaches} venues={venues} newFingerprints={new Set(["fp-new"])} />);
    const chips = screen.getAllByText("Nouveau");
    expect(chips).toHaveLength(1);
    // P4-178 — repli AA : StatusPill accent, le texte reste `text-foreground` (l'icône porte `text-accent`).
    expect(chips[0]).not.toHaveClass("text-accent");
  });

  it("un conflit dont l'empreinte ∉ la liste n'a PAS de chip (falsification)", () => {
    renderRadar(<ConflictRadar conflicts={conflictsFixture()} teams={teams} coaches={coaches} venues={venues} newFingerprints={new Set(["fp-absent"])} />);
    expect(screen.queryByText("Nouveau")).not.toBeInTheDocument();
  });

  it("delta absent (aucune empreinte) → aucune chip, le radar reste intact", () => {
    renderRadar(<ConflictRadar conflicts={conflictsFixture()} teams={teams} coaches={coaches} venues={venues} />);
    expect(screen.queryByText("Nouveau")).not.toBeInTheDocument();
    // Le radar rend toujours ses conflits (les deux collisions).
    expect(screen.getAllByText("Deux matchs sur le même créneau")).toHaveLength(2);
  });
});

describe("ConflictRadar — le compteur d'à-traiter (A11Y-22, décision 2)", () => {
  it("passe par StatusPill : texte `text-foreground` (jamais text-warning sur teinte) + « à traiter » pour l'AT", () => {
    // Deux conflits non annotés ⇒ openCount = 2. L'ancien `<span text-warning>` sur `bg-warning/15`
    // tombait sous AA ; la pastille warning garde son texte en `text-foreground`, l'icône le ton.
    renderRadar(<ConflictRadar conflicts={conflictsFixture()} teams={teams} coaches={coaches} venues={venues} newFingerprints={new Set()} />);
    // Le complément « à traiter » n'est visible que du lecteur d'écran (sr-only).
    const treated = screen.getByText(/à traiter/);
    const pill = treated.parentElement as HTMLElement;
    expect(pill).not.toHaveClass("text-warning");
    expect(pill.className).toContain("text-foreground");
    expect(pill).toHaveTextContent("2");
  });
});

describe("ConflictRadar — « Voir » focalise un conflit sur place (correctif 2)", () => {
  it("un bouton « Voir » par conflit focalisable ; le clic remonte le conflit", async () => {
    const onFocus = vi.fn();
    renderRadar(<ConflictRadar conflicts={conflictsFixture()} teams={teams} coaches={coaches} venues={venues} onFocusConflict={onFocus} />);
    const voir = screen.getAllByRole("button", { name: "Voir" });
    expect(voir).toHaveLength(2);
    await userEvent.click(voir[0]);
    expect(onFocus).toHaveBeenCalledTimes(1);
    expect(onFocus.mock.calls[0][0]).toMatchObject({ type: "VENUE_OVERLAP" });
  });

  it("sans onFocusConflict, aucun bouton « Voir » (l'onglet Conflits a son propre « Voir la semaine »)", () => {
    renderRadar(<ConflictRadar conflicts={conflictsFixture()} teams={teams} coaches={coaches} venues={venues} />);
    expect(screen.queryByRole("button", { name: "Voir" })).not.toBeInTheDocument();
  });
});

describe("ConflictRadar — le titre dit « Conflits » (mot unique, UXC-18)", () => {
  it("intitule la carte « Conflits », jamais « Diagnostic »", () => {
    renderRadar(<ConflictRadar conflicts={conflictsFixture()} teams={teams} coaches={coaches} venues={venues} />);
    // Le titre est un <h2> (CardTitle). Falsification : remettre « Diagnostic » casse ce test.
    expect(screen.getByRole("heading", { level: 2, name: /Conflits/ })).toBeInTheDocument();
    expect(screen.queryByText("Diagnostic")).toBeNull();
  });
});

describe("ConflictRadar — personne en double, rôle PAR CÔTÉ (une personne = ses équipes)", () => {
  it("titre = nom seul ; le rôle vit PAR CÔTÉ dans le résumé (« U13 (assistant) et Seniors (coach) »)", () => {
    // Le rôle nuancé quitte le TITRE (fini « (assistant d'un côté) ») pour annoter
    // CHAQUE côté dans le résumé — coach d'un côté, assistant de l'autre.
    const coachesMap = new Map<string, Coach>([["coach-a", { id: "coach-a", firstName: "Anna", lastName: "B", gender: "UNSPECIFIED", email: null, isEmployee: false, isActive: true, maxDaysOverride: null, isVehicled: false }]]);
    const conflicts: Conflict[] = [
      {
        type: "MATCH_MATCH",
        severity: 5, resolution: null,
        coachId: "coach-a",
        coachRole: "ASSISTANT",
        left: { ...side("fx-1", "team-1", "2026-10-03"), role: "ASSISTANT" },
        right: { ...side("fx-2", "team-2", "2026-10-03"), role: "MAIN" },
      },
    ];
    renderRadar(<ConflictRadar conflicts={conflicts} teams={teams} coaches={coachesMap} venues={venues} />);
    // Titre = nom seul.
    expect(screen.getByText("Anna B")).toBeInTheDocument();
    expect(screen.queryByText(/\(assistant d'un côté\)/)).toBeNull();
    // Résumé annoté par côté.
    expect(screen.getByText(/U13 \(assistant\) et Seniors \(coach\)/)).toBeInTheDocument();
  });
});

describe("ConflictRadar — filtre domicile SEGMENTÉ (M4, BCCL 2026-10-27)", () => {
  // Un conflit à DOMICILE (côtés HOME) + un extérieur/extérieur (côtés AWAY, masqué par « domicile »).
  function mixedConflicts(): Conflict[] {
    return [
      { type: "VENUE_OVERLAP", severity: 1, resolution: null, fingerprint: "fp-home", left: side("fx-1", "team-1", "2026-10-03"), right: side("fx-2", "team-2", "2026-10-03") },
      {
        type: "VENUE_OVERLAP",
        severity: 1,
        resolution: null,
        fingerprint: "fp-away",
        left: { ...side("fx-5", "team-1", "2026-10-05"), homeAway: "AWAY" as const },
        right: { ...side("fx-6", "team-2", "2026-10-05"), homeAway: "AWAY" as const },
      },
    ];
  }

  // Le store NAÎT à true (store.test.ts) — on le rétablit avant/après pour ne pas polluer les voisins.
  beforeEach(() => useMatchesStore.setState({ conflictsHomeOnly: true }));
  // cleanup() AVANT la mutation du store : sinon le radar encore monté re-rend hors act (cliquet act).
  afterEach(() => {
    cleanup();
    useMatchesStore.setState({ conflictsHomeOnly: true });
  });

  it("domicile pressé par défaut : segments comptés, SEUL le conflit à domicile affiché, « Tous » révèle l'ext/ext", async () => {
    renderRadar(<ConflictRadar conflicts={mixedConflicts()} teams={teams} coaches={coaches} venues={venues} />);

    // Comptes par segment : 1 avec match à domicile, 2 au total ; « domicile » pressé, « Tous » non.
    const home = screen.getByRole("button", { name: "Avec un match à domicile (1)" });
    const tous = screen.getByRole("button", { name: "Tous (2)" });
    expect(home).toHaveAttribute("aria-pressed", "true");
    expect(tous).toHaveAttribute("aria-pressed", "false");
    // Sous « domicile » : un seul conflit rendu (l'ext/ext est masqué).
    expect(screen.getAllByText("Deux matchs sur le même créneau")).toHaveLength(1);

    // « Tous » RÉVÈLE l'ext/ext : deux conflits rendus.
    await userEvent.click(tous);
    expect(screen.getAllByText("Deux matchs sur le même créneau")).toHaveLength(2);
  });

  it("aucun conflit à domicile sous « domicile » : message invitant à basculer sur « Tous » (pas « aucun conflit »)", () => {
    const awayOnly: Conflict[] = [
      {
        type: "VENUE_OVERLAP",
        severity: 1,
        resolution: null,
        fingerprint: "fp-away-only",
        left: { ...side("fx-7", "team-1", "2026-10-06"), homeAway: "AWAY" as const },
        right: { ...side("fx-8", "team-2", "2026-10-06"), homeAway: "AWAY" as const },
      },
    ];
    renderRadar(<ConflictRadar conflicts={awayOnly} teams={teams} coaches={coaches} venues={venues} />);

    // Il Y A un conflit (donc pas « Aucun conflit détecté »), mais aucun à domicile sous le filtre.
    expect(screen.getByText(/basculez sur « Tous » pour voir les autres/)).toBeInTheDocument();
    expect(screen.queryByText("Aucun conflit détecté.")).not.toBeInTheDocument();
    expect(screen.queryByText("Deux matchs sur le même créneau")).not.toBeInTheDocument();
  });
});

describe("ConflictRadar — heure murale sans offset (P4-191)", () => {
  it("rend l'heure telle qu'écrite depuis une borne ISO sans décalage", () => {
    // P4-191 — une borne `2026-09-03T20:45:00` (heure murale du club, sans
    // offset) se lit en local puis se formate en local : l'heure 20:45 est
    // conservée, quel que soit le fuseau du navigateur.
    const conflicts: Conflict[] = [
      {
        type: "VENUE_OVERLAP",
        severity: 1, resolution: null,
        start: "2026-09-03T20:45:00",
        end: "2026-09-03T22:30:00",
        left: side("fx-1", "team-1", "2026-09-03"),
        right: side("fx-2", "team-2", "2026-09-03"),
      },
    ];
    renderRadar(<ConflictRadar conflicts={conflicts} teams={teams} coaches={coaches} venues={venues} />);
    expect(screen.getByText(/20:45/)).toBeInTheDocument();
    expect(screen.getByText(/22:30/)).toBeInTheDocument();
  });
});
