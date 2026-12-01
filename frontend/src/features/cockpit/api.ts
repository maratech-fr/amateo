import { HTTPError } from "ky";

import { api } from "@/shared/api/client";
import { collectionAll } from "@/shared/api/collection";
import type { DeletionImpact } from "@/shared/api/deletionImpact";
import { errorMessage } from "@/shared/lib/errorMessage";

/**
 * ADR-0002 inv. 4 (P2-38 PR3) — un AUTRE plan de période gouverne déjà tout ou partie de la
 * fenêtre du plan qui naît (409 `window_already_planned`). Le serveur NOMME déjà la période en
 * place, sa fenêtre et les issues (modifier / supprimer / découper en semaines) dans `message` —
 * le front l'AFFICHE tel quel (règle d'or : il ne réécrit pas une règle métier). `conflictingEntryId`
 * = l'entrée du planning en conflit, de quoi l'ouvrir « en place ».
 */
export class WindowAlreadyPlannedError extends Error {
  readonly conflictingEntryId: string;

  constructor(message: string, conflictingEntryId: string) {
    super(message);
    this.name = "WindowAlreadyPlannedError";
    this.conflictingEntryId = conflictingEntryId;
  }
}

/**
 * Traduit un 409 `window_already_planned` en {@link WindowAlreadyPlannedError} ; tout autre échec
 * → `null` (le pipeline normal reprend). Lecture par `error.data` (ky 2.x consomme lui-même le
 * corps ; re-lire `error.response` throw « body stream already read ») — patron `planning/api.ts`.
 */
export function asWindowAlreadyPlanned(error: unknown): WindowAlreadyPlannedError | null {
  if (error instanceof HTTPError && 409 === error.response.status) {
    const body = ((error as { data?: unknown }).data ?? {}) as { code?: string; error?: string; entryId?: string };
    if ("window_already_planned" === body.code && "string" === typeof body.entryId) {
      return new WindowAlreadyPlannedError(body.error ?? "Ces dates sont déjà planifiées par un autre planning.", body.entryId);
    }
  }

  return null;
}

export type CalendarEntryKind = "event" | "period";
export type CalendarEntryPeriodType = "closure" | "holiday" | "cutoff" | "mutualisation" | "custom";
export type CalendarEntryStatus = "proposed" | "active" | "ignored";

export interface CalendarEntry {
  id: string;
  kind: CalendarEntryKind;
  title: string;
  startDate: string;
  endDate: string;
  isDisruptive: boolean;
  periodType: CalendarEntryPeriodType | null;
  schoolHolidayId: string | null;
  /** Semaine ENFANT d'une période mère (P2-5 E1) ; null = entrée racine. */
  parentEntryId: string | null;
  status: CalendarEntryStatus;
  createdBy: string | null;
  /**
   * D3 v1 — vrai quand cette période peut être re-datée (racine de fermeture à plan, sans
   * semaines-enfants). PRÉDICAT UNIQUE côté serveur (`CalendarEntryRedatability::isRedatable`) : le
   * front ne recalcule RIEN (règle d'or), il rend le geste « Modifier les dates » ssi ce drapeau
   * est vrai. Toujours servi (défaut `false`).
   */
  redatable: boolean;
  /**
   * D3 v2 (P4-174) — vrai pour une indisponibilité DÉCOUPÉE en semaines (mère de fermeture à ≥ 1
   * enfant, sans plan-bloc) : re-dater passe alors par un APERÇU des effets puis confirmation, pas
   * un PUT direct. PRÉDICAT UNIQUE côté serveur (`CalendarEntryRedatability::redateNeedsPreview`),
   * EXCLUSIF de `redatable`. Toujours servi (défaut `false`).
   */
  redateNeedsPreview: boolean;
  /** Fermetures (C3bis) — ce qu'un re-datage a retiré des plans de période ; servi seulement par ce geste. */
  removed?: { locks: number; reservations: number } | null;
}

/** D3 v2 — le VERDICT d'un effet du re-datage d'une mère découpée (le backend le calcule, le front l'affiche). */
export type RedateEffectKind = "keep" | "shift" | "absorb" | "vanish" | "birth" | "holiday_takes_over";

