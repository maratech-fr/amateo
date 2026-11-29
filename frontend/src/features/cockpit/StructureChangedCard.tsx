import { AlertTriangle } from "lucide-react";

import { Button } from "@/shared/components/ui/button";
import { ManagerOnly } from "@/shared/session/ManagerOnly";

import type { SchedulePlan } from "./api";
import { useMarkStructureSeen } from "./queries";
import { COCKPIT_TEXTS } from "./texts";

/**
 * Carte de l'accueil d'un planning que le serveur marque « à revoir » (`plan.structureChanged`, planning de saison
 * compris ; jamais une période terminée) : la structure du club a changé. Titrée du nom du planning servi. « J'ai vu »
 * est une ÉCRITURE : réservé aux gestionnaires ; un Membre lit la carte.
 */
export function StructureChangedCard({ plan }: { plan: SchedulePlan }) {
  const markSeen = useMarkStructureSeen();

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
      <ManagerOnly>
        <div className="mt-2 flex justify-end">
          <Button variant="ghost" size="sm" aria-label={COCKPIT_TEXTS.seenFor(plan.name)} disabled={markSeen.isPending} onClick={() => markSeen.mutate(plan.id)}>
            {COCKPIT_TEXTS.seen}
          </Button>
        </div>
      </ManagerOnly>
    </div>
  );
}
