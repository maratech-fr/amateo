import { useCallback, useMemo, useState } from "react";

import { useSharedTrainingBlocks } from "@/features/wizard/queries";
import type { SharedTrainingBlock } from "@/features/wizard/api";
import { readFailed, readLoading } from "@/shared/lib/readState";
import { armNavTransition } from "@/shared/stores/navTransitionStore";

import { PLANNING_TEXTS } from "../texts";
import { blocksForSlot } from "./blockSession";
import { computeDrift } from "./drift";
import { computeClosedWindows } from "./closedWindows";
import { computeEmptySlots } from "./emptySlots";
import { buildClubView } from "./clubView";
import { availableResourceGroups, buildGrid, DAYS, type Lookups, slotGroupKey } from "./grid";
import { deviatedSlots } from "./socleDeviationCells";
import type { ToReplaceEntry } from "./toReplaceReason";
import { isSeasonPlanType, seasonRepresentative, visibleSeasonPlans } from "./versions";
import { useRetouchGestures } from "./useRetouchGestures";
import type { PlanningData } from "./usePlanningData";

/** jour ISO → abréviation, pour le libellé du raccourci d'éviction (« Lun 18:00 »). */
export const DAY_ABBR = new Map(DAYS.map((d) => [d.n, d.label]));
/** Liste vide stable : les mémos qui lisent les groupes ne se recalculent pas à chaque rendu pendant la lecture. */
const EMPTY_BLOCKS: SharedTrainingBlock[] = [];

/**
 * La vue du planning, sur les données de `usePlanningData` : blocs, lookups, grille, dérive, retouche,
 * diagnostics, repli de l'aside et résolveurs de l'affichage. Déplacement pur depuis `PlanningPage`,
 * dans l'ordre d'origine des hooks ; rend les données augmentées de la vue.
 */
export function usePlanningView(data: PlanningData, toReplace: ToReplaceEntry[] | null) {
  const {
    embedded, schedules, viewMode, selectedSlotId, resourceFilter, setSessionLaunchedScheduleId, setViewMode, setSelectedScheduleId, setSelectedSlotId, toggleResource, clearResourceFilter,
    scoped, validScheduleId, displayed, slotLayerId, socleDeviation, setChangesOnlyFor, changesOnly, generatedSlots, isFailed,
    entryConflicts, conflictsUnresolved, closuresResolved, disabledVenueIds, teamOverridesQuery, slots, highlightViolations, clearHighlight, lockMutation,
    allDiagnostics, diagnosticsPending, trainingSlots, teams, venues, coaches, tiers, categories, teamCoaches, coachPlayers,
    regenerateMutation, diagnosticsCollapsed, setDiagnosticsCollapsed, selectedSchedule, displayedPlanName, isReadOnly, gesturesReadOnly, notLoaded, loadedLabel,
  } = data;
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
  const retouche = useRetouchGestures(slots, validScheduleId, selectedSlotId, viewMode, gesturesReadOnly || notLoaded, isFailed, closuresResolved, closedWindows, gridSlots, driftEntries, teamNameOf, setSelectedSlotId, highlightViolations, clearHighlight);
  const { removePending, gridTargetMode, swapMutation, moveMutation, dryRunMutation, placeMutation } = retouche;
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

  return {
    ...data,
    ...retouche,
    toReplace, selectedSlot, selectedSlotBlock, lookups, emptySlots, closedWindows, teamNameOf, driftEntries, busy, staleVenueSessions, resourceGroups, shownGridSlots, model, clubModel,
    diagnostics, missingSessions, focusVenue, openSlot, selectedCell, isSocle, mutualizeAvailable, selectedSlotBlockId, selectedSlotBlockLabel, selectedViaMutualisation, categoryLabel,
    emphasizeEmpty, seasonComparisonId, venueNameOf, socleDeviatedSlots, teamInfoOf, toggleChangesOnly, planningTitle, exportName, launchSeasonRegenerate,
  };
}

export type PlanningModel = ReturnType<typeof usePlanningView>;