/** Une ligne de l'aperçu : son `kind` (pour l'icône décorative) et son `label` français PRÊT À AFFICHER (aucune reformulation front). */
export interface RedateEffect {
  kind: RedateEffectKind;
  label: string;
}

/** L'aperçu servi par `POST /redate-preview` : les effets (ordre chronologique) + le `token` d'état que le PUT renverra. */
export interface RedatePreview {
  effects: RedateEffect[];
  token: string;
}

export type SchedulePlanType = "SEASON" | "CLOSURE" | "HOLIDAY";

/**
 * ADR-0002: le plan = LA RÉPONSE à un événement du calendrier. Un plan CLOSURE/HOLIDAY
 * naît avec le geste « ajuster cette période » (= la création du CalendarEntry), donc
 * il existe dès qu'une période existe — pas besoin d'attendre une génération.
 */
export interface SchedulePlan {
  id: string;
  type: SchedulePlanType;
  name: string;
  /** Sa fenêtre d'application (ADR-0002) — la SEULE clé de tri chronologique fiable :
   *  le nom porte une date en toutes lettres, que `localeCompare` ordonne « 10 août »
   *  avant « 3 août ». Déjà exposée par `SchedulePlanResource`. */
  startDate: string;
  calendarEntryId: string | null;
  chosenScheduleId: string | null;
  /**
   * PR2 « Modifier les dates d'une fermeture » — 4 champs SERVIS par SchedulePlanResource (rail #1283).
   * Optionnels : seul un plan CLOSURE les porte, le front les LIT (règle d'or), il ne décide RIEN.
   *  - `endDate`/`minEndDate` : la fin COURANTE et son PLANCHER servi (le passé et les segments figés
   *    ne reculent pas — « le passé ne bouge pas ») ;
   *  - `closureTitle` : l'intitulé de la FERMETURE (son identité) — nomme le geste et le dialogue ;
   *  - `windowEditable` : la fenêtre peut-elle être modifiée ? (prédicat UNIQUE côté serveur) ;
   *  - `windowLockedReason` : si non, la RAISON prête à afficher (génération en vol, saison archivée…).
   */
  endDate?: string;
  minEndDate?: string;
  closureTitle?: string;
  windowEditable?: boolean;
  windowLockedReason?: string | null;
  /**
   * Validation automatique d'un planning de période (7 jours après le début de sa période) — trois
   * champs CALCULÉS par le serveur (le front les affiche, il ne redérive rien). Optionnels comme les
   * champs de fenêtre ci-dessus : seul un plan de période en porte d'autres que leurs défauts.
   *  - `autoValidated` : marque « Validé automatiquement » (« Tous les plannings ») ;
   *  - `alert` : la carte d'alerte du radar, sinon null ;
   *  - `radarDismissed` : « J'ai vu » sur « commencée sans planning » — la période sort du radar.
   */
  autoValidated?: boolean;
  alert?: PlanAlert | null;
  radarDismissed?: boolean;
  /**
   * Chantier « bulle », PR 2 — CALCULÉ par le serveur, pour tout plan (saison comprise) : la structure du club a
   * changé pour ce planning, il est « à revoir » (faux pour une période terminée). Éteint par « J'ai vu »
   * ({@link markStructureSeen}) ou une version réussie née après.
   */
  structureChanged?: boolean;
}

export type PlanAlertKind = "auto_validated" | "started_without_plan";

export type PlanAlert = { kind: "auto_validated"; chosenVersionNumber: number; keptVersionCount: number } | { kind: "started_without_plan" };

/** « J'ai vu » : le club a vu l'alerte `kind` de ce planning de période (vaut pour tout le club). */
export const markPlanAlertSeen = (planId: string, kind: PlanAlertKind): Promise<{ id: string; alertSeenDate: string }> =>
  api.post(`schedule_plans/${planId}/alert-seen`, { json: { kind } }).json<{ id: string; alertSeenDate: string }>();

/** « J'ai vu » sur « La structure du club a changé » : n'éteint que cette marque (vaut pour tout le club). */
export const markStructureSeen = (planId: string): Promise<{ id: string }> =>
  api.post(`schedule_plans/${planId}/alert-seen`, { json: { kind: "structure_changed" } }).json<{ id: string }>();

