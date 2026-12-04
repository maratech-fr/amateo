import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";

import type { CoachGender } from "@/shared/lib/coachWording";

import * as structureApi from "./api";

/**
 * Le coach, ses liens d'équipe et ses équipes de joueur, déclarés une seule fois pour tous les
 * écrans (Wizard, Planning, Matchs, doléances) : la forme que servent `CoachResource`,
 * `TeamCoachResource` et `CoachPlayerMembershipResource`. Chaque famille a une seule clé de cache.
 */
export interface Coach {
  id: string;
  firstName: string;
  lastName: string;
  email?: string | null;
  phone?: string | null;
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

export interface CoachPayload {
  firstName: string;
  lastName?: string | null;
  email?: string | null;
  /** PUT partiel : null = inchangé côté serveur. */
  phone?: string | null;
  isEmployee?: boolean;
  isActive?: boolean;
  maxDaysOverride?: number | null;
  /** P2-53 RMM-8 — statut véhiculé (PUT partiel : null = inchangé côté serveur). */
  isVehicled?: boolean | null;
  /** P4-311 — genre (PUT partiel : null = inchangé côté serveur). */
  gender?: CoachGender | null;
}

export type TeamCoachRole = "MAIN" | "ASSISTANT";

/** Lien équipe⇄coach avec son rôle (un coach seulement ADJOINT n'est pas le principal). */
export interface TeamCoach {
  id: string;
  teamId: string;
  coachId: string;
  role: TeamCoachRole;
  /** Le coach principal choisi pour recevoir le lien de collecte de l'équipe. */
  wishRecipient: boolean;
}

/** Un coach qui joue aussi dans une équipe (« joue aussi dans ») : compte comme une présence. */
export interface CoachPlayerMembership {
  id: string;
  teamId: string;
  coachId: string;
  isActive: boolean;
}

export const coachesKey = ["structure", "coaches"] as const;
export const teamCoachesKey = ["structure", "team_coaches"] as const;
export const coachPlayersKey = ["structure", "coach_players"] as const;

/** Le radar « une personne à deux endroits » du planning en vigueur : un lien coach le change. */
const placedConflictsKey = ["training", "placed-conflicts"] as const;

export function useCoaches({ enabled = true }: { enabled?: boolean } = {}) {
  return useQuery({ queryKey: coachesKey, queryFn: structureApi.listCoaches, staleTime: 30_000, enabled });
}

export function useTeamCoaches({ enabled = true }: { enabled?: boolean } = {}) {
  return useQuery({ queryKey: teamCoachesKey, queryFn: structureApi.listTeamCoaches, staleTime: 30_000, enabled });
}

export function useCoachPlayers() {
  return useQuery({ queryKey: coachPlayersKey, queryFn: structureApi.listCoachPlayers, staleTime: 30_000 });
}

export function useCreateCoach() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: CoachPayload) => structureApi.createCoach(body),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: coachesKey }),
  });
}

export function useUpdateCoach() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: CoachPayload }) => structureApi.updateCoach(id, body),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: coachesKey }),
  });
}

/** Supprimer un coach emporte ses liens d'équipe et de joueur : les trois familles et le radar se rafraîchissent. */
export function useDeleteCoach() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, confirm }: { id: string; confirm?: string }) => structureApi.deleteCoach(id, confirm),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: coachesKey });
      void queryClient.invalidateQueries({ queryKey: teamCoachesKey });
      void queryClient.invalidateQueries({ queryKey: coachPlayersKey });
      void queryClient.invalidateQueries({ queryKey: placedConflictsKey });
    },
  });
}
