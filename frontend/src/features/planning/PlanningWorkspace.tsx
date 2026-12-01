import { GitCompare, Sparkles, X } from "lucide-react";

import { useWizardStore } from "@/features/wizard/store";
import { errorMessage, isBlockerRefusal } from "@/shared/lib/errorMessage";
import { readFailed } from "@/shared/lib/readState";
import { armNavTransition } from "@/shared/stores/navTransitionStore";
import { Button } from "@/shared/components/ui/button";
import { EmptyHint, EmptyState } from "@/shared/components/ui/empty-hint";
import { FilterToggle } from "@/shared/components/ui/filter-toggle";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { Spinner } from "@/shared/components/ui/spinner";

import { PLANNING_TEXTS } from "./texts";
import { CompromiseList } from "./CompromiseList";
import { DriftBanner } from "./DriftBanner";
import { ExportMenu } from "./ExportMenu";
import { GenerationWaiting } from "./GenerationWaiting";
import { PlanningGridArea } from "./PlanningGridArea";
import { PlanningToolbar } from "./PlanningToolbar";
import { ResourceFilter } from "./ResourceFilter";
import { SocleDeviationLoadError, SocleDeviationPanel } from "./SocleDeviationPanel";
import { ToReplaceList } from "./ToReplaceList";
import { capacityShortfallSentence } from "./lib/capacityShortfall";
import { isSeasonPlanType, overlayVersionLabels, versionLabelOf } from "./lib/versions";
import { DAY_ABBR, type PlanningModel } from "./lib/usePlanningView";

/**
 * Le corps du planning sous les bandeaux : état vide, barre d'outils, carence, comparaison, à replacer,
 * bilan par rang, dérive, comblement, bandeaux de geste, puis l'attente de génération ou la grille.
 */
