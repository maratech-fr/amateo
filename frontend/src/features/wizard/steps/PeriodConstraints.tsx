import { useMemo, useState } from "react";

import { useCalendarEntry, usePeriodAnchor } from "@/features/cockpit/queries";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import type { ActiveRuleIntensity } from "@/shared/lib/ruleIntensity";
import { buildTagTeamIds, resolveConstraintTeamIds, targetsTags } from "@/shared/lib/tagTeamIds";
import { cn } from "@/shared/lib/utils";

import type { PeriodConstraintOverride } from "../api";
import {
  usePeriodConstraintOverrides,
  useWizardTeamTagAssignments,
  useWizardTeamTags,
  useTeamPeriodOverrides,
  useUpdatePeriodConstraintOverride,
} from "../queries";
import { useTeams } from "@/shared/structure/teams";
import { PeriodAnchorGate } from "./PeriodAnchorGate";

/** Libellés gestionnaire (jamais l'enum brut à l'écran). */
const RULE_LABEL: Record<ActiveRuleIntensity, string> = {
  HARD: "Obligatoire",
  PREFERRED: "Préféré",
};

/** L'onglet-famille où une règle de la période se range. */
const familyTabOf = (family: PeriodConstraintOverride["family"]): PeriodConstraintOverride["family"] => family;

/**
 * Les règles d'une période (chantier « bulle », PR 3b, ADR-0008) : la période porte sa COPIE de chaque règle permanente
 * du planning de saison, prise à sa naissance, avec sa coche. L'écran liste les copies que la route de la période sert,
 * à la coche servie : il ne relit pas les règles du planning de saison et ne recalcule aucun défaut (le défaut de la
 * nature — fermeture : tout ; vacances : les règles de tout le club — est posé par le serveur sur la copie). Cocher ou
 * décocher publie la coche sur la copie (`PUT`) ; le planning de saison n'est jamais touché.
 *
 * Rendu seulement pour une période qui génère (fermeture | vacances), sur une entrée CONFIRMÉE.
 *
 * `family` (fondateur 2026-07-24) : rendue DANS l'onglet-famille de ConstraintsStep, la section ne montre que les
 * règles de CET onglet. Un onglet sans règle ne rend RIEN — mais uniquement une fois les requêtes RÉSOLUES et SANS
 * erreur (P4-1 : sur erreur, le panneau reste visible et le dit).
 *
 * ⚠️ Le composant DOIT rester monté tant que le gestionnaire travaille la période : `inflight` (et le onSettled de la
 * mutation) sérialise les écritures, et un démontage en cours d'écriture les perd (voir ConstraintsStep).
 */
export function PeriodConstraints({ calendarEntryId, family }: { calendarEntryId: string; family?: PeriodConstraintOverride["family"] }) {
  const anchor = usePeriodAnchor(calendarEntryId);

  return (
    <PeriodAnchorGate
      anchor={anchor}
      loadingLabel="Chargement des contraintes de la période…"
      errorLabel="Impossible de charger la période : les bascules ne seraient pas enregistrées."
    >
      {(schedulePlanId) => <PeriodConstraintsPanel calendarEntryId={calendarEntryId} family={family} schedulePlanId={schedulePlanId} />}
    </PeriodAnchorGate>
  );
}

