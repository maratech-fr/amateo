import { IN_FLIGHT_STATUSES } from "@/shared/lib/scheduleStatus";
import { useQueryClient } from "@tanstack/react-query";
import { AlertTriangle, CalendarRange, GitCompare, Lock, Pencil, Sparkles, Star, Undo2, X } from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useNavigate } from "react-router";

import { useCanManage, useMe, useWorkingSeason } from "@/shared/session/queries";
import { FeedbackButton } from "@/shared/feedback/FeedbackButton";
// Same ["priority_tiers"] query key as the matches/wizard hooks — one cache entry.
import { usePriorityTiers } from "@/features/matches/queries";
import { DeletePlanningButton } from "@/features/cockpit/DeletePlanningButton";
import { ClosureWindowDialog } from "@/features/cockpit/ClosureWindowDialog";
import type { SchedulePlan } from "@/features/cockpit/api";
import { COCKPIT_TEXTS } from "@/features/cockpit/texts";
import { useWizardStore } from "@/features/wizard/store";
import { errorMessage, isBlockerRefusal } from "@/shared/lib/errorMessage";
import { useConstraintValidation, useReservations, useSharedTrainingBlocks, useTeamPeriodOverrides, useWizardTeamTagAssignments, useWizardTeamTags } from "@/features/wizard/queries";
import type { SharedTrainingBlock } from "@/features/wizard/api";
import { coachFullName } from "@/shared/lib/coachName";
import { readFailed, readLoading } from "@/shared/lib/readState";
import { armNavTransition } from "@/shared/stores/navTransitionStore";
import { useCredits } from "@/shared/credits/useCredits";
import { StatusPill } from "@/shared/components/ui/badge";
import { Button } from "@/shared/components/ui/button";
import { EmptyHint, EmptyState } from "@/shared/components/ui/empty-hint";
import { FilterToggle } from "@/shared/components/ui/filter-toggle";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { Input } from "@/shared/components/ui/input";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { PageHeader } from "@/shared/components/ui/page-header";
import { toast } from "@/shared/stores/toastStore";
import { FullPageSpinner, Spinner } from "@/shared/components/ui/spinner";

import { type Slot } from "./api";
import { PLANNING_TEXTS } from "./texts";
import { CompromiseList } from "./CompromiseList";
import { PlacedAbsencesNotice } from "./PlacedAbsencesNotice";
import { PlacedConflictsNotice } from "./PlacedConflictsNotice";
import { PlacedRelaysNotice } from "./PlacedRelaysNotice";
import { DiagnosticsPanel } from "./DiagnosticsPanel";
import { DriftBanner } from "./DriftBanner";
import { EvictConfirmDialog, type EvictDialogPhase } from "./EvictConfirmDialog";
import { LocksPanel } from "./LocksPanel";
import { ExportMenu } from "./ExportMenu";
import { GenerationWaiting } from "./GenerationWaiting";
import { ScheduleStreamWitness } from "./ScheduleStreamWitness";
import { buildTagTeamIds } from "./lib/applicableConstraints";
import { topSeveritySummary } from "./lib/diagnosticsSummary";
import { computeDrift } from "./lib/drift";
import { computeClosedWindows } from "./lib/closedWindows";
import { computeEmptySlots } from "./lib/emptySlots";
import { buildClubView } from "./lib/clubView";
import { ClubViewTable } from "./ClubViewTable";
import { availableResourceGroups, buildGrid, DAYS, type Lookups, slotGroupKey } from "./lib/grid";
import { PlanningToolbar } from "./PlanningToolbar";
import { useCategories, useConstraints, useDeleteSchedule, useDiagnostics, useFillSchedule, useLoadVersion, useMutualizeSlot, useApplyPendingChanges, usePendingChanges, usePendingImpact, usePlacedConflicts, useRegenerate, useRegenerateOverlay, useReworkSchedule, useSchedules, useSlots, useSocleDeviation, useStructureHash, useTrainingSlots, useVenueOccupancies } from "./queries";
import { useCoaches, useCoachPlayers, useTeamCoaches } from "@/shared/structure/coaches";
import { useTeams } from "@/shared/structure/teams";
import { useVenues } from "@/shared/structure/venues";
import { blocksForSlot } from "./lib/blockSession";
import { ResourceFilter } from "./ResourceFilter";
import { SlotDetail } from "./SlotDetail";
import { MutualizeDialog } from "./MutualizeDialog";
import { DropActionMenu } from "./DropActionMenu";
import { MutualizeAtCaseDialog } from "./MutualizeAtCaseDialog";
import { GenerationInProgressError, MutualizationRefusedError } from "./api";

import { stalenessMessage } from "./lib/staleness";
import { StructureChangedBanner } from "./StructureChangedBanner";
import { ClosureStalePlanBanners } from "./StalePlanBanner";
import type { ToReplaceEntry } from "./lib/toReplaceReason";
import { isSeasonPlanType, laterCompletedVersionId, loadedVersionOf, overlayVersionLabels, seasonRepresentative, versionLabelOf, visibleSeasonPlans } from "./lib/versions";
import { useVersionLanding } from "./lib/useVersionLanding";
import { usePeriodClosures } from "./lib/usePeriodClosures";
import { useLockControls } from "./lib/useLockControls";
import { useValidateReopen } from "./lib/useValidateReopen";
import { usePlanHeader } from "./lib/usePlanHeader";
import { useSlotHighlight } from "./lib/useSlotHighlight";
import { useRetouchGestures } from "./lib/useRetouchGestures";
import { SeasonComparisonModal } from "./SeasonComparisonModal";
import { ApplyPendingChangesDialog, ValidateDialog } from "./ValidateDialog";
import { capacityShortfallSentence } from "./lib/capacityShortfall";
import { deviatedSlots } from "./lib/socleDeviationCells";
import { usePlanningStore } from "./store";
import { SocleDeviationLoadError, SocleDeviationPanel } from "./SocleDeviationPanel";
import { ToReplaceList } from "./ToReplaceList";
import { WeekGrid } from "./WeekGrid";

// D-31 : foyer unique dans `api.ts`.
const IN_FLIGHT: readonly string[] = IN_FLIGHT_STATUSES;

/** jour ISO → abréviation, pour le libellé du raccourci d'éviction (« Lun 18:00 »). */
const DAY_ABBR = new Map(DAYS.map((d) => [d.n, d.label]));
/** Liste vide stable : les mémos qui lisent les groupes ne se recalculent pas à chaque rendu pendant la lecture. */
const EMPTY_BLOCKS: SharedTrainingBlock[] = [];

/** `embedded` = rendered inside the wizard's Génération step, where the sticky
 *  wizard header + footer eat extra vertical space, so the grid must be shorter.
 *
 *  `scopePlanId` (bug fondateur 2026-08-19) — la PORTÉE d'affichage : non-null ⇒ l'écran
 *  ne montre QUE les versions de ce plan (une période), y atterrit, en tire son titre et sa
 *  toolbar, et ne retombe JAMAIS sur le plan de saison (fail-closed, doctrine PeriodAnchor).
 *  Null (le défaut, et la page `/planning` autonome) ⇒ comportement STRICTEMENT inchangé :
 *  `pickLandingScheduleId` y reste légitime.
 *
 *  `calendarEntryId` (P2-43 volet v) — l'entrée de calendrier de la PÉRIODE affichée, passée par
 *  `GenerateStep` en embarqué (elle l'a déjà en main). Null (page autonome) ⇒ dérivée du plan de
 *  la version affichée. Sert à LIRE l'état de fermeture des gymnases servi par le backend.
 *
 *  `toReplace` (P2-44 PR-2) — les séances du socle NON reprises par une transcription, SERVIES par
 *  la route et passées par `GenerateStep` (session d'écran). Non-vide ⇒ panneau « à replacer » +
 *  mise en évidence des vides. Null (page autonome, ou pas de transcription) ⇒ rien de tout ça.
 *
 *  `isClosurePeriod` (P2-44 PR-5) — la période affichée est une FERMETURE (`GenerateStep` lit déjà
 *  `periodEntry.periodType`, le serveur reste seul juge — la route refuse 422 sinon). En embarqué,
 *  SEUL déclencheur du « Bilan par rang » ; sur `/planning` autonome, c'est le TYPE de la version
 *  affichée (CLOSURE) qui l'arme. Une vacance ou une version de saison n'appellent JAMAIS la route. */

