import { AlertTriangle, CalendarClock } from "lucide-react";
import { useState } from "react";
import { useNavigate } from "react-router";

import { ManagerOnly } from "@/shared/session/ManagerOnly";
import { useMe } from "@/shared/session/queries";
import { STATUS_LABELS, type Schedule } from "@/features/planning/api";
import { usePendingChanges, usePlacedConflicts } from "@/features/planning/queries";
import { usePlanningStore } from "@/features/planning/store";
import { useWizardStore } from "@/features/wizard/store";
import { Button } from "@/shared/components/ui/button";
import { StatusPill } from "@/shared/components/ui/badge";

import { SeasonSchedulesModal } from "./SeasonSchedulesModal";
import { seasonRepresentative, visibleSeasonPlans } from "@/features/planning/lib/versions";

import type { CalendarEntry } from "./api";
import { useSchedulePlans } from "./queries";
import { seasonPlanCounts } from "./seasonPlannings";
import { COCKPIT_TEXTS } from "./texts";

interface SeasonPlanBannerProps {
  schedules: Schedule[];
  /** Whether the plan points at a version (state 3) or not yet (state 2). */
  socleValidated: boolean;
  /** Schedules query still in flight — don't flash "aucun planning principal". */
  loading?: boolean;
  /** Entrées de calendrier — pour exclure une mère découpée des lignes 0 version (B1 F3). */
  entries?: CalendarEntry[];
}

