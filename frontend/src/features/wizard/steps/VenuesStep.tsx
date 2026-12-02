import { Route, Trash2 } from "lucide-react";
import { type ReactNode, useEffect, useRef, useState } from "react";
import { useSearchParams } from "react-router";

import { Button } from "@/shared/components/ui/button";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { DeleteConfirm } from "@/shared/components/ui/delete-confirm";
import { Input } from "@/shared/components/ui/input";
import { Modal } from "@/shared/components/ui/modal";
import { Select } from "@/shared/components/ui/select";
import { useTravelStream } from "@/shared/lib/travelStream";
import { cn } from "@/shared/lib/utils";
import { toast } from "@/shared/stores/toastStore";

import { MatchWindowsEditor } from "@/features/matches/MatchWindowsEditor";
import { matchVenueIds } from "@/features/matches/lib/matchAccess";
import { useVenueMatchWindows } from "@/features/matches/queries";
import { VenueIdentityEditor } from "@/features/structure/VenueIdentityEditor";

import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { readFailed } from "@/shared/lib/readState";
import { useCanWrite } from "@/shared/session/canWrite";
import { useMe } from "@/shared/session/queries";

import type { VenueOccupancy, VenueTrainingSlot } from "../api";
import { useVenues, type Venue } from "@/shared/structure/venues";
import { DAYS, hhmm } from "../lib/days";
import { occupancyPlacementError, slotPlacementError } from "../lib/slotOverlap";
import { useCreateSlot, useCreateVenueOccupancy, useDeleteSlot, useDeletionImpact, usePlanVenues, useUpdateSlot, useVenueOccupancies, useVenueSlots } from "../queries";
import { useWizardStore } from "../store";
import { useWizardFooter } from "../lib/footerSlot";
import { WIZARD_TEXTS } from "../texts";
import { OccupancyEditor } from "./OccupancyEditor";
import { OccupancyOverlapNotice } from "./OccupancyOverlapNotice";
import { PeriodPlanOpener } from "./PeriodPlanOpener";
import { PeriodVenuesEditor } from "./PeriodVenueGrid";
import { PlacementKindBar, type PlacementKind } from "./PlacementKindBar";
import { StructureLink } from "./StructureLink";
import { VenueParticipatesBox } from "./VenueParticipatesBox";
import { TravelMatrixModal } from "./TravelMatrixModal";
import { VenueAvailabilityGrid } from "./VenueAvailabilityGrid";
import { CapacitySelect, DurationSelect, GroupLabelField, SharedSlotHint, SlotEndField } from "./slotFields";
import { WEEK } from "../lib/weekGrid";
import { venuesWithoutSlot } from "../lib/useStepValidation";

