import { onlineManager } from "@tanstack/react-query";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { MemoryRouter, Route, Routes } from "react-router";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { STRUCTURE_TEXTS } from "@/features/structure/texts";
import { useAuthStore } from "@/shared/stores/authStore";

import { AuthGuard } from "./AuthGuard";

/** Ce que rend `useStructureReadiness` (lot 11, PR 3, contrat du plan §5) : la SEULE maison de « la structure suffit-elle ? ». */
type Readiness = {
  ready: boolean;
  isLoading: boolean;
  counts: { teams: number; venues: number; coaches: number };
  missing: Array<"team" | "venue" | "coach">;
  teamsWithoutMainCoach: string[];
};
const SUFFICIENT: Readiness = { ready: true, isLoading: false, counts: { teams: 12, venues: 2, coaches: 9 }, missing: [], teamsWithoutMainCoach: [] };
const NO_TEAM: Readiness = { ready: false, isLoading: false, counts: { teams: 0, venues: 2, coaches: 9 }, missing: ["team"], teamsWithoutMainCoach: [] };
const LOADING: Readiness = { ready: false, isLoading: true, counts: { teams: 0, venues: 0, coaches: 0 }, missing: [], teamsWithoutMainCoach: [] };

const { meState, info, refetch, readinessState } = vi.hoisted(() => ({
  meState: { data: undefined as unknown, isError: false, canManage: true },
  info: vi.fn(),
  refetch: vi.fn(),
  readinessState: { value: undefined as unknown },
}));

vi.mock("@/shared/session/queries", () => ({
  useMe: () => ({ data: meState.data, isLoading: false, isError: meState.isError, refetch }),
  useCanManage: () => meState.canManage,
}));
vi.mock("@/shared/stores/toastStore", () => ({ toast: { info } }));
// Le garde lit la condition par le hook unique : le doubler ici prouve que le garde n'en a pas une seconde copie
// (un garde qui recalculerait lui-même ne verrait pas ce double et ne renverrait jamais vers /structure).
vi.mock("@/features/structure/useStructureReadiness", () => ({ useStructureReadiness: () => readinessState.value }));

// Onboarding lock is keyed on the baseline (main plan) existing, not the legacy
// club.onboardingCompleted flag: no baseline → still onboarding → locked.
// Onboarding is over once the club has generated at least once (inv. 8/16) —
// keyed on the plan's finished versions, never on its pointer.
const activeMember = (hasGenerated: boolean) => ({
  membershipStatus: "active",
  seasonPlan: { id: "p1", name: "Planning", chosenScheduleId: hasGenerated ? "b1" : null, hasFinishedVersion: hasGenerated },
  club: { onboardingCompleted: hasGenerated },
});

function renderAt(path: string) {
  return render(guardedTree(path));
}

function guardedTree(path: string) {
  return (
    <MemoryRouter initialEntries={[path]}>
      <Routes>
        <Route element={<AuthGuard />}>
          <Route path="/" element={<div>COCKPIT</div>} />
          <Route path="/profile" element={<div>PROFILE</div>} />
          <Route path="/club" element={<div>CLUB</div>} />
          <Route path="/structure" element={<div>STRUCTURE</div>} />
          <Route path="/matchs" element={<div>MATCHS</div>} />
          <Route path="/confidentialite" element={<div>PRIVACY</div>} />
          <Route path="/boite-aux-lettres" element={<div>MAILBOX</div>} />
          {/* `/wizard` vit SOUS le garde, comme dans `app/routes.tsx` : le garde décide aussi de son accès. */}
          <Route path="/wizard" element={<div>WIZARD</div>} />
        </Route>
        <Route path="/waiting" element={<div>WAITING</div>} />
        <Route path="/login" element={<div>LOGIN</div>} />
      </Routes>
    </MemoryRouter>
  );
}

