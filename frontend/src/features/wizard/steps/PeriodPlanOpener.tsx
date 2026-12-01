import { useEffect } from "react";

import { usePeriodAnchor } from "@/features/cockpit/queries";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";

import { useWizardStore } from "../store";
import { WIZARD_TEXTS } from "../texts";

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

  if ("failed" === anchor.state) {
    return <LoadErrorHint onRetry={anchor.retry}>{WIZARD_TEXTS.periodPlanLoadError}</LoadErrorHint>;
  }
  // Réglé SANS plan : ce n'est pas un chargement. L'annoncer comme tel donnait un spinner éternel ; on dit l'état réel,
  // qui a son propre geste (Adapter la période).
  if ("absent" === anchor.state) {
    return <p className="text-xs text-muted-foreground">Cette période n’a pas encore d’espace de travail — utilisez « Adapter » sur la période pour en créer un.</p>;
  }

  return <p className="text-xs text-muted-foreground">{WIZARD_TEXTS.periodPlanLoading}</p>;
}
