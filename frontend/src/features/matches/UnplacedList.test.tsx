import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";

import type { Fixture } from "./api";
import type { Team } from "@/shared/structure/teams";
import { UnplacedList } from "./UnplacedList";

const team: Team = { id: "team-1", name: "SM1" } as Team;
const teams = new Map<string, Team>([[team.id, team]]);

const fixture = (over: Partial<Fixture> = {}): Fixture => ({
  id: "fx-1",
  teamId: "team-1",
  seasonId: "s",
  competitionId: null,
  matchDate: "2026-10-03",
  homeAway: "HOME",
  opponentLabel: "Voisins",
  status: "UNPLACED",
  venueId: null,
  kickoffTime: null,
  externalRef: null,
  fbiVenueLabel: null,
  placementSource: null,
  unplacedReason: null,
  neutralGround: false,
  reviewState: "NEW" as const,
  reviewedAt: null,
  pendingDeviations: [],
  ffbbRencontreId: null, opponentOrganismeCode: null, opponentTeamKey: null, suggestedVenueId: null,
  ...over,
});

describe("UnplacedList — la raison persistante venue_lost (P2-52)", () => {
  it("affiche « Le gymnase n'est plus affilié au club » quand le match l'a perdue", () => {
    render(<UnplacedList fixtures={[fixture({ unplacedReason: "venue_lost" })]} teams={teams} selectedFixtureId={null} onSelect={vi.fn()} />);
    expect(screen.getByText("Le gymnase n'est plus affilié au club")).toBeInTheDocument();
  });

  it("ne l'affiche PAS quand il n'y a pas de raison (falsification)", () => {
    render(<UnplacedList fixtures={[fixture({ unplacedReason: null })]} teams={teams} selectedFixtureId={null} onSelect={vi.fn()} />);
    expect(screen.queryByText("Le gymnase n'est plus affilié au club")).toBeNull();
  });

  it("coexiste avec la raison volatile d'auto-placement, sans la remplacer", () => {
    render(
      <UnplacedList
        fixtures={[fixture({ unplacedReason: "venue_lost" })]}
        teams={teams}
        selectedFixtureId={null}
        unplacedReasons={new Map([["fx-1", "Aucun créneau d'accès ce jour-là"]])}
        onSelect={vi.fn()}
      />,
    );
    // Les DEUX raisons se lisent : la persistante (info) et la volatile (alerte).
    expect(screen.getByText("Le gymnase n'est plus affilié au club")).toBeInTheDocument();
    expect(screen.getByText("Aucun créneau d'accès ce jour-là")).toBeInTheDocument();
  });
});

describe("UnplacedList — la date est formatée FR, jamais l'ISO brut (UXC-19)", () => {
  it("rend « sam. 3 oct. » et non « 2026-10-03 »", () => {
    render(<UnplacedList fixtures={[fixture()]} teams={teams} selectedFixtureId={null} onSelect={vi.fn()} />);
    // 2026-10-03 est un samedi. Falsification : rendre `fixture.matchDate` brut casse ces deux lignes.
    expect(screen.getByText(/sam\. 3 oct\./)).toBeInTheDocument();
    expect(screen.queryByText(/2026-10-03/)).toBeNull();
  });
});
