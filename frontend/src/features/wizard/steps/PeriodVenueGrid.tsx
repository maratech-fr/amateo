import { Trash2 } from "lucide-react";
import { useState } from "react";

import { useEntryConflicts } from "@/features/cockpit/queries";
import { frDateShort } from "@/features/cockpit/lib/date";
import { VenueIdentityEditor } from "@/features/structure/VenueIdentityEditor";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { readFailed, readLoading } from "@/shared/lib/readState";
import { dayLabelLong, dayLabelLongCap } from "@/shared/lib/days";
import { Button } from "@/shared/components/ui/button";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { DeleteConfirm } from "@/shared/components/ui/delete-confirm";
import { DELETE_CONFIRM_TEXTS } from "@/shared/components/ui/delete-confirm-texts";
import { Input } from "@/shared/components/ui/input";
import { Modal } from "@/shared/components/ui/modal";
import { Select } from "@/shared/components/ui/select";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { formatDuration } from "@/shared/lib/duration";
import { cn } from "@/shared/lib/utils";
import { toast } from "@/shared/stores/toastStore";

import type { Closure } from "@/features/cockpit/api";

import { useCanManage } from "@/shared/session/queries";

import type { PlanVenue, VenueOccupancy, VenueTrainingSlot } from "../api";
import { useVenues, type Venue } from "@/shared/structure/venues";
import { DAYS, hhmm } from "../lib/days";
import { closuresByVenue, closurePeriodLabel } from "../lib/venueClosures";
import { computeDayMaskToggle, manualClosedWeekdays } from "../lib/venueDays";
import type { DayMask } from "../lib/venueDays";
import { occupancyPlacementError, slotPlacementError } from "../lib/slotOverlap";
import { WIZARD_TEXTS } from "../texts";
import {
  useClearVenuePeriodGrid,
  useCreatePeriodSlot,
  useCreateVenueOccupancy,
  useDeletePeriodSlot,
  useDeletionImpact,
  useGridImpact,
  usePeriodSlots,
  usePlanVenues,
  useReservations,
  useResetVenuePeriodGrid,
  useUpdatePeriodSlot,
  useUpdatePeriodVenueLine,
  useVenueOccupancies,
} from "../queries";
import { WEEK } from "../lib/weekGrid";
import { CapacitySelect, DurationSelect, SharedSlotHint, SlotEndField } from "./slotFields";
import { OccupancyEditor } from "./OccupancyEditor";
import { OccupancyOverlapNotice } from "./OccupancyOverlapNotice";
import { PlacementKindBar, type PlacementKind } from "./PlacementKindBar";
import { StructureLink } from "./StructureLink";
import { VenueAvailabilityGrid } from "./VenueAvailabilityGrid";
import { VenueParticipatesBox } from "./VenueParticipatesBox";

/**
 * L'étape Gymnases d'un plan de période (#8 PR-B, lot 6) : l'éditeur de « Structure du club » en lecture, qui reçoit
 * pour colonne du plan la grille que la période possède (ADR-0002) — un SÉLECTEUR de gymnase, UNE grille à la fois, le
 * même geste d'édition de créneau qu'en saison. Réinventer ce panneau en « une carte par gymnase, toutes montées » avait
 * fait ressurgir tout ce que la saison avait déjà résolu (revue #8 PR-B).
 *
 * DEUX contrôles, pas trois positions (arbitrage fondateur) :
 *  - la case « participe » de la ligne du gymnase dans le plan, qui ne touche JAMAIS la grille ;
 *  - deux ACTIONS destructives — reprendre la grille du planning principal, ou la vider —
 *    chacune confirmée en annonçant les réservations emportées.
 * Recocher ne coûte donc jamais la saisie déjà faite.
 *
 * La grille d'un gymnase DÉCOCHÉ est gelée dans un <fieldset disabled> — inerte à la
 * souris ET au clavier, contrairement à un pointer-events-none (revue #8 PR-B).
 */
