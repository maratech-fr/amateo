import { useRef } from "react";

import { compareTeamsByRank } from "@/shared/lib/teamTiers";
import { useMe } from "@/shared/session/queries";
import { useCoaches, useTeamCoaches } from "@/shared/structure/coaches";
import { useTeams } from "@/shared/structure/teams";
import { useVenues } from "@/shared/structure/venues";

export type StructureMissing = "team" | "venue" | "coach";

export interface StructureReadiness {
  ready: boolean;
  isLoading: boolean;
  counts: { teams: number; venues: number; coaches: number };
  /** Ce qui bloque le passage au planning de saison, dans l'ordre équipe, gymnase, coach. */
  missing: StructureMissing[];
  /** Équipes sans coach principal, nommées sans bloquer. */
  teamsWithoutMainCoach: string[];
}

const POLL_MS = 5_000;
const POLL_MAX_MS = 60_000;

/**
 * « La structure du club suffit-elle pour passer au planning de saison ? » — le SEUL calcul de la condition, lu par le
 * garde d'atterrissage (`AuthGuard`) et le récapitulatif de « Structure du club ». Suffisante = au moins une équipe, un
 * gymnase et un coach de la saison sélectionnée. Tant que le club est en accueil (jamais généré) et sans équipe, les
 * équipes se relisent toutes les 5 s, 60 s au plus : l'import des équipes lancé à l'inscription apparaît sans geste.
 */
export function useStructureReadiness(enabled = true): StructureReadiness {
  const { data: me } = useMe();
  const welcoming = undefined !== me && true !== me.seasonPlan?.hasFinishedVersion;
  const pollStartedAt = useRef<number | null>(null);

  const teams = useTeams({
    enabled,
    refetchInterval: (query) => {
      if (!welcoming || 0 < (query.state.data?.length ?? 0)) {
        return false;
      }
      pollStartedAt.current ??= Date.now();
      return Date.now() - pollStartedAt.current < POLL_MAX_MS ? POLL_MS : false;
    },
  });
  const venues = useVenues({ enabled });
  const coaches = useCoaches({ enabled });
  const teamCoaches = useTeamCoaches({ enabled });

  const teamList = teams.data ?? [];
  const counts = { teams: teamList.length, venues: venues.data?.length ?? 0, coaches: coaches.data?.length ?? 0 };
  const missing: StructureMissing[] = [];
  if (0 === counts.teams) {
    missing.push("team");
  }
  if (0 === counts.venues) {
    missing.push("venue");
  }
  if (0 === counts.coaches) {
    missing.push("coach");
  }
  const withMainCoach = new Set((teamCoaches.data ?? []).filter((link) => "MAIN" === link.role).map((link) => link.teamId));
  const isLoading = teams.isLoading || venues.isLoading || coaches.isLoading || teamCoaches.isLoading;

  return {
    ready: !isLoading && 0 === missing.length,
    isLoading,
    counts,
    missing,
    teamsWithoutMainCoach: teamList
      .filter((team) => !withMainCoach.has(team.id))
      .sort(compareTeamsByRank)
      .map((team) => team.name),
  };
}
