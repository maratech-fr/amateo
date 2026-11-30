import { HTTPError } from "ky";

import { api } from "@/shared/api/client";
import { collection, collectionAll } from "@/shared/api/collection";
import type { DeletionImpact } from "@/shared/api/deletionImpact";
import type { CoachGender } from "@/shared/lib/coachWording";
import type { ToReplaceEntry } from "@/features/planning/lib/toReplaceReason";
import { sortByName } from "@/shared/lib/nameOrder";
import type { ActiveRuleIntensity, RuleIntensity } from "@/shared/lib/ruleIntensity";
// P4-148 — `Gender`/`TeamLevel` (l'identité FFBB d'une équipe) sont descendus dans shared/lib/ ;
// on les ré-exporte ici pour ne pas casser les ~consommateurs qui les lisent depuis ce module.
import type { Gender, TeamLevel } from "@/shared/lib/teamIdentity";

export type { Gender, TeamLevel };

export interface Team {
  id: string;
  name: string;
  sportCategoryId: string;
  priorityTierId: number;
  tierOrder: number;
  gender: Gender | null;
  level: TeamLevel | null;
  sessionsPerWeek: number;
  isActive: boolean;
  /** Séances max le même jour pour cette équipe (1 à 4, 1 par défaut) — valeur de SAISON, lue par
   *  le Récap, les gestes et le système. En période, la surcharge du plan peut la remplacer. */
  maxSessionsPerDay: number;
  /** Équipe « en entente (CTC) » — repère visuel interne, aucun effet moteur (exposé par TeamResource). */
  isCtc?: boolean;
  /** Le/les partenaire(s) de l'entente, texte libre opaque ; null hors entente. */
  ctcPartner?: string | null;
  /**
   * L'équipe joue déjà en compétition — vrai dès qu'elle porte AU MOINS UN match, quel
   * qu'en soit le statut : la correspondance faite par l'import FBI suffit, la
   * fédération la connaît. Donc ni suppression ni changement de niveau. Son nom, son
   * rang, son `isActive` et ses créneaux restent libres.
   *
   * Vient du serveur — celui-là même qui refuse ces écritures. Le recalculer ici
   * ferait un second endroit qui répond « engagée ? », et il finirait par répondre
   * autre chose que le serveur : l'écran offrirait un geste toujours refusé.
   */
  isEngaged?: boolean;
}

export interface SportCategory {
  id: string;
  name: string;
  sortOrder: number;
}

export interface PriorityTier {
  id: number;
  label: string;
  name: string;
  color: string | null;
}

export interface TeamPayload {
  name: string;
  sportCategoryId?: string;
  priorityTierId?: number;
  tierOrder?: number;
  gender?: Gender | null;
  level?: TeamLevel | null;
  sessionsPerWeek?: number;
  maxSessionsPerDay?: number;
  isActive?: boolean;
  isCtc?: boolean;
  ctcPartner?: string | null;
}

export const listTeams = (): Promise<Team[]> => collectionAll<Team>("teams");
export const listSportCategories = (): Promise<SportCategory[]> => collection<SportCategory>("sport_categories");
export const listPriorityTiers = (): Promise<PriorityTier[]> => collection<PriorityTier>("priority_tiers");

export const createTeam = (body: TeamPayload): Promise<Team> => api.post("teams", { json: body }).json();
export const updateTeam = (id: string, body: TeamPayload): Promise<Team> => api.put(`teams/${id}`, { json: body }).json();
/** Bulk reorder in one transaction (atomic) — avoids N concurrent PUTs racing on the optimistic-lock version. */
export const reorderTeams = (items: { id: string; priorityTierId: number; tierOrder: number }[]): Promise<unknown> =>
  api.post("teams/reorder", { json: { items } }).json();
export const deleteTeam = (id: string, confirm?: string): Promise<void> => api.delete(`teams/${id}`, confirmOption(confirm)).then(() => undefined);

// --- FFBB team import (P3-7) : deposit an FBI export, pick the lines, import them ---

/**
 * Une ligne du fichier analysé (dry-run). `row` = numéro de ligne Excel (renvoyé tel quel
 * par le serveur, ce qu'attend l'import). `alreadyPresent` = nom déjà présent (club+saison,
 * casse-insensible) OU doublon plus haut dans le fichier — la modale la décoche par défaut
 * pour éviter le doublon, sans l'interdire. Miroir de `FfbbExcelImporter::analyze`.
 */
export interface TeamImportRow {
  row: number;
  name: string;
  category: string;
  number: string;
  alreadyPresent: boolean;
  /** Rang suggéré par le serveur (par catégorie + numéro), pré-remplissant la colonne Rang (#4). */
  suggestedTierId: number;
  /** Genre lu dans le nom par le serveur (`null` si aucun motif clair) — jamais MIXTE en auto (#4). */
  suggestedGender: Gender | null;
  /** Entente (CTC) suggérée par le serveur (« CTC »/« ENTENTE » dans le libellé) — pré-coche la case, décochable (chantier D). */
  suggestedCtc: boolean;
}

/** Le rang + le genre + l'entente édités dans l'aperçu, envoyés pour chaque ligne COCHÉE (#4, chantier D). */
export interface TeamImportOverride {
  row: number;
  tierId: number;
  gender: Gender | null;
  /** Entente (CTC) — jamais d'office : vaut la case de l'aperçu (pré-cochée depuis `suggestedCtc`, décochable). */
  ctc: boolean;
}

/** Le résultat du dry-run : les lignes, les erreurs par ligne, le total lu. */
export interface TeamImportAnalysis {
  rows: TeamImportRow[];
  errors: string[];
  total: number;
}

/** Le rapport de l'import : combien créées, combien ignorées (déjà présentes), erreurs. */
export interface TeamImportResult {
  message: string;
  created: number;
  skipped: number;
  errors: string[];
}

/**
 * Dry-run : dépose l'export FBI et rend la table des équipes qu'il contient. `seasonId`
 * DOIT égaler la saison résolue (`X-Season-Id`, posé par le client) — sinon 422 côté
 * serveur. Refus (400/403/404/409/413/422/429) affichés tels quels via `errorMessage`.
 */
export const analyzeTeamsImport = (clubId: string, seasonId: string, file: File): Promise<TeamImportAnalysis> => {
  const form = new FormData();
  form.append("file", file);
  form.append("seasonId", seasonId);
  return api.post(`clubs/${clubId}/import-teams/analyze`, { body: form }).json<TeamImportAnalysis>();
};