function SlotEditor({
  slot,
  canSplit,
  otherSlots,
  otherOccupancies,
  onClose,
}: {
  slot: VenueTrainingSlot;
  canSplit: boolean;
  otherSlots: VenueTrainingSlot[];
  /** Les occupations du gymnase et de la couche affichés : un créneau ne se déplace pas dessus. */
  otherOccupancies: VenueOccupancy[];
  onClose: () => void;
}) {
  const update = useUpdateSlot();
  const del = useDeleteSlot();
  // P4-108 — cette collection n'était chargée dans CETTE modale que pour compter l'impact
  // d'une suppression de créneau depuis le cache. Le serveur le fait, et lui voit aussi les
  // verrous HARD que la réservation avait matérialisés.
  const [day, setDay] = useState(slot.dayOfWeek);
  const [time, setTime] = useState(hhmm(slot.startTime));
  const [duration, setDuration] = useState(slot.durationMinutes);
  const [capacity, setCapacity] = useState(slot.capacity);
  const [groupLabel, setGroupLabel] = useState(slot.groupLabel ?? "");
  const [error, setError] = useState<string | null>(null);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const slotImpact = useDeletionImpact("slot", confirmDelete ? slot.id : null);

  const save = () => {
    // Minuit puis chevauchement — même foyer que la pose au clic (`slotPlacementError`),
    // `otherSlots` excluant déjà le créneau édité.
    const invalid = slotPlacementError(otherSlots, day, time, duration, otherOccupancies);
    if (null !== invalid) {
      setError(invalid);
      return;
    }
    const effCapacity = canSplit ? capacity : 1;
    // Close ONLY once the write succeeds. If the backend rejects it (e.g. a stale
    // cache let a now-overlapping edit slip past the client check, caught by the
    // server backstop), keep the modal open so the edit is not silently lost and
    // the user can adjust — the global mutation net surfaces the error toast.
    // Otherwise a rejected edit would look saved (modal already gone).
    // Le libellé ne part QUE sur un créneau partageable (capacité effective ≥ 2) — sinon null,
    // pour ne pas provoquer le 422 du backend (P2-17).
    update.mutate(
      { id: slot.id, body: { venueId: slot.venueId, dayOfWeek: day, startTime: time, durationMinutes: duration, capacity: effCapacity, groupLabel: effCapacity >= 2 ? groupLabel : null } },
      { onSuccess: onClose },
    );
  };

  return (
    <Modal
      label={WIZARD_TEXTS.editSlotTitle}
      title={WIZARD_TEXTS.editSlotTitle}
      onClose={onClose}
      footer={
        <>
          <Button variant="ghost" className="text-destructive" onClick={() => setConfirmDelete(true)}>
            <Trash2 className="size-4" />
            {WIZARD_TEXTS.deleteLabel}
          </Button>
          <Button onClick={save} disabled={update.isPending}>
            {WIZARD_TEXTS.save}
          </Button>
        </>
      }
    >
      <div className="mt-3 flex flex-wrap items-end gap-3">
        <label className="text-xs text-muted-foreground">
          {WIZARD_TEXTS.slotDayLabel}
          <Select aria-label={WIZARD_TEXTS.slotDayLabel} className="mt-0.5 h-9" wrapperClassName="w-28" value={day} onChange={(e) => (setDay(Number(e.target.value)), setError(null))}>
            {/* Les SEPT jours, lus de la géométrie partagée. Ce select portait sa PROPRE
                copie amputée du dimanche : un créneau du dimanche — désormais posable —
                s'y ouvrait sur un champ VIDE, et le jour n'était pas rattrapable (P4-37). */}
            {WEEK.map((d) => (
              <option key={d.n} value={d.n}>
                {d.label}
              </option>
            ))}
          </Select>
        </label>
        <label className="text-xs text-muted-foreground">
          {WIZARD_TEXTS.slotStartLabel}
          <Input aria-label={WIZARD_TEXTS.slotStartLabel} type="time" className="mt-0.5 h-9 w-28" value={time} onChange={(e) => (setTime(e.target.value), setError(null))} />
        </label>
        <label className="text-xs text-muted-foreground">
          {WIZARD_TEXTS.slotDurationLabel}
          {/* D8 — « Autre… » ouvre une saisie libre (pas de 15, min 15, fin ≤ minuit vu le début). */}
          <DurationSelect aria-label={WIZARD_TEXTS.slotDurationLabel} className="mt-0.5 h-9" wrapperClassName="w-28" value={duration} present={[slot.durationMinutes]} startTime={time} onChange={(d) => (setDuration(d), setError(null))} />
        </label>
        <SlotEndField startTime={time} duration={duration} />
        {canSplit ? (
          <div className="text-xs text-muted-foreground">
            {/* CapacitySelect's inner select carries the Capacité accessible name. */}
            <span>{WIZARD_TEXTS.capacityLabel}</span>
            <CapacitySelect value={capacity} onChange={setCapacity} canSplit={canSplit} className="mt-0.5 block h-9 w-52" />
          </div>
        ) : null}
      </div>

      {canSplit ? <SharedSlotHint capacity={capacity} /> : null}
      {canSplit ? <GroupLabelField capacity={capacity} value={groupLabel} onChange={setGroupLabel} /> : null}

      {null !== error ? (
        <p role="alert" className="mt-3 text-sm text-destructive">
          {error}
        </p>
      ) : null}

      <DeleteConfirm
        open={confirmDelete}
        entityName={WIZARD_TEXTS.slotEntityName(`${DAYS.find((d) => d.n === slot.dayOfWeek)?.label ?? ""} ${hhmm(slot.startTime)}`).trim()}
        affectsPeriodPlans
        // P4-108 : le serveur compte — l'écran ignorait les verrous HARD que la réservation
        // avait matérialisés, or ils partent avec le créneau.
        impact={slotImpact.data ?? undefined}
        impactLoading={slotImpact.isPending && confirmDelete}
        impactFailed={slotImpact.isError}
        onConfirm={(confirmToken) => {
          // Close only once the delete succeeds (same as save()): a rejected
          // write keeps the editor open instead of silently vanishing.
          del.mutate({ id: slot.id, confirm: confirmToken }, { onSuccess: onClose });
          setConfirmDelete(false);
        }}
        onCancel={() => setConfirmDelete(false)}
      />
    </Modal>
  );
}