/** Le plan d'une période. null si l'entrée n'en porte pas (cutoff/mutualisation — inv. 9). */
export const getSchedulePlanForEntry = async (calendarEntryId: string): Promise<SchedulePlan | null> => {
  const items = await collectionAll<SchedulePlan>("schedule_plans", { calendarEntryId });

  return items[0] ?? null;
};

/**
 * Tous les plans de la saison (tenant + saison résolus côté serveur). Le radar en
 * dérive, PAR PÉRIODE, sa « version active » = chosenScheduleId du plan (ADR-0002
 * lot D-b) — binaire : validé → on montre, non validé → on ajuste. Un seul appel
 * plutôt qu'un hook par entrée (règles des hooks dans la liste du radar).
 */
export const getAllSchedulePlans = async (): Promise<SchedulePlan[]> => collectionAll<SchedulePlan>("schedule_plans");

/**
 * LE GESTE « Adapter » (ADR-0002 amendé 2026-07-24) : le plan d'une période
 * closure/holiday naît de ce POST — plus jamais de la création de l'entrée.
 * Idempotent : la période a déjà son plan → il est rendu tel quel (201).
 */
export const createSchedulePlan = async (calendarEntryId: string): Promise<SchedulePlan> => {
  try {
    return await api.post("schedule_plans", { json: { calendarEntryId } }).json<SchedulePlan>();
  } catch (error) {
    const conflict = asWindowAlreadyPlanned(error);
    if (null !== conflict) {
      throw conflict;
    }
    throw error;
  }
};

export interface SchoolHoliday {
  id: string;
  label: string;
  holidayType: string;
  startDate: string;
  endDate: string;
  schoolYear: string;
}

export interface SchoolHolidaysResponse {
  zone: string | null;
  items: SchoolHoliday[];
}

/** Single-day entry (unlike school holidays there is no start/end range). */
export interface PublicHoliday {
  id: string;
  date: string;
  label: string;
  national: boolean;
}

export interface PublicHolidaysResponse {
  zone: string | null;
  items: PublicHoliday[];
}

export interface EntryConflict {
  slotTemplateId: string;
  teamId: string;
  venueId: string;
  dayOfWeek: number;
  startTime: string;
  endTime: string;
  dates: string[];
}

/**
 * Une FERMETURE de gymnase déclarée sur la fenêtre de l'entrée (P2-22 PR 1, backend).
 * `weekdays` = jours ISO fermés (1 = lundi … 7 = dimanche) ∩ fenêtre de l'entrée, calculés
 * SERVEUR avec la même sémantique que le retrait des créneaux du payload solveur — le front
 * les LIT (régime 1), il ne dérive rien. Servie sur TOUTES les sorties du endpoint, même
 * `seasonPlanChosen=false`.
 */
export interface Closure {
  constraintId: string;
  venueId: string;
  title: string;
  startDate: string;
  endDate: string;
  weekdays: number[];
}

export interface EntryConflictsResponse {
  entryId: string;
  venueIds: string[];
  conflicts: EntryConflict[];
  /** Fermetures de gymnase déclarées sur la fenêtre (toujours servies, indépendantes de `seasonPlanChosen`). */
  closures: Closure[];
  /**
   * P2-37 D6 — les gymnases ENTIÈREMENT fermés sur la fenêtre : indisponibilité TOTALE
   * (toutes les dates fermées, relais de fermetures compris). DÉRIVÉE côté SERVEUR (jamais
   * stockée) — le front la LIT, il ne redérive PAS le calcul « toutes les dates fermées »
   * (règle d'or : `.claude/rules/frontend.md`). Servie sur TOUTES les sorties qui portent
   * `closures`, indépendante de `seasonPlanChosen`.
   */
  fullyClosedVenueIds: string[];
  /**
   * Indispo INFORMATIVE (décision fondateur 2026-08-18) — l'ÉTAT EFFECTIF jour par jour, AVEC
   * provenance : `{ venueId → { jour ISO "1".."7" → "manual" | "default-incident" } }`. Seuls les
   * jours EFFECTIVEMENT fermés y figurent (`manual` = décoché à la main ; `default-incident` =
   * hérité de l'indisponibilité déclarée). Composé SERVEUR (`PlanVenueClosures`) — le front le LIT,
   * il ne recompose JAMAIS incident × masque (règle d'or, `.claude/rules/frontend.md`).
   * Un gymnase DÉSACTIVÉ en est absent (il rejoint `disabledVenueIds`). Vide sans plan de période.
   */
  effectiveClosedWeekdays: Record<string, Record<string, "manual" | "default-incident">>;
  /** Les gymnases DÉSACTIVÉS pour la période (mode DISABLED), calculés SERVEUR. Vide sans plan. */
  disabledVenueIds: string[];
  /**
   * Le plan de la saison pointe-t-il une version ? Sinon la saison n'a PAS de
   * calendrier et le radar n'a rien pu comparer : `conflicts: []` veut alors dire
   * « je ne sais pas », pas « aucun impact ». Sans ce drapeau les deux se lisent
   * pareil, et le gestionnaire conclut que sa fermeture de gymnase ne gêne personne.
   */
  seasonPlanChosen: boolean;
}

