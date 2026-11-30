import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { TeamsEditor } from "@/features/structure/TeamsEditor";

import { useWizardStore } from "../store";
import { WIZARD_TEXTS } from "../texts";
import { PeriodTeams } from "./PeriodTeams";

/**
 * Étape Équipes : le planning de saison monte l'éditeur de « Structure du club » ; une période
 * garde son écran propre.
 */
export function TeamsStep() {
  const mode = useWizardStore((s) => s.mode);
  const calendarEntryId = useWizardStore((s) => s.calendarEntryId);
  // Period mode NEVER renders the seasonal editor (which mutates the base plan) —
  // a null entryId (stale/partial store) shows a recovery hint, not TeamsEditor.
  if ("period" === mode) {
    return calendarEntryId ? <PeriodTeams calendarEntryId={calendarEntryId} /> : <EmptyHint>{WIZARD_TEXTS.periodNotFound}</EmptyHint>;
  }
  return <TeamsEditor structure="edit" canDelete />;
}