/**
 * Étape Gymnases, une pour tous les plannings (lot 6) : l'éditeur de « Structure du club » reçoit les colonnes du
 * planning ouvert — la case « participe » de la ligne du gymnase (`/api/plan_venues`) et la grille du plan. Dans une
 * période, la structure se lit et la grille est celle que la période possède (`PeriodVenuesEditor`).
 */
export function VenuesStep() {
  const mode = useWizardStore((s) => s.mode);
  const calendarEntryId = useWizardStore((s) => s.calendarEntryId);
  const planId = useWizardStore((s) => s.planId);
  const { data: me } = useMe();
  if ("period" === mode) {
    if (null === calendarEntryId) {
      return <EmptyHint>{WIZARD_TEXTS.periodNotFound}</EmptyHint>;
    }
    return null === planId ? <PeriodPlanOpener calendarEntryId={calendarEntryId} /> : <PeriodVenuesEditor calendarEntryId={calendarEntryId} schedulePlanId={planId} />;
  }
  // Le parcours guidé : le club n'a encore rien généré ; ensuite, la corbeille vit dans « Structure du club ».
  return <VenuesEditor seasonPlanId={me?.seasonPlan?.id ?? null} guided={undefined !== me && true !== me.seasonPlan?.hasFinishedVersion} />;
}

/** Le bloc du gymnase choisi, comme en période : une carte, la case « participe » en tête. */
const VENUE_BLOCK_CLASS = "rounded-lg border border-border p-3";

/**
 * Le bloc du gymnase choisi dans le planning de saison : la case « participe » en tête ; décoché, le bloc s'atténue (sa
 * grille reste modifiable). Un échec de lecture des lignes est dit à la place de la case.
 */
function SeasonVenueBlock({ planId, venue, children }: { planId: string; venue: Venue; children: ReactNode }) {
  const lines = usePlanVenues(planId);
  const canWrite = useCanWrite();
  const line = lines.data?.find((l) => l.venueId === venue.id);
  const paused = false === line?.participates;

  return (
    <section className={cn(VENUE_BLOCK_CLASS, paused ? "bg-surface-muted" : "bg-card")}>
      {readFailed(lines) ? (
        <LoadErrorHint className="mb-3" onRetry={() => void lines.refetch()}>{WIZARD_TEXTS.venuePlanLinesLoadError}</LoadErrorHint>
      ) : undefined === line ? null : (
        <header className="mb-3 flex items-center gap-2">
          <VenueParticipatesBox planId={planId} venue={venue} line={line} disabled={!canWrite} />
        </header>
      )}
      {children}
    </section>
  );
}

/**
 * Étape Gymnases du planning de saison : l'identité des gymnases est l'éditeur de « Structure du
 * club » (`VenueIdentityEditor`) ; l'étape y ajoute, sous la fiche du gymnase choisi, sa case du planning,
 * sa grille de créneaux et d'occupations, ses accès match, et la matrice des trajets du pied de page.
 */