export interface CreateEventPayload {
  title: string;
  startDate: string;
  endDate: string;
  isDisruptive: boolean;
}

export interface CreateClosurePayload {
  title: string;
  startDate: string;
  endDate: string;
  venueId: string;
}

export interface CreateCutoffPayload {
  title: string;
  startDate: string;
  endDate: string;
}

/** Calendar entries overlapping the [from, to] window. Paginated endpoint → page through it. */
export const getCalendarEntries = (from: string, to: string): Promise<CalendarEntry[]> =>
  collectionAll<CalendarEntry>("calendar_entries", { from, to });

export const getCalendarEntry = (id: string): Promise<CalendarEntry> => api.get(`calendar_entries/${id}`).json();

export const createCalendarEntry = (json: Record<string, unknown>): Promise<CalendarEntry> =>
  api.post("calendar_entries", { json }).json();

/** 204 sans corps : jamais de `.json()` (ky lèverait sur `JSON.parse('')` et un succès passerait pour un échec). */
export const deleteCalendarEntry = (id: string, confirm?: string): Promise<void> =>
  api.delete(`calendar_entries/${id}`, undefined === confirm || "" === confirm ? undefined : { searchParams: { confirm } }).then(() => undefined);

/**
 * Lot 6, PR 9 — ce que supprimer cette période emporte, annoncé par le serveur : le planning validé (le sien ou celui
 * d'une semaine) qui sera effacé. `strong` → la suppression exige `confirmToken` ({@link deleteCalendarEntry}).
 */
export const getCalendarEntryDeletionImpact = (id: string): Promise<DeletionImpact> => api.get(`calendar_entries/${id}/deletion-impact`).json();

/**
 * D3 v1 PR-2 — RE-DATER une racine fermeture à plan (PUT). Corps MINIMAL mais complet : le DTO
 * `CalendarEntryInput` porte `kind`/`title` en `NotBlank` (POST comme PUT), donc on renvoie les
 * valeurs SERVIES inchangées et seules les dates bougent (`periodType` renvoyé tel quel : le DTO l'exige pour une entrée `period`, et le gel ne refuse qu'un CHANGEMENT ; `schoolHolidayId` omis → le
 * processor ne les touche pas). Le serveur déplace le plan et les contraintes `venue_closed`
 * appariées, recale le titre s'il portait le suffixe « — du … au … », refuse en 409
 * `window_already_planned` une fenêtre déjà prise (traduit ici comme au geste « Adapter »), et
 * répond 422 (hors saison / fin avant début / cas gelés) — que l'appelant relaie au filet. Le front
 * ne recalcule aucune règle métier : `redatable` et ces codes disent tout.
 */
export const updateCalendarEntry = async (
  entry: CalendarEntry,
  dates: { startDate: string; endDate: string; previewToken?: string; confirmPinRemoval?: boolean },
): Promise<CalendarEntry> => {
  const json: Record<string, unknown> = { kind: entry.kind, periodType: entry.periodType, title: entry.title, startDate: dates.startDate, endDate: dates.endDate };
  if (undefined !== dates.previewToken) {
    json.previewToken = dates.previewToken; // D3 v2 : confirmer un aperçu de mère découpée
  }
  if (true === dates.confirmPinRemoval) {
    json.confirmPinRemoval = true; // fermetures E2a : l'annonce des retraits a été lue
  }
  try {
    return await api.put(`calendar_entries/${entry.id}`, { json }).json<CalendarEntry>();
  } catch (error) {
    const pins = asClosurePinsPreviewRequired(error);
    if (null !== pins) {
      throw pins;
    }
    const conflict = asWindowAlreadyPlanned(error);
    if (null !== conflict) {
      throw conflict;
    }
    // D3 v2 — seul un PUT PORTANT un jeton peut se le voir périmer (409) ; le re-datage « d'un
    // bloc » (v1, sans jeton) n'a pas ce cas, on ne réinterprète donc pas ses 409.
    if (undefined !== dates.previewToken) {
      const stale = asPreviewStale(error);
      if (null !== stale) {
        throw stale;
      }
    }
    throw error;
  }
};