export function PlanningWorkspace({ p }: { p: PlanningModel }) {
  const {
    scoped, scopeVersions, schedules, scopePlanId, validScheduleId, setSelectedScheduleId, viewMode, setViewMode, showGenerationWaiting, regenerateMutation, regenerateOverlayMutation,
    actionBusy, regenerateDisabled, credits, selectedSchedule, loadedVersion, loadedLabel, setSeasonRegenConfirm, setEditedRegenConfirm, launchSeasonRegenerate, setOverlayRegenConfirm,
    setValidateOpen, setReworkOpen, deleteMutation, setLoadConfirmOpen, embedded, slots, venues, exportName, resourceFilter, me, layerOccupancies, resourceGroups, toggleResource,
    clearResourceFilter, capacity, seasonComparisonId, setCompareOpen, toReplace, teamNameOf, venueNameOf, socleDeviationArmed, socleDeviationQuery, socleDeviation, teamInfoOf, openSlot,
    changesOnlyOffered, changesOnly, toggleChangesOnly, shownGridSlots, gesturesReadOnly, driftEntries, armPlace, targetMode, slotLayerId, fillMutation, notLoaded, gesturesBlockedReason,
    setFillBlocker, fillBlocker, allSchedulePlans, displayedPlan, navigate, evictionNotice, compromiseNotice, busy, placeEvictedShortcut, setEvictionNotice, setCompromiseNotice,
    presenceNotice, setPresenceNotice, staleVenueSessions, isFailed, generatedSlots, slotsQuery, slotsBusy,
  } = p;
  return (
    <>
      {scoped && (null === scopeVersions || 0 === scopeVersions.length) ? (
        // Portée sans aucune version : état vide EXPLICITE, jamais un repli sur une version
        // de saison (fail-closed — bug fondateur 2026-08-19). Le lanceur vit à l'étape
        // Génération ; ici on nomme l'absence plutôt que de montrer autre chose.
        <EmptyState title={PLANNING_TEXTS.noPeriodVersionTitle} description={PLANNING_TEXTS.noPeriodVersionDescription} />
      ) : 0 === schedules.length ? (
        <EmptyState title={PLANNING_TEXTS.noPlanning} description={PLANNING_TEXTS.noPlanningDescription} />
      ) : (
        <>
          <div className="mb-4">
            <PlanningToolbar
              schedules={schedules}
              scopePlanId={scopePlanId}
              selectedScheduleId={validScheduleId}
              onSelectSchedule={(id) => {
                armNavTransition(); // GESTE (selecteur de version) arme le voile ; les appels programmatiques non
                setSelectedScheduleId(id);
              }}
              viewMode={viewMode}
              onViewMode={(mode) => {
                armNavTransition(); // GESTE (bascule de vue) arme le voile
                setViewMode(mode);
              }}
              isGenerating={showGenerationWaiting || regenerateMutation.isPending || regenerateOverlayMutation.isPending}
              actionBusy={actionBusy}
              disableRegenerate={regenerateDisabled}
              outputCredits={null === credits ? null : { count: credits.remaining, blocked: !credits.canGenerate }}
              onRegenerate={() => {
                if (null === validScheduleId) {
                  return;
                }
                const select = { onSuccess: (created: { id: string }) => setSelectedScheduleId(created.id) };
                // An overlay "Régénérer" creates a NEW version UNDER its period's plan
                // (ADR-0002 C4); a season plan regenerates from the current structure.
                const overlayPlanId = !isSeasonPlanType(selectedSchedule?.planType) ? selectedSchedule?.schedulePlanId ?? null : null;
                // D1 — le marqueur lu est celui de la version de DÉPART (la chargée en saison, la source
                // en période), jamais celui de la version regardée.
                const departureEdited = true === loadedVersion?.manuallyEditedSinceGeneration;
                if (null === overlayPlanId) {
                  // Une version en échec n'a rien à reprendre : on relance directement.
                  if (undefined !== loadedVersion && null !== loadedLabel && null !== selectedSchedule && loadedVersion.id !== selectedSchedule.id && "COMPLETED" === selectedSchedule.status) {
                    setSeasonRegenConfirm({
                      scheduleId: validScheduleId,
                      viewed: versionLabelOf(schedules, selectedSchedule.id) ?? selectedSchedule.name,
                      loaded: loadedLabel,
                      lockCount: loadedVersion.hardLockCount ?? 0,
                      viewedHasLocks: (selectedSchedule.hardLockCount ?? 0) > 0,
                      canLoad: true === selectedSchedule.capabilities?.canLoad,
                      loadedEdited: departureEdited,
                    });
                    return;
                  }
                  if (departureEdited && null !== loadedLabel) {
                    setEditedRegenConfirm({ label: loadedLabel, launch: { scheduleId: validScheduleId } });
                    return;
                  }
                  launchSeasonRegenerate(validScheduleId);
                  return;
                }
                // V1 — la régénération repart TOUJOURS des données EN COURS (la version SOURCE des
                // verrous). Si on regarde DÉJÀ la source, mutation directe. Sinon, et si une sœur
                // EST la source, on confirme (sans elle, version unique ou source = regardée : direct).
                const source = schedules.find((s) => s.schedulePlanId === overlayPlanId && true === s.isLockSource);
                if (null === selectedSchedule || true === selectedSchedule.isLockSource || undefined === source) {
                  if (departureEdited && null !== loadedLabel) {
                    setEditedRegenConfirm({ label: loadedLabel, launch: { planId: overlayPlanId } });
                    return;
                  }
                  regenerateOverlayMutation.mutate(overlayPlanId, select);
                  return;
                }
                const labels = overlayVersionLabels(schedules, overlayPlanId);
                setOverlayRegenConfirm({
                  planId: overlayPlanId,
                  viewedLabel: labels.get(selectedSchedule.id) ?? selectedSchedule.name,
                  sourceLabel: labels.get(source.id) ?? source.name,
                  sourceShortLabel: versionLabelOf(schedules, source.id) ?? source.name,
                  lockCount: source.hardLockCount ?? 0,
                  sourceEdited: departureEdited,
                });
              }}
              onValidate={() => setValidateOpen(true)}
              onRework={() => setReworkOpen(true)}
              onDelete={() => validScheduleId && deleteMutation.mutate(validScheduleId)}
              onLoad={() => setLoadConfirmOpen(true)}
              embedded={embedded}
              rightSlot={
                null !== validScheduleId && !showGenerationWaiting && slots.length > 0 ? (
                  <ExportMenu
                    scheduleId={validScheduleId}
                    venues={venues}
                    exportName={exportName}
                    screenFilterCount={resourceFilter.length}
                    clubId={me?.club?.id ?? null}
                    occupancyCount={layerOccupancies.length}
                  />
                ) : null
              }
              // Le filtre part en ligne 1, contre le sélecteur de vue dont il porte le
              // libellé (P4-43). ⚠ Il n'est toujours PAS couplé à l'export (le rendu PDF
              // est serveur et ignore tout filtre client) — mais depuis P4-62 l'export
              // ANNONCE son périmètre quand l'écran est filtré : on ne masque jamais ce
              // qu'un export contient.
              filterSlot={<ResourceFilter viewMode={viewMode} groups={resourceGroups} selected={resourceFilter} onToggle={toggleResource} onClear={clearResourceFilter} />}
            />
          </div>

          {/* P2-44 (PR-4) — le compteur de carence : au démarrage d'une FERMETURE, une phrase
              factuelle et neutre dit combien de places manquent (jamais une alarme). Statique
              (pas d'aria-live) : elle est là dès l'arrivée, elle ne s'annonce pas. Rien si la
              capacité n'est pas connue (aucun payload). */}
          {null !== capacity ? (
            <p className="mb-4 rounded-md border border-border bg-muted/40 px-3 py-2 text-sm tabular-nums">{capacityShortfallSentence(capacity.demand, capacity.offer)}</p>
          ) : null}

          {/* P2-44 (PR-2) — après une transcription depuis le socle : la comparaison avec le
              planning de saison (consultation) et la liste « à replacer » servie par la route.
              Le bouton apparaît dès qu'un socle est consultable ; le panneau, quand la route a
              renvoyé des séances non reprises (session d'écran — voir ToReplaceList). */}
          {null !== seasonComparisonId ? (
            <div className="mb-4">
              <Button variant="outline" size="sm" onClick={() => setCompareOpen(true)}>
                <GitCompare className="size-4" />
                Comparer avec la saison
              </Button>
            </div>
          ) : null}
          {null !== toReplace && toReplace.length > 0 ? (
            <ToReplaceList entries={toReplace} teamName={teamNameOf} venueName={venueNameOf} />
          ) : null}

          {/* P2-44 PR-5 / fermetures PR A — le BILAN PAR RANG vs le socle, SERVI par la route ; il
              s'AJOUTE à « à replacer » (décision fondateur : les deux affichés). Un échec de lecture
              se dit ici (jamais en toast) ; le filtre de la grille vit sous le bilan. */}
          {socleDeviationArmed && readFailed(socleDeviationQuery) ? <SocleDeviationLoadError error={socleDeviationQuery.error} onRetry={() => void socleDeviationQuery.refetch()} /> : null}
          {null !== socleDeviation ? <SocleDeviationPanel key={validScheduleId} deviation={socleDeviation} teamOf={teamInfoOf} venueName={venueNameOf} onSelectSlot={openSlot} /> : null}
          {changesOnlyOffered ? (
            <div className="mb-4 flex flex-col gap-1">
              <FilterToggle checked={changesOnly} onChange={toggleChangesOnly}>
                {PLANNING_TEXTS.changesOnly}
              </FilterToggle>
              {changesOnly && 0 === shownGridSlots.length ? <EmptyHint>{PLANNING_TEXTS.changesOnlyEmpty}</EmptyHint> : null}
            </div>
          ) : null}

          {/* P2-30 (geste 3) — les équipes à la dérive : un clic ARME le placement (mode cible).
              COMPLETED + modifiable seulement. */}
          {!showGenerationWaiting && !gesturesReadOnly ? (
            <DriftBanner
              entries={driftEntries}
              teamName={teamNameOf}
              onPlace={armPlace}
              activeTeamId={targetMode?.kind === "place" ? targetMode.teamId : null}
            />
          ) : null}

          {/* P2-44 PR-3 (ADR-0004) — LE COMBLEMENT : sur une version de PÉRIODE qui a des séances
              à replacer (le prédicat SERVI de la dérive, jamais recomposé ici), un solve PARTIEL
              qui FIGE le placé et ne place que les trous. Outil d'appoint — « Régénérer » (solve
              complet) reste dans la barre d'outils. La V+1 est sélectionnée à la réussite ; les
              refus (409/422) sont servis et affichés par le hook. */}
          {!showGenerationWaiting && !gesturesReadOnly && null !== slotLayerId && driftEntries.length > 0 ? (
            <div className="mb-4 flex flex-wrap items-center gap-2">
              <Button
                size="sm"
                variant="outline"
                disabled={null === validScheduleId || fillMutation.isPending || notLoaded || (null !== credits && !credits.canGenerate)}
                disabledReason={gesturesBlockedReason ?? (null !== credits && !credits.canGenerate ? PLANNING_TEXTS.fillNoCreditLeft : undefined)}
                onClick={() => {
                  if (null === validScheduleId) {
                    return;
                  }
                  const scheduleId = validScheduleId;
                  setFillBlocker(null);
                  fillMutation.mutate(scheduleId, {
                    onSuccess: (created) => setSelectedScheduleId(created.id),
                    onError: (error) => {
                      if (isBlockerRefusal(error)) {
                        void errorMessage(error).then((reason) => setFillBlocker({ scheduleId, reason }));
                      }
                    },
                  });
                }}
              >
                <Sparkles className="size-4" />
                {`${PLANNING_TEXTS.fillAutomatically}${null !== credits ? ` (${credits.remaining})` : ""}`}
              </Button>
              <span className="text-xs text-muted-foreground">{null !== credits && !credits.canGenerate ? PLANNING_TEXTS.fillNoCreditLeft : PLANNING_TEXTS.fillHint}</span>
              {null !== fillBlocker && fillBlocker.scheduleId === validScheduleId ? (
                <NoticeBanner tone="warning" role="alert" className="w-full" message={PLANNING_TEXTS.fillBlocked(fillBlocker.reason)}>
                  <Button
                    size="sm"
                    variant="outline"
                    className="mt-2 border-foreground/40 bg-card"
                    onClick={() => {
                      const entryId = (allSchedulePlans ?? []).find((plan) => plan.id === displayedPlan?.id)?.calendarEntryId;
                      if (entryId) {
                        setSelectedScheduleId(null);
                        useWizardStore.getState().startPeriodMode(entryId);
                        navigate("/wizard?step=recap");
                      }
                    }}
                  >
                    {PLANNING_TEXTS.seeRecap}
                  </Button>
                </NoticeBanner>
              ) : null}
            </div>
          ) : null}

          {/* P2-30 (geste 2) + P2-32 (geste 3) — UN SEUL bandeau combiné : en tête le raccourci
              d'éviction (remettre l'évincée sur la case libérée — le toast n'a pas d'action), et
              dessous les compromis NOMMÉS du dernier geste écrit. Le close efface les deux ; le
              geste suivant / le changement de version les remplacent. */}
          {null !== evictionNotice || null !== compromiseNotice ? (
            <NoticeBanner tone="accent" role="status" className="mb-4">
              <div className="flex flex-wrap items-center gap-3">
                {null !== evictionNotice ? (
                  <>
                    <span className="text-foreground">
                      <span className="font-medium">{teamNameOf(evictionNotice.evicted.teamId)}</span> est à replacer.
                    </span>
                    <Button size="sm" variant="outline" disabled={busy} onClick={placeEvictedShortcut}>
                      Remettre {teamNameOf(evictionNotice.evicted.teamId)} sur {DAY_ABBR.get(evictionNotice.freed.dayOfWeek) ?? "?"} {evictionNotice.freed.startTime}
                    </Button>
                  </>
                ) : (
                  <span className="font-medium text-foreground">
                    {compromiseNotice?.length} compromis sur ce geste
                  </span>
                )}
                <button
                  type="button"
                  onClick={() => {
                    setEvictionNotice(null);
                    setCompromiseNotice(null);
                  }}
                  aria-label={PLANNING_TEXTS.ignore}
                  className="ml-auto rounded p-1 text-muted-foreground hover:text-foreground"
                >
                  <X className="size-4" />
                </button>
              </div>
              {null !== compromiseNotice ? <CompromiseList compromises={compromiseNotice} /> : null}
            </NoticeBanner>
          ) : null}

          {/* F4 — après un retrait, les présences « garder ses créneaux de saison » que le trou
              n'honore plus : message composé CÔTÉ SERVEUR, affiché VERBATIM (jamais redérivé). */}
          {null !== presenceNotice ? (
            <NoticeBanner tone="warning" role="status" className="mb-4">
              <div className="flex items-start gap-3">
                <ul className="flex min-w-0 flex-col gap-1 text-foreground">
                  {presenceNotice.map((p) => (
                    <li key={p.teamId}>{p.message}</li>
                  ))}
                </ul>
                <button
                  type="button"
                  onClick={() => setPresenceNotice(null)}
                  aria-label={PLANNING_TEXTS.ignore}
                  className="ml-auto shrink-0 rounded p-1 text-muted-foreground hover:text-foreground"
                >
                  <X className="size-4" />
                </button>
              </div>
            </NoticeBanner>
          ) : null}

          {/* Ce planning a été généré quand un gymnase servait encore la période : ses
              séances restent affichées ET exportées, mais elles ne décrivent plus la
              période telle qu'elle est réglée. On le dit plutôt que de les escamoter. */}
          {!showGenerationWaiting && staleVenueSessions > 0 ? (
            <NoticeBanner
              tone="warning"
              className="mb-3"
              message={`${staleVenueSessions} séance(s) de ce planning sont placées dans un gymnase désactivé depuis pour cette période — régénérez-la pour qu'elles en sortent.`}
            />
          ) : null}

          {/* Génération en échec : la grille ne montre que les RÉSERVATIONS (pseudo-créneaux
              lecture seule) — on le dit, sinon elles passeraient pour un planning généré.
              Et l'export ne les contient pas : il rend les créneaux du serveur. */}
          {!showGenerationWaiting && isFailed && slots.length > 0 && 0 === generatedSlots.length ? (
            <NoticeBanner
              tone="destructive"
              className="mb-3"
              message={PLANNING_TEXTS.generationFailedNoSlots}
            />
          ) : null}

          {showGenerationWaiting ? (
            <GenerationWaiting />
          ) : 0 === slots.length ? (
            isFailed ? (
              <EmptyState title={PLANNING_TEXTS.generationFailed} description={PLANNING_TEXTS.generationFailedDescription} />
            ) : readFailed(slotsQuery) ? (
              // UXS-09 — la lecture des créneaux a échoué SANS cache : « Réessayer », jamais le
              // « Planning vide » menteur (doctrine readState — `isFetching` retombe à false sur erreur).
              <div className="flex h-64 items-center justify-center rounded-lg border border-border bg-card">
                <LoadErrorHint onRetry={() => void slotsQuery.refetch()} />
              </div>
            ) : slotsBusy ? (
              // PREMIER chargement d'une version (aucune donnée précédente à voiler) : « Planning
              // vide » MENTIRAIT tant que la requête n'a pas répondu. On affiche l'état de
              // chargement — même indicateur que le voile de la grille — jusqu'au verdict. Une
              // fois la réponse arrivée et RÉELLEMENT vide, `slotsBusy` retombe → « Planning vide ».
              <div className="flex h-64 items-center justify-center rounded-lg border border-border bg-card" role="status" aria-busy="true" aria-live="polite">
                <span className="flex items-center gap-2 text-sm font-medium text-muted-foreground">
                  <Spinner className="size-4" />
                  Chargement des créneaux…
                </span>
              </div>
            ) : (
              <EmptyState title={PLANNING_TEXTS.emptyPlanningTitle} description={PLANNING_TEXTS.emptyPlanningDescription} />
            )
          ) : (
            // grid-rows-[minmax(0,1fr)] gives the single row a DEFINITE size (the
            // container height) — with the default `auto` row the children's h-full
            // cannot resolve, the WeekGrid lays out at full content height and
            // overflows the page instead of scrolling internally.
            //
            // The right column only exists when there is something to show: the
            // slot-detail panel (opened on click) or, for an editable planning,
            // the diagnostics. In read-only consultation with no slot selected the
            // grid takes the full width; closing the panel returns to full width.
            <PlanningGridArea p={p} />
          )}
        </>
      )}
    </>
  );
}
