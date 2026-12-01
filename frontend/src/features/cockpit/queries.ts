import { useMutation, useQueries, useQuery, useQueryClient } from "@tanstack/react-query";
import { useEffect, useState } from "react";
import { HTTPError } from "ky";

import { createConstraint } from "@/features/wizard/api";
import { errorMessage } from "@/shared/lib/errorMessage";
import { toast } from "@/shared/stores/toastStore";

import * as cockpitApi from "./api";
import type { CalendarEntry, CreateClosurePayload, CreateCutoffPayload, CreateEventPayload } from "./api";
import { asWindowAlreadyPlanned, ClosurePinsPreviewRequiredError, PreviewTokenStaleError, WindowAlreadyPlannedError } from "./api";
import { frDateShort, segmentWeekCount, type WeekSegment } from "./lib/date";
import { COCKPIT_TEXTS } from "./texts";

/**
 * ADR-0002 inv. 4 (P2-38 PR3) — LE HOOK POSSÈDE SON FEEDBACK (patron `ownSlotEditFeedback`,
 * planning/queries). Le filet global `MutationCache.onError` (queryClient) ne toaste QUE les
 * mutations SANS onError de NIVEAU HOOK — un onError `mutate()` ne le désarme pas. Sans ce
 * onError-ci, un refus « une seule planification par fenêtre » tomberait dans le filet et
 * deviendrait « Problème de connexion » (mensonger). Ici on TAIT le refus (le dialogue l'affiche
 * comme une proposition) et on ne parle que d'un vrai échec transport — remplaçant le filet,
 * jamais le doublant.
 */
function ownWindowConflictFeedback(error: unknown): void {
  if (error instanceof WindowAlreadyPlannedError || error instanceof PreviewTokenStaleError || error instanceof ClosurePinsPreviewRequiredError) {
    // Le dialogue du geste affiche ces deux refus lui-même (WindowAlreadyPlannedNotice pour le
    // chevauchement ; NoticeBanner + ré-aperçu pour le jeton périmé, D3 v2) — jamais un toast.
    return;
  }
  void errorMessage(error).then((message) => toast.error(message));
}

export function useCalendarEntries(from: string, to: string, enabled = true) {
  return useQuery({
    queryKey: ["calendar-entries", from, to],
    queryFn: () => cockpitApi.getCalendarEntries(from, to),
    enabled,
    staleTime: 30_000,
  });
}

export function useCalendarEntry(id: string | null) {
  return useQuery({
    // Under the "calendar-entries" prefix so the shared invalidation (creation,
    // overlay generation, reopen) also refreshes the detail — a singular key
    // kept a stale plan pointer (chosenScheduleId) for 30s after validating.
    queryKey: ["calendar-entries", "detail", id],
    queryFn: () => cockpitApi.getCalendarEntry(id as string),
    enabled: null !== id,
    staleTime: 30_000,
    // A 404 means the entry was deleted — the wizard exits period mode cleanly
    // (WizardPage effect) instead of the global net toasting a raw error.
    meta: { silent404: true },
  });
}

/**
 * Le plan d'une période (ADR-0002 lot C). Il naît avec le geste « ajuster cette
 * période », donc il est là dès que l'entrée existe — inutile d'attendre une
 * génération. Porte les réglages de la période (inv. 5) ; la pré-sélection de ses
 * équipes naît avec lui, côté serveur (lot 4, PR 3a).
 */
export function useSchedulePlanForEntry(calendarEntryId: string | null) {
  return useQuery({
    queryKey: ["calendar-entries", "plan", calendarEntryId],
    queryFn: () => cockpitApi.getSchedulePlanForEntry(calendarEntryId as string),
    enabled: null !== calendarEntryId,
    staleTime: 30_000,
  });
}

/**
 * Tous les plans de la saison — le radar y lit, PAR PÉRIODE, la « version active »
 * (chosenScheduleId, ADR-0002 lot D-b). Sous le préfixe "calendar-entries" pour que
 * l'invalidation partagée (génération d'overlay, validation, reopen) le rafraîchisse.
 */
