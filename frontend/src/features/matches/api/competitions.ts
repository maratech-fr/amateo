import { api } from "@/shared/api/client";
import { collectionAll } from "@/shared/api/collection";

/** L'engagement d'une équipe dans une compétition : son libellé FBI, sa poule, ses journées attendues. */
export interface CompetitionEngagement {
  teamId: string;
  /** FBI club-team label — set when two club teams share one division. */
  fbiTeamLabel: string | null;
  ffbbPouleId: string | null;
  ffbbPouleName: string | null;
  expectedMatchdays: number | null;
}

export interface Competition {
  id: string;
  name: string;
  competitionType: string;
  /**
   * D'où viennent ses matchs : `FBI` = de la fédération, jamais créés à la main ; `MANUAL` = du club. Toujours servi ;
   * optionnel côté TS (patron `defaultFriendly`).
   */
  source?: "FBI" | "MANUAL";
  /** « Amicaux », la compétition d'office de la saison : un match posé sans compétition y est rangé. */
  defaultFriendly?: boolean;
  /** Les équipes engagées — une pour une compétition de division. */
  engagements: CompetitionEngagement[];
  /** FFBB pairing refs (P1-4 PR F) — read-only, written by the pairing confirm. */
  ffbbCompetitionId?: string | null;
  ffbbCompetitionName?: string | null;
  /**
   * RMM-6 — entry-deadline projection, read-only (written by the bulk endpoint
   * below, never the CRUD). `entryDeadline` is the club's OWN value; the backend
   * serves the rule « club wins, else community default » in `effectiveEntryDeadline`
   * and names its origin in `deadlineSource`. The front NEVER recomputes the rule.
   */
  entryDeadline?: string | null;
  effectiveEntryDeadline?: string | null;
  deadlineSource?: "club" | "community" | null;
}

/** La seule porte de l'écran vers l'équipe d'une compétition : ses engagements, servis par le serveur. */
export const engagementsOf = (competition: Competition): CompetitionEngagement[] => competition.engagements;

export interface LeagueWindow {
  id: string;
  league: string;
  category: string;
  level: string;
  gender: string | null;
  /** ISO 1..7 */
  dayOfWeek: number;
  /** HH:MM */
  kickoffMin: string;
  kickoffMax: string;
}

export interface LeagueWindowsResponse {
  league: string;
  items: LeagueWindow[];
  /** P1-4 PR E2 (dette iv) — teamId → applicable window ids, resolved by the
   * SERVER with the same join as the solver ([] = unmapped → advisory only). */
  resolvedTeamWindows: Record<string, string[]>;
  /** Null when the club league is catalogued; otherwise the club inherits the reference
   * league windows (`clubLeague` null = FFBB code yields no league). Decided by the SERVER. */
  leagueFallback: { clubLeague: string | null; referenceLeagueLabel: string } | null;
}

export const getCompetitions = (): Promise<Competition[]> => collectionAll<Competition>("competitions");

/**
 * RMM-6 — pose (ou EFFACE) UNE échéance de saisie sur un lot de compétitions, en un
 * seul geste (une transaction backend). `deadline: null` EXPLICITE = effacer ; le
 * backend rejette (422) une clé absente pour ne jamais essuyer les échéances en
 * silence. Un id inconnu/étranger → 422, rien écrit. Management-gated.
 */
export const setEntryDeadlines = (competitionIds: string[], deadline: string | null): Promise<{ updated: string[]; deadline: string | null }> =>
  api.post("competitions/entry-deadlines", { json: { competitionIds, deadline } }).json<{ updated: string[]; deadline: string | null }>();

/** The league match-kickoff windows inherited by the club (envelope, AURA default). */
export const getLeagueWindows = (): Promise<LeagueWindowsResponse> =>
  api.get("league-match-windows").json<LeagueWindowsResponse>();

/** Federation tier of a league window (NOT a team level). */
export type LeagueWindowLevel = "DEPARTEMENTAL" | "REGIONAL";

/**
 * P4-272 ① — one editable row of the club's OWN copy of the league envelope
 * (`club_league_window`). `badge` is computed SERVER-SIDE against the effective
 * league seed (the front DISPLAYS it, never re-derives it — .claude/rules/frontend.md).
 */
export interface ClubLeagueWindow {
  id: string;
  version: number;
  league: string;
  category: string;
  level: LeagueWindowLevel;
  /** "M" | "F" | "MIXTE" | null (all genders). */
  gender: string | null;
  /** ISO 1..7 */
  dayOfWeek: number;
  /** HH:MM */
  kickoffMin: string;
  kickoffMax: string;
  /** "modified" (moved end time) | "added" (no seed row) | null (identical to seed). */
  badge: "modified" | "added" | null;
}

export interface ClubLeagueWindowInput {
  category: string;
  level: LeagueWindowLevel;
  gender: string | null;
  dayOfWeek: number;
  kickoffMin: string;
  kickoffMax: string;
}

export const getClubLeagueWindows = (): Promise<ClubLeagueWindow[]> => collectionAll<ClubLeagueWindow>("club_league_windows");

