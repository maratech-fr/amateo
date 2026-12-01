import { ClosureWindowDialog } from "@/features/cockpit/ClosureWindowDialog";
import { useWizardStore } from "@/features/wizard/store";
import { readFailed, readLoading } from "@/shared/lib/readState";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { toast } from "@/shared/stores/toastStore";

import { PLANNING_TEXTS } from "./texts";
import { EvictConfirmDialog, type EvictDialogPhase } from "./EvictConfirmDialog";
import { MutualizeDialog } from "./MutualizeDialog";
import { DropActionMenu } from "./DropActionMenu";
import { MutualizeAtCaseDialog } from "./MutualizeAtCaseDialog";
import { GenerationInProgressError, MutualizationRefusedError } from "./api";
import { SeasonComparisonModal } from "./SeasonComparisonModal";
import { ApplyPendingChangesDialog, ValidateDialog } from "./ValidateDialog";
import { isSeasonPlanType } from "./lib/versions";
import { DAY_ABBR, type PlanningModel } from "./lib/usePlanningView";

/** Les dialogues du planning : valider, appliquer, déverrouiller, évincer, déposer, retirer, régénérer, comparer, mutualiser, fenêtre de fermeture. */
export function PlanningDialogs({ p }: { p: PlanningModel }) {
  const {
    validateOpen, diagnostics, missingSessions, selectedSchedule, validateMutation, orphanImpact, announcement, setValidateOpen, validate, applyOpen, pendingImpact, applyMutation, setApplyOpen,
    applyPending, pendingUnlockSlotId, lockMutation, setPendingUnlockSlotId, evictDialog, teamNameOf, busy, confirmEvict, retryEvictDryRun, setEvictDialog, dropMenu, chooseTakePlace,
    chooseSwap, chooseMutualize, closeDropMenu, swapDialog, confirmSwap, retrySwapDryRun, setSwapDialog, mutualizeAtCaseDialog, mutualizeAtCaseMutation, mutualizeAtCaseError,
    setMutualizeAtCaseDialog, doMutualizeAtCase, removeConfirm, confirmRemove, cancelRemove, reworkOpen, displayedPlanName, pendingChanges, rework, setReworkOpen, backToInForceOpen,
    seasonInForce, loadMutation, setSelectedScheduleId, setBackToInForceOpen, loadConfirmOpen, unsavedSettingsLost, validScheduleId, setLoadConfirmOpen, seasonRegenConfirm,
    setSeasonRegenConfirm, regenerateMutation, setSessionLaunchedScheduleId, overlayRegenConfirm, setOverlayRegenConfirm, regenerateOverlayMutation, editedRegenConfirm,
    setEditedRegenConfirm, launchSeasonRegenerate, compareOpen, seasonComparisonId, viewMode, setCompareOpen, mutualizeOpen, selectedSlot, mutualizeAvailable, teams, tiers, slots,
    isSocle, venueNameOf, mutualizeMutation, mutualizeError, setMutualizeOpen, setMutualizeError, datesPlan, setDatesPlan, navigate,
  } = p;
  return (
    <>
      {validateOpen ? (
        <ValidateDialog
          hasAlerts={diagnostics.length > 0}
          missingSessions={missingSessions}
          siblingCount={selectedSchedule?.capabilities?.versionsDeletedOnValidate ?? 0}
          busy={validateMutation.isPending}
          orphan={orphanImpact}
          announcement={announcement}
          isSeason={isSeasonPlanType(selectedSchedule?.planType)}
          onCancel={() => setValidateOpen(false)}
          onConfirm={() => validate()}
        />
      ) : null}

      {applyOpen ? (
        <ApplyPendingChangesDialog
          impact={pendingImpact.data}
          loading={readLoading(pendingImpact)}
          failed={readFailed(pendingImpact)}
          busy={applyMutation.isPending}
          onRetry={() => void pendingImpact.refetch()}
          onCancel={() => setApplyOpen(false)}
          onConfirm={applyPending}
        />
      ) : null}

      <ConfirmDialog
        open={null !== pendingUnlockSlotId}
        title={PLANNING_TEXTS.unlockReservedTitle}
        description={PLANNING_TEXTS.unlockReservedDescription}
        confirmLabel={PLANNING_TEXTS.unlock}
        onConfirm={() => {
          if (null !== pendingUnlockSlotId) {
            lockMutation.mutate({ id: pendingUnlockSlotId, lockLevel: "NONE" });
          }
          setPendingUnlockSlotId(null);
        }}
        onCancel={() => setPendingUnlockSlotId(null)}
      />

      {/* P2-30 (D6) + P2-32 — évincer un créneau occupé ouvre une modale alimentée par un ESSAI
          (dry-run) : « Vérification… », puis le verdict (compromis nommés / motifs de refus)
          AVANT toute écriture. Le déplacement réel ne part qu'à la confirmation d'un essai accepté. */}
      <EvictConfirmDialog
        open={null !== evictDialog}
        phase={(evictDialog?.phase ?? "checking") as EvictDialogPhase}
        occupantName={null !== evictDialog ? (null !== evictDialog.targetSlot.sharedTrainingBlockId ? "le groupe" : teamNameOf(evictDialog.targetSlot.teamId)) : ""}
        occupantIsGroup={null !== evictDialog && null !== evictDialog.targetSlot.sharedTrainingBlockId}
        compromises={null !== evictDialog && "accepted" === evictDialog.phase ? evictDialog.compromises : []}
        violations={null !== evictDialog && "refused" === evictDialog.phase ? evictDialog.violations : []}
        failureKind={null !== evictDialog && "failed" === evictDialog.phase ? evictDialog.failureKind : "timeout"}
        busy={busy}
        onConfirm={confirmEvict}
        onRetry={retryEvictDryRun}
        onClose={() => setEvictDialog(null)}
      />

      {/* Lot 2 — MENU À 3 CHOIX sur un dépôt vers une case occupée (chemin déplacement) : Prendre sa
          place (éviction) / Échanger / Mutualiser. Un choix impossible est désactivé AVEC son motif. */}
      <DropActionMenu
        open={null !== dropMenu}
        occupantName={dropMenu?.occupantName ?? ""}
        disabled={dropMenu?.disabled ?? {}}
        onTakePlace={chooseTakePlace}
        onSwap={chooseSwap}
        onMutualize={chooseMutualize}
        onClose={closeDropMenu}
      />

      {/* Lot 2 — VERDICT d'un ÉCHANGE (« Échanger » du menu) : même dialogue que l'éviction, variante
          `swap` (titre/texte/bouton), alimenté par un essai (dry-run) qui NOMME le verdict avant d'écrire. */}
      <EvictConfirmDialog
        open={null !== swapDialog}
        kind="swap"
        phase={(swapDialog?.phase ?? "checking") as EvictDialogPhase}
        occupantName={null !== swapDialog ? (null !== swapDialog.targetSlot.sharedTrainingBlockId ? "le groupe" : teamNameOf(swapDialog.targetSlot.teamId)) : ""}
        occupantIsGroup={null !== swapDialog && null !== swapDialog.targetSlot.sharedTrainingBlockId}
        compromises={null !== swapDialog && "accepted" === swapDialog.phase ? swapDialog.compromises : []}
        violations={null !== swapDialog && "refused" === swapDialog.phase ? swapDialog.violations : []}
        failureKind={null !== swapDialog && "failed" === swapDialog.phase ? swapDialog.failureKind : "timeout"}
        busy={busy}
        onConfirm={confirmSwap}
        onRetry={retrySwapDryRun}
        onClose={() => setSwapDialog(null)}
      />

      {/* Lot 2 — MUTUALISER depuis le dépôt (rejoindre / fusion) : confirmer que les deux côtés
          forment une séance commune ; le serveur reste seul juge (refus 422 affiché tel quel). */}
      {null !== mutualizeAtCaseDialog ? (
        <MutualizeAtCaseDialog
          sourceName={mutualizeAtCaseDialog.sourceName}
          occupantName={mutualizeAtCaseDialog.occupantName}
          teamCount={mutualizeAtCaseDialog.teamCount}
          busy={mutualizeAtCaseMutation.isPending}
          error={mutualizeAtCaseError}
          onClose={() => setMutualizeAtCaseDialog(null)}
          onConfirm={doMutualizeAtCase}
        />
      ) : null}

      {/* F4 — « Vider un créneau » : ConfirmDialog OBLIGATOIRE, alimenté par l'essai (dryRun) qui a
          NOMMÉ les conséquences. Le texte dit la/les séance(s) à replacer, le verrou perdu si la
          séance était verrouillée, les N équipes d'un groupe et, verbatim, les présences de saison
          que le retrait n'honore plus. Confirmer lance le geste RÉEL. */}
      <ConfirmDialog
        open={null !== removeConfirm}
        destructive
        title={null !== removeConfirm && "group" === removeConfirm.kind ? "Retirer le groupe ?" : "Retirer cette séance ?"}
        confirmLabel={null !== removeConfirm && "group" === removeConfirm.kind ? "Retirer le groupe" : "Retirer"}
        confirmDisabled={busy}
        description={
          null === removeConfirm ? null : "slot" === removeConfirm.kind ? (
            <div className="flex flex-col gap-2">
              <p>
                Retirer <span className="font-medium text-foreground">{teamNameOf(removeConfirm.removed.teamId)}</span> de{" "}
                {DAY_ABBR.get(removeConfirm.removed.dayOfWeek) ?? "?"} {removeConfirm.removed.startTime} ? Cette séance sera à replacer.
              </p>
              {"NONE" !== removeConfirm.lockLevel ? <p>{PLANNING_TEXTS.lockWillBeLost}</p> : null}
              {removeConfirm.unmetPresence.map((p) => (
                <p key={p.teamId}>{p.message}</p>
              ))}
            </div>
          ) : (
            <div className="flex flex-col gap-2">
              <p>
                Retirer le groupe ({removeConfirm.memberCount} équipe{removeConfirm.memberCount > 1 ? "s" : ""}) ? Les séances du groupe seront à replacer.
              </p>
              <p>Retire les {removeConfirm.memberCount} équipes du groupe.</p>
              {removeConfirm.unmetPresence.map((p) => (
                <p key={p.teamId}>{p.message}</p>
              ))}
            </div>
          )
        }
        onConfirm={confirmRemove}
        onCancel={cancelRemove}
      />

      {/* Lot 5 — « Retravailler » : une copie de travail naît de la version en vigueur, qui le reste. */}
      <ConfirmDialog
        open={reworkOpen}
        destructive={false}
        title={PLANNING_TEXTS.reworkTitle(displayedPlanName ?? PLANNING_TEXTS.thisPlanningFallback)}
        description={
          <>
            <p>{PLANNING_TEXTS.reworkDescription}</p>
            {true === pendingChanges.data?.pending ? <p className="mt-2">{PLANNING_TEXTS.reworkKeepsPending}</p> : null}
          </>
        }
        confirmLabel={PLANNING_TEXTS.rework}
        onConfirm={rework}
        onCancel={() => setReworkOpen(false)}
      />

      {/* Lot 5 — « Revenir au planning en vigueur » : les réglages reviennent à ceux de la version en vigueur. */}
      <ConfirmDialog
        open={backToInForceOpen}
        title={PLANNING_TEXTS.backToInForceTitle}
        description={PLANNING_TEXTS.backToInForceDescription}
        confirmLabel={PLANNING_TEXTS.backToInForce}
        onConfirm={() => {
          if (null !== seasonInForce) {
            loadMutation.mutate(seasonInForce.id, { onSuccess: (loaded) => setSelectedScheduleId(loaded.id) });
          }
          setBackToInForceOpen(false);
        }}
        onCancel={() => setBackToInForceOpen(false)}
      />

      {/* « Charger cette version », tout plan : les réglages du plan reviennent à ceux de la version. Il ne
          détruit que des réglages non générés : le dialogue le dit, et ne se dit destructif que dans ce cas. */}
      <ConfirmDialog
        open={loadConfirmOpen}
        title={PLANNING_TEXTS.loadVersionTitle}
        description={
          <>
            <p>{PLANNING_TEXTS.loadVersionDescription}</p>
            {unsavedSettingsLost ? <p className="mt-2">{PLANNING_TEXTS.loadVersionUnsavedLost}</p> : null}
          </>
        }
        confirmLabel={PLANNING_TEXTS.load}
        destructive={unsavedSettingsLost}
        onConfirm={() => {
          if (null !== validScheduleId) {
            loadMutation.mutate(validScheduleId, { onSuccess: (loaded) => setSelectedScheduleId(loaded.id) });
          }
          setLoadConfirmOpen(false);
        }}
        onCancel={() => setLoadConfirmOpen(false)}
      />

      {/* Régénérer en regardant une AUTRE version que la chargée : une nouvelle version naît depuis la
          chargée, rien n'est détruit (destructive={false} EXPLICITE, le défaut du composant étant true). */}
      <ConfirmDialog
        open={null !== seasonRegenConfirm}
        title={PLANNING_TEXTS.regenerateFromCurrentTitle}
        destructive={false}
        description={
          null === seasonRegenConfirm ? null : (
            <>
              <p>{PLANNING_TEXTS.regenerateFromLoadedDescription({ viewed: seasonRegenConfirm.viewed, loaded: seasonRegenConfirm.loaded, lockCount: seasonRegenConfirm.lockCount, viewedHasLocks: seasonRegenConfirm.viewedHasLocks, canLoad: seasonRegenConfirm.canLoad })}</p>
              {seasonRegenConfirm.loadedEdited ? <p className="mt-2">{PLANNING_TEXTS.regenerateLoadedEditedNote(seasonRegenConfirm.loaded)}</p> : null}
            </>
          )
        }
        confirmLabel={PLANNING_TEXTS.regenerateFromLoadedConfirm(seasonRegenConfirm?.loaded ?? "")}
        onConfirm={() => {
          if (null === seasonRegenConfirm) {
            return;
          }
          const { scheduleId, loaded } = seasonRegenConfirm;
          setSeasonRegenConfirm(null);
          regenerateMutation.mutate(scheduleId, {
            onSuccess: (created) => {
              setSessionLaunchedScheduleId(created.id);
              setSelectedScheduleId(created.id);
              toast.success(PLANNING_TEXTS.regenerateFromLoadedToast(loaded));
            },
          });
        }}
        onCancel={() => setSeasonRegenConfirm(null)}
      />

      {/* V1 — régénérer un overlay en regardant une AUTRE version que la source : on confirme que la
          régénération repartira des DONNÉES EN COURS (la source), pas de la version regardée. NON
          destructif (une nouvelle version naît, rien n'est détruit) — destructive={false} EXPLICITE,
          le défaut du composant étant true. */}
      <ConfirmDialog
        open={null !== overlayRegenConfirm}
        title={PLANNING_TEXTS.regenerateFromCurrentTitle}
        destructive={false}
        description={
          null === overlayRegenConfirm ? null : (
            <>
              Vous regardez la version {overlayRegenConfirm.viewedLabel}, mais les données en cours sont celles de la version {overlayRegenConfirm.sourceLabel}. La régénération repartira de la version {overlayRegenConfirm.sourceLabel} ({overlayRegenConfirm.lockCount} verrou{overlayRegenConfirm.lockCount > 1 ? "s" : ""}). Pour repartir de la version {overlayRegenConfirm.viewedLabel}, chargez d'abord ses données avec «&nbsp;Charger&nbsp;».
              {overlayRegenConfirm.sourceEdited ? <p className="mt-2">{PLANNING_TEXTS.regenerateLoadedEditedNote(overlayRegenConfirm.sourceShortLabel)}</p> : null}
            </>
          )
        }
        confirmLabel={null === overlayRegenConfirm ? "Régénérer" : `Régénérer depuis la version ${overlayRegenConfirm.sourceLabel}`}
        onConfirm={() => {
          if (null === overlayRegenConfirm) {
            return;
          }
          const planId = overlayRegenConfirm.planId;
          setOverlayRegenConfirm(null);
          regenerateOverlayMutation.mutate(planId, { onSuccess: (created: { id: string }) => setSelectedScheduleId(created.id) });
        }}
        onCancel={() => setOverlayRegenConfirm(null)}
      />

      {/* D1 — la version de départ a été modifiée à la main : régénérer peut déplacer ce qui n'est pas
          verrouillé. Confirmer lance l'appel d'aujourd'hui ; rien n'est détruit (la version reste). */}
      <ConfirmDialog
        open={null !== editedRegenConfirm}
        title={PLANNING_TEXTS.regenerateEditedTitle}
        destructive={false}
        description={null === editedRegenConfirm ? null : PLANNING_TEXTS.regenerateEditedDescription(editedRegenConfirm.label)}
        confirmLabel={PLANNING_TEXTS.regenerateEditedConfirm}
        onConfirm={() => {
          if (null === editedRegenConfirm) {
            return;
          }
          const { launch } = editedRegenConfirm;
          setEditedRegenConfirm(null);
          if ("scheduleId" in launch) {
            launchSeasonRegenerate(launch.scheduleId);
            return;
          }
          regenerateOverlayMutation.mutate(launch.planId, { onSuccess: (created: { id: string }) => setSelectedScheduleId(created.id) });
        }}
        onCancel={() => setEditedRegenConfirm(null)}
      />

      {/* P2-44 (PR-2) — « Comparer avec la saison » : consultation lecture seule du socle pointé. */}
      {compareOpen && null !== seasonComparisonId ? (
        <SeasonComparisonModal seasonScheduleId={seasonComparisonId} viewMode={viewMode} onClose={() => setCompareOpen(false)} />
      ) : null}

      {/* Lot 2 — MUTUALISER depuis la fiche d'une séance (saison comme période / fermeture). La modale
          pré-coche la source (verrouillée), fait choisir les équipes à rattacher + la séance remplacée,
          annonce une activation à 0 séance (hors socle, où ces équipes ne sont pas proposées), et
          affiche un refus 422 tel quel. */}
      {mutualizeOpen && null !== selectedSlot && mutualizeAvailable ? (
        <MutualizeDialog
          anchor={selectedSlot}
          teams={teams}
          tiers={tiers}
          slots={slots}
          isSocle={isSocle}
          teamName={teamNameOf}
          venueName={venueNameOf}
          busy={mutualizeMutation.isPending}
          error={mutualizeError}
          onClose={() => {
            setMutualizeOpen(false);
            setMutualizeError(null);
          }}
          onConfirm={(body) => {
            setMutualizeError(null);
            mutualizeMutation.mutate(
              { id: selectedSlot.id, body },
              {
                onSuccess: () => setMutualizeOpen(false),
                onError: (e) => {
                  // Refus NOMMÉ → la modale le montre (jamais un toast ici) ; un vrai transport est
                  // déjà toasté par le hook, on ferme alors la modale.
                  if (e instanceof MutualizationRefusedError) {
                    setMutualizeError(e.message);
                  } else if (e instanceof GenerationInProgressError) {
                    setMutualizeError("Une génération est en cours pour ce club — réessayez une fois qu'elle est terminée.");
                  } else {
                    setMutualizeOpen(false);
                  }
                },
              },
            );
          }}
        />
      ) : null}
      {/* PR2 — « Modifier les dates » d'une fermeture : modale (restaure le focus au bouton à la fermeture). */}
      {null !== datesPlan ? (
        <ClosureWindowDialog
          plan={{
            id: datesPlan.id,
            startDate: datesPlan.startDate,
            endDate: datesPlan.endDate ?? datesPlan.startDate,
            minEndDate: datesPlan.minEndDate ?? datesPlan.startDate,
            closureTitle: datesPlan.closureTitle ?? datesPlan.name,
          }}
          onClose={() => setDatesPlan(null)}
          onApplied={() => setDatesPlan(null)}
          onOpenConflict={(entryId) => {
            // Chevauchement : ouvrir le planning en place (mode période), en fermant la modale.
            setDatesPlan(null);
            setSelectedScheduleId(null);
            useWizardStore.getState().startPeriodMode(entryId);
            navigate("/wizard");
          }}
        />
      ) : null}
    </>
  );
}
