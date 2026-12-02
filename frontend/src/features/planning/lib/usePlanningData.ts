import { IN_FLIGHT_STATUSES } from "@/shared/lib/scheduleStatus";
import { useQueryClient } from "@tanstack/react-query";
import { useEffect, useMemo, useRef, useState } from "react";
import { useNavigate } from "react-router";

import { useCanManage, useMe, useWorkingSeason } from "@/shared/session/queries";
// Same ["priority_tiers"] query key as the matches/wizard hooks — one cache entry.
import { usePriorityTiers } from "@/features/matches/queries";
import type { SchedulePlan } from "@/features/cockpit/api";
import { useWizardStore } from "@/features/wizard/store";
import { useConstraintValidation, useReservations, useTeamPeriodOverrides, useWizardTeamTagAssignments, useWizardTeamTags } from "@/features/wizard/queries";
import { useCredits } from "@/shared/credits/useCredits";
import { useCoaches, useCoachPlayers, useTeamCoaches } from "@/shared/structure/coaches";
import { useTeams } from "@/shared/structure/teams";
import { useVenues } from "@/shared/structure/venues";

import { ChangesToConfirmError, type Slot } from "../api";
import { PLANNING_TEXTS } from "../texts";
import { useCategories, useConstraints, useDeleteSchedule, useDiagnostics, useFillSchedule, useLoadVersion, useMutualizeSlot, useApplyPendingChanges, usePendingChanges, usePendingImpact, usePlacedConflicts, useRegenerate, useRegenerateOverlay, useReworkSchedule, useSchedules, useSlots, useSocleDeviation, useStructureHash, useTrainingSlots, useVenueOccupancies } from "../queries";
import { usePlanningStore } from "../store";
import { buildTagTeamIds } from "./applicableConstraints";
import { isSeasonPlanType, laterCompletedVersionId, loadedVersionOf, versionLabelOf } from "./versions";
import { useVersionLanding } from "./useVersionLanding";
import { usePeriodClosures } from "./usePeriodClosures";
import { useLockControls } from "./useLockControls";
import { useValidateReopen } from "./useValidateReopen";
import { usePlanHeader } from "./usePlanHeader";
import { useSlotHighlight } from "./useSlotHighlight";

// D-31 : foyer unique dans `api.ts`.
const IN_FLIGHT: readonly string[] = IN_FLIGHT_STATUSES;

/**
 * Les données de l'écran du planning : lectures, version affichée, mutations, états des dialogues et
 * dérivations de version (lecture seule, chargée, régénérable). Déplacement pur depuis `PlanningPage`,
 * dans l'ordre d'origine des hooks ; `usePlanningView` prend la suite.
 */
export function usePlanningData(embedded: boolean, scopePlanId: string | null, calendarEntryId: string | null, isClosurePeriod: boolean, onDisplayedScheduleChange: ((id: string | null) => void) | undefined) {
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
  // l'écran annonce.
  const reworkMutation = useReworkSchedule();
  const [reworkOpen, setReworkOpen] = useState(false);
  const pendingChanges = usePendingChanges(!embedded && !scoped && null !== selectedSchedule && isSeasonPlanType(selectedSchedule.planType) ? selectedSchedule.schedulePlanId : null);
  const seasonInForce = schedules.find((s) => true === s.isChosen && isSeasonPlanType(s.planType)) ?? null;
  // Lot 5, PR 6 — « Ne pas retravailler le planning », sans régénérer : offert quand du froid attend (pas une simple version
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
    // Un refus autre que « la liste a bougé » ferme la fenêtre : l'écran relu dit le nouvel état (le hook relit).
    applyMutation.mutate({ planId, confirmChanges: token }, {
      onSuccess: () => setApplyOpen(false),
      onError: (error) => {
        if (!(error instanceof ChangesToConfirmError)) {
          setApplyOpen(false);
        }
      },
    });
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

  return {
    embedded, scopePlanId,
    schedulesQuery, schedules, me, credits,
    viewMode, selectedSlotId, resourceFilter, setSessionLaunchedScheduleId, setViewMode, setSelectedScheduleId, setSelectedSlotId, toggleResource, clearResourceFilter,
    compareOpen, setCompareOpen, workingSeason,
    scoped, scopeVersions, validScheduleId, displayed, slotLayerId,
    socleDeviationArmed, socleDeviationQuery, socleDeviation, setChangesOnlyFor, changesOnlyOffered, changesOnly, capacity,
    slotsQuery, generatedSlots, slotsBusy, isFailed,
    allSchedulePlans, entryConflicts, conflictsUnresolved, closuresResolved, disabledVenueIds, teamOverridesQuery, slots,
    highlightSlotIds, highlightViolations, highlightSlots, clearHighlight,
    pendingUnlockSlotId, setPendingUnlockSlotId, locksPanelOpen, setLocksPanelOpen, lockLens, setLockLens, lockMutation, manualLocks, closeLocksPanel, requestToggleLock,
    allDiagnostics, diagnosticsPending, trainingSlots, layerOccupancies, teams, venues, coaches, tiers, categories, teamCoaches, coachPlayers, constraints, placedConflicts, displayedConflicts,
    fillBlocker, setFillBlocker, tagTeamIds, navigate,
    regenerateMutation, regenerateOverlayMutation, fillMutation, deleteMutation, loadMutation, loadConfirmOpen, setLoadConfirmOpen,
    seasonRegenConfirm, setSeasonRegenConfirm, editedRegenConfirm, setEditedRegenConfirm, overlayRegenConfirm, setOverlayRegenConfirm,
    mutualizeMutation, mutualizeOpen, setMutualizeOpen, mutualizeError, setMutualizeError, diagnosticsCollapsed, setDiagnosticsCollapsed,
    validateOpen, setValidateOpen, validateMutation, orphanImpact, announcement, validate,
    selectedSchedule, reworkOpen, setReworkOpen, pendingChanges, seasonInForce, applyOpen, setApplyOpen, pendingImpact, applyMutation, coldPending, applyPending, rework,
    editingPlanningName, setEditingPlanningName, renamePlanning, overlayDeleteEntryId, displayedPlan, displayedPlanName, displayedClosurePlan, structurePlanId, structureMarked, datesPlan, setDatesPlan,
    showGenerationWaiting, isReadOnly, canManage, gesturesReadOnly, notLoaded, loadBlockedReason, gesturesBlockedReason, loadedVersion, loadedLabel, showNotLoadedBanner, laterVersionId, openWorkVersionId,
    structureChanged, regenerateDisabled, unsavedSettingsLost, actionBusy,
  };
}

export type PlanningData = ReturnType<typeof usePlanningData>;
