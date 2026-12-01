import { useEffect } from "react";

import { usePeriodAnchor } from "@/features/cockpit/queries";

import { useWizardStore } from "../store";
import { WIZARD_TEXTS } from "../texts";
import { PeriodAnchorGate } from "./PeriodAnchorGate";

/**
 * Le Wizard d'une période s'ouvre par son entrée de calendrier : le plan de cette entrée se résout ici, puis entre dans
 * le store (`openPlan`). Les étapes ne lisent et n'écrivent que le plan du store ; d'ici là, elles rendent ce composant,
 * qui dit l'état de la résolution (chargement, échec, période sans plan) et n'offre aucun geste.
 */
export function PeriodPlanOpener({ calendarEntryId }: { calendarEntryId: string }) {
  const anchor = usePeriodAnchor(calendarEntryId);
  const openPlan = useWizardStore((s) => s.openPlan);
  const resolved = "period" === anchor.state ? anchor.planId : null;
  useEffect(() => {
    if (null !== resolved) {
      openPlan(resolved);
    }
  }, [resolved, openPlan]);

  return (
    <PeriodAnchorGate anchor={anchor} loadingLabel={WIZARD_TEXTS.periodPlanLoading} errorLabel={WIZARD_TEXTS.periodPlanLoadError}>
      {() => <p className="text-xs text-muted-foreground">{WIZARD_TEXTS.periodPlanLoading}</p>}
    </PeriodAnchorGate>
  );
}
