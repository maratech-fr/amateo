import { type UseQueryOptions, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";

import type { Gender, TeamLevel } from "@/shared/lib/teamIdentity";

import * as structureApi from "./api";

/**
 * L'équipe, déclarée une seule fois pour tous les écrans (Wizard, Planning, Matchs, doléances) :
 * la forme que sert `TeamResource`. Lue sous une seule clé de cache, `teamsKey`.
 */
export interface Team {
  id: string;
  name: string;
  sportCategoryId: string;
  /** Rang (1 = S … 5 = D) et ordre manuel dans le rang : l'ordre canonique des équipes (`shared/lib/teamTiers`). */
  priorityTierId: number;
  tierOrder: number;
  gender: Gender | null;
  level: TeamLevel | null;
  /** Séances attendues par semaine — valeur de SAISON ; le plan de période peut la remplacer. Le
   *  front l'AFFICHE (compte des séances à replacer), il ne décide d'aucune règle. */
  sessionsPerWeek: number;
  /** Séances max le même jour pour cette équipe (1 à 4, 1 par défaut) — valeur de SAISON, lue par
   *  le Récap, les gestes et le système. En période, la surcharge du plan peut la remplacer. */
  maxSessionsPerDay: number;
  /** Équipe « en entente (CTC) » — repère visuel porté devant le nom, aucun effet moteur. */
  isCtc?: boolean;
  /** Le/les partenaire(s) de l'entente, texte libre opaque ; null hors entente. */
  ctcPartner?: string | null;
  /**
   * L'équipe joue déjà en compétition — vrai dès qu'elle porte AU MOINS UN match, quel
   * qu'en soit le statut : la correspondance faite par l'import FBI suffit, la
   * fédération la connaît. Donc ni suppression ni changement de niveau. Son nom, son
   * rang, sa participation à un planning et ses créneaux restent libres.
   *
   * Vient du serveur — celui-là même qui refuse ces écritures. Le recalculer ici
   * ferait un second endroit qui répond « engagée ? », et il finirait par répondre
   * autre chose que le serveur : l'écran offrirait un geste toujours refusé.
   */
  isEngaged?: boolean;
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
  isCtc?: boolean;
  ctcPartner?: string | null;
}

export const teamsKey = ["structure", "teams"] as const;

/** `refetchInterval` : la relecture de l'accueil, tant que l'import des équipes de l'inscription n'est pas arrivé (`useStructureReadiness`). */
export function useTeams({ enabled = true, refetchInterval }: Pick<UseQueryOptions<Team[], Error, Team[], typeof teamsKey>, "enabled" | "refetchInterval"> = {}) {
  return useQuery({ queryKey: teamsKey, queryFn: structureApi.listTeams, staleTime: 30_000, enabled, refetchInterval });
}

// Chaque écriture est enregistrée tout de suite, puis la liste est invalidée.
export function useCreateTeam() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: TeamPayload) => structureApi.createTeam(body),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: teamsKey }),
  });
}

export function useUpdateTeam() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: TeamPayload }) => structureApi.updateTeam(id, body),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: teamsKey }),
  });
}

export function useDeleteTeam() {
  const queryClient = useQueryClient();
  return useMutation({
    // Lot 6, PR 2 — `confirm` : le jeton de l'annonce vue, exigé par le serveur pour une suppression forte.
    mutationFn: ({ id, confirm }: { id: string; confirm?: string }) => structureApi.deleteTeam(id, confirm),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: teamsKey }),
  });
}

/** Réordonnancement en une transaction (pas de course de version entre PUT concurrents). */
export function useReorderTeams() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (items: { id: string; priorityTierId: number; tierOrder: number }[]) => structureApi.reorderTeams(items),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: teamsKey }),
  });
}