function VenuesEditor({ seasonPlanId, guided }: { seasonPlanId: string | null; guided: boolean }) {
  // « Modifier les données du club » : quand le socle (plan de saison) est VALIDÉ, la grille des créneaux
  // se modifie comme avant la validation (lot 5) — le planning validé reste en vigueur, la modification
  // attend la validation.
  const { data: venues = [] } = useVenues();
  const { data: slots = [] } = useVenueSlots();
  const matchWindowsQuery = useVenueMatchWindows();
  const addSlot = useCreateSlot();
  // Occupations de la grille de SAISON (un moment où le gymnase n'est pas au club).
  const { data: occupancies = [] } = useVenueOccupancies();
  const addOccupancy = useCreateVenueOccupancy();
  // Un Membre, ou une saison archivée, lit la grille : rien ne s'y pose.
  const canWrite = useCanWrite();

  // Le gymnase choisi est tenu ici : le lien profond vers un créneau et la matrice des trajets le changent.
  const [selectedId, setSelectedId] = useState("");
  const [duration, setDuration] = useState(90);
  const [editingSlot, setEditingSlot] = useState<VenueTrainingSlot | null>(null);
  // Ce que pose le clic sur la grille : « Créneau » à chaque arrivée et à chaque changement de
  // gymnase ; « Occupation » reste choisi après une pose. Le motif accompagne une occupation.
  const [placementKind, setPlacementKind] = useState<PlacementKind>("slot");
  const [occupancyLabel, setOccupancyLabel] = useState("");
  const [editingOccupancy, setEditingOccupancy] = useState<VenueOccupancy | null>(null);

  /** Changer de gymnase ramène le choix sur « Créneau » et referme ce qui visait l'ancien. */
  const selectVenue = (venueId: string) => {
    setSelectedId(venueId);
    setEditingSlot(null);
    setPlacementKind("slot");
    setOccupancyLabel("");
    setEditingOccupancy(null);
  };

  // P2-53 RMM-8 — « Trajets entre gymnases » : un bouton du pied de page (à côté de « Suivant »),
  // patron du « Trier » des Équipes. Il n'a de sens qu'avec au moins deux gymnases (il faut une
  // paire). Ouvre la matrice de trajet.
  const { setFooterExtra } = useWizardFooter();
  const [matrixOpen, setMatrixOpen] = useState(false);
  useEffect(() => {
    setFooterExtra(
      venues.length >= 2 ? (
        <Button size="sm" variant="outline" onClick={() => setMatrixOpen(true)}>
          <Route className="size-4" />
          {WIZARD_TEXTS.venueTravelButton}
        </Button>
      ) : null,
    );
    return () => setFooterExtra(null);
  }, [venues.length, setFooterExtra]);

  // P4-279 — tant que l'écran « Gymnases » est ouvert, il écoute le flux des trajets (décision
  // fondateur : toast LOCAL, aucune écoute globale dans AppLayout). Le recalcul tourne dans le
  // worker après une écriture géo : à la TRANSITION vers un terminal `VENUE_MATRIX`, on confirme
  // « Trajets recalculés. ». On COMPARE au dernier événement vu (ref initialisée au montage) pour
  // ne PAS toaster sur un terminal DÉJÀ passé (rouvrir l'écran ne rejoue pas un vieux recalcul), et
  // on se tait si `TravelMatrixModal` est ouverte — elle montre déjà sa propre jauge/verdict.
  // Double abonnement Mercure sans souci : `useTravelStream` est un singleton ref-compté
  // (`shared/lib/travelStream.ts`) — modale + écran partagent une seule connexion.
  const travelStream = useTravelStream(true);
  const lastTravelRef = useRef(travelStream.latest);
  useEffect(() => {
    const previous = lastTravelRef.current;
    const current = travelStream.latest;
    lastTravelRef.current = current;
    if (current === previous || matrixOpen) {
      return;
    }
    if (null !== current && "VENUE_MATRIX" === current.scope && current.terminal) {
      toast.success(WIZARD_TEXTS.travelRecomputed);
    }
  }, [travelStream.latest, matrixOpen]);

  // P2-25 — deep-link `?step=venues&slot=X` : on POSITIONNE sur CE créneau (on sélectionne son
  // gymnase ET on ouvre son éditeur), pas seulement sur l'écran — arriver sur l'étape sans être
  // sur l'objet ne corrige pas la douleur du fondateur. Un slot introuvable (encore en
  // chargement, ou supprimé) → no-op : atterrissage propre sur l'étape, jamais un écran cassé.
  const [searchParams] = useSearchParams();
  const clearDeepLinkOrigin = useWizardStore((s) => s.clearDeepLinkOrigin);
  const slotTarget = searchParams.get("slot");
  const consumedSlotRef = useRef<string | null>(null);
  useEffect(() => {
    if (null === slotTarget || consumedSlotRef.current === slotTarget) {
      return;
    }
    const slot = slots.find((s) => s.id === slotTarget);
    if (undefined === slot) {
      return; // chargement ou id inconnu → on retentera au prochain render (dep sur slots)
    }
    consumedSlotRef.current = slotTarget;
    // eslint-disable-next-line react-hooks/set-state-in-effect -- one-shot : positionne sur le créneau ciblé (sélection du gymnase + ouverture de son éditeur)
    setSelectedId(slot.venueId);
    setEditingSlot(slot);
  }, [slotTarget, slots]);

  // P1-4 PR B — un gymnase à fenêtre MATCH est légitime sans créneau
  // d'entraînement (loué pour les matchs seulement) : la règle l'épargne, ici
  // comme au gate (useStepValidation — les deux sites bougent ensemble).
  const matchVenues = matchVenueIds(matchWindowsQuery.data ?? []);
  // D-24 : le prédicat vient de la porte — les trois sites partagent la RÈGLE, pas le libellé.
  const emptyVenues = venuesWithoutSlot(venues, slots, matchVenues);

  /** La grille du gymnase choisi, rendue sous sa fiche. */
  const renderGrid = (selected: Venue) => {
    const venueSlots = slots.filter((s) => s.venueId === selected.id);
    const venueOccupancies = occupancies.filter((o) => o.venueId === selected.id);
    // Les fenêtres match du gymnase affiché : la grille les rend en fantôme, la légende
    // n'apparaît que s'il y en a. Une seule dérivation pour les deux — sinon la légende
    // et la grille peuvent finir par ne pas parler du même gymnase.
    const venueMatchWindows = (matchWindowsQuery.data ?? []).filter((w) => w.venueId === selected.id && null == w.openingDate);

    const block = (
      <>
        {!canWrite ? null : (
        /* Slot-placement toolbar — what the click places, then the duration of the next
            dropped block. Capacity is set per-slot in the edit panel (a new slot is always 1). */
        <>
        <div className="mb-3 flex flex-wrap items-center gap-2">
          <span className="text-xs text-muted-foreground">{WIZARD_TEXTS.toPlaceLabel}</span>
          <PlacementKindBar kind={placementKind} onKind={setPlacementKind} label={occupancyLabel} onLabel={setOccupancyLabel} />
          {/* D8 — même sélecteur partagé ; pas d'heure connue ici (le début vient du clic
              sur la grille) : la borne de minuit est vérifiée à la pose (`slotPlacementError`). */}
          <DurationSelect aria-label={WIZARD_TEXTS.durationToPlaceLabel} className="h-9" wrapperClassName="w-24" value={duration} onChange={setDuration} />
          {/* L'indice manquait : la barre annonçait une durée sans dire ce qu'on en fait
              (retour terrain). Il vit ICI, là où le regard est déjà au moment où la
              question se pose. */}
          {/* « un créneau » tout court devenait ambigu dès qu'une plage match s'affiche
              dans la même grille : on dit ce que le clic pose. */}
          <span className="text-xs text-muted-foreground">{"occupancy" === placementKind ? WIZARD_TEXTS.occupancyClickGridHint : WIZARD_TEXTS.clickGridHint}</span>
          {/* La hachure est un motif MUET sans ce mot : elle apparaît dans la grille sans
              que rien n'en dise le sens. La légende ne s'affiche que s'il y a quelque
              chose à légender. */}
          {0 < venueMatchWindows.length ? (
            <span className="ml-auto flex items-center gap-1.5 text-xs text-muted-foreground">
              <span
                aria-hidden="true"
                className="inline-block size-3 rounded-sm border border-dashed border-accent/60"
                style={{ backgroundImage: "repeating-linear-gradient(45deg, color-mix(in oklch, var(--accent) 18%, transparent) 0 4px, transparent 4px 9px)" }}
              />
              {WIZARD_TEXTS.matchAccessHint}
            </span>
          ) : null}
        </div>
        {"occupancy" === placementKind ? <p className="-mt-2 mb-3 text-xs text-muted-foreground">{WIZARD_TEXTS.occupancyHelp}</p> : null}
        </>
        )}

        <VenueAvailabilityGrid
          venue={selected}
          slots={venueSlots}
          matchWindows={venueMatchWindows}
          selectedSlotId={editingSlot?.id ?? null}
          // Un Membre ne pose rien.
          readOnly={!canWrite}
          occupancies={venueOccupancies}
          onSelectOccupancy={canWrite ? (occupancy) => setEditingOccupancy(occupancy) : undefined}
          onAdd={(dayOfWeek, startTime) => {
            if ("occupancy" === placementKind) {
              const label = occupancyLabel.trim();
              const invalidOccupancy = "" === label ? WIZARD_TEXTS.occupancyMissingLabel : occupancyPlacementError(venueSlots, venueOccupancies, dayOfWeek, startTime, duration);
              if (null !== invalidOccupancy) {
                toast.error(invalidOccupancy);
                return;
              }
              addOccupancy.mutate({ venueId: selected.id, dayOfWeek, startTime, durationMinutes: duration, label });
              return;
            }
            const invalid = slotPlacementError(venueSlots, dayOfWeek, startTime, duration, venueOccupancies);
            if (null !== invalid) {
              toast.error(invalid);
              return;
            }
            addSlot.mutate({ venueId: selected.id, dayOfWeek, startTime, durationMinutes: duration, capacity: 1 });
          }}
          onSelect={(slot) => setEditingSlot(slot)}
        />

        <OccupancyOverlapNotice slots={venueSlots} occupancies={venueOccupancies} />

        {null !== editingOccupancy && canWrite ? (
          <OccupancyEditor
            key={editingOccupancy.id}
            occupancy={editingOccupancy}
            otherSlots={venueSlots}
            otherOccupancies={venueOccupancies.filter((o) => o.id !== editingOccupancy.id)}
            onClose={() => setEditingOccupancy(null)}
          />
        ) : null}

        {null !== editingSlot && canWrite ? (
          <SlotEditor
            key={editingSlot.id}
            slot={editingSlot}
            canSplit={selected.canSplit}
            otherSlots={venueSlots.filter((s) => s.id !== editingSlot.id)}
            otherOccupancies={venueOccupancies}
            onClose={() => {
              // Fermer l'éditeur du créneau ciblé = « on a agi » → le retour nommé s'efface.
              const closingId = editingSlot.id;
              setEditingSlot(null);
              if (closingId === consumedSlotRef.current) {
                clearDeepLinkOrigin();
              }
            }}
          />
        ) : null}
      </>
    );

    return (
      <>
        {null === seasonPlanId ? (
          <section className={cn(VENUE_BLOCK_CLASS, "bg-card")}>{block}</section>
        ) : (
          <SeasonVenueBlock planId={seasonPlanId} venue={selected}>
            {block}
          </SeasonVenueBlock>
        )}

        {/* P1-4 PR B — accès MATCH du gymnase : le document qui donne les
            créneaux d'entraînement donne aussi les accès des jours de match —
            un document, un écran. Même éditeur que la page matchs.
            ⚠ Le libellé ne nomme PAS le propriétaire des lieux (« la mairie ») :
            c'est le cas du BCCL, pas de tous les clubs — certains dépendent
            d'un conseil départemental, d'un lycée ou d'une salle privée. */}
        <div className="mt-3 rounded-lg border border-border bg-card p-3">
          <div className="mb-2 text-xs font-medium text-muted-foreground">{WIZARD_TEXTS.matchAccessHeading(selected.name)}</div>
          <MatchWindowsEditor venueId={selected.id} />
        </div>
      </>
    );
  };

  return (
    <div>
      <p className="mb-4 text-sm text-muted-foreground">{WIZARD_TEXTS.venuesIntro}</p>
      {guided ? null : <StructureLink lead={WIZARD_TEXTS.venueStructureLinkLeadDelete} />}

      {emptyVenues.length > 0 ? (
        <p role="alert" className="mb-3 text-sm text-destructive">
          {emptyVenues.length > 1 ? WIZARD_TEXTS.emptyVenuesPlural : WIZARD_TEXTS.emptyVenuesSingular}{" "}
          : {emptyVenues.map((v) => v.name).join(", ")}.
        </p>
      ) : null}

      <VenueIdentityEditor structure="edit" canDelete={guided} selectedId={selectedId} onSelectedIdChange={selectVenue} planColumns={renderGrid} />

      {matrixOpen ? (
        <TravelMatrixModal
          onClose={() => setMatrixOpen(false)}
          onLocateVenue={(venueId) => {
            // « Renseigner l'adresse » d'un gymnase sans géo → on le sélectionne et on ferme la
            // matrice : la fiche du gymnase (avec le champ adresse) est juste en dessous.
            setSelectedId(venueId);
            setMatrixOpen(false);
          }}
        />
      ) : null}
    </div>
  );
}