/**
 * D3 v2 (P4-174) — l'APERÇU des effets du re-datage d'une mère découpée : lecture pure, rien n'est
 * écrit. Rend les `effects` (labels français prêts à afficher) et le `token` d'état que la
 * confirmation (PUT `previewToken`) renverra. 422 (fin avant début / hors saison / dates
 * mal formées / pas une mère découpée) part au filet de l'appelant tel quel.
 */
export const previewRedate = (id: string, dates: { startDate: string; endDate: string }): Promise<RedatePreview> =>
  api.post(`calendar_entries/${id}/redate-preview`, { json: dates }).json<RedatePreview>();

/**
 * D3 v2 — le PUT de confirmation a rejeté le jeton d'aperçu : la période a CHANGÉ depuis l'aperçu
 * (enfant ajouté/supprimé, version régénérée…) → 409 `ConflictHttpException`, message serveur dans
 * `detail`. Distinct du 409 `window_already_planned` (charge `code`/`entryId`, {@link WindowAlreadyPlannedError}).
 * Le geste redemande l'aperçu (mêmes dates) et laisse l'utilisateur re-confirmer.
 */
export class PreviewTokenStaleError extends Error {
  constructor(message: string) {
    super(message);
    this.name = "PreviewTokenStaleError";
  }
}

/**
 * Traduit un 409 d'aperçu périmé en {@link PreviewTokenStaleError} ; le 409 `window_already_planned`
 * (qui porte `code`) et tout autre échec → `null`. Lecture par `error.data` (ky 2.x, patron
 * `asWindowAlreadyPlanned`) ; le message vit dans `detail` (rendu API Platform d'une HttpException nue).
 */
export function asPreviewStale(error: unknown): PreviewTokenStaleError | null {
  if (error instanceof HTTPError && 409 === error.response.status) {
    const body = ((error as { data?: unknown }).data ?? {}) as { code?: string; detail?: string; error?: string; message?: string };
    if ("window_already_planned" === body.code) {
      return null;
    }
    const message = body.detail ?? body.error ?? body.message;
    if ("string" === typeof message && "" !== message) {
      return new PreviewTokenStaleError(message);
    }
  }

  return null;
}

export const getSchoolHolidays = (from?: string, to?: string): Promise<SchoolHolidaysResponse> =>
  api.get("school-holidays", from && to ? { searchParams: { from, to } } : undefined).json();

/** Explicit window: without from/to the backend needs an active season and 400s otherwise. */
export const getPublicHolidays = (from: string, to: string): Promise<PublicHolidaysResponse> =>
  api.get("public-holidays", { searchParams: { from, to } }).json();

export const getEntryConflicts = (entryId: string): Promise<EntryConflictsResponse> =>
  api.get(`calendar-entries/${entryId}/conflicts`).json();

/**
 * P2-38 (prévention) — UNE FENÊTRE déjà planifiée par un AUTRE plan de période, servie par le
 * backend pour que la modale d'ajustement cesse d'offrir une semaine dont la création serait
 * refusée en 409. Le `reason` est la PHRASE prête à afficher, composée SERVEUR (même foyer que le
 * refus 409) : le front l'affiche TELLE QUELLE, il n'en dérive ni n'en concatène aucune règle
 * métier (règle d'or, `.claude/rules/frontend.md`). `entryId` = l'entrée du planning en conflit,
 * pour le raccourci « Ouvrir le planning en place ».
 */
export interface PlannedWindow {
  entryId: string;
  title: string;
  startDate: string;
  endDate: string;
  label: string;
  reason: string;
}