export function useSchedulePlans() {
  return useQuery({
    queryKey: ["calendar-entries", "plans"],
    queryFn: () => cockpitApi.getAllSchedulePlans(),
    staleTime: 30_000,
  });
}

/**
 * « J'ai vu » sur l'alerte d'un planning de période (radar) : la vue vaut pour tout le club. Les
 * plans (préfixe "calendar-entries") sont périmés au succès — la carte quitte le radar sans recharger.
 */
export function useMarkPlanAlertSeen() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ planId, kind }: { planId: string; kind: cockpitApi.PlanAlertKind }) => cockpitApi.markPlanAlertSeen(planId, kind),
    onSuccess: () => invalidateEntries(queryClient),
  });
}

/**
 * « J'ai vu » sur « La structure du club a changé : ce planning est à revoir. » (bandeau de `/planning`, carte de
 * l'accueil) : la vue vaut pour tout le club. Les plans servis (`["calendar-entries", "plans"]`) sont périmés au succès.
 */
export function useMarkStructureSeen() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (planId: string) => cockpitApi.markStructureSeen(planId),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: ["calendar-entries", "plans"] }),
  });
}

/**
 * L'ANCRE des réglages d'une période, et son état — ADR-0002 inv. 5 (lots C2-C3).
 *
 * À utiliser PARTOUT plutôt que `useSchedulePlanForEntry(x).data?.id ?? null`. Cet idiome
 * nu a produit deux bugs en deux rounds de review, et toujours le même : il écrase
 * « le plan n'est pas encore résolu » et « mode socle » dans le même `null`.
 *
 * Or, côté écran, `null` désigne le planning de saison (l'API reçoit alors son identifiant réel). Écrire pendant la
 * fenêtre de chargement pose donc le réglage SUR LE PLANNING DE SAISON DU CLUB : le gymnase prêté pour une semaine de
 * vacances devient un créneau permanent, nourrit toutes les générations de la saison, et
 * se transmet à N+1. Aucune erreur, aucun signal.
 *
 * **UNION DISCRIMINÉE, PAS UN DRAPEAU** (P4-20). Un booléen `ready` recouvrait trois
 * situations (ça charge / ça a échoué / pas de plan) et se laissait oublier : quatre fois
 * en quatre revues, dont une en tentant de corriger la ligne par un `isError` ajouté au
 * tuple — même contrat facultatif, même oubli. Ici l'appelant doit NOMMER le cas :
 *
 *  - `loading` — la réponse n'est pas encore là ;
 *  - `failed`  — le GET a échoué ; `retry` relance ;
 *  - `absent`  — le GET a RÉUSSI et cette période n'a aucun plan (jamais adaptée), ou aucune période n'est nommée
 *                (`calendarEntryId` null : hors mode période, ou mode période sans entrée) ;
 *  - `period`  — l'ancre est certaine.
 *
 * `absent` est distinct de `loading` À DESSEIN : les confondre rendait un spinner
 * ÉTERNEL sur une période sans plan (une semaine-enfant dont la ligne manque, une
 * entrée rouverte depuis un cache périmé) — le cul-de-sac même que la ligne visait.
 * Une attente qui ne finit jamais est un bug, pas un état.
 *
 * **Écrire n'est licite que sur `period`** — cf. `anchorIsWritable`. Hors mode période, l'écran travaille le planning
 * de saison : il ne lit pas cette ancre (lot 6, PR 8c : l'API reçoit l'identifiant réel du planning de saison).
 * Lire est sans risque (la requête est désactivée), mais l'écran doit alors dire LEQUEL
 * des deux : une liste vide affirmerait « aucun réglage » et pousserait le gestionnaire à
 * re-saisir… donc à déclencher l'écriture corrompue. Les écrans passent par
 * `PeriodAnchorGate`, qui ne livre le `planId` qu'après avoir traité `loading` et `failed`.
 */
