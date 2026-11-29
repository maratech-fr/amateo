import { useMarkStructureSeen } from "@/features/cockpit/queries";
import { COCKPIT_TEXTS } from "@/features/cockpit/texts";
import { Button } from "@/shared/components/ui/button";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";

import { PLANNING_TEXTS } from "./texts";

/**
 * Chantier « bulle », PR 2 — « La structure du club a changé : ce planning est à revoir. » sur `/planning`, planning
 * validé compris : le serveur marque le plan (`structureChanged`), l'écran l'affiche. « J'ai vu » (gestionnaire) éteint
 * la marque pour tout le club ; un Membre lit le bandeau sans le geste.
 */
export function StructureChangedBanner({ planId, canManage }: { planId: string; canManage: boolean }) {
  const markSeen = useMarkStructureSeen();

  return (
    <NoticeBanner tone="warning" role="status" className="mb-4" message={PLANNING_TEXTS.structureChangedNotice}>
      {canManage ? (
        <div className="flex flex-wrap gap-2">
          <Button size="sm" variant="outline" className="border-foreground/40 bg-card" disabled={markSeen.isPending} onClick={() => markSeen.mutate(planId)}>
            {COCKPIT_TEXTS.seen}
          </Button>
        </div>
      ) : null}
    </NoticeBanner>
  );
}