function PeriodConstraintsPanel({
  calendarEntryId,
  family,
  schedulePlanId,
}: {
  calendarEntryId: string;
  family?: PeriodConstraintOverride["family"];
  schedulePlanId: string;
}) {
  const { data: entry } = useCalendarEntry(calendarEntryId);
  // Inv. 5 (lot C2) : les règles pendent au PLAN, pas au déclencheur. L'ancre est CERTAINE ici — le panneau ne
  // s'affiche que derrière `PeriodAnchorGate` (P4-20).
  const isClosure = "closure" === entry?.periodType;
  const isReprise = "holiday" === entry?.periodType;
  const isOverlay = isClosure || isReprise;
  const { data: teams = [] } = useTeams();
  const { data: tags = [], isLoading: tagsLoading, isError: tagsError } = useWizardTeamTags();
  const { data: tagAssignments = [], isLoading: tagAssignmentsLoading, isError: tagAssignmentsError } = useWizardTeamTagAssignments();
  // Les copies de la période, à leur coche (hors période qui génère, null coupe la requête).
  const { data: copies = [], isLoading: copiesLoading, isError: copiesError } = usePeriodConstraintOverrides(isOverlay ? schedulePlanId : null);
  // Une règle d'équipe dont l'équipe est en pause ne part pas (le serveur l'écarte de la demande) : la liste le montre.
  // Sur erreur, on ne sait pas quelles équipes sont en pause : une règle d'équipe est verrouillée (les autres portées
  // ne dépendent pas de la sélection et restent utilisables).
  const { data: teamOverrides = [], isLoading: teamOverridesLoading, isError: teamOverridesError } = useTeamPeriodOverrides(isOverlay ? schedulePlanId : null);
  const update = useUpdatePeriodConstraintOverride(schedulePlanId);
  // Coche voulue par copie pendant son écriture (la ligne servie n'arrive qu'au rechargement). Sérialise aussi les
  // gestes : la mutation est UN observateur partagé, une seconde écriture avant la fin de la première perdrait son
  // onSettled — une écriture à la fois.
  const [inflight, setInflight] = useState<Map<string, boolean>>(new Map());
  const deactivatedTeamIds = useMemo(() => new Set(teamOverrides.filter((o) => !o.isActive).map((o) => o.teamId)), [teamOverrides]);
  const activeTeamIds = useMemo(() => new Set(teams.filter((t) => !deactivatedTeamIds.has(t.id)).map((t) => t.id)), [teams, deactivatedTeamIds]);
  // Résolution tag→équipes : FOYER PARTAGÉ avec le panneau planning (P4-88), restreinte aux équipes actives.
  const tagTeamIdsByName = useMemo(() => buildTagTeamIds(tags, tagAssignments), [tags, tagAssignments]);
  const activeTagTeamIdsByName = useMemo(() => {
    const byTag = new Map<string, Set<string>>();
    for (const [tagName, teamIds] of tagTeamIdsByName) {
      byTag.set(tagName, new Set([...teamIds].filter((teamId) => activeTeamIds.has(teamId))));
    }
    return byTag;
  }, [activeTeamIds, tagTeamIdsByName]);
  const activeTeamIdList = useMemo(() => [...activeTeamIds], [activeTeamIds]);
  const needsTagResolution = copies.some((c) => targetsTags(c.config));
  const tagResolutionReady = !needsTagResolution || (!tagsLoading && !tagAssignmentsLoading && !tagsError && !tagAssignmentsError);
  // ⚠️ MIROIR DÉCLARÉ (régime 2, P4-88), au registre `FrontRederivationRegistryTest` :
  //  - `hidden` (CLUB ciblant un/des tag(s), sans AUCUNE équipe active résolue) reflète l'expansion du payload
  //    (P2-29 : « (∩ targetTags) − (∪ excludeTags) » sur les équipes actives, foyer `resolveConstraintTeamIds`,
  //    pinné par `TagTeamIdsMirrorParityTest`) ;
  //  - `notApplicable` (règle d'équipe d'une équipe en pause) reflète l'écart de la demande.
  const notApplicable = (c: PeriodConstraintOverride): boolean => "TEAM" === c.scope && deactivatedTeamIds.has(c.scopeTargetId ?? "");
  const activeResolvedTeamIds = (c: PeriodConstraintOverride): string[] => resolveConstraintTeamIds(c.config, activeTagTeamIdsByName, activeTeamIdList);
  const hidden = (c: PeriodConstraintOverride): boolean => tagResolutionReady && "CLUB" === c.scope && targetsTags(c.config) && 0 === activeResolvedTeamIds(c).length;
  const shown = (c: PeriodConstraintOverride): boolean => !hidden(c) && (undefined === family || familyTabOf(c.family) === family);
  const activeOf = (c: PeriodConstraintOverride): boolean => (notApplicable(c) ? false : inflight.has(c.id) ? (inflight.get(c.id) as boolean) : c.isActive);
  const mutating = inflight.size > 0;
  const teamStateUnknown = (c: PeriodConstraintOverride): boolean => teamOverridesError && "TEAM" === c.scope;
  const toggle = (c: PeriodConstraintOverride, desired: boolean) => {
    if (mutating || notApplicable(c) || teamStateUnknown(c)) {
      return;
    }
    const settle = () =>
      setInflight((m) => {
        const next = new Map(m);
        next.delete(c.id);
        return next;
      });
    setInflight((m) => new Map(m).set(c.id, desired));
    update.mutate({ id: c.id, body: { isActive: desired } }, { onSettled: settle });
  };

  if (!isOverlay) {
    return null;
  }
  const visible = copies.filter(shown);
  // La présence de la section attend la liste des copies et la résolution des tags dont `hidden` dépend (sinon le
  // cadre titré apparaît puis disparaît) ; le corps attend en plus les équipes de la période (barré « en pause »).
  const presenceSettled = !copiesLoading && tagResolutionReady;
  const bodyLoading = !presenceSettled || teamOverridesLoading;
  // Dans un onglet, on ne rend RIEN tant qu'il n'y a rien à montrer ; SUR ERREUR on rend malgré tout (P4-1) : une
  // liste vide par échec n'est pas « rien à appliquer ».
  if (undefined !== family && !copiesError && (!presenceSettled || 0 === visible.length)) {
    return null;
  }
  // Vacances : combien de règles de la période sont décochées (hors règles d'équipe en pause, qui ne partent pas de
  // toute façon) — le bandeau en donne le compte réel.
  const uncheckedCount = isReprise && !copiesError && !bodyLoading ? visible.filter((c) => !notApplicable(c) && !activeOf(c)).length : 0;

  return (
    <div className="mb-4 space-y-2">
      {uncheckedCount > 0 ? (
        <NoticeBanner
          tone="warning"
          role="status"
          message={`${uncheckedCount} contrainte${uncheckedCount > 1 ? "s" : ""} du planning de saison ${uncheckedCount > 1 ? "sont désactivées" : "est désactivée"} pour cette période — activez celles qui s'appliquent pendant les vacances.`}
        />
      ) : null}
      <div className="space-y-2 rounded-lg border border-border bg-card p-3">
        <p className="text-sm font-medium">Contraintes du planning de saison</p>
        <p className="text-xs text-muted-foreground">Cochez celles à garder pendant cette période — le planning de saison n'est pas modifié.</p>
        {/* Sur ERREUR on le dit explicitement, sans aucune case : afficher « Aucune contrainte permanente » serait le
            mensonge exact que le panneau doit éviter (revue #284 round 2). */}
        {copiesError ? (
          <LoadErrorHint>Impossible de charger les contraintes du planning de saison. Elles restent appliquées selon leur réglage actuel — rechargez la page pour les ajuster.</LoadErrorHint>
        ) : bodyLoading ? null : 0 === visible.length ? (
          <EmptyHint>Aucune contrainte permanente.</EmptyHint>
        ) : (
          <ul className="flex flex-col gap-1">
            {visible.map((c) => {
              const active = activeOf(c);
              const naf = notApplicable(c);
              const tagUnknown = "CLUB" === c.scope && targetsTags(c.config) && !tagResolutionReady;
              return (
                <li key={c.id} className="flex items-center justify-between gap-3 border-b border-border/60 py-1.5 text-sm last:border-0">
                  <label className="flex items-center gap-2">
                    <input type="checkbox" checked={active} disabled={mutating || naf || teamStateUnknown(c) || tagUnknown} onChange={(e) => toggle(c, e.target.checked)} aria-label={`${c.name} appliquée cette période`} />
                    <span className={cn(!active && "text-muted-foreground line-through")}>{c.name}</span>
                    {naf ? <span className="text-xs text-muted-foreground">(équipe en pause)</span> : null}
                  </label>
                  <span className="shrink-0 text-xs text-muted-foreground">{RULE_LABEL[c.ruleType]}</span>
                </li>
              );
            })}
          </ul>
        )}
      </div>
    </div>
  );
}
