import { useQueryClient } from "@tanstack/react-query";
import { ArrowRight, CalendarX2, Download, Info, Plus, Upload, Wand2 } from "lucide-react";
import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { Link, useSearchParams } from "react-router";

import { usePublicHolidays } from "@/features/cockpit/queries";
import { type Coach, useCoaches, useCoachPlayers, useTeamCoaches } from "@/shared/structure/coaches";
import { type Team, useTeams } from "@/shared/structure/teams";
import { useVenues, type Venue } from "@/shared/structure/venues";
import { Button } from "@/shared/components/ui/button";
import { EmptyState } from "@/shared/components/ui/empty-hint";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { Modal } from "@/shared/components/ui/modal";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { FullPageSpinner } from "@/shared/components/ui/spinner";
import { todayISO, useTodayISO } from "@/shared/lib/clock";
import { readFailed, readLoading } from "@/shared/lib/readState";
import { isManagementRole } from "@/shared/lib/roles";
import { useCredits } from "@/shared/credits/useCredits";
import { useMe, useWorkingSeason } from "@/shared/session/queries";
import { toast } from "@/shared/stores/toastStore";

import type { Category, Competition, Conflict, Fixture, PlaceMatchesResult, PlacementRunResult } from "./api";
import { engagementsOf } from "./api/competitions";
import { CalendarControls } from "./CalendarControls";
import { ExportMatchesDialog } from "./ExportMatchesDialog";
import { FbiEntryList } from "./FbiEntryList";
import { FfbbEngagementsDialog } from "./FfbbEngagementsDialog";
import { FixtureFormDialog } from "./FixtureFormDialog";
import { conflictFixtureIds, findFocusedConflict } from "./lib/conflictFocus";
import { CONFLICT_FAMILIES } from "./lib/conflictLabels";
import { dateOf, DEFAULT_KINDS, familiesPresent, KINDS, normalizeKinds, revealPlan } from "./lib/consultFilter";
import { isFriendlyFixture, isInEnvelope, resolveEnvelope } from "./lib/envelope";
import { depositDaysAgo, relativeDepositLabel } from "./lib/fbiFreshness";
import { defaultExportRange, phaseDateBounds } from "./lib/exportRange";
import { datelessConflicts } from "./lib/loopSteps";
import { monthLabel } from "./lib/monthView";
import { placementToastMessage } from "./lib/placementToast";
import { useCalendarUrlSync } from "./lib/useCalendarUrlSync";
import { useMatchFilterChain } from "./lib/useMatchFilterChain";
import { useMonthView } from "./lib/useMonthView";
import { usePhaseView } from "./lib/usePhaseView";
import { usePlacementGuards } from "./lib/usePlacementGuards";
import { usePlacementStream } from "./lib/placementStream";
import { useWeekView } from "./lib/useWeekView";
import { applyFbiToParams, decodeFbiParam } from "./lib/urlState";
import { isPlacedOnGrid, matchMinutesByCategory, warmupMinutesByCategory, weekendKeyOf } from "./lib/weekendGrid";
import { LeagueValidationBanner } from "./LeagueValidation";
import { MatchesFilterBar } from "./MatchesFilterBar";
import { ModuleVisitBanner } from "./ModuleVisitBanner";
import { MonthTable } from "./MonthTable";
import { PhaseTable } from "./PhaseTable";
import {
  useCategories,
  useCloseFbiCorrection,
  useCompetitions,
  useConflicts,
  useFbiCorrections,
  useFixtures,
  useLatestFbiIngestion,
  useLeagueWindows,
  useModuleVisit,
  usePlacementRun,
  usePlaceMatches,
  usePriorityTiers,
  useReopenFbiCorrection,
  useSportCategoryDurations,
  useSubmitFixture,
  useTeamMatchHabits,
  useVenueClosures,
  useVenueMatchWindows,
} from "./queries";
import { useMatchesStore } from "./store";
import { MATCHES_TEXTS } from "./texts";
import { MATCHES_EXPORT_TEXTS } from "./texts/export";
import { HiddenMatchesWeekNotice } from "./UnpairedVenueLabelsBanner";
import { WeekCounters } from "./WeekCounters";
import { GRID_CONTAINER_ID, PLACE_HEADING_ID, WeekWorkbench } from "./WeekWorkbench";

function byId<T extends { id: string }>(rows: T[] | undefined): Map<string, T> {
  return new Map((rows ?? []).map((row) => [row.id, row]));
}

/** Le résultat PERSISTÉ d'un run (partiel par défense) ramené à la forme attendue par
 * `placementToastMessage` — jamais de confiance aveugle au payload. */
function placeResultOf(result: PlacementRunResult | null | undefined): PlaceMatchesResult {
  return { placed: result?.placed ?? 0, skipped: result?.skipped ?? 0, unplaced: result?.unplaced ?? [], diagnostics: result?.diagnostics ?? [] };
}

/** Message affiché/annoncé tant qu'un run est en cours. À deux minutes, on invite à quitter la
 * page (l'e-mail de fin prendra le relais) — nom produit JAMAIS en littéral (product.ts). */