/** Top strip: the season's main plan at a glance + entry points to consult / edit / list all plans. */
export function SeasonPlanBanner({ schedules, socleValidated, loading = false, entries = [] }: SeasonPlanBannerProps) {
  const navigate = useNavigate();
  const { data: me } = useMe();
  const setSelectedScheduleId = usePlanningStore((s) => s.setSelectedScheduleId);
  const [listOpen, setListOpen] = useState(false);

  // Le planning de la saison TEL QU'IL EST : la version pointée si le gestionnaire
  // en a choisi une, sinon la version chargée. Le cockpit s'ouvre dès la première
  // génération (inv. 8/16) alors que le pointeur, lui, attend une validation — ne
  // lire que le pointeur laissait la bannière VIDE en état 2 et après chaque reopen,
  // c'est-à-dire précisément quand le gestionnaire vient regarder son planning.
  const chosen = seasonRepresentative(visibleSeasonPlans(schedules));
  // Distinct plannings = the season main plan (1) + one per period overlay
  // (versions are navigated inside the planning, not counted here). Counts
  // include OPEN plannings (no finished version) — same rows as the modal —
  // and the subtitle names how many are still in progress so the number never
  // implies a ready secondary schedule (revue #260 round 2).
  // Inclut les plans de période SANS version générée (« en cours ») pour que le
  // compteur colle à « tous les plannings » (retour fondateur 2026-07-19).
  const { data: plans } = useSchedulePlans();
  const { total: planCount, overlays: overlayCount, openOverlays: openOverlayCount } = seasonPlanCounts(schedules, plans ?? [], entries, !loading);
  // P4-269 — le radar « personne à deux endroits » du planning EN VIGUEUR, résumé en une pastille :
  // le nombre de PERSONNES concernées (une personne peut porter plusieurs conflits). Recalculé
  // serveur ; vide (donc pas de pastille) tant qu'aucune version n'est pointée.
  const { data: placedConflicts } = usePlacedConflicts();
  const conflictedPeople = new Set((placedConflicts?.conflicts ?? []).map((c) => c.personId)).size;
  // Chantier H — les relais (retards tolérés ouverts par un adjoint) : comptés et affichés À PART,
  // jamais fondus dans les conflits « à deux endroits » (un relais est toléré, pas un conflit).
  const relayCount = (placedConflicts?.relays ?? []).length;
  // Lot 5 — des modifications attendent la validation du planning de saison : le serveur le calcule.
  const { data: pendingChanges } = usePendingChanges(socleValidated ? (me?.seasonPlan?.id ?? null) : null);

  // Validated (state 3) → consult the plan. Not yet (state 2) → back to the
  // wizard's generation step to finish/validate it.
  const open = () => {
    if (socleValidated) {
      navigate("/planning");
      return;
    }
    // Même racine que la modale : un mode période persisté ferait générer le
    // plan de PÉRIODE à la place du socle — reset avant d'ouvrir la génération.
    // On purge aussi la sélection planning (bug fondateur 2026-08-19) : une sélection
    // de période laissée ailleurs ne doit pas s'afficher dans l'étape Génération de la SAISON.
    setSelectedScheduleId(null);
    useWizardStore.getState().exitPeriodMode();
    useWizardStore.getState().jumpTo("generate");
    navigate("/wizard");
  };

  // « Modifier les données du club » (décision fondateur 2026-09-28) : compléter le modèle
  // (coachs déclarés tard, équipes, gymnases) alors que le socle est EN VIGUEUR. On sort d'un
  // éventuel mode période et on ouvre le wizard sur l'étape Équipes ; le planning validé reste en
  // vigueur, ce qui est modifié attend la validation (lot 5).
  const editClubData = () => {
    useWizardStore.getState().exitPeriodMode();
    useWizardStore.getState().jumpTo("teams");
    navigate("/wizard");
  };

  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-card p-4">
      <div>
        {/* Le plan porte un NOM (ADR-0002 inv. 12) — l'afficher, pas un libellé générique
            (retour fondateur 2026-07-18 : « Planning de la saison » ici, « Planning
            principal » là = pas UX friendly). */}
        <p className="text-sm font-semibold">{me?.seasonPlan?.name ?? COCKPIT_TEXTS.seasonPlanDefaultName}</p>
        <p className="inline-flex flex-wrap items-center gap-1.5 text-xs text-muted-foreground">
          {chosen ? (
            <>
              <span>{STATUS_LABELS[chosen.status]}</span>
              {conflictedPeople > 0 ? (
                <StatusPill variant="warning" icon={<AlertTriangle className="size-3.5 shrink-0 text-warning" aria-hidden="true" />}>
                  {COCKPIT_TEXTS.conflictedPeoplePill(conflictedPeople)}
                </StatusPill>
              ) : null}
              {null !== (pendingChanges?.review ?? null) ? (
                <StatusPill variant="warning">{COCKPIT_TEXTS.toReviewPill}</StatusPill>
              ) : true === pendingChanges?.pending ? (
                <StatusPill variant="warning">{COCKPIT_TEXTS.pendingChangesPill}</StatusPill>
              ) : null}
              {relayCount > 0 ? (
                <StatusPill variant="warning" icon={<CalendarClock className="size-3.5 shrink-0 text-warning" aria-hidden="true" />}>
                  {COCKPIT_TEXTS.relayPill(relayCount)}
                </StatusPill>
              ) : null}
              {overlayCount > 0 ? <span>{` · ${COCKPIT_TEXTS.periodPlanCount(overlayCount, openOverlayCount)}`}</span> : null}
            </>
          ) : loading ? (
            COCKPIT_TEXTS.loading
          ) : (
            COCKPIT_TEXTS.noSeasonPlanDesignated
          )}
        </p>
      </div>
      <div className="flex flex-wrap gap-2">
        {/* « Ouvrir » consulte le planning (la page porte ses propres commandes rouvrir/valider).
            « Modifier les données du club » ouvre le wizard pour compléter le modèle sans rouvrir :
            offert UNIQUEMENT quand le socle est validé — avant, on complète encore dans le wizard,
            et « Ouvrir » y ramène déjà (décision fondateur 2026-09-28). */}
        <Button variant="outline" size="sm" onClick={open}>
          {COCKPIT_TEXTS.open}
        </Button>
        {socleValidated ? (
          <ManagerOnly>
            <Button variant="ghost" size="sm" onClick={editClubData}>
              {COCKPIT_TEXTS.editClubData}
            </Button>
          </ManagerOnly>
        ) : null}
        <Button variant="ghost" size="sm" onClick={() => setListOpen(true)}>
          {COCKPIT_TEXTS.allPlannings(planCount)}
        </Button>
      </div>

      {listOpen ? <SeasonSchedulesModal schedules={schedules} entries={entries} schedulesResolved={!loading} onClose={() => setListOpen(false)} /> : null}
    </div>
  );
}
