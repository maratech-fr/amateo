import { useMemo, useState } from "react";

import { anchorIsWritable, useCalendarEntry, useEntryConflicts, usePeriodAnchor } from "@/features/cockpit/queries";
import { frDateShort } from "@/features/cockpit/lib/date";
import { AccordionSection } from "@/shared/components/ui/accordion";
import { Card, CardContent } from "@/shared/components/ui/card";
import { CtcMark } from "@/shared/components/ui/ctc-mark";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { cn } from "@/shared/lib/utils";

import { FAMILY_LABEL, FAMILY_ORDER, groupConstraints } from "../lib/constraintOrder";
import { LEVEL_LABEL } from "@/shared/lib/teamIdentity";
import { coachMeta, groupedCoaches } from "../lib/ranking";
import type { Reservation } from "../api";
import { slotKey } from "../lib/reservationSlots";
import { postedGroupOnSlot, type PostedGroupLot } from "../lib/groupReservation";
import { toast } from "@/shared/stores/toastStore";
import { coachTeamNames, countSlotsByVenue } from "../lib/summary";
import { useStepValidation } from "../lib/useStepValidation";
import { BlockerList } from "./BlockerList";
import { VenueSwatch } from "@/shared/components/ui/venue-swatch";
import { WELLBEING_RULES } from "../lib/implicitRules";
import { WizardStepLink } from "../WizardStepLink";

import { SectionCountTitle, SummaryRow, TeamTierAccordion } from "./StructureSummary";
import { useActiveTeams, useActiveVenues, useGridSlots, usePriorityTiers, useReservations, useSharedTrainingBlocks, useWizardConstraints, useWizardTeamTags } from "../queries";
import { useCoaches, useCoachPlayers, useTeamCoaches } from "@/shared/structure/coaches";
import { useTeams } from "@/shared/structure/teams";
import { useVenues } from "@/shared/structure/venues";
import { sharedGroupLabel } from "../lib/sharedTraining";
import { WIZARD_TEXTS } from "../texts";
import { useWizardStore } from "../store";
import { groupTeamsByTier, tierGroupLabel } from "@/shared/lib/teamTiers";
import { dayLabel, hhmm } from "../lib/days";
import { dayLabelLong } from "@/shared/lib/days";
import { unservedReservationIds } from "../lib/orphanReservations";
import { closuresByVenue } from "../lib/venueClosures";
import { useDeleteReservation } from "../queries";
import { Button } from "@/shared/components/ui/button";
import { AlertTriangle, Trash2 } from "lucide-react";

import { ManagerOnly } from "@/shared/session/ManagerOnly";

// Manager-facing labels for the FFBB play levels (mirrors the teams step).
/** La cause d'une réservation bloquée, telle que le SERVEUR la donne (l'une de ses deux listes). */
type BlockedCause = "tooMany" | "overlap" | null;

function blockedLabel(cause: "tooMany" | "overlap", dayOfWeek: number): string {
  return "overlap" === cause ? WIZARD_TEXTS.overlappingSessionSameDay(dayLabelLong(dayOfWeek)) : WIZARD_TEXTS.tooManySessionsSameDay(dayLabelLong(dayOfWeek));
}

/**
 * P4-44 / P2-37 D5 — une ligne de réservation. NON SERVIE (créneau déplacé/supprimé, gymnase
 * fermé sur la fenêtre ou ce jour-là, gymnase désactivé), elle se signale AVEC SON MOTIF ET
 * s'enlève : c'est le seul écran capable de la montrer, donc le seul où le geste correctif peut
 * vivre. Le serveur, lui, refuse la RÉSERVATION à la source et l'escamote du payload — mais on
 * n'efface RIEN passivement (décision fondateur : « on ne fait pas de modification passive, on
 * alerte »). La poubelle reste à la main du gestionnaire.
 *
 * `reason` null = servie normalement (lecture seule) ; non-null = le motif, affiché en clair.
 */
function ReservationRow({
  reservation,
  teamName,
  venueName,
  reason,
  blocked = null,
  onRemove,
  busy,
}: {
  reservation: { id: string; teamId: string; venueId: string; dayOfWeek: number; startTime: string };
  teamName: Map<string, string>;
  venueName: Map<string, string>;
  reason: string | null;
  /** Le serveur la désigne (trop de séances ce jour-là, ou chevauchement) : bien servie, mais à retirer. */
  blocked?: BlockedCause;
  onRemove: () => void;
  busy: boolean;
}) {
  const label = teamName.get(reservation.teamId) ?? "?";
  const where = `${venueName.get(reservation.venueId) ?? "?"} · ${dayLabel(reservation.dayOfWeek)} ${hhmm(reservation.startTime)}`;
  const unserved = null !== reason;

  return (
    <SummaryRow
      label={unserved ? <span className="text-destructive">{label} — {reason}</span> : null !== blocked ? <span>{label} — {blockedLabel(blocked, reservation.dayOfWeek)}</span> : label}
      meta={<span className={unserved ? "text-destructive" : undefined}>{where}</span>}
      action={
        unserved || null !== blocked ? (
          <ManagerOnly>
            <Button variant="ghost" size="icon" className="size-7" aria-label={WIZARD_TEXTS.removeReservationLabel(label, where)} disabled={busy} onClick={onRemove}>
              <Trash2 className="size-4" />
            </Button>
          </ManagerOnly>
        ) : undefined
      }
    />
  );
}