export function PlanningPage({ embedded = false, scopePlanId = null, calendarEntryId = null, toReplace = null, isClosurePeriod = false, onDisplayedScheduleChange }: { embedded?: boolean; scopePlanId?: string | null; calendarEntryId?: string | null; toReplace?: ToReplaceEntry[] | null; isClosurePeriod?: boolean; onDisplayedScheduleChange?: (id: string | null) => void } = {}) {
  // UXS-09 — on garde l'objet query : `readFailed` distingue « aucun planning » d'« échec de
  // lecture », pour ne pas renvoyer le gestionnaire au wizard sur une panne réseau. `useMemo` et non
  // `?? []` : le repli littéral fabriquait un tableau NEUF à chaque rendu, invalidant les `useMemo`
  // en aval (scopeInFlight…) — même raison que `allDiagnostics`/`generatedSlots` plus bas.
  const schedulesQuery = useSchedules();
  const schedules = useMemo(() => schedulesQuery.data ?? [], [schedulesQuery.data]);
  const { data: me } = useMe();
  // §4bis pt 2 — solde de crédits sur « Régénérer » (Découverte bridée seulement).
  const credits = useCredits();
  const { viewMode, selectedScheduleId, selectedSlotId, resourceFilter, sessionLaunchedScheduleId, setSessionLaunchedScheduleId, setViewMode, setSelectedScheduleId, setSelectedSlotId, toggleResource, clearResourceFilter } =
    usePlanningStore();
  // P2-44 (PR-2) — la modale « Comparer avec la saison » (consultation du socle).
  const [compareOpen, setCompareOpen] = useState(false);
  // P2-30/P2-32/P2-51 — le sujet RETOUCHE (mode cible, éviction, undo, raccourci, compromis) vit
  // désormais dans `useRetouchGestures` (P4-255 PR 2), appelé plus bas (il dépend de `slots`,
  // `driftEntries`, `closedWindows`, `gridSlots`…). Ses états/setters/handlers sont destructurés là.
  // Source partagée avec le cockpit (radar/DayDialog) — une seule dérivation de
  // la saison de travail, plus de copie inline qui pourrait diverger.
  const workingSeason = useWorkingSeason();

  // Portée et atterrissage de version (bug fondateur 2026-08-19) : la sélection vit dans le
  // store (passée en paramètres) ; le hook n'a aucun état propre.
  const { scoped, scopeVersions, landingScheduleId, validScheduleId, displayed, slotLayerId } = useVersionLanding(schedules, scopePlanId, embedded, selectedScheduleId, setSelectedScheduleId, sessionLaunchedScheduleId);

  // Lot B — embarqué dans le wizard, on remonte le planning AFFICHÉ (la version la plus récente en
  // portée) au store wizard, pour que le « Signaler » de l'en-tête du wizard (étape Génération) le
  // joigne. Hors embarqué, l'en-tête de CET écran porte déjà son propre « Signaler » avec le
  // scheduleId — rien à remonter.
  useEffect(() => {
    if (!embedded) {
      return;
    }
    onDisplayedScheduleChange?.(validScheduleId);
    // Revue sécu — au DÉMONTAGE du planning embarqué (sortie de l'étape Génération, bascule de
    // période, changement de club sans rechargement), on EFFACE l'id remonté. Il est éphémère et
    // ne doit vivre que tant que l'écran qui l'affiche est monté : sinon le « Signaler » de
    // l'en-tête du wizard pourrait joindre un id PÉRIMÉ (planning d'une période précédente, d'un
    // autre club). La relance de l'effet (changement de `validScheduleId`) repose aussitôt la
    // bonne valeur, donc le nettoyage intermédiaire est sans effet de bord.
    return () => onDisplayedScheduleChange?.(null);
  }, [embedded, onDisplayedScheduleChange, validScheduleId]);

  // P2-44 PR-5 / P4-490 — le bilan par rang vs le socle, armé sur une version TERMINÉE d'une
  // FERMETURE : en embarqué, l'écran porté d'une période de fermeture ; sur `/planning` autonome
  // (DayDialog, RadarPanel y mènent), le TYPE de la version affichée. Une vacance ou une version de
  // saison laissent `scheduleId` nul → la route n'est JAMAIS appelée. Le calcul est SERVI ; le front
  // PRÉSENTE, il ne redérive rien. Membre compris (lecture).
  const socleDeviationArmed = null !== displayed && "COMPLETED" === displayed.status && (embedded ? scoped && isClosurePeriod : "CLOSURE" === displayed.planType);
  const socleDeviationQuery = useSocleDeviation(socleDeviationArmed ? validScheduleId : null);
  const socleDeviation = socleDeviationArmed ? (socleDeviationQuery.data ?? null) : null;
  // D10 — « Seulement les séances qui ont changé » : état LOCAL, attaché à la version (changer de
  // version le remet à faux par construction). Visible si le bilan est lu et qu'une équipe a changé.
  const [changesOnlyFor, setChangesOnlyFor] = useState<string | null>(null);
  const changesOnlyOffered = null !== socleDeviation && socleDeviation.teams.some((t) => t.changed);
  const changesOnly = changesOnlyOffered && null !== changesOnlyFor && changesOnlyFor === validScheduleId;
  if (null !== changesOnlyFor && changesOnlyFor !== validScheduleId) {
    setChangesOnlyFor(null);
  }

  // P2-44 PR-4 — le compteur de carence : la capacité chiffrée du récap, sur la surface de
  // FERMETURE seulement (HOLIDAY : jamais appelée). Le gate serveur reste la source unique du
  // calcul (bloc-aware) ; on ne fait qu'AFFICHER `capacity`.
  const capacityArmed = embedded && scoped && isClosurePeriod && null !== calendarEntryId;
  const { data: capacityValidation } = useConstraintValidation(capacityArmed, calendarEntryId);
  const capacity = capacityValidation?.capacity ?? null;

  // Requête des créneaux de la version affichée. On garde la requête ENTIÈRE (pas juste
  // `data`) : son `isFetching` voile la grille pendant qu'elle (re)charge — sinon, en
  // changeant de version/période, la grille gardait l'ancien contenu (placeholderData)
  // sans qu'aucun signe ne dise que ça travaillait (retour fondateur : « ça mouline »).
  const slotsQuery = useSlots(validScheduleId);
  const generatedSlots = useMemo(() => slotsQuery.data ?? [], [slotsQuery.data]);
  // Chargement ÉVIDENT : dès qu'une requête de créneaux est en vol pour la version
  // affichée. Le voile lui-même vit dans la branche grille (jamais par-dessus
  // GenerationWaiting, qui a son propre rendu).
  const slotsBusy = null !== validScheduleId && slotsQuery.isFetching;

  // Génération en ÉCHEC : aucun créneau généré, mais les réservations (verrous HARD
  // posés par le gestionnaire) existent indépendamment du résultat — « par défaut il y
  // a au moins les créneaux réservés qui doivent s'afficher » (fondateur, 2026-08-05).
  // Elles entrent dans la grille en pseudo-créneaux HARD, LECTURE SEULE (ids
  // `reservation-*` : aucun PATCH slot ne doit les viser), sur la MÊME couche que le
  // payload du solveur : socle = réservations permanentes, période = celles de son plan.
  const isFailed = "FAILED" === displayed?.status;
  // Fermetures de gymnase et gymnases désactivés de la période affichée (P2-43 volet v).
  // `allSchedulePlans` et `entryConflicts` sont aussi retournés : l'en-tête, la réouverture et
  // les fenêtres fermées les lisent plus bas.
  const { allSchedulePlans, entryConflicts, conflictsUnresolved, closuresResolved, disabledVenueIds } = usePeriodClosures(displayed, calendarEntryId);
  // P2-30 (dérive) : les overrides d'équipe de la PÉRIODE (seuil/désactivation) — mêmes hooks
  // que le wizard. Sur le socle (slotLayerId=null) le hook est inerte → `computeDrift` reçoit
  // `null` et lit le seuil de saison.
  const teamOverridesQuery = useTeamPeriodOverrides(slotLayerId);
  const reservationsQuery = useReservations(slotLayerId, isFailed);
  const reservationSlots = useMemo<Slot[]>(
    // Lot 4bis — un créneau LIBRE (teamId null) n'est pas une séance d'équipe : la grille du
    // planning est orientée équipe, on ne la peuple que des réservations d'équipe (le créneau libre
    // a déjà retiré sa place au payload ; il n'a pas de séance à afficher ici).
    () => !isFailed || null === validScheduleId ? [] : (reservationsQuery.data ?? []).filter((r) => null !== r.teamId && !disabledVenueIds.has(r.venueId)).map((r) => ({
      id: `reservation-${r.id}`,
      scheduleId: validScheduleId,
      teamId: r.teamId as string,
      venueId: r.venueId,
      coachId: null,
      dayOfWeek: r.dayOfWeek,
      startTime: r.startTime,
      durationMinutes: r.durationMinutes,
      lockLevel: "HARD" as const,
      // Ces pseudo-créneaux SONT des réservations — l'origine du verrou est explicite.
      lockOrigin: "RESERVATION" as const,
      // Une réservation n'est pas une séance de bloc de mutualisation.
      sharedTrainingBlockId: null,
    })),
    [isFailed, reservationsQuery.data, validScheduleId, disabledVenueIds],
  );
  const slots = useMemo(
    () => isFailed && 0 === generatedSlots.length ? reservationSlots : generatedSlots,
    [isFailed, generatedSlots, reservationSlots],
  );

  // Le CARREFOUR du surlignage (P4-255 PR 2) : état possédé par le hook, exposé en TROIS intentions
  // nommées (aucun setter). `highlightViolations` dépend de `slots` (identité instable, assumée) et
  // ne descend JAMAIS dans un enfant ; `highlightSlots`/`clearHighlight` sont stables et seules
  // passées au JSX. Appelé après `slots` (son unique paramètre).
  const { highlightSlotIds, highlightViolations, highlightSlots, clearHighlight } = useSlotHighlight(slots);

  // Verrous manuels et déverrouillage (F1/PR 3) — états, mutation, verrous manuels, bascule.
  // Appelé ici, après `slots`, car ses dérivations en dépendent (regroupement assumé au plan).
  const { pendingUnlockSlotId, setPendingUnlockSlotId, locksPanelOpen, setLocksPanelOpen, lockLens, setLockLens, lockMutation, manualLocks, closeLocksPanel, requestToggleLock } = useLockControls(slots);

  const diagnosticsQuery = useDiagnostics(validScheduleId);
  // `useMemo` et non `?? []` : le repli littéral fabriquait un tableau NEUF à chaque rendu,
  // ce qui invalidait le `useMemo` du filtrage en aval à chaque fois (avertissement lint).
  const allDiagnostics = useMemo(() => diagnosticsQuery.data ?? [], [diagnosticsQuery.data]);
  // « Pas encore lu » n'est pas « rien à signaler » : tant que la requête est en vol, le
  // panneau ne doit pas annoncer un planning propre (revue #350, doctrine `readState`).
  const diagnosticsPending = null !== validScheduleId && undefined === diagnosticsQuery.data;
  const { data: trainingSlots = [] } = useTrainingSlots(slotLayerId);
  // Les occupations de la couche affichée : leur seul nombre décide si le menu d'export offre « Afficher les occupations ».
  const { data: layerOccupancies = [] } = useVenueOccupancies(slotLayerId);
  const { data: teams = [] } = useTeams();
  const { data: venues = [] } = useVenues();
  const { data: coaches = [] } = useCoaches();
  const { data: tiers = [] } = usePriorityTiers();
  const { data: categories = [] } = useCategories();
  const { data: teamCoaches = [] } = useTeamCoaches();
  const { data: coachPlayers = [] } = useCoachPlayers();
  const { data: constraints = [] } = useConstraints();
  // P4-269 — le radar « personne à deux endroits » du planning EN VIGUEUR (version pointée du
  // plan SEASON). Recalculé serveur ; ici on ne fait que l'AFFICHER, sur la version en vigueur.
  const { data: placedConflicts } = usePlacedConflicts();
  const { data: displayedConflicts } = usePlacedConflicts(validScheduleId);
  // Le motif d'un comblement refusé, pour CETTE version : changer de version le fait disparaître.
  const [fillBlocker, setFillBlocker] = useState<{ scheduleId: string; reason: string } | null>(null);
  // Résolution tag→équipes (saison courante) : le wrap n'affiche une contrainte CLUB ciblant
  // un tag QUE sur les équipes taguées — miroir de l'éclatement `CLUB+targetTag` du backend
  // (ScheduleConstraintBuilder). Mêmes hooks que le wizard (ConstraintsStep), pas un second
  // chemin de données ; les assignations sont déjà filtrées à la saison côté serveur.
  const { data: teamTags = [] } = useWizardTeamTags();
  const { data: teamTagAssignments = [] } = useWizardTeamTagAssignments();
  const tagTeamIds = useMemo(() => buildTagTeamIds(teamTags, teamTagAssignments), [teamTags, teamTagAssignments]);

  const queryClient = useQueryClient();
  const navigate = useNavigate();
  const regenerateMutation = useRegenerate();
  const regenerateOverlayMutation = useRegenerateOverlay();
  const fillMutation = useFillSchedule();
  const deleteMutation = useDeleteSchedule();
  // « Charger cette version », tout plan : une confirmation, puis le serveur remet les réglages du plan.
  const loadMutation = useLoadVersion();
  const [loadConfirmOpen, setLoadConfirmOpen] = useState(false);
  // Régénérer en regardant une autre version que la chargée : on dit d'où ça repart avant de lancer.
  const [seasonRegenConfirm, setSeasonRegenConfirm] = useState<{ scheduleId: string; viewed: string; loaded: string; lockCount: number; viewedHasLocks: boolean; canLoad: boolean; loadedEdited: boolean } | null>(null);
  // D1 — la version de DÉPART d'une régénération (saison : la chargée ; période : la source) a été
  // modifiée à la main : on prévient avant de lancer. Confirmer rejoue l'appel direct, sans rien de plus.
  const [editedRegenConfirm, setEditedRegenConfirm] = useState<{ label: string; launch: { scheduleId: string } | { planId: string } } | null>(null);
  // V1 — « Régénérer » un overlay repart TOUJOURS des données EN COURS (la version SOURCE des
  // verrous). Quand on régénère en regardant une AUTRE version que la source, on confirme (patron
  // « Charger ») : les champs figent le libellé des deux versions et le nombre de verrous de la source.
  const [overlayRegenConfirm, setOverlayRegenConfirm] = useState<{ planId: string; viewedLabel: string; sourceLabel: string; sourceShortLabel: string; lockCount: number; sourceEdited: boolean } | null>(null);
  // Lot 9 — la modale de mutualisation (geste F3) et le message d'un refus serveur (422/409/404)
  // affiché DANS la modale (jamais toasté — FRT-38 : le feedback vit une fois, côté hook/modale).
  const mutualizeMutation = useMutualizeSlot();
  const [mutualizeOpen, setMutualizeOpen] = useState(false);
  const [mutualizeError, setMutualizeError] = useState<string | null>(null);
  // Repli CONTEXTUEL (P4-40). En boucle de travail, replié par défaut : la grille prend
  // toute la largeur pour vérifier, une barre compacte rouvre l'aside — c'est la demande
  // utilisateur d'origine, inchangée. Au sortir d'une génération lancée DEPUIS LE WIZARD
  // (`embedded`), ouvert : « sinon on risque de ne pas le voir si on n'est pas familier
  // avec l'écran génération » (retour terrain). Les deux règles ne se contredisent pas —
  // la seconde nomme un contexte que la première n'avait pas distingué.
  // P4-255 PR 2 (décision fondateur) : ce carrefour RESTE en page. `diagnosticsCollapsed` est écrit
  // par TROIS sujets (l'amorce `asideSeededFor`, la sélection d'un créneau `slotCollapse`, et le
  // panneau lui-même) mais SANS répétition — un hook « propriétaire » n'y serait que de la cérémonie.
  const [diagnosticsCollapsed, setDiagnosticsCollapsed] = useState(true);
  // Validation (le cœur du lifecycle — ADR-0002) : état, mutation, impact de dépointage, validate().
  // `actionBusy` est recomposé plus bas depuis les mutations retournées (deleteMutation et
  // regenerateFromMutation restent en page).
  const { validateOpen, setValidateOpen, validateMutation, orphanImpact, announcement, validate } = useValidateReopen(validScheduleId, navigate);

  const selectedSchedule = displayed;
  // « Retravailler » le planning en vigueur, de saison (lot 5) comme de période (lot 6), et ce qui attend la
  // validation, sur l'écran de la version en vigueur (page autonome, hors portée période) : le serveur calcule,
  // l'écran annonce. « Revenir au planning en vigueur » charge la version en vigueur.
  const reworkMutation = useReworkSchedule();
  const [reworkOpen, setReworkOpen] = useState(false);
  const [backToInForceOpen, setBackToInForceOpen] = useState(false);
  const pendingChanges = usePendingChanges(!embedded && !scoped && null !== selectedSchedule && isSeasonPlanType(selectedSchedule.planType) ? selectedSchedule.schedulePlanId : null);
  const seasonInForce = schedules.find((s) => true === s.isChosen && isSeasonPlanType(s.planType)) ?? null;
  // Lot 5, PR 6 — « Valider ces modifications », sans régénérer : offert quand du froid attend (pas une simple version
  // de travail). L'annonce, contrôle d'incohérences compris, ne se lit qu'à l'ouverture du dialogue.
  const [applyOpen, setApplyOpen] = useState(false);
  const pendingImpact = usePendingImpact(applyOpen ? (seasonInForce?.schedulePlanId ?? null) : null);
  const applyMutation = useApplyPendingChanges();
  const coldPending = (pendingChanges.data?.changes ?? []).length > 0;
  const applyPending = () => {
    const planId = seasonInForce?.schedulePlanId ?? null;
    const token = pendingImpact.data?.changesToken;
    if (null === planId || undefined === token) {
      return;
    }
    applyMutation.mutate({ planId, confirmChanges: token }, { onSuccess: () => setApplyOpen(false) });
  };
  const rework = () => {
    if (null === validScheduleId) {
      return;
    }
    reworkMutation.mutate(validScheduleId, {
      onSuccess: (created) => {
        setReworkOpen(false);
        // L'écran s'ouvre sur la version de travail (l'étoile), au Wizard comme sur /planning (décision fondateur).
        setSelectedScheduleId(created.id);
        // RÈGLE : toute navigation vers /wizard DÉCLARE son mode — aucun héritage du localStorage. Dérivé de la
        // version retravaillée : plan de période → mode période ancré sur SON entrée (schedulePlanId → plan →
        // calendarEntryId) ; plan de saison → mode saison.
        const reworked = selectedSchedule;
        const reworkedEntryId =
          null !== reworked && !isSeasonPlanType(reworked.planType) && null !== reworked.schedulePlanId
            ? ((allSchedulePlans ?? []).find((p) => p.id === reworked.schedulePlanId)?.calendarEntryId ?? null)
            : null;
        if (null !== reworkedEntryId) {
          useWizardStore.getState().startPeriodMode(reworkedEntryId);
        } else {
          useWizardStore.getState().exitPeriodMode();
        }
        useWizardStore.getState().jumpTo("generate");
        navigate("/wizard");
      },
    });
  };
  // Identité du plan affiché et renommage (ADR-0002 inv. 12) : nom en édition, mutation de
  // renommage, entrée de suppression d'overlay, plan affiché et son nom.
  const { editingPlanningName, setEditingPlanningName, renamePlanning, overlayDeleteEntryId, displayedPlan, displayedPlanName } = usePlanHeader(selectedSchedule, landingScheduleId, schedules, scoped, scopePlanId, allSchedulePlans, me);
  // PR2 — le plan de FERMETURE affiché (plan COMPLET servi, pour le geste « Modifier les dates »).
  // Le front ne décide pas « est-ce modifiable » : il LIT `windowEditable`/`windowLockedReason`
  // servis (règle d'or). Le dialogue est une modale ; le geste vit au cockpit / sur la page autonome.
  const displayedClosurePlan = useMemo<SchedulePlan | null>(() => {
    if (null === displayedPlan) {
      return null;
    }
    const full = (allSchedulePlans ?? []).find((p) => p.id === displayedPlan.id);
    return undefined !== full && "CLOSURE" === full.type ? full : null;
  }, [displayedPlan, allSchedulePlans]);
  // Bulle, PR 2 — le plan de la version affichée, marqué « à revoir » par le serveur (`structureChanged`) : son bandeau,
  // et le bandeau « périmé » ne redit plus « vos données ont changé ».
  const structurePlanId = selectedSchedule?.schedulePlanId ?? displayedPlan?.id ?? null;
  const structureMarked = null !== structurePlanId && true === (allSchedulePlans ?? []).find((p) => p.id === structurePlanId)?.structureChanged;
  const [datesPlan, setDatesPlan] = useState<SchedulePlan | null>(null);
  const isGenerating = null !== selectedSchedule && IN_FLIGHT.includes(selectedSchedule.status);
  // Lot C (défaut terrain fondateur 2026-08-21) — l'écran de génération s'affiche dès qu'une
  // version DU PLAN EN PORTÉE est en vol, en saison comme en période. `isGenerating` ne dérive
  // que de la SÉLECTION : au lancement, la nouvelle version PENDING naît alors que la sélection
  // embarquée pointe encore l'ancienne COMPLETED (ou rien, le temps que la liste se rafraîchisse)
  // — ce trou tombait sinon sur le petit voile « Chargement des créneaux… » (branche `slotsBusy`),
  // au lieu du MÊME écran qu'en saison. La portée est une VRAIE borne : en portée période, les
  // versions de CE plan (`schedulePlanId`) seul ; sinon, celles de la saison — une version en vol
  // d'un autre plan (autre période, ou la saison quand on est en portée période) NE la déclenche PAS.
  // DÉCISION FONDATEUR 2026-08-21 (assumée) : pendant une régénération, un gestionnaire qui
  // sélectionne manuellement une ancienne version COMPLETED voit l'écran d'attente jusqu'à la fin
  // du vol — c'est la lettre de la règle (« une version du plan en portée est en vol »).
  const scopeInFlight = useMemo(
    () => schedules.some((s) => (scoped ? s.schedulePlanId === scopePlanId : isSeasonPlanType(s.planType)) && IN_FLIGHT.includes(s.status)),
    [schedules, scoped, scopePlanId],
  );
  // ⚑ Cette dérivation est la SEULE porte : tout ce qui se tait ou se grise « pendant une
  // génération » la lit — bannières (dérive, périmé, échec), barre d'outils, suppression
  // d'overlay, comparaison. Lire `isGenerating` seul laisserait ces gestes flotter AU-DESSUS de
  // l'écran d'attente, alors que la règle dit qu'il REMPLACE le contenu (retour fondateur
  // 2026-08-21, en relisant PR-1).
  const showGenerationWaiting = isGenerating || scopeInFlight;
  // Read-only = its plan points at it: this version IS the calendar in force.
  const isReadOnly = true === selectedSchedule?.isChosen;
  // Un Membre lit le planning (grille, fiche, diagnostics, export) : aucun geste de retouche ni de
  // gestion, quelle que soit la version affichée.
  const canManage = useCanManage();
  const gesturesReadOnly = isReadOnly || !canManage;
  // Distinct de « lecture seule » : une version non chargée n'est pas le calendrier en vigueur, et
  // elle garde ses diagnostics. Le serveur décide ; capacité absente = aucun motif, il refusera seul.
  const notLoaded = false === selectedSchedule?.capabilities?.canEdit && "not_loaded_version" === selectedSchedule.capabilities.editBlockedReason;
  const loadBlockedReason = selectedSchedule?.capabilities?.loadBlockedReason ?? null;
  // Impossible à charger : ne pas demander de la charger, dire le motif du serveur.
  const gesturesBlockedReason = !notLoaded ? null : null !== loadBlockedReason ? PLANNING_TEXTS.cannotLoadLine(loadBlockedReason) : PLANNING_TEXTS.gesturesBlockedNotLoaded;
  const loadedVersion = loadedVersionOf(schedules, selectedSchedule);
  const loadedLabel = undefined === loadedVersion ? null : versionLabelOf(schedules, loadedVersion.id);
  // Bannière neutre de consultation, saison comme période (le mot suit le titre : « chargée », « source »).
  const showNotLoadedBanner = notLoaded && "COMPLETED" === selectedSchedule?.status && null !== loadedLabel;
  // P4-98 — la version affichée n'est pas la dernière COMPLETED de SON plan (`pickLandingScheduleId`
  // atterrit sur celle en vigueur, qui peut être plus ancienne) → on PROPOSE d'ouvrir la dernière,
  // par une sélection LOCALE. Aucune écriture, aucune redirection : la version en vigueur (isChosen)
  // reste le calendrier. Même borne de plan que `scopeInFlight` (cf. lib/versions).
  const laterVersionId = useMemo(() => laterCompletedVersionId(displayed, schedules), [displayed, schedules]);
  // Lot 5 — on regarde le planning de saison EN VIGUEUR alors qu'une version de travail est chargée (★) : la version à
  // ouvrir est celle de travail. Null hors de ce cas.
  const openWorkVersionId = true === displayed?.isChosen && isSeasonPlanType(displayed.planType)
    ? (schedules.find((s) => isSeasonPlanType(s.planType) && true === s.isLiveContext && true !== s.isChosen)?.id ?? null)
    : null;
  // P4-266 — l'empreinte de structure COURANTE du plan de la version affichée (SEASON ou période),
  // servie par le backend. On la COMPARE au snapshotHash figé de la version (le backend dit, le
  // front affiche) : égale ⇒ structure inchangée (« Régénérer » grisé) ; différente ⇒ la structure
  // a bougé (planning à régénérer). `null` (plan non résolu / structure imbâtissable) ⇒ aucune cause,
  // bouton NON grisé. Par planId (react-query), périodes incluses.
  const structureHashQuery = useStructureHash(selectedSchedule?.schedulePlanId ?? null);
  const currentStructureHash = structureHashQuery.data?.currentStructureHash ?? null;
  const structureChanged =
    null !== currentStructureHash && null !== selectedSchedule && selectedSchedule.snapshotHash !== currentStructureHash;
  // « Régénérer » repart de la version chargée : c'est elle qu'on compare aux données, pas celle qu'on
  // regarde. Une version en échec reste toujours régénérable : on la lit elle-même.
  const regenerateReference = "COMPLETED" === selectedSchedule?.status ? (loadedVersion ?? selectedSchedule) : selectedSchedule;
  const regenerateDisabled =
    null !== currentStructureHash && null !== regenerateReference && regenerateReference.snapshotHash === currentStructureHash && true !== regenerateReference.manuallyEditedSinceGeneration;
  // Décision 3 du fondateur (lot 5) : des réglages changés depuis la génération de la version CHARGÉE
  // (l'empreinte servie diffère de la sienne) sont perdus au chargement ; le dialogue le dit.
  const unsavedSettingsLost = null !== currentStructureHash && undefined !== loadedVersion && loadedVersion.snapshotHash !== currentStructureHash;
  // loadMutation.isPending: "Charger cette version" creates no PENDING schedule (nothing sets
  // isGenerating), so its own call must disable the action here — else a second click double-runs it.
  const actionBusy = validateMutation.isPending || reworkMutation.isPending || deleteMutation.isPending || loadMutation.isPending;

  // When a running generation finishes, pull the fresh slots + diagnostics.
  const prevStatus = useRef<string | null>(null);
  useEffect(() => {
    const status = selectedSchedule?.status ?? null;
    if (null !== prevStatus.current && IN_FLIGHT.includes(prevStatus.current) && null !== status && !IN_FLIGHT.includes(status)) {
      void queryClient.invalidateQueries({ queryKey: ["slots", validScheduleId] });
      void queryClient.invalidateQueries({ queryKey: ["diagnostics", validScheduleId] });
    }
    prevStatus.current = status;
  }, [selectedSchedule?.status, validScheduleId, queryClient]);

  const selectedSlot = slots.find((s) => s.id === selectedSlotId) ?? null;

  // P2-51 PR-6 (D11) — les BLOCS de mutualisation de la portée affichée (socle si `slotLayerId` nul,
  // sinon le plan de période), servis par le serveur pour le seul planning lu. Ils servent à DÉRIVER (fail-safe) si le créneau sélectionné est une séance de bloc — le `Slot` ne
  // porte aucun marqueur d'appartenance, le serveur reste seul juge (rail `move-group`).
  const { data: sharedBlocks = EMPTY_BLOCKS } = useSharedTrainingBlocks(slotLayerId);
  // Le bloc dont le créneau sélectionné est une séance (tous les membres co-localisés sur sa case).
  // Le premier suffit : une même case portant DEUX blocs pleins recouvrant cette équipe est un cas
  // dégénéré — le serveur trancherait de toute façon. `null` = créneau ordinaire (déplacement simple).
  const selectedSlotBlock = useMemo(
    () => (null === selectedSlot ? null : (blocksForSlot(selectedSlot, sharedBlocks, slots)[0] ?? null)),
    [selectedSlot, sharedBlocks, slots],
  );

  // Lot 9 — le nom d'un bloc de mutualisation, lu du bloc (serveur), par bloc ET par créneau (via le
  // lien `sharedTrainingBlockId` que l'API expose désormais sur la séance). Le front AFFICHE : plus
  // de dérivation par co-localisation pour NOMMER (celle-ci ne sert qu'au geste « déplacer le groupe »).
  const blockLabelById = useMemo(() => {
    const map = new Map<string, string>();
    for (const b of sharedBlocks) {
      const label = (b.label ?? "").trim();
      if ("" !== label) {
        map.set(b.id, label);
      }
    }
    return map;
  }, [sharedBlocks]);
  const blockLabelBySlotId = useMemo(() => {
    const map = new Map<string, string>();
    for (const s of slots) {
      if (null !== s.sharedTrainingBlockId) {
        const label = blockLabelById.get(s.sharedTrainingBlockId);
        if (undefined !== label) {
          map.set(s.id, label);
        }
      }
    }
    return map;
  }, [slots, blockLabelById]);

  const lookups: Lookups = useMemo(() => {
    // teamId → main coachId (the engine leaves slot.coachId empty).
    const teamCoach = new Map<string, string>();
    const teamMainCoaches = new Map<string, string[]>();
    for (const link of teamCoaches) {
      if ("MAIN" === link.role && !teamCoach.has(link.teamId)) {
        teamCoach.set(link.teamId, link.coachId);
      }
      if ("MAIN" === link.role) {
        teamMainCoaches.set(link.teamId, [...(teamMainCoaches.get(link.teamId) ?? []), link.coachId]);
      }
    }
    // teamId → coachIds that are players of the team (coach view shows these too).
    const teamPlayerCoaches = new Map<string, string[]>();
    for (const link of coachPlayers) {
      if (link.isActive) {
        teamPlayerCoaches.set(link.teamId, [...(teamPlayerCoaches.get(link.teamId) ?? []), link.coachId]);
      }
    }
    // P2-17 — libellé de groupe d'une fenêtre (clé gymnase|jour|minute) : le front AFFICHE
    // le champ calculé par le backend, il ne le re-dérive pas. Vide/trim→ignoré.
    const groupLabels = new Map<string, string>();
    for (const ts of trainingSlots) {
      const label = (ts.groupLabel ?? "").trim();
      if ("" !== label) {
        groupLabels.set(slotGroupKey(ts.venueId, ts.dayOfWeek, ts.startTime), label);
      }
    }
    return {
      teams: new Map(teams.map((t) => [t.id, t])),
      venues: new Map(venues.map((v) => [v.id, v])),
      coaches: new Map(coaches.map((c) => [c.id, c])),
      teamCoach,
      teamMainCoaches,
      teamPlayerCoaches,
      groupLabels,
      blockLabelBySlotId,
    };
  }, [teams, venues, coaches, teamCoaches, coachPlayers, trainingSlots, blockLabelBySlotId]);

  // Defined venue windows the solver left unfilled ("créneaux vides"). Injected
  // into the grid in the GYMNASE view only (they have no team/coach) so they
  // show as `vide` cells even without a click; also listed as warnings below.
  const layerSlots = useMemo(
    () => (0 === disabledVenueIds.size ? trainingSlots : trainingSlots.filter((ts) => !disabledVenueIds.has(ts.venueId))),
    [trainingSlots, disabledVenueIds],
  );
  // ⚠ On filtre ce qui est OFFERT (les fenêtres libres), JAMAIS ce qui EXISTE (les séances
  // placées) — revue #342 round 2. Le premier jet filtrait aussi les séances : l'écran
  // cessait alors de montrer des séances que l'EXPORT, rendu côté serveur par scheduleId,
  // contenait toujours — le PDF remis aux coachs et l'écran se contredisaient, et une
  // version entièrement placée dans un gymnase désactivé rendait une grille blanche sans
  // un mot. Une version est un FAIT DÉJÀ ARRIVÉ ; la composition de la période est un
  // réglage pour la PROCHAINE génération. Cacher le fait ne le supprime pas : on l'annonce
  // (`staleVenueSessions`) et on invite à régénérer.
  const emptySlots = useMemo(() => computeEmptySlots(layerSlots, slots, validScheduleId ?? ""), [layerSlots, slots, validScheduleId]);
  // P2-33 : la vue « jour » réutilise le layout gymnase (colonnes = gymnases) ; elle montre
  // donc aussi les fenêtres libres (mode cible P2-30), sinon passer en « Par jour · tous les
  // jours » escamoterait silencieusement les cases vides — une « surprise à l'arrivée » que la
  // décision fondateur (défaut = le rendu actuel) proscrit. Le filtre jour les rétrécit ensuite.
  const gridSlots = useMemo(
    () => ("gymnase" === viewMode || "jour" === viewMode ? [...slots, ...emptySlots] : slots),
    [viewMode, slots, emptySlots],
  );

  // P2-43 volet (v) — les couples (gymnase, jour) FERMÉS de la période, lus de l'état SERVI. La
  // grille en MARQUE ses fenêtres vides (inertes + nommées) et l'offre les exclut. Vide sur le
  // socle ou tant que les conflits ne sont pas résolus (fail-open sur l'affichage).
  const closedWindows = useMemo(
    () => computeClosedWindows(conflictsUnresolved ? undefined : entryConflicts.data, (venueId) => lookups.venues.get(venueId)?.name ?? "Gymnase"),
    [conflictsUnresolved, entryConflicts.data, lookups],
  );

  // Résolveur de nom d'équipe (lookups) — utilisé par le sujet retouche (paramètre du hook) ET par
  // le JSX (DriftBanner, ToReplaceList, bilan par rang, modale d'éviction) : il reste en page.
  const teamNameOf = (teamId: string): string => lookups.teams.get(teamId)?.name ?? "une équipe";

  // Séances à la dérive (geste 3) : COMPLETED seulement, hors génération. Seuil = backend
  // (saison, ou override de période) ; FAIL-CLOSED — sur un plan de période dont les overrides
  // ne sont pas encore lus, on ne DEVINE pas une dérive (on n'affiche rien).
  const driftEntries = useMemo(() => {
    if (null === displayed || "COMPLETED" !== displayed.status) {
      return [];
    }
    let overrides: { teamId: string; isActive: boolean; sessionsPerWeek: number | null }[] | null;
    if (null === slotLayerId) {
      overrides = null; // socle → seuil de saison
    } else if (readFailed(teamOverridesQuery) || readLoading(teamOverridesQuery)) {
      return []; // période, overrides pas encore connus → pas de dérive fantôme
    } else {
      overrides = teamOverridesQuery.data ?? [];
    }
    return computeDrift(teams.map((t) => ({ id: t.id, sessionsPerWeek: t.sessionsPerWeek })), generatedSlots, overrides);
  }, [displayed, slotLayerId, teamOverridesQuery, teams, generatedSlots]);

  // Le sujet RETOUCHE (mode cible, éviction, undo, raccourci d'éviction, compromis) — extrait
  // VERBATIM dans `useRetouchGestures` (P4-255 PR 2). Appelé ICI : le mémo `driftEntries` a été
  // hissé au-dessus pour lui (P4-119 d — la péremption du mode cible en dépend), et il lit aussi
  // `slots`, `closedWindows`, `gridSlots`. Il retourne états, setters et handlers sous leurs noms
  // actuels, pour que le JSX reste intact.
  const {
    targetMode, evictDialog, compromiseNotice, undo, evictionNotice, removeConfirm, presenceNotice,
    setEvictDialog, setEvictionNotice, setCompromiseNotice, setPresenceNotice,
    moveState, moveGroupState, removeState, removePending, gridTargetMode,
    armMove, armMoveGroup, armPlace, cancelTarget, onPickTarget, runUndo, placeEvictedShortcut, confirmEvict, retryEvictDryRun,
    requestRemoveSlot, requestRemoveGroup, confirmRemove, cancelRemove,
    dropMenu, swapDialog, mutualizeAtCaseDialog, mutualizeAtCaseError,
    chooseTakePlace, chooseSwap, chooseMutualize, closeDropMenu, confirmSwap, retrySwapDryRun, setSwapDialog, doMutualizeAtCase, setMutualizeAtCaseDialog,
    swapMutation, mutualizeAtCaseMutation,
    moveMutation, dryRunMutation, placeMutation,
  } = useRetouchGestures(slots, validScheduleId, selectedSlotId, viewMode, gesturesReadOnly || notLoaded, isFailed, closuresResolved, closedWindows, gridSlots, driftEntries, teamNameOf, setSelectedSlotId, highlightViolations, clearHighlight);
  // `busy` DESCEND ici (P4-255 PR 2) : il lit les mutations retournées par le hook, plus le verrou.
  const busy = lockMutation.isPending || moveMutation.isPending || dryRunMutation.isPending || placeMutation.isPending || removePending || swapMutation.isPending;

  // Les séances de cette version que la période ne servirait plus : elles restent à
  // l'écran (et dans l'export), mais le gestionnaire doit savoir qu'elles sont périmées.
  // Sur les créneaux GÉNÉRÉS uniquement : les pseudo-réservations d'un FAILED ne sont
  // pas des « séances de ce planning » (et celles d'un gymnase désactivé sont déjà
  // filtrées à la source, comme le fait le payload).
  const staleVenueSessions = useMemo(
    () => (0 === disabledVenueIds.size ? 0 : generatedSlots.filter((s) => disabledVenueIds.has(s.venueId)).length),
    [generatedSlots, disabledVenueIds],
  );

  // From gridSlots (incl. empty windows in gymnase view) so a venue that has ONLY
  // empty slots still appears in the ResourceFilter picker — otherwise focusVenue
  // could filter to a venue the picker cannot show/clear.
  const resourceGroups = useMemo(() => availableResourceGroups(gridSlots, viewMode, lookups, tiers), [gridSlots, viewMode, lookups, tiers]);
  // P3-20 — la vue « club » a son propre rendu (matrice équipes × jours) : on ne paie pas un
  // layout temporel que personne n'affiche (d'où les créneaux vidés en entrée de `buildGrid`).
  const isClubView = "club" === viewMode;
  // D10 — armer un geste remet le filtre à faux : la cible se choisit sur la grille entière.
  if (changesOnly && undefined !== gridTargetMode) {
    setChangesOnlyFor(null);
  }
  // D10 — filtre « Seulement les séances qui ont changé » : les séances de période déplacées ou
  // nouvelles (`changedSlotIds`, SERVIS), SANS fenêtres vides, en amont de buildGrid/buildClubView
  // SEULEMENT — les gestes, le détail, les diagnostics et l'export lisent toujours la version entière.
  const shownGridSlots = useMemo(() => {
    if (!changesOnly || null === socleDeviation) {
      return gridSlots;
    }
    const changed = new Set(socleDeviation.changedSlotIds);
    return slots.filter((s) => changed.has(s.id));
  }, [changesOnly, socleDeviation, gridSlots, slots]);
  const model = useMemo(() => buildGrid(isClubView ? [] : shownGridSlots, viewMode, lookups, new Set(resourceFilter)), [isClubView, shownGridSlots, viewMode, lookups, resourceFilter]);
  const clubModel = useMemo(
    () => (isClubView ? buildClubView(shownGridSlots, lookups, new Set(resourceFilter), tiers) : null),
    [isClubView, shownGridSlots, lookups, resourceFilter, tiers],
  );

  // Un diagnostic qui NOMME une colonne absente de l'écran proposerait un focus vers rien —
  // un clic qui vide la grille (revue #342). Seul sort le diagnostic d'un gymnase désactivé
  // dont il ne reste AUCUNE séance : s'il en porte encore, sa colonne existe et son
  // diagnostic reste actionnable.
  const hiddenVenueIds = useMemo(() => {
    if (0 === disabledVenueIds.size) {
      return disabledVenueIds;
    }
    const placed = new Set(slots.map((s) => s.venueId));

    return new Set([...disabledVenueIds].filter((id) => !placed.has(id)));
  }, [disabledVenueIds, slots]);
  const diagnostics = useMemo(
    () => (0 === hiddenVenueIds.size ? allDiagnostics : allDiagnostics.filter((d) => null === d.venueId || !hiddenVenueIds.has(d.venueId))),
    [allDiagnostics, hiddenVenueIds],
  );

  // Décision fondateur 2026-10-30 : le dialogue de validation nomme ce qui manque. Sur TOUS les
  // diagnostics : un manque dans un gymnase masqué de la période compte aussi.
  const missingSessions = useMemo(() => {
    const cited = new Set(
      allDiagnostics.filter((d) => null !== d.teamId && ("blocked_by_reservation" === d.type || "session_below_effective_min" === d.type || "unplaced" === d.type)).map((d) => d.teamId as string),
    );
    return [...cited].flatMap((teamId) => {
      const team = lookups.teams.get(teamId);
      const count = undefined === team ? 0 : team.sessionsPerWeek - slots.filter((s) => s.teamId === teamId).length;
      return undefined !== team && count > 0 ? [{ teamId, teamName: team.name, count }] : [];
    });
  }, [allDiagnostics, lookups, slots]);

  // P4-40 — l'aside s'ouvre au sortir d'une génération lancée DEPUIS LE WIZARD, mais
  // seulement s'il a quelque chose à montrer.
  //
  // ⚠ Deux raisons d'attendre les diagnostics plutôt que d'initialiser à `!embedded`
  // (revue #350) : (1) au premier rendu ils ne sont pas encore là, donc l'aside s'ouvrait
  // TOUJOURS — y compris sur une génération propre, où il volait 20rem de largeur à la
  // grille dans une hauteur embarquée déjà courte pour n'afficher que « le planning est
  // propre » ; (2) refermer l'aside est un geste, pas un accident.
  //
  // ⚠ L'amorce est indexée sur la VERSION affichée, pas sur un booléen « déjà fait »
  // (revue #350 round 2) : le premier jet gardait ici le verrou à un coup que le correctif
  // du panneau venait pourtant de condamner un cran plus bas. Conséquence, après UN repli
  // manuel aucune version suivante ne rouvrait l'aside — les erreurs d'une V2 restaient
  // derrière la barre compacte, « on risque de ne pas le voir » de nouveau. Les deux
  // moitiés de la même règle se déclenchent donc sur le même signal.
  const [asideSeededFor, setAsideSeededFor] = useState<string | null>(null);
  if (embedded && !diagnosticsPending && null !== validScheduleId && asideSeededFor !== validScheduleId) {
    setAsideSeededFor(validScheduleId);
    // Les DEUX sens, une fois les diagnostics lus : une version qui en porte ouvre l'aside,
    // une version propre le referme. Ne traiter que l'ouverture laissait 20rem occupés par
    // « le planning est propre » après un passage d'une version bavarde à une version
    // saine — dans une hauteur embarquée déjà courte (revue #350 round 2).
    setDiagnosticsCollapsed(0 === diagnostics.length);
  }

  // Clicking the solver's "unused_slot" warning brings its venue column on screen
  // (venue view, filtered to that venue) so the concerned `vide` cell is visible.
  const focusVenue = useCallback(
    (venueId: string) => {
      armNavTransition(); // GESTE (clic sur un diagnostic) arme le voile changement de page
      setViewMode("gymnase");
      clearResourceFilter();
      toggleResource(venueId);
    },
    [setViewMode, clearResourceFilter, toggleResource],
  );

  // Cliquer un diagnostic `conflict` ouvre LE créneau fautif (SlotDetail) et l'amène à l'écran.
  // rAF + appels optionnels (précédent ConstraintsStep) : on laisse React peindre le créneau
  // sélectionné avant de scroller, et `scrollIntoView` n'existe pas en jsdom.
  const openSlot = useCallback(
    (slotId: string) => {
      setSelectedSlotId(slotId);
      requestAnimationFrame(() => document.querySelector(`[data-slot-id="${slotId}"]`)?.scrollIntoView?.({ block: "center", inline: "center", behavior: "smooth" }));
    },
    [setSelectedSlotId],
  );

  // Le chemin SURLIGNAGE (clic diagnostic) vit désormais dans `useSlotHighlight.highlightSlots`
  // (P4-255 PR 2) — corps inchangé, identité STABLE (contrat anti-boucle de DiagnosticsPanel).

  const selectedCell = model.cells.find((c) => c.slotId === selectedSlotId) ?? null;

  // Lot 2 (2026-10-13) — « Mutualiser… » est disponible au planning de SAISON comme sur un plan de
  // période / fermeture : le geste existe dès qu'un planning est affiché. Seule la PORTÉE diffère
  // (bloc NULL au socle, géré serveur) et UNE restriction demeure au socle — pas d'activation d'une
  // équipe à 0 séance : la modale ne propose donc pas ces équipes au socle (`isSocle`).
  const isSocle = isSeasonPlanType(selectedSchedule?.planType);
  const mutualizeAvailable = null !== selectedSchedule;
  // Les équipes ACTIVÉES par la mutualisation (override `source = mutualisation`, actif) : pastille
  // « via mutualisation ». Le serveur pose la source ; le front ne fait que la lire.
  const activatedViaMutualisation = useMemo(() => {
    const set = new Set<string>();
    for (const o of teamOverridesQuery.data ?? []) {
      if (o.isActive && "mutualisation" === o.source) {
        set.add(o.teamId);
      }
    }
    return set;
  }, [teamOverridesQuery.data]);
  // Appartenance du créneau sélectionné à un bloc, lue du lien serveur (jamais re-dérivée) + son nom.
  const selectedSlotBlockId = selectedSlot?.sharedTrainingBlockId ?? null;
  const selectedSlotBlockLabel = null === selectedSlotBlockId ? null : (blockLabelById.get(selectedSlotBlockId) ?? null);
  const selectedViaMutualisation = null !== selectedSlot && activatedViaMutualisation.has(selectedSlot.teamId);

  // Sélectionner un créneau REPLIE les diagnostics (retour fondateur : « réduire
  // automatiquement le panel de diagnostique, sinon c'est impossible de le relancer »). Repli,
  // et non masquage : la décision d'hier (masquer sauf s'il restait une ERROR) enterrait la
  // place ET l'accès au panneau. Replié, la barre garde le compte + la sévérité max VISIBLES et
  // rouvre d'un clic ; rien n'est enterré, une ERREUR reste signalée — d'où le retrait de
  // l'exception ERROR (un cas particulier de moins). À la FERMETURE du créneau, on restaure
  // l'état d'avant la sélection.
  //
  // Ajustement en phase de rendu (le lint du dépôt interdit `setState` dans un effet), clé = la
  // transition de sélection, à l'image de `asideSeededFor` plus haut.
  const slotSelected = null !== selectedCell && null !== selectedSlot;
  const activeSlotId = slotSelected ? selectedSlotId : null;
  const [slotCollapse, setSlotCollapse] = useState<{ slotId: string | null; restoreExpanded: boolean }>({ slotId: null, restoreExpanded: false });
  if (slotCollapse.slotId !== activeSlotId) {
    if (null !== activeSlotId && null === slotCollapse.slotId) {
      // Ouverture d'un créneau (depuis aucun) : mémoriser l'expansion courante, puis replier.
      setSlotCollapse({ slotId: activeSlotId, restoreExpanded: !diagnosticsCollapsed });
      setDiagnosticsCollapsed(true);
    } else if (null === activeSlotId && null !== slotCollapse.slotId) {
      // Fermeture du créneau : restaurer l'état d'avant (ne ré-ouvrir que si c'était ouvert).
      if (slotCollapse.restoreExpanded) {
        setDiagnosticsCollapsed(false);
      }
      setSlotCollapse({ slotId: null, restoreExpanded: false });
    } else {
      // Passage d'un créneau à un autre : garder le repli, suivre juste l'id.
      setSlotCollapse((prev) => ({ ...prev, slotId: activeSlotId }));
    }
  }

  const categoryLabel = useMemo(() => {
    if (null === selectedCell) {
      return "—";
    }
    const slot = slots.find((s) => s.id === selectedCell.slotId);
    const team = slot ? lookups.teams.get(slot.teamId) : undefined;
    const category = team ? categories.find((c) => c.id === team.sportCategoryId) : undefined;
    return category?.name ?? "—";
  }, [selectedCell, slots, lookups, categories]);

  if (readLoading(schedulesQuery)) {
    return <FullPageSpinner />;
  }
  // UXS-09 — échec de lecture des plannings SANS cache : « Réessayer » pleine page, jamais
  // l'EmptyState « Aucun planning » qui renverrait activement vers le wizard sur une panne.
  if (readFailed(schedulesQuery)) {
    return (
      <div className="flex min-h-[50vh] items-center justify-center p-6">
        <LoadErrorHint onRetry={() => void schedulesQuery.refetch()} />
      </div>
    );
  }

  // P2-44 (PR-2) — le surfaçage de la transcription ne vit QUE sur l'écran de génération d'une
  // période (embarqué + porté) : le panneau « à replacer » (servi, jamais redérivé), la mise en
  // évidence des vides quand il est non-vide, et la comparaison avec le socle pointé.
  const transcriptionSurface = embedded && scoped;
  const emphasizeEmpty = transcriptionSurface && null !== toReplace && toReplace.length > 0;
  const seasonComparisonId = transcriptionSurface ? (seasonRepresentative(visibleSeasonPlans(schedules))?.id ?? null) : null;
  const venueNameOf = (venueId: string): string => lookups.venues.get(venueId)?.name ?? "Gymnase";

  // P2-44 PR-4 — la table `slotId → origine de saison` des créneaux déviés, pour marquer la grille.
  // Présentation pure : le backend a déjà décidé l'écart (`socleDeviation.moved`).
  const socleDeviatedSlots = deviatedSlots(socleDeviation, venueNameOf);
  // Le bilan nomme chaque équipe avec son repère d'entente (CTC), lus des lookups (patron LocksPanel).
  const teamInfoOf = (teamId: string) => {
    const team = lookups.teams.get(teamId);
    return { name: teamNameOf(teamId), isCtc: true === team?.isCtc, ctcPartner: team?.ctcPartner ?? null };
  };
  // D10 — cocher efface une sélection que le filtre cache.
  const toggleChangesOnly = (next: boolean): void => {
    setChangesOnlyFor(next ? validScheduleId : null);
    if (next && null !== selectedSlotId && null !== socleDeviation && !socleDeviation.changedSlotIds.includes(selectedSlotId)) {
      setSelectedSlotId(null);
    }
  };

  // Dans l'espace de travail, le titre nomme la version chargée : celle qui se modifie et d'où repart
  // la régénération, même si on en regarde une autre.
  const loadedSuffix = !embedded || isReadOnly || null === loadedLabel ? null : isSeasonPlanType(selectedSchedule?.planType) ? PLANNING_TEXTS.loadedVersionSuffix(loadedLabel) : PLANNING_TEXTS.sourceVersionSuffix(loadedLabel);
  const planningTitle = `${displayedPlanName ?? "Planning"}${null === loadedSuffix ? "" : ` ${loadedSuffix}`}`;
  // Nom du fichier exporté = nom du PLAN affiché (retour fondateur 2026-07-18).
  // Il lisait `selectedSchedule.name`, c'est-à-dire le nom de la VERSION — que les
  // clients inventaient : le fichier remis aux coachs s'appelait « Version de période ».
  // Repli sur le nom de la version si le plan n'est pas encore résolu : un fichier au
  // nom imparfait vaut mieux qu'un « planning.xlsx » anonyme (revue #339).
  const exportName = displayedPlanName;

  // L'appel « Régénérer » de saison d'aujourd'hui, direct ou après l'avertissement D1.
  const launchSeasonRegenerate = (scheduleId: string): void => {
    regenerateMutation.mutate(scheduleId, {
      onSuccess: (created) => {
        setSessionLaunchedScheduleId(created.id);
        setSelectedScheduleId(created.id);
      },
    });
  };

  return (
    <div>
      {/* P4-168 — témoin (sans rendu) du canal de livraison : c'est l'écran qui affiche le
          planning, donc l'endroit où l'e2e lit « livré par SSE » vs « livré par polling ». */}
      <ScheduleStreamWitness />
      {null !== editingPlanningName ? (
        // Renommage inline : le titre laisse place au champ de saisie (pas de h1 le temps de
        // l'édition). « Signaler » reste présent, comme dans l'en-tête au repos.
        <div className="mb-4 flex items-center gap-3">
          {me?.club?.logoUrl ? <img src={me.club.logoUrl} alt="" className="size-8 shrink-0 rounded object-contain" /> : null}
          <Input
            // eslint-disable-next-line jsx-a11y/no-autofocus -- inline rename field revealed on demand
            autoFocus
            aria-label={PLANNING_TEXTS.planningNameLabel}
            value={editingPlanningName}
            onChange={(e) => setEditingPlanningName(e.target.value)}
            onKeyDown={(e) => {
              if ("Enter" === e.key) {
                // Le plan AFFICHÉ (cf. displayedPlan) : c'était `me.seasonPlan.id` en dur,
                // donc renommer un planning de période renommait celui de la saison.
                // Un nom vidé n'écrase rien — un plan sans nom n'a plus d'identité à lire.
                if (null !== displayedPlan && "" !== editingPlanningName.trim()) {
                  renamePlanning.mutate({ planId: displayedPlan.id, name: editingPlanningName.trim() });
                }
                setEditingPlanningName(null);
              } else if ("Escape" === e.key) {
                setEditingPlanningName(null);
              }
            }}
            onBlur={() => setEditingPlanningName(null)}
            className="w-72 text-xl font-semibold"
          />
          {/* P5-6 — porte contextuelle : joint le planning affiché au signalement. Lot B —
              masquée en embarqué : l'en-tête du wizard porte déjà le « Signaler » de l'étape. */}
          {!embedded ? <FeedbackButton className="ml-auto" screen="/planning" scheduleId={validScheduleId} /> : null}
        </div>
      ) : (
        // En-tête d'écran unifié : trait + titre à gauche, « Signaler » à droite. Les éléments
        // propres au planning (blason, pastille « principal », renommer, supprimer) restent autour
        // du titre via `leading`/`beside`.
        <PageHeader
          className="mb-4"
          /* ADR-0002 inv. 12: THE plan's name lives here, on the plan — not in the version selector. */
          title={planningTitle}
          screen="/planning"
          scheduleId={validScheduleId}
          /* Lot B — en embarqué, le « Signaler » vit sur l'en-tête du wizard (étape Génération),
             pas en double sur cet en-tête-ci. Autonome : visible, comme tout écran principal. */
          showFeedback={!embedded}
          leading={me?.club?.logoUrl ? <img src={me.club.logoUrl} alt="" className="size-8 shrink-0 rounded object-contain" /> : null}
          beside={
            <>
              {/* La pastille « saison » qualifie LE planning de la saison (le plan SEASON), par
                  opposition aux plannings de période — pas la version choisie.
                  En portée période, il ne peut jamais apparaître (la portée n'expose aucune
                  version de saison — bug fondateur 2026-08-19). */}
              {!scoped && null !== selectedSchedule && isSeasonPlanType(selectedSchedule.planType) ? (
                <StatusPill variant="accent-solid" icon={<Star className="size-3" />}>
                  {PLANNING_TEXTS.seasonPlanBadge}
                </StatusPill>
              ) : null}
              {/* Pas de plan résolu = rien à renommer : proposer le geste enverrait
                  l'écriture sur un id qu'on n'a pas (c'est ce qui la faisait retomber
                  sur le plan de saison). */}
              {canManage && null !== displayedPlan && workingSeason && !workingSeason.isReadonly ? (
                <Button size="sm" variant="ghost" className="px-2" aria-label={PLANNING_TEXTS.renamePlanning} title={PLANNING_TEXTS.renamePlanning} onClick={() => setEditingPlanningName(displayedPlan.name)}>
                  <Pencil className="size-4" />
                </Button>
              ) : null}
              {/* PR2 — « Modifier les dates » d'une FERMETURE : jamais embarqué (le geste vit au
                  cockpit / page autonome), jamais en saison archivée ni pendant une génération en vol ;
                  texte complet (nom accessible = la fermeture). Piloté par `windowEditable`/`windowLockedReason`. */}
              {canManage && !embedded && null !== displayedClosurePlan && workingSeason && !workingSeason.isReadonly && !showGenerationWaiting && (true === displayedClosurePlan.windowEditable || Boolean(displayedClosurePlan.windowLockedReason)) ? (
                true === displayedClosurePlan.windowEditable ? (
                  <Button size="sm" variant="ghost" className="px-2" onClick={() => setDatesPlan(displayedClosurePlan)}>
                    <CalendarRange className="size-4" />
                    {COCKPIT_TEXTS.modifyClosureDates(displayedClosurePlan.closureTitle ?? displayedPlanName ?? "")}
                  </Button>
                ) : (
                  <Button size="sm" variant="ghost" className="px-2" disabled disabledReason={displayedClosurePlan.windowLockedReason ?? undefined}>
                    <CalendarRange className="size-4" />
                    {COCKPIT_TEXTS.modifyClosureDates(displayedClosurePlan.closureTitle ?? displayedPlanName ?? "")}
                  </Button>
                )
              ) : null}
              {/* Supprimer : plannings SECONDAIRES uniquement (jamais le socle), et
                  jamais pendant une génération en vol (la cascade emporterait la version
                  en cours de solve — revue B2 F3) → retour cockpit. */}
              {null !== overlayDeleteEntryId && workingSeason && !workingSeason.isReadonly && !showGenerationWaiting ? (
                <DeletePlanningButton calendarEntryId={overlayDeleteEntryId} schedulePlanId={selectedSchedule?.schedulePlanId ?? null} title={displayedPlanName ?? "ce planning"} onDeleted={() => navigate("/")} iconOnly />
              ) : null}
            </>
          }
        />
      )}

      {/* Planning PÉRIMÉ (pas faux) : retouché à la main (F2b), OU sa structure a changé depuis la
          génération — l'empreinte servie par le backend diverge du snapshot figé (P4-266, une seule
          cause pour contraintes/gymnases/coachs/équipes/…). UNE seule bannière qui nomme sa/ses
          cause(s). Un planning VALIDÉ (lecture seule) est MUET (décision fondateur) : stalenessMessage
          rend null. Voir lib/staleness. */}
      {(() => {
        const stale = showGenerationWaiting || null === selectedSchedule
          ? null
          : stalenessMessage({
            manuallyEdited: true === selectedSchedule.manuallyEditedSinceGeneration,
            structureChanged,
            readOnly: isReadOnly,
            notLoaded,
            structureMarked,
          });
        return null === stale ? null : <NoticeBanner tone="warning" className="mb-4" message={stale} />;
      })()}

      {/* Bulle, PR 2 — « La structure du club a changé : ce planning est à revoir. », planning validé compris. */}
      {!showGenerationWaiting && structureMarked && null !== structurePlanId ? <StructureChangedBanner planId={structurePlanId} canManage={canManage} /> : null}

      {/* Lot 5 — des modifications attendent la validation du planning de saison (réglages froids changés depuis
          la version en vigueur, ou une version de travail chargée) : annoncé sur l'écran de la version en vigueur. */}
      {!showGenerationWaiting && true === pendingChanges.data?.pending ? (
        <NoticeBanner tone="warning" role="status" className="mb-4" message={PLANNING_TEXTS.pendingChangesBanner}>
          {canManage && null !== seasonInForce ? (
            <div className="flex flex-wrap gap-2">
              {coldPending ? (
                <Button size="sm" disabled={actionBusy || applyMutation.isPending} onClick={() => setApplyOpen(true)}>
                  {PLANNING_TEXTS.applyPendingChanges}
                </Button>
              ) : null}
              {coldPending ? (
                <Button size="sm" variant="outline" className="border-foreground/40 bg-card" disabled={actionBusy || regenerateDisabled} onClick={() => launchSeasonRegenerate(seasonInForce.id)}>
                  {PLANNING_TEXTS.regenerate}
                </Button>
              ) : null}
              <Button size="sm" variant="outline" className="border-foreground/40 bg-card" disabled={actionBusy} onClick={() => setBackToInForceOpen(true)}>
                {PLANNING_TEXTS.backToInForce}
              </Button>
            </div>
          ) : null}
        </NoticeBanner>
      ) : null}

      {/* Fermetures de gymnase (C5) — une fermeture DÉCLARÉE qui touche ce plan de période le rend
          périmé : bandeau distinct de `stalenessMessage`, armé depuis l'entrée du plan affiché. */}
      {showGenerationWaiting ? null : <ClosureStalePlanBanners
          planEntryId={(allSchedulePlans ?? []).find((plan) => plan.id === displayedPlan?.id)?.calendarEntryId ?? null}
          closureConstraintIds={(entryConflicts.data?.closures ?? []).map((c) => c.constraintId)}
        />}

      {/* P4-98 — « version antérieure » : la version affichée n'est pas la dernière COMPLETED de son
          plan. Bandeau NEUTRE (ton muted, distinct du warning « périmé » et de l'accent d'éviction)
          + une seule action, « Ouvrir la dernière version », qui SÉLECTIONNE localement la dernière
          (aucune écriture, aucune redirection). Muet pendant une génération (showGenerationWaiting).
          role="status" : il apparaît de façon asynchrone au changement de version, annoncé poliment. */}
      {!showGenerationWaiting && showNotLoadedBanner && undefined !== loadedVersion && null !== loadedLabel && null !== selectedSchedule ? (
        <NoticeBanner tone="muted" role="status" className="mb-4" message={isSeasonPlanType(selectedSchedule.planType) ? PLANNING_TEXTS.notLoadedBanner(versionLabelOf(schedules, selectedSchedule.id) ?? selectedSchedule.name, loadedLabel, true === selectedSchedule.capabilities?.canLoad, loadBlockedReason) : PLANNING_TEXTS.notSourceBanner(versionLabelOf(schedules, selectedSchedule.id) ?? selectedSchedule.name, loadedLabel, true === selectedSchedule.capabilities?.canLoad)}>
          <Button
            size="sm"
            variant="outline"
            onClick={() => {
              armNavTransition(); // GESTE (ouverture d'une version) arme le voile de changement de page
              setSelectedScheduleId(loadedVersion.id);
            }}
          >
            {isSeasonPlanType(selectedSchedule.planType) ? PLANNING_TEXTS.openLoadedVersion : PLANNING_TEXTS.openSourceVersion}
          </Button>
        </NoticeBanner>
      ) : null}

      {/* « Ouvrir la dernière version » n'a pas de sens sur la version chargée : c'est là qu'on travaille. Lot 5 : sur le
          planning de saison EN VIGUEUR alors qu'une version de travail est chargée, le bandeau le dit et ouvre la version
          de travail (l'étoile). */}
      {!showGenerationWaiting && (null !== laterVersionId || null !== openWorkVersionId) && !showNotLoadedBanner && true !== displayed?.isLiveContext && true !== displayed?.isLockSource ? (
        <NoticeBanner tone="muted" role="status" className="mb-4" message={null !== openWorkVersionId ? PLANNING_TEXTS.inForceWithWorkVersionNotice : PLANNING_TEXTS.earlierVersionNotice}>
          <Button
            size="sm"
            variant="outline"
            onClick={() => {
              armNavTransition(); // GESTE (ouverture d'une version) arme le voile de changement de page
              setSelectedScheduleId(openWorkVersionId ?? laterVersionId);
            }}
          >
            {null !== openWorkVersionId ? PLANNING_TEXTS.openWorkVersion : PLANNING_TEXTS.openLatestVersion}
          </Button>
        </NoticeBanner>
      ) : null}

      {/* P4-269 — « une personne à deux endroits » sur la version EN VIGUEUR (le radar scanne
          toujours la version pointée du plan SEASON) : on ne le montre que quand on REGARDE cette
          version en vigueur (`isReadOnly`), page autonome (ni embarquée, ni en portée période). */}
      {null !== validScheduleId ? <PlacedAbsencesNotice absences={displayedConflicts?.absences ?? []} className="mb-4" /> : null}
      {!embedded && !scoped && isReadOnly ? <PlacedConflictsNotice conflicts={placedConflicts?.conflicts ?? []} className="mb-4" /> : null}
      {!embedded && !scoped && isReadOnly ? <PlacedRelaysNotice relays={placedConflicts?.relays ?? []} className="mb-4" /> : null}


      {scoped && (null === scopeVersions || 0 === scopeVersions.length) ? (
        // Portée sans aucune version : état vide EXPLICITE, jamais un repli sur une version
        // de saison (fail-closed — bug fondateur 2026-08-19). Le lanceur vit à l'étape
        // Génération ; ici on nomme l'absence plutôt que de montrer autre chose.
        <EmptyState title={PLANNING_TEXTS.noPeriodVersionTitle} description={PLANNING_TEXTS.noPeriodVersionDescription} />
      ) : 0 === schedules.length ? (
        <EmptyState title={PLANNING_TEXTS.noPlanning} description={PLANNING_TEXTS.noPlanningDescription} />
      ) : (
        <>
          <div className="mb-4">
            <PlanningToolbar
              schedules={schedules}
              scopePlanId={scopePlanId}
              selectedScheduleId={validScheduleId}
              onSelectSchedule={(id) => {
                armNavTransition(); // GESTE (selecteur de version) arme le voile ; les appels programmatiques non
                setSelectedScheduleId(id);
              }}
              viewMode={viewMode}
              onViewMode={(mode) => {
                armNavTransition(); // GESTE (bascule de vue) arme le voile
                setViewMode(mode);
              }}
              isGenerating={showGenerationWaiting || regenerateMutation.isPending || regenerateOverlayMutation.isPending}
              actionBusy={actionBusy}
              disableRegenerate={regenerateDisabled}
              outputCredits={null === credits ? null : { count: credits.remaining, blocked: !credits.canGenerate }}
              onRegenerate={() => {
                if (null === validScheduleId) {
                  return;
                }
                const select = { onSuccess: (created: { id: string }) => setSelectedScheduleId(created.id) };
                // An overlay "Régénérer" creates a NEW version UNDER its period's plan
                // (ADR-0002 C4); a season plan regenerates from the current structure.
                const overlayPlanId = !isSeasonPlanType(selectedSchedule?.planType) ? selectedSchedule?.schedulePlanId ?? null : null;
                // D1 — le marqueur lu est celui de la version de DÉPART (la chargée en saison, la source
                // en période), jamais celui de la version regardée.
                const departureEdited = true === loadedVersion?.manuallyEditedSinceGeneration;
                if (null === overlayPlanId) {
                  // Une version en échec n'a rien à reprendre : on relance directement.
                  if (undefined !== loadedVersion && null !== loadedLabel && null !== selectedSchedule && loadedVersion.id !== selectedSchedule.id && "COMPLETED" === selectedSchedule.status) {
                    setSeasonRegenConfirm({
                      scheduleId: validScheduleId,
                      viewed: versionLabelOf(schedules, selectedSchedule.id) ?? selectedSchedule.name,
                      loaded: loadedLabel,
                      lockCount: loadedVersion.hardLockCount ?? 0,
                      viewedHasLocks: (selectedSchedule.hardLockCount ?? 0) > 0,
                      canLoad: true === selectedSchedule.capabilities?.canLoad,
                      loadedEdited: departureEdited,
                    });
                    return;
                  }
                  if (departureEdited && null !== loadedLabel) {
                    setEditedRegenConfirm({ label: loadedLabel, launch: { scheduleId: validScheduleId } });
                    return;
                  }
                  launchSeasonRegenerate(validScheduleId);
                  return;
                }
                // V1 — la régénération repart TOUJOURS des données EN COURS (la version SOURCE des
                // verrous). Si on regarde DÉJÀ la source, mutation directe. Sinon, et si une sœur
                // EST la source, on confirme (sans elle, version unique ou source = regardée : direct).
                const source = schedules.find((s) => s.schedulePlanId === overlayPlanId && true === s.isLockSource);
                if (null === selectedSchedule || true === selectedSchedule.isLockSource || undefined === source) {
                  if (departureEdited && null !== loadedLabel) {
                    setEditedRegenConfirm({ label: loadedLabel, launch: { planId: overlayPlanId } });
                    return;
                  }
                  regenerateOverlayMutation.mutate(overlayPlanId, select);
                  return;
                }
                const labels = overlayVersionLabels(schedules, overlayPlanId);
                setOverlayRegenConfirm({
                  planId: overlayPlanId,
                  viewedLabel: labels.get(selectedSchedule.id) ?? selectedSchedule.name,
                  sourceLabel: labels.get(source.id) ?? source.name,
                  sourceShortLabel: versionLabelOf(schedules, source.id) ?? source.name,
                  lockCount: source.hardLockCount ?? 0,
                  sourceEdited: departureEdited,
                });
              }}
              onValidate={() => setValidateOpen(true)}
              onRework={() => setReworkOpen(true)}
              onDelete={() => validScheduleId && deleteMutation.mutate(validScheduleId)}
              onLoad={() => setLoadConfirmOpen(true)}
              embedded={embedded}
              rightSlot={
                null !== validScheduleId && !showGenerationWaiting && slots.length > 0 ? (
                  <ExportMenu
                    scheduleId={validScheduleId}
                    venues={venues}
                    exportName={exportName}
                    screenFilterCount={resourceFilter.length}
                    clubId={me?.club?.id ?? null}
                    occupancyCount={layerOccupancies.length}
                  />
                ) : null
              }
              // Le filtre part en ligne 1, contre le sélecteur de vue dont il porte le
              // libellé (P4-43). ⚠ Il n'est toujours PAS couplé à l'export (le rendu PDF
              // est serveur et ignore tout filtre client) — mais depuis P4-62 l'export
              // ANNONCE son périmètre quand l'écran est filtré : on ne masque jamais ce
              // qu'un export contient.
              filterSlot={<ResourceFilter viewMode={viewMode} groups={resourceGroups} selected={resourceFilter} onToggle={toggleResource} onClear={clearResourceFilter} />}
            />
          </div>

          {/* P2-44 (PR-4) — le compteur de carence : au démarrage d'une FERMETURE, une phrase
              factuelle et neutre dit combien de places manquent (jamais une alarme). Statique
              (pas d'aria-live) : elle est là dès l'arrivée, elle ne s'annonce pas. Rien si la
              capacité n'est pas connue (aucun payload). */}
          {null !== capacity ? (
            <p className="mb-4 rounded-md border border-border bg-muted/40 px-3 py-2 text-sm tabular-nums">{capacityShortfallSentence(capacity.demand, capacity.offer)}</p>
          ) : null}

          {/* P2-44 (PR-2) — après une transcription depuis le socle : la comparaison avec le
              planning de saison (consultation) et la liste « à replacer » servie par la route.
              Le bouton apparaît dès qu'un socle est consultable ; le panneau, quand la route a
              renvoyé des séances non reprises (session d'écran — voir ToReplaceList). */}
          {null !== seasonComparisonId ? (
            <div className="mb-4">
              <Button variant="outline" size="sm" onClick={() => setCompareOpen(true)}>
                <GitCompare className="size-4" />
                Comparer avec la saison
              </Button>
            </div>
          ) : null}
          {null !== toReplace && toReplace.length > 0 ? (
            <ToReplaceList entries={toReplace} teamName={teamNameOf} venueName={venueNameOf} />
          ) : null}

          {/* P2-44 PR-5 / fermetures PR A — le BILAN PAR RANG vs le socle, SERVI par la route ; il
              s'AJOUTE à « à replacer » (décision fondateur : les deux affichés). Un échec de lecture
              se dit ici (jamais en toast) ; le filtre de la grille vit sous le bilan. */}
          {socleDeviationArmed && readFailed(socleDeviationQuery) ? <SocleDeviationLoadError error={socleDeviationQuery.error} onRetry={() => void socleDeviationQuery.refetch()} /> : null}
          {null !== socleDeviation ? <SocleDeviationPanel key={validScheduleId} deviation={socleDeviation} teamOf={teamInfoOf} venueName={venueNameOf} onSelectSlot={openSlot} /> : null}
          {changesOnlyOffered ? (
            <div className="mb-4 flex flex-col gap-1">
              <FilterToggle checked={changesOnly} onChange={toggleChangesOnly}>
                {PLANNING_TEXTS.changesOnly}
              </FilterToggle>
              {changesOnly && 0 === shownGridSlots.length ? <EmptyHint>{PLANNING_TEXTS.changesOnlyEmpty}</EmptyHint> : null}
            </div>
          ) : null}

          {/* P2-30 (geste 3) — les équipes à la dérive : un clic ARME le placement (mode cible).
              COMPLETED + modifiable seulement. */}
          {!showGenerationWaiting && !gesturesReadOnly ? (
            <DriftBanner
              entries={driftEntries}
              teamName={teamNameOf}
              onPlace={armPlace}
              activeTeamId={targetMode?.kind === "place" ? targetMode.teamId : null}
            />
          ) : null}

          {/* P2-44 PR-3 (ADR-0004) — LE COMBLEMENT : sur une version de PÉRIODE qui a des séances
              à replacer (le prédicat SERVI de la dérive, jamais recomposé ici), un solve PARTIEL
              qui FIGE le placé et ne place que les trous. Outil d'appoint — « Régénérer » (solve
              complet) reste dans la barre d'outils. La V+1 est sélectionnée à la réussite ; les
              refus (409/422) sont servis et affichés par le hook. */}
          {!showGenerationWaiting && !gesturesReadOnly && null !== slotLayerId && driftEntries.length > 0 ? (
            <div className="mb-4 flex flex-wrap items-center gap-2">
              <Button
                size="sm"
                variant="outline"
                disabled={null === validScheduleId || fillMutation.isPending || notLoaded || (null !== credits && !credits.canGenerate)}
                disabledReason={gesturesBlockedReason ?? (null !== credits && !credits.canGenerate ? PLANNING_TEXTS.fillNoCreditLeft : undefined)}
                onClick={() => {
                  if (null === validScheduleId) {
                    return;
                  }
                  const scheduleId = validScheduleId;
                  setFillBlocker(null);
                  fillMutation.mutate(scheduleId, {
                    onSuccess: (created) => setSelectedScheduleId(created.id),
                    onError: (error) => {
                      if (isBlockerRefusal(error)) {
                        void errorMessage(error).then((reason) => setFillBlocker({ scheduleId, reason }));
                      }
                    },
                  });
                }}
              >
                <Sparkles className="size-4" />
                {`${PLANNING_TEXTS.fillAutomatically}${null !== credits ? ` (${credits.remaining})` : ""}`}
              </Button>
              <span className="text-xs text-muted-foreground">{null !== credits && !credits.canGenerate ? PLANNING_TEXTS.fillNoCreditLeft : PLANNING_TEXTS.fillHint}</span>
              {null !== fillBlocker && fillBlocker.scheduleId === validScheduleId ? (
                <NoticeBanner tone="warning" role="alert" className="w-full" message={PLANNING_TEXTS.fillBlocked(fillBlocker.reason)}>
                  <Button
                    size="sm"
                    variant="outline"
                    className="mt-2 border-foreground/40 bg-card"
                    onClick={() => {
                      const entryId = (allSchedulePlans ?? []).find((plan) => plan.id === displayedPlan?.id)?.calendarEntryId;
                      if (entryId) {
                        setSelectedScheduleId(null);
                        useWizardStore.getState().startPeriodMode(entryId);
                        navigate("/wizard?step=recap");
                      }
                    }}
                  >
                    {PLANNING_TEXTS.seeRecap}
                  </Button>
                </NoticeBanner>
              ) : null}
            </div>
          ) : null}

          {/* P2-30 (geste 2) + P2-32 (geste 3) — UN SEUL bandeau combiné : en tête le raccourci
              d'éviction (remettre l'évincée sur la case libérée — le toast n'a pas d'action), et
              dessous les compromis NOMMÉS du dernier geste écrit. Le close efface les deux ; le
              geste suivant / le changement de version les remplacent. */}
          {null !== evictionNotice || null !== compromiseNotice ? (
            <NoticeBanner tone="accent" role="status" className="mb-4">
              <div className="flex flex-wrap items-center gap-3">
                {null !== evictionNotice ? (
                  <>
                    <span className="text-foreground">
                      <span className="font-medium">{teamNameOf(evictionNotice.evicted.teamId)}</span> est à replacer.
                    </span>
                    <Button size="sm" variant="outline" disabled={busy} onClick={placeEvictedShortcut}>
                      Remettre {teamNameOf(evictionNotice.evicted.teamId)} sur {DAY_ABBR.get(evictionNotice.freed.dayOfWeek) ?? "?"} {evictionNotice.freed.startTime}
                    </Button>
                  </>
                ) : (
                  <span className="font-medium text-foreground">
                    {compromiseNotice?.length} compromis sur ce geste
                  </span>
                )}
                <button
                  type="button"
                  onClick={() => {
                    setEvictionNotice(null);
                    setCompromiseNotice(null);
                  }}
                  aria-label={PLANNING_TEXTS.ignore}
                  className="ml-auto rounded p-1 text-muted-foreground hover:text-foreground"
                >
                  <X className="size-4" />
                </button>
              </div>
              {null !== compromiseNotice ? <CompromiseList compromises={compromiseNotice} /> : null}
            </NoticeBanner>
          ) : null}

          {/* F4 — après un retrait, les présences « garder ses créneaux de saison » que le trou
              n'honore plus : message composé CÔTÉ SERVEUR, affiché VERBATIM (jamais redérivé). */}
          {null !== presenceNotice ? (
            <NoticeBanner tone="warning" role="status" className="mb-4">
              <div className="flex items-start gap-3">
                <ul className="flex min-w-0 flex-col gap-1 text-foreground">
                  {presenceNotice.map((p) => (
                    <li key={p.teamId}>{p.message}</li>
                  ))}
                </ul>
                <button
                  type="button"
                  onClick={() => setPresenceNotice(null)}
                  aria-label={PLANNING_TEXTS.ignore}
                  className="ml-auto shrink-0 rounded p-1 text-muted-foreground hover:text-foreground"
                >
                  <X className="size-4" />
                </button>
              </div>
            </NoticeBanner>
          ) : null}

          {/* Ce planning a été généré quand un gymnase servait encore la période : ses
              séances restent affichées ET exportées, mais elles ne décrivent plus la
              période telle qu'elle est réglée. On le dit plutôt que de les escamoter. */}
          {!showGenerationWaiting && staleVenueSessions > 0 ? (
            <NoticeBanner
              tone="warning"
              className="mb-3"
              message={`${staleVenueSessions} séance(s) de ce planning sont placées dans un gymnase désactivé depuis pour cette période — régénérez-la pour qu'elles en sortent.`}
            />
          ) : null}

          {/* Génération en échec : la grille ne montre que les RÉSERVATIONS (pseudo-créneaux
              lecture seule) — on le dit, sinon elles passeraient pour un planning généré.
              Et l'export ne les contient pas : il rend les créneaux du serveur. */}
          {!showGenerationWaiting && isFailed && slots.length > 0 && 0 === generatedSlots.length ? (
            <NoticeBanner
              tone="destructive"
              className="mb-3"
              message={PLANNING_TEXTS.generationFailedNoSlots}
            />
          ) : null}

          {showGenerationWaiting ? (
            <GenerationWaiting />
          ) : 0 === slots.length ? (
            isFailed ? (
              <EmptyState title={PLANNING_TEXTS.generationFailed} description={PLANNING_TEXTS.generationFailedDescription} />
            ) : readFailed(slotsQuery) ? (
              // UXS-09 — la lecture des créneaux a échoué SANS cache : « Réessayer », jamais le
              // « Planning vide » menteur (doctrine readState — `isFetching` retombe à false sur erreur).
              <div className="flex h-64 items-center justify-center rounded-lg border border-border bg-card">
                <LoadErrorHint onRetry={() => void slotsQuery.refetch()} />
              </div>
            ) : slotsBusy ? (
              // PREMIER chargement d'une version (aucune donnée précédente à voiler) : « Planning
              // vide » MENTIRAIT tant que la requête n'a pas répondu. On affiche l'état de
              // chargement — même indicateur que le voile de la grille — jusqu'au verdict. Une
              // fois la réponse arrivée et RÉELLEMENT vide, `slotsBusy` retombe → « Planning vide ».
              <div className="flex h-64 items-center justify-center rounded-lg border border-border bg-card" role="status" aria-busy="true" aria-live="polite">
                <span className="flex items-center gap-2 text-sm font-medium text-muted-foreground">
                  <Spinner className="size-4" />
                  Chargement des créneaux…
                </span>
              </div>
            ) : (
              <EmptyState title={PLANNING_TEXTS.emptyPlanningTitle} description={PLANNING_TEXTS.emptyPlanningDescription} />
            )
          ) : (
            // grid-rows-[minmax(0,1fr)] gives the single row a DEFINITE size (the
            // container height) — with the default `auto` row the children's h-full
            // cannot resolve, the WeekGrid lays out at full content height and
            // overflows the page instead of scrolling internally.
            //
            // The right column only exists when there is something to show: the
            // slot-detail panel (opened on click) or, for an editable planning,
            // the diagnostics. In read-only consultation with no slot selected the
            // grid takes the full width; closing the panel returns to full width.
            (() => {
              const showDetail = null !== selectedCell && null !== selectedSlot;
              // The diagnostics aside only claims grid width when it has content
              // to show: a selected slot's detail, or the (expanded) diagnostics.
              // ⚠ « Déplié » est un état de l'ASIDE, pas une promesse de contenu : c'est
              // l'amorce ci-dessus qui replie l'aside sur une version sans diagnostic. Le
              // rouvrir à la main reste possible et respecté, y compris à vide. Sélectionner
              // un créneau replie les diagnostics (cf. `slotCollapse`) : ils cohabitent alors
              // avec le détail dans l'aside dès qu'on les rouvre — chacun borné à la grille.
              const showDiagnostics = !isReadOnly && !diagnosticsCollapsed;
              const showAside = showDetail || showDiagnostics || locksPanelOpen;
              // Barre repliée : le compte TOTAL + la sévérité la plus haute restent lisibles —
              // replier ne doit rien enterrer (« Diagnostics (6) · 2 erreurs »).
              const topSummary = topSeveritySummary(diagnostics);
              const height = embedded ? "lg:h-[max(calc(100vh-24rem),26rem)]" : "lg:h-[calc(100vh-16rem)]";
              return (
                <div className={`${showAside ? "lg:grid lg:grid-cols-[minmax(0,1fr)_20rem] lg:grid-rows-[minmax(0,1fr)] lg:gap-4" : ""} ${height}`}>
                  {/* min-h-0 is essential: without it the flex-1 grid wrapper keeps
                      its content height and overflows past the container, spilling
                      under the sticky footer (revue #204 — grille coupée en 2). */}
                  <div className="relative flex min-h-0 min-w-0 flex-col gap-2 lg:h-full">
                    {/* Collapsed panels → compact bar buttons re-open the aside; the grid keeps
                        full width until then (user request). Verrous manuels vit À CÔTÉ de
                        Diagnostics avec la MÊME affordance (retour fondateur : un clic ouvre,
                        le repli du panneau referme — plus de bouton dans la toolbar). */}
                    <div className="flex shrink-0 flex-wrap items-center gap-2 self-start empty:hidden">
                      {!isReadOnly && diagnosticsCollapsed ? (
                        <button
                          type="button"
                          onClick={() => setDiagnosticsCollapsed(false)}
                          className="flex items-center gap-2 rounded-md border border-border px-2 py-1 text-sm hover:bg-muted"
                        >
                          <AlertTriangle className={`size-4 ${diagnostics.length > 0 ? "text-warning" : "text-muted-foreground"}`} />
                          <span>{PLANNING_TEXTS.diagnosticsSystemTitle}{diagnostics.length > 0 ? ` (${diagnostics.length})` : ""}</span>
                          {null !== topSummary ? <span className="rounded-full bg-muted px-1.5 text-xs text-muted-foreground">{topSummary}</span> : null}
                        </button>
                      ) : null}
                      {!locksPanelOpen && manualLocks.length > 0 ? (
                        <button
                          type="button"
                          onClick={() => setLocksPanelOpen(true)}
                          title={PLANNING_TEXTS.seeManualLocks}
                          className="flex items-center gap-2 rounded-md border border-border px-2 py-1 text-sm hover:bg-muted"
                        >
                          <Lock className="size-4 text-accent" />
                          <span>Verrous manuels ({manualLocks.length})</span>
                        </button>
                      ) : null}
                      {/* P2-30 (geste 4) — annuler le dernier geste (profondeur 1, session). */}
                      {null !== undo && !gesturesReadOnly && !notLoaded ? (
                        <button
                          type="button"
                          onClick={runUndo}
                          disabled={busy}
                          className="flex items-center gap-2 rounded-md border border-border px-2 py-1 text-sm hover:bg-muted disabled:opacity-60"
                        >
                          <Undo2 className="size-4 text-muted-foreground" />
                          <span>{PLANNING_TEXTS.undoLastGesture}</span>
                        </button>
                      ) : null}
                    </div>
                    <div className="relative min-h-0 min-w-0 flex-1" aria-busy={slotsBusy}>
                      {/* Chargement des créneaux : la grille reste en place mais VOILÉE
                          (opacité + voile qui CAPTE les clics — `pointer-events-none` sur
                          le contenu voilé, le voile lui-même intercepte) + indicateur
                          centré. Rien ne « passe au travers » vers une grille périmée. */}
                      <div className={slotsBusy ? "pointer-events-none h-full opacity-40 transition-opacity" : "h-full"}>
                        {null !== clubModel ? (
                          // Une vue différente, les MÊMES gestes : la page passe exactement les
                          // mêmes handlers qu'à la grille (P3-20, décision fondateur).
                          <ClubViewTable
                            model={clubModel}
                            selectedSlotId={selectedSlotId}
                            onSelectSlot={setSelectedSlotId}
                            highlightSlotIds={highlightSlotIds}
                            onToggleLock={gesturesReadOnly || isFailed || notLoaded ? undefined : requestToggleLock}
                            lockLens={lockLens}
                            targetMode={gridTargetMode}
                            onPickTarget={onPickTarget}
                            onCancelTarget={cancelTarget}
                          />
                        ) : (
                        <WeekGrid
                          model={model}
                          selectedSlotId={selectedSlotId}
                          onSelectSlot={setSelectedSlotId}
                          highlightSlotIds={highlightSlotIds}
                          // Lecture seule (validé) ou FAILED (pseudo-créneaux sans existence
                          // serveur) → pas de bascule : le cadenas reste indicateur passif.
                          onToggleLock={gesturesReadOnly || isFailed || notLoaded ? undefined : requestToggleLock}
                          lockLens={lockLens}
                          // P2-30 — mode cible click-click (jamais sur un planning lecture seule/FAILED).
                          targetMode={gridTargetMode}
                          onPickTarget={onPickTarget}
                          onCancelTarget={cancelTarget}
                          // P2-43 volet (v) — les couples fermés de la période : cases vides
                          // MARQUÉES (inertes + nommées), jamais offertes en cible.
                          closedWindows={closedWindows}
                          // P2-44 (PR-2) — après une transcription, les « trous » sont mis en
                          // évidence (jamais les cases fermées) pour qu'on voie où combler.
                          emphasizeEmpty={emphasizeEmpty}
                          // P2-44 (PR-4) — les créneaux qui s'écartent du socle, marqués DANS la grille.
                          deviatedSlots={socleDeviatedSlots}
                        />
                        )}
                      </div>
                      {slotsBusy ? (
                        <div className="absolute inset-0 z-20 flex items-center justify-center rounded-lg bg-background/50" role="status" aria-live="polite">
                          <span className="flex items-center gap-2 rounded-md border border-border bg-card px-3 py-2 text-sm font-medium text-muted-foreground shadow-lg">
                            <Spinner className="size-4" />
                            Chargement des créneaux…
                          </span>
                        </div>
                      ) : null}
                    </div>
                  </div>
                  {showAside ? (
                    <div className="mt-4 flex min-h-0 flex-col gap-4 lg:mt-0 lg:h-full">
                      {/* PR 3 — le panneau des verrous manuels cohabite dans l'aside (même
                          patron que SlotDetail/DiagnosticsPanel) ; sa lentille surligne la grille. */}
                      {locksPanelOpen ? (
                        <div className="min-h-0 flex-1">
                          <LocksPanel
                            locks={manualLocks}
                            lookups={lookups}
                            selectedSlotId={selectedSlotId}
                            onSelectSlot={openSlot}
                            lensActive={lockLens}
                            onToggleLens={() => setLockLens((on) => !on)}
                            onCollapse={closeLocksPanel}
                          />
                        </div>
                      ) : null}
                      {null !== selectedCell && null !== selectedSlot ? (
                        <SlotDetail
                          key={selectedSlot.id}
                          cell={selectedCell}
                          slot={selectedSlot}
                          venues={venues}
                          categoryLabel={categoryLabel}
                          constraints={constraints}
                          tagTeamIds={tagTeamIds}
                          // La description d'une contrainte NOMME sa cible : on passe les
                          // résolveurs de nom équipe/coach depuis les lookups déjà en main.
                          teamName={(id) => lookups.teams.get(id)?.name}
                          teamMainCoaches={lookups.teamMainCoaches}
                          coachName={(id) => {
                            const c = lookups.coaches.get(id);
                            return undefined === c ? undefined : coachFullName(c);
                          }}
                          busy={busy}
                          // P2-51 PR-6 : sur une séance de bloc, le panneau montre l'état du geste
                          // de GROUPE (verdict move-group), sinon celui du déplacement simple. F4 :
                          // un retrait bloqué par une génération en cours réutilise le MÊME bandeau
                          // « bloqué » (removeState a priorité le temps du blocage).
                          moveState={"blocked" === removeState.status ? removeState : null !== selectedSlotBlock ? moveGroupState : moveState}
                          // Un pseudo-créneau de réservation (planning FAILED) n'existe pas
                          // côté serveur : déplacer/verrouiller le viserait dans le vide.
                          periodPlan={null !== selectedSchedule && !isSeasonPlanType(selectedSchedule.planType)}
                          readOnly={gesturesReadOnly || isFailed}
                          gesturesBlockedReason={gesturesBlockedReason}
                          // P2-30 · PR-6 : ce créneau est-il la source du mode cible armé (simple ou groupe) ?
                          armed={
                            null !== selectedSlotBlock
                              ? targetMode?.kind === "move-group" && targetMode.sourceSlotId === selectedSlot.id
                              : targetMode?.kind === "move" && targetMode.sourceSlotId === selectedSlot.id
                          }
                          // P2-51 PR-6 (D11) : séance de bloc → « Déplacer le groupe » (compte de membres).
                          groupSession={null !== selectedSlotBlock ? { memberCount: selectedSlotBlock.teamIds.length } : null}
                          onClose={() => setSelectedSlotId(null)}
                          // Même point d'entrée que le cadenas de la grille : la règle
                          // RÉSERVATION (confirmation) vit dans `requestToggleLock`, pas ici.
                          onToggleLock={() => requestToggleLock(selectedSlot.id)}
                          // « Déplacer » arme le mode cible click-click ; sur une séance de bloc, il
                          // arme le déplacement de GROUPE (la case source = celle du créneau).
                          onArmMove={() =>
                            null !== selectedSlotBlock
                              ? armMoveGroup(selectedSlot.id, selectedSlotBlock.id, { venueId: selectedSlot.venueId, dayOfWeek: selectedSlot.dayOfWeek, startTime: selectedSlot.startTime })
                              : armMove(selectedSlot.id)
                          }
                          // F4 — « Retirer » / « Retirer le groupe » : lance l'essai (dryRun) qui
                          // alimente le ConfirmDialog obligatoire. Sur une séance de bloc, c'est tout
                          // le groupe (case source = celle du créneau).
                          removePending={removePending}
                          onRemove={() =>
                            null !== selectedSlotBlock
                              ? requestRemoveGroup(selectedSlotBlock.id, { venueId: selectedSlot.venueId, dayOfWeek: selectedSlot.dayOfWeek, startTime: selectedSlot.startTime }, selectedSlotBlock.teamIds.length)
                              : requestRemoveSlot(selectedSlot.id)
                          }
                          // Lot 2 — « Mutualiser… » (saison comme période / fermeture). Désactivé AVEC
                          // motif si la séance est déjà en groupe ; nom du bloc + pastille « via
                          // mutualisation » affichés depuis le lien serveur (jamais re-dérivés).
                          inBlock={null !== selectedSlotBlockId}
                          blockLabel={selectedSlotBlockLabel}
                          viaMutualisation={selectedViaMutualisation}
                          onMutualize={
                            mutualizeAvailable
                              ? () => {
                                  setMutualizeError(null);
                                  setMutualizeOpen(true);
                                }
                              : undefined
                          }
                        />
                      ) : null}
                      {showDiagnostics ? (
                        <div className="min-h-[12rem] flex-1">
                          <DiagnosticsPanel diagnostics={diagnostics} slots={slots} emptySlots={emptySlots} lookups={lookups} onHighlight={highlightSlots} onFocusVenue={focusVenue} onOpenSlot={openSlot} onCollapse={() => setDiagnosticsCollapsed(true)} openMostSevere={embedded} seedToken={validScheduleId} pending={diagnosticsPending} />
                        </div>
                      ) : null}
                    </div>
                  ) : null}
                </div>
              );
            })()
          )}
        </>
      )}

      {validateOpen ? (
        <ValidateDialog
          hasAlerts={diagnostics.length > 0}
          missingSessions={missingSessions}
          siblingCount={selectedSchedule?.capabilities?.versionsDeletedOnValidate ?? 0}
          busy={validateMutation.isPending}
          orphan={orphanImpact}
          announcement={announcement}
          isSeason={isSeasonPlanType(selectedSchedule?.planType)}
          onCancel={() => setValidateOpen(false)}
          onConfirm={() => validate()}
        />
      ) : null}

      {applyOpen ? (
        <ApplyPendingChangesDialog
          impact={pendingImpact.data}
          loading={readLoading(pendingImpact)}
          failed={readFailed(pendingImpact)}
          busy={applyMutation.isPending}
          onRetry={() => void pendingImpact.refetch()}
          onCancel={() => setApplyOpen(false)}
          onConfirm={applyPending}
        />
      ) : null}

      <ConfirmDialog
        open={null !== pendingUnlockSlotId}
        title={PLANNING_TEXTS.unlockReservedTitle}
        description={PLANNING_TEXTS.unlockReservedDescription}
        confirmLabel={PLANNING_TEXTS.unlock}
        onConfirm={() => {
          if (null !== pendingUnlockSlotId) {
            lockMutation.mutate({ id: pendingUnlockSlotId, lockLevel: "NONE" });
          }
          setPendingUnlockSlotId(null);
        }}
        onCancel={() => setPendingUnlockSlotId(null)}
      />

      {/* P2-30 (D6) + P2-32 — évincer un créneau occupé ouvre une modale alimentée par un ESSAI
          (dry-run) : « Vérification… », puis le verdict (compromis nommés / motifs de refus)
          AVANT toute écriture. Le déplacement réel ne part qu'à la confirmation d'un essai accepté. */}
      <EvictConfirmDialog
        open={null !== evictDialog}
        phase={(evictDialog?.phase ?? "checking") as EvictDialogPhase}
        occupantName={null !== evictDialog ? (null !== evictDialog.targetSlot.sharedTrainingBlockId ? "le groupe" : teamNameOf(evictDialog.targetSlot.teamId)) : ""}
        occupantIsGroup={null !== evictDialog && null !== evictDialog.targetSlot.sharedTrainingBlockId}
        compromises={null !== evictDialog && "accepted" === evictDialog.phase ? evictDialog.compromises : []}
        violations={null !== evictDialog && "refused" === evictDialog.phase ? evictDialog.violations : []}
        failureKind={null !== evictDialog && "failed" === evictDialog.phase ? evictDialog.failureKind : "timeout"}
        busy={busy}
        onConfirm={confirmEvict}
        onRetry={retryEvictDryRun}
        onClose={() => setEvictDialog(null)}
      />

      {/* Lot 2 — MENU À 3 CHOIX sur un dépôt vers une case occupée (chemin déplacement) : Prendre sa
          place (éviction) / Échanger / Mutualiser. Un choix impossible est désactivé AVEC son motif. */}
      <DropActionMenu
        open={null !== dropMenu}
        occupantName={dropMenu?.occupantName ?? ""}
        disabled={dropMenu?.disabled ?? {}}
        onTakePlace={chooseTakePlace}
        onSwap={chooseSwap}
        onMutualize={chooseMutualize}
        onClose={closeDropMenu}
      />

      {/* Lot 2 — VERDICT d'un ÉCHANGE (« Échanger » du menu) : même dialogue que l'éviction, variante
          `swap` (titre/texte/bouton), alimenté par un essai (dry-run) qui NOMME le verdict avant d'écrire. */}
      <EvictConfirmDialog
        open={null !== swapDialog}
        kind="swap"
        phase={(swapDialog?.phase ?? "checking") as EvictDialogPhase}
        occupantName={null !== swapDialog ? (null !== swapDialog.targetSlot.sharedTrainingBlockId ? "le groupe" : teamNameOf(swapDialog.targetSlot.teamId)) : ""}
        occupantIsGroup={null !== swapDialog && null !== swapDialog.targetSlot.sharedTrainingBlockId}
        compromises={null !== swapDialog && "accepted" === swapDialog.phase ? swapDialog.compromises : []}
        violations={null !== swapDialog && "refused" === swapDialog.phase ? swapDialog.violations : []}
        failureKind={null !== swapDialog && "failed" === swapDialog.phase ? swapDialog.failureKind : "timeout"}
        busy={busy}
        onConfirm={confirmSwap}
        onRetry={retrySwapDryRun}
        onClose={() => setSwapDialog(null)}
      />

      {/* Lot 2 — MUTUALISER depuis le dépôt (rejoindre / fusion) : confirmer que les deux côtés
          forment une séance commune ; le serveur reste seul juge (refus 422 affiché tel quel). */}
      {null !== mutualizeAtCaseDialog ? (
        <MutualizeAtCaseDialog
          sourceName={mutualizeAtCaseDialog.sourceName}
          occupantName={mutualizeAtCaseDialog.occupantName}
          teamCount={mutualizeAtCaseDialog.teamCount}
          busy={mutualizeAtCaseMutation.isPending}
          error={mutualizeAtCaseError}
          onClose={() => setMutualizeAtCaseDialog(null)}
          onConfirm={doMutualizeAtCase}
        />
      ) : null}

      {/* F4 — « Vider un créneau » : ConfirmDialog OBLIGATOIRE, alimenté par l'essai (dryRun) qui a
          NOMMÉ les conséquences. Le texte dit la/les séance(s) à replacer, le verrou perdu si la
          séance était verrouillée, les N équipes d'un groupe et, verbatim, les présences de saison
          que le retrait n'honore plus. Confirmer lance le geste RÉEL. */}
      <ConfirmDialog
        open={null !== removeConfirm}
        destructive
        title={null !== removeConfirm && "group" === removeConfirm.kind ? "Retirer le groupe ?" : "Retirer cette séance ?"}
        confirmLabel={null !== removeConfirm && "group" === removeConfirm.kind ? "Retirer le groupe" : "Retirer"}
        confirmDisabled={busy}
        description={
          null === removeConfirm ? null : "slot" === removeConfirm.kind ? (
            <div className="flex flex-col gap-2">
              <p>
                Retirer <span className="font-medium text-foreground">{teamNameOf(removeConfirm.removed.teamId)}</span> de{" "}
                {DAY_ABBR.get(removeConfirm.removed.dayOfWeek) ?? "?"} {removeConfirm.removed.startTime} ? Cette séance sera à replacer.
              </p>
              {"NONE" !== removeConfirm.lockLevel ? <p>{PLANNING_TEXTS.lockWillBeLost}</p> : null}
              {removeConfirm.unmetPresence.map((p) => (
                <p key={p.teamId}>{p.message}</p>
              ))}
            </div>
          ) : (
            <div className="flex flex-col gap-2">
              <p>
                Retirer le groupe ({removeConfirm.memberCount} équipe{removeConfirm.memberCount > 1 ? "s" : ""}) ? Les séances du groupe seront à replacer.
              </p>
              <p>Retire les {removeConfirm.memberCount} équipes du groupe.</p>
              {removeConfirm.unmetPresence.map((p) => (
                <p key={p.teamId}>{p.message}</p>
              ))}
            </div>
          )
        }
        onConfirm={confirmRemove}
        onCancel={cancelRemove}
      />

      {/* Lot 5 — « Retravailler » : une copie de travail naît de la version en vigueur, qui le reste. */}
      <ConfirmDialog
        open={reworkOpen}
        destructive={false}
        title={PLANNING_TEXTS.reworkTitle(displayedPlanName ?? PLANNING_TEXTS.thisPlanningFallback)}
        description={
          <>
            <p>{PLANNING_TEXTS.reworkDescription}</p>
            {true === pendingChanges.data?.pending ? <p className="mt-2">{PLANNING_TEXTS.reworkKeepsPending}</p> : null}
          </>
        }
        confirmLabel={PLANNING_TEXTS.rework}
        onConfirm={rework}
        onCancel={() => setReworkOpen(false)}
      />

      {/* Lot 5 — « Revenir au planning en vigueur » : les réglages reviennent à ceux de la version en vigueur. */}
      <ConfirmDialog
        open={backToInForceOpen}
        title={PLANNING_TEXTS.backToInForceTitle}
        description={PLANNING_TEXTS.backToInForceDescription}
        confirmLabel={PLANNING_TEXTS.backToInForce}
        onConfirm={() => {
          if (null !== seasonInForce) {
            loadMutation.mutate(seasonInForce.id, { onSuccess: (loaded) => setSelectedScheduleId(loaded.id) });
          }
          setBackToInForceOpen(false);
        }}
        onCancel={() => setBackToInForceOpen(false)}
      />

      {/* « Charger cette version », tout plan : les réglages du plan reviennent à ceux de la version. Il ne
          détruit que des réglages non générés : le dialogue le dit, et ne se dit destructif que dans ce cas. */}
      <ConfirmDialog
        open={loadConfirmOpen}
        title={PLANNING_TEXTS.loadVersionTitle}
        description={
          <>
            <p>{PLANNING_TEXTS.loadVersionDescription}</p>
            {unsavedSettingsLost ? <p className="mt-2">{PLANNING_TEXTS.loadVersionUnsavedLost}</p> : null}
          </>
        }
        confirmLabel={PLANNING_TEXTS.load}
        destructive={unsavedSettingsLost}
        onConfirm={() => {
          if (null !== validScheduleId) {
            loadMutation.mutate(validScheduleId, { onSuccess: (loaded) => setSelectedScheduleId(loaded.id) });
          }
          setLoadConfirmOpen(false);
        }}
        onCancel={() => setLoadConfirmOpen(false)}
      />

      {/* Régénérer en regardant une AUTRE version que la chargée : une nouvelle version naît depuis la
          chargée, rien n'est détruit (destructive={false} EXPLICITE, le défaut du composant étant true). */}
      <ConfirmDialog
        open={null !== seasonRegenConfirm}
        title={PLANNING_TEXTS.regenerateFromCurrentTitle}
        destructive={false}
        description={
          null === seasonRegenConfirm ? null : (
            <>
              <p>{PLANNING_TEXTS.regenerateFromLoadedDescription({ viewed: seasonRegenConfirm.viewed, loaded: seasonRegenConfirm.loaded, lockCount: seasonRegenConfirm.lockCount, viewedHasLocks: seasonRegenConfirm.viewedHasLocks, canLoad: seasonRegenConfirm.canLoad })}</p>
              {seasonRegenConfirm.loadedEdited ? <p className="mt-2">{PLANNING_TEXTS.regenerateLoadedEditedNote(seasonRegenConfirm.loaded)}</p> : null}
            </>
          )
        }
        confirmLabel={PLANNING_TEXTS.regenerateFromLoadedConfirm(seasonRegenConfirm?.loaded ?? "")}
        onConfirm={() => {
          if (null === seasonRegenConfirm) {
            return;
          }
          const { scheduleId, loaded } = seasonRegenConfirm;
          setSeasonRegenConfirm(null);
          regenerateMutation.mutate(scheduleId, {
            onSuccess: (created) => {
              setSessionLaunchedScheduleId(created.id);
              setSelectedScheduleId(created.id);
              toast.success(PLANNING_TEXTS.regenerateFromLoadedToast(loaded));
            },
          });
        }}
        onCancel={() => setSeasonRegenConfirm(null)}
      />

      {/* V1 — régénérer un overlay en regardant une AUTRE version que la source : on confirme que la
          régénération repartira des DONNÉES EN COURS (la source), pas de la version regardée. NON
          destructif (une nouvelle version naît, rien n'est détruit) — destructive={false} EXPLICITE,
          le défaut du composant étant true. */}
      <ConfirmDialog
        open={null !== overlayRegenConfirm}
        title={PLANNING_TEXTS.regenerateFromCurrentTitle}
        destructive={false}
        description={
          null === overlayRegenConfirm ? null : (
            <>
              Vous regardez la version {overlayRegenConfirm.viewedLabel}, mais les données en cours sont celles de la version {overlayRegenConfirm.sourceLabel}. La régénération repartira de la version {overlayRegenConfirm.sourceLabel} ({overlayRegenConfirm.lockCount} verrou{overlayRegenConfirm.lockCount > 1 ? "s" : ""}). Pour repartir de la version {overlayRegenConfirm.viewedLabel}, chargez d'abord ses données avec «&nbsp;Charger&nbsp;».
              {overlayRegenConfirm.sourceEdited ? <p className="mt-2">{PLANNING_TEXTS.regenerateLoadedEditedNote(overlayRegenConfirm.sourceShortLabel)}</p> : null}
            </>
          )
        }
        confirmLabel={null === overlayRegenConfirm ? "Régénérer" : `Régénérer depuis la version ${overlayRegenConfirm.sourceLabel}`}
        onConfirm={() => {
          if (null === overlayRegenConfirm) {
            return;
          }
          const planId = overlayRegenConfirm.planId;
          setOverlayRegenConfirm(null);
          regenerateOverlayMutation.mutate(planId, { onSuccess: (created: { id: string }) => setSelectedScheduleId(created.id) });
        }}
        onCancel={() => setOverlayRegenConfirm(null)}
      />

      {/* D1 — la version de départ a été modifiée à la main : régénérer peut déplacer ce qui n'est pas
          verrouillé. Confirmer lance l'appel d'aujourd'hui ; rien n'est détruit (la version reste). */}
      <ConfirmDialog
        open={null !== editedRegenConfirm}
        title={PLANNING_TEXTS.regenerateEditedTitle}
        destructive={false}
        description={null === editedRegenConfirm ? null : PLANNING_TEXTS.regenerateEditedDescription(editedRegenConfirm.label)}
        confirmLabel={PLANNING_TEXTS.regenerateEditedConfirm}
        onConfirm={() => {
          if (null === editedRegenConfirm) {
            return;
          }
          const { launch } = editedRegenConfirm;
          setEditedRegenConfirm(null);
          if ("scheduleId" in launch) {
            launchSeasonRegenerate(launch.scheduleId);
            return;
          }
          regenerateOverlayMutation.mutate(launch.planId, { onSuccess: (created: { id: string }) => setSelectedScheduleId(created.id) });
        }}
        onCancel={() => setEditedRegenConfirm(null)}
      />

      {/* P2-44 (PR-2) — « Comparer avec la saison » : consultation lecture seule du socle pointé. */}
      {compareOpen && null !== seasonComparisonId ? (
        <SeasonComparisonModal seasonScheduleId={seasonComparisonId} viewMode={viewMode} onClose={() => setCompareOpen(false)} />
      ) : null}

      {/* Lot 2 — MUTUALISER depuis la fiche d'une séance (saison comme période / fermeture). La modale
          pré-coche la source (verrouillée), fait choisir les équipes à rattacher + la séance remplacée,
          annonce une activation à 0 séance (hors socle, où ces équipes ne sont pas proposées), et
          affiche un refus 422 tel quel. */}
      {mutualizeOpen && null !== selectedSlot && mutualizeAvailable ? (
        <MutualizeDialog
          anchor={selectedSlot}
          teams={teams}
          tiers={tiers}
          slots={slots}
          isSocle={isSocle}
          teamName={teamNameOf}
          venueName={venueNameOf}
          busy={mutualizeMutation.isPending}
          error={mutualizeError}
          onClose={() => {
            setMutualizeOpen(false);
            setMutualizeError(null);
          }}
          onConfirm={(body) => {
            setMutualizeError(null);
            mutualizeMutation.mutate(
              { id: selectedSlot.id, body },
              {
                onSuccess: () => setMutualizeOpen(false),
                onError: (e) => {
                  // Refus NOMMÉ → la modale le montre (jamais un toast ici) ; un vrai transport est
                  // déjà toasté par le hook, on ferme alors la modale.
                  if (e instanceof MutualizationRefusedError) {
                    setMutualizeError(e.message);
                  } else if (e instanceof GenerationInProgressError) {
                    setMutualizeError("Une génération est en cours pour ce club — réessayez une fois qu'elle est terminée.");
                  } else {
                    setMutualizeOpen(false);
                  }
                },
              },
            );
          }}
        />
      ) : null}
      {/* PR2 — « Modifier les dates » d'une fermeture : modale (restaure le focus au bouton à la fermeture). */}
      {null !== datesPlan ? (
        <ClosureWindowDialog
          plan={{
            id: datesPlan.id,
            startDate: datesPlan.startDate,
            endDate: datesPlan.endDate ?? datesPlan.startDate,
            minEndDate: datesPlan.minEndDate ?? datesPlan.startDate,
            closureTitle: datesPlan.closureTitle ?? datesPlan.name,
          }}
          onClose={() => setDatesPlan(null)}
          onApplied={() => setDatesPlan(null)}
          onOpenConflict={(entryId) => {
            // Chevauchement : ouvrir le planning en place (mode période), en fermant la modale.
            setDatesPlan(null);
            setSelectedScheduleId(null);
            useWizardStore.getState().startPeriodMode(entryId);
            navigate("/wizard");
          }}
        />
      ) : null}
    </div>
  );
}
