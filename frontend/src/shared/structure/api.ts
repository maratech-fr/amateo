import { api } from "@/shared/api/client";
import { collectionAll } from "@/shared/api/collection";
import { sortByName } from "@/shared/lib/nameOrder";

import type { Coach, CoachPayload, CoachPlayerMembership, TeamCoach } from "./coaches";
import type { Team, TeamPayload } from "./teams";
import type { Venue, VenuePayload } from "./venues";

/**
 * Les appels des équipes, gymnases et coachs, à part des hooks (`teams.ts`, `venues.ts`,
 * `coaches.ts`) : un test remplace ce module sans toucher aux hooks qui l'appellent. Club et saison
 * sont résolus côté serveur — aucun en-tête n'est posé ici.
 */

/**
 * Lot 6, PR 2 — le jeton de l'annonce vue (`DeletionImpact.confirmToken`), que le serveur exige pour une suppression
 * forte d'équipe, de gymnase ou de coach (`?confirm=`). Absent, la suppression part sans lui.
 */
function confirmOption(confirm: string | undefined): { searchParams: { confirm: string } } | undefined {
  return undefined === confirm || "" === confirm ? undefined : { searchParams: { confirm } };
}

export const listTeams = (): Promise<Team[]> => collectionAll<Team>("teams");
export const createTeam = (body: TeamPayload): Promise<Team> => api.post("teams", { json: body }).json();
export const updateTeam = (id: string, body: TeamPayload): Promise<Team> => api.put(`teams/${id}`, { json: body }).json();
/** Bulk reorder in one transaction (atomic) — avoids N concurrent PUTs racing on the optimistic-lock version. */
export const reorderTeams = (items: { id: string; priorityTierId: number; tierOrder: number }[]): Promise<unknown> =>
  api.post("teams/reorder", { json: { items } }).json();
export const deleteTeam = (id: string, confirm?: string): Promise<void> => api.delete(`teams/${id}`, confirmOption(confirm)).then(() => undefined);

/** L'API omet `externalLabels` quand il est vide : on le ramène à `[]`, aucun lecteur ne voit `undefined`. */
function normalizeVenue(raw: Venue): Venue {
  return { ...raw, externalLabels: raw.externalLabels ?? [] };
}

export const listVenues = async (): Promise<Venue[]> => sortByName((await collectionAll<Venue>("venues")).map(normalizeVenue));
export const createVenue = (body: VenuePayload): Promise<Venue> => api.post("venues", { json: { source: "manual", ...body } }).json();
export const updateVenue = (id: string, body: VenuePayload): Promise<Venue> => api.put(`venues/${id}`, { json: { source: "manual", ...body } }).json();
export const deleteVenue = (id: string, confirm?: string): Promise<void> => api.delete(`venues/${id}`, confirmOption(confirm)).then(() => undefined);

export const listCoaches = (): Promise<Coach[]> => collectionAll<Coach>("coaches");
export const createCoach = (body: CoachPayload): Promise<Coach> => api.post("coaches", { json: body }).json();
export const updateCoach = (id: string, body: CoachPayload): Promise<Coach> => api.put(`coaches/${id}`, { json: body }).json();
export const deleteCoach = (id: string, confirm?: string): Promise<void> => api.delete(`coaches/${id}`, confirmOption(confirm)).then(() => undefined);

export const listTeamCoaches = (): Promise<TeamCoach[]> => collectionAll<TeamCoach>("team_coaches");
export const listCoachPlayers = (): Promise<CoachPlayerMembership[]> => collectionAll<CoachPlayerMembership>("coach_player_memberships");