export function PeriodVenuesEditor({ calendarEntryId, schedulePlanId }: { calendarEntryId: string; schedulePlanId: string }) {
  const { data: venues = [] } = useVenues();
  const periodSlotsQuery = usePeriodSlots(schedulePlanId);
  // Les occupations de la grille de la période (sa copie, prise à la naissance du plan).
  const occupanciesQuery = useVenueOccupancies(schedulePlanId);
  // La case « participe » de chaque gymnase : sa ligne dans le plan.
  const linesQuery = usePlanVenues(schedulePlanId);
  const conflictsQuery = useEntryConflicts(calendarEntryId);
  const conflicts = conflictsQuery.data;

  const [selectedId, setSelectedId] = useState("");
  const [editingSlot, setEditingSlot] = useState<VenueTrainingSlot | null>(null);
  // Durée du PROCHAIN créneau posé au clic (P4-43). L'état vit ICI et non dans
  // `PeriodVenuePanel` : ce dernier est remonté par `key={selected.id}`, si bien qu'y
  // loger la durée la remettrait à 90 min à chaque changement de gymnase. La saison la
  // conserve (état dans `VenuesEditor`) — la période fait pareil.
  const [posingDuration, setPosingDuration] = useState(90);

  // P4-1 — la grille EST ces deux requêtes : un échec coercé en `[]` afficherait
  // « 0 créneau », indistinguable d'une période délibérément vidée. Le gestionnaire
  // re-dessine sa semaine → doublons de créneaux, ou valide une période qu'il croit
  // sans entraînement. L'échec passe donc avant tout rendu de grille.
  // `readState` plutôt que les drapeaux bruts : un refetch d'arrière-plan raté
  // laisse la donnée en cache intacte — céder la place à une erreur détruirait un
  // écran qui fonctionne. Seul un échec SANS rien à montrer s'affiche.
  if (readLoading(periodSlotsQuery) || readLoading(occupanciesQuery) || readLoading(linesQuery) || readLoading(conflictsQuery)) {
    // Les conflits font partie du chargement : sans eux, la grille se rend avec ZÉRO
    // fermeture affichée — tout paraît permis, et le gestionnaire pose des créneaux dans un
    // gymnase fermé (le vide crédible, version fermetures).
    return <p className="text-xs text-muted-foreground">Chargement de la grille de la période…</p>;
  }
  // Les conflits portent l'interdit « ce gymnase est fermé cette période » : les
  // avaler en `[]` rendrait une grille où tout paraît permis.
  if (readFailed(conflictsQuery)) {
    return (
      <LoadErrorHint onRetry={() => void conflictsQuery.refetch()}>
        Impossible de vérifier les fermetures de gymnase sur cette période.
      </LoadErrorHint>
    );
  }
  // Les lignes du plan portent la case « participe » : un échec rendrait chaque gymnase « coché » à tort.
  if (readFailed(periodSlotsQuery) || readFailed(occupanciesQuery) || readFailed(linesQuery)) {
    return (
      <LoadErrorHint
        onRetry={() => {
          void periodSlotsQuery.refetch();
          void occupanciesQuery.refetch();
          void linesQuery.refetch();
        }}
      >
        Impossible de charger la grille de la période.
      </LoadErrorHint>
    );
  }
  if (0 === venues.length) {
    return <EmptyHint>Aucun gymnase.</EmptyHint>;
  }

  const periodSlots = periodSlotsQuery.data ?? [];
  const lines = linesQuery.data ?? [];
  // D3 (P2-22) — `venueIds` reste l'INDEX des gymnases concernés ; le DÉTAIL (jours fermés,
  // dates, titre) vient de `closures`, au grain JOUR. Le front ne dérive rien : `weekdays` est
  // calculé serveur.
  const closed = new Set(conflicts?.venueIds ?? []);
  // P2-37 D6 — les gymnases ENTIÈREMENT fermés sur la fenêtre, tels que le SERVEUR les
  // calcule (`fullyClosedVenueIds`). Indisponibilité TOTALE : le front la LIT, il ne
  // redérive pas « toutes les dates fermées » (règle d'or) ; la case « participe » reste offerte,
  // la raison s'affiche en information.
  const fullyClosed = new Set(conflicts?.fullyClosedVenueIds ?? []);
  const closuresByV = closuresByVenue(conflicts?.closures ?? []);
  const closureLabelsFor = (venueId: string): string[] => (closuresByV.get(venueId) ?? []).map(closurePeriodLabel);
  // Indispo INFORMATIVE (2026-08-18) — l'état effectif jour par jour, servi AVEC provenance
  // (`effectiveClosedWeekdays`). Le front le LIT ; il ne recompose jamais incident × masque.
  const effectiveClosedWeekdays = conflicts?.effectiveClosedWeekdays;
  const manualDaysFor = (venueId: string): number[] => manualClosedWeekdays(effectiveClosedWeekdays, venueId);
  // P2-43 volet (ii) — les gymnases DÉSACTIVÉS (mode DISABLED), tels que le SERVEUR les calcule.
  const disabledSet = new Set(conflicts?.disabledVenueIds ?? []);
  // L'état effectif que le SÉLECTEUR doit annoncer, par priorité : désactivé (mode) > indisponible
  // toute la période (fermé total) > fermé {jours} (partiel, masque OU indispo) > rien (ouvert).
  // Lu de l'état SERVI, jamais recomposé — un gymnase désactivé cessait sinon d'exister à l'écran.
  const pickerStateLabel = (venueId: string): string => {
    if (disabledSet.has(venueId)) {
      return "désactivé";
    }
    if (fullyClosed.has(venueId)) {
      return "indisponible toute la période";
    }
    const days = Object.keys(effectiveClosedWeekdays?.[venueId] ?? {}).map(Number).sort((a, b) => a - b);
    return days.length > 0 ? `fermé ${days.map((d) => dayLabelLong(d)).join(", ")}` : "";
  };
  // Le bandeau rappelle TOUT ce qui ne sert pas : indisponibilités déclarées ET jours décochés
  // à la main (décision C) — sans quoi un jour fermé d'un clic passait inaperçu hors du gymnase
  // sélectionné.
  const venuesToRemind = venues.filter((v) => closed.has(v.id) || manualDaysFor(v.id).length > 0);

  return (
    <div>
      <StructureLink lead={WIZARD_TEXTS.venueStructureLinkLeadPeriod} />
      <p className="mb-3 text-sm text-muted-foreground">
        Ces créneaux sont repris de votre planning de saison à l’ouverture de la période. Les modifier ici ne change que cette période — cliquez dans la grille pour poser un créneau, un créneau pour l’ajuster.
      </p>

      {/* Indicateur d'ensemble : le badge par gymnase ne montre que le gymnase choisi, or
          un gestionnaire doit voir d'un coup TOUT ce qui ne sert pas (revue #8 PR-B round 2 ;
          décision C 2026-08-18) — les indisponibilités déclarées ET les jours décochés à la
          main — sans quoi il croit un jour/gymnase utilisable et ne comprend pas le résultat. */}
      {venuesToRemind.length > 0 ? (
        <div role="alert" className="mb-3 space-y-1 text-sm text-destructive">
          {venuesToRemind.map((v) => {
            const parts: string[] = [];
            if (closed.has(v.id)) {
              parts.push(closureLabelsFor(v.id).join(" · ") || "Indispo cette période");
            }
            const manual = manualDaysFor(v.id);
            if (manual.length > 0) {
              parts.push(`jours décochés à la main : ${manual.map((d) => dayLabelLong(d)).join(", ")}`);
            }
            return (
              <p key={v.id}>
                <span className="font-medium">{v.name}</span> : {parts.join(" — ")}
              </p>
            );
          })}
        </div>
      ) : null}

      {/* Le sélecteur de gymnase est celui de l'éditeur : chaque option porte en SOUS-LIGNE son état effectif
          (P2-43 volet ii : désactivé / indisponible toute la période / fermé {jours} / rien), le nom reste intact. */}
      <VenueIdentityEditor
        structure="read"
        canDelete={false}
        selectedId={selectedId}
        onSelectedIdChange={(next) => {
          setSelectedId(next);
          setEditingSlot(null); // ne jamais laisser l'éditeur ouvert sur un créneau d'un autre gymnase
        }}
        pickerSub={(venue) => pickerStateLabel(venue.id) || undefined}
        planColumns={(venue) => (
          <PeriodVenueGrid
            key={venue.id}
            venue={venue}
            schedulePlanId={schedulePlanId}
            slots={periodSlots.filter((s) => s.venueId === venue.id)}
            occupancies={(occupanciesQuery.data ?? []).filter((o) => o.venueId === venue.id)}
            line={lines.find((l) => l.venueId === venue.id) ?? null}
            closures={closuresByV.get(venue.id) ?? []}
            fullyClosed={fullyClosed.has(venue.id)}
            effectiveClosed={effectiveClosedWeekdays?.[venue.id] ?? {}}
            syncing={linesQuery.isFetching}
            editingSlot={editingSlot}
            onEditSlot={setEditingSlot}
            posingDuration={posingDuration}
            onPosingDuration={setPosingDuration}
          />
        )}
      />
    </div>
  );
}