export const createClubLeagueWindow = (input: ClubLeagueWindowInput): Promise<ClubLeagueWindow> =>
  api.post("club_league_windows", { json: input }).json<ClubLeagueWindow>();

export const updateClubLeagueWindow = (id: string, input: ClubLeagueWindowInput): Promise<ClubLeagueWindow> =>
  api.put(`club_league_windows/${id}`, { json: input }).json<ClubLeagueWindow>();

export const deleteClubLeagueWindow = (id: string): Promise<void> => api.delete(`club_league_windows/${id}`).then(() => undefined);

/**
 * P4-272 ② — les plages SUGGÉRÉES au club : la tendance dominante de son instance
 * fédérale (comité / ligue / fédération) plus un repli sur le catalogue fédéral. Le
 * backend est la SEULE maison du calcul (seuil, majorité, masquage des lignes déjà
 * identiques à la copie) — le front AFFICHE ce qu'il sert, il ne le redérive JAMAIS
 * (🔴 .claude/rules/frontend.md). `clubCount` est un COMPTE, jamais un « qui ».
 */
export interface LeagueWindowSuggestionItem {
  category: string;
  level: LeagueWindowLevel;
  gender: string | null;
  /** ISO 1..7 */
  dayOfWeek: number;
  windows: { kickoffMin: string; kickoffMax: string }[];
  /** Nombre de clubs de l'instance ayant saisi cet ensemble ; null pour un repli fédéral. */
  clubCount: number | null;
  /** "clubs" (tendance des clubs) | "federation" (repli catalogue fédéral). */
  source: "clubs" | "federation";
  /** "comite" | "ligue" | "federation" — l'instance qui a produit la ligne. */
  scope: "comite" | "ligue" | "federation";
}

export interface LeagueWindowSuggestions {
  /** null quand le code FFBB est illisible → réponse neutre, aucun item. */
  instance: { ligue: string; comite: string } | null;
  items: LeagueWindowSuggestionItem[];
}

/** Une combinaison à appliquer — les plages sont RECALCULÉES serveur, jamais fournies ici. */
export interface LeagueWindowSuggestionCombination {
  category: string;
  level: LeagueWindowLevel;
  gender: string | null;
  dayOfWeek: number;
}

export const getLeagueWindowSuggestions = (): Promise<LeagueWindowSuggestions> =>
  api.get("league-window-suggestions").json<LeagueWindowSuggestions>();

export const applyLeagueWindowSuggestions = (combinations: LeagueWindowSuggestionCombination[]): Promise<{ applied: number }> =>
  api.post("league-window-suggestions/apply", { json: { combinations } }).json<{ applied: number }>();

/**
 * RMM-3 — le « gardien » à l'ouverture du module. Ce que le POST rapporte : ce qui
 * a CHANGÉ depuis la précédente visite de CET utilisateur (matchs arrivés, conflits
 * neufs par empreinte, planning de saison qui a bougé). Le serveur stampe la visite
 * comme effet de bord (première visite = silencieuse, delta vide ; grâce glissante
 * de 30 min → un F5 rejoue le même delta sans le rotationner). Voir
 * `MatchModuleVisitController`.
 */
export interface ModuleVisitDelta {
  /** Première visite : la référence est figée en silence, tous les comptes à zéro. */
  firstVisit: boolean;
  /** Fixtures créés depuis la prise de référence. */
  newFixturesCount: number;
  /** Empreintes des conflits présents maintenant et absents de la référence. */
  newConflictFingerprints: string[];
  /** La version de saison pointée (ou la dernière COMPLETED) a changé. */
  planningChanged: boolean;
  /** L'instant contre lequel les badges sont mesurés (ISO). */
  referenceTakenAt: string;
}

/** Stampe la visite et rend le delta depuis la précédente (POST sans corps). */
export const postModuleVisit = (): Promise<ModuleVisitDelta> => api.post("matches/module-visit").json<ModuleVisitDelta>();

// ── Échéances de saisie : l'outlook J-7 du cockpit (RMM-6 PR-3) ───────────────

/**
 * Une échéance EFFECTIVE encore due, groupée (date, source) par le backend. La
 * règle J-7 (`withinWindow`) est calculée SERVEUR — la maison unique
 * `EntryDeadlineOutlook` : le front n'invente aucune fenêtre (🔴 `.claude/rules/frontend.md`).
 */
export interface DeadlineOutlookWindow {
  /** Y-m-d */
  deadline: string;
  /** 'club' (valeur du club) | 'community' (défaut communautaire proposé). */
  source: "club" | "community";
  competitionNames: string[];
  /** Domiciles encore UNPLACED — à PLACER avant de pouvoir les saisir dans FBI. */
  toPlaceCount: number;
  /** Domiciles PLACED pas encore saisis dans FBI (UNPLACED et déjà-saisis exclus — aligné sur `fbiTodo.toEnter` et la liste FBI). */
  toEnterCount: number;
  /** Vraie dans les sept jours de l'échéance (dépassée comprise) — calcul BACKEND. */
  withinWindow: boolean;
}