export type PeriodAnchor =
  | { state: "loading"; planId: null }
  | { state: "failed"; planId: null; retry: () => void }
  | { state: "absent"; planId: null }
  | { state: "period"; planId: string };

export function usePeriodAnchor(calendarEntryId: string | null): PeriodAnchor {
  const { data, isSuccess, isFetching, isError, refetch } = useSchedulePlanForEntry(calendarEntryId);
  const planId = data?.id ?? null;

  // Aucune période nommée : aucune requête n'est lancée, aucun plan de période.
  if (null === calendarEntryId) {
    return { state: "absent", planId: null };
  }
  // Une ancre EN CACHE reste valide même si un refetch d'arrière-plan a échoué :
  // react-query conserve `data` et bascule `status` à error (d'où `isRefetchError`).
  // Basculer l'écran en erreur ici détruirait une vue qui fonctionne — `queryClient.ts`
  // applique déjà ce raisonnement à ses toasts.
  if (null !== planId) {
    return { state: "period", planId };
  }
  if (isError) {
    return {
      state: "failed",
      planId: null,
      retry: () => {
        void refetch();
      },
    };
  }
  // `absent` ne se conclut que sur une réponse RÉUSSIE et AU REPOS :
  //  - `isSuccess` — une query jamais résolue (offline : fetchStatus `paused`,
  //    isFetching faux) n'est PAS « pas de plan », c'est « on ne sait pas » ;
  //  - `!isFetching` — après « Adapter », la clé est invalidée et re-fetchée avec
  //    un `null` PÉRIMÉ en cache : conclure disait « adaptez cette période » un
  //    clic après que le gestionnaire l'a fait.
  if (isSuccess && !isFetching) {
    return { state: "absent", planId: null };
  }

  return { state: "loading", planId: null };
}

/** L'écriture d'un réglage n'est licite que sur une ancre CERTAINE. */
export function anchorIsWritable(anchor: PeriodAnchor): boolean {
  return "period" === anchor.state;
}

/**
 * School holidays. Without a window → the season default (radar, season-wide).
 * With a [from, to] → that window (the calendar's visible month, so summer and
 * any month outside the season are shown when browsed).
 */
export function useSchoolHolidays(from?: string, to?: string) {
  return useQuery({
    queryKey: ["school-holidays", from ?? null, to ?? null],
    queryFn: () => cockpitApi.getSchoolHolidays(from, to),
    staleTime: 3_600_000,
  });
}

export function usePublicHolidays(from: string, to: string, enabled = true) {
  return useQuery({
    queryKey: ["public-holidays", from, to],
    queryFn: () => cockpitApi.getPublicHolidays(from, to),
    staleTime: 3_600_000,
    // L'endpoint 400 sans fenêtre : désactiver tant qu'aucune saison n'est résolue (from/to vides).
    enabled,
  });
}

/**
 * Les conflits de PLUSIEURS périodes d'un coup. Le radar est une liste « à traiter » :
 * il ne peut décider de masquer une fermeture sans impact qu'en connaissant l'impact,
 * or seul le serveur le sait. Même queryKey que useEntryConflicts → le cache dédoublonne,
 * la carte enfant ne refait aucune requête.
 */
export function useEntryConflictsList(entryIds: string[]) {
  return useQueries({
    queries: entryIds.map((entryId) => ({
      queryKey: ["entry-conflicts", entryId],
      queryFn: () => cockpitApi.getEntryConflicts(entryId),
      staleTime: 30_000,
    })),
  });
}

export function useEntryConflicts(entryId: string | null) {
  return useQuery({
    queryKey: ["entry-conflicts", entryId],
    queryFn: () => cockpitApi.getEntryConflicts(entryId as string),
    enabled: null !== entryId,
    staleTime: 30_000,
  });
}

function invalidateEntries(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["calendar-entries"] });
}

/** P2-38 (prévention) — une création de plan/semaines CHANGE le verdict « déjà planifié » : on
 *  périme toute lecture de `planned-windows` pour que la modale rouverte reflète la nouvelle réalité. */