describe("AuthGuard — onboarding lock", () => {
  beforeEach(() => {
    info.mockClear();
    meState.isError = false;
    meState.canManage = true;
    // Structure suffisante : les promesses d'avant le lot 11 (accueil verrouillé sur le Wizard) restent vraies.
    readinessState.value = SUFFICIENT;
    useAuthStore.setState({ isAuthenticated: true });
  });

  it("keeps the burger routes reachable while onboarding (profile + club)", () => {
    meState.data = activeMember(false);
    renderAt("/profile");
    expect(screen.getByText("PROFILE")).toBeInTheDocument();
  });

  it("keeps /club reachable while onboarding", () => {
    meState.data = activeMember(false);
    renderAt("/club");
    expect(screen.getByText("CLUB")).toBeInTheDocument();
  });

  // Lot 6, PR 6 — « Structure du club » est une entrée du menu du compte : un club qui n'a jamais généré y crée,
  // renomme et supprime ses équipes ; l'omettre de ONBOARDING_ALLOWED le renvoyait au Wizard.
  it("keeps /structure reachable while onboarding", () => {
    meState.data = activeMember(false);
    renderAt("/structure");
    expect(screen.getByText("STRUCTURE")).toBeInTheDocument();
  });

  // Le menu compte affiche « Confidentialité » (AppLayout) : l'omettre de
  // ONBOARDING_ALLOWED en faisait un lien visible qui renvoyait au wizard — et c'est
  // justement la page qu'on veut pouvoir lire AVANT de finir son inscription.
  it("keeps /confidentialite reachable while onboarding", () => {
    meState.data = activeMember(false);
    renderAt("/confidentialite");
    expect(screen.getByText("PRIVACY")).toBeInTheDocument();
  });

  // La boîte aux lettres est lisible à TOUT moment (entrée de nav visible dès que l'horloge
  // est active) : l'omettre de ONBOARDING_ALLOWED renvoyait un club jamais généré vers /wizard.
  it("keeps /boite-aux-lettres reachable while onboarding", () => {
    meState.data = activeMember(false);
    renderAt("/boite-aux-lettres");
    expect(screen.getByText("MAILBOX")).toBeInTheDocument();
  });

  it("does NOT fire the cockpit hint for a pending (not-yet-active) member", () => {
    meState.data = { membershipStatus: "pending", seasonPlan: { id: "p1", name: "Planning", chosenScheduleId: null, hasFinishedVersion: false }, club: { onboardingCompleted: false } };
    renderAt("/");
    expect(screen.getByText("WAITING")).toBeInTheDocument();
    expect(info).not.toHaveBeenCalled();
  });

  it("redirects the cockpit home to the wizard with an ephemeral hint", () => {
    meState.data = activeMember(false);
    renderAt("/");
    expect(screen.getByText("WIZARD")).toBeInTheDocument();
    expect(info).toHaveBeenCalledWith("Lancez votre première génération d'abord.");
  });

  it("redirects other locked routes to the wizard silently (no cockpit hint)", () => {
    meState.data = activeMember(false);
    renderAt("/matchs");
    expect(screen.getByText("WIZARD")).toBeInTheDocument();
    expect(info).not.toHaveBeenCalled();
  });

  /**
   * Chantier Membre (PR 2) : un Membre d'un club SANS planning navigue en lecture vers /wizard
   * comme un gestionnaire, mais SANS le toast « Lancez votre première génération » — il ne peut
   * pas générer, l'inviter à le faire serait un mensonge (`AuthGuard.tsx:51`, toast ssi gestionnaire).
   */
  it("Membre : pas de toast « première génération » (il ne peut pas générer)", () => {
    meState.data = { ...activeMember(false), role: "member" };
    meState.canManage = false;
    renderAt("/");
    expect(screen.getByText("WIZARD")).toBeInTheDocument();
    expect(info).not.toHaveBeenCalled();
  });

  it("lets the cockpit render once onboarding is complete", () => {
    meState.data = activeMember(true);
    renderAt("/");
    expect(screen.getByText("COCKPIT")).toBeInTheDocument();
    expect(info).not.toHaveBeenCalled();
  });
});

/**
 * Promesse (lot 11, PR 3, T15) : un club en accueil (jamais généré) dont la structure ne suffit pas atterrit sur
 * « Structure du club » — `/`, `/wizard` et toute route verrouillée y mènent — ; dès qu'elle suffit, l'accueil reste
 * le Wizard. La condition se recalcule (rien n'est mémorisé), la saison sélectionnée commande (`me.seasonPlan` la
 * suit), un club qui a généré n'est jamais renvoyé, et des listes encore en chargement ne décident rien.
 * Le calcul vit dans le seul `useStructureReadiness` (doublé ici) ; son calcul est prouvé par
 * `features/structure/useStructureReadiness.test.tsx`, son affichage par `features/structure/StructurePage.test.tsx`.
 */