/**
 * Les fenêtres déjà gouvernées par un AUTRE plan de période sur [start, end]. Deux chemins d'appel
 * (le backend en exige exactement un) : `entryId` quand la mère est matérialisée, `seasonId` quand
 * la mère n'existe pas encore (chemin pending). Rend directement le tableau `windows` (trié par date
 * côté serveur).
 */
export const getPlannedWindows = async (params: { start: string; end: string; entryId?: string; seasonId?: string }): Promise<PlannedWindow[]> => {
  const searchParams: Record<string, string> = { start: params.start, end: params.end };
  if (undefined !== params.entryId) {
    searchParams.entryId = params.entryId;
  }
  if (undefined !== params.seasonId) {
    searchParams.seasonId = params.seasonId;
  }
  const response = await api.get("planned-windows", { searchParams }).json<{ windows: PlannedWindow[] }>();

  return response.windows;
};

/**
 * PR2 — un effet SERVI de l'aperçu de prolongation/raccourcissement d'une fermeture. `kind` pilote
 * l'icône + la variante de pastille (PRÉSENTATION, cf. `matches/lib/diagnostic.ts`), `startDate`/
 * `endDate` la fenêtre de la ligne, `label` la phrase française PRÊTE À AFFICHER (aucune reformulation
 * front — règle d'or). Les kinds connus aujourd'hui ; un kind inconnu retombe sur une présentation neutre.
 */
export type ClosureWindowEffectKind = "convert" | "birth_copy" | "holiday_pause" | "shift" | "regenerate";

export interface ClosureWindowEffect {
  kind: ClosureWindowEffectKind;
  startDate: string;
  endDate: string;
  label: string;
}

/**
 * L'aperçu SERVI par `POST /schedule_plans/{id}/window-preview` (lecture pure). `summary` = la phrase
 * de synthèse annoncée dans la région live ; `effects` = les lignes (ordre chronologique serveur, non
 * re-trié côté front) ;
 * `token` = l'état que l'apply renverra (recalculé sous verrous côté serveur → 409 s'il a péri).
 */
export interface ClosureWindowPreview {
  token: string;
  summary: string;
  effects: ClosureWindowEffect[];
  /** Fermetures de gymnase (C3bis) — ce que confirmer retirerait des plans qui gouvernent les jours nouveaux. */
  pinRemoval?: PinRemoval | null;
}

/**
 * PR2 — APERÇU des effets de la nouvelle fenêtre d'une fermeture (lecture pure, rien n'est écrit). Le
 * 422 (hors saison / fin sous le plancher / dates mal formées) est NORMALISÉ en `Error(message serveur)`
 * : le dialogue affiche `error.message` dans sa région live (il ne passe pas par errorMessage lui-même,
 * pour qu'un message serveur déjà francisé arrive tel quel).
 */
export const previewClosureWindow = async (planId: string, dates: { startDate: string; endDate: string }): Promise<ClosureWindowPreview> => {
  try {
    return await api.post(`schedule_plans/${planId}/window-preview`, { json: dates }).json<ClosureWindowPreview>();
  } catch (error) {
    throw new Error(await errorMessage(error), { cause: error });
  }
};

/**
 * PR2 — APPLIQUE la nouvelle fenêtre (jeton d'aperçu obligatoire). Deux 409 TYPÉS, relayés au dialogue
 * qui les affiche lui-même (jamais un toast) : jeton périmé ({@link PreviewTokenStaleError}, re-aperçu
 * + confirmation manuelle) et chevauchement ({@link WindowAlreadyPlannedError}, « Ouvrir le planning en
 * place »). Tout autre échec remonte tel quel (le hook `useApplyClosureWindow` toaste le transport).
 */
export const applyClosureWindow = async (planId: string, dates: { startDate: string; endDate: string; previewToken: string }): Promise<SchedulePlan & { removed?: ClosureRemoved | null }> => {
  try {
    return await api.post(`schedule_plans/${planId}/window`, { json: dates }).json<SchedulePlan & { removed?: ClosureRemoved | null }>();
  } catch (error) {
    const conflict = asWindowAlreadyPlanned(error);
    if (null !== conflict) {
      throw conflict;
    }
    const stale = asPreviewStale(error);
    if (null !== stale) {
      throw stale;
    }
    throw error;
  }
};