function invalidatePlannedWindows(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["planned-windows"] });
}

/** De quoi interroger `planned-windows` : la fenêtre + la référence (entrée matérialisée OU saison
 *  pour une mère pending). `null` ⇒ la requête est désactivée (aucun picker ouvert). */
export interface PlannedWindowsRef {
  start: string;
  end: string;
  entryId?: string;
  seasonId?: string;
}

/**
 * P2-38 (prévention, étapes 4-6) — LES FENÊTRES DÉJÀ PLANIFIÉES par un AUTRE plan de période sur la
 * fenêtre visée. Activée SEULEMENT quand un picker est ouvert (`ref` non nul) : aucun fetch sur les
 * chemins sans modale — la prévention est un confort borné à la modale, le 409 reste la garde.
 */
export function usePlannedWindows(ref: PlannedWindowsRef | null) {
  const start = ref?.start ?? "";
  const end = ref?.end ?? "";
  const entryId = ref?.entryId;
  const seasonId = ref?.seasonId;
  return useQuery({
    queryKey: ["planned-windows", start, end, entryId ?? seasonId ?? null],
    queryFn: () => cockpitApi.getPlannedWindows({ start, end, entryId, seasonId }),
    enabled: null !== ref,
    staleTime: 30_000,
  });
}

/**
 * LE GESTE « Adapter » (ADR-0002 amendé 2026-07-24) : crée le plan de la période
 * AVANT d'ouvrir le wizard — une période n'a plus de plan à sa matérialisation,
 * et usePeriodAnchor attendrait à l'infini sans lui. Idempotent côté serveur.
 * L'invalidation du préfixe ["calendar-entries"] couvre "plan"/"plans".
 */
export function useCreatePeriodPlan() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (calendarEntryId: string) => cockpitApi.createSchedulePlan(calendarEntryId),
    onSuccess: () => {
      invalidateEntries(queryClient);
      invalidatePlannedWindows(queryClient);
    },
    // Le hook possède son feedback : un refus de chevauchement (P2-38) est TU ici (le dialogue
    // l'affiche), tout autre échec remplace le toast du filet global.
    onError: ownWindowConflictFeedback,
  });
}

export function useCreateEvent() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (payload: CreateEventPayload) =>
      cockpitApi.createCalendarEntry({
        kind: "event",
        title: payload.title,
        startDate: payload.startDate,
        endDate: payload.endDate,
        isDisruptive: payload.isDisruptive,
      }),
    onSuccess: () => invalidateEntries(queryClient),
  });
}

/**
 * A venue closure is a period entry PLUS a dated FACILITY constraint that carries
 * the closed venue. Two calls: if the constraint fails, roll back the entry. If
 * the rollback ALSO fails, surface a distinct error so the orphan period (a ⛔
 * marker with no closed-venue constraint) is not hidden behind a generic failure.
 *
 * Fermetures de gymnase (« Enregistrer vaut geste », C3bis) — c'est le POST de la contrainte qui
 * COMPLÈTE la fermeture et retire, côté serveur, les verrous et réservations qu'elle met hors de
 * portée : la mutation rend `{ entry, removed }` pour que le toast le confirme. Une génération en
 * vol (409 `generation_in_progress`) : l'entrée est supprimée (rien ne reste fermé) et le motif est
 * nommé. Une fermeture déplace aussi le radar des conflits de matchs et le feed des fermetures lu
 * par le placement : les deux se rafraîchissent.
 */