/**
 * Import : le MÊME fichier + `seasonId` + la liste des numéros de ligne cochés (`rows`,
 * JSON — la modale l'envoie TOUJOURS, patron du champ « mappings »/« rows » de l'import
 * rencontres) + un `overrides` par ligne cochée (rang + genre édités dans l'aperçu, #4).
 * Les équipes naissent 2 séances · niveau vide ; rang + genre viennent de l'override
 * (défaut serveur sinon : rang D, genre vide).
 */
export const importTeams = (clubId: string, seasonId: string, file: File, rows: number[], overrides: TeamImportOverride[]): Promise<TeamImportResult> => {
  const form = new FormData();
  form.append("file", file);
  form.append("seasonId", seasonId);
  form.append("rows", JSON.stringify(rows));
  form.append("overrides", JSON.stringify(overrides));
  return api.post(`clubs/${clubId}/import-teams`, { body: form }).json<TeamImportResult>();
};

// --- Venues + availability slots (W2) ---

export interface Venue {
  id: string;
  name: string;
  color: string | null;
  canSplit: boolean;
  isActive: boolean;
  /** Numéro fédéral FFBB (ancre P2-20/P2-21) — null pour un gymnase saisi à la main. */
  externalRef?: string | null;
  /** P2-53 RMM-8 — adresse saisie (géocodée en lat/long via GET /api/geocode). null tant que non renseignée. */
  address?: string | null;
  /** GPS posé par une salle FFBB (P2-20) OU par le géocodage d'une adresse (P2-53). Chaînes numériques. */
  latitude?: string | null;
  longitude?: string | null;
}

export interface VenueTrainingSlot {
  id: string;
  venueId: string;
  dayOfWeek: number;
  startTime: string;
  durationMinutes: number;
  capacity: number;
  /** P2-17 — libellé d'un créneau mutualisé (« CEC3 »), ≤ 40 ; null/absent quand il n'en porte pas.
   *  Le backend le trim, normalise vide→null et le refuse (422) sur une capacité < 2. Esthétique. */
  groupLabel?: string | null;
  /** null = créneau de SAISON ; set = créneau de la grille que ce plan de période possède (#8). */
  schedulePlanId?: string | null;
}

export interface VenuePayload {
  name: string;
  color?: string | null;
  canSplit?: boolean;
  isActive?: boolean;
  // Ancrage FFBB (P2-20) : posés quand le gymnase est créé depuis une
  // suggestion de salle — numéro fédéral + GPS, colonnes déjà en base.
  externalRef?: string | null;
  latitude?: string | null;
  longitude?: string | null;
  /** P2-53 RMM-8 — adresse saisie, posée par le géocodage de `VenuesStep`. null = inchangée (PUT partiel). */
  address?: string | null;
  /**
   * v2 cohérence canSplit — confirme une transition « terrain divisible » true→false alors que
   * des créneaux du gymnase accueillent 2 équipes ou plus. Sans elle, le backend refuse (422) ;
   * avec elle, il ramène ces créneaux à 1 et vide leurs réservations. Posée par la modale de
   * confirmation de `VenuesStep` uniquement.
   */
  confirmSplitCascade?: boolean;
}

/** Une salle FFBB de la commune (P2-20) — mapping serveur, jamais le hit brut. */
export interface FfbbSalle {
  name: string;
  address: string | null;
  city: string | null;
  postalCode: string | null;
  externalRef: string | null;
  latitude: string | null;
  longitude: string | null;
}

/** Les salles FFBB d'un CP (management). Sans CP exploitable : liste vide, pas d'erreur. */
export const listFfbbSalles = (postalCode: string): Promise<{ postalCode: string | null; salles: FfbbSalle[] }> =>
  api.get("ffbb/salles", { searchParams: { postalCode } }).json();

/** Les salles PROCHES du club, triées par distance (P2-21 lot D). radius null = auto-élargi 3→20 km. */
export const listFfbbSallesProches = (radiusKm: number | null): Promise<{ radiusKm: number | null; salles: FfbbSalle[] }> =>
  api.get("ffbb/salles-proches", null === radiusKm ? undefined : { searchParams: { radius: radiusKm } }).json();

/**
 * Retour Rillieux #20 — recherche d'une salle par son NOM dans TOUTE la FFBB (route `?q=`,
 * seuil 3 caractères côté serveur). Même forme de réponse que `listFfbbSalles` (`{ postalCode,
 * salles }`, `postalCode` toujours null par nom) ; best-effort comme les autres voies FFBB.
 */
export const listFfbbSallesByName = (name: string): Promise<{ postalCode: string | null; salles: FfbbSalle[] }> =>
  api.get("ffbb/salles", { searchParams: { q: name } }).json();

export interface SlotPayload {
  venueId: string;
  dayOfWeek: number;
  startTime: string;
  durationMinutes: number;
  capacity: number;
  /** P2-17 — libellé de groupe envoyé tel quel (le backend trim/normalise vide→null) ; null pour
   *  l'effacer. L'éditeur ne l'envoie non nul que si la capacité effective est ≥ 2 (aligné 422). */
  groupLabel?: string | null;
  /** Period-editable structure: set to scope the slot to a PLAN (gym lent for the window). */
  schedulePlanId?: string | null;
}

/**
 * Une alerte de cohérence de position (verdict SERVEUR, best-effort) : un gymnase rattaché à une
 * salle FFBB dont le point enregistré paraît incohérent avec l'adresse fédérale. Le front l'AFFICHE
 * (bandeau + pastille), il ne recalcule RIEN — la règle vit une seule fois, côté backend.
 */
export interface VenueGeoAlert {
  venueId: string;
  /** OTHER_STREET : le point tombe dans une autre rue ; FAR_FROM_ADDRESS : trop loin de l'adresse. */
  reason: "OTHER_STREET" | "FAR_FROM_ADDRESS";
  /** L'adresse fédérale de la salle (pour l'afficher au gestionnaire). */
  ffbbAddress: string;
  /** OTHER_STREET : la rue où tombe réellement le point (reverse) ; null sinon. */
  pointStreet: string | null;
  /** FAR_FROM_ADDRESS : la distance en mètres au point exact de l'adresse ; null sinon. */
  distanceM: number | null;
}

/** Les gymnases du club+saison dont la position paraît incohérente (tableau vide = rien à signaler). */
export const geoCheckVenues = (): Promise<VenueGeoAlert[]> => api.get("venues/geo-check").json<VenueGeoAlert[]>();

