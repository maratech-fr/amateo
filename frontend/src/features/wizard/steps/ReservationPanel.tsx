import { useState } from "react";

import { useEntryConflicts } from "@/features/cockpit/queries";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { VenueSelect } from "@/shared/components/ui/venue-select";
import { readFailed } from "@/shared/lib/readState";
import { useCanManage } from "@/shared/session/queries";

import type { PriorityTier, VenueTrainingSlot } from "../api";
import { useCoaches, useCoachPlayers, useTeamCoaches } from "@/shared/structure/coaches";
import type { Team } from "@/shared/structure/teams";
import type { Venue } from "@/shared/structure/venues";
import { completeBlockOnCase } from "../lib/blockOccupancy";
import { occupantsBySlot, effectiveSlotCapacity, reservedTeamsBySlot, slotKey } from "../lib/reservationSlots";
import { closuresByVenue, closurePeriodLabel, isSlotClosed } from "../lib/venueClosures";
import { useGridSlots, useReservations, useSharedTrainingBlocks, useTeamSoloBudgets, useVenueTravelTimes, useWizardConstraints } from "../queries";
import { ReservationGrid } from "./ReservationGrid";
import { SlotReservationModal } from "./SlotReservationModal";

/**
 * "Réserver" tab: a per-venue weekly grid of the EDITED LAYER's availability slots — click
 * a slot to pin one or two teams on it (a HARD lock honored at generation). The
 * rank-sorted summary of all reservations lives in the Récap step, not here (kept
 * épuré). Server-backed via the Reservation entity; base plan vs period overlay by
 * `schedulePlanId` (ADR-0002 inv. 5 : la réservation est une RÉPONSE, elle pend au plan).
 */