export function useCreateVenueClosure() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (payload: CreateClosurePayload): Promise<{ entry: CalendarEntry; removed: cockpitApi.ClosureRemoved }> => {
      const entry = await cockpitApi.createCalendarEntry({
        kind: "period",
        periodType: "closure",
        title: payload.title,
        startDate: payload.startDate,
        endDate: payload.endDate,
      });
      let removed: cockpitApi.ClosureRemoved = { locks: 0, reservations: 0 };
      try {
        const constraint = (await createConstraint({
          name: payload.title,
          scope: "FACILITY",
          scopeTargetId: payload.venueId,
          family: "FACILITY",
          ruleType: "HARD",
          config: { type: "venue_closed", startDate: payload.startDate, endDate: payload.endDate },
          calendarEntryId: entry.id,
        })) as { removed?: cockpitApi.ClosureRemoved | null };
        removed = constraint.removed ?? removed;
      } catch (error) {
        try {
          await cockpitApi.deleteCalendarEntry(entry.id);
        } catch {
          // AUD-UXC-13 « salle » → « gymnase ». Et le tutoiement isolé part avec (même axe que
          // UXC-11) : la phrase était réécrite de toute façon.
          throw new Error("Le gymnase n'a pas pu être bloqué et l'annulation a échoué — supprimez la période à la main.");
        }
        throw error;
      }
      return { entry, removed };
    },
    // Hook-level (unmount-safe): surfaces the tailored rollback message even if
    // the DayDialog was closed while the two-call sequence was in flight.
    onError: (error) => {
      if (error instanceof HTTPError && 409 === error.response.status && "generation_in_progress" === ((error as { data?: { code?: string } }).data ?? {}).code) {
        toast.error(COCKPIT_TEXTS.generationInProgress);
        return;
      }
      if (error instanceof Error && !("response" in error)) {
        toast.error(error.message);
        return;
      }
      void errorMessage(error).then((message) => toast.error(message));
    },
    onSuccess: () => {
      invalidateEntries(queryClient);
      void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
      void queryClient.invalidateQueries({ queryKey: ["venue_closures"] });
      void queryClient.invalidateQueries({ queryKey: ["venue-closure-impact"] });
    },
  });
}

/** Attente avant de lire l'aperçu d'une fermeture (ms). */
const CLOSURE_PREVIEW_DEBOUNCE_MS = 400;

/**
 * Fermetures de gymnase (C3) — l'aperçu d'une fermeture PAS ENCORE saisie (`null` = rien à lire :
 * formulaire incomplet ou hors saison). Le serveur seul calcule ; le formulaire n'enregistre qu'une
 * fois cet aperçu LU pour ces dates (« Enregistrer vaut geste »).
 */