export const listVenues = async (): Promise<Venue[]> => sortByName(await collectionAll<Venue>("venues"));
export const listVenueSlots = (): Promise<VenueTrainingSlot[]> => collectionAll<VenueTrainingSlot>("venue_training_slots");
/** #8 — la grille que la période POSSÈDE (copie du modèle de saison, plus rien d'additif). */
export const listPeriodSlots = (schedulePlanId: string): Promise<VenueTrainingSlot[]> => collectionAll<VenueTrainingSlot>("venue_training_slots", { schedulePlanId });
export const createVenue = (body: VenuePayload): Promise<Venue> => api.post("venues", { json: { source: "manual", ...body } }).json();
export const updateVenue = (id: string, body: VenuePayload): Promise<Venue> => api.put(`venues/${id}`, { json: { source: "manual", ...body } }).json();
export const deleteVenue = (id: string, confirm?: string): Promise<void> => api.delete(`venues/${id}`, confirmOption(confirm)).then(() => undefined);

/**
 * Les entités qu'une suppression peut viser. Le TYPE de l'impact (`DeletionImpact`)
 * vit dans `@/shared/api/deletionImpact` (P4-123) ; le geste reste ici.
 */
export type DeletableKind = "venue" | "team" | "coach" | "slot";

/**
 * Lot 6, PR 2 — le jeton de l'annonce vue (`DeletionImpact.confirmToken`), que le serveur exige pour une suppression
 * forte d'équipe, de gymnase ou de coach (`?confirm=`). Absent, la suppression part sans lui.
 */
function confirmOption(confirm: string | undefined): { searchParams: { confirm: string } } | undefined {
  return undefined === confirm || "" === confirm ? undefined : { searchParams: { confirm } };
}

const DELETION_IMPACT_PATH: Record<DeletableKind, string> = { venue: "venues", team: "teams", coach: "coaches", slot: "venue_training_slots" };

export const fetchDeletionImpact = (kind: DeletableKind, id: string): Promise<DeletionImpact> =>
  api.get(`${DELETION_IMPACT_PATH[kind]}/${id}/deletion-impact`).json<DeletionImpact>();

export const createSlot = (body: SlotPayload): Promise<VenueTrainingSlot> => api.post("venue_training_slots", { json: body }).json();
export const updateSlot = (id: string, body: SlotPayload): Promise<VenueTrainingSlot> => api.put(`venue_training_slots/${id}`, { json: body }).json();
export const deleteSlot = (id: string): Promise<void> => api.delete(`venue_training_slots/${id}`).then(() => undefined);

/**
 * Une OCCUPATION de gymnase : un moment où le gymnase n'est pas au club (« École », mardi
 * 14:00-16:15), défini comme un créneau. Information seulement : elle ne change rien au planning.
 * `schedulePlanId` null = grille de saison ; posé = la grille de ce plan de période.
 */
export interface VenueOccupancy {
  id: string;
  version: number;
  venueId: string;
  dayOfWeek: number;
  startTime: string;
  durationMinutes: number;
  label: string;
  schedulePlanId: string | null;
}

export interface VenueOccupancyPayload {
  venueId: string;
  dayOfWeek: number;
  startTime: string;
  durationMinutes: number;
  label: string;
  /** Posé à la création seulement : une occupation ne change jamais de couche. */
  schedulePlanId?: string | null;
}

/** Les occupations d'une couche : la saison sans argument, sinon la grille de ce plan de période. */
export const listVenueOccupancies = (schedulePlanId?: string): Promise<VenueOccupancy[]> =>
  collectionAll<VenueOccupancy>("venue_occupancies", undefined === schedulePlanId ? undefined : { schedulePlanId });
export const createVenueOccupancy = (body: VenueOccupancyPayload): Promise<VenueOccupancy> => api.post("venue_occupancies", { json: body }).json();
export const updateVenueOccupancy = (id: string, body: VenueOccupancyPayload): Promise<VenueOccupancy> => api.put(`venue_occupancies/${id}`, { json: body }).json();
export const deleteVenueOccupancy = (id: string): Promise<void> => api.delete(`venue_occupancies/${id}`).then(() => undefined);

/**
 * #8 — le MODE d'un gymnase POUR une période. Réglage SPARSE : pas de ligne = « hériter »,
 * le défaut. Seuls les deux écarts sont stockés.
 *
 * `DISABLED` : le gymnase ne sert pas cette période — sa grille est CONSERVÉE (on la voit
 * à l'écran, elle sort juste du payload envoyé au solveur), pour que réactiver ne coûte
 * jamais la saisie déjà faite.
 * `BLANK` : on repart d'une grille vierge — destructif, à confirmer.
 */
export type VenuePeriodMode = "DISABLED" | "BLANK";
/** Le masque manuel tri-état d'un jour : OPEN (rouvert) / CLOSED (fermé). L'absence = « hériter ». */
export type VenueDayState = "OPEN" | "CLOSED";
/** Masque manuel SPARSE : jour ISO (1..7) → OPEN|CLOSED. Clés string en JSON. */
export type VenueDayMask = Record<string, VenueDayState>;

export interface VenuePeriodOverride {
  id: string;
  schedulePlanId: string;
  venueId: string;
  /**
   * FACULTATIF (indispo informative, 2026-08-18) : une ligne peut n'exister que pour son masque.
   * null = pas de mode (hériter), le défaut étant matérialisé par l'ABSENCE de ligne (DELETE).
   */
  mode: VenuePeriodMode | null;
  /** Masque manuel jour ISO → OPEN|CLOSED (ou null). Le front le LIT ; la composition vit serveur. */
  dayOverrides: VenueDayMask | null;
}

/** Corps d'écriture d'un réglage (mode ET/OU masque — au moins l'un, garde serveur). */
export interface VenuePeriodOverridePayload {
  schedulePlanId: string;
  venueId: string;
  mode?: VenuePeriodMode | null;
  dayOverrides?: VenueDayMask | null;
}

export const listVenuePeriodOverrides = (schedulePlanId: string): Promise<VenuePeriodOverride[]> =>
  collectionAll<VenuePeriodOverride>("venue_period_overrides", { schedulePlanId });
export const createVenuePeriodOverride = (body: VenuePeriodOverridePayload): Promise<VenuePeriodOverride> =>
  api.post("venue_period_overrides", { json: body }).json();
export const updateVenuePeriodOverride = (id: string, body: VenuePeriodOverridePayload): Promise<VenuePeriodOverride> =>
  api.put(`venue_period_overrides/${id}`, { json: body }).json();
/** Retirer la ligne = revenir au défaut « hériter ». Depuis VIERGE, cela reprend la grille
 *  de saison ; depuis DÉSACTIVÉ, cela réactive SANS toucher à la grille (revue #8 round 4). */
export const deleteVenuePeriodOverride = (id: string): Promise<void> =>
  api.delete(`venue_period_overrides/${id}`).then(() => undefined);
