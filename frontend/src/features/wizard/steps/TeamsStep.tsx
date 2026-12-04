import { X } from "lucide-react";
import { useEffect, useRef, useState } from "react";

import { useCalendarEntry } from "@/features/cockpit/queries";
import { seasonSlotsPhrase } from "@/features/planning/lib/describeConstraint";
import { TeamsEditor } from "@/features/structure/TeamsEditor";
import { StatusPill } from "@/shared/components/ui/badge";
import { Button } from "@/shared/components/ui/button";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { Input } from "@/shared/components/ui/input";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { Spinner } from "@/shared/components/ui/spinner";
import { readFailed } from "@/shared/lib/readState";
import { groupTeamsByTier } from "@/shared/lib/teamTiers";
import { SeasonWriteOnly } from "@/shared/session/ManagerOnly";
import { useCanWrite } from "@/shared/session/canWrite";
import { useMe } from "@/shared/session/queries";
import { toast } from "@/shared/stores/toastStore";
import { type Team, useTeams } from "@/shared/structure/teams";
import { useVenues } from "@/shared/structure/venues";

import type { PlanTeam, PlanTeamPayload } from "../api";
import { useDeleteConstraint, useFetchPlanTeamUncheckImpact, usePlanTeams, usePlanTeamUncheckImpact, usePriorityTiers, useUpdatePlanTeam, useEntryConstraints } from "../queries";
import { useWizardStore } from "../store";
import { WIZARD_TEXTS } from "../texts";
import { TEAMS_TEXTS } from "../texts/teams";
import { PeriodPlanOpener } from "./PeriodPlanOpener";
import { StructureLink } from "./StructureLink";
import { DailyCapMarker } from "./TeamDailyCapPanel";
import { type UncheckedTeamImpact, UncheckTeamDialog } from "./UncheckTeamDialog";

/**
 * Étape Équipes, une pour tous les plannings (lot 6) : l'éditeur de « Structure du club » reçoit les colonnes du
 * planning ouvert, lues et écrites sur la ligne de chaque équipe dans ce planning (`/api/plan_teams`). La structure se
 * lit partout (lot 11 : créer, renommer, importer, supprimer se font dans « Structure du club ») ; la ligne porte la
 * case « participe » et les séances par semaine ; en période, aussi le plafond.
 */
export function TeamsStep() {
  const mode = useWizardStore((s) => s.mode);
  const calendarEntryId = useWizardStore((s) => s.calendarEntryId);
  const planId = useWizardStore((s) => s.planId);
  const { data: me } = useMe();

  if ("period" === mode) {
    if (null === calendarEntryId) {
      return <EmptyHint>{WIZARD_TEXTS.periodNotFound}</EmptyHint>;
    }
    return null === planId ? <PeriodPlanOpener calendarEntryId={calendarEntryId} /> : <PeriodPlanTeams planId={planId} calendarEntryId={calendarEntryId} />;
  }
  const seasonPlanId = me?.seasonPlan?.id;
  if (undefined === seasonPlanId) {
    return <TeamsEditor structure="read" canDelete={false} />;
  }
  return <SeasonPlanTeams planId={seasonPlanId} />;
}

/**
 * Une colonne du planning ouvert : largeur fixe là où l'éditeur pose ses en-têtes ; sous ce palier les en-têtes se masquent
 * et le libellé de la cellule reparaît (palier de `TeamsEditor`).
 */
const PLAN_CELL_CLASS = "flex shrink-0 items-center gap-1 text-xs text-muted-foreground @min-[62rem]:w-16 @min-[62rem]:justify-center";
const PLAN_CELL_LABEL_CLASS = "@min-[62rem]:sr-only";

/** Les en-têtes des colonnes du planning ouvert, à la largeur de leurs cellules. */
function PlanHeaders({ withSessions }: { withSessions: boolean }) {
  return (
    <>
      <span className="w-16 shrink-0 text-center">{TEAMS_TEXTS.participates}</span>
      {withSessions ? <span className="w-16 shrink-0 text-center">{TEAMS_TEXTS.planSessionsColumn}</span> : null}
    </>
  );
}

