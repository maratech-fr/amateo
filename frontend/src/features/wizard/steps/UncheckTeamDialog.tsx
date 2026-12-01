import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";

import type { UncheckImpact, UncheckImpactLine } from "../api";
import { TEAMS_TEXTS } from "../texts/teams";

/** Une équipe d'un préréglage et les lignes de son annonce. */
export interface UncheckedTeamImpact {
  teamName: string;
  lines: UncheckImpactLine[];
}

interface UncheckTeamDialogProps {
  open: boolean;
  teamName: string;
  /** L'annonce du serveur (`GET /api/plan_teams/{id}/uncheck-impact`) ; absente tant qu'elle n'a pas répondu. */
  impact?: UncheckImpact | null;
  impactLoading?: boolean;
  /** L'annonce n'a pas pu être lue : on le DIT, on ne prétend pas que rien ne concerne l'équipe. */
  impactFailed?: boolean;
  /**
   * Préréglage de période : plusieurs équipes décochées d'un coup, chacune nommée avec ses lignes ; `count` = le nombre
   * d'équipes que le préréglage décoche. Remplace `teamName` et `impact`.
   */
  ramp?: { count: number; teams: UncheckedTeamImpact[] };
  onConfirm: () => void;
  onCancel: () => void;
}

/** Les lignes de l'annonce, « retiré » d'abord puis « en sommeil », chaque groupe sous son intitulé. */
function ImpactLines({ lines }: { lines: UncheckImpactLine[] }) {
  const groups = [
    { title: TEAMS_TEXTS.uncheckGroupRemoved, lines: lines.filter((line) => "removed" === line.effect) },
    { title: TEAMS_TEXTS.uncheckGroupDormant, lines: lines.filter((line) => "dormant" === line.effect) },
  ].filter((group) => group.lines.length > 0);

  return groups.map((group) => (
    <div key={group.title} className="mt-2">
      <p className="text-xs font-medium">{group.title}</p>
      <ul className="mt-1 list-disc space-y-0.5 pl-5 text-foreground">
        {group.lines.map((line) => (
          <li key={line.key}>
            {line.count} {line.count > 1 ? line.many : line.one}
          </li>
        ))}
      </ul>
    </div>
  ));
}

const hasRemoved = (lines: UncheckImpactLine[]) => lines.some((line) => "removed" === line.effect);

/**
 * Lot 6, PR 8d — décocher une équipe d'un planning : ce qui la concerne DANS CE PLANNING, compté par le serveur
 * (réservations retirées, règles, passerelles et groupes en sommeil), avant le geste. Patron `DeleteConfirm` :
 * « Décocher » reste inactif tant que l'annonce n'a pas répondu, ou si elle a échoué. Un préréglage de période passe
 * `ramp` : une seule fenêtre pour toutes les équipes qu'il décoche.
 */
export function UncheckTeamDialog({ open, teamName, impact, impactLoading = false, impactFailed = false, ramp, onConfirm, onCancel }: UncheckTeamDialogProps) {
  const lines = impact?.lines ?? [];
  const announcement =
    undefined === ramp ? (
      lines.length > 0 ? (
        <>
          <p className="text-foreground">{TEAMS_TEXTS.uncheckIntro}</p>
          <ImpactLines lines={lines} />
          <p className="mt-3">{TEAMS_TEXTS.uncheckFoot}</p>
        </>
      ) : null
    ) : ramp.teams.length > 0 ? (
      <>
        <p className="text-foreground">{TEAMS_TEXTS.uncheckRampIntro}</p>
        {ramp.teams.map((team) => (
          <div key={team.teamName} className="mt-4">
            <p className="font-semibold text-foreground">{team.teamName}</p>
            <ImpactLines lines={team.lines} />
          </div>
        ))}
        {ramp.count > ramp.teams.length ? <p className="mt-4 text-foreground">{TEAMS_TEXTS.uncheckRampOthersLoseNothing(ramp.count - ramp.teams.length)}</p> : null}
        <p className="mt-3">{TEAMS_TEXTS.uncheckRampFoot}</p>
      </>
    ) : null;
  const description = (
    <>
      {impactLoading ? <p>{TEAMS_TEXTS.uncheckImpactLoading}</p> : null}
      {impactFailed ? <p className="font-medium text-foreground">{undefined === ramp ? TEAMS_TEXTS.uncheckImpactLoadError : TEAMS_TEXTS.uncheckRampImpactLoadError}</p> : null}
      {announcement}
    </>
  );

  return (
    <ConfirmDialog
      open={open}
      title={undefined === ramp ? TEAMS_TEXTS.uncheckTitle(teamName) : TEAMS_TEXTS.uncheckRampTitle(ramp.count)}
      description={description}
      confirmLabel={TEAMS_TEXTS.uncheckConfirm}
      cancelLabel={TEAMS_TEXTS.uncheckCancel}
      destructive={undefined === ramp ? hasRemoved(lines) : ramp.teams.some((team) => hasRemoved(team.lines))}
      confirmDisabled={impactLoading || impactFailed || (undefined === ramp && (undefined === impact || null === impact))}
      onConfirm={onConfirm}
      onCancel={onCancel}
    />
  );
}
