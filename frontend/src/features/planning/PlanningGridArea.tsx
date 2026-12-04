import { AlertTriangle, Lock, Undo2 } from "lucide-react";

import { coachFullName } from "@/shared/lib/coachName";
import { Spinner } from "@/shared/components/ui/spinner";

import { PLANNING_TEXTS } from "./texts";
import { DiagnosticsPanel } from "./DiagnosticsPanel";
import { LocksPanel } from "./LocksPanel";
import { topSeveritySummary } from "./lib/diagnosticsSummary";
import { ClubViewTable } from "./ClubViewTable";
import { SlotDetail } from "./SlotDetail";
import { isSeasonPlanType } from "./lib/versions";
import type { PlanningModel } from "./lib/usePlanningView";
import { WeekGrid } from "./WeekGrid";

/**
 * La zone grille du planning : barre compacte (diagnostics, verrous, annuler), grille ou vue club
 * avec son voile de chargement, et l'aside (verrous manuels, détail du créneau, diagnostics).
 */
export function PlanningGridArea({ p }: { p: PlanningModel }) {
  const {
    selectedCell, selectedSlot, isReadOnly, diagnosticsCollapsed, setDiagnosticsCollapsed, locksPanelOpen, setLocksPanelOpen, diagnostics, embedded, manualLocks, undo, gesturesReadOnly, notLoaded,
    runUndo, busy, slotsBusy, clubModel, model, selectedSlotId, setSelectedSlotId, highlightSlotIds, isFailed, requestToggleLock, lockLens, setLockLens, gridTargetMode, onPickTarget, cancelTarget,
    closedWindows, emphasizeEmpty, socleDeviatedSlots, lookups, openSlot, closeLocksPanel, venues, categoryLabel, constraints, tagTeamIds, removeState, selectedSlotBlock, moveGroupState, moveState,
    selectedSchedule, gesturesBlockedReason, targetMode, armMoveGroup, armMove, removePending, requestRemoveGroup, requestRemoveSlot, selectedSlotBlockId, selectedSlotBlockLabel,
    selectedViaMutualisation, mutualizeAvailable, setMutualizeError, setMutualizeOpen, slots, emptySlots, highlightSlots, focusVenue, validScheduleId, diagnosticsPending,
  } = p;
  const showDetail = null !== selectedCell && null !== selectedSlot;
  // The diagnostics aside only claims grid width when it has content
  // to show: a selected slot's detail, or the (expanded) diagnostics.
  // ⚠ « Déplié » est un état de l'ASIDE, pas une promesse de contenu : c'est
  // l'amorce ci-dessus qui replie l'aside sur une version sans diagnostic. Le
  // rouvrir à la main reste possible et respecté, y compris à vide. Sélectionner
  // un créneau replie les diagnostics (cf. `slotCollapse`) : ils cohabitent alors
  // avec le détail dans l'aside dès qu'on les rouvre — chacun borné à la grille.
  const showDiagnostics = !isReadOnly && !diagnosticsCollapsed;
  const showAside = showDetail || showDiagnostics || locksPanelOpen;
  // Barre repliée : le compte TOTAL + la sévérité la plus haute restent lisibles —
  // replier ne doit rien enterrer (« Diagnostics (6) · 2 erreurs »).
  const topSummary = topSeveritySummary(diagnostics);
  const height = embedded ? "lg:h-[max(calc(100vh-24rem),26rem)]" : "lg:h-[calc(100vh-16rem)]";
  return (
    <div className={`${showAside ? "lg:grid lg:grid-cols-[minmax(0,1fr)_20rem] lg:grid-rows-[minmax(0,1fr)] lg:gap-4" : ""} ${height}`}>
      {/* min-h-0 is essential: without it the flex-1 grid wrapper keeps
          its content height and overflows past the container, spilling
          under the sticky footer (revue #204 — grille coupée en 2). */}
      <div className="relative flex min-h-0 min-w-0 flex-col gap-2 lg:h-full">
        {/* Collapsed panels → compact bar buttons re-open the aside; the grid keeps
            full width until then (user request). Verrous manuels vit À CÔTÉ de
            Diagnostics avec la MÊME affordance (retour fondateur : un clic ouvre,
            le repli du panneau referme — plus de bouton dans la toolbar). */}
        <div className="flex shrink-0 flex-wrap items-center gap-2 self-start empty:hidden">
          {!isReadOnly && diagnosticsCollapsed ? (
            <button
              type="button"
              onClick={() => setDiagnosticsCollapsed(false)}
              className="flex items-center gap-2 rounded-md border border-border px-2 py-1 text-sm hover:bg-muted"
            >
              <AlertTriangle className={`size-4 ${diagnostics.length > 0 ? "text-warning" : "text-muted-foreground"}`} />
              <span>{PLANNING_TEXTS.diagnosticsSystemTitle}{diagnostics.length > 0 ? ` (${diagnostics.length})` : ""}</span>
              {null !== topSummary ? <span className="rounded-full bg-muted px-1.5 text-xs text-muted-foreground">{topSummary}</span> : null}
            </button>
          ) : null}
          {!locksPanelOpen && manualLocks.length > 0 ? (
            <button
              type="button"
              onClick={() => setLocksPanelOpen(true)}
              title={PLANNING_TEXTS.seeManualLocks}
              className="flex items-center gap-2 rounded-md border border-border px-2 py-1 text-sm hover:bg-muted"
            >
              <Lock className="size-4 text-accent" />
              <span>Verrous manuels ({manualLocks.length})</span>
            </button>
          ) : null}
          {/* P2-30 (geste 4) — annuler le dernier geste (profondeur 1, session). */}
          {null !== undo && !gesturesReadOnly && !notLoaded ? (
            <button
              type="button"
              onClick={runUndo}
              disabled={busy}
              className="flex items-center gap-2 rounded-md border border-border px-2 py-1 text-sm hover:bg-muted disabled:opacity-60"
            >
              <Undo2 className="size-4 text-muted-foreground" />
              <span>{PLANNING_TEXTS.undoLastGesture}</span>
            </button>
          ) : null}
        </div>
        <div className="relative min-h-0 min-w-0 flex-1" aria-busy={slotsBusy}>
          {/* Chargement des créneaux : la grille reste en place mais VOILÉE
              (opacité + voile qui CAPTE les clics — `pointer-events-none` sur
              le contenu voilé, le voile lui-même intercepte) + indicateur
              centré. Rien ne « passe au travers » vers une grille périmée. */}
          <div className={slotsBusy ? "pointer-events-none h-full opacity-40 transition-opacity" : "h-full"}>
            {null !== clubModel ? (
              // Une vue différente, les MÊMES gestes : la page passe exactement les
              // mêmes handlers qu'à la grille (P3-20, décision fondateur).
              <ClubViewTable
                model={clubModel}
                selectedSlotId={selectedSlotId}
                onSelectSlot={setSelectedSlotId}
                highlightSlotIds={highlightSlotIds}
                onToggleLock={gesturesReadOnly || isFailed || notLoaded ? undefined : requestToggleLock}
                lockLens={lockLens}
                targetMode={gridTargetMode}
                onPickTarget={onPickTarget}
                onCancelTarget={cancelTarget}
              />
            ) : (
            <WeekGrid
              model={model}
              selectedSlotId={selectedSlotId}
              onSelectSlot={setSelectedSlotId}
              highlightSlotIds={highlightSlotIds}
              // Lecture seule (validé) ou FAILED (pseudo-créneaux sans existence
              // serveur) → pas de bascule : le cadenas reste indicateur passif.
              onToggleLock={gesturesReadOnly || isFailed || notLoaded ? undefined : requestToggleLock}
              lockLens={lockLens}
              // P2-30 — mode cible click-click (jamais sur un planning lecture seule/FAILED).
              targetMode={gridTargetMode}
              onPickTarget={onPickTarget}
              onCancelTarget={cancelTarget}
              // P2-43 volet (v) — les couples fermés de la période : cases vides
              // MARQUÉES (inertes + nommées), jamais offertes en cible.
              closedWindows={closedWindows}
              // P2-44 (PR-2) — après une transcription, les « trous » sont mis en
              // évidence (jamais les cases fermées) pour qu'on voie où combler.
              emphasizeEmpty={emphasizeEmpty}
              // P2-44 (PR-4) — les créneaux qui s'écartent du socle, marqués DANS la grille.
              deviatedSlots={socleDeviatedSlots}
            />
            )}
          </div>
          {slotsBusy ? (
            <div className="absolute inset-0 z-20 flex items-center justify-center rounded-lg bg-background/50" role="status" aria-live="polite">
              <span className="flex items-center gap-2 rounded-md border border-border bg-card px-3 py-2 text-sm font-medium text-muted-foreground shadow-lg">
                <Spinner className="size-4" />
                Chargement des créneaux…
              </span>
            </div>
          ) : null}
        </div>
      </div>
      {showAside ? (
        <div className="mt-4 flex min-h-0 flex-col gap-4 lg:mt-0 lg:h-full">
          {/* PR 3 — le panneau des verrous manuels cohabite dans l'aside (même
              patron que SlotDetail/DiagnosticsPanel) ; sa lentille surligne la grille. */}
          {locksPanelOpen ? (
            <div className="min-h-0 flex-1">
              <LocksPanel
                locks={manualLocks}
                lookups={lookups}
                selectedSlotId={selectedSlotId}
                onSelectSlot={openSlot}
                lensActive={lockLens}
                onToggleLens={() => setLockLens((on) => !on)}
                onCollapse={closeLocksPanel}
              />
            </div>
          ) : null}
          {null !== selectedCell && null !== selectedSlot ? (
            <SlotDetail
              key={selectedSlot.id}
              cell={selectedCell}
              slot={selectedSlot}
              venues={venues}
              categoryLabel={categoryLabel}
              constraints={constraints}
              tagTeamIds={tagTeamIds}
              // La description d'une contrainte NOMME sa cible : on passe les
              // résolveurs de nom équipe/coach depuis les lookups déjà en main.
              teamName={(id) => lookups.teams.get(id)?.name}
              teamMainCoaches={lookups.teamMainCoaches}
              coachName={(id) => {
                const c = lookups.coaches.get(id);
                return undefined === c ? undefined : coachFullName(c);
              }}
              busy={busy}
              // P2-51 PR-6 : sur une séance de bloc, le panneau montre l'état du geste
              // de GROUPE (verdict move-group), sinon celui du déplacement simple. F4 :
              // un retrait bloqué par une génération en cours réutilise le MÊME bandeau
              // « bloqué » (removeState a priorité le temps du blocage).
              moveState={"blocked" === removeState.status ? removeState : null !== selectedSlotBlock ? moveGroupState : moveState}
              // Un pseudo-créneau de réservation (planning FAILED) n'existe pas
              // côté serveur : déplacer/verrouiller le viserait dans le vide.
              periodPlan={null !== selectedSchedule && !isSeasonPlanType(selectedSchedule.planType)}
              readOnly={gesturesReadOnly || isFailed}
              gesturesBlockedReason={gesturesBlockedReason}
              // P2-30 · PR-6 : ce créneau est-il la source du mode cible armé (simple ou groupe) ?
              armed={
                null !== selectedSlotBlock
                  ? targetMode?.kind === "move-group" && targetMode.sourceSlotId === selectedSlot.id
                  : targetMode?.kind === "move" && targetMode.sourceSlotId === selectedSlot.id
              }
              // P2-51 PR-6 (D11) : séance de bloc → « Déplacer le groupe » (compte de membres).
              groupSession={null !== selectedSlotBlock ? { memberCount: selectedSlotBlock.teamIds.length } : null}
              onClose={() => setSelectedSlotId(null)}
              // Même point d'entrée que le cadenas de la grille : la règle
              // RÉSERVATION (confirmation) vit dans `requestToggleLock`, pas ici.
              onToggleLock={() => requestToggleLock(selectedSlot.id)}
              // « Déplacer » arme le mode cible click-click ; sur une séance de bloc, il
              // arme le déplacement de GROUPE (la case source = celle du créneau).
              onArmMove={() =>
                null !== selectedSlotBlock
                  ? armMoveGroup(selectedSlot.id, selectedSlotBlock.id, { venueId: selectedSlot.venueId, dayOfWeek: selectedSlot.dayOfWeek, startTime: selectedSlot.startTime })
                  : armMove(selectedSlot.id)
              }
              // F4 — « Retirer » / « Retirer le groupe » : lance l'essai (dryRun) qui
              // alimente le ConfirmDialog obligatoire. Sur une séance de bloc, c'est tout
              // le groupe (case source = celle du créneau).
              removePending={removePending}
              onRemove={() =>
                null !== selectedSlotBlock
                  ? requestRemoveGroup(selectedSlotBlock.id, { venueId: selectedSlot.venueId, dayOfWeek: selectedSlot.dayOfWeek, startTime: selectedSlot.startTime }, selectedSlotBlock.teamIds.length)
                  : requestRemoveSlot(selectedSlot.id)
              }
              // Lot 2 — « Mutualiser… » (saison comme période / fermeture). Désactivé AVEC
              // motif si la séance est déjà en groupe ; nom du bloc + pastille « via
              // mutualisation » affichés depuis le lien serveur (jamais re-dérivés).
              inBlock={null !== selectedSlotBlockId}
              blockLabel={selectedSlotBlockLabel}
              viaMutualisation={selectedViaMutualisation}
              onMutualize={
                mutualizeAvailable
                  ? () => {
                      setMutualizeError(null);
                      setMutualizeOpen(true);
                    }
                  : undefined
              }
            />
          ) : null}
          {showDiagnostics ? (
            <div className="min-h-[12rem] flex-1">
              <DiagnosticsPanel diagnostics={diagnostics} slots={slots} emptySlots={emptySlots} lookups={lookups} onHighlight={highlightSlots} onFocusVenue={focusVenue} onOpenSlot={openSlot} onCollapse={() => setDiagnosticsCollapsed(true)} openMostSevere={embedded} seedToken={validScheduleId} pending={diagnosticsPending} />
            </div>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}
