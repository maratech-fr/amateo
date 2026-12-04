import type { TeamPeriodOverride } from "../api";
import type { Team } from "@/shared/structure/teams";

/** Séances max par jour que la période applique : celles de la ligne de l'équipe dans le plan, sinon la saison. */
export function effectiveMaxPerDay(team: Team, override: TeamPeriodOverride | undefined): number {
  return override?.maxSessionsPerDay ?? seasonMaxPerDay(team);
}

/** Valeur de saison ; 1 quand le serveur ne l'a pas servie (le défaut de l'API). */
function seasonMaxPerDay(team: Team): number {
  return team.maxSessionsPerDay ?? 1;
}