/**
 * Le delta du « gardien » joint à l'outlook QUAND une fenêtre est ouverte et que
 * l'utilisateur a déjà une référence de visite — lu SANS stamper (RMM-6 PR-1).
 * Sous-ensemble de `ModuleVisitDelta` (ni `firstVisit` ni `referenceTakenAt`).
 */
export interface DeadlineGuardianDelta {
  newFixturesCount: number;
  newConflictFingerprints: string[];
  planningChanged: boolean;
}

export interface DeadlineOutlook {
  windows: DeadlineOutlookWindow[];
  /**
   * Le « à faire dans FBI » GLOBAL (toutes semaines), servi pour que le cockpit ET la
   * barre des compteurs n'aient jamais à charger les fixtures : à saisir = domiciles
   * PLACED, à corriger = entrées ouvertes du registre.
   * Optionnel côté TS (le backend le sert toujours ; l'absence retombe sur 0 à l'usage).
   */
  fbiTodo?: FbiTodo;
  /**
   * Le compte GLOBAL de domiciles prêts à passer « Déjà dans FBI » que CETTE lecture n'a pas
   * basculés (championnats commencés, heure + gymnase identifié, sans écart) — 0 après une
   * lecture gestionnaire, le compte tel quel pour un Membre. Calcul BACKEND. Optionnel côté TS
   * (le backend le sert toujours ; l'absence retombe sur 0).
   */
  toConfirmCount?: number;
  /** Nombre de rencontres que CETTE lecture a fait passer « Déjà dans FBI » (0 pour un Membre). */
  swept: number;
  /** Absent quand aucune fenêtre n'est ouverte OU sans référence de visite. */
  guardianDelta?: DeadlineGuardianDelta;
}

export interface FbiTodo {
  toEnter: number;
  toCorrect: number;
}

/** L'outlook J-7 des échéances de saisie (lecture seule, ouvert au Membre). */
export const getDeadlineOutlook = (): Promise<DeadlineOutlook> => api.get("matches/deadline-outlook").json<DeadlineOutlook>();

/**
 * Lot O — « Déjà dans FBI », PILOTÉ PAR LE DÉMARRAGE du championnat. La lecture d'un
 * gestionnaire fait passer seuls (VALIDATED + source MANUAL) les domiciles datés des
 * championnats COMMENCÉS et dit combien (`swept`). Un championnat qui n'a pas commencé
 * (nouvelle vague, dates provisoires) n'est proposé nulle part.
 *
 *
 * Comment un championnat a « commencé » : son échéance est passée, ou son premier match
 * est déjà joué (une compétition sans échéance mais dont les dates sont tombées).
 */
export type MaturedBy = "deadline" | "firstMatchPlayed";

/** Un championnat COMMENCÉ (échéance passée OU premier match joué) avec son compte de validables. */
export interface MaturedCompetition {
  competitionId: string;
  name: string;
  /** `null` quand le championnat a commencé par premier match joué (pas d'échéance renseignée). */
  deadline: string | null;
  deadlineSource: "club" | "community";
  /** Ce qui l'a fait commencer — décide le libellé (échéance vs 1er match joué). */
  maturedBy: MaturedBy;
  /** La date du premier match, présente seulement quand `maturedBy` vaut `firstMatchPlayed`. */
  firstMatchDate: string | null;
  validatableCount: number;
}

/** Pourquoi un domicile d'un championnat échu n'est pas validable — nommé, jamais tu. */
export type LeagueToTreatReason = "NO_KICKOFF" | "NO_VENUE" | "PENDING_DEVIATION";

/** Une rencontre d'un championnat échu à traiter (ni heure ni gymnase, ou écart en attente). */
export interface LeagueToTreatFixture {
  fixtureId: string;
  teamId: string;
  competitionName: string;
  matchDate: string;
  opponentLabel: string;
  reason: LeagueToTreatReason;
}

/** Un championnat SANS échéance ayant pourtant des rencontres prêtes (à renseigner). */
export interface MissingDeadlineCompetition {
  competitionId: string;
  name: string;
  validatableCount: number;
}

/**
 * La lecture « validé ligue », pilotée par l'échéance du championnat. Le backend est la
 * SEULE maison de la règle (échéance passée ⇒ championnat proposé) — le front AFFICHE ce
 * qu'il sert, il ne le redérive JAMAIS (🔴 `.claude/rules/frontend.md`).
 */
export interface LeagueValidationOutlook {
  matured: MaturedCompetition[];
  toTreat: LeagueToTreatFixture[];
  missingDeadline: MissingDeadlineCompetition[];
  totalValidatable: number;
  /** Nombre de rencontres que CETTE lecture a fait passer « Déjà dans FBI ». */
  swept: number;
}

export const getLeagueValidationOutlook = (): Promise<LeagueValidationOutlook> =>
  api.get("fixtures/league-validation").json<LeagueValidationOutlook>();