export function ReservationPanel({
  teams,
  tiers,
  venues,
  schedulePlanId,
  entryId,
  pausedTeamIds,
  disabledVenueIds,
}: {
  teams: Team[];
  tiers: PriorityTier[];
  venues: Venue[];
  schedulePlanId: string | null;
  /** L'entrée de la période (P2-22 D2) — porte les fermetures de gymnase servies par
   *  /calendar-entries/{id}/conflicts. `null` hors période (socle) : le hook est désactivé,
   *  aucune fermeture. On interroge l'id de l'entrée COURANTE (semaine enfant comprise) : le
   *  serveur résout la mère (`parentEntryId ?? id`) pour les fermetures. */
  entryId?: string | null;
  /** Équipes en pause pour la période : NOMMÉES (un épinglage existant reste lisible) mais jamais proposées. */
  pausedTeamIds?: ReadonlySet<string>;
  /** Gymnases désactivés pour la période : ATTEIGNABLES (pour retirer une réservation — le geste correctif) mais marqués, et fermés à l'ajout. */
  disabledVenueIds?: ReadonlySet<string>;
}) {
  // Consultation (Membre) : la grille se lit, aucune case ne s'ouvre.
  const canManage = useCanManage();
  // La grille de la couche éditée — jamais celle de la saison depuis une période :
  // une réservation hors de la grille servie bloquerait la génération (#8).
  const { data: slots = [] } = useGridSlots(schedulePlanId);
  const { data: reservations = [] } = useReservations(schedulePlanId);
  const { data: coachPlayers = [] } = useCoachPlayers();
  const { data: holdConstraints = [] } = useWizardConstraints(entryId);
  // P2-51 — les BLOCS de mutualisation de la portée courante (SEULE notion), posables sur un
  // créneau libre comme une équipe. En portée socle le provider renvoie socle ET périodes : on ne
  // garde que le socle.
  const { data: allSharedBlocks = [] } = useSharedTrainingBlocks(schedulePlanId);
  // Chantier H — la matrice de trajet alimente le calcul du retard d'arrivée dans la modale.
  const { data: venueTravelTimes = [] } = useVenueTravelTimes();
  const sharedBlocks = null === schedulePlanId ? allSharedBlocks.filter((b) => null === b.schedulePlanId) : allSharedBlocks;
  // P2-22 D2 — les fermetures de gymnase de la période. Hors période (entryId null) le hook
  // est désactivé → aucune fermeture, socle inchangé.
  const conflictsQuery = useEntryConflicts(entryId ?? null);
  // P2-9 PR C : le lien équipe→coach permet à la modale de refuser au clic une affectation
  // qui dédoublerait un coach — même règle que le blocage du récap (PR B).
  // ⚠ On passe l'état de la requête, PAS un `= []` de confort : sans les liens, la règle ne
  // trouve JAMAIS de conflit (Map vide ⇒ aucun coach MAIN ⇒ rien à dédoubler). Un repli
  // silencieux éteindrait donc le contrôle pendant le chargement ou après un échec — un
  // fail-OPEN sur la garde même que ce lot ajoute. La modale doit savoir qu'elle ne sait pas.
  const { data: teamCoaches, isPending: coachesPending, isError: coachesFailed, refetch: refetchCoaches } = useTeamCoaches();
  // Chantier H — les coachs nommés, pour que le CTA de relais nomme l'adjoint qui ouvrira.
  const { data: coaches = [] } = useCoaches();
  // P2-60 — le budget solo par équipe de la portée courante (résidu R(T), posées, appartenance à un
  // bloc), calculé et servi par le backend. La modale l'AFFICHE ; sans lui elle ferme la saisie
  // (fail-closed) — on passe donc l'état de la requête, jamais un `= []` de confort.
  const { data: teamSoloBudgets, isPending: budgetsPending, isError: budgetsFailed, refetch: refetchBudgets } = useTeamSoloBudgets(schedulePlanId);
  const [venueId, setVenueId] = useState("");
  const [activeSlot, setActiveSlot] = useState<VenueTrainingSlot | null>(null);

  if (0 === venues.length) {
    return <EmptyHint>Ajoutez d'abord un gymnase et ses créneaux pour pouvoir réserver.</EmptyHint>;
  }

  // FAIL-CLOSED (P2-22 D2) : sans les fermetures, la grille paraîtrait pleinement réservable —
  // le gestionnaire poserait un épinglage sur un jour fermé, orphelin qui bloque la génération.
  // On refuse donc de rendre la grille tant que la lecture a échoué (hors période : hook
  // désactivé → jamais `failed`). Même patron que `PeriodStructure`.
  if (readFailed(conflictsQuery)) {
    return (
      <LoadErrorHint onRetry={() => void conflictsQuery.refetch()}>
        Impossible de vérifier les fermetures de gymnase sur cette période.
      </LoadErrorHint>
    );
  }

  const selected = venues.find((v) => v.id === venueId) ?? venues[0];
  const venueCanSplit = new Map(venues.map((v) => [v.id, v.canSplit]));
  const teamName = new Map(teams.map((t) => [t.id, t.name]));
  const venueSlots = slots.filter((s) => s.venueId === selected.id);
  const closuresOfVenue = closuresByVenue(conflictsQuery.data?.closures ?? []).get(selected.id) ?? [];
  // P2-37 D6 — les gymnases ENTIÈREMENT fermés, tels que le serveur les calcule. Un tel gymnase
  // est bien dans `disabledVenueIds` (via `useActiveVenues`), mais le MOTIF diffère d'un
  // désactivé « override » : on le distingue pour dire à l'écran la même chose que le refus
  // serveur (fermeture, pas désactivation manuelle).
  const fullyClosed = new Set(conflictsQuery.data?.fullyClosedVenueIds ?? []);
  const selectedFullyClosed = fullyClosed.has(selected.id);

  // slotKey → occupant LABELS (noms d'équipes + libellés de créneaux libres, lot 4bis) pour la
  // grille : un créneau libre occupe une place nommée, comptée comme une équipe.
  const reservedNames = occupantsBySlot(reservations, (id) => teamName.get(id) ?? "?");
  // #12 — les cases dont l'ensemble réservé est EXACTEMENT un bloc de mutualisation de la portée
  // (dérivé par le miroir `completeBlockOnCase`) : la grille y affiche « Complet · Groupe … » au lieu
  // du compteur « 2/1 » (le groupe compte pour UN occupant, règle b serveur). Les membres de bloc de
  // la portée sont disponibles via `sharedBlocks` (`teamIds`), socle comme période.
  const blockLikes = sharedBlocks.map((b) => ({ id: b.id, teamIds: b.teamIds }));
  const blockCompleteSlots = new Set(
    [...reservedTeamsBySlot(reservations).entries()].filter(([, ids]) => null !== completeBlockOnCase(ids, blockLikes)).map(([slotKeyValue]) => slotKeyValue),
  );

  return (
    <div>
      <p className="mb-3 text-xs text-muted-foreground">Cliquez un créneau pour y fixer une équipe : la place est réservée pour elle et conservée à chaque régénération. Le récapitulatif des réservations est dans l'étape « Récap ».</p>

      <div className="mb-3 flex items-center gap-2">
        <span className="text-xs font-medium text-muted-foreground">Gymnase</span>
        <VenueSelect
          aria-label="Gymnase"
          wrapperClassName="w-52"
          venues={venues.map((v) => ({ id: v.id, name: v.name, color: v.color, sub: fullyClosed.has(v.id) ? "fermé cette période" : disabledVenueIds?.has(v.id) ? "désactivé pour cette période" : undefined }))}
          value={selected.id}
          onValueChange={(next) => {
            setActiveSlot(null); // never leave a modal open on a slot from the previous venue
            setVenueId(next);
          }}
        />
      </div>

      {/* P3-20 (2026-08-06) — ce gymnase ne sert plus la période. Ses réservations ne
          bloquent PLUS la génération (`OrphanPinGuard` les ignore : le solveur ne les
          verra jamais) et elles sont CONSERVÉES — réactiver rend la saisie telle quelle.
          L'écran reste atteignable pour le geste CORRECTIF (retirer), fermé au geste
          fautif (ajouter). L'ancien texte annonçait un blocage qui n'existe
          plus — le laisser aurait fait courir le gestionnaire après un faux problème. */}
      {/* P2-37 D6 — deux motifs, deux textes : entièrement fermé (fermeture datée, on ajuste la
          fermeture) vs désactivé « override » (on réactive le gymnase). Les deux conservent les
          réservations et ferment l'ajout ; seul le geste de sortie diffère. */}
      {selectedFullyClosed ? (
        <NoticeBanner
          tone="warning"
          className="mb-3"
          message={
            <>
              {selected.name} est indisponible sur toute la période{closuresOfVenue.length > 0 ? ` — ${closuresOfVenue.map(closurePeriodLabel).join(" · ")}` : ""} : ses créneaux et ses réservations ne partiront pas au système. Elles sont conservées — ajustez ou levez la fermeture pour le rouvrir. On ne peut plus en ajouter ici.
            </>
          }
        />
      ) : disabledVenueIds?.has(selected.id) ? (
        <NoticeBanner
          tone="warning"
          className="mb-3"
          message={`${selected.name} est désactivé pour cette période : ses créneaux et ses réservations ne partiront pas au système. Elles sont conservées — réactiver le gymnase les rend telles quelles. On ne peut plus en ajouter ici.`}
        />
      ) : null}

      <ReservationGrid
        venue={selected}
        slots={venueSlots}
        reservedTeams={reservedNames}
        slotKeyOf={(s) => slotKey(s.venueId, s.dayOfWeek, s.startTime)}
        capacityOf={(s) => effectiveSlotCapacity(s, venueCanSplit)}
        onSelectSlot={setActiveSlot}
        closures={closuresOfVenue}
        blockCompleteSlots={blockCompleteSlots}
        readOnly={!canManage}
      />

      {null !== activeSlot ? (
        <SlotReservationModal
          slot={activeSlot}
          venue={selected}
          teams={teams}
          tiers={tiers}
          reservations={reservations}
          teamCoaches={teamCoaches ?? null}
          coaches={coaches}
          coachesPending={coachesPending}
          coachesFailed={coachesFailed}
          onRetryCoaches={() => void refetchCoaches()}
          venues={venues}
          disabledVenueIds={disabledVenueIds}
          pausedTeamIds={pausedTeamIds}
          slotClosed={isSlotClosed(activeSlot, closuresOfVenue)}
          venueFullyClosed={selectedFullyClosed}
          venueClosures={closuresOfVenue}
          venueCanSplit={venueCanSplit}
          sharedTrainingBlocks={sharedBlocks}
          coachPlayers={coachPlayers}
          constraints={holdConstraints}
          venueTravelTimes={venueTravelTimes}
          teamSoloBudgets={teamSoloBudgets ?? null}
          budgetsPending={budgetsPending}
          budgetsFailed={budgetsFailed}
          onRetryBudgets={() => void refetchBudgets()}
          schedulePlanId={schedulePlanId}
          onClose={() => setActiveSlot(null)}
        />
      ) : null}
    </div>
  );
}
