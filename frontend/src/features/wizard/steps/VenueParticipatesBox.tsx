import type { Venue } from "@/shared/structure/venues";

import type { PlanVenue } from "../api";
import { useUpdatePlanVenue } from "../queries";
import { WIZARD_TEXTS } from "../texts";

/**
 * La case « participe » d'un gymnase dans le planning ouvert (lot 6), planning de saison compris : elle écrit la seule
 * ligne du gymnase dans ce plan et ne touche jamais sa grille.
 */
export function VenueParticipatesBox({ planId, venue, line, disabled }: { planId: string; venue: Venue; line: PlanVenue; disabled: boolean }) {
  const update = useUpdatePlanVenue(planId);

  return (
    <label className="flex items-center gap-1 text-xs text-muted-foreground">
      <input
        type="checkbox"
        checked={line.participates}
        disabled={disabled}
        onChange={(e) => update.mutate({ id: line.id, participates: e.target.checked })}
        aria-label={WIZARD_TEXTS.venueParticipatesAria(venue.name)}
      />
      {WIZARD_TEXTS.venueParticipates}
    </label>
  );
}
