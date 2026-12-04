import { AlertTriangle } from "lucide-react";

import { Button } from "@/shared/components/ui/button";

import type { SchedulePlan } from "./api";
import { COCKPIT_TEXTS } from "./texts";

/**
 * Carte de l'accueil d'un planning que le serveur marque « à revoir » (`plan.structureChanged`, planning de saison
 * compris ; jamais une période terminée) : la structure du club a changé. Titrée du nom du planning servi. Lot 12 : plus
 * de « J'ai vu » (seuls « Ne pas retravailler le planning » et une génération réussie éteignent la marque) ; « Voir le
 * planning » ouvre la version retenue du plan, pour tous les rôles.
 */
export function StructureChangedCard({ plan, onView }: { plan: SchedulePlan; onView: (scheduleId: string) => void }) {
  const chosenScheduleId = plan.chosenScheduleId;

  return (
    <div className="rounded-md border border-border p-3">
      <div className="flex items-start gap-2">
        <span className="mt-0.5">
          <AlertTriangle className="size-4 text-warning" />
        </span>
        <div className="min-w-0 flex-1">
          <p className="line-clamp-2 text-sm font-medium">{plan.name}</p>
          <p className="text-xs text-muted-foreground">{COCKPIT_TEXTS.structureChangedNotice}</p>
        </div>
      </div>
      {null === chosenScheduleId ? null : (
        <div className="mt-2 flex justify-end">
          <Button variant="outline" size="sm" onClick={() => onView(chosenScheduleId)}>
            {COCKPIT_TEXTS.viewPlanning}
          </Button>
        </div>
      )}
    </div>
  );
}
