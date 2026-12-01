import { armNavTransition } from "@/shared/stores/navTransitionStore";
import { Button } from "@/shared/components/ui/button";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";

import { PLANNING_TEXTS } from "./texts";
import { PlacedAbsencesNotice } from "./PlacedAbsencesNotice";
import { PlacedConflictsNotice } from "./PlacedConflictsNotice";
import { PlacedRelaysNotice } from "./PlacedRelaysNotice";
import { stalenessMessage } from "./lib/staleness";
import { StructureChangedBanner } from "./StructureChangedBanner";
import { ClosureStalePlanBanners } from "./StalePlanBanner";
import { isSeasonPlanType, versionLabelOf } from "./lib/versions";
import type { PlanningModel } from "./lib/usePlanningView";

/** Les bandeaux sous l'en-tête du planning (périmé, structure, en attente, version, absences, conflits, relais). */
export function PlanningBanners({ p }: { p: PlanningModel }) {
  const {
    showGenerationWaiting, selectedSchedule, structureChanged, isReadOnly, notLoaded, structureMarked, structurePlanId, canManage, pendingChanges, seasonInForce, coldPending,
    actionBusy, applyMutation, setApplyOpen, regenerateDisabled, launchSeasonRegenerate, setBackToInForceOpen, allSchedulePlans, displayedPlan, entryConflicts,
    showNotLoadedBanner, loadedVersion, loadedLabel, schedules, loadBlockedReason, setSelectedScheduleId, laterVersionId, openWorkVersionId, displayed,
    validScheduleId, displayedConflicts, embedded, scoped, placedConflicts,
  } = p;
  return (
    <>
      {/* Planning PÉRIMÉ (pas faux) : retouché à la main (F2b), OU sa structure a changé depuis la
          génération — l'empreinte servie par le backend diverge du snapshot figé (P4-266, une seule
          cause pour contraintes/gymnases/coachs/équipes/…). UNE seule bannière qui nomme sa/ses
          cause(s). Un planning VALIDÉ (lecture seule) est MUET (décision fondateur) : stalenessMessage
          rend null. Voir lib/staleness. */}
      {(() => {
        const stale = showGenerationWaiting || null === selectedSchedule
          ? null
          : stalenessMessage({
            manuallyEdited: true === selectedSchedule.manuallyEditedSinceGeneration,
            structureChanged,
            readOnly: isReadOnly,
            notLoaded,
            structureMarked,
          });
        return null === stale ? null : <NoticeBanner tone="warning" className="mb-4" message={stale} />;
      })()}

      {/* Bulle, PR 2 — « La structure du club a changé : ce planning est à revoir. », planning validé compris. */}
      {!showGenerationWaiting && structureMarked && null !== structurePlanId ? <StructureChangedBanner planId={structurePlanId} canManage={canManage} /> : null}

      {/* Lot 5 — des modifications attendent la validation du planning de saison (réglages froids changés depuis
          la version en vigueur, ou une version de travail chargée) : annoncé sur l'écran de la version en vigueur. */}
      {!showGenerationWaiting && true === pendingChanges.data?.pending ? (
        <NoticeBanner tone="warning" role="status" className="mb-4" message={PLANNING_TEXTS.pendingChangesBanner}>
          {canManage && null !== seasonInForce ? (
            <div className="flex flex-wrap gap-2">
              {coldPending ? (
                <Button size="sm" disabled={actionBusy || applyMutation.isPending} onClick={() => setApplyOpen(true)}>
                  {PLANNING_TEXTS.applyPendingChanges}
                </Button>
              ) : null}
              {coldPending ? (
                <Button size="sm" variant="outline" className="border-foreground/40 bg-card" disabled={actionBusy || regenerateDisabled} onClick={() => launchSeasonRegenerate(seasonInForce.id)}>
                  {PLANNING_TEXTS.regenerate}
                </Button>
              ) : null}
              <Button size="sm" variant="outline" className="border-foreground/40 bg-card" disabled={actionBusy} onClick={() => setBackToInForceOpen(true)}>
                {PLANNING_TEXTS.backToInForce}
              </Button>
            </div>
          ) : null}
        </NoticeBanner>
      ) : null}

      {/* Fermetures de gymnase (C5) — une fermeture DÉCLARÉE qui touche ce plan de période le rend
          périmé : bandeau distinct de `stalenessMessage`, armé depuis l'entrée du plan affiché. */}
      {showGenerationWaiting ? null : <ClosureStalePlanBanners
          planEntryId={(allSchedulePlans ?? []).find((plan) => plan.id === displayedPlan?.id)?.calendarEntryId ?? null}
          closureConstraintIds={(entryConflicts.data?.closures ?? []).map((c) => c.constraintId)}
        />}

      {/* P4-98 — « version antérieure » : la version affichée n'est pas la dernière COMPLETED de son
          plan. Bandeau NEUTRE (ton muted, distinct du warning « périmé » et de l'accent d'éviction)
          + une seule action, « Ouvrir la dernière version », qui SÉLECTIONNE localement la dernière
          (aucune écriture, aucune redirection). Muet pendant une génération (showGenerationWaiting).
          role="status" : il apparaît de façon asynchrone au changement de version, annoncé poliment. */}
      {!showGenerationWaiting && showNotLoadedBanner && undefined !== loadedVersion && null !== loadedLabel && null !== selectedSchedule ? (
        <NoticeBanner tone="muted" role="status" className="mb-4" message={isSeasonPlanType(selectedSchedule.planType) ? PLANNING_TEXTS.notLoadedBanner(versionLabelOf(schedules, selectedSchedule.id) ?? selectedSchedule.name, loadedLabel, true === selectedSchedule.capabilities?.canLoad, loadBlockedReason) : PLANNING_TEXTS.notSourceBanner(versionLabelOf(schedules, selectedSchedule.id) ?? selectedSchedule.name, loadedLabel, true === selectedSchedule.capabilities?.canLoad)}>
          <Button
            size="sm"
            variant="outline"
            onClick={() => {
              armNavTransition(); // GESTE (ouverture d'une version) arme le voile de changement de page
              setSelectedScheduleId(loadedVersion.id);
            }}
          >
            {isSeasonPlanType(selectedSchedule.planType) ? PLANNING_TEXTS.openLoadedVersion : PLANNING_TEXTS.openSourceVersion}
          </Button>
        </NoticeBanner>
      ) : null}

      {/* « Ouvrir la dernière version » n'a pas de sens sur la version chargée : c'est là qu'on travaille. Lot 5 : sur le
          planning de saison EN VIGUEUR alors qu'une version de travail est chargée, le bandeau le dit et ouvre la version
          de travail (l'étoile). */}
      {!showGenerationWaiting && (null !== laterVersionId || null !== openWorkVersionId) && !showNotLoadedBanner && true !== displayed?.isLiveContext && true !== displayed?.isLockSource ? (
        <NoticeBanner tone="muted" role="status" className="mb-4" message={null !== openWorkVersionId ? PLANNING_TEXTS.inForceWithWorkVersionNotice : PLANNING_TEXTS.earlierVersionNotice}>
          <Button
            size="sm"
            variant="outline"
            onClick={() => {
              armNavTransition(); // GESTE (ouverture d'une version) arme le voile de changement de page
              setSelectedScheduleId(openWorkVersionId ?? laterVersionId);
            }}
          >
            {null !== openWorkVersionId ? PLANNING_TEXTS.openWorkVersion : PLANNING_TEXTS.openLatestVersion}
          </Button>
        </NoticeBanner>
      ) : null}

      {/* P4-269 — « une personne à deux endroits » sur la version EN VIGUEUR (le radar scanne
          toujours la version pointée du plan SEASON) : on ne le montre que quand on REGARDE cette
          version en vigueur (`isReadOnly`), page autonome (ni embarquée, ni en portée période). */}
      {null !== validScheduleId ? <PlacedAbsencesNotice absences={displayedConflicts?.absences ?? []} className="mb-4" /> : null}
      {!embedded && !scoped && isReadOnly ? <PlacedConflictsNotice conflicts={placedConflicts?.conflicts ?? []} className="mb-4" /> : null}
      {!embedded && !scoped && isReadOnly ? <PlacedRelaysNotice relays={placedConflicts?.relays ?? []} className="mb-4" /> : null}
    </>
  );
}