/** Action atomique : vider puis recopier le modèle de saison pour CE gymnase. Destructif. */
export const resetVenuePeriodGrid = (schedulePlanId: string, venueId: string): Promise<unknown> =>
  api.post("venue_period_overrides/reset-grid", { json: { schedulePlanId, venueId } }).json();
/** Action atomique : vider la grille de CE gymnase. Destructif, idempotent (vider une
 *  grille déjà vide ne fait rien) — jamais un PUT de mode BLANK, qui serait un no-op. */
export const clearVenuePeriodGrid = (schedulePlanId: string, venueId: string): Promise<unknown> =>
  api.post("venue_period_overrides/clear-grid", { json: { schedulePlanId, venueId } }).json();

/**
 * Period-editable structure: a sparse per-(plan, team) override — off for the period, or a
 * different session count. Ancré au PLAN (ADR-0002 inv. 5), pas au déclencheur calendrier :
 * c'est ce qui permettra à 2 semaines de vacances (2 plans) de porter 2 jeux de réglages.
 */
export interface TeamPeriodOverride {
  id: string;
  schedulePlanId: string;
  teamId: string;
  isActive: boolean;
  sessionsPerWeek: number | null;
  /** Séances max par jour pour cette période ; `null` = la valeur de saison de l'équipe. */
  maxSessionsPerDay: number | null;
  /** Lot 9 — origine d'un override posé par un geste nommé (`mutualisation` = équipe activée par la
   *  mutualisation d'une case) ; `null` pour un réglage ordinaire du wizard. Le planning l'AFFICHE. */
  source: string | null;
}

export interface TeamPeriodOverridePayload {
  schedulePlanId: string;
  teamId: string;
  isActive: boolean;
  sessionsPerWeek?: number | null;
  maxSessionsPerDay?: number | null;
}

export const listTeamPeriodOverrides = (schedulePlanId: string): Promise<TeamPeriodOverride[]> => collectionAll<TeamPeriodOverride>("team_period_overrides", { schedulePlanId });
export const createTeamPeriodOverride = (body: TeamPeriodOverridePayload): Promise<TeamPeriodOverride> => api.post("team_period_overrides", { json: body }).json();
export const updateTeamPeriodOverride = (id: string, body: TeamPeriodOverridePayload): Promise<TeamPeriodOverride> => api.put(`team_period_overrides/${id}`, { json: body }).json();
export const deleteTeamPeriodOverride = (id: string): Promise<void> => api.delete(`team_period_overrides/${id}`).then(() => undefined);

/**
 * La copie d'une règle dans un plan de période (chantier « bulle », PR 3b) : prise à la naissance de la période, avec
 * sa coche. `id` = la copie ; `constraintId` = l'identifiant émis au moteur, celui de la règle d'origine. Une ligne par
 * copie du plan ; seule la coche se publie (`PUT`).
 */
export type PeriodConstraintOverride = {
  id: string;
  schedulePlanId: string;
  constraintId: string;
  isActive: boolean;
} & Pick<Constraint, "name" | "scope" | "scopeTargetId" | "family" | "ruleType" | "config">;

export interface PeriodConstraintOverridePayload {
  isActive: boolean;
}

export const listConstraintPeriodOverrides = (schedulePlanId: string): Promise<PeriodConstraintOverride[]> => collectionAll<PeriodConstraintOverride>("constraint_period_overrides", { schedulePlanId });
export const updateConstraintPeriodOverride = (id: string, body: PeriodConstraintOverridePayload): Promise<PeriodConstraintOverride> => api.put(`constraint_period_overrides/${id}`, { json: body }).json();

/**
 * A persistent HARD pin (base plan or a period overlay). Server-backed. Lot 4bis — une réservation
 * cible SOIT une équipe (`teamId`), SOIT un créneau LIBRE nommé (`label`, `teamId` null). Le front
 * n'invente pas la règle : un créneau libre retire une place à sa case, le backend l'honore.
 */
export interface Reservation {
  id: string;
  schedulePlanId: string | null;
  /** null = créneau LIBRE (voir `label`). */
  teamId: string | null;
  /** Libellé d'un créneau LIBRE ; null (ou absent) pour une réservation d'équipe. */
  label?: string | null;
  venueId: string;
  dayOfWeek: number;
  startTime: string;
  durationMinutes: number;
}

export interface ReservationPayload {
  /** XOR avec `label` : une équipe, ou un créneau libre nommé. */
  teamId?: string | null;
  /** Libellé d'un créneau LIBRE (≤ 40) ; XOR avec `teamId`. */
  label?: string | null;
  venueId: string;
  dayOfWeek: number;
  startTime: string;
  durationMinutes: number;
  schedulePlanId?: string | null;
  /** Chantier H — tolérance d'arrivée tardive du coach principal sur cette séance (0..30, 0 = aucune). */
  coachLateToleranceMinutes?: number;
}

export const listReservations = (params?: Record<string, string>): Promise<Reservation[]> => collectionAll<Reservation>("reservations", params);
export const createReservation = (body: ReservationPayload): Promise<Reservation> => api.post("reservations", { json: body }).json();
/**
 * P2-62 — MAISON UNIQUE de la tolérance 404 du retrait. Supprimer une réservation posée sur une
 * case d'entraînement mutualisé emporte côté serveur TOUTE la case d'un coup : une sœur DÉJÀ
 * emportée répond 404. Le résultat visé — la réservation n'existe plus — est alors ATTEINT, donc on
 * RÉSOUT (les boucles de retrait, modale/récap/déplacement, enchaînent sans erreur). Tout AUTRE
 * échec rejette (comportement inchangé). Pas de tolérance dispersée dans les appelants.
 */
export const deleteReservation = (id: string): Promise<void> =>
  api
    .delete(`reservations/${id}`)
    .then(() => undefined)
    .catch((error: unknown) => {
      if (error instanceof HTTPError && 404 === error.response.status) {
        return undefined;
      }
      throw error;
    });

/**
 * Rail BATCH de mutualisation (P2-46 PR-2) : poser UN groupe sur UNE case écrit ses N réservations
 * en un seul flush atomique. Le retrait n'a pas de route dédiée — c'est N `deleteReservation`.
 *
 * P2-51 PR-7 — le rail résout le BLOC (`sharedTrainingBlockId`), SEULE notion de mutualisation ; le
 * serveur reste seul juge (422 affiché tel quel).
 */
export interface GroupReservationPayload {
  sharedTrainingBlockId?: string;
  venueId: string;
  dayOfWeek: number;
  startTime: string;
  durationMinutes: number;
  schedulePlanId?: string | null;
}

