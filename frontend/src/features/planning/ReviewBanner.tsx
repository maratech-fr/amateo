import { Button } from "@/shared/components/ui/button";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";

import { PLANNING_TEXTS } from "./texts";
import type { PlanningModel } from "./lib/usePlanningView";

/**
 * Lot 12 — UN seul bandeau « à revoir » sur `/planning`, de saison comme de période : son message suit `review` servi
 * par `pending-changes` (la structure a changé, ou des réglages attendent), ses gestes suivent `canApply` / `canRework`
 * servis. Aucun bouton n'annule un changement : « Ne pas retravailler le planning » ou « Retravailler ». Un Membre, une
 * saison en lecture seule, une copie de travail ouverte (le serveur sert alors les deux gestes à faux) : le message seul.
 */
export function ReviewBanner({ p }: { p: PlanningModel }) {
  const { pendingChanges, canManage, workingSeason, selectedSchedule, actionBusy, applyMutation, setApplyOpen, setReworkOpen } = p;
  const review = pendingChanges.data?.review ?? null;
  if (null === review) {
    return null;
  }
  const gestures = canManage && true !== workingSeason?.isReadonly;
  const canApply = gestures && true === pendingChanges.data?.canApply;
  // « Retravailler » part de la version en vigueur : offert quand c'est elle qu'on regarde (comme la barre d'outils).
  const canRework = gestures && true === pendingChanges.data?.canRework && true === selectedSchedule?.isChosen;

  return (
    <NoticeBanner tone="warning" role="status" className="mb-4" message={"structure" === review ? PLANNING_TEXTS.structureChangedNotice : PLANNING_TEXTS.pendingChangesBanner}>
      {canApply || canRework ? (
        <div className="flex flex-wrap gap-2">
          {canApply ? (
            <Button size="sm" disabled={actionBusy || applyMutation.isPending} onClick={() => setApplyOpen(true)}>
              {PLANNING_TEXTS.applyPendingChanges}
            </Button>
          ) : null}
          {canRework ? (
            <Button size="sm" variant="outline" className="border-foreground/40 bg-card" disabled={actionBusy} onClick={() => setReworkOpen(true)}>
              {PLANNING_TEXTS.rework}
            </Button>
          ) : null}
        </div>
      ) : null}
    </NoticeBanner>
  );
}
