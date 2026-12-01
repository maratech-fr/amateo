import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";

import type { UncheckImpact } from "../api";
import { TEAMS_TEXTS } from "../texts/teams";

interface UncheckTeamDialogProps {
  open: boolean;
  teamName: string;
  /** L'annonce du serveur (`GET /api/plan_teams/{id}/uncheck-impact`) ; absente tant qu'elle n'a pas répondu. */
  impact?: UncheckImpact | null;
  impactLoading?: boolean;
  /** L'annonce n'a pas pu être lue : on le DIT, on ne prétend pas que rien ne concerne l'équipe. */
  impactFailed?: boolean;
  onConfirm: () => void;
  onCancel: () => void;
}

/**
 * Lot 6, PR 8d — décocher une équipe d'un planning : ce qui la concerne DANS CE PLANNING, compté par le serveur
 * (réservations retirées, règles, passerelles et groupes en sommeil), avant le geste. Patron `DeleteConfirm` :
 * « Décocher » reste inactif tant que l'annonce n'a pas répondu, ou si elle a échoué.
 */
export function UncheckTeamDialog({ open, teamName, impact, impactLoading = false, impactFailed = false, onConfirm, onCancel }: UncheckTeamDialogProps) {
  const lines = impact?.lines ?? [];
  const description = (
    <>
      {impactLoading ? <p>{TEAMS_TEXTS.uncheckImpactLoading}</p> : null}
      {impactFailed ? <p className="font-medium text-foreground">{TEAMS_TEXTS.uncheckImpactLoadError}</p> : null}
      {lines.length > 0 ? (
        <>
          <p className="text-foreground">{TEAMS_TEXTS.uncheckIntro}</p>
          <ul className="mt-2 list-disc space-y-0.5 pl-5 text-foreground">
            {lines.map((line) => (
              <li key={line.key}>
                {line.count} {line.count > 1 ? line.many : line.one}
              </li>
            ))}
          </ul>
          <p className="mt-3">{TEAMS_TEXTS.uncheckFoot}</p>
        </>
      ) : null}
    </>
  );

  return (
    <ConfirmDialog
      open={open}
      title={TEAMS_TEXTS.uncheckTitle(teamName)}
      description={description}
      confirmLabel={TEAMS_TEXTS.uncheckConfirm}
      cancelLabel={TEAMS_TEXTS.uncheckCancel}
      destructive
      confirmDisabled={impactLoading || impactFailed || undefined === impact || null === impact}
      onConfirm={onConfirm}
      onCancel={onCancel}
    />
  );
}