export const createGroupReservation = (body: GroupReservationPayload): Promise<{ ids: string[]; count: number }> =>
  api.post("reservations/group", { json: body }).json();

// --- Shared training blocks (P2-51) : N teams behave like ONE team, with their OWN common sessions ---

/**
 * Un BLOC de mutualisation (P2-51, D9) : un ensemble de 2..10 équipes qui se comporte comme UNE
 * équipe, déclaré avec son propre nombre de séances communes (`commonSessions`) — le solveur les
 * place comme celles d'une équipe (PR-3). Club+saison, filtrable par `schedulePlanId` (null = socle
 * saison, un UUID = plan de période).
 *
 * La multi-appartenance ENTRE blocs est PERMISE (une équipe peut figurer dans plusieurs blocs) ;
 * la garde centrale Σ des séances
 * communes ≤ séances/semaine effectives est tranchée par le serveur
 * (`SharedTrainingBlockStateProcessor::assertBlockValid`), jamais ici — un 422 reste affiché tel quel.
 *
 * ⚠ Dérive de champs : ce type miroir de la ressource `SharedTrainingBlockResource` n'est PAS encore
 * enrôlé dans `TsFieldsMatchOpenApiSchemaTest::PAIRS` (backend, hors zone frontend) — à signaler pour
 * un suivi backend si l'on veut le garder.
 */
export interface SharedTrainingBlock {
  id: string;
  version: number;
  createdAt: string;
  updatedAt: string;
  schedulePlanId: string | null;
  teamIds: string[];
  commonSessions: number;
  /** Lot 9 — nom OPTIONNEL du bloc (≤ 40), affiché grille/fiche/PDF/Excel ; `null` = bloc sans nom. */
  label: string | null;
  /** Lot 9 — les séances DÉJÀ PLACÉES liées au bloc (plan de période) ; `[]` pour un bloc socle ou sans séance. Sert à NOMMER ce que la suppression emporte. */
  sessions: SharedBlockSession[];
}

/** Lot 9 — une séance de groupe placée (servie par le backend) ; `startTime`/`endTime` sont des instants ISO à formater via `shared/lib/time.ts`. */
export interface SharedBlockSession {
  teamId: string;
  teamName: string;
  dayOfWeek: number;
  startTime: string;
  endTime: string;
  venueName: string;
}

/** POST porte la portée (`schedulePlanId`) ; PUT ne la remappe jamais (le plan est figé à la création). */
export interface SharedTrainingBlockPayload {
  teamIds: string[];
  commonSessions: number;
  schedulePlanId?: string | null;
  /** E12 — « Nom du groupe » facultatif (≤ 40). Vide/null = affichage par les équipes. */
  label?: string | null;
}

/** Sans `schedulePlanId`, le provider renvoie socle ET périodes (le front trie). */
export const listSharedTrainingBlocks = (params?: Record<string, string>): Promise<SharedTrainingBlock[]> =>
  collectionAll<SharedTrainingBlock>("shared_training_blocks", params);
export const createSharedTrainingBlock = (body: SharedTrainingBlockPayload): Promise<SharedTrainingBlock> =>
  api.post("shared_training_blocks", { json: body }).json();
export const updateSharedTrainingBlock = (id: string, body: { teamIds: string[]; commonSessions: number; label?: string | null }): Promise<SharedTrainingBlock> =>
  api.put(`shared_training_blocks/${id}`, { json: body }).json();
export const deleteSharedTrainingBlock = (id: string): Promise<void> => api.delete(`shared_training_blocks/${id}`).then(() => undefined);

// --- Budget de réservation individuelle par équipe (P2-60) : lecture seule, servie par le backend ---

/**
 * Le budget de réservation INDIVIDUELLE d'une équipe sur une portée (socle ou plan de période). Le
 * front n'INVENTE PAS la règle « une équipe qui s'entraîne uniquement en groupe ne se réserve plus
 * seule » — il AFFICHE ce budget (`GET /api/team_solo_budgets`). Maison serveur : `SoloReservationBudget`.
 *
 * ⚠ Champs miroir de `TeamSoloBudgetResource` (SÉRIALISÉS : `effectiveSessions`/`blockSessions`, pas
 * les noms internes `effective`/`block` du DTO serveur `SoloBudget`). L'identifiant de la ligne est
 * `teamId` (pas d'`id`), donc la ressource est lue via `collection()` — non paginée côté serveur.
 */
export interface TeamSoloBudget {
  teamId: string;
  schedulePlanId: string | null;
  /** S(T) — séances hebdomadaires effectives (override de période inclus). */
  effectiveSessions: number;
  /** B(T) — Σ des séances communes des blocs de la portée contenant l'équipe. */
  blockSessions: number;
  /** R(T) = S(T) − B(T) — le nombre maximal de réservations individuelles. */
  residual: number;
  /** Réservations individuelles déjà posées (hors cases bloc-complètes). */
  individualUsed: number;
  /** L'équipe est membre d'au moins un bloc de la portée. */
  inBlock: boolean;
}

/** `null` = socle saison (aucun paramètre) ; un UUID = plan de période. Ressource non paginée → `collection`. */
export const listTeamSoloBudgets = (schedulePlanId: string | null): Promise<TeamSoloBudget[]> =>
  collection<TeamSoloBudget>("team_solo_budgets", schedulePlanId ? { schedulePlanId } : undefined);

// --- Coaches + links (W3) ---

export type TeamCoachRole = "MAIN" | "ASSISTANT";

export interface Coach {
  id: string;
  firstName: string;
  lastName: string;
  email: string | null;
  isEmployee: boolean;
  isActive: boolean;
  /** P4-51 — plafond de jours au club par semaine. null = pas de plafond. PRÉFÉRÉ côté
   *  solveur : il regroupe quand il peut, ne sacrifie jamais une séance, et le récap
   *  nomme le dépassement quand il n'y arrive pas. */
  maxDaysOverride: number | null;
  /** P2-53 RMM-8 — le coach a un véhicule. Détermine le barème de trajet appliqué à ses
   *  enchaînements (voiture s'il est véhiculé, à vélo sinon). Défaut false. */
  isVehicled: boolean;
  /** P4-311 — genre pour l'accord des libellés (`coachWording`). Défaut UNSPECIFIED. */
  gender: CoachGender;
}

export interface TeamCoach {
  id: string;
  teamId: string;
  coachId: string;
  role: TeamCoachRole;
  /** Le coach principal choisi pour recevoir le lien de collecte de l'équipe. */
  wishRecipient: boolean;
}