/**
 * Fermetures de gymnase (C3/C5) — un plan de période qui GOUVERNE les dates fermées (jamais le
 * socle), tel que le serveur le calcule : ses séances au gymnase fermé, ce que l'enregistrement de la
 * fermeture retirerait (`toRemove`, même calcul que le retrait), et s'il a été régénéré sans le gymnase.
 */
export interface ClosureGoverningPlan {
  entryId: string;
  title: string;
  startDate: string;
  endDate: string;
  chosenScheduleId: string | null;
  loadedScheduleId: string | null;
  hasVersions: boolean;
  sessions: { teamId: string; teamName: string; date: string; venueId: string }[];
  toRemove: { locks: number; reservations: { teamId: string | null; teamName: string; dayOfWeek: number }[] };
  regeneratedWithout: boolean;
  /** Les jours ISO où le socle avait une séance à ce gymnase et que la version régénérée n'a plus (servis). */
  regeneratedWithoutWeekdays?: number[];
}

/** Ce qu'une fermeture touche — l'aperçu AVANT « Enregistrer » et l'impact APRÈS disent le même chiffre. */
export interface ClosureImpact {
  venueIds: string[];
  startDate: string;
  endDate: string;
  seasonPlanChosen: boolean;
  teams: { teamId: string; teamName: string; tierLabel: string; tierWeight: number; occurrences: number }[];
  trainingOccurrences: number;
  trainingSlotCount: number;
  matchesToMove: { fixtureId: string; teamId: string; teamName: string; opponentLabel: string; matchDate: string; kickoffTime: string | null }[];
  governingPlans: ClosureGoverningPlan[];
  fullyGoverned: boolean;
  closedSessions: { constraintId: string; venueId: string; venueName: string; closureTitle: string; date: string; teamId: string; teamName: string }[];
  /** Impact d'une fermeture ENREGISTRÉE : sa déclaration a-t-elle réellement retiré des épingles ? */
  removedAtDeclaration?: boolean;
}

export interface ClosureImpactParams {
  venueId: string;
  startDate: string;
  endDate: string;
}

/** Ce que l'enregistrement d'une fermeture a retiré (verrous, réservations). */
export interface ClosureRemoved {
  locks: number;
  reservations: number;
}

export const getClosureImpactPreview = (params: ClosureImpactParams): Promise<ClosureImpact> =>
  api.get("venue-closure-impact", { searchParams: { venueId: params.venueId, startDate: params.startDate, endDate: params.endDate } }).json<ClosureImpact>();

export const getEntryImpact = (entryId: string): Promise<ClosureImpact> => api.get(`calendar-entries/${entryId}/impact`).json<ClosureImpact>();

/**
 * Fermetures de gymnase (« Enregistrer vaut geste », E2a) — l'ANNONCE détaillée de ce qu'un re-datage
 * ou un élargissement retirerait : le gymnase fermé, et chaque plan touché avec ses nombres. Servie
 * par le 409 `closure_pins_preview_required` du re-datage et par l'aperçu du rail `/window`.
 */
export interface PinRemoval {
  venueName: string;
  plans: { entryId: string; title: string; locks: number; reservations: { teamId: string | null; teamName: string; dayOfWeek: number }[] }[];
}

/** Le re-datage retirerait des épingles : l'écran affiche l'annonce, puis confirme (`confirmPinRemoval`). */
export class ClosurePinsPreviewRequiredError extends Error {
  readonly pinRemoval: PinRemoval;

  constructor(message: string, pinRemoval: PinRemoval) {
    super(message);
    this.name = "ClosurePinsPreviewRequiredError";
    this.pinRemoval = pinRemoval;
  }
}

/** Traduit le 409 `closure_pins_preview_required` en {@link ClosurePinsPreviewRequiredError} ; tout autre échec → `null`. */
export function asClosurePinsPreviewRequired(error: unknown): ClosurePinsPreviewRequiredError | null {
  if (error instanceof HTTPError && 409 === error.response.status) {
    const body = ((error as { data?: unknown }).data ?? {}) as { code?: string; error?: string; pinRemoval?: PinRemoval };
    if ("closure_pins_preview_required" === body.code && undefined !== body.pinRemoval) {
      return new ClosurePinsPreviewRequiredError(body.error ?? "", body.pinRemoval);
    }
  }

  return null;
}