const PLACEMENT_RUNNING = "Placement automatique en cours…";
const PLACEMENT_SLOW = "Le placement automatique prend plus de temps que prévu. Vous pouvez quitter cette page : vous recevrez un e-mail à la fin.";
const PLACEMENT_FAILED_FALLBACK = "Le placement automatique a échoué. Réessayez.";
/** Délai avant le message « plus long que prévu » — aligné sur le seuil d'e-mail du worker (120 s). */
const SLOW_NOTICE_MS = 120_000;

/**
 * PR 3b — le **Calendrier**, l'écran unique du module matchs : il FUSIONNE l'ancienne
 * boucle « Semaine » (placer, échanger, saisir dans FBI) et l'ancien « Consulter »
 * (Semaine · Mois · Phase, lecture des placés/conflits). Le rail a disparu ; la
 * semaine porte une barre de trois compteurs (`WeekCounters`). Chaîne PURE reprise de
 * Consulter : `applyMatchFilter` (PR-1) → `applyKindFilter` → scope temporel →
 * `countByFamily` → `applyFamilyFilter`. Zéro règle métier nouvelle.
 */
export function CalendarPage() {
  const credits = useCredits();
  const placeCreditSuffix = null !== credits ? ` (${credits.remaining})` : "";
  const placeCreditsBlocked = null !== credits && !credits.canPlaceMatches;
  // P4-240 ④ — en offre Découverte (crédits bridés), le placement AUTOMATIQUE se fait
  // week-end par week-end : le bouton global est désactivé, seul « Placer ce week-end »
  // de la vue Semaine reste ouvert. `credits !== null` = régime restreint (le verdict est
  // SERVEUR — cf. `.claude/rules/frontend.md` : le front AFFICHE, il ne décide pas).
  const placeRestricted = null !== credits;

  const fixtures = useFixtures();
  const competitions = useCompetitions();
  const leagueWindows = useLeagueWindows();
  const conflicts = useConflicts();
  const teams = useTeams();
  const priorityTiers = usePriorityTiers();
  const venues = useVenues();
  const categories = useCategories();
  const categoryDurations = useSportCategoryDurations();
  const coaches = useCoaches();
  const matchWindows = useVenueMatchWindows();
  const venueClosures = useVenueClosures();
  // PR2 — les jours fériés de la saison de travail : un match posé un jour férié se juge sur la
  // ligne « Jours fériés » du gymnase (feed GET /api/public-holidays), jamais la fenêtre du jour.
  const workingSeason = useWorkingSeason();
  const publicHolidays = usePublicHolidays(workingSeason?.startDate ?? "", workingSeason?.endDate ?? "", null !== workingSeason);
  const habitsQuery = useTeamMatchHabits();
  const teamCoaches = useTeamCoaches();
  const coachPlayers = useCoachPlayers();
  const placeMatches = usePlaceMatches();
  const placementRun = usePlacementRun();
  const queryClient = useQueryClient();
  const submitFixture = useSubmitFixture();
  const moduleVisit = useModuleVisit();
  const { data: me } = useMe();
  const canManage = isManagementRole(me?.role);
  const freshness = useLatestFbiIngestion();
  const fbiCorrections = useFbiCorrections();
  const closeFbiCorrection = useCloseFbiCorrection();
  const reopenFbiCorrection = useReopenFbiCorrection();

  const [editFixture, setEditFixture] = useState<Fixture | null>(null);
  // Deep-link « FBI — à faire » (`fbi=1`, depuis le cockpit) : lu UNE fois au montage
  // depuis l'URL (l'adresse fait foi — l'état vit dans l'URL, pas posé après coup).
  const [fbiModalOpen, setFbiModalOpen] = useState(() => decodeFbiParam(new URLSearchParams(window.location.search)));
  const [ffbbDialogOpen, setFfbbDialogOpen] = useState(false);
  const [exportOpen, setExportOpen] = useState(false);
  const today = useTodayISO();

  const {
    selectedWeekend,
    setSelectedWeekend,
    setSelectedFixtureId,
    setUnplacedReasons,
    fixtureFormOpen,
    setFixtureFormOpen,
    filterMode,
    filterIds,
    setFilterMode,
    toggleFilterId,
    clearFilter,
    highlightedFixtureIds,
    setHighlightedFixtureIds,
    consultKinds,
    consultFamilies,
    consultTypicalWeek,
    consultAway,
    consultTemporality,
    consultMonth,
    consultPhaseId,
    setConsultKinds,
    setConsultAway,
    setConsultTemporality,
  } = useMatchesStore();

  // A5 — région live persistante : remplie après la levée des masques (« N matchs affichés »),
  // elle survit au retrait de l'indice « masqués » (qui disparaît dès que rien n'est masqué).
  const [revealLive, setRevealLive] = useState("");

  // ── Rail ASYNCHRONE du placement (ADR-0003) ─────────────────────────────────────
  // Le DERNIER run du club : lu au montage (un autre membre / un autre onglet voit aussi « en
  // cours »), relu à chaque bascule Mercure. Le GESTE reste gestionnaire, l'ÉTAT est pour tous.
  const run = placementRun.data?.run ?? null;
  const runInFlight = null !== run && ("PENDING" === run.status || "RUNNING" === run.status);
  // Flux Mercure tenu ouvert tant qu'un run est en vol ; sa bascule terminale invalide le GET
  // (relecture) et les rencontres. Repli relecture (reconnexion / retour sur l'onglet) ci-dessous.
  usePlacementStream(runInFlight);
  // Le bouton se bloque pendant la requête ET tant qu'un run du club est ouvert.
  const placeBusy = placeMatches.isPending || runInFlight;

  // À deux minutes de run encore ouvert : on invite à quitter la page (annonce polie, une fois).
  // Le reset vit dans le CLEANUP (fin du run / démontage), jamais en synchrone dans le corps.
  const [slowNotice, setSlowNotice] = useState(false);
  useEffect(() => {
    if (!runInFlight) {
      return;
    }
    const timer = setTimeout(() => setSlowNotice(true), SLOW_NOTICE_MS);
    return () => {
      clearTimeout(timer);
      setSlowNotice(false);
    };
  }, [runInFlight]);

  // Repli de relecture SANS polling permanent : au retour sur l'onglet (ou à la reconnexion), si
  // un run est en vol, on relit le GET — un événement Mercure a pu être manqué pendant l'absence.
  useEffect(() => {
    if (!runInFlight) {
      return;
    }
    const refetch = (): void => void placementRun.refetch();
    window.addEventListener("focus", refetch);
    window.addEventListener("online", refetch);
    return () => {
      window.removeEventListener("focus", refetch);
      window.removeEventListener("online", refetch);
    };
  }, [runInFlight, placementRun]);

  // Fin d'un run : afficher le résultat (placés/non placés) comme avant, et — SI on regardait ce
  // run partir en vol — toaster une fois et rafraîchir le calendrier. Un run déjà terminé AU
  // MONTAGE (session précédente) restaure l'affichage des raisons sans toaster.
  const watchedRunId = useRef<string | null>(null);
  const displayedRunId = useRef<string | null>(null);
  useEffect(() => {
    if (null === run) {
      return;
    }
    if ("PENDING" === run.status || "RUNNING" === run.status) {
      watchedRunId.current = run.id;
      return;
    }
    // Terminal. Restaure l'affichage des raisons de non-placement UNE fois par run (jamais à
    // chaque refetch de semaine, qui purgerait/réécrirait inutilement).
    if ("COMPLETED" === run.status && displayedRunId.current !== run.id) {
      displayedRunId.current = run.id;
      setUnplacedReasons(new Map((run.result?.unplaced ?? []).map((u) => [u.matchId, u.message])));
    }
    if (watchedRunId.current === run.id) {
      watchedRunId.current = null;
      if ("COMPLETED" === run.status) {
        toast.success(placementToastMessage(placeResultOf(run.result)));
      } else {
        toast.error(run.result?.error ?? PLACEMENT_FAILED_FALLBACK);
      }
      void queryClient.invalidateQueries({ queryKey: ["fixtures"] });
    }
  }, [run, setUnplacedReasons, queryClient]);

  const teamsMap = useMemo<Map<string, Team>>(() => byId(teams.data), [teams.data]);
  const venuesMap = useMemo<Map<string, Venue>>(() => byId(venues.data), [venues.data]);
  const categoriesMap = useMemo<Map<string, Category>>(() => byId(categories.data), [categories.data]);
  const competitionsMap = useMemo<Map<string, Competition>>(() => byId(competitions.data), [competitions.data]);
  const coachesMap = useMemo<Map<string, Coach>>(() => byId(coaches.data), [coaches.data]);
  const matchDurations = useMemo(() => matchMinutesByCategory(categoryDurations.data ?? []), [categoryDurations.data]);
  const warmupDurations = useMemo(() => warmupMinutesByCategory(categoryDurations.data ?? []), [categoryDurations.data]);

  const allFixtures = useMemo<Fixture[]>(() => fixtures.data ?? [], [fixtures.data]);
  const openCorrections = useMemo(() => fbiCorrections.data ?? [], [fbiCorrections.data]);
  // « FBI à faire » GLOBAL (toutes semaines) : domiciles PLACED suivis par la fédération (à saisir,
  // même liste que `FbiEntryList`) + entrées ouvertes du registre (à corriger). Calculé ici — la page
  // charge déjà les fixtures.
  const fbiTodoCount = useMemo(
    () => allFixtures.filter((f) => "HOME" === f.homeAway && false !== f.fbiTracked && "PLACED" === f.status).length + openCorrections.length,
    [allFixtures, openCorrections],
  );
  const windows = useMemo(() => leagueWindows.data?.items ?? [], [leagueWindows.data]);
  const resolvedTeamWindows = useMemo(() => leagueWindows.data?.resolvedTeamWindows ?? {}, [leagueWindows.data]);
  const habits = useMemo(() => habitsQuery.data ?? [], [habitsQuery.data]);
  const allConflicts = useMemo<Conflict[]>(() => conflicts.data?.conflicts ?? [], [conflicts.data]);

  // PR2 — adaptateur : la lecture ne porte que les DATES `Y-m-d` fériées (feed public-holidays),
  // pas les libellés. `data` undefined tant que la lecture n'a rien → readState la classe loading/failed.
  const holidaysRead = useMemo(
    () => ({ data: publicHolidays.data?.items.map((h) => h.date), isError: publicHolidays.isError, refetch: publicHolidays.refetch }),
    [publicHolidays.data, publicHolidays.isError, publicHolidays.refetch],
  );

  // D2 — les cinq lectures du club qui GARDENT le geste de placement (accès match,
  // indisponibilités, fermetures du calendrier, enveloppe ligue, jours fériés — PR2),
  // suspendues tant qu'elles ne sont pas prêtes.
  const placementGuards = usePlacementGuards(matchWindows, venueClosures, leagueWindows, holidaysRead);

  // Chaîne de filtrage : PR-1 (équipe/coach/gymnase) → types → « Extérieurs ».
  const { filtered, coachTeamRoles, filterActive, filterLabel, effectiveKinds, effectiveFamilies, kindResult, visibleFixtures } = useMatchFilterChain(
    filterMode,
    filterIds,
    allFixtures,
    allConflicts,
    teamCoaches,
    coachPlayers,
    coachesMap,
    venuesMap,
    teamsMap,
    competitionsMap,
    consultKinds,
    consultFamilies,
    consultAway,
  );
  const kindFixtures = kindResult.fixtures;
  const kindConflicts = kindResult.conflicts;

  const isWeek = "semaine" === consultTemporality;
  const isMonth = "mois" === consultTemporality;
  const isPhase = "phase" === consultTemporality;

  // Domiciles placés hors enveloppe ligue, ou coupes hors horaires (surface de travail de la grille).
  const outOfEnvelope = useMemo<Set<string>>(() => {
    const set = new Set<string>();
    for (const fixture of allFixtures) {
      if (!isPlacedOnGrid(fixture) || null === fixture.kickoffTime || isFriendlyFixture(fixture)) {
        continue;
      }
      const envelope = resolveEnvelope(fixture, resolvedTeamWindows, windows, placementGuards.holidays);
      if (envelope.mapped && !isInEnvelope(envelope, fixture.kickoffTime)) {
        set.add(fixture.id);
      }
    }
    return set;
  }, [allFixtures, resolvedTeamWindows, windows, placementGuards.holidays]);

  // ── Temporalité SEMAINE ────────────────────────────────────────────────────────
  const { weekends, activeWeekend, weekendIndex, weekendFixtures, weekConflicts, weekFamilyCounts, radarConflicts, weekCounts, weekHiddenBreakdown } = useWeekView(
    visibleFixtures,
    selectedWeekend,
    kindFixtures,
    kindConflicts,
    effectiveFamilies,
    filtered,
    effectiveKinds,
    consultAway,
    competitionsMap,
  );

  // ── Temporalité MOIS ───────────────────────────────────────────────────────────
  const { months, activeMonth, monthConflicts, monthFamilyCounts, monthCbf, monthGroups, monthIndex } = useMonthView(visibleFixtures, consultMonth, kindConflicts, effectiveFamilies);

  // ── Temporalité PHASE ──────────────────────────────────────────────────────────
  const { phases, activePhaseId, phaseConflicts, phaseFamilyCounts, phaseCbf, phaseGroups, activePhaseCompetition, completeness } = usePhaseView(
    competitions,
    teams,
    consultPhaseId,
    kindFixtures,
    visibleFixtures,
    kindConflicts,
    effectiveFamilies,
    competitionsMap,
  );

  // Chips familles : présentes sur la temporalité affichée, compteur AVANT le filtre familles.
  const familyCounts = isWeek ? weekFamilyCounts : isMonth ? monthFamilyCounts : phaseFamilyCounts;
  const scopedConflicts = isWeek ? weekConflicts : isMonth ? monthConflicts : phaseConflicts;
  const present = useMemo(() => familiesPresent(scopedConflicts), [scopedConflicts]);
  const familyChips = CONFLICT_FAMILIES.filter((family) => present.has(family));

  const newConflictFingerprints = useMemo<Set<string>>(() => new Set(moduleVisit.data?.newConflictFingerprints ?? []), [moduleVisit.data]);
  const dateless = useMemo(() => datelessConflicts(kindConflicts), [kindConflicts]);
  const latestDeposit = freshness.data?.latest ?? null;
  const depositReminder =
    null === latestDeposit ? "Aucun dépôt FBI cette saison" : `Dernier dépôt FBI ${relativeDepositLabel(depositDaysAgo(latestDeposit.depositedAt, todayISO()))}`;

  // La page GARDE son propre `useSearchParams` pour les gestes `fbi=` (ouvrir/fermer la liste
  // « FBI — à faire ») ; le seed + la re-synchro de l'URL vivent dans `useCalendarUrlSync`.
  const [searchParams, setSearchParams] = useSearchParams();
  // Le geste « aller à cette rencontre » après rendu : focalise la cellule de la grille
  // week-end (`[data-fixture-id]`, la sélection porte déjà l'anneau `ring-accent`), sinon
  // le `<h2>` « À placer » (repli d'un extérieur sans cellule propre). Partagé par le clic
  // de table (Mois/Phase) et le deep-link `match=` du seed. `useCallback` : stable, sûr en
  // dépendance d'effet. Déclaré AVANT le seed — un `const` postérieur serait en zone morte
  // au moment où le tableau de dépendances est évalué.
  const focusFixtureCell = useCallback((fixtureId: string): void => {
    requestAnimationFrame(() => {
      const cell = document.querySelector<HTMLElement>(`[data-fixture-id="${fixtureId}"]`);
      if (null !== cell) {
        cell.focus();
        // `scrollIntoView` n'existe pas sous jsdom (aucun moteur de layout) — appel gardé.
        cell.scrollIntoView?.({ block: "nearest" });
        return;
      }
      document.getElementById(PLACE_HEADING_ID)?.focus();
    });
  }, []);
  // Deep-link fusionné : SEED depuis l'URL (filtre PR-1 + filtres Consulter + semaine) puis
  // re-synchro de l'URL depuis le store. Le hook lit lui-même `useMatchesStore`/`useSearchParams`.
  useCalendarUrlSync(teams.data, coaches.data, venues.data, fixtures.data, competitionsMap, focusFixtureCell);

  // Ouvrir/fermer la liste « FBI — à faire » synchronise le param `fbi` (l'URL fait foi).
  const openFbiModal = (): void => {
    setFbiModalOpen(true);
    setSearchParams(applyFbiToParams(searchParams, true), { replace: true });
  };
  const closeFbiModal = (): void => {
    setFbiModalOpen(false);
    setSearchParams(applyFbiToParams(searchParams, false), { replace: true });
  };

  // Maison UNIQUE du placement automatique (P4-240 ④) : le bouton GLOBAL (`runPlacement()`,
  // tout le club) et le bouton « Placer ce week-end » de la vue Semaine (`runPlacement({from,
  // to})`, la semaine affichée) lancent LE MÊME rail — même rafraîchissement, même toast.
  const runPlacement = (window?: { from: string; to: string }): void => {
    placeMatches.mutate(window, {
      onSuccess: (response) => {
        if (response.accepted) {
          // Le run est enfilé : la relecture du GET (invalidée par la mutation) fait passer
          // l'écran en « en cours » ; la fin (résultat + toast) arrivera par Mercure.
          return;
        }
        // 200 « aucun match à placer » : rien n'a été enfilé, on le dit comme avant.
        setUnplacedReasons(new Map(response.result.unplaced.map((u) => [u.matchId, u.message])));
        toast.success(response.result.message ?? placementToastMessage(response.result));
      },
    });
  };

  // « à placer » : ramène la liste dans le champ et lui donne le focus (le `<h2>`).
  const scrollToPlace = (): void => {
    const heading = document.getElementById(PLACE_HEADING_ID);
    // `scrollIntoView` n'existe pas sous jsdom (aucun moteur de layout) — appel gardé.
    heading?.scrollIntoView?.({ block: "nearest" });
    heading?.focus();
  };

  // Cliquer une ligne de table (Mois/Phase) bascule en Semaine, pose la semaine, et,
  // pour un domicile, ouvre le panneau ; après rendu, focalise la cellule (ou le `<h2>`).
  const onSelectFromTable = (fixtureId: string): void => {
    const fixture = allFixtures.find((f) => f.id === fixtureId);
    if (undefined === fixture) {
      return;
    }
    setConsultTemporality("semaine");
    setSelectedWeekend(weekendKeyOf(fixture.matchDate));
    setSelectedFixtureId(fixture.id);
    focusFixtureCell(fixture.id);
  };

  // A5 — lève SEULEMENT les masques qui cachent quelque chose sur la semaine affichée :
  // l'interrupteur Extérieurs si des extérieurs sont masqués, et coche les types concernés ;
  // puis rend le focus à la grille et remplit la région live.
  const revealHiddenWeek = (): void => {
    if (weekHiddenBreakdown.away > 0) {
      setConsultAway(true);
    }
    const hiddenKinds = KINDS.filter((k) => (weekHiddenBreakdown.byKind.get(k) ?? 0) > 0);
    if (hiddenKinds.length > 0) {
      setConsultKinds(normalizeKinds([...effectiveKinds, ...hiddenKinds]));
    }
    const total = weekHiddenBreakdown.total;
    setRevealLive(`${total} match${total > 1 ? "s" : ""} affiché${total > 1 ? "s" : ""}`);
    requestAnimationFrame(() => document.getElementById(GRID_CONTAINER_ID)?.focus());
  };

  // Correctif 2 — le conflit FOCALISÉ (surbrillance des deux rencontres) : retrouvé depuis les
  // `fixtureId` surlignés (portés par l'URL `conflit=`, seedés dans le store) → alimente le bandeau.
  const focusedConflict = useMemo(() => findFocusedConflict(allConflicts, highlightedFixtureIds), [allConflicts, highlightedFixtureIds]);

  // « Voir » (radar) : focalise CE conflit SUR PLACE — filtre coach + surbrillance des deux
  // rencontres, et lève les masques (extérieurs / types) qui cacheraient une cellule visée. Ne
  // SÉLECTIONNE rien (le panneau reste fermé). L'URL se re-synchronise depuis le store.
  const focusConflict = (conflict: Conflict): void => {
    const ids = conflictFixtureIds(conflict);
    setHighlightedFixtureIds(ids);
    if (undefined !== conflict.coachId) {
      setFilterMode("coach");
      toggleFilterId(conflict.coachId);
    }
    const fixtures = allFixtures.filter((f) => ids.includes(f.id));
    const plan = revealPlan(fixtures, consultKinds ?? DEFAULT_KINDS, competitionsMap);
    if (plan.away) {
      setConsultAway(true);
    }
    if (plan.kinds.length > 0) {
      setConsultKinds(normalizeKinds([...(consultKinds ?? DEFAULT_KINDS), ...plan.kinds]));
    }
  };

  // « Quitter le focus » : retire le filtre coach + la surbrillance (la re-synchro nettoie l'URL).
  const quitFocus = (): void => {
    setHighlightedFixtureIds([]);
    setFilterMode("equipe");
  };

  // Correctif 6 — « Voir la semaine » depuis le panneau d'un conflit d'une temporalité Mois/Phase :
  // bascule en Semaine, pose le week-end du conflit, puis FOCALISE (réutilise `focusConflict`, la
  // même logique que le radar). Aucune duplication d'URL : le focus vit dans le store, la re-synchro
  // du Calendrier le repousse dans l'adresse (`vue=coach&filtre=…&conflit=…&semaine=…`).
  const focusConflictFromTable = (conflict: Conflict): void => {
    const date = dateOf(conflict);
    if (null !== date) {
      setSelectedWeekend(weekendKeyOf(date));
    }
    setConsultTemporality("semaine");
    focusConflict(conflict);
  };

  // Trois lectures fondatrices (doctrine `readState`).
  if (readLoading(fixtures) || readLoading(teams) || readLoading(venues)) {
    return <FullPageSpinner />;
  }
  if (readFailed(fixtures) || readFailed(teams) || readFailed(venues)) {
    return (
      <div className="flex flex-col gap-4">
        <LoadErrorHint
          onRetry={() => {
            void fixtures.refetch();
            void teams.refetch();
            void venues.refetch();
          }}
        />
      </div>
    );
  }

  // FRT-40 — sans la liste des compétitions, le formulaire ne propose que « Amicaux » : un match
  // créé là serait AMICAL par défaut à l'insu du gestionnaire. On ne vide pas l'écran (les trois
  // lectures fondatrices ont réussi) mais on DÉSACTIVE la création et on le dit. Le serveur reste
  // seul juge du type réel.
  const competitionsFailed = readFailed(competitions);

  // La fenêtre d'export s'ouvre sur ce que le gestionnaire regarde.
  const phaseTeamId = undefined !== activePhaseCompetition ? engagementsOf(activePhaseCompetition)[0]?.teamId : undefined;
  const exportDefaults = defaultExportRange({
    temporality: consultTemporality,
    activeWeekend,
    activeMonth,
    phase: isPhase && undefined !== activePhaseCompetition && undefined !== phaseTeamId ? { teamId: phaseTeamId, ...phaseDateBounds(allFixtures, activePhaseCompetition.id) } : null,
    filterTeamId: "equipe" === filterMode && 1 === filterIds.length ? filterIds[0] : null,
    today,
  });

  return (
    <div className="flex flex-col gap-4">
      {/* A5 — annonce sr-only : vide au montage, remplie après la levée des masques. */}
      <p className="sr-only" aria-live="polite">
        {revealLive}
      </p>
      {/* (c) — barre d'actions : retour discret · Nouveau match · Placer auto (SEUL bouton primaire).
          « Signaler » a quitté cette barre : il vit désormais UNE fois dans l'en-tête du module
          (MatchesLayout), visible sur tous les onglets. */}
      <div className="flex flex-col items-end gap-1">
        <div className="flex flex-wrap items-center justify-end gap-2">
          {/* Comme l'export du planning : tout membre exporte, ce n'est pas un geste de gestion. */}
          <Button variant="outline" size="sm" onClick={() => setExportOpen(true)}>
            <Download className="size-4" aria-hidden="true" />
            {MATCHES_EXPORT_TEXTS.exportButton}
          </Button>
          {/* Décision fondateur 2026-10-04 : tout le monde VOIT l'écran des matchs, seul le
              gestionnaire peut AGIR. Tous les boutons d'action (création, placement, édition,
              suppression, import, saisie FBI, appariement FFBB) sont donc gardés par `canManage`
              — le backend reste seul juge (403 via `ManagementAccessGuard`), `canManage` évite
              d'offrir un geste voué au refus. */}
          {canManage ? (
            <Button
              variant="outline"
              size="sm"
              disabled={competitionsFailed}
              disabledReason={competitionsFailed ? "Compétitions indisponibles — réessayez avant de créer un match." : undefined}
              onClick={() => setFixtureFormOpen(true)}
            >
              <Plus className="size-4" />
              Nouveau match
            </Button>
          ) : null}
          {/* Le GESTE de placement est réservé au gestionnaire ; l'ÉTAT « en cours » (ci-dessous)
              reste visible par tous. */}
          {canManage ? (
            <Button size="sm" disabled={placeBusy || placeRestricted || placeCreditsBlocked} onClick={() => runPlacement()}>
              <Wand2 className="size-4" />
              {/* Tant qu'un run tourne, le bouton reste « Placer automatiquement » mais DÉSACTIVÉ —
                  l'avancement est porté par le bandeau « en cours » ci-dessous, pas par le libellé.
                  Seul le bref POST (`isPending`) affiche « Placement… ». */}
              {placeMatches.isPending ? "Placement…" : `Placer automatiquement${placeCreditSuffix}`}
            </Button>
          ) : null}
        </div>
        {/* Découverte : le placement global est fermé, on renvoie vers « Placer ce week-end ». */}
        {canManage && placeRestricted ? (
          <p className="text-sm text-muted-foreground">En offre Découverte, placez week-end par week-end depuis la vue Semaine.</p>
        ) : null}
      </div>

      {/* État du placement ASYNCHRONE, visible par TOUS les membres (un autre onglet / un autre
          membre voit aussi « en cours »). À 2 min, le message invite à quitter la page : role=status
          (poli) l'annonce une fois au changement de texte, pas en boucle. */}
      {runInFlight ? <NoticeBanner tone="accent" role="status" message={slowNotice ? PLACEMENT_SLOW : PLACEMENT_RUNNING} /> : null}
      {null !== run && "FAILED" === run.status ? <NoticeBanner tone="destructive" role="alert" message={run.result?.error ?? PLACEMENT_FAILED_FALLBACK} /> : null}

      <ExportMatchesDialog open={exportOpen} onClose={() => setExportOpen(false)} teams={teams.data ?? []} tiers={priorityTiers.data ?? []} defaults={exportDefaults} />

      {/* Filtre PR-1 partagé (équipe/coach/gymnase). */}
      <MatchesFilterBar
        mode={filterMode}
        selected={filterIds}
        teams={teams.data ?? []}
        coaches={coaches.data ?? []}
        venues={venues.data ?? []}
        tiers={priorityTiers.data ?? []}
        onModeChange={setFilterMode}
        onToggle={toggleFilterId}
        onClear={clearFilter}
      />

      {/* Chips (type + familles) · contrôle segmenté · navigateur · rappel de fraîcheur. */}
      <CalendarControls
        familyChips={familyChips}
        familyCounts={familyCounts}
        weekends={weekends}
        activeWeekend={activeWeekend}
        weekendIndex={weekendIndex}
        months={months}
        activeMonth={activeMonth}
        monthIndex={monthIndex}
        phases={phases}
        activePhaseId={activePhaseId}
        completeness={completeness}
        depositReminder={depositReminder}
      />

      {/* Le gardien : ce qui a bougé depuis la dernière visite. */}
      <ModuleVisitBanner delta={moduleVisit.data} />

      {/* « Validé ligue » en lot : rattrapage des championnats commencés (gestionnaire seul). */}
      {canManage ? <LeagueValidationBanner /> : null}

      {/* FRT-40 — compétitions illisibles : la création est désactivée (le formulaire ne
          proposerait que « Amicaux »), on l'explique et on offre de réessayer. */}
      {competitionsFailed ? (
        <NoticeBanner tone="destructive" role="alert">
          <div className="flex flex-wrap items-center gap-2">
            <span>{MATCHES_TEXTS.competitionsLoadError}</span>
            <Button type="button" variant="ghost" size="sm" onClick={() => void competitions.refetch()}>
              Réessayer
            </Button>
          </div>
        </NoticeBanner>
      ) : null}

      {/* Conflits SANS date (compétition incomplète…) → renvoi vers l'onglet Conflits. */}
      {dateless.length > 0 ? (
        <Link
          to="/matchs/conflits"
          className="flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground transition-colors hover:bg-muted"
        >
          <Info className="size-4 shrink-0" aria-hidden="true" />
          {dateless.length} conflit{dateless.length > 1 ? "s" : ""} hors semaine (compétition incomplète…) — voir dans Conflits
          <ArrowRight className="size-3.5 shrink-0" aria-hidden="true" />
        </Link>
      ) : null}

      {/* ── Le corps, selon la temporalité ─────────────────────────────────────── */}
      {isWeek ? (
        <>
          <WeekCounters unplaced={weekCounts.unplaced} conflicts={weekCounts.conflicts} fbiTodo={fbiTodoCount} onScrollToPlace={scrollToPlace} onOpenFbi={openFbiModal} />
          {null === activeWeekend ? (
            <div className="flex flex-col items-start gap-3">
              <EmptyState icon={Upload} title="Aucun match importé" description="Importez vos rencontres FBI pour commencer la saison." />
              {filterActive || !canManage ? null : (
                <Button variant="outline" size="sm" asChild>
                  <Link to="/matchs/importer">
                    <Upload className="size-4" />
                    Importer des rencontres
                  </Link>
                </Button>
              )}
            </div>
          ) : 0 === weekendFixtures.length ? (
            <div className="flex flex-col gap-2">
              <EmptyState
                icon={CalendarX2}
                title={filterActive ? `Aucun match pour ${filterLabel} cette semaine` : "Aucun match cette semaine"}
                description={
                  weekHiddenBreakdown.total > 0
                    ? "Aucune rencontre avec les filtres actuels."
                    : "Aucune rencontre sur la semaine affichée. Changez de semaine ou ajustez le filtre."
                }
              />
              <HiddenMatchesWeekNotice breakdown={weekHiddenBreakdown} onReveal={revealHiddenWeek} />
            </div>
          ) : (
            <WeekWorkbench
              activeWeekend={activeWeekend}
              weekendFixtures={weekendFixtures}
              filteredFixtures={kindFixtures}
              allFixtures={allFixtures}
              radarConflicts={radarConflicts}
              radarLoaded={undefined !== conflicts.data}
              seasonPlanChosen={conflicts.data?.seasonPlanChosen}
              conflictsError={conflicts.isError}
              teamsMap={teamsMap}
              venuesMap={venuesMap}
              categoriesMap={categoriesMap}
              coachesMap={coachesMap}
              venues={venues.data ?? []}
              guards={placementGuards}
              allConflicts={allConflicts}
              habits={habits}
              coachRoles={coachTeamRoles}
              resolvedTeamWindows={resolvedTeamWindows}
              windows={windows}
              outOfEnvelope={outOfEnvelope}
              matchDurations={matchDurations}
              warmupDurations={warmupDurations}
              newFingerprints={newConflictFingerprints}
              showGhosts={consultTypicalWeek}
              hiddenBreakdown={weekHiddenBreakdown}
              onRevealHidden={revealHiddenWeek}
              onEditFixture={setEditFixture}
              focusedConflict={focusedConflict}
              onFocusConflict={focusConflict}
              onQuitFocus={quitFocus}
              onPlaceWeekend={runPlacement}
              placePending={placeBusy}
              placeCreditsBlocked={placeCreditsBlocked}
              placeCreditSuffix={placeCreditSuffix}
              canManage={canManage}
            />
          )}
        </>
      ) : null}

      {isMonth ? (
        <MonthTable
          activeMonth={activeMonth}
          monthLabel={null === activeMonth ? "" : monthLabel(activeMonth)}
          groups={monthGroups}
          teams={teamsMap}
          venues={venuesMap}
          coaches={coachesMap}
          conflictsByFixture={monthCbf}
          coachRoles={coachTeamRoles}
          filterActive={filterActive}
          onSelectFixture={onSelectFromTable}
          onFocusConflict={focusConflictFromTable}
        />
      ) : null}

      {isPhase ? (
        <PhaseTable
          phaseCount={phases.length}
          groups={phaseGroups}
          competition={activePhaseCompetition}
          teams={teamsMap}
          venues={venuesMap}
          coaches={coachesMap}
          conflictsByFixture={phaseCbf}
          coachRoles={coachTeamRoles}
          onSelectFixture={onSelectFromTable}
          onFocusConflict={focusConflictFromTable}
          onOpenFfbb={canManage ? () => setFfbbDialogOpen(true) : undefined}
        />
      ) : null}

      {fixtureFormOpen ? <FixtureFormDialog teams={teams.data ?? []} tiers={priorityTiers.data ?? []} competitions={competitions.data ?? []} onClose={() => setFixtureFormOpen(false)} /> : null}
      {null !== editFixture ? (
        <FixtureFormDialog teams={teams.data ?? []} tiers={priorityTiers.data ?? []} competitions={competitions.data ?? []} fixture={editFixture} onClose={() => setEditFixture(null)} />
      ) : null}
      {ffbbDialogOpen ? <FfbbEngagementsDialog teams={teams.data ?? []} tiers={priorityTiers.data ?? []} onClose={() => setFfbbDialogOpen(false)} /> : null}
      {fbiModalOpen ? (
        <Modal
          label="FBI — à faire"
          title="FBI — à faire"
          size="lg"
          onClose={closeFbiModal}
          footer={
            <Button variant="outline" size="sm" onClick={closeFbiModal}>
              Fermer
            </Button>
          }
        >
          <p className="mb-3 text-sm text-muted-foreground">Tout ce qui reste à reporter dans FBI, toutes semaines, par date de match.</p>
          <FbiEntryList
            fixtures={allFixtures}
            corrections={openCorrections}
            teams={teamsMap}
            venues={venuesMap}
            competitions={competitionsMap}
            today={todayISO()}
            canManage={canManage}
            busy={submitFixture.isPending || closeFbiCorrection.isPending || reopenFbiCorrection.isPending}
            onSubmit={(fixture) => submitFixture.mutate(fixture, { onSuccess: () => toast.success("Match marqué saisi dans FBI") })}
            onCorrected={(entries) => {
              for (const entry of entries) {
                closeFbiCorrection.mutate(entry.id);
              }
              toast.success("Correction marquée faite dans FBI");
            }}
            onUndoCorrected={(entries) => {
              for (const entry of entries) {
                reopenFbiCorrection.mutate(entry.id);
              }
            }}
          />
        </Modal>
      ) : null}
    </div>
  );
}