/**
 * P2-62 — les réservations NON SERVIES d'une même case formant un entraînement mutualisé se
 * fondent en CETTE ligne : membres nommés, retirés EN LOT (on ne retire pas une équipe d'un groupe,
 * on retire le groupe). Symétrique de {@link ReservationRow}, terminologie « entraînement mutualisé ».
 */
function MutualisationRemovalRow({ label, where, reason, blocked = null, dayOfWeek, onRemove, busy }: { label: string; where: string; reason: string | null; blocked?: BlockedCause; dayOfWeek: number; onRemove: () => void; busy: boolean }) {
  const unserved = null !== reason;

  return (
    <SummaryRow
      label={unserved ? <span className="text-destructive">{label} — {reason}</span> : null !== blocked ? <span>{label} — {blockedLabel(blocked, dayOfWeek)}</span> : label}
      meta={<span className={unserved ? "text-destructive" : undefined}>{where}</span>}
      action={
        unserved || null !== blocked ? (
          <ManagerOnly>
            <Button variant="ghost" size="icon" className="size-7" aria-label={WIZARD_TEXTS.removeLotLabel(label, where)} disabled={busy} onClick={onRemove}>
              <Trash2 className="size-4" />
            </Button>
          </ManagerOnly>
        ) : undefined
      }
    />
  );
}

/**
 * Lot 4bis — une ligne de CRÉNEAU LIBRE (réservation sans équipe, nommée). Comme {@link ReservationRow},
 * le retrait n'est offert au récap que lorsqu'elle est NON SERVIE (orpheline) ; sinon elle se gère
 * depuis l'écran « Réserver ».
 */
function FreeSlotRow({ label, where, reason, onRemove, busy }: { label: string; where: string; reason: string | null; onRemove: () => void; busy: boolean }) {
  const unserved = null !== reason;

  return (
    <SummaryRow
      label={unserved ? <span className="text-destructive">{label} — {reason}</span> : <span>{label} <span className="text-muted-foreground">{WIZARD_TEXTS.freeSlotTag}</span></span>}
      meta={<span className={unserved ? "text-destructive" : undefined}>{where}</span>}
      action={
        unserved ? (
          <ManagerOnly>
            <Button variant="ghost" size="icon" className="size-7" aria-label={`Retirer le créneau libre ${label}`} disabled={busy} onClick={onRemove}>
              <Trash2 className="size-4" />
            </Button>
          </ManagerOnly>
        ) : undefined
      }
    />
  );
}

function Counter({ label, value, sub }: { label: string; value: number; sub?: string }) {
  return (
    <Card>
      <CardContent className="p-3">
        <div className="text-2xl font-semibold">{value}</div>
        <div className="text-xs text-muted-foreground">{label}</div>
        {sub ? <div className="text-xs text-muted-foreground">{sub}</div> : null}
      </CardContent>
    </Card>
  );
}

const empty = <p className="py-1.5 text-sm text-muted-foreground">—</p>;

