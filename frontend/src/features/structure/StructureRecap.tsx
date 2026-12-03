import { useNavigate } from "react-router";

import { Button } from "@/shared/components/ui/button";
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from "@/shared/components/ui/card";

import { STRUCTURE_TEXTS } from "./texts";
import { type StructureMissing, useStructureReadiness } from "./useStructureReadiness";

const MISSING_TEXT: Record<StructureMissing, string> = {
  team: STRUCTURE_TEXTS.recapMissingTeam,
  venue: STRUCTURE_TEXTS.recapMissingVenue,
  coach: STRUCTURE_TEXTS.recapMissingCoach,
};

/**
 * Le récapitulatif de la structure, sur « Structure du club » tant que le club n'a jamais généré : les compteurs, chaque
 * manque qui bloque, les équipes sans coach principal (nommées, sans bloquer). « Passer au planning de saison » ne s'ouvre
 * que quand rien ne manque ; la raison d'un bouton désactivé est le manque écrit juste au-dessus.
 */
export function StructureRecap() {
  const navigate = useNavigate();
  const { ready, counts, missing, teamsWithoutMainCoach } = useStructureReadiness();

  return (
    <Card>
      <CardHeader>
        <CardTitle>{STRUCTURE_TEXTS.recapTitle}</CardTitle>
        <CardDescription>{STRUCTURE_TEXTS.recapIntro}</CardDescription>
      </CardHeader>
      <CardContent className="space-y-2 text-sm">
        <p className="flex flex-wrap gap-x-4 gap-y-1 font-medium">
          <span>{STRUCTURE_TEXTS.recapTeams(counts.teams)}</span>
          <span>{STRUCTURE_TEXTS.recapVenues(counts.venues)}</span>
          <span>{STRUCTURE_TEXTS.recapCoaches(counts.coaches)}</span>
        </p>
        {missing.map((item) => (
          <p key={item}>{MISSING_TEXT[item]}</p>
        ))}
        {0 < teamsWithoutMainCoach.length ? <p className="text-muted-foreground">{STRUCTURE_TEXTS.recapTeamsWithoutMainCoach(teamsWithoutMainCoach)}</p> : null}
      </CardContent>
      <CardFooter>
        <Button disabled={!ready} onClick={() => void navigate("/wizard")}>
          {STRUCTURE_TEXTS.recapGoToSeasonPlan}
        </Button>
      </CardFooter>
    </Card>
  );
}