export interface CoachPlayerMembership {
  id: string;
  teamId: string;
  coachId: string;
  isActive: boolean;
}

export interface CoachPayload {
  firstName: string;
  lastName?: string | null;
  email?: string | null;
  isEmployee?: boolean;
  isActive?: boolean;
  maxDaysOverride?: number | null;
  /** P2-53 RMM-8 — statut véhiculé (PUT partiel : null = inchangé côté serveur). */
  isVehicled?: boolean | null;
  /** P4-311 — genre (PUT partiel : null = inchangé côté serveur). */
  gender?: CoachGender | null;
}

export const listCoaches = (): Promise<Coach[]> => collectionAll<Coach>("coaches");
export const createCoach = (body: CoachPayload): Promise<Coach> => api.post("coaches", { json: body }).json();
export const updateCoach = (id: string, body: CoachPayload): Promise<Coach> => api.put(`coaches/${id}`, { json: body }).json();
export const deleteCoach = (id: string, confirm?: string): Promise<void> => api.delete(`coaches/${id}`, confirmOption(confirm)).then(() => undefined);

export const listTeamCoaches = (): Promise<TeamCoach[]> => collectionAll<TeamCoach>("team_coaches");
export const createTeamCoach = (body: { teamId: string; coachId: string; role: TeamCoachRole }): Promise<TeamCoach> => api.post("team_coaches", { json: body }).json();
export const deleteTeamCoach = (id: string): Promise<void> => api.delete(`team_coaches/${id}`).then(() => undefined);

export const listCoachPlayers = (): Promise<CoachPlayerMembership[]> => collectionAll<CoachPlayerMembership>("coach_player_memberships");
export const createCoachPlayer = (body: { teamId: string; coachId: string; isActive: boolean }): Promise<CoachPlayerMembership> =>
  api.post("coach_player_memberships", { json: body }).json();
export const deleteCoachPlayer = (id: string): Promise<void> => api.delete(`coach_player_memberships/${id}`).then(() => undefined);

// --- Travel-time matrix + geocoding (P2-53 RMM-8) ---

/** L'origine d'une valeur de trajet : AUTO (calculée par l'IGN) ou MANUAL (saisie, jamais écrasée). */
export type VenueTravelTimeSource = "AUTO" | "MANUAL";

/**
 * Un barème de trajet entre DEUX gymnases (couple symétrique, un par couple : venueAId < venueBId
 * normalisé serveur). Deux modes, chacun avec sa minute et sa source ; null tant qu'un mode n'est
 * pas renseigné. Le club+saison est résolu serveur-side (SeasonFilter) — pas de param.
 */
export interface VenueTravelTime {
  id: string;
  venueAId: string;
  venueBId: string;
  drivingMinutes: number | null;
  walkingMinutes: number | null;
  drivingSource: VenueTravelTimeSource | null;
  walkingSource: VenueTravelTimeSource | null;
}

/** Écriture d'un couple : une valeur écrite pose MANUAL (VenueTravelTimeStateProcessor). */
export interface VenueTravelTimePayload {
  venueAId: string;
  venueBId: string;
  drivingMinutes?: number | null;
  walkingMinutes?: number | null;
}

/** La raison qu'un couple n'a pu être résolu par l'autofill (servie, jamais devinée). */
export type AutofillUnresolvedReason = "missing_geo" | "routing_failed" | "budget_exceeded";

/** Le VERDICT d'un autofill (C6 : poussé par Mercure au terminal du calcul worker, plus dans la
 *  réponse HTTP) : combien remplis, quels couples non résolus (avec raison). */
export interface VenueTravelTimeAutofillResult {
  filled: number;
  unresolved: { venueAId: string; venueBId: string; reason: AutofillUnresolvedReason }[];
}

// Le géocodage d'une adresse (type + appel) a migré dans la maison PARTAGÉE
// `shared/api/geocode.ts` (il sert le gymnase ET le siège du club) — ré-exporté ici pour
// les consommateurs wizard existants.
export type { GeocodeCandidate } from "@/shared/api/geocode";
export { geocodeAddress } from "@/shared/api/geocode";

/** La matrice du club+saison courant (SeasonFilter serveur-side, aucun param). */
export const listVenueTravelTimes = (): Promise<VenueTravelTime[]> => collectionAll<VenueTravelTime>("venue_travel_times");

export const createVenueTravelTime = (body: VenueTravelTimePayload): Promise<VenueTravelTime> => api.post("venue_travel_times", { json: body }).json();

export const updateVenueTravelTime = (id: string, body: VenueTravelTimePayload): Promise<VenueTravelTime> => api.put(`venue_travel_times/${id}`, { json: body }).json();

/** POST /api/venue-travel-times/autofill (tirets) — C6 : DISPATCHE le calcul au worker (cap 422
 *  synchrone), la progression et le verdict arrivent par Mercure. 422 cap / 429 / 409. */
export const autofillVenueTravelTimes = (): Promise<{ queued: boolean; alreadyRunning: boolean }> => api.post("venue-travel-times/autofill", { json: {} }).json();


// --- Levier d'intensité de la règle de trajet (P2-53 RMM-8 PR-4) ---

/**
 * Le levier RÉSOLU (stocké OU défauts : PREFERRED, tolérance 20, défaut 20). `isDefault` : true
 * tant qu'aucune ligne stockée. `toleranceMinutes` = battement toléré retranché du barème ;
 * `defaultMinutes` = temps d'un couple de gymnases sans temps saisi. `intensity` : OFF (Inactive —
 * la règle n'est pas émise, la matrice reste stockée), PREFERRED (préférence souple) ou HARD
 * (obligatoire).
 */
export interface VenueTravelRuleSetting {
  ruleKey: "travelTime";
  intensity: RuleIntensity;
  toleranceMinutes: number;
  defaultMinutes: number;
  isDefault: boolean;
}

/** Corps du PUT du levier. `schedulePlanId` : le plan de période réglé ; absent = le planning de saison. */
export interface VenueTravelRuleSettingPayload {
  intensity: RuleIntensity;
  toleranceMinutes?: number;
  defaultMinutes?: number;
  schedulePlanId?: string;
}

/** GET du levier résolu d'un plan (lot 9 : chaque planning a le sien) ; `null` = le planning de saison. */
export const getTravelRuleSetting = (schedulePlanId: string | null): Promise<VenueTravelRuleSetting> =>
  api.get("venue_travel_rule_settings/travelTime", schedulePlanId ? { searchParams: { schedulePlanId } } : undefined).json();

