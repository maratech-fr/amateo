import { CalendarRange, Pencil, Star } from "lucide-react";

import { FeedbackButton } from "@/shared/feedback/FeedbackButton";
import { DeletePlanningButton } from "@/features/cockpit/DeletePlanningButton";
import { COCKPIT_TEXTS } from "@/features/cockpit/texts";
import { readFailed, readLoading } from "@/shared/lib/readState";
import { StatusPill } from "@/shared/components/ui/badge";
import { Button } from "@/shared/components/ui/button";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { Input } from "@/shared/components/ui/input";
import { PageHeader } from "@/shared/components/ui/page-header";
import { FullPageSpinner } from "@/shared/components/ui/spinner";

import { PLANNING_TEXTS } from "./texts";
import { ScheduleStreamWitness } from "./ScheduleStreamWitness";
import { PlanningBanners } from "./PlanningBanners";
import { PlanningDialogs } from "./PlanningDialogs";
import { PlanningWorkspace } from "./PlanningWorkspace";
import type { ToReplaceEntry } from "./lib/toReplaceReason";
import { isSeasonPlanType } from "./lib/versions";
import { usePlanningData } from "./lib/usePlanningData";
import { usePlanningView } from "./lib/usePlanningView";

/** `embedded` = rendered inside the wizard's Génération step, where the sticky
 *  wizard header + footer eat extra vertical space, so the grid must be shorter.
 *
 *  `scopePlanId` (bug fondateur 2026-08-19) — la PORTÉE d'affichage : non-null ⇒ l'écran
 *  ne montre QUE les versions de ce plan (une période), y atterrit, en tire son titre et sa
 *  toolbar, et ne retombe JAMAIS sur le plan de saison (fail-closed, doctrine PeriodAnchor).
 *  Null (le défaut, et la page `/planning` autonome) ⇒ comportement STRICTEMENT inchangé :
 *  `pickLandingScheduleId` y reste légitime.
 *
 *  `calendarEntryId` (P2-43 volet v) — l'entrée de calendrier de la PÉRIODE affichée, passée par
 *  `GenerateStep` en embarqué (elle l'a déjà en main). Null (page autonome) ⇒ dérivée du plan de
 *  la version affichée. Sert à LIRE l'état de fermeture des gymnases servi par le backend.
 *
 *  `toReplace` (P2-44 PR-2) — les séances du socle NON reprises par une transcription, SERVIES par
 *  la route et passées par `GenerateStep` (session d'écran). Non-vide ⇒ panneau « à replacer » +
 *  mise en évidence des vides. Null (page autonome, ou pas de transcription) ⇒ rien de tout ça.
 *
 *  `isClosurePeriod` (P2-44 PR-5) — la période affichée est une FERMETURE (`GenerateStep` lit déjà
 *  `periodEntry.periodType`, le serveur reste seul juge — la route refuse 422 sinon). En embarqué,
 *  SEUL déclencheur du « Bilan par rang » ; sur `/planning` autonome, c'est le TYPE de la version
 *  affichée (CLOSURE) qui l'arme. Une vacance ou une version de saison n'appellent JAMAIS la route. */

