import { useCallback, useEffect, useRef, useState } from "react";

import { Input } from "@/shared/components/ui/input";
import { ReadOnlyFieldset } from "@/shared/components/ui/read-only-fieldset";
import { Modal } from "@/shared/components/ui/modal";
import { Spinner } from "@/shared/components/ui/spinner";
import { Tabs, TabPanel } from "@/shared/components/ui/tabs";
import { useCanManage } from "@/shared/session/queries";
import { useTeamLinks } from "@/features/matches/queries";
import { TeamLinksSection } from "@/features/matches/TeamLinksSection";

import type { PriorityTier } from "../api";
import { type Team, useUpdateTeam } from "@/shared/structure/teams";
import { initialLinksTab } from "../lib/linksTab";
import { payload } from "../lib/teamPayload";
import { useSharedTrainingBlocks } from "../queries";
import { TEAMS_TEXTS } from "../texts/teams";
import { SharedTrainingBlockPanel } from "./SharedTrainingBlockPanel";
import { TeamDailyCapPanel } from "./TeamDailyCapPanel";

/**
 * Liens d'une équipe (P2-45) — l'écran unique par équipe, ouvert depuis `TeamsEditor`. Ses onglets dépendent de
 * l'endroit où on l'ouvre (lot 11, T17) : « Structure du club » (`linksMode="structure"`) = Passerelles et Entente ;
 * le Wizard d'un planning (`linksMode="plan"`) = Passerelles, Mutualisation et Séances par jour.
 *
 * #10 — les liens sont SÉPARÉS en onglets (primitive `Tabs`), « Passerelles » à l'ouverture, ou, dans un Wizard,
 * « Mutualisation » si l'équipe a un groupe et aucune passerelle : décidé UNE fois, les deux lectures finies (une
 * lecture en échec ouvre Passerelles), jamais rejoué ensuite. Tous les panneaux restent montés (l'inactif est
 * `hidden`), chacun garde son propre état.
 *
 * Les onglets :
 *  - les PASSERELLES sont celles du CLUB, filtrées à l'équipe d'ouverture : éditables depuis « Structure du
 *    club » (`linksMode="structure"`) ; dans le Wizard d'un planning (`linksMode="plan"`), chacune porte la case de
 *    ce planning (`linksPlanId`) et son intensité ;
 *  - la MUTUALISATION (rendue par `SharedTrainingBlockPanel` — « bloc » est l'image interne côté
 *    backend) est ancrée au PLAN (`schedulePlanId` : `null` = socle, un UUID = période), donc
 *    éditable partout. L'équipe d'ouverture y est pré-cochée (`initialTeamId`) ;
 *  - l'ENTENTE (CTC) (D4, décision fondateur 2026-10-25) est un REPÈRE de club valable toute la
 *    saison, sans effet moteur : elle se règle ici (case + partenaire) par un PUT d'équipe complet,
 *    sur l'équipe d'ouverture SEULE ;
 *  - les SÉANCES PAR JOUR (`TeamDailyCapPanel`) : en saison sur l'équipe (modifiable sous planning de
 *    saison en vigueur, la modification attend la validation) ; en période, sur la surcharge du plan.
 */
export function TeamLinksModal({
  team,
  teams,
  tiers,
  schedulePlanId,
  linksMode,
  linksPlanId,
  pausedTeamIds,
  onClose,
}: {
  team: Pick<Team, "id" | "name">;
  teams: Team[];
  tiers: PriorityTier[];
  /** `null` = socle (saison) ; un UUID = plan de période. Gouverne la mutualisation et les séances par jour. */
  schedulePlanId: string | null;
  linksMode: "structure" | "plan";
  /** Le planning ouvert (`linksMode="plan"`) : ses cases de passerelle. */
  linksPlanId?: string;
  pausedTeamIds?: ReadonlySet<string>;
  onClose: () => void;
}) {
  const linksRead = useTeamLinks();
  const blocksRead = useSharedTrainingBlocks(schedulePlanId);
  const pending = linksRead.isPending || blocksRead.isPending;
  // Sans onglet Mutualisation (« Structure du club »), l'ouverture reste sur Passerelles.
  const openingTab =
    "structure" === linksMode || linksRead.isError || blocksRead.isError ? "passerelles" : initialLinksTab(team.id, linksRead.data ?? [], blocksRead.data ?? []);

  return (
    <Modal label={TEAMS_TEXTS.linksModalTitle(team.name)} title={TEAMS_TEXTS.linksModalTitle(team.name)} onClose={onClose} size="lg">
      {pending ? <Spinner /> : <TeamLinksTabs openingTab={openingTab} team={team} teams={teams} tiers={tiers} schedulePlanId={schedulePlanId} linksMode={linksMode} linksPlanId={linksPlanId} pausedTeamIds={pausedTeamIds} />}
    </Modal>
  );
}