/** PUT du levier (management) — 422 sur une valeur inconnue/hors bornes, 409 saison archivée. */
export const updateTravelRuleSetting = (payload: VenueTravelRuleSettingPayload): Promise<VenueTravelRuleSetting> =>
  api.put("venue_travel_rule_settings/travelTime", { json: payload }).json();

// --- Constraints (W4) ---

// SEASON_SLOTS (« Garder ses créneaux de saison », PR 6 / lot 8) n'est jamais SAISIE depuis le
// wizard (pas d'onglet de création) : elle naît de « Transférer au planning » quand le coach a coché
// « garder mes créneaux habituels ». Elle est seulement AFFICHÉE (description) là où les contraintes
// se rendent. Son effet moteur passe par socleReferenceAssignments (keep), pas par le payload.
export type ConstraintFamily = "TIME" | "DAY" | "FACILITY" | "COACH_AVAILABILITY" | "SEASON_SLOTS";
export type ConstraintScope = "CLUB" | "TEAM" | "COACH" | "FACILITY";

export interface Constraint {
  id: string;
  name: string;
  scope: ConstraintScope;
  scopeTargetId: string | null;
  family: ConstraintFamily;
  ruleType: ActiveRuleIntensity;
  config: Record<string, unknown>;
  isActive: boolean;
}

export interface ConstraintPayload {
  name: string;
  scope: ConstraintScope;
  scopeTargetId?: string | null;
  family: ConstraintFamily;
  ruleType: ActiveRuleIntensity;
  config: Record<string, unknown>;
  isActive?: boolean;
  /** Attach to a CalendarEntry (period) → dated constraint, excluded from base generation. */
  calendarEntryId?: string;
}

export type TeamTagAxis = "GENRE" | "NIVEAU" | "AGE";

export interface TeamTag {
  id: string;
  name: string;
  color: string | null;
  isSystem: boolean;
  /** Constraint-target grouping axis; null when the tag fits none of the three. */
  axis: TeamTagAxis | null;
}

export const listTeamTags = (): Promise<TeamTag[]> => collectionAll<TeamTag>("team_tags");

/** Explicit team→tag link (season-scoped). A tag with no assignment concerns no
 *  team of the club — it must not appear in the constraint group selector. */
export interface TeamTagAssignment {
  id: string;
  teamId: string;
  tagId: string;
  seasonId: string;
}

export const listTeamTagAssignments = (): Promise<TeamTagAssignment[]> => collectionAll<TeamTagAssignment>("team_tag_assignments");

/** Base plan constraints (permanent=1) or a period's dated constraints (calendarEntryId). */
export const listConstraints = (params?: Record<string, string>): Promise<Constraint[]> => collectionAll<Constraint>("constraints", params);
export const createConstraint = (body: ConstraintPayload): Promise<Constraint> => api.post("constraints", { json: { isActive: true, ...body } }).json();
export const updateConstraint = (id: string, body: ConstraintPayload): Promise<Constraint> => api.put(`constraints/${id}`, { json: body }).json();
export const deleteConstraint = (id: string): Promise<void> => api.delete(`constraints/${id}`).then(() => undefined);

// --- Implicit "well-being" rules, adjustable (P2-28) ---

/**
 * Les 4 règles implicites « bien-être », RÉGLABLES par club/saison (contrat moteur 2.7).
 * L'identifiant EST `ruleKey` (la clé camelCase du contrat), pas un uuid : on règle une règle
 * par son nom. La collection est RÉSOLUE côté serveur — TOUJOURS 4 entrées, défauts inclus —
 * pour que le front n'invente aucune valeur. Le front AFFICHE ce que le GET renvoie et POSTE ce
 * que le gestionnaire choisit ; les bornes de seuil et le couple règle↔seuil restent jugés par
 * le serveur (422). Voir `App\ApiResource\ImplicitRuleSettingResource`.
 */
export type ImplicitRuleKey = "coachRestDay" | "salarieDistribution" | "maxConsecutiveSessions" | "ageAscending" | "maxConsecutiveDays";

export interface ImplicitRuleSetting {
  ruleKey: ImplicitRuleKey;
  /** `OFF` = « Ignorée » : la règle n'est pas appliquée. Une règle OPT-IN (P2-42) y naît ; les autres
   *  y sont réglées par le club. La présence d'un salarié n'accepte jamais `HARD` (422). */
  intensity: RuleIntensity;
  /** Seuil de repos coach — non-null UNIQUEMENT pour coachRestDay (le serveur le résout ainsi). */
  minRestDays: number | null;
  /** Plafond de créneaux consécutifs — non-null UNIQUEMENT pour maxConsecutiveSessions. */
  maxConsecutive: number | null;
  /** Plafond de JOURS consécutifs — non-null UNIQUEMENT pour maxConsecutiveDays (à ne pas
   *  confondre avec `maxConsecutive`, qui compte des CRÉNEAUX dans une journée). */
  maxConsecutiveDays: number | null;
  /** true tant que la règle est au défaut (aucune ligne stockée) : pilote « Réinitialiser ». */
  isDefault: boolean;
}

export interface ImplicitRuleSettingPayload {
  intensity: RuleIntensity;
  minRestDays?: number;
  maxConsecutive?: number;
  maxConsecutiveDays?: number;
  /**
   * ADR-0002 inv. 5 — la PORTÉE, lue du CORPS par le PUT : null/absent = saison ; un UUID = la
   * copie d'un plan de période. Le GET la lit en query, le DELETE aussi ; le PUT dans le corps.
   */
  schedulePlanId?: string | null;
}

/** Collection RÉSOLUE (toujours 4, non paginée) — portée saison (null) ou plan de période (uuid). */
export const listImplicitRuleSettings = (schedulePlanId?: string | null): Promise<ImplicitRuleSetting[]> =>
  collection<ImplicitRuleSetting>("implicit_rule_settings", schedulePlanId ? { schedulePlanId } : undefined);
/** Upsert d'un réglage par sa clé (crée la ligne au premier réglage) ; la portée voyage dans le corps. */
export const updateImplicitRuleSetting = (ruleKey: string, body: ImplicitRuleSettingPayload): Promise<ImplicitRuleSetting> =>
  api.put(`implicit_rule_settings/${ruleKey}`, { json: body }).json();
/**
 * Réinitialiser une règle. Portée saison (planId absent) : le serveur supprime la ligne → retour
 * au défaut. Portée période (`?schedulePlanId=`) : le serveur RE-COPIE la valeur de saison courante
 * dans la copie du plan (il ne supprime pas — l'invariant 4 lignes tient).
 */