export function useClosureImpactPreview(params: cockpitApi.ClosureImpactParams | null) {
  const key = null === params ? "" : `${params.venueId}|${params.startDate}|${params.endDate}`;
  // On ne relit pas à chaque frappe : la lecture part après une courte attente ; tant que la saisie
  // diffère de ce qui est lu, l'aperçu est « en vol » (jamais « prêt » pour d'autres dates).
  const [debounced, setDebounced] = useState<{ key: string; params: cockpitApi.ClosureImpactParams | null }>({ key, params });
  useEffect(() => {
    const timer = setTimeout(() => setDebounced({ key, params }), CLOSURE_PREVIEW_DEBOUNCE_MS);
    return () => clearTimeout(timer);
    // `params` suit `key` (même saisie) : la clé suffit à décider.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key]);
  const settled = debounced.key === key;
  const query = useQuery({
    queryKey: ["venue-closure-impact", debounced.params],
    queryFn: () => cockpitApi.getClosureImpactPreview(debounced.params as cockpitApi.ClosureImpactParams),
    enabled: null !== debounced.params,
    staleTime: 0,
    // Le formulaire DIT l'échec lui-même (« Impact non évalué » + « Réessayer ») : pas de toast générique.
    meta: { ownsError: true },
  });
  const { refetch } = query;
  return {
    data: query.data,
    isPending: query.isPending || !settled,
    isError: query.isError,
    isFetching: query.isFetching || !settled,
    isSuccess: query.isSuccess && settled,
    refetch,
  };
}

/** Fermetures de gymnase (C4/C5/C8) — l'impact SERVI d'une fermeture enregistrée (même chiffre que son aperçu). */
export function useEntryImpact(entryId: string | null) {
  return useQuery({
    queryKey: ["calendar-entries", "impact", entryId],
    queryFn: () => cockpitApi.getEntryImpact(entryId as string),
    enabled: null !== entryId,
    staleTime: 30_000,
  });
}

/** Les impacts de plusieurs fermetures (radar, écran du plan) — un `/impact` par fermeture (coût N accepté). */
export function useEntryImpactList(entryIds: string[]) {
  return useQueries({
    queries: entryIds.map((id) => ({
      queryKey: ["calendar-entries", "impact", id],
      queryFn: () => cockpitApi.getEntryImpact(id),
      staleTime: 30_000,
    })),
  });
}

/** "Adapter" on a school holiday first materialises it as a period entry (holiday), then period mode adapts it. */
export function useCreateHolidayPeriod() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (holiday: { schoolHolidayId: string; label: string; startDate: string; endDate: string }) =>
      cockpitApi.createCalendarEntry({
        kind: "period",
        periodType: "holiday",
        // Décision fondateur 2026-08-23 — un TITRE de période porte sa fenêtre. Le nom du plan
        // NAÎT de ce titre côté backend, donc la date doit y être : le gestionnaire confirme d'un
        // coup d'œil qu'il n'a pas visé la mauvaise vacance. Le label seul (« Vacances de la
        // Toussaint ») ne la portait pas ; on l'enrichit « — du {début} au {fin} », même patron que
        // les titres de segments-enfants (useCreateWeekChildren) et même helper de dates.
        title: `${holiday.label} — du ${frDateShort(holiday.startDate)} au ${frDateShort(holiday.endDate)}`.slice(0, 180),
        startDate: holiday.startDate,
        endDate: holiday.endDate,
        schoolHolidayId: holiday.schoolHolidayId,
      }),
    onSuccess: () => invalidateEntries(queryClient),
  });
}

/** Le 422 « cette semaine existe déjà » (chevauchement) — le SEUL sauté par
 *  useCreateWeekChildren : l'état visé existe. Tout autre 422 (titre trop long, mère
 *  générée en bloc, type) est une vraie erreur (revue #262 round 2). Match sur le
 *  noyau stable « déjà découpée » (moins fragile qu'un reword ; couplage au message
 *  serveur assumé tant qu'il n'y a pas de code machine — revue #262 round 3). */
async function isAlreadySplit422(error: unknown): Promise<boolean> {
  if (!(error instanceof HTTPError) || 422 !== error.response.status) {
    return false;
  }
  try {
    const body: unknown = await error.response.clone().json();
    const detail = "object" === typeof body && null !== body && "detail" in body && "string" === typeof body.detail ? body.detail : "";
    return detail.includes("déjà découpée");
  } catch {
    return false;
  }
}

export interface WeekChildrenResult {
  created: CalendarEntry[];
  /** Semaines en ÉCHEC RÉEL (hors « existe déjà ») — l'appelant doit le dire. */
  failedCount: number;
}

/**
 * P2-5 E1 / P2-41 — découpe une période mère en SEGMENTS : une entrée ENFANT par segment coché
 * (parentEntryId), type hérité, fenêtre = bornes du segment (clamp saison conservé). Un segment de
 * taille 1 garde le titre E6 historique (« {mère} — semaine du {lundi} ») ; un segment multi-semaines
 * prend « {mère} — semaines du {X} au {Y} ». Chaque enfant naît avec son plan (rail 1 entrée = 1 plan).
 *
 * Reprenable (revue #262) : seul le 422 « chevauche une semaine déjà découpée »
 * est sauté (l'état visé existe — un retry ne meurt plus dessus) ; toute autre
 * erreur est comptée (failedCount) et relevée si RIEN n'a été créé. Invalidation
 * en onSettled : même un échec partiel rafraîchit le cache (les enfants créés
 * apparaissent, les chips « à créer » listent les manquantes). Titre borné à 180
 * (colonne title) — un titre de mère long ne fait plus 422 chaque segment.
 */