/** La case « participe » d'une équipe dans le planning ouvert ; `reading` = son annonce de décochage se lit encore. */
function ParticipatesBox({ team, line, disabled, reading, onToggle }: { team: Team; line: PlanTeam; disabled: boolean; reading: boolean; onToggle: (participates: boolean) => void }) {
  return (
    <label className={PLAN_CELL_CLASS}>
      <input type="checkbox" checked={line.participates} disabled={disabled || reading} onChange={(e) => onToggle(e.target.checked)} aria-label={TEAMS_TEXTS.participatesAria(team.name)} />
      {reading ? <Spinner className="size-3" /> : null}
      <span className={PLAN_CELL_LABEL_CLASS}>{TEAMS_TEXTS.participates}</span>
    </label>
  );
}

/** Les lignes du planning ouvert, indexées par équipe, et l'écriture partielle d'une ligne. */
function usePlanTeamLines(planId: string) {
  const query = usePlanTeams(planId);
  const update = useUpdatePlanTeam(planId);
  const lineOf = new Map((query.data ?? []).map((line) => [line.teamId, line]));
  // Un échec d'écriture est dit par le filet global des mutations.
  const write = (line: PlanTeam, body: PlanTeamPayload, confirmToken?: string) =>
    update.mutate(undefined === confirmToken ? { id: line.id, body } : { id: line.id, body, confirmToken });
  const pausedTeamIds = new Set([...lineOf.values()].filter((line) => !line.participates).map((line) => line.teamId));

  // Lot 6, PR 8d — décocher lit d'abord ce qui concerne l'équipe dans ce planning : rien → la case s'écrit aussitôt ;
  // quelque chose (ou une annonce illisible) → la fenêtre, et rien ne s'écrit avant « Décocher ».
  const [unchecking, setUnchecking] = useState<{ line: PlanTeam; teamName: string } | null>(null);
  const impact = usePlanTeamUncheckImpact(unchecking?.line.id ?? null);
  const announcesSomething = (impact.data?.lines.length ?? 0) > 0;
  // Le décochage visé n'est écrit d'office qu'une fois, même si l'annonce se relit.
  const writtenDirectly = useRef<PlanTeam | null>(null);
  useEffect(() => {
    if (null !== unchecking && writtenDirectly.current !== unchecking.line && undefined !== impact.data && 0 === impact.data.lines.length) {
      writtenDirectly.current = unchecking.line;
      write(unchecking.line, { participates: false });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- `write` est recréée à chaque rendu ; seule l'annonce reçue décide
  }, [unchecking, impact.data]);
  const toggle = (team: Team, line: PlanTeam, participates: boolean) =>
    participates ? write(line, { participates }) : setUnchecking({ line, teamName: team.name });
  // Pendant la lecture de l'annonce, la case de la ligne visée est inactive et porte un indicateur.
  const isReading = (line: PlanTeam) => impact.isLoading && unchecking?.line.id === line.id;
  const uncheckDialog = (
    <UncheckTeamDialog
      open={null !== unchecking && (impact.isError || announcesSomething)}
      teamName={unchecking?.teamName ?? ""}
      impact={impact.data}
      impactLoading={impact.isLoading}
      impactFailed={impact.isError}
      onConfirm={() => {
        if (null !== unchecking) {
          write(unchecking.line, { participates: false }, impact.data?.confirmToken);
        }
        setUnchecking(null);
      }}
      onCancel={() => setUnchecking(null)}
    />
  );

  return { query, update, lineOf, write, toggle, isReading, uncheckDialog, pausedTeamIds, loaded: undefined !== query.data };
}

function SeasonPlanTeams({ planId }: { planId: string }) {
  const { query, lineOf, write, toggle, isReading, uncheckDialog, loaded, pausedTeamIds } = usePlanTeamLines(planId);
  const canWrite = useCanWrite();

  return (
    <>
      {uncheckDialog}
      <StructureLink lead={TEAMS_TEXTS.structureLinkLeadPeriod} />
      {/* Un échec de lecture des lignes n'est jamais du vide : sans elles, chaque case retomberait sur « participe ». */}
      {readFailed(query) ? <LoadErrorHint onRetry={() => void query.refetch()}>{TEAMS_TEXTS.planLinesLoadError}</LoadErrorHint> : null}
      <TeamsEditor
        structure="read"
        canDelete={false}
        linksPlanId={planId}
        pausedTeamIds={pausedTeamIds}
        planHeaders={loaded ? <PlanHeaders withSessions /> : undefined}
        planColumns={
          loaded
            ? (team) => {
                const line = lineOf.get(team.id);
                return undefined === line ? null : (
                  <>
                    <ParticipatesBox team={team} line={line} disabled={!canWrite} reading={isReading(line)} onToggle={(participates) => toggle(team, line, participates)} />
                    <PlanSessionsField
                      key={`${line.id}:${line.sessionsPerWeek}`}
                      team={team}
                      line={line}
                      disabled={!canWrite || !line.participates}
                      onCommit={(sessionsPerWeek) => write(line, { sessionsPerWeek })}
                    />
                  </>
                );
              }
            : undefined
        }
      />
    </>
  );
}

/** Le nombre de séances d'une équipe dans le plan, écrit au départ du champ ; un champ vidé ou hors bornes n'écrit rien. */
function PlanSessionsField({ team, line, disabled, onCommit }: { team: Team; line: PlanTeam; disabled: boolean; onCommit: (sessions: number) => void }) {
  const [value, setValue] = useState(String(line.sessionsPerWeek));

  return (
    <label className={PLAN_CELL_CLASS}>
      <span className={PLAN_CELL_LABEL_CLASS}>{TEAMS_TEXTS.planSessionsLabel}</span>
      <Input
        type="number"
        min={1}
        max={7}
        compact
        className="w-14"
        value={value}
        disabled={disabled}
        aria-label={TEAMS_TEXTS.planSessionsAria(team.name)}
        onChange={(e) => setValue(e.target.value)}
        onBlur={() => {
          const sessions = Number(value);
          if ("" !== value.trim() && Number.isInteger(sessions) && sessions >= 1 && sessions <= 7 && sessions !== line.sessionsPerWeek) {
            onCommit(sessions);
          }
        }}
      />
    </label>
  );
}

/** Une ligne qu'un préréglage change ; `confirmToken` = le jeton de l'annonce lue quand le préréglage la décoche. */
interface RampChange {
  team: Team;
  line: PlanTeam;
  participates: boolean;
  confirmToken?: string;
}

function PeriodPlanTeams({ planId, calendarEntryId }: { planId: string; calendarEntryId: string }) {
  const { query, update, lineOf, write, toggle, isReading, uncheckDialog, loaded, pausedTeamIds } = usePlanTeamLines(planId);
  const canWrite = useCanWrite();
  const { data: teams = [] } = useTeams();
  const { data: tiers = [] } = usePriorityTiers();
  // Une fermeture garde tout le club ; des vacances reprennent par rang.
  const { data: entry } = useCalendarEntry(calendarEntryId);
  const [busy, setBusy] = useState(false);
  // « Garder ses créneaux de saison » se voit et s'enlève ici : la règle datée de CETTE entrée, posée par le transfert
  // des doléances (une seule active par équipe), lue telle que servie.
  const { data: datedConstraints = [] } = useEntryConstraints(calendarEntryId);
  const deleteConstraint = useDeleteConstraint();
  const { data: venues = [] } = useVenues();
  const [removeSeasonSlots, setRemoveSeasonSlots] = useState<{ constraintId: string; teamName: string } | null>(null);
  const seasonSlotConstraintOf = new Map<string, string>(
    datedConstraints.filter((c) => "SEASON_SLOTS" === c.family && c.isActive && null !== c.scopeTargetId).map((c) => [c.scopeTargetId as string, c.id]),
  );
  const seasonSlotsLabelOf = (teamId: string): string => {
    const rule = datedConstraints.find((c) => c.id === seasonSlotConstraintOf.get(teamId));
    return seasonSlotsPhrase(rule?.config ?? {}, (venueId) => venues.find((v) => v.id === venueId)?.name);
  };

  const groups = groupTeamsByTier(teams, tiers);

  // Préréglages : cocher chaque équipe jusqu'à un rang, décocher les autres. Seules les lignes qui changent s'écrivent ;
  // « appliquée » ne se dit que sur des écritures réelles, toutes réussies.
  const applyRamp = async (changes: RampChange[]) => {
    const writes = changes.map((c) =>
      update.mutateAsync(undefined === c.confirmToken ? { id: c.line.id, body: { participates: c.participates } } : { id: c.line.id, body: { participates: c.participates }, confirmToken: c.confirmToken }),
    );
    const results = await Promise.allSettled(writes);
    if (0 === writes.length) {
      // La carte locale peut être périmée : on le constate et on relit, sans dire « appliquée ».
      toast.success(TEAMS_TEXTS.rampNothingToWrite);
      void query.refetch();
    } else if (!results.some((r) => "rejected" === r.status)) {
      toast.success(TEAMS_TEXTS.rampApplied);
    }
  };
  // Lot 6, PR 8d — un préréglage qui décoche lit d'abord l'annonce de chaque équipe décochée : si l'une perd quelque chose
  // (ou si une annonce est illisible), UNE fenêtre les nomme toutes et rien ne s'écrit avant « Décocher », chaque ligne
  // avec le jeton de SA annonce.
  const fetchUncheckImpact = useFetchPlanTeamUncheckImpact();
  const [rampConfirm, setRampConfirm] = useState<{ changes: RampChange[]; count: number; teams: UncheckedTeamImpact[]; failed: boolean } | null>(null);
  const rampTo = async (upToIndex: number) => {
    if (busy) {
      return;
    }
    setBusy(true);
    try {
      const changes: RampChange[] = groups
        .flatMap((group, index) => group.teams.map((team) => ({ team, line: lineOf.get(team.id), participates: index <= upToIndex })))
        .filter((c): c is RampChange => undefined !== c.line && c.line.participates !== c.participates);
      const unchecks = changes.filter((c) => !c.participates);
      if (unchecks.length > 0) {
        const read = await Promise.allSettled(unchecks.map((c) => fetchUncheckImpact(c.line.id)));
        const failed = read.some((r) => "rejected" === r.status);
        const teams: UncheckedTeamImpact[] = [];
        read.forEach((r, i) => {
          if ("fulfilled" === r.status) {
            unchecks[i].confirmToken = r.value.confirmToken;
            if (r.value.lines.length > 0) {
              teams.push({ teamName: unchecks[i].team.name, lines: r.value.lines });
            }
          }
        });
        if (failed || teams.some((t) => t.lines.some((l) => "removed" === l.effect))) {
          setRampConfirm({ changes, count: unchecks.length, teams, failed });
          return;
        }
      }
      await applyRamp(changes);
    } finally {
      setBusy(false);
    }
  };
  const confirmRamp = async (changes: RampChange[]) => {
    setRampConfirm(null);
    setBusy(true);
    try {
      await applyRamp(changes);
    } finally {
      setBusy(false);
    }
  };

  const planColumns = (team: Team) => {
    const line = lineOf.get(team.id);
    if (undefined === line) {
      return null;
    }
    const seasonSlotsId = seasonSlotConstraintOf.get(team.id);
    const viaCoachWish = "coach_wish" === line.source;

    return (
      <>
        <ParticipatesBox team={team} line={line} disabled={busy || !canWrite} reading={isReading(line)} onToggle={(participates) => toggle(team, line, participates)} />
        <PlanSessionsField
          key={`${line.id}:${line.sessionsPerWeek}`}
          team={team}
          line={line}
          disabled={busy || !canWrite || !line.participates}
          onCommit={(sessionsPerWeek) => write(line, { sessionsPerWeek })}
        />
        {/* Les repères vivent sur une rangée à eux, sous la ligne : à droite des colonnes, ils les poussaient et
            désalignaient la ligne de ses voisines et des en-têtes. */}
        {line.maxSessionsPerDay > 1 || viaCoachWish || undefined !== seasonSlotsId ? (
          <span className="order-last flex basis-full flex-wrap items-center gap-2 pl-8">
            <DailyCapMarker max={line.maxSessionsPerDay} />
            {/* Provenance « via doléances », pour la seule valeur `coach_wish`. */}
            {viaCoachWish ? <StatusPill variant="accent">{TEAMS_TEXTS.viaCoachWish}</StatusPill> : null}
            {undefined === seasonSlotsId ? null : (
              <span className="flex items-center gap-1 text-xs text-muted-foreground">
                <span>{seasonSlotsLabelOf(team.id)}</span>
                <SeasonWriteOnly>
                  <Button size="icon-sm" variant="ghost" disabled={busy} aria-label={TEAMS_TEXTS.removeSeasonSlotsAria(team.name)} onClick={() => setRemoveSeasonSlots({ constraintId: seasonSlotsId, teamName: team.name })}>
                    <X className="size-3.5" />
                  </Button>
                </SeasonWriteOnly>
              </span>
            )}
          </span>
        ) : null}
      </>
    );
  };

  return (
    <div aria-busy={busy}>
      {uncheckDialog}
      <UncheckTeamDialog
        open={null !== rampConfirm}
        teamName=""
        impactFailed={rampConfirm?.failed ?? false}
        ramp={null === rampConfirm ? undefined : { count: rampConfirm.count, teams: rampConfirm.teams }}
        onConfirm={() => {
          if (null !== rampConfirm) {
            void confirmRamp(rampConfirm.changes);
          }
        }}
        onCancel={() => setRampConfirm(null)}
      />
      <StructureLink lead={TEAMS_TEXTS.structureLinkLeadPeriod} />
      <p className="mb-3 text-sm text-muted-foreground">{"closure" === entry?.periodType ? TEAMS_TEXTS.periodIntroClosure : TEAMS_TEXTS.periodIntroHoliday}</p>
      {loaded && groups.length > 0 ? (
        <SeasonWriteOnly>
          <div className="mb-3 flex flex-wrap items-center gap-2">
            <Button size="sm" variant="outline" disabled={busy} onClick={() => void rampTo(0)}>
              {TEAMS_TEXTS.rampFanion}
            </Button>
            {groups.length > 2 ? (
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void rampTo(1)}>
                {TEAMS_TEXTS.rampImportant}
              </Button>
            ) : null}
            <Button size="sm" variant="outline" disabled={busy} onClick={() => void rampTo(groups.length - 1)}>
              {TEAMS_TEXTS.rampAll}
            </Button>
            {busy ? (
              <span className="flex items-center gap-1 text-xs text-muted-foreground">
                <Spinner className="size-3" />
                {TEAMS_TEXTS.rampApplying}
              </span>
            ) : null}
          </div>
        </SeasonWriteOnly>
      ) : null}
      {readFailed(query) ? <LoadErrorHint onRetry={() => void query.refetch()}>{TEAMS_TEXTS.planLinesLoadError}</LoadErrorHint> : null}
      <TeamsEditor
        structure="read"
        canDelete={false}
        linksPlanId={planId}
        planColumns={loaded ? planColumns : undefined}
        planHeaders={loaded ? <PlanHeaders withSessions /> : undefined}
        pausedTeamIds={pausedTeamIds}
        periodPlan={{ id: planId, sessionsOf: (team) => lineOf.get(team.id)?.sessionsPerWeek ?? team.sessionsPerWeek }}
      />
      <ConfirmDialog
        open={null !== removeSeasonSlots}
        title={TEAMS_TEXTS.removeSeasonSlotsTitle}
        description={null === removeSeasonSlots ? null : TEAMS_TEXTS.removeSeasonSlotsDescription(removeSeasonSlots.teamName)}
        confirmLabel={TEAMS_TEXTS.removeSeasonSlotsConfirm}
        onConfirm={() => {
          if (null !== removeSeasonSlots) {
            deleteConstraint.mutate(removeSeasonSlots.constraintId);
          }
          setRemoveSeasonSlots(null);
        }}
        onCancel={() => setRemoveSeasonSlots(null)}
      />
    </div>
  );
}