describe("AuthGuard — la structure d'abord (atterrissage, lot 11 T15)", () => {
  const GENERATION_HINT = "Lancez votre première génération d'abord.";

  beforeEach(() => {
    info.mockClear();
    meState.isError = false;
    meState.canManage = true;
    readinessState.value = SUFFICIENT;
    useAuthStore.setState({ isAuthenticated: true });
  });

  it("le message de renvoi vers la structure est une clé de texte", () => {
    expect(STRUCTURE_TEXTS.landingStructureFirst).toEqual(expect.any(String));
  });

  it("en accueil, structure insuffisante : l'accueil `/` mène à /structure, avec le message de la structure et sans l'invitation à générer", () => {
    meState.data = activeMember(false);
    readinessState.value = NO_TEAM;
    renderAt("/");
    expect(screen.getByText("STRUCTURE")).toBeInTheDocument();
    expect(info).toHaveBeenCalledWith(STRUCTURE_TEXTS.landingStructureFirst);
    expect(info).not.toHaveBeenCalledWith(GENERATION_HINT);
  });

  it.each(["/wizard", "/matchs"])("en accueil, structure insuffisante : %s mène à /structure", (path) => {
    meState.data = activeMember(false);
    readinessState.value = NO_TEAM;
    renderAt(path);
    expect(screen.getByText("STRUCTURE")).toBeInTheDocument();
    expect(screen.queryByText("WIZARD")).not.toBeInTheDocument();
  });

  // « structure suffisante : `/` → Wizard » est prouvé plus haut (describe « onboarding lock », préparation SUFFICIENT).
  it("en accueil, structure suffisante : `/wizard` s'ouvre (témoin du renvoi ci-dessus)", () => {
    meState.data = activeMember(false);
    readinessState.value = SUFFICIENT;
    renderAt("/wizard");
    expect(screen.getByText("WIZARD")).toBeInTheDocument();
  });

  it.each([
    ["/", "COCKPIT"],
    ["/wizard", "WIZARD"],
  ])("club qui a généré, même sans structure suffisante : %s n'est jamais renvoyé", (path, screenName) => {
    meState.data = activeMember(true);
    readinessState.value = NO_TEAM;
    renderAt(path);
    expect(screen.getByText(screenName)).toBeInTheDocument();
    expect(screen.queryByText("STRUCTURE")).not.toBeInTheDocument();
  });

  it("listes encore en chargement : aucun renvoi prématuré, puis la condition tranche quand elles arrivent", () => {
    meState.data = activeMember(false);
    readinessState.value = LOADING;
    const view = renderAt("/");
    expect(screen.queryByText("STRUCTURE")).not.toBeInTheDocument();
    expect(screen.queryByText("WIZARD")).not.toBeInTheDocument();
    expect(info).not.toHaveBeenCalledWith(GENERATION_HINT);

    readinessState.value = NO_TEAM;
    view.rerender(guardedTree("/"));
    expect(screen.getByText("STRUCTURE")).toBeInTheDocument();
  });

  it("listes encore en chargement sur /wizard : pas de renvoi vers /structure", () => {
    meState.data = activeMember(false);
    readinessState.value = LOADING;
    renderAt("/wizard");
    expect(screen.queryByText("STRUCTURE")).not.toBeInTheDocument();
  });

  it("changement de saison : la condition suit la saison sélectionnée (établie → cockpit ; en accueil et sans équipe → /structure)", () => {
    meState.data = activeMember(true);
    readinessState.value = SUFFICIENT;
    const view = renderAt("/wizard");
    expect(screen.getByText("WIZARD")).toBeInTheDocument();

    // Le sélecteur de saison vide le cache et `/api/me` sert le planning de la saison choisie (`AuthController.php:275`).
    meState.data = activeMember(false);
    readinessState.value = NO_TEAM;
    view.rerender(guardedTree("/wizard"));
    expect(screen.getByText("STRUCTURE")).toBeInTheDocument();
  });
});

/**
 * P5-14 (axe auth) — le VRAI défaut corrigé : `AuthGuard` envoyait TOUT `isError`
 * de /api/me vers /login, y compris un 5xx ou une panne réseau — « le serveur
 * tombe et l'app dit reconnectez-vous ». Or le vrai 401 est déjà éjecté par
 * client.ts (qui vide l'auth). Ici : réseau coupé → écran hors-ligne ; sinon →
 * écran 500 avec « Réessayer » = refetch. JAMAIS /login sur un échec non-401.
 */
describe("AuthGuard — échec de /api/me (ne jamais mentir « reconnectez-vous »)", () => {
  beforeEach(() => {
    info.mockClear();
    refetch.mockClear();
    meState.data = undefined;
    meState.isError = false;
    readinessState.value = SUFFICIENT;
    useAuthStore.setState({ isAuthenticated: true });
    onlineManager.setOnline(true); // état réseau = source de vérité unique (useOnline) ; on mute la PROD
  });
  afterEach(() => {
    onlineManager.setOnline(true); // singleton global : ne pas laisser un test hors ligne polluer un autre
  });

  it("sans session (store vidé par un 401, cf. client.ts) → /login, comportement INCHANGÉ", () => {
    useAuthStore.setState({ isAuthenticated: false });
    renderAt("/");
    expect(screen.getByText("LOGIN")).toBeInTheDocument();
  });

  it("un 5xx (serveur tombé) → écran 500, JAMAIS /login", () => {
    onlineManager.setOnline(true); // en ligne : un échec non-réseau
    meState.isError = true;
    renderAt("/");
    expect(screen.getByRole("heading", { name: /arrêt de jeu imprévu/i })).toBeInTheDocument();
    expect(screen.queryByText("LOGIN")).toBeNull();
  });

  it("réseau coupé → écran hors-ligne, JAMAIS /login", () => {
    // On mute la PROD (le vrai onlineManager), pas `navigator.onLine` : depuis la convergence P5-14,
    // c'est `useOnline()` (→ onlineManager) qui tranche.
    onlineManager.setOnline(false);
    meState.isError = true;
    renderAt("/");
    expect(screen.getByRole("heading", { name: /pas de réseau/i })).toBeInTheDocument();
    expect(screen.queryByText("LOGIN")).toBeNull();
  });

  it("« Réessayer » relance le fetch de /api/me (refetch), sans recharger la page", async () => {
    onlineManager.setOnline(true);
    meState.isError = true;
    renderAt("/");
    await userEvent.click(screen.getByRole("button", { name: /réessayer/i }));
    expect(refetch).toHaveBeenCalled();
  });
});