function PeriodVenueGrid({
  venue,
  schedulePlanId,
  slots,
  occupancies,
  line,
  closures,
  fullyClosed,
  effectiveClosed,
  syncing,
  editingSlot,
  onEditSlot,
  posingDuration,
  onPosingDuration,
}: {
  venue: Venue;
  schedulePlanId: string;
  slots: VenueTrainingSlot[];
  /** Les occupations du gymnase dans la grille de la période. */
  occupancies: VenueOccupancy[];
  /** La ligne du gymnase dans le plan : sa case « participe », sa fermeture levée et son masque de jours. */
  line: PlanVenue | null;
  closures: Closure[];
  /** Indispo INFORMATIVE (2026-08-18) — gymnase entièrement fermé sur la fenêtre (donnée serveur).
   *  Le geste est désormais ACCEPTÉ ; la raison reste affichée en information, jamais à sa place. */
  fullyClosed: boolean;
  /** L'état effectif jour par jour du gymnase, servi AVEC provenance : `{ jour ISO → provenance }`.
   *  Seuls les jours EFFECTIVEMENT fermés y figurent. Composé SERVEUR — jamais recomposé ici. */
  effectiveClosed: Record<string, "manual" | "default-incident">;
  syncing: boolean;
  editingSlot: VenueTrainingSlot | null;
  onEditSlot: (slot: VenueTrainingSlot | null) => void;
  posingDuration: number;
  onPosingDuration: (minutes: number) => void;
}) {
  const [pending, setPending] = useState<"reset" | "clear" | null>(null);
  // Lot 6, PR 2 — les séances verrouillées que « Reprendre » / « Vider » emporte, lues au serveur à l'ouverture de la fenêtre.
  const gridImpact = useGridImpact(null !== pending && null !== line ? line.id : null);
  const lockedSessions = gridImpact.data?.lockedSessions ?? [];
  // Le créneau « hors grille » dont la suppression attend confirmation : même fenêtre, même annonce que les autres.
  const [offGridDeleting, setOffGridDeleting] = useState<VenueTrainingSlot | null>(null);
  const offGridImpact = useDeletionImpact("slot", offGridDeleting?.id ?? null);
  const { data: reservations = [] } = useReservations(schedulePlanId);
  const createSlot = useCreatePeriodSlot(schedulePlanId);
  const deleteSlot = useDeletePeriodSlot(schedulePlanId);
  const updateLine = useUpdatePeriodVenueLine(schedulePlanId);
  const resetGrid = useResetVenuePeriodGrid(schedulePlanId);
  const clearGrid = useClearVenuePeriodGrid(schedulePlanId);
  const createOccupancy = useCreateVenueOccupancy(schedulePlanId);
  // Le rôle n'est lu que pour les gestes NEUFS de l'onglet (choix [Créneau | Occupation], motif,
  // clic sur une occupation) : les gestes existants restent tels qu'aujourd'hui.
  const canManage = useCanManage();
  // « Créneau » à chaque arrivée et à chaque changement de gymnase (ce panneau est remonté par
  // `key={selected.id}`) ; « Occupation » reste choisi après une pose.
  const [placementKind, setPlacementKind] = useState<PlacementKind>("slot");
  const [occupancyLabel, setOccupancyLabel] = useState("");
  const [editingOccupancy, setEditingOccupancy] = useState<VenueOccupancy | null>(null);
  const posesOccupancy = canManage && "occupancy" === placementKind;

  // Décoché dans le plan : le gymnase ne sert pas cette période, sa grille et son masque restent tels quels.
  const isDisabled = false === line?.participates;
  // `syncing` ferme la fenêtre entre le succès d'une écriture du masque et le refetch des lignes : sans lui, un
  // double-clic repartait d'un masque périmé.
  const modeBusy = updateLine.isPending || syncing;
  const gridBusy = resetGrid.isPending || clearGrid.isPending;
  const reservationCount = reservations.filter((r) => r.venueId === venue.id).length;
  // #8 round 2 finding #6 — un créneau sur un jour que la grille ne montre pas resterait
  // INVISIBLE tout en étant SERVI au solveur. On le rend visible et supprimable plutôt que
  // de le laisser agir en silence.
  //
  // ⚠ Le cas d'origine était le DIMANCHE, que la grille s'arrêtant au samedi ne pouvait pas
  // afficher. P4-37 a traité la cause : les sept jours sont désormais rendus, et ce filet
  // ne rattrape plus qu'un jour ABERRANT (donnée importée, dérive). On le garde pour ça —
  // il coûte une ligne et son absence rendrait le créneau muet.
  const offGridSlots = slots.filter((sl) => !WEEK.some((d) => d.n === sl.dayOfWeek));

  // Le masque manuel STOCKÉ (la ressource que l'écran édite). Le front l'écrit, mais ne
  // recompose jamais l'état effectif — celui-ci vient du serveur (`effectiveClosed`).
  const dayMask: DayMask = line?.dayOverrides ?? {};
  const hasIncident = closures.length > 0;
  const hasOverride = true === line?.closureLifted || Object.keys(dayMask).length > 0;

  // Basculer la coche d'UN jour : écrire l'intention (OPEN/CLOSED) dans le masque SPARSE de la ligne ; un masque
  // redevenu vide s'efface (retour au défaut « hériter »).
  const toggleDay = (weekday: number, currentlyClosed: boolean) => {
    const nextMask = computeDayMaskToggle(dayMask, weekday, currentlyClosed);
    if (null !== line) {
      updateLine.mutate({ id: line.id, body: { dayOverrides: 0 === Object.keys(nextMask).length ? null : nextMask } });
    }
  };

  // Geste gymnase entier — rouvrir les 7 jours malgré l'indisponibilité (masque OPEN×7).
  const reactivateDespite = () => {
    const allOpen: DayMask = { 1: "OPEN", 2: "OPEN", 3: "OPEN", 4: "OPEN", 5: "OPEN", 6: "OPEN", 7: "OPEN" };
    if (null !== line) {
      updateLine.mutate({ id: line.id, body: { dayOverrides: allOpen } });
    }
  };

  // « Revenir au défaut » : fermeture non levée, masque effacé ; la grille n'est pas touchée.
  const backToDefault = () => {
    if (null !== line) {
      updateLine.mutate({ id: line.id, body: { closureLifted: false, dayOverrides: null } });
    }
  };

  return (
    <section aria-label={`Gymnase ${venue.name}`} className="rounded-lg border border-border bg-card p-3">
      <header className="mb-2 flex flex-wrap items-center gap-2">
        <span className={cn("font-medium", isDisabled && "text-muted-foreground line-through")}>{venue.name}</span>
        {null === line ? null : <VenueParticipatesBox planId={schedulePlanId} venue={venue} line={line} disabled={!canManage} />}
        {/* Indispo INFORMATIVE (2026-08-18) — la raison reste affichée en INFORMATION (badge par
            fermeture, grain jour), qu'elle soit partielle ou totale. Elle ne remplace plus
            l'interrupteur : le serveur accepte désormais le geste. */}
        {closures.map((c) => (
          <span key={c.constraintId} className="rounded bg-surface-destructive px-1.5 py-0.5 text-xs font-semibold text-foreground">
            {closurePeriodLabel(c)}
          </span>
        ))}
        <span className="text-xs text-muted-foreground">
          {slots.length} créneau{slots.length > 1 ? "x" : ""}
        </span>
      </header>

      {fullyClosed && !isDisabled ? (
        <p className="mb-2 text-xs text-muted-foreground">
          Ce gymnase est indisponible sur toute la fenêtre (indisponibilité déclarée) — aucune séance n'y sera placée. Vous pouvez rouvrir des jours ci-dessous, ou le préparer pour la suite.
        </p>
      ) : isDisabled ? (
        <p className="mb-2 text-xs text-muted-foreground">Ce gymnase ne sera pas utilisé pour cette période. Sa grille est conservée telle quelle — recochez-le pour la modifier.</p>
      ) : 0 === slots.length ? (
        <p role="alert" className="mb-2 text-sm text-destructive">Aucun créneau : aucune équipe ne pourra s’entraîner dans ce gymnase tant que vous n’en aurez pas posé.</p>
      ) : null}

      {/* Rangée de coches JOUR (indispo INFORMATIVE, 2026-08-18) : la coche du plan fait foi, jour
          par jour. L'état est LU de `effectiveClosed` (composé SERVEUR, avec provenance) ; le clic
          écrit OPEN/CLOSED dans le masque manuel, ou RETIRE l'entrée au retour au défaut. Gymnase
          décoché : la rangée est GELÉE (fieldset) et montre le masque DORMANT — coches conservées. */}
      <fieldset disabled={isDisabled} className={cn("mb-3 min-w-0 border-0 p-0", isDisabled && "opacity-50")}>
        <p className="mb-1 text-xs font-medium text-muted-foreground">Jours ouverts cette période</p>
        <div className="flex flex-wrap gap-x-3 gap-y-1">
          {WEEK.map((d) => {
            // Gymnase décoché : l'état effectif servi l'exclut, on rend alors le masque
            // dormant. Sinon, `effectiveClosed` (serveur) fait foi.
            const closedDay = isDisabled ? "CLOSED" === dayMask[d.n] : undefined !== effectiveClosed[d.n];
            const provenance = effectiveClosed[d.n];
            const reopened = "OPEN" === dayMask[d.n];
            const firstClosure = closures[0];
            const datesSuffix = firstClosure ? ` (du ${frDateShort(firstClosure.startDate)} au ${frDateShort(firstClosure.endDate)})` : "";
            const title = closedDay
              ? "manual" === provenance
                ? "fermé — décoché manuellement"
                : `fermé — indisponibilité déclarée${datesSuffix}`
              : reopened
                ? "ouvert — réactivé malgré l'indisponibilité"
                : "ouvert";
            return (
              <label key={d.n} className="flex items-center gap-1 text-xs text-muted-foreground" title={title}>
                <input
                  type="checkbox"
                  checked={!closedDay}
                  disabled={modeBusy}
                  onChange={() => toggleDay(d.n, closedDay)}
                  aria-label={`${dayLabelLongCap(d.n)} — ${venue.name}`}
                  title={title}
                />
                <span>{d.label}</span>
              </label>
            );
          })}
        </div>
        {isDisabled ? (
          <p className="mt-1 text-xs italic text-muted-foreground">Grille et coches conservées — recochez le gymnase pour les retrouver.</p>
        ) : (
          <p className="mt-1 text-xs text-muted-foreground">Décocher un jour le ferme sur toutes les semaines de la période ; le recocher le rouvre partout.</p>
        )}
        {!isDisabled && (hasIncident || hasOverride) ? (
          <div className="mt-2 flex flex-wrap items-center gap-2">
            {hasIncident ? (
              <Button type="button" size="sm" variant="outline" disabled={modeBusy} onClick={reactivateDespite}>
                Réactiver malgré l&apos;indisponibilité
              </Button>
            ) : null}
            {hasOverride ? (
              <Button type="button" size="sm" variant="ghost" disabled={modeBusy} onClick={backToDefault}>
                Revenir au défaut
              </Button>
            ) : null}
          </div>
        ) : null}
      </fieldset>

      {/* fieldset disabled : gèle la grille à la souris ET au clavier quand le gymnase est
          désactivé — ses boutons sortent de l'ordre de tabulation et ne s'activent pas.
          ⚠ La barre « À poser » est DEDANS, pas au-dessus : le geste qu'elle règle et la
          grille où il s'exerce ne font qu'un. Laissée dehors, son libellé et son indice
          « cliquez la grille » restaient en pleine opacité au-dessus d'une grille gelée —
          une instruction de cliquer là où le clic est impossible (revue #351). */}
      <fieldset disabled={isDisabled} className={cn("min-w-0 border-0 p-0", isDisabled && "opacity-50")}>
        {/* Barre « À poser » — même forme et même rôle qu'en saison (`VenuesStep`) : la durée
            du PROCHAIN créneau posé au clic. Elle manquait ici, et la pose était figée à
            90 min : un créneau de 2h se posait en deux gestes (poser, puis rouvrir
            l'éditeur), et une pose tardive était refusée pour une durée que le gestionnaire
            n'avait pas choisie (P4-43). La capacité, elle, reste réglée par créneau dans
            l'éditeur — un créneau neuf vaut toujours 1, comme en saison. */}
        <div className="mb-3 flex flex-wrap items-center gap-2">
          <span className="text-xs text-muted-foreground">À poser :</span>
          {canManage ? <PlacementKindBar kind={placementKind} onKind={setPlacementKind} label={occupancyLabel} onLabel={setOccupancyLabel} /> : null}
          {/* D8 — sélecteur partagé « Autre… » ; la borne de minuit est vérifiée à la pose. */}
          <DurationSelect aria-label="Durée à poser" className="h-9" wrapperClassName="w-24" value={posingDuration} onChange={onPosingDuration} />
          <span className="text-xs text-muted-foreground">{posesOccupancy ? WIZARD_TEXTS.occupancyClickGridHint : "— cliquez la grille pour ajouter un créneau"}</span>
        </div>
        {posesOccupancy ? <p className="-mt-2 mb-3 text-xs text-muted-foreground">{WIZARD_TEXTS.occupancyHelp}</p> : null}

        <VenueAvailabilityGrid
          venue={venue}
          slots={slots}
          closures={closures}
          selectedSlotId={editingSlot?.id ?? null}
          occupancies={occupancies}
          onSelectOccupancy={canManage ? (occupancy) => setEditingOccupancy(occupancy) : undefined}
          onAdd={(dayOfWeek, startTime) => {
            if (posesOccupancy) {
              const label = occupancyLabel.trim();
              const invalidOccupancy = "" === label ? WIZARD_TEXTS.occupancyMissingLabel : occupancyPlacementError(slots, occupancies, dayOfWeek, startTime, posingDuration);
              if (null !== invalidOccupancy) {
                toast.error(invalidOccupancy);
                return;
              }
              createOccupancy.mutate({ venueId: venue.id, dayOfWeek, startTime, durationMinutes: posingDuration, label });
              return;
            }
            // Un créneau peut finir APRÈS la dernière ligne de la grille — un créneau du
            // soir (22:00–23:30) est légitime, et l'y interdire rendait la période plus
            // stricte que la saison (revue #8 PR-B round 2). La seule borne est MINUIT
            // (P4-37), et son message par défaut nomme désormais la durée : le gestionnaire
            // a la barre « À poser » sous les yeux pour la corriger.
            const invalid = slotPlacementError(slots, dayOfWeek, startTime, posingDuration, occupancies);
            if (null !== invalid) {
              toast.error(invalid);
              return;
            }
            createSlot.mutate({ venueId: venue.id, dayOfWeek, startTime, durationMinutes: posingDuration, capacity: 1 });
          }}
          onSelect={(slot) => onEditSlot(slot)}
        />
      </fieldset>

      {/* Gymnase désactivé : sa grille est gelée, « déplacez-la » serait un ordre impossible. */}
      {!isDisabled ? <OccupancyOverlapNotice slots={slots} occupancies={occupancies} /> : null}

      {offGridSlots.length > 0 && !isDisabled ? (
        <NoticeBanner tone="destructive" className="mt-2">
          <p role="alert" className="text-xs font-medium text-destructive">
            Créneau(x) sur un jour non affichable — servi au système mais invisible sur la grille. Supprimez-le pour ne pas planifier ce jour-là.
          </p>
          <ul className="flex flex-col gap-1">
            {offGridSlots.map((sl) => (
              <li key={sl.id} className="flex items-center justify-between gap-2 text-xs">
                <span>
                  {dayLabelLongCap(sl.dayOfWeek) || `jour ${sl.dayOfWeek}`} {hhmm(sl.startTime)} ({formatDuration(sl.durationMinutes)})
                </span>
                <Button type="button" size="sm" variant="destructive" disabled={deleteSlot.isPending} onClick={() => setOffGridDeleting(sl)}>
                  <Trash2 className="size-4" />
                  Supprimer
                </Button>
              </li>
            ))}
          </ul>
        </NoticeBanner>
      ) : null}
      {/* affectsPeriodPlans non posé : un créneau de période ne touche que cette période (comme `PeriodSlotEditor`). */}
      <DeleteConfirm
        open={null !== offGridDeleting}
        entityName={null === offGridDeleting ? "" : `créneau ${dayLabelLong(offGridDeleting.dayOfWeek) || `jour ${offGridDeleting.dayOfWeek}`} ${hhmm(offGridDeleting.startTime)}`}
        impact={offGridImpact.data ?? undefined}
        impactLoading={offGridImpact.isPending && null !== offGridDeleting}
        impactFailed={offGridImpact.isError}
        onConfirm={(confirmToken) => {
          if (null !== offGridDeleting) {
            deleteSlot.mutate({ id: offGridDeleting.id, confirm: confirmToken });
          }
          setOffGridDeleting(null);
        }}
        onCancel={() => setOffGridDeleting(null)}
      />

      <div className="mt-2 flex flex-wrap items-center gap-2">
        <Button type="button" size="sm" variant="outline" disabled={isDisabled || gridBusy} onClick={() => setPending("reset")}>
          Reprendre la grille du planning de saison
        </Button>
        <Button type="button" size="sm" variant="outline" disabled={isDisabled || gridBusy || (0 === slots.length && 0 === occupancies.length)} onClick={() => setPending("clear")}>
          Vider la grille
        </Button>
      </div>

      {null !== editingSlot && editingSlot.venueId === venue.id && !isDisabled ? (
        <PeriodSlotEditor
          key={editingSlot.id}
          slot={editingSlot}
          schedulePlanId={schedulePlanId}
          canSplit={venue.canSplit}
          otherSlots={slots.filter((s) => s.id !== editingSlot.id)}
          otherOccupancies={occupancies}
          reservationsHere={reservations.filter((r) => r.venueId === venue.id && r.dayOfWeek === editingSlot.dayOfWeek && hhmm(r.startTime) === hhmm(editingSlot.startTime))}
          // P2-43 volet (i) — l'état effectif du gymnase (jour → provenance) + ses fermetures :
          // l'éditeur DIT qu'un créneau tombe un jour fermé (poser reste permis).
          effectiveClosed={effectiveClosed}
          closures={closures}
          onClose={() => onEditSlot(null)}
        />
      ) : null}

      {null !== editingOccupancy && canManage && !isDisabled ? (
        <OccupancyEditor
          key={editingOccupancy.id}
          occupancy={editingOccupancy}
          otherSlots={slots}
          otherOccupancies={occupancies.filter((o) => o.id !== editingOccupancy.id)}
          onClose={() => setEditingOccupancy(null)}
        />
      ) : null}

      <ConfirmDialog
        open={null !== pending}
        destructive
        title={"reset" === pending ? `Reprendre la grille de ${venue.name} ?` : `Vider la grille de ${venue.name} ?`}
        description={
          <>
            {"reset" === pending
              ? `Les créneaux et les occupations de ${venue.name} pour cette période seront remplacés par ceux de votre planning de saison.${reservationCount > 0 ? ` ${reservationCount} réservation${reservationCount > 1 ? "s" : ""} sur ce gymnase ser${reservationCount > 1 ? "ont" : "a"} supprimée${reservationCount > 1 ? "s" : ""}.` : ""}`
              : `Tous les créneaux et toutes les occupations de ${venue.name} pour cette période seront supprimés, à ressaisir.${reservationCount > 0 ? ` ${reservationCount} réservation${reservationCount > 1 ? "s" : ""} sur ce gymnase part${reservationCount > 1 ? "iront" : "ira"} avec eux.` : ""}`}
            {/* Une annonce illisible ne se lit jamais comme « rien ne part » : l'échec se dit, la confirmation reste fermée. */}
            {gridImpact.isError ? <LoadErrorHint className="mt-3" onRetry={() => void gridImpact.refetch()} /> : null}
            {lockedSessions.length > 0 ? (
              <p className="mt-3 text-foreground">
                {WIZARD_TEXTS.gridLockedSessionsLine(lockedSessions)} {DELETE_CONFIRM_TEXTS.lockedSessionsLeaveEveryVersion(lockedSessions.length)}
              </p>
            ) : null}
          </>
        }
        confirmLabel={"reset" === pending ? "Reprendre" : "Vider"}
        // Pas de confirmation à l'aveugle : le bouton attend l'annonce lue.
        confirmDisabled={!gridImpact.isSuccess}
        onConfirm={() => {
          // Actions atomiques sur la ligne du gymnase : elles agissent à chaque appel.
          if (null !== line && "reset" === pending) {
            resetGrid.mutate(line.id, { onSuccess: () => toast.success("Grille reprise du planning de saison") });
          } else if (null !== line) {
            clearGrid.mutate(line.id, { onSuccess: () => toast.success("Grille vidée") });
          }
          onEditSlot(null); // l'éditeur pouvait viser un créneau qu'on vient de détruire
          setEditingOccupancy(null); // idem pour une occupation, supprimée ou recréée par le geste
          setPending(null);
        }}
        onCancel={() => setPending(null)}
      />
    </section>
  );
}