export function useCreateWeekChildren() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (payload: { mother: CalendarEntry; segments: WeekSegment[] }): Promise<WeekChildrenResult> => {
      const created: CalendarEntry[] = [];
      let failedCount = 0;
      let firstHardError: unknown = null;
      for (const segment of payload.segments) {
        const title =
          segmentWeekCount(segment) > 1
            ? `${payload.mother.title} — semaines du ${frDateShort(segment.monday)} au ${frDateShort(segment.endDate)}`
            : `${payload.mother.title} — semaine du ${frDateShort(segment.monday)}`;
        try {
          created.push(
            await cockpitApi.createCalendarEntry({
              kind: "period",
              periodType: payload.mother.periodType,
              title: title.slice(0, 180),
              startDate: segment.startDate,
              endDate: segment.endDate,
              parentEntryId: payload.mother.id,
            }),
          );
        } catch (error) {
          if (await isAlreadySplit422(error)) {
            continue;
          }
          // Une semaine dont la fenêtre est déjà gouvernée par un AUTRE plan (409, P2-38) : on
          // ABANDONNE le lot et on remonte le refus typé — le dialogue le propose (ouvrir /
          // supprimer / découper), plutôt que de compter un échec muet noyé dans failedCount.
          const conflict = asWindowAlreadyPlanned(error);
          if (null !== conflict) {
            throw conflict;
          }
          failedCount += 1;
          firstHardError = firstHardError ?? error;
        }
      }
      if (null !== firstHardError && 0 === created.length) {
        throw firstHardError;
      }
      return { created, failedCount };
    },
    onSettled: () => {
      invalidateEntries(queryClient);
      invalidatePlannedWindows(queryClient);
    },
    // Le hook possède son feedback : le refus de chevauchement (P2-38) est TU (le picker/l'encart
    // l'affiche), tout autre échec remplace le toast du filet global.
    onError: ownWindowConflictFeedback,
  });
}

/** A cutoff means "no training on the window" — a bare period entry, no dated constraint, never an overlay. */
export function useCreateCutoff() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (payload: CreateCutoffPayload) =>
      cockpitApi.createCalendarEntry({
        kind: "period",
        periodType: "cutoff",
        title: payload.title,
        startDate: payload.startDate,
        endDate: payload.endDate,
      }),
    onSuccess: () => invalidateEntries(queryClient),
  });
}

export function useDeleteEntry() {
  const queryClient = useQueryClient();
  return useMutation({
    // The backend cascades the entry's dated constraints AND its overlay
    // schedule on delete → schedules and conflicts must refresh too, or the
    // baseline banner keeps counting a ghost overlay ("Voir le plan" → 404).
    // Lot 6, PR 9 — `confirm` = le jeton de l'annonce vue, exigé quand la période emporte un planning validé.
    mutationFn: ({ id, confirm }: { id: string; confirm?: string }) => cockpitApi.deleteCalendarEntry(id, confirm),
    onSuccess: () => {
      invalidateEntries(queryClient);
      void queryClient.invalidateQueries({ queryKey: ["schedules"] });
      void queryClient.invalidateQueries({ queryKey: ["entry-conflicts"] });
    },
  });
}

/**
 * Lot 6, PR 9 — l'annonce serveur de la suppression d'une période, lue à l'ouverture de la confirmation (`id` non nul)
 * et jamais gardée en cache : un planning a pu être validé entre deux ouvertures.
 */
export function useCalendarEntryDeletionImpact(id: string | null) {
  return useQuery({
    // Clé hors de `calendar-entries` : la suppression invalide ce préfixe, et relire l'annonce d'une période effacée
    // rendrait un 404.
    queryKey: ["calendar-entry-deletion-impact", id],
    queryFn: () => cockpitApi.getCalendarEntryDeletionImpact(id ?? ""),
    enabled: null !== id,
    staleTime: 0,
    gcTime: 0,
  });
}