export const resetImplicitRuleSetting = (ruleKey: string, schedulePlanId?: string | null): Promise<void> =>
  api.delete(`implicit_rule_settings/${ruleKey}`, schedulePlanId ? { searchParams: { schedulePlanId } } : undefined).then(() => undefined);

// --- Recap + generate (W5) ---

export interface ValidateResult {
  valid: boolean;
  errors: Record<string, string[]>;
  conflicts: { constraint1Id: string; constraint2Id: string; reason: string }[];
  /**
   * P2-9 PR B — impossibilités PHYSIQUES déjà formulées par le serveur (un coach à deux
   * endroits en même temps). Elles BLOQUENT la génération, contrairement aux `warnings`
   * (règle #8 : un avertissement n'invalide rien). Optionnel : un serveur antérieur à
   * PR B ne renvoie pas la clé.
   */
  blockers?: string[];
  /** Les réservations bloquées parce que leur équipe a trop de séances ce jour-là (au-delà de son
   *  plafond de séances par jour, Récap de saison). Disjointe de `overlappingReservationIds`. */
  doubledReservationIds?: string[];
  /** Les réservations bloquées parce que leur créneau CHEVAUCHE une autre séance de la même équipe le
   *  même jour. Le serveur donne la cause : l'écran ne la déduit jamais des heures. */
  overlappingReservationIds?: string[];
  /** Les règles du club réglées sur « Ignorée » pour ce qui sera généré, dans l'ordre du serveur.
   *  Annoncées au Récap en bandeau neutre, jamais comptées parmi les alertes. */
  ignoredRules?: ImplicitRuleKey[];
  /**
   * Avertissements formulés par le serveur — « "X" vise le gymnase Y, désactivé pour
   * cette période : elle ne sera pas appliquée ». Ils n'invalident RIEN (règle #8) et
   * arrivent donc **avec `valid: true`** : les lire dans une branche `if (!valid)` ne
   * remonterait jamais rien. Le backend les produit depuis #8 ; rien ne les affichait
   * jusqu'ici, si bien qu'une contrainte écartée disparaissait en silence.
   * Optionnel : un serveur plus ancien ne renvoie pas la clé.
   */
  warnings?: string[];
  /**
   * La mention douce du récap : une séance dont un coach est pris ailleurs, tenue par un autre
   * (« U15 tenue par B »). Ni bloqueur ni avertissement.
   */
  notices?: { place: string; message: string }[];
  /**
   * P2-9 / PR-4 — le volet CAPACITÉ chiffré, lu sur le payload que le solveur recevra : `demand`
   * (bloc-aware — une séance de bloc réunit N membres sur UNE place) vs `offer` (places de créneau,
   * un majorant). `null` (ou clé absente) quand aucun payload n'existe (période non génératrice,
   * ou build en échec) : rien à afficher. Sert le compteur de carence de la surface de FERMETURE.
   */
  capacity?: { demand: number; offer: number } | null;
}

/**
 * Le corps d'un 422 de validation, et lui seul. Sans cette garde, `data as ValidateResult`
 * transtypait N'IMPORTE QUEL objet JSON : un 403 (rôle insuffisant) ou un 500 devenait un
 * résultat de validation aux champs `undefined`, et le récap s'affichait comme si tout
 * allait bien. On ne peut pas distinguer « invalide » de « pas pu valider » sans ça.
 */
function isValidateResult(data: unknown): data is ValidateResult {
  if (null === data || typeof data !== "object") {
    return false;
  }
  const candidate = data as Partial<ValidateResult>;

  return typeof candidate.valid === "boolean" && null !== candidate.errors && typeof candidate.errors === "object" && Array.isArray(candidate.conflicts);
}

/** Pre-solve gate (BW3). Returns the body whether valid (200) or not (422). Period mode scopes to a calendar entry. */
export async function validateConstraints(calendarEntryId?: string): Promise<ValidateResult> {
  try {
    return await api.post("constraints/validate", calendarEntryId ? { json: { calendarEntryId } } : undefined).json<ValidateResult>();
  } catch (error) {
    if (error instanceof HTTPError) {
      // ky 2.x parses the 422 body into error.data — re-reading the response
      // throws "body stream already read".
      const data = (error as { data?: unknown }).data;
      // Garde de forme : seul un VRAI corps de validation est rendu. Tout autre objet
      // (403, 500, page d'erreur JSON) relève le HTTPError — l'appelant saura qu'il n'a
      // pas pu valider, au lieu de croire à un récap valide.
      if (isValidateResult(data)) {
        return data;
      }
    }
    throw error;
  }
}

/** ADR-0002 C4 : crée une version SOUS un plan. Omis → le plan SEASON (socle) ;
 *  fourni → le plan d'une période (overlay).
 *
 *  Aucun `name` n'est envoyé : le nom vit sur le PLAN (inv. 12) et le serveur en dérive
 *  celui de la version. Les clients en inventaient un chacun de leur côté, et celui-ci
 *  ressortait dans la liste des plannings et le nom du fichier exporté. */
export const createSchedule = (schedulePlanId?: string): Promise<{ id: string }> =>
  api.post("schedules", { json: { status: "DRAFT", ...(schedulePlanId ? { schedulePlanId } : {}) } }).json();
export const deleteSchedule = (id: string): Promise<void> => api.delete(`schedules/${id}`).then(() => undefined);
export const generateSchedule = (id: string): Promise<unknown> => api.post(`schedules/${id}/generate`).json();

// --- P2-44 : transcription depuis le socle (ADR-0004) ---

/**
 * Le résultat de `POST /schedule_plans/{id}/transcribe-from-socle` : la V1 d'un plan de PÉRIODE
 * VIERGE naît comme une COPIE de la version pointée du socle, filtrée de la sélection de période
 * (ADR-0004). La réponse porte la liste « à replacer » — les séances du socle NON reprises avec
 * leur raison, SERVIE par le backend ; le front ne redérive rien. La clé JSON de l'id est `id`
 * (comme toute création de version), pas `scheduleId`.
 */
export interface PeriodTranscription {
  id: string;
  versionNumber: number;
  copiedCount: number;
  toReplace: ToReplaceEntry[];
}

/** Transcrit la version pointée du socle vers la V1 d'un plan de période vierge. */
export const transcribeFromSocle = (schedulePlanId: string): Promise<PeriodTranscription> =>
  api.post(`schedule_plans/${schedulePlanId}/transcribe-from-socle`).json<PeriodTranscription>();

export type ScheduleStatus = "DRAFT" | "PENDING" | "GENERATING" | "COMPLETED" | "FAILED";
export const getSchedule = (id: string): Promise<{ id: string; status: ScheduleStatus }> => api.get(`schedules/${id}`).json();