export function RecapStep() {
  // P2-15 — le récap décrit LA PÉRIODE, pas le club : il annonçait « 49 équipes » quand 6
  // étaient cochées, et listait des gymnases désactivés. Les compteurs comptent donc les
  // ACTIFS ; les équipes en pause restent visibles, BARRÉES, dans le détail dépliable —
  // le récap sert à vérifier ce qu'on va générer, y compris ce qu'on a mis en pause.
  // (Le `planId` vient de l'ancre plus bas ; l'ordre des hooks impose de la lire d'abord.)
  const { data: coaches = [] } = useCoaches();
  const { data: coachPlayers = [] } = useCoachPlayers();
  const { data: teamCoaches = [] } = useTeamCoaches();
  const periodEntryId = useWizardStore((s) => (s.mode === "period" ? s.calendarEntryId : null));
  const periodAnchorEarly = usePeriodAnchor(periodEntryId);
  const layerPlanId = "period" === periodAnchorEarly.state ? periodAnchorEarly.planId : null;
  // Mode période dont l'ancre n'est PAS encore résolue : `layerPlanId` vaut null, donc les
  // listes lues sont celles de la SAISON. Les présenter comme celles de la période serait
  // le mensonge exact que ce lot corrige — on l'annonce (`useStepValidation` bloque déjà
  // la génération sur ces états ; ici c'est l'affichage qui doit cesser de mentir).
  const periodLayerUnresolved = null !== periodEntryId && "period" !== periodAnchorEarly.state;
  // P2-37 D5/D6 — les fermetures de gymnase de la période, calculées SERVEUR. On interroge
  // l'entrée COURANTE (semaine enfant comprise) ; le serveur résout la mère. `fullyClosedVenueIds`
  // rend les gymnases entièrement fermés indisponibles (via `useActiveVenues`), et `closures`
  // sert le MOTIF « gymnase fermé » de la liste des réservations. Rien n'est redérivé côté front.
  const { data: entryConflicts } = useEntryConflicts(periodEntryId);
  const { teams, pausedIds, layerRead: teamsRead } = useActiveTeams(layerPlanId);
  const { venues, disabledIds, layerRead: venuesRead } = useActiveVenues(layerPlanId, entryConflicts?.disabledVenueIds ?? [], entryConflicts?.fullyClosedVenueIds ?? []);
  const { data: allTeams = [] } = useTeams();
  const { data: allVenues = [] } = useVenues();
  const { data: slots = [] } = useGridSlots(layerPlanId);
  // P2-59 — union GENÈSES (datées de l'entrée) ∪ FAITS (datés de la mère), miroir de
  // `CalendarEntry::datedConstraintSourceIds()`. Read-only ici (le récap n'édite pas) : on ne
  // distingue donc pas les natures, on affiche/compte l'union — exactement ce que le solveur
  // lira pour cette semaine. Une entrée RACINE n'a pas de mère (l'appel « faits » est coupé).
  const { data: recapEntry } = useCalendarEntry(periodEntryId);
  const motherEntryId = recapEntry?.parentEntryId ?? null;
  const { data: genesisConstraints = [] } = useWizardConstraints(periodEntryId);
  const factQuery = useWizardConstraints(motherEntryId, null !== motherEntryId);
  const factConstraints = useMemo(() => (null !== motherEntryId ? (factQuery.data ?? []) : []), [motherEntryId, factQuery.data]);
  const constraints = useMemo(() => [...genesisConstraints, ...factConstraints], [genesisConstraints, factConstraints]);
  // Les réservations pendent au PLAN (inv. 5, lot C3) — les contraintes, elles, restent
  // lues par l'entrée (elles décrivent le FAIT).
  // `ready` faux = plan pas encore résolu : ne PAS lire, sinon on sert le socle.
  const { data: reservations = [] } = useReservations(periodAnchorEarly.planId, anchorIsWritable(periodAnchorEarly));
  // Mutualisation (P2-51) — même couche/garde que les réservations : en portée socle le provider
  // renvoie socle ET périodes, on ne garde alors que le socle.
  const { data: sharedBlocksAll = [] } = useSharedTrainingBlocks(periodAnchorEarly.planId, anchorIsWritable(periodAnchorEarly));
  const sharedBlocks = null === layerPlanId ? sharedBlocksAll.filter((b) => null === b.schedulePlanId) : sharedBlocksAll;
  const { data: tiers = [] } = usePriorityTiers();
  const { data: tags = [] } = useWizardTeamTags();
  // D2/D3 (lot 2) — le verdict du récap est la source UNIQUE : blocages (`errors`), warnings du
  // serveur, et notices de créneau partagé typées. Le footer « Continuer vers la génération » est
  // gaté par les mêmes `errors` ; l'accordéon d'alertes (plus bas) réunit les trois.
  const { errors: blockers = [], warnings = [], notices = [], doubledReservationIds = [], overlappingReservationIds = [], ignoredRules = [] } = useStepValidation("recap");
  // Les règles du club que le serveur dit ignorées, nommées par leur titre : un bandeau neutre qui
  // informe, jamais compté parmi les alertes.
  const ignoredRuleTitles = ignoredRules.map((ruleKey) => WELLBEING_RULES.find((rule) => rule.ruleKey === ruleKey)?.title ?? ruleKey);

  // Les équipes en pause : hors des compteurs (elles ne seront pas générées) mais
  // VISIBLES et barrées dans le détail — on doit voir ce qu'on a mis en pause.
  const pausedTeams = allTeams.filter((t) => pausedIds.has(t.id));
  // FAIL-CLOSED (P4-20/P4-1) : tant que les overrides ne sont pas lus, on ne masque RIEN et
  // on le DIT — annoncer des chiffres de saison sur une période serait le mensonge qu'on
  // corrige. ⚠ Mais CHARGER n'est pas ÉCHOUER (revue #342 round 2) : le premier jet criait
  // « n'a pas pu être lu » sur chaque lecture en vol, donc à chaque ouverture. Un bandeau
  // d'alerte qui se déclenche en régime normal n'alerte plus de rien.
  const layerNotices = [
    periodLayerUnresolved ? { message: "Les réglages de cette période ne sont pas encore chargés — les chiffres ci-dessous sont ceux de la saison.", pending: true } : null,
    "ready" === teamsRead ? null : { message: `La sélection d'équipes de la période ${"loading" === teamsRead ? "est en cours de lecture" : "n'a pas pu être lue"} — les chiffres ci-dessous sont ceux de la saison.`, pending: "loading" === teamsRead },
    "ready" === venuesRead ? null : { message: `Les réglages de gymnases de la période ${"loading" === venuesRead ? "sont en cours de lecture" : "n'ont pas pu être lus"} — les chiffres ci-dessous sont ceux de la saison.`, pending: "loading" === venuesRead },
  ].filter((n): n is { message: string; pending: boolean } => null !== n);

  const salaried = coaches.filter((c) => c.isEmployee).length;
  const coachPlayerIds = new Set(coachPlayers.filter((cp) => cp.isActive).map((cp) => cp.coachId));
  const hardConstraints = constraints.filter((c) => c.ruleType === "HARD").length;
  const slotsByVenue = countSlotsByVenue(slots);

  // ⚠ NOMMER ≠ CHOISIR (revue #342). Les libellés se construisent sur les listes
  // COMPLÈTES : une réservation ou une contrainte peut viser une équipe en pause ou un
  // gymnase désactivé, et elle doit rester LISIBLE — sinon le récap affiche « ? » ou
  // « undefined » précisément là où le gestionnaire doit comprendre quoi corriger.
  // Les listes ACTIVES ne servent qu'aux compteurs et aux offres de choix.
  const teamName = new Map(allTeams.map((t) => [t.id, t.name]));
  const venueName = new Map(allVenues.map((v) => [v.id, v.name]));
  const coachName = new Map(coaches.map((c) => [c.id, `${c.firstName} ${c.lastName}`.trim()]));
  // D2 (lot 2) — les notices de créneau partagé sont désormais CALCULÉES par le verdict
  // (`useStepValidation("recap")`, lues plus haut) et rendues dans l'accordéon d'alertes en haut :
  // une seule vérité, partagée avec le rail et le gate (fini la copie locale ici).
  // Reservations ordered by team rank (fanion S → A → B → C → D), then day + time.
  const teamRank = new Map(groupTeamsByTier(teams, tiers).flatMap((g) => g.teams).map((t, i) => [t.id, i]));
  const rankOf = (id: string): number => teamRank.get(id) ?? Number.MAX_SAFE_INTEGER;
  // P2-37 D5 — les réservations qu'AUCUNE génération ne servira. Prédicat LARGE (miroir
  // déclaré de `OrphanPinGuard::unservedReservationIds`) : gymnase hors service (désactivé OU
  // entièrement fermé — `disabledIds` les fond déjà), couple (gymnase, jour) fermé, ou triplet
  // hors grille. C'est le seul écran qui les liste (la grille de « Réserver » boucle sur les
  // créneaux) et donc le seul où le geste correctif — la poubelle — peut vivre. On n'efface
  // RIEN d'office : on ALERTE (décision fondateur).
  // Indispo INFORMATIVE (2026-08-18) — on lit l'ÉTAT EFFECTIF servi (`effectiveClosedWeekdays`,
  // incident × masque manuel composé SERVEUR), plus les fermetures BRUTES : un jour rouvert OPEN
  // n'y figure PAS, donc n'est plus annoncé fermé. Les gymnases DÉSACTIVÉS (dont l'état effectif
  // est vide côté serveur) passent par `disabledVenueIds` servi — c'est ainsi qu'OrphanPinGuard
  // les traite (inertes), le prédicat `unservedReservationIds` en est le miroir déclaré.
  const closedWeekdaysByVenue: Record<string, number[]> = {};
  for (const [venueId, days] of Object.entries(entryConflicts?.effectiveClosedWeekdays ?? {})) {
    closedWeekdaysByVenue[venueId] = Object.keys(days).map(Number);
  }
  const unservedIds = unservedReservationIds(reservations, slots, entryConflicts?.disabledVenueIds ?? [], closedWeekdaysByVenue);
  // Le MOTIF affiché (présentation, pas une décision métier — cf. `matches/lib/diagnostic.ts`) :
  // fermeture (gymnase entièrement fermé OU jour fermé) → « gymnase fermé — {titre} » ; gymnase
  // désactivé « override » → son mode ; sinon → créneau supprimé/déplacé. La fermeture prime : le
  // gestionnaire ajuste la fermeture, pas le mode.
  const fullyClosedVenues = new Set(entryConflicts?.fullyClosedVenueIds ?? []);
  const closureTitleByVenue = new Map<string, string>();
  for (const [venueId, cs] of closuresByVenue(entryConflicts?.closures ?? [])) {
    closureTitleByVenue.set(venueId, cs.map((c) => c.title).join(", "));
  }
  const reservationReason = (r: { id: string; venueId: string; dayOfWeek: number }): string | null => {
    if (!unservedIds.has(r.id)) {
      return null;
    }
    if (fullyClosedVenues.has(r.venueId) || (closedWeekdaysByVenue[r.venueId] ?? []).includes(r.dayOfWeek)) {
      const title = closureTitleByVenue.get(r.venueId);
      return title ? `gymnase fermé — ${title}` : "gymnase fermé";
    }
    // `disabledIds` fond désactivés ET entièrement fermés — la fermeture est déjà traitée, il ne
    // reste ici que le désactivé « override ».
    if (disabledIds.has(r.venueId)) {
      return "gymnase désactivé pour cette période";
    }
    return "créneau supprimé ou déplacé";
  };
  const deleteReservation = useDeleteReservation();
  // N2 (série « uniformité », PR 5/7) — tout retrait passe par une confirmation. Le récap porte
  // DEUX gestes destructifs (une réservation orpheline, un lot mutualisé) : une seule cible en
  // attente, discriminée, les deux confirmées par la même `ConfirmDialog`.
  const [pendingRemoval, setPendingRemoval] = useState<{ kind: "reservation"; id: string; name: string; where: string } | { kind: "lot"; lot: PostedGroupLot; name: string; where: string } | null>(null);

  // Lot 4bis — on sépare les réservations d'ÉQUIPE (groupées par rang) des créneaux LIBRES (sans
  // équipe, leur propre groupe). Les premières seules passent dans le tri/groupage par tier.
  const teamReservations = reservations.filter((r) => null !== r.teamId) as (Reservation & { teamId: string })[];
  const sortedReservations = [...teamReservations].sort((a, b) => rankOf(a.teamId) - rankOf(b.teamId) || a.dayOfWeek - b.dayOfWeek || hhmm(a.startTime).localeCompare(hhmm(b.startTime)));
  const freeSlots = reservations.filter((r) => null === r.teamId).sort((a, b) => a.dayOfWeek - b.dayOfWeek || hhmm(a.startTime).localeCompare(hhmm(b.startTime)));

  // P2-62 — on ne retire pas une équipe d'un groupe, on retire le groupe : les réservations NON
  // SERVIES d'une même case dont l'ensemble égale un entraînement mutualisé se fondent en UNE ligne
  // de lot, retirée en N `DELETE` (que le backend enchaîne en emportant toute la case). Présentation
  // via `postedGroupOnSlot` (miroir de la dérivation serveur, jamais une permission).
  const lotByReservationId = new Map<string, PostedGroupLot>();
  const casesOfUnserved = new Map<string, typeof sortedReservations>();
  const doubledIds = new Set(doubledReservationIds);
  const overlappingIds = new Set(overlappingReservationIds);
  // Le serveur rend deux listes disjointes ; l'écran lit la cause, il ne la déduit jamais des heures.
  const blockedOf = (id: string): BlockedCause => (overlappingIds.has(id) ? "overlap" : doubledIds.has(id) ? "tooMany" : null);
  for (const r of sortedReservations) {
    if (!unservedIds.has(r.id) && null === blockedOf(r.id)) {
      continue;
    }
    const k = slotKey(r.venueId, r.dayOfWeek, r.startTime);
    casesOfUnserved.set(k, [...(casesOfUnserved.get(k) ?? []), r]);
  }
  for (const caseReservations of casesOfUnserved.values()) {
    const lot = postedGroupOnSlot(caseReservations, sharedBlocks);
    if (null !== lot) {
      for (const id of lot.reservationIds) {
        lotByReservationId.set(id, lot);
      }
    }
  }
  // Le lot se rend UNE fois, à sa première réservation dans l'ordre trié ; les autres membres sont
  // escamotés (déjà portés par la ligne de lot).
  const lotAnchorIds = new Set<string>();
  const anchored = new Set<PostedGroupLot>();
  for (const r of sortedReservations) {
    const lot = lotByReservationId.get(r.id);
    if (lot && !anchored.has(lot)) {
      anchored.add(lot);
      lotAnchorIds.add(r.id);
    }
  }
  const removeLot = async (lot: PostedGroupLot): Promise<void> => {
    for (const id of lot.reservationIds) {
      await deleteReservation.mutateAsync(id);
    }
    toast.success(`Entraînement mutualisé ${lot.group.teamIds.map((id) => teamName.get(id) ?? "?").join(" + ")} retiré`);
  };
  const renderReservationRow = (r: (typeof sortedReservations)[number]) => {
    const lot = lotByReservationId.get(r.id);
    if (lot) {
      if (!lotAnchorIds.has(r.id)) {
        return null; // membre non-ancre : porté par la ligne de lot rendue à l'ancre.
      }
      const lotName = lot.group.teamIds.map((id) => teamName.get(id) ?? "?").join(" + ");
      const where = `${venueName.get(r.venueId) ?? "?"} · ${dayLabel(r.dayOfWeek)} ${hhmm(r.startTime)}`;
      return <MutualisationRemovalRow key={`lot-${r.id}`} label={lotName} where={where} reason={reservationReason(r)} blocked={blockedOf(r.id)} dayOfWeek={r.dayOfWeek} onRemove={() => setPendingRemoval({ kind: "lot", lot, name: lotName, where })} busy={deleteReservation.isPending} />;
    }
    return <ReservationRow key={r.id} reservation={r} teamName={teamName} venueName={venueName} reason={reservationReason(r)} blocked={blockedOf(r.id)} onRemove={() => setPendingRemoval({ kind: "reservation", id: r.id, name: teamName.get(r.teamId) ?? "?", where: `${venueName.get(r.venueId) ?? "?"} · ${dayLabel(r.dayOfWeek)} ${hhmm(r.startTime)}` })} busy={deleteReservation.isPending} />;
  };
  // Coaches split into staffing groups (Salariés / Coachs-joueurs / Bénévoles),
  // each shown under its own header (user request — same as the constraint tab).
  const coachGroups = useMemo(() => {
    const g = groupedCoaches(coaches, new Set(coachPlayers.filter((cp) => cp.isActive).map((cp) => cp.coachId)));
    return ([["salaried", "Salariés"], ["player", "Coachs-joueurs"], ["other", "Bénévoles"]] as const).map(([k, label]) => ({ label, coaches: g[k] })).filter((s) => s.coaches.length > 0);
  }, [coaches, coachPlayers]);
  // Constraints grouped by FAMILY, then by the family's own grouping dimension
  // (coach→staffing, gymnase→venue, horaire/jours→axis) — same as each tab.
  const constraintFamilies = useMemo(() => {
    const ctx = {
      // Groupement = NOMMAGE : une contrainte visant une équipe en pause doit rester
      // listée (le compteur, lui, ne la compte pas). La filtrer la faisait disparaître.
      teams: allTeams,
      tiers,
      tags,
      coaches,
      coachPlayerIds: new Set(coachPlayers.filter((cp) => cp.isActive).map((cp) => cp.coachId)),
      venues: allVenues,
      coachName: (id: string) => coachName.get(id) ?? "Coach",
      venueName: (id: string) => venueName.get(id) ?? "Gymnase",
    };
    const isKnownFamily = (f: string): boolean => (FAMILY_ORDER as readonly string[]).includes(f);
    return [
      ...FAMILY_ORDER.map((family) => ({ family: family as string, sections: groupConstraints(constraints.filter((c) => c.family === family), family, ctx) })),
      { family: "OTHER", sections: groupConstraints(constraints.filter((c) => !isKnownFamily(c.family)), "OTHER", ctx) },
    ].filter((g) => g.sections.length > 0);
    // coachName/venueName are fresh Maps each render; the real inputs are the data.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [constraints, allTeams, tiers, tags, coaches, coachPlayers, allVenues]);
  // A team's main coach (fallback: its first linked coach) — shown inline in italic.
  const mainCoachName = (teamId: string): string | null => {
    const links = teamCoaches.filter((tc) => tc.teamId === teamId);
    const link = links.find((tc) => "MAIN" === tc.role) ?? links[0];
    const coach = link ? coaches.find((c) => c.id === link.coachId) : undefined;
    return coach ? `${coach.firstName} ${coach.lastName}`.trim() : null;
  };

  // Une mention (ton `muted`) informe sans rien demander : elle ne compte pas comme une alerte.
  const alertCount = warnings.length + notices.filter((notice) => "muted" !== notice.tone).length;
  const noticeBanners = notices.map((notice) => (
    // Partiel = warning (une place se PERD) ; non réservé = information neutre (le système
    // fera un choix légitime). Le ton visuel suit la gravité (même œil que layerNotices).
    <NoticeBanner
      key={notice.key}
      tone={notice.tone}
      message={
        <>
          <span className="font-medium">{notice.place}</span> : {notice.message}
        </>
      }
    />
  ));

  return (
    <div>
      <p className="mb-4 text-sm text-muted-foreground">{null === periodEntryId ? "Cartographie de votre club avant génération." : "Cartographie de cette période avant génération."}</p>
      {layerNotices.map((notice) =>
        notice.pending ? (
          <p key={notice.message} className="mb-3 rounded-md px-3 py-2 text-sm text-muted-foreground">
            {notice.message}
          </p>
        ) : (
          <NoticeBanner key={notice.message} tone="warning" className="mb-3" message={notice.message} />
        ),
      )}
      {/* D3 (lot 2, revirement fondateur 2026-10-09) — l'accordéon d'alertes vit EN HAUT du récap,
          OUVERT par défaut : tout ce qui pèse sur la décision de lancer (blocages + notices de
          créneau partagé + warnings serveur) y est réuni. Rouge si ≥ 1 blocage, sinon orange ; le
          sens vit dans le TITRE (icône + couleur), l'accordéon partagé portant son liseré teal. Le
          bas de page ne garde qu'UNE ligne d'état courte. L'ancienne décision (2026-08-04 : encart
          « en bas, avec la zone de décision ») est explicitement revue. */}
      {blockers.length + alertCount > 0 ? (
        <AccordionSection
          defaultOpen
          className="mb-4"
          title={
            // Le TEXTE porte toujours le sens (les mots « blocage(s) »/« alerte(s) ») et reste
            // `text-foreground` (jamais `text-warning`/`text-destructive` en TEXTE sur bg-card,
            // sous l'AA sur leur teinte) ; la sévérité se LIT en plus sur l'icône (élément
            // graphique, AA 1.4.11 ≥ 3:1), rouge si blocage, orange sinon.
            blockers.length > 0 ? (
              <span className="flex items-center gap-2 text-sm font-semibold text-foreground">
                <AlertTriangle className="size-4 text-destructive" aria-hidden="true" />
                {blockers.length} blocage(s) à corriger avant de générer
              </span>
            ) : (
              <span className="flex items-center gap-2 text-sm font-semibold text-foreground">
                <AlertTriangle className="size-4 text-warning" aria-hidden="true" />
                {alertCount} alerte(s) à vérifier
              </span>
            )
          }
        >
          <div className="space-y-2">
            <BlockerList blockers={blockers} />
            {noticeBanners}
            {warnings.map((warning) => (
              <NoticeBanner key={warning} tone="warning" message={warning} />
            ))}
          </div>
        </AccordionSection>
      ) : notices.length > 0 ? (
        <div className="mb-4 space-y-2">{noticeBanners}</div>
      ) : null}
      {ignoredRules.length > 0 ? (
        <NoticeBanner tone="muted" className="mb-4" message={WIZARD_TEXTS.ignoredRules(ignoredRuleTitles)}>
          <WizardStepLink step="constraints" params={{ rule: ignoredRules[0] }} className="text-xs font-medium text-accent underline underline-offset-2 hover:text-accent">
            {WIZARD_TEXTS.ignoredRulesLink}
          </WizardStepLink>
        </NoticeBanner>
      ) : null}
      {/* P4-107 (4ᵉ tranche) — la bande de cartes est BORNÉE : à 1920 chacune faisait ~460 px
          pour porter un nombre à deux chiffres, et l'œil devait parcourir toute la largeur pour
          lire quatre chiffres qui se comparent. ⚠ Ce cap est un choix ERGONOMIQUE, pas une
          prescription : le corpus de design est muet sur la taille d'une tuile de chiffre, et
          `max-w-3xl` y est une mesure de longueur de LIGNE DE TEXTE — l'emprunter sans le dire
          serait lui faire dire ce qu'il ne dit pas (cf. `frontend-features.md` §6.9). */}
      <div className="mb-4 grid max-w-3xl grid-cols-2 gap-2 sm:grid-cols-4">
        <Counter label={WIZARD_TEXTS.teams} value={teams.length} />
        <Counter label={WIZARD_TEXTS.venues} value={venues.length} />
        <Counter label={WIZARD_TEXTS.coaches} value={coaches.length} sub={`dont ${salaried} salarié(s) · ${coachPlayerIds.size} coach-joueur(s)`} />
        <Counter label={WIZARD_TEXTS.hardConstraints} value={hardConstraints} />
      </div>

      <div className="mb-4 flex flex-col gap-1.5">
        <AccordionSection title={<SectionCountTitle label={WIZARD_TEXTS.teams} count={teams.length} />}>
          {0 === teams.length && 0 === pausedTeams.length ? (
            empty
          ) : (
            <TeamTierAccordion
              teams={pausedTeams.length > 0 ? [...teams, ...pausedTeams] : teams}
              // Tiers open by default: the ranks (S · Fanion → D · Bonus) must be
              // visible at first glance — collapsed inner accordions read as an
              // unsorted flat list to the manager.
              renderRow={(t) => {
                const coach = mainCoachName(t.id);
                const paused = pausedIds.has(t.id);
                return (
                  <SummaryRow
                    key={t.id}
                    label={
                      <span className={cn("flex flex-wrap items-baseline gap-x-2", paused && "text-muted-foreground")}>
                        <span className={cn("inline-flex items-center", paused && "line-through")}>
                        {true === t.isCtc ? <CtcMark partner={t.ctcPartner} /> : null}
                        {t.name}
                      </span>
                        {paused ? <span className="text-xs italic">{WIZARD_TEXTS.pausedForPeriod}</span> : null}
                        {/* P4-58 (c) — l'absence se DIT : une équipe sans coach affichait
                            un blanc, indistinguable d'un oubli de rendu. */}
                        <span className="text-xs italic text-muted-foreground">{coach ?? "Sans coach"}</span>
                        {t.level ? <span className="text-xs italic text-muted-foreground">· {LEVEL_LABEL[t.level]}</span> : null}
                      </span>
                    }
                    meta={`${t.sessionsPerWeek} séance(s)/sem`}
                  />
                );
              }}
            />
          )}
        </AccordionSection>
        <AccordionSection title={<SectionCountTitle label={WIZARD_TEXTS.venues} count={venues.length} />}>
          {0 === venues.length
            ? empty
            : venues.map((v) => (
                <SummaryRow
                  key={v.id}
                  label={
                    <span className="flex items-center gap-2">
                      <VenueSwatch color={v.color ?? "transparent"} className="size-3 border border-border" />
                      {v.name}
                    </span>
                  }
                  meta={`${slotsByVenue.get(v.id) ?? 0} créneau(x)`}
                />
              ))}
        </AccordionSection>
        <AccordionSection title={<SectionCountTitle label={WIZARD_TEXTS.coaches} count={coaches.length} />}>
          {0 === coaches.length
            ? empty
            : coachGroups.map((group) => (
                <div key={group.label} className="mb-2 last:mb-0">
                  <p className="px-1 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{group.label}</p>
                  {group.coaches.map((c) => {
                    const teamsOf = coachTeamNames(c.id, teamCoaches, teamName);
                    const fullName = `${c.firstName} ${c.lastName}`.trim();
                    return (
                      <SummaryRow
                        key={c.id}
                        label={`${fullName}${teamsOf.length > 0 ? ` (${teamsOf.join(", ")})` : ""}`}
                        meta={coachMeta(c.isEmployee, coachPlayerIds.has(c.id), c.gender)}
                      />
                    );
                  })}
                </div>
              ))}
        </AccordionSection>
        <AccordionSection title={<SectionCountTitle label={WIZARD_TEXTS.constraints} count={constraints.length} />}>
          {0 === constraints.length
            ? empty
            : constraintFamilies.map((group) => (
                <div key={group.family} className="mb-3 last:mb-0">
                  {/* Bandeau de TITRE (demande fondateur 2026-08-05) : « Horaires/Jours/
                      Gymnase » ne se démarquait pas — fond accentué + liseré gauche. */}
                  <p className="mb-1 rounded-md border-l-4 border-accent bg-surface-accent px-2 py-1 text-xs font-semibold uppercase tracking-wide text-foreground">{FAMILY_LABEL[group.family] ?? "Autres"}</p>
                  {group.sections.map((section) => (
                    <div key={section.key} className="mb-1 last:mb-0">
                      <p className="px-2 text-xs font-medium text-muted-foreground">{section.label}</p>
                      {section.items.map((c) => {
                        // P2-22 D4 — une fermeture (venue_closed) : le nom porte déjà le titre,
                        // la meta porte les DATES (format fr) plutôt que l'enum de règle.
                        const cfg = c.config;
                        const start = cfg.startDate;
                        const end = cfg.endDate;
                        const meta =
                          "venue_closed" === cfg.type && "string" === typeof start && "string" === typeof end
                            ? `du ${frDateShort(start)} au ${frDateShort(end)}`
                            : c.ruleType;
                        return <SummaryRow key={c.id} label={c.name} meta={meta} />;
                      })}
                    </div>
                  ))}
                </div>
              ))}
        </AccordionSection>
        <AccordionSection title={<SectionCountTitle label={WIZARD_TEXTS.reservations} count={reservations.length} />}>
          {0 === sortedReservations.length && 0 === freeSlots.length
            ? empty
            : (() => {
                // Sections PAR RANG (demande fondateur 2026-08-05) — le tri seul ne se
                // lisait pas : mêmes titres S/A/B/C/D que l'accordéon Équipes, une
                // réservation d'équipe hors couche (en pause) atterrit dans « Autres ».
                const groups = groupTeamsByTier(teams, tiers);
                const grouped = groups
                  .map((g) => ({ g, rows: sortedReservations.filter((r) => g.teams.some((t) => t.id === r.teamId)) }))
                  .filter(({ rows }) => rows.length > 0);
                const known = new Set(grouped.flatMap(({ rows }) => rows.map((r) => r.id)));
                const orphanRows = sortedReservations.filter((r) => !known.has(r.id));
                return (
                  <>
                    {grouped.map(({ g, rows }) => (
                      <div key={g.tier?.id ?? "orphan"} className="mb-2 last:mb-0">
                        <p className="px-1 pb-0.5 pt-1 text-xs font-semibold text-muted-foreground">{tierGroupLabel(g.tier)}</p>
                        {rows.map(renderReservationRow)}
                      </div>
                    ))}
                    {orphanRows.length > 0 ? (
                      <div className="mb-2 last:mb-0">
                        <p className="px-1 pb-0.5 pt-1 text-xs font-semibold text-muted-foreground">{WIZARD_TEXTS.others}</p>
                        {orphanRows.map(renderReservationRow)}
                      </div>
                    ) : null}
                    {/* Lot 4bis — les CRÉNEAUX LIBRES (réservations sans équipe) dans leur propre groupe. */}
                    {freeSlots.length > 0 ? (
                      <div className="mb-2 last:mb-0">
                        <p className="px-1 pb-0.5 pt-1 text-xs font-semibold text-muted-foreground">{WIZARD_TEXTS.freeSlots}</p>
                        {freeSlots.map((r) => (
                          <FreeSlotRow
                            key={r.id}
                            label={r.label ?? "Créneau réservé"}
                            where={`${venueName.get(r.venueId) ?? "?"} · ${dayLabel(r.dayOfWeek)} ${hhmm(r.startTime)}`}
                            reason={reservationReason(r)}
                            onRemove={() => setPendingRemoval({ kind: "reservation", id: r.id, name: r.label ?? "Créneau réservé", where: `${venueName.get(r.venueId) ?? "?"} · ${dayLabel(r.dayOfWeek)} ${hhmm(r.startTime)}` })}
                            busy={deleteReservation.isPending}
                          />
                        ))}
                      </div>
                    ) : null}
                  </>
                );
              })()}
        </AccordionSection>
        <AccordionSection title={<SectionCountTitle label={WIZARD_TEXTS.mutualization} count={sharedBlocks.length} />}>
          {0 === sharedBlocks.length
            ? empty
            : sharedBlocks.map((b) => <SummaryRow key={b.id} label={sharedGroupLabel(b.teamIds, b.commonSessions, (id) => teamName.get(id) ?? "?")} />)}
        </AccordionSection>
      </div>

      {/* D3 (lot 2) — le bas ne porte plus qu'UNE ligne d'état courte : le détail (blocages,
          notices, warnings) vit dans l'accordéon EN HAUT. Un blocage renvoie l'œil vers le haut
          plutôt que de recopier la liste au ras du bouton. */}
      {blockers.length > 0 ? (
        <p className="text-sm text-destructive">{blockers.length} blocage(s) — détail en haut de page.</p>
      ) : (
        <p className="text-sm text-success">{WIZARD_TEXTS.allReady}</p>
      )}
      {/* Respiration avant la barre du bouton « Continuer » (demande fondateur). */}
      <div className="h-4" aria-hidden />

      <ConfirmDialog
        open={null !== pendingRemoval}
        title={null !== pendingRemoval && "lot" === pendingRemoval.kind ? "Retirer cet entraînement mutualisé ?" : "Retirer cette réservation ?"}
        description={null !== pendingRemoval ? WIZARD_TEXTS.removeConfirmDescription(pendingRemoval.name, pendingRemoval.where, null !== periodEntryId) : undefined}
        confirmLabel={WIZARD_TEXTS.removeConfirmLabel}
        destructive
        onConfirm={() => {
          if (null !== pendingRemoval) {
            if ("lot" === pendingRemoval.kind) {
              void removeLot(pendingRemoval.lot);
            } else {
              deleteReservation.mutate(pendingRemoval.id);
            }
          }
          setPendingRemoval(null);
        }}
        onCancel={() => setPendingRemoval(null)}
      />
    </div>
  );
}