/**
 * D3 v1 PR-2 — RE-DATER une racine fermeture à plan (PUT). Le serveur déplace le plan (les
 * versions survivent, marquées à régénérer) et les contraintes appariées : on périme donc les
 * mêmes clés que la suppression (calendar-entries, schedules, entry-conflicts) plus planned-windows
 * (le verdict « déjà planifié » change avec la fenêtre). Le hook POSSÈDE son feedback (patron
 * `ownWindowConflictFeedback`) : un refus de chevauchement (409 typé) est TU ici — le mode
 * re-datage l'affiche comme une proposition (`WindowAlreadyPlannedNotice`) ; tout autre échec (422
 * hors saison / fin avant début) remplace le toast du filet global par le message serveur.
 */
export function useRedateEntry() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (vars: { entry: CalendarEntry; startDate: string; endDate: string; previewToken?: string; confirmPinRemoval?: boolean }) =>
      cockpitApi.updateCalendarEntry(vars.entry, { startDate: vars.startDate, endDate: vars.endDate, previewToken: vars.previewToken, confirmPinRemoval: vars.confirmPinRemoval }),
    onSuccess: () => {
      invalidateEntries(queryClient);
      void queryClient.invalidateQueries({ queryKey: ["schedules"] });
      void queryClient.invalidateQueries({ queryKey: ["entry-conflicts"] });
      invalidatePlannedWindows(queryClient);
    },
    onError: ownWindowConflictFeedback,
  });
}

/**
 * D3 v2 (P4-174) — l'APERÇU des effets du re-datage d'une mère découpée. Lecture pure : aucune
 * invalidation de cache (rien n'est écrit tant que l'utilisateur n'a pas confirmé). Le geste
 * possède son feedback (le 422 s'affiche DANS le formulaire), donc pas de onError de niveau hook.
 */
export function useRedatePreview() {
  return useMutation({
    mutationFn: (vars: { id: string; startDate: string; endDate: string }) =>
      cockpitApi.previewRedate(vars.id, { startDate: vars.startDate, endDate: vars.endDate }),
  });
}

/**
 * PR2 — APERÇU des effets d'une nouvelle fenêtre de fermeture (lecture pure : aucune invalidation).
 * Le geste POSSÈDE son feedback (le 422 s'affiche dans la région live du dialogue) : un onError NO-OP
 * de niveau hook DÉSARME le filet global `MutationCache.onError` (qui toasterait EN PLUS de l'affichage
 * inline) sans rien faire — l'erreur est déjà normalisée en message par `previewClosureWindow`.
 */
export function useClosureWindowPreview() {
  return useMutation({
    mutationFn: (vars: { planId: string; startDate: string; endDate: string }) =>
      cockpitApi.previewClosureWindow(vars.planId, { startDate: vars.startDate, endDate: vars.endDate }),
    onError: () => {
      /* le dialogue affiche le message (déjà normalisé) dans sa région live */
    },
  });
}

/**
 * PR2 — APPLIQUE la nouvelle fenêtre d'une fermeture. Le serveur prolonge/raccourcit le rail de plans
 * de période et étend la contrainte datée : on périme les mêmes clés que le re-datage (calendar-entries,
 * schedules, entry-conflicts, planned-windows). Le hook POSSÈDE son feedback (patron
 * `ownWindowConflictFeedback`) : les deux 409 typés sont TUS (le dialogue les affiche), tout autre échec
 * (transport) remplace le toast du filet global.
 */
export function useApplyClosureWindow() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (vars: { planId: string; startDate: string; endDate: string; previewToken: string }) =>
      cockpitApi.applyClosureWindow(vars.planId, { startDate: vars.startDate, endDate: vars.endDate, previewToken: vars.previewToken }),
    onSuccess: () => {
      invalidateEntries(queryClient);
      void queryClient.invalidateQueries({ queryKey: ["schedules"] });
      void queryClient.invalidateQueries({ queryKey: ["entry-conflicts"] });
      invalidatePlannedWindows(queryClient);
    },
    onError: ownWindowConflictFeedback,
  });
}