/**
 * Édite un créneau de la période — jour, heure, DURÉE, capacité (gymnase divisible) — ou
 * le supprime. Miroir de `SlotEditor` (saison), câblé sur les hooks de la COUCHE période :
 * mêmes gestes, écriture sur le plan et jamais sur le socle.
 *
 * DÉPLACER un créneau (changer jour/heure) : le BACKEND déplace lui-même les réservations
 * portées par ce créneau vers la nouvelle position (P4-44, EntityCascadeDeleter::
 * moveChildrenOfSlot). Le front ne les supprime donc PAS — les supprimer emporterait aussi
 * leur verrou HARD matérialisé (verrous-V3, 6A 2026-10-10). Si le créneau porte des
 * réservations et que sa position change, on confirme seulement, à titre informatif, que
 * ces réservations suivront le créneau à son nouvel horaire.
 */
function PeriodSlotEditor({
  slot,
  schedulePlanId,
  canSplit,
  otherSlots,
  otherOccupancies,
  reservationsHere,
  effectiveClosed,
  closures,
  onClose,
}: {
  slot: VenueTrainingSlot;
  schedulePlanId: string;
  canSplit: boolean;
  otherSlots: VenueTrainingSlot[];
  /** Les occupations du gymnase dans la grille de la période : un créneau ne se déplace pas dessus. */
  otherOccupancies: VenueOccupancy[];
  reservationsHere: { id: string }[];
  /** P2-43 volet (i) — l'état effectif jour par jour du gymnase (jour ISO → provenance), SERVI. */
  effectiveClosed: Record<string, "manual" | "default-incident">;
  /** Les fermetures déclarées du gymnase (pour dater la cause « indisponibilité déclarée »). */
  closures: Closure[];
  onClose: () => void;
}) {
  const update = useUpdatePeriodSlot(schedulePlanId);
  const del = useDeletePeriodSlot(schedulePlanId);
  const [day, setDay] = useState(slot.dayOfWeek);
  const [time, setTime] = useState(hhmm(slot.startTime));
  const [duration, setDuration] = useState(slot.durationMinutes);
  const [capacity, setCapacity] = useState(slot.capacity);
  const [error, setError] = useState<string | null>(null);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [confirmMove, setConfirmMove] = useState(false);

  const moved = day !== slot.dayOfWeek || time !== hhmm(slot.startTime);
  const slotImpact = useDeletionImpact("slot", confirmDelete ? slot.id : null);
  // Toujours dérivé du cache, et c'est légitime : il sert à la confirmation de DÉPLACEMENT
  // (un autre geste, qui ne détruit pas en cascade), pas à l'annonce de suppression.
  const reservationCount = reservationsHere.length;

  // P2-43 volet (i) — le JOUR édité est-il fermé (état effectif SERVI) ? On ne bloque pas (décision
  // fondateur : poser reste permis) — on le DIT. La provenance choisit la cause (présentation) ; la
  // décision « ce jour est fermé » vient du serveur (présence de la clé).
  const closedProvenance = effectiveClosed[day];
  const firstClosure = closures[0];
  const closedCause =
    "manual" === closedProvenance
      ? "décoché manuellement"
      : `indisponibilité déclarée${firstClosure ? ` du ${frDateShort(firstClosure.startDate)} au ${frDateShort(firstClosure.endDate)}` : ""}`;

  const doSave = () => {
    const effCapacity = canSplit ? capacity : 1;
    // La période n'est pas plus stricte que la saison : un créneau du soir (22:00–23:30)
    // reste légitime, la seule borne est MINUIT — posée en amont par `slotPlacementError`
    // dans `save`, pas ici. Ne referme qu'au succès : une écriture rejetée garde l'éditeur
    // ouvert plutôt que de disparaître en donnant l'illusion d'être enregistrée.
    // Libellé de groupe : il appartient au planning de SAISON (décision fondateur 2026-10-11). En
    // période, le champ n'existe plus et le payload porte toujours null — le back le refuserait
    // sinon (VenueTrainingSlotStateProcessor).
    update.mutate(
      { id: slot.id, body: { venueId: slot.venueId, dayOfWeek: day, startTime: time, durationMinutes: duration, capacity: effCapacity, groupLabel: null } },
      // Le backend déplace lui-même les réservations portées par ce créneau (P4-44) : on ne
      // les supprime plus (ça emporterait leur verrou HARD). On ferme seulement au succès.
      { onSuccess: onClose },
    );
  };

  const save = () => {
    const invalid = slotPlacementError(otherSlots, day, time, duration, otherOccupancies);
    if (null !== invalid) {
      setError(invalid);
      return;
    }
    // Déplacer un créneau réservé emmène ses réservations avec lui (back, P4-44) : on le
    // confirme d'abord, à titre informatif.
    if (moved && reservationCount > 0) {
      setConfirmMove(true);
      return;
    }
    doSave();
  };

  return (
    <Modal
      label="Modifier le créneau"
      title="Modifier le créneau"
      onClose={onClose}
      footer={
        <>
          <Button variant="ghost" className="text-destructive" onClick={() => setConfirmDelete(true)}>
            <Trash2 className="size-4" />
            Supprimer
          </Button>
          <Button onClick={save} disabled={update.isPending}>
            Enregistrer
          </Button>
        </>
      }
    >
      <div className="mt-3 flex flex-wrap items-end gap-3">
        <label className="text-xs text-muted-foreground">
          Jour
          <Select aria-label="Jour" className="mt-0.5 h-9" wrapperClassName="w-28" value={day} onChange={(e) => (setDay(Number(e.target.value)), setError(null))}>
            {/* Idem `VenuesStep` : ce select filtrait le dimanche pour son compte, alors
                que la grille le rend désormais (P4-37). Un créneau du dimanche s'y ouvrait
                sur un champ vide. */}
            {WEEK.map((d) => (
              <option key={d.n} value={d.n}>
                {d.label}
              </option>
            ))}
          </Select>
        </label>
        <label className="text-xs text-muted-foreground">
          Début
          <Input aria-label="Début" type="time" className="mt-0.5 h-9 w-28" value={time} onChange={(e) => (setTime(e.target.value), setError(null))} />
        </label>
        <label className="text-xs text-muted-foreground">
          Durée
          {/* D8 — « Autre… » ouvre une saisie libre (pas de 15, min 15, fin ≤ minuit vu le début). */}
          <DurationSelect aria-label="Durée" className="mt-0.5 h-9" wrapperClassName="w-28" value={duration} present={[slot.durationMinutes]} startTime={time} onChange={(d) => (setDuration(d), setError(null))} />
        </label>
        <SlotEndField startTime={time} duration={duration} />
        {canSplit ? (
          <div className="text-xs text-muted-foreground">
            {/* CapacitySelect porte son propre aria-label="Capacité". */}
            <span>Capacité</span>
            <CapacitySelect value={capacity} onChange={setCapacity} canSplit={canSplit} className="mt-0.5 block h-9 w-52" />
          </div>
        ) : null}
      </div>

      {/* P2-43 volet (i) — le jour édité est fermé : on le DIT, sans rien bloquer (poser reste permis). */}
      {undefined !== closedProvenance ? (
        <NoticeBanner
          tone="warning"
          role="note"
          className="mt-3"
          message={`Créneau inactif — le ${dayLabelLong(day) || `jour ${day}`} est fermé (${closedCause}). Le poser reste possible ; il ne servira pas tant que ce jour reste fermé.`}
        />
      ) : null}

      {canSplit ? <SharedSlotHint capacity={capacity} /> : null}

      {null !== error ? (
        <p role="alert" className="mt-3 text-sm text-destructive">
          {error}
        </p>
      ) : null}

      {/* affectsPeriodPlans NON posé : supprimer un créneau de PÉRIODE ne touche QUE cette
          période, pas « les plannings de période » — l'exagérer trompe (invariant n°4,
          revue #8 PR-B round 2). */}
      <DeleteConfirm
        open={confirmDelete}
        entityName={`créneau ${DAYS.find((d) => d.n === slot.dayOfWeek)?.label ?? ""} ${hhmm(slot.startTime)}`.trim()}
        // P4-108 : compté par le serveur, borné à la COUCHE de ce créneau — un créneau de
        // période n'emporte jamais l'épinglage du planning principal.
        impact={slotImpact.data ?? undefined}
        impactLoading={slotImpact.isPending && confirmDelete}
        impactFailed={slotImpact.isError}
        onConfirm={(confirmToken) => {
          del.mutate({ id: slot.id, confirm: confirmToken }, { onSuccess: onClose });
          setConfirmDelete(false);
        }}
        onCancel={() => setConfirmDelete(false)}
      />

      <ConfirmDialog
        open={confirmMove}
        destructive={false}
        title="Déplacer ce créneau ?"
        description={`Ce créneau porte ${reservationCount} réservation${reservationCount > 1 ? "s" : ""} d'équipe : ${reservationCount > 1 ? "elles suivront" : "elle suivra"} le créneau à son nouvel horaire.`}
        confirmLabel="Déplacer"
        onConfirm={() => {
          setConfirmMove(false);
          doSave();
        }}
        onCancel={() => setConfirmMove(false)}
      />
    </Modal>
  );
}