/** Les onglets : monté une fois les lectures finies, `openingTab` ne sert qu'au montage. */
function TeamLinksTabs({
  openingTab,
  team,
  teams,
  tiers,
  schedulePlanId,
  linksMode,
  linksPlanId,
  pausedTeamIds,
}: {
  openingTab: "passerelles" | "mutualisation";
  team: Pick<Team, "id" | "name">;
  teams: Team[];
  tiers: PriorityTier[];
  schedulePlanId: string | null;
  linksMode: "structure" | "plan";
  /** Le planning ouvert (`linksMode="plan"`) : ses cases de passerelle. */
  linksPlanId?: string;
  pausedTeamIds?: ReadonlySet<string>;
}) {
  const [activeTab, setActiveTab] = useState<"passerelles" | "mutualisation" | "entente" | "seances">(openingTab);
  // L'onglet « Séances par jour » lit l'équipe FRAÎCHE (le PUT est complet), jamais le snapshot `team`.
  const fresh = teams.find((t) => t.id === team.id) ?? null;
  const inStructure = "structure" === linksMode;

  return (
    <div className="flex flex-col gap-4">
      <Tabs
        tabs={
          inStructure
            ? [
                { id: "passerelles", label: TEAMS_TEXTS.passerellesTab },
                { id: "entente", label: TEAMS_TEXTS.ctcTabLabel },
              ]
            : [
                { id: "passerelles", label: TEAMS_TEXTS.passerellesTab },
                { id: "mutualisation", label: TEAMS_TEXTS.mutualisationTab },
                { id: "seances", label: TEAMS_TEXTS.dailyCapTab },
              ]
        }
        activeTab={activeTab}
        onTabChange={(id) => setActiveTab(id as "passerelles" | "mutualisation" | "entente" | "seances")}
        ariaLabel={TEAMS_TEXTS.linkTypeAria}
        idPrefix="team-links"
      />
      <TabPanel tabId="passerelles" idPrefix="team-links" active={"passerelles" === activeTab}>
        <TeamLinksSection mode={linksMode} planId={linksPlanId} teams={teams} tiers={tiers} filterTeamId={team.id} />
      </TabPanel>
      {inStructure ? (
        <TabPanel tabId="entente" idPrefix="team-links" active={"entente" === activeTab}>
          <TeamCtcPanel teamId={team.id} teams={teams} />
        </TabPanel>
      ) : (
        <>
          <TabPanel tabId="mutualisation" idPrefix="team-links" active={"mutualisation" === activeTab}>
            <SharedTrainingBlockPanel teams={teams} tiers={tiers} pausedTeamIds={pausedTeamIds} schedulePlanId={schedulePlanId} initialTeamId={team.id} />
          </TabPanel>
          <TabPanel tabId="seances" idPrefix="team-links" active={"seances" === activeTab}>
            {/* Monté à l'ouverture de l'onglet seulement : sans état local à garder, il ne lit la
                surcharge de période que quand on le consulte. */}
            {"seances" === activeTab && null !== fresh ? <TeamDailyCapPanel team={fresh} schedulePlanId={schedulePlanId} readOnly={false} /> : null}
          </TabPanel>
        </>
      )}
    </div>
  );
}