export function PlanningPage({ embedded = false, scopePlanId = null, calendarEntryId = null, toReplace = null, isClosurePeriod = false, onDisplayedScheduleChange }: { embedded?: boolean; scopePlanId?: string | null; calendarEntryId?: string | null; toReplace?: ToReplaceEntry[] | null; isClosurePeriod?: boolean; onDisplayedScheduleChange?: (id: string | null) => void } = {}) {
  const data = usePlanningData(embedded, scopePlanId, calendarEntryId, isClosurePeriod, onDisplayedScheduleChange);
  const p = usePlanningView(data, toReplace);
  const {
    schedulesQuery, editingPlanningName, setEditingPlanningName, me, displayedPlan, renamePlanning, validScheduleId, planningTitle, scoped, selectedSchedule, canManage, workingSeason,
    displayedClosurePlan, showGenerationWaiting, setDatesPlan, displayedPlanName, overlayDeleteEntryId, navigate,
  } = p;

  if (readLoading(schedulesQuery)) {
    return <FullPageSpinner />;
  }
  // UXS-09 — échec de lecture des plannings SANS cache : « Réessayer » pleine page, jamais
  // l'EmptyState « Aucun planning » qui renverrait activement vers le wizard sur une panne.
  if (readFailed(schedulesQuery)) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center p-6">
        <LoadErrorHint onRetry={() => void schedulesQuery.refetch()} />
      </div>
    );
  }

  return (
    <div>
      {/* P4-168 — témoin (sans rendu) du canal de livraison : c'est l'écran qui affiche le
          planning, donc l'endroit où l'e2e lit « livré par SSE » vs « livré par polling ». */}
      <ScheduleStreamWitness />
      {null !== editingPlanningName ? (
        // Renommage inline : le titre laisse place au champ de saisie (pas de h1 le temps de
        // l'édition). « Signaler » reste présent, comme dans l'en-tête au repos.
        <div className="mb-4 flex items-center gap-3">
          {me?.club?.logoUrl ? <img src={me.club.logoUrl} alt="" className="size-8 shrink-0 rounded object-contain" /> : null}
          <Input
            // eslint-disable-next-line jsx-a11y/no-autofocus -- inline rename field revealed on demand
            autoFocus
            aria-label={PLANNING_TEXTS.planningNameLabel}
            value={editingPlanningName}
            onChange={(e) => setEditingPlanningName(e.target.value)}
            onKeyDown={(e) => {
              if ("Enter" === e.key) {
                // Le plan AFFICHÉ (cf. displayedPlan) : c'était `me.seasonPlan.id` en dur,
                // donc renommer un planning de période renommait celui de la saison.
                // Un nom vidé n'écrase rien — un plan sans nom n'a plus d'identité à lire.
                if (null !== displayedPlan && "" !== editingPlanningName.trim()) {
                  renamePlanning.mutate({ planId: displayedPlan.id, name: editingPlanningName.trim() });
                }
                setEditingPlanningName(null);
              } else if ("Escape" === e.key) {
                setEditingPlanningName(null);
              }
            }}
            onBlur={() => setEditingPlanningName(null)}
            className="w-72 text-xl font-semibold"
          />
          {/* P5-6 — porte contextuelle : joint le planning affiché au signalement. Lot B —
              masquée en embarqué : l'en-tête du wizard porte déjà le « Signaler » de l'étape. */}
          {!embedded ? <FeedbackButton className="ml-auto" screen="/planning" scheduleId={validScheduleId} /> : null}
        </div>
      ) : (
        // En-tête d'écran unifié : trait + titre à gauche, « Signaler » à droite. Les éléments
        // propres au planning (blason, pastille « principal », renommer, supprimer) restent autour
        // du titre via `leading`/`beside`.
        <PageHeader
          className="mb-4"
          /* ADR-0002 inv. 12: THE plan's name lives here, on the plan — not in the version selector. */
          title={planningTitle}
          screen="/planning"
          scheduleId={validScheduleId}
          /* Lot B — en embarqué, le « Signaler » vit sur l'en-tête du wizard (étape Génération),
             pas en double sur cet en-tête-ci. Autonome : visible, comme tout écran principal. */
          showFeedback={!embedded}
          leading={me?.club?.logoUrl ? <img src={me.club.logoUrl} alt="" className="size-8 shrink-0 rounded object-contain" /> : null}
          beside={
            <>
              {/* La pastille « saison » qualifie LE planning de la saison (le plan SEASON), par
                  opposition aux plannings de période — pas la version choisie.
                  En portée période, il ne peut jamais apparaître (la portée n'expose aucune
                  version de saison — bug fondateur 2026-08-19). */}
              {!scoped && null !== selectedSchedule && isSeasonPlanType(selectedSchedule.planType) ? (
                <StatusPill variant="accent-solid" icon={<Star className="size-3" />}>
                  {PLANNING_TEXTS.seasonPlanBadge}
                </StatusPill>
              ) : null}
              {/* Pas de plan résolu = rien à renommer : proposer le geste enverrait
                  l'écriture sur un id qu'on n'a pas (c'est ce qui la faisait retomber
                  sur le plan de saison). */}
              {canManage && null !== displayedPlan && workingSeason && !workingSeason.isReadonly ? (
                <Button size="sm" variant="ghost" className="px-2" aria-label={PLANNING_TEXTS.renamePlanning} title={PLANNING_TEXTS.renamePlanning} onClick={() => setEditingPlanningName(displayedPlan.name)}>
                  <Pencil className="size-4" />
                </Button>
              ) : null}
              {/* PR2 — « Modifier les dates » d'une FERMETURE : jamais embarqué (le geste vit au
                  cockpit / page autonome), jamais en saison archivée ni pendant une génération en vol ;
                  texte complet (nom accessible = la fermeture). Piloté par `windowEditable`/`windowLockedReason`. */}
              {canManage && !embedded && null !== displayedClosurePlan && workingSeason && !workingSeason.isReadonly && !showGenerationWaiting && (true === displayedClosurePlan.windowEditable || Boolean(displayedClosurePlan.windowLockedReason)) ? (
                true === displayedClosurePlan.windowEditable ? (
                  <Button size="sm" variant="ghost" className="px-2" onClick={() => setDatesPlan(displayedClosurePlan)}>
                    <CalendarRange className="size-4" />
                    {COCKPIT_TEXTS.modifyClosureDates(displayedClosurePlan.closureTitle ?? displayedPlanName ?? "")}
                  </Button>
                ) : (
                  <Button size="sm" variant="ghost" className="px-2" disabled disabledReason={displayedClosurePlan.windowLockedReason ?? undefined}>
                    <CalendarRange className="size-4" />
                    {COCKPIT_TEXTS.modifyClosureDates(displayedClosurePlan.closureTitle ?? displayedPlanName ?? "")}
                  </Button>
                )
              ) : null}
              {/* Supprimer : plannings SECONDAIRES uniquement (jamais le socle), et
                  jamais pendant une génération en vol (la cascade emporterait la version
                  en cours de solve — revue B2 F3) → retour cockpit. */}
              {null !== overlayDeleteEntryId && workingSeason && !workingSeason.isReadonly && !showGenerationWaiting ? (
                <DeletePlanningButton calendarEntryId={overlayDeleteEntryId} schedulePlanId={selectedSchedule?.schedulePlanId ?? null} title={displayedPlanName ?? "ce planning"} onDeleted={() => navigate("/")} iconOnly />
              ) : null}
            </>
          }
        />
      )}

      <PlanningBanners p={p} />

      <PlanningWorkspace p={p} />

      <PlanningDialogs p={p} />
    </div>
  );
}
