import { describe, expect, it } from "vitest";

import type { Fixture } from "../api";
import { isEditableAway } from "./fixtureOrigin";

function fx(over: Partial<Fixture>): Fixture {
  return {
    id: "fx",
    teamId: "t",
    seasonId: "s",
    competitionId: null,
    matchDate: "2026-10-03",
    homeAway: "AWAY",
    opponentLabel: "Adv",
    status: "UNPLACED",
    venueId: null,
    kickoffTime: null,
    externalRef: null,
    fbiVenueLabel: null,
    placementSource: null,
    unplacedReason: null,
    neutralGround: false,
    reviewState: "NEW",
    reviewedAt: null,
    pendingDeviations: [],
    ffbbRencontreId: null,
    suggestedVenueId: null,
    opponentOrganismeCode: null,
    opponentTeamKey: null,
    fbiEcho: null,
    awayTravel: null,
    ...over,
  };
}

// Lot 6, restes A2 : un seul critère, celui du serveur — un match suivi par la fédération (`fbiTracked`) ne se
// modifie pas à la main ; ses références d'import n'entrent plus dans la décision.
describe("isEditableAway", () => {
  it("un extérieur non suivi se modifie, même porteur de références d'import", () => {
    expect(isEditableAway(fx({ homeAway: "AWAY", fbiTracked: false }))).toBe(true);
    expect(isEditableAway(fx({ homeAway: "AWAY", fbiTracked: false, externalRef: "77", ffbbRencontreId: "r-9" }))).toBe(true);
  });
  it("un extérieur suivi par la fédération est en lecture seule, même sans référence d'import", () => {
    expect(isEditableAway(fx({ homeAway: "AWAY", fbiTracked: true, externalRef: null, ffbbRencontreId: null }))).toBe(false);
  });
  it("un domicile n'est jamais concerné par ce chemin", () => {
    expect(isEditableAway(fx({ homeAway: "HOME", fbiTracked: false }))).toBe(false);
  });
});