/**
 * Onglet « Entente (CTC) » (D4). Règle l'entente de l'équipe d'OUVERTURE par un PUT d'équipe complet
 * (`useUpdateTeam`), lu de l'équipe FRAÎCHE (`teams`) et non du snapshot `team` (un `Pick`). La case
 * s'enregistre au clic ; le champ partenaire (masqué tant que décoché) au blur, à « Entrée » et au
 * DÉMONTAGE (anti-perte de saisie : « Échap » ferme sans blur). Décocher efface le partenaire.
 * L'enregistrement est silencieux (le filet global `MutationCache.onError` toaste une erreur).
 */
function TeamCtcPanel({ teamId, teams }: { teamId: string; teams: Team[] }) {
  const fresh = teams.find((t) => t.id === teamId) ?? null;
  const update = useUpdateTeam();
  // Un Membre lit l'entente, ne la modifie pas.
  const canManage = useCanManage();

  const [checked, setChecked] = useState(() => true === fresh?.isCtc);
  const [partner, setPartner] = useState(() => fresh?.ctcPartner ?? "");

  // Refs pour un flush STABLE au démontage (patron `flushSort` de `TeamsStep`) : la cleanup ne doit
  // tirer QUE sur unmount, jamais sur un refetch de `teams`. `committed` = le partenaire déjà
  // persisté (état serveur au montage, puis la dernière écriture) — pour ne commiter qu'un changement.
  const freshRef = useRef(fresh);
  const updateRef = useRef(update);
  const partnerRef = useRef(partner);
  const checkedRef = useRef(checked);
  const committedRef = useRef((fresh?.ctcPartner ?? "").trim());
  // Resync des refs APRÈS le rendu (jamais pendant — `react-hooks/refs`), patron `flushSort` de
  // `TeamsStep` : la cleanup de flush lit alors les dernières valeurs sans dépendre d'elles.
  useEffect(() => {
    freshRef.current = fresh;
    updateRef.current = update;
    partnerRef.current = partner;
    checkedRef.current = checked;
  });

  const commitPartner = useCallback(() => {
    const f = freshRef.current;
    if (null === f || !checkedRef.current) {
      return;
    }
    const next = partnerRef.current.trim();
    if (next === committedRef.current) {
      return;
    }
    committedRef.current = next;
    updateRef.current.mutate({ id: f.id, body: payload(f, { isCtc: true, ctcPartner: next || null }) });
  }, []);

  // Flush au démontage (« Échap » ferme la modale sans blur préalable).
  useEffect(() => () => commitPartner(), [commitPartner]);

  const toggle = (value: boolean) => {
    if (null === fresh) {
      return;
    }
    setChecked(value);
    if (value) {
      committedRef.current = partner.trim();
      update.mutate({ id: fresh.id, body: payload(fresh, { isCtc: true }) });
    } else {
      // Décocher efface le partenaire côté serveur ; le buffer est vidé pour ne jamais le re-proposer.
      setPartner("");
      committedRef.current = "";
      update.mutate({ id: fresh.id, body: payload(fresh, { isCtc: false, ctcPartner: null }) });
    }
  };

  return (
    <ReadOnlyFieldset readOnly={!canManage} className="flex flex-col gap-3">
      <p id="team-ctc-help" className="text-xs text-muted-foreground">
        {TEAMS_TEXTS.ctcHelp}
      </p>
      <label className="flex items-center gap-2 text-sm text-foreground">
        <input type="checkbox" className="size-4 shrink-0" checked={checked} aria-describedby="team-ctc-help" onChange={(e) => toggle(e.target.checked)} />
        {TEAMS_TEXTS.ctcCheckboxLabel}
      </label>
      {checked ? (
        <label className="flex max-w-sm flex-col gap-1 text-sm text-foreground">
          {TEAMS_TEXTS.ctcPartnerLabel}
          <Input
            maxLength={120}
            placeholder={TEAMS_TEXTS.ctcPartnerPlaceholder}
            value={partner}
            onChange={(e) => setPartner(e.target.value)}
            onBlur={commitPartner}
            onKeyDown={(e) => {
              if ("Enter" === e.key) {
                e.preventDefault();
                commitPartner();
              }
            }}
          />
        </label>
      ) : null}
    </ReadOnlyFieldset>
  );
}
