import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { HTTPError, TimeoutError } from "ky";
import { useEffect, useState } from "react";

import { coachShortName } from "@/shared/lib/coachName";
import { downloadBlob } from "@/shared/lib/download";
import { errorMessage } from "@/shared/lib/errorMessage";
import type { ActiveRuleIntensity } from "@/shared/lib/ruleIntensity";
import { useMe } from "@/shared/session/queries";
import { toast } from "@/shared/stores/toastStore";
import { teamsKey } from "@/shared/structure/teams";
import { venuesKey } from "@/shared/structure/venues";

import type { CreateFixtureInput, Fixture, PlaceFixtureInput } from "./api";
import * as matchesApi from "./api";
import { MATCHES_CONFLICTS_MAIL_TEXTS } from "./texts/conflictsMail";
import { MATCHES_EXPORT_TEXTS } from "./texts/export";

/**
 * Télécharge le PDF des matchs et relit le solde de crédits. Un 5xx ou un délai dépassé rendent un
 * texte fixe (le corps d'un 5xx ne dit rien d'utile) ; un 4xx reprend le message du serveur.
 */
export function useExportFixturesPdf() {
  const queryClient = useQueryClient();
  const mutation = useMutation({
    mutationFn: ({ input }: { input: Parameters<typeof matchesApi.exportFixturesPdf>[0]; filename: string }) => matchesApi.exportFixturesPdf(input),
    onSuccess: (blob, { filename }) => {
      downloadBlob(blob, filename);
      void queryClient.invalidateQueries({ queryKey: ["me"] });
    },
    onError: (error) => {
      if (error instanceof TimeoutError) {
        toast.error(MATCHES_EXPORT_TEXTS.timedOut);
      } else if (error instanceof HTTPError && error.response.status >= 500) {
        toast.error(MATCHES_EXPORT_TEXTS.generationFailed);
      } else {
        void errorMessage(error).then((message) => toast.error(message));
      }
    },
  });
  return {
    run: (input: Parameters<typeof matchesApi.exportFixturesPdf>[0], filename: string, onDone?: () => void): void => mutation.mutate({ input, filename }, { onSuccess: onDone }),
    busy: mutation.isPending,
  };
}

export function useFixtures() {
  return useQuery({ queryKey: ["fixtures"], queryFn: matchesApi.getFixtures, staleTime: 30_000 });
}

export function useCompetitions() {
  return useQuery({ queryKey: ["competitions"], queryFn: matchesApi.getCompetitions, staleTime: 300_000 });
}

/**
 * RMM-6 — l'écriture bulk des échéances de saisie. Invalide `competitions` : les
 * champs lus (`entryDeadline`/`effectiveEntryDeadline`/`deadlineSource`) y vivent.
 *
 * ⚠ Lot O — l'échéance fait COMMENCER un championnat : sa relecture fait alors passer ses
 * domiciles datés « Déjà dans FBI » côté serveur. On invalide donc AUSSI
 * `["fixtures","league-validation"]`, sinon le gestionnaire pose son échéance, revient, et ne
 * voit rien.
 * 422/409 remontent par `onError` (toast) ; l'éditeur ajoute son alerte de formulaire.
 */
export function useSetEntryDeadlines() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ competitionIds, deadline }: { competitionIds: string[]; deadline: string | null }) => matchesApi.setEntryDeadlines(competitionIds, deadline),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["competitions"] });
      void queryClient.invalidateQueries({ queryKey: ["fixtures", "league-validation"] });
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useLeagueWindows() {
  return useQuery({ queryKey: ["league-match-windows"], queryFn: matchesApi.getLeagueWindows, staleTime: 300_000 });
}

// ── Copie club de l'enveloppe ligue (P4-272 ①) ───────────────────────────────

export function useClubLeagueWindows() {
  return useQuery({ queryKey: ["club_league_windows"], queryFn: matchesApi.getClubLeagueWindows, staleTime: 300_000 });
}

/** Editing the copy moves the placement payload AND the radar (envelope) AND the placement grid feed. */
function invalidateClubLeagueWindows(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["club_league_windows"] });
  void queryClient.invalidateQueries({ queryKey: ["league-match-windows"] });
  void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
}

export function useCreateClubLeagueWindow() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.createClubLeagueWindow,
    onSuccess: () => invalidateClubLeagueWindows(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useUpdateClubLeagueWindow() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, input }: { id: string; input: matchesApi.ClubLeagueWindowInput }) => matchesApi.updateClubLeagueWindow(id, input),
    onSuccess: () => invalidateClubLeagueWindows(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useDeleteClubLeagueWindow() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.deleteClubLeagueWindow,
    onSuccess: () => invalidateClubLeagueWindows(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

// ── Règles de match du club (P4-272 ③) ───────────────────────────────────────

export function useMatchConstraints() {
  return useQuery({ queryKey: ["match_constraints"], queryFn: matchesApi.getMatchConstraints, staleTime: 300_000 });
}

/**
 * Read-only, computed coherence between the club rules and the teams' ideal slots
 * (nothing stored, nothing blocked). Editing a rule or a habit moves it → invalidated
 * alongside both mutations (see below and the habit mutations).
 */
export function useMatchConstraintCoherence() {
  return useQuery({ queryKey: ["match_constraints", "coherence"], queryFn: matchesApi.getMatchConstraintCoherence, staleTime: 60_000 });
}

/** Editing a rule moves the placement payload, the radar AND the coherence alerts. */
function invalidateMatchConstraints(queryClient: ReturnType<typeof useQueryClient>): void {
  // Covers both ["match_constraints"] and ["match_constraints","coherence"] (prefix match).
  void queryClient.invalidateQueries({ queryKey: ["match_constraints"] });
  void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
}

export function useCreateMatchConstraint() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.createMatchConstraint,
    onSuccess: () => invalidateMatchConstraints(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useUpdateMatchConstraint() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, input }: { id: string; input: matchesApi.MatchConstraintInput }) => matchesApi.updateMatchConstraint(id, input),
    onSuccess: () => invalidateMatchConstraints(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useDeleteMatchConstraint() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.deleteMatchConstraint,
    onSuccess: () => invalidateMatchConstraints(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

// ── Plages suggérées (tendance de l'instance fédérale, P4-272 ②) ──────────────

export function useLeagueWindowSuggestions() {
  return useQuery({ queryKey: ["league-window-suggestions"], queryFn: matchesApi.getLeagueWindowSuggestions, staleTime: 300_000 });
}

/**
 * Appliquer une (ou toutes les) suggestion(s) remplace des lignes de la copie côté
 * serveur (recalcul serveur) : on rafraîchit la copie (donc le placement et le radar)
 * ET la suggestion elle-même (les lignes appliquées, désormais identiques à la copie,
 * disparaissent — masquage serveur).
 */
export function useApplyLeagueWindowSuggestions() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.applyLeagueWindowSuggestions,
    onSuccess: () => {
      invalidateClubLeagueWindows(queryClient);
      void queryClient.invalidateQueries({ queryKey: ["league-window-suggestions"] });
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** The conflict radar is recomputed server-side — keep it fresh (short stale). */
export function useConflicts() {
  return useQuery({ queryKey: ["fixtures", "conflicts"], queryFn: matchesApi.getConflicts, staleTime: 10_000 });
}

/**
 * P4-207 / lot N — pose/remplace la résolution d'un conflit (par empreinte). On invalide
 * toujours `["fixtures","conflicts"]` (la résolution vit sur le flux du radar). Poser
 * « erreur FBI » ouvre EN PLUS une entrée du registre « à corriger dans FBI » : on invalide
 * alors aussi le registre ET le compteur cockpit (`fbiTodo`), sinon le gestionnaire ne verrait
 * sa ligne qu'après rechargement. Toast succès/erreur ; le message serveur (422/403) tel quel.
 */
export function useSetConflictResolution() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ fingerprint, status, note, fbiCorrection }: { fingerprint: string; status: matchesApi.ConflictResolutionStatus; note?: string; fbiCorrection?: { fixtureId: string; field: matchesApi.DeviationField } }) =>
      matchesApi.putConflictResolution(fingerprint, { status, note, fbiCorrection }),
    onSuccess: (_data, variables) => {
      void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
      if ("FBI_ERROR" === variables.status) {
        invalidateFbiCorrections(queryClient);
      }
      toast.success("Statut enregistré.");
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/**
 * Envoi des conflits aux coachs — un POST, puis le radar relu (la ligne « Envoyé le … » et les
 * compteurs vivent sur `["fixtures","conflicts"]`). Toasts au niveau hook : le résultat compté
 * (listes + « plus aucun conflit », sautés et non partis nommés) ; l'erreur serveur telle quelle.
 */
export function useMailConflictsToCoaches() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: { resendAll: boolean }) => matchesApi.mailConflictsToCoaches(input),
    onSuccess: (result) => {
      // Préfixe : l'aperçu avant envoi (`["fixtures","conflicts","mail-preview"]`) suit.
      void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
      const mailedCount = result.recipients.length + result.cleared.length;
      const message = MATCHES_CONFLICTS_MAIL_TEXTS.toastResult({
        mailedCount,
        skippedNames: result.skipped.map(coachShortName),
        failedNames: result.failed.map(coachShortName),
      });
      if (mailedCount > 0) {
        toast.success(message);
      } else {
        toast.info(message);
      }
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/**
 * L'aperçu avant envoi aux coachs (qui recevra quoi), lu à l'ouverture de la modale : toujours
 * relu (`staleTime: 0`, `refetchOnMount: "always"`) — un aperçu périmé annoncerait un envoi faux.
 * La modale DIT l'échec elle-même (`LoadErrorHint` + Réessayer) : pas de toast générique.
 */
export const CONFLICT_MAIL_PREVIEW_KEY = ["fixtures", "conflicts", "mail-preview"] as const;

export function useConflictMailPreview(enabled: boolean) {
  return useQuery({
    queryKey: CONFLICT_MAIL_PREVIEW_KEY,
    queryFn: matchesApi.getConflictMailPreview,
    enabled,
    staleTime: 0,
    refetchOnMount: "always",
    meta: { ownsError: true },
  });
}

/** P4-207 — remet un conflit « à traiter » (efface sa résolution). Même invalidation
 *  ciblée que la pose ; toast succès/erreur. */
export function useClearConflictResolution() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (fingerprint: string) => matchesApi.deleteConflictResolution(fingerprint),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
      toast.success("Statut enregistré.");
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/**
 * RMM-3 — le « gardien » à l'ouverture. Le POST part au montage du module (le
 * layout, `enabled` piloté par la garde socle) et le delta d'UNE ouverture ne se
 * refetch JAMAIS en cours de session : `staleTime: Infinity`. La grâce serveur rend
 * le F5 idempotent côté back, mais côté client on ne re-POST pas à chaque re-render
 * ni à la navigation boucle⇄configuration (même montage de layout) — un seul POST.
 * Le bandeau résumé et les chips « Nouveau » lisent tous CE cache (même clé), donc
 * un seul appel les nourrit tous. `retry: false` : un badge raté n'est pas une
 * erreur à réessayer, la prochaine visite le rejouera. Télémétrie sans effet visible : un
 * refus du serveur ne toaste jamais (`meta.silentFailure`).
 */
export function useModuleVisit(enabled = true) {
  return useQuery({
    queryKey: ["matches", "module-visit"],
    queryFn: matchesApi.postModuleVisit,
    enabled,
    staleTime: Infinity,
    gcTime: Infinity,
    retry: false,
    meta: { silentFailure: true },
  });
}

const DEADLINE_OUTLOOK_KEY = ["matches", "deadline-outlook"] as const;
const LEAGUE_VALIDATION_KEY = ["fixtures", "league-validation"] as const;

/**
 * RMM-6 PR-3 — l'outlook J-7 des échéances de saisie, consommé par la tuile
 * cockpit (`FbiDeadlineCard`). Ouvert au Membre. La règle J-7 (`withinWindow`) et le
 * bloc gardien sont calculés BACKEND — le front n'invente rien. Frais court : une
 * échéance approche et le compte de matchs à saisir bouge à chaque saisie FBI marquée.
 * La lecture d'un gestionnaire fait passer seuls les domiciles datés « Déjà dans FBI »
 * côté serveur : `swept` > 0 rafraîchit les rencontres et la vue « Déjà dans FBI ».
 */
export function useDeadlineOutlook() {
  const query = useQuery({ queryKey: DEADLINE_OUTLOOK_KEY, queryFn: matchesApi.getDeadlineOutlook, staleTime: 30_000 });
  // La lecture sœur (`["fixtures","league-validation"]`) vit sous `["fixtures"]` : `invalidateFixtures`
  // la recale déjà — l'invalider une seconde fois annulerait sa relecture pour en relancer une autre.
  useRefreshAfterSweep(query.data, null);
  return query;
}

/** Le registre « à corriger dans FBI » (entrées ouvertes du club+saison). */
export function useFbiCorrections() {
  return useQuery({ queryKey: ["fbi-corrections"], queryFn: matchesApi.getFbiCorrections, staleTime: 30_000 });
}

/** Fermer/rouvrir une entrée bouge le registre ET le compteur global `fbiTodo`. */
function invalidateFbiCorrections(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["fbi-corrections"] });
  void queryClient.invalidateQueries({ queryKey: ["matches", "deadline-outlook"] });
}

export function useCloseFbiCorrection() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => matchesApi.closeFbiCorrection(id),
    onSuccess: () => invalidateFbiCorrections(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useReopenFbiCorrection() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => matchesApi.reopenFbiCorrection(id),
    onSuccess: () => invalidateFbiCorrections(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function usePriorityTiers() {
  return useQuery({ queryKey: ["priority_tiers"], queryFn: matchesApi.getPriorityTiers, staleTime: 300_000 });
}

/** E2 — la clé de l'inventaire agrégé des libellés de salle FBI/FFBB. Séparée de
 * la liste des gymnases : c'est une AGRÉGATION (compteurs + suggestion), pas la liste des
 * gymnases ; l'attache/le retrait/l'import l'invalident explicitement. */
export const VENUE_LABEL_INVENTORY_KEY = ["venue-label-inventory"] as const;

/**
 * E2 — l'inventaire des libellés de salle FBI/FFBB de la saison (`GET
 * /api/venues/fbi-labels`), nourrissant l'écran d'appariement, le bandeau des
 * libellés non appariés et le résumé de section. Frais court (30 s) : chaque
 * import/attache le déplace. `undefined` (chargement/échec) ⇒ les consommateurs
 * restent MUETS (jamais un « 0 non apparié » fabriqué — `readState`).
 */
export function useVenueLabelInventory() {
  return useQuery({ queryKey: VENUE_LABEL_INVENTORY_KEY, queryFn: matchesApi.getVenueLabelInventory, staleTime: 30_000 });
}

export function useCategories() {
  return useQuery({ queryKey: ["categories"], queryFn: matchesApi.getCategories, staleTime: 300_000 });
}

export function useSportCategoryDurations() {
  return useQuery({ queryKey: ["sport_category_durations"], queryFn: matchesApi.getSportCategoryDurations, staleTime: 300_000 });
}

/**
 * P2-54 RMM-9 — l'écriture d'une durée de match par catégorie. Toast succès/erreur
 * (jamais de sauvegarde muette, FRT-27) + invalidation de la liste des durées.
 */
export function useUpdateSportCategoryDuration() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ category, input }: { category: matchesApi.SportCategoryDuration; input: matchesApi.SportCategoryDurationInput }) =>
      matchesApi.updateSportCategoryDuration(category, input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["sport_category_durations"] });
      toast.success("Durée enregistrée.");
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Any fixture write changes the radar → invalidate both. */
function invalidateFixtures(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["fixtures"] });
  // Un match créé ou supprimé change l'ENGAGEMENT de son équipe (elle est engagée dès
  // qu'elle porte un match), et `isEngaged` voyage dans la liste des équipes —
  // que rien d'autre n'invalide. Sans ça, l'écran des équipes garde jusqu'à 30 s des
  // lignes déverrouillées juste après l'import FBI, c'est-à-dire au moment PRÉCIS où
  // l'engagement naît : il offrirait « Supprimer » sur une équipe que le serveur
  // refuse — le geste qui finit en 409 que ce champ existe pour ne jamais proposer.
  void queryClient.invalidateQueries({ queryKey: teamsKey });
}

export function useCreateFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: CreateFixtureInput) => matchesApi.createFixture(input),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function usePlaceFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ fixture, input }: { fixture: Fixture; input: PlaceFixtureInput }) => matchesApi.placeFixture(fixture, input),
    onSuccess: () => invalidateFixtures(queryClient),
    // D2 — le serveur peut REFUSER un placement (hors fenêtre d'accès match /
    // indisponibilité) avec un message parlant : on le RESTITUE (via `errorMessage`,
    // qui lit les `violations`/`detail`), on ne le remplace pas par un générique.
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

// ── Manual loop (P1-4 PR E1) ─────────────────────────────────────────────────

export function useUpdateFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ fixture, input }: { fixture: Fixture; input: matchesApi.EditFixtureInput }) => matchesApi.updateFixture(fixture, input),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useDeleteFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => matchesApi.deleteFixture(id),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useUnplaceFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (fixture: Fixture) => matchesApi.unplaceFixture(fixture),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** « Marquer saisi dans FBI » — ferme la boucle hebdo (status → SUBMITTED). */
export function useSubmitFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (fixture: Fixture) => matchesApi.submitFixture(fixture),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** « Corriger — repasser en Placé » — sortie de SUBMITTED (status → PLACED). */
export function useReopenFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (fixture: Fixture) => matchesApi.reopenFixture(fixture),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useMoveFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ fixture, input }: { fixture: Fixture; input: PlaceFixtureInput }) => matchesApi.moveFixture(fixture, input),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useLockFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (fixture: Fixture) => matchesApi.lockFixture(fixture),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useUnlockFixture() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (fixture: Fixture) => matchesApi.unlockFixture(fixture),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useSwapFixtures() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ a, b }: { a: Fixture; b: Fixture }) => matchesApi.swapFixtures(a, b),
    // A failed second PUT still moved the first match — refresh in BOTH outcomes
    // so the grid always shows the real state.
    onSettled: () => invalidateFixtures(queryClient),
    // Message DÉLIBÉRÉ (pas le message serveur) : l'échange peut laisser la grille à mi-chemin,
    // l'utilisateur doit savoir que l'affichage rafraîchi (onSettled) est l'état RÉEL (UXS-13 — gardé).
    onError: () => toast.error("Échange interrompu — vérifiez la grille, l'état affiché est le réel"),
  });
}

// ── Trajet adverse — radar spatial (P2-54 RMM-9 PR-3) ────────────────────────

const OPPONENT_TRAVEL_KEY = ["opponents", "travel"] as const;

/**
 * Un geste d'appariement change le radar spatial ET le trajet dérivé de chaque rencontre
 * (`fixture.awayTravel`) : on invalide la liste des adversaires, le radar de conflits ET les
 * fixtures (dont le chip de trajet du calendrier).
 */
function invalidateTravel(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: OPPONENT_TRAVEL_KEY });
  void queryClient.invalidateQueries({ queryKey: ["fixtures"] });
}

/** Choosing/reverting a gym bumps the SHARED suggestion counters of that opponent → re-read them. */
function invalidateSuggestions(queryClient: ReturnType<typeof useQueryClient>, code: string): void {
  void queryClient.invalidateQueries({ queryKey: ["opponents", code, "suggestions"] });
}

export function useOpponentTravel() {
  return useQuery({ queryKey: OPPONENT_TRAVEL_KEY, queryFn: matchesApi.getOpponentTravel, staleTime: 30_000 });
}

/**
 * Le siège du club est-il localisé ? (coordonnées posées sur `me.club`) — pilote le bandeau
 * « trajets indisponibles » de la carte des trajets adverses. Le backend l'expose aussi en
 * booléen sur `GET /api/opponents/travel` (`clubGeolocated`) ; ici on lit la même vérité depuis
 * la session déjà chargée, sans jamais toucher aux coordonnées brutes.
 */
export function useClubGeolocated(): boolean {
  const { data: me } = useMe();
  return null != me?.club?.latitude && null != me.club.longitude;
}

/** Ajouter un gymnase pour un adversaire (lien MANUAL). Invalide trajet + suggestions du code. */
export function useAddOpponentVenue() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: matchesApi.AddOpponentVenueInput) => matchesApi.addOpponentVenue(input),
    onSuccess: (_data, input) => {
      invalidateTravel(queryClient);
      invalidateSuggestions(queryClient, input.code);
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Apparier un libellé orphelin à un gymnase. */
export function usePairOpponentVenueLabel() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: matchesApi.PairVenueLabelInput) => matchesApi.pairOpponentVenueLabel(input),
    onSuccess: (_data, input) => {
      invalidateTravel(queryClient);
      invalidateSuggestions(queryClient, input.code);
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Ré-apparier / fusionner un lien vers un autre gymnase (le résultat porte le compte de la cible). */
export function useRepointVenueLink() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: matchesApi.RepointVenueLinkInput) => matchesApi.repointVenueLink(input),
    onSuccess: (result) => {
      invalidateTravel(queryClient);
      invalidateSuggestions(queryClient, result.opponentOrganismeCode);
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Retirer un lien (appariement LOCAL seul). Le code n'est pas connu ici → invalide large. */
export function useDeleteVenueLink() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => matchesApi.deleteVenueLink(id),
    onSuccess: () => {
      // Le code n'est pas connu ici → on invalide TOUT `["opponents"]` (trajet + suggestions,
      // le trajet une seule fois : `travel` est un préfixe) et les fixtures (chip du calendrier).
      void queryClient.invalidateQueries({ queryKey: ["opponents"] });
      void queryClient.invalidateQueries({ queryKey: ["fixtures"] });
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/**
 * Les gymnases connus d'un adversaire (suggestions PARTAGÉES) — lecture management, à la
 * demande (le picker de la modale). Clé `["opponents", code, "suggestions"]`, alignée sur
 * ce qu'invalident les écritures de trajet. Best-effort (retry false).
 */
export function useVenueSuggestions(code: string) {
  return useQuery({
    queryKey: ["opponents", code, "suggestions"],
    queryFn: () => matchesApi.getVenueSuggestions(code),
    enabled: "" !== code,
    staleTime: 30_000,
    retry: false,
  });
}

/**
 * C6 — « Réessayer les manquants » : le POST DISPATCHE au worker et répond `{queued}` ; la
 * progression et les trajets arrivent par Mercure (`travelStream`), `travelStatus` par ligne au
 * prochain GET. On invalide déjà à l'acquittement (le trajet + le radar refetchent), et on annonce
 * que le CALCUL est LANCÉ — jamais un compte de trajets « recalculés » qu'on n'a pas encore.
 */
export function useResolveOpponentTravel() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: () => matchesApi.resolveOpponentTravel(),
    onSuccess: (result) => {
      invalidateTravel(queryClient);
      // Sécurité H — un calcul déjà en cours n'a rien dispatché : on le dit honnêtement.
      toast.success(result.alreadyRunning ? "Un calcul de trajets est déjà en cours." : "Calcul des trajets manquants lancé.");
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Étape serveur → libellé FR lu par le gestionnaire (jamais la clé technique). */
const REFRESH_STEP_LABELS: Record<matchesApi.OpponentRefreshStep, string> = {
  codes: "codes",
  "auto-locate": "gymnases",
  travel: "trajets",
};

/** L'état de la mise à jour des adversaires — pilote le libellé du bouton et l'annonce a11y. */
export type UpdateOpponentsStep = "idle" | "running";

export interface UpdateOpponentsController {
  run: () => void;
  isPending: boolean;
  step: UpdateOpponentsStep;
}

/**
 * PR 2b — « Mettre à jour les adversaires » : UN SEUL appel (`POST /api/opponents/refresh`)
 * qui enchaîne côté serveur les trois passes best-effort (rattrapage des codes FFBB,
 * auto-localisation des gymnases depuis le fichier FBI, recalcul des trajets AUTO — le MANUAL
 * préservé). Un unique toast résume les trois passes ; on ré-invalide les fixtures, le radar de
 * conflits et TOUT ce qui pend sous `["opponents"]` (trajet + suggestions partagées). Un échec
 * (dont le 422 du cap, message métier écrit pour être lu) remonte tel quel par `errorMessage`.
 */
export function useUpdateOpponents(): UpdateOpponentsController {
  const queryClient = useQueryClient();
  const [step, setStep] = useState<UpdateOpponentsStep>("idle");

  const run = (): void => {
    if ("idle" !== step) {
      return;
    }
    void (async () => {
      setStep("running");
      try {
        const result = await matchesApi.refreshOpponents();
        if (0 < result.failedSteps.length) {
          // Une passe a levé côté serveur : la mise à jour est PARTIELLE. On le dit
          // franchement (au lieu d'un « succès » mensonger) et on invite à relancer.
          toast.error(`Mise à jour interrompue à l'étape ${REFRESH_STEP_LABELS[result.failedSteps[0]]} — réessayez.`);
        } else {
          const codes = result.codes.resolved;
          const located = result.autoLocated.located;
          // C6 — les trajets partent au worker : le toast dit qu'un calcul est LANCÉ (la
          // progression et les trajets arrivent ensuite par Mercure, `travelStatus` par ligne).
          const trajets = result.travel.pending;
          const failed = result.codes.unresolved.length;
          // Sécurité H — si un calcul de trajets tourne déjà, la passe (c) n'a rien dispatché :
          // on le dit au lieu de « calcul de n trajets lancé » (les passes codes/gymnases, elles,
          // ont bien tourné).
          const travelSegment = result.travel.alreadyRunning ? "un calcul de trajets est déjà en cours" : `calcul de ${trajets} trajet${trajets > 1 ? "s" : ""} lancé`;
          toast.success(
            [
              `${codes} code${codes > 1 ? "s" : ""} retrouvé${codes > 1 ? "s" : ""}${0 < failed ? ` (${failed} en échec)` : ""}`,
              `${located} gymnase${located > 1 ? "s" : ""} localisé${located > 1 ? "s" : ""}`,
              travelSegment,
            ].join(" · "),
          );
        }
      } catch (error) {
        toast.error(await errorMessage(error));
      }

      // La mise à jour a estampillé des codes (fixtures), bougé le trajet + les suggestions
      // partagées, et changé le radar spatial.
      void queryClient.invalidateQueries({ queryKey: ["fixtures"] });
      void queryClient.invalidateQueries({ queryKey: ["opponents"] });
      void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });

      setStep("idle");
    })();
  };

  return { run, isPending: "idle" !== step, step };
}

/** Salles FFBB d'une commune (le combobox « Localiser ») — best-effort, patron VenuesStep. */
export function useFfbbSalles(postalCode: string) {
  return useQuery({
    queryKey: ["ffbb_salles", postalCode],
    queryFn: () => matchesApi.listFfbbSalles(postalCode),
    enabled: /^\d{5}$/.test(postalCode),
    staleTime: 3_600_000,
    retry: false,
  });
}

/** Salles FFBB par NOM (plein-texte, ≥ 3 caractères) — alternative au code postal. Best-effort. */
export function useFfbbSallesByName(name: string) {
  return useQuery({
    queryKey: ["ffbb_salles_name", name],
    queryFn: () => matchesApi.listFfbbSallesByName(name),
    enabled: name.trim().length >= 3,
    staleTime: 3_600_000,
    retry: false,
  });
}

// ── FFBB pairing (P1-4 PR F) ─────────────────────────────────────────────────

/** Fetched when the dialog OPENS only — on-demand consumption, never cached long. */
export function useFfbbEngagements(enabled: boolean) {
  return useQuery({ queryKey: ["ffbb", "engagements"], queryFn: matchesApi.getFfbbEngagements, enabled, staleTime: 0, gcTime: 0, retry: false });
}

export function useConfirmFfbbPairings() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (pairings: matchesApi.FfbbPairing[]) => matchesApi.confirmFfbbPairings(pairings),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["competitions"] });
      void queryClient.invalidateQueries({ queryKey: ["ffbb", "engagements"] });
      // Un alignement de niveau écrit sur l'équipe : rafraîchir la liste des équipes
      // (et donc les pastilles d'alignement recalculées à la prochaine ouverture).
      void queryClient.invalidateQueries({ queryKey: teamsKey });
      toast.success("Appariements enregistrés");
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** RMM-4 PR-3 — the FFBB-API channel: fetched ON DEMAND (a management gesture,
 * never cached — the button controls `enabled`). FBI stays the truth. */
export function useFfbbRencontres(enabled: boolean) {
  return useQuery({ queryKey: ["ffbb", "rencontres"], queryFn: matchesApi.getFfbbRencontres, enabled, staleTime: 0, gcTime: 0, retry: false });
}

export function useApplyFfbbRencontres() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ decisions, creations }: { decisions: matchesApi.DeviationDecision[]; creations: matchesApi.RencontreCreation[] }) =>
      matchesApi.applyFfbbRencontres(decisions, creations),
    onSuccess: () => {
      invalidateFixtures(queryClient);
      // Créations amicales : une compétition appariée matérialise le competitionId.
      void queryClient.invalidateQueries({ queryKey: ["competitions"] });
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

// ── Traitement des rencontres (PR-3a — la file « Importer ») ─────────────────

/**
 * PR-3a — le geste de traitement (ligne ou masse). Invalide `["fixtures"]` : le
 * `reviewState`/`pendingDeviations`/`reviewedAt` y vivent, donc la file et le
 * badge se recalculent. Le toast des rencontres SAUTÉES (geste masse) est composé
 * par l'appelant, qui seul connaît le nom d'équipe et les dates (jamais un id).
 */
export function useReviewFixtures() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: matchesApi.ReviewFixturesBody) => matchesApi.reviewFixtures(body),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/**
 * PR-3a — tranche UN écart pendant. Le backend rejoue le moteur et renvoie l'état
 * de traitement à jour ; on invalide `["fixtures"]` pour que la file et le badge
 * suivent (un `take_source` sur date/salle dé-place le match — la vue Semaine bouge).
 */
export function useResolveFixtureDeviation() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: matchesApi.ResolveDeviationInput) => matchesApi.resolveFixtureDeviation(input),
    onSuccess: () => invalidateFixtures(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/**
 * Lot O — la LECTURE « Déjà dans FBI » (par championnat commencé + rencontres à traiter +
 * championnats sans échéance). La clé vit sous `["fixtures"]`, donc tout
 * `invalidateFixtures` (import, placement…) la recale ; l'écriture des échéances
 * l'invalide aussi (voir `useSetEntryDeadlines`). Le front n'a AUCUNE règle — il affiche
 * la lecture servie. Cette lecture fait passer seule les domiciles datés « Déjà dans FBI »
 * côté serveur : `swept` > 0 rafraîchit les rencontres et l'accueil (`useRefreshAfterSweep`).
 */
export function useLeagueValidationOutlook(enabled = true) {
  // `enabled` : la route est réservée aux GESTIONNAIRES (403 sinon) — un Membre ne doit
  // jamais la déclencher.
  const query = useQuery({ queryKey: LEAGUE_VALIDATION_KEY, queryFn: matchesApi.getLeagueValidationOutlook, staleTime: 30_000, enabled });
  useRefreshAfterSweep(query.data, DEADLINE_OUTLOOK_KEY);
  return query;
}

/**
 * Une LECTURE qui a fait passer des rencontres « Déjà dans FBI » (`swept` > 0) a écrit côté
 * serveur : on rafraîchit les rencontres (statut, verrou de grille, radar) et la lecture sœur
 * qui en compte. La relecture rend `swept` 0 : pas de boucle.
 */
function useRefreshAfterSweep(data: { swept: number } | undefined, sisterKey: readonly string[] | null): void {
  const queryClient = useQueryClient();
  useEffect(() => {
    if (data === undefined || data.swept <= 0) return;
    invalidateFixtures(queryClient);
    if (null !== sisterKey) {
      void queryClient.invalidateQueries({ queryKey: sisterKey });
    }
  }, [data, sisterKey, queryClient]);
}

/**
 * P4-187b — rattache un libellé de salle FBI/FFBB à un gymnase. Invalide
 * `["fixtures"]` (le `suggestedVenueId` et le `venueId` backfillé y vivent, la file
 * de traitement et le radar se recalculent) ET les gymnases (le gymnase gagne un
 * `externalLabels`). Le toast de succès (« N rattachés ») est composé par
 * l'appelant, qui seul connaît le nom du gymnase ; ici on ne fait que l'invalidation
 * et le 422 nommé du serveur (`errorMessage` → toast, affiché tel quel).
 */
export function useAttachVenueLabel() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: matchesApi.AttachVenueLabelInput) => matchesApi.attachVenueLabel(input),
    onSuccess: () => {
      invalidateFixtures(queryClient);
      void queryClient.invalidateQueries({ queryKey: venuesKey });
      void queryClient.invalidateQueries({ queryKey: VENUE_LABEL_INVENTORY_KEY });
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/**
 * P4-196 — retire un alias de salle FBI/FFBB d'un gymnase. Invalidation en
 * `onSettled` (PAS `onSuccess`) : après un 404 « gymnase supprimé entre-temps », la
 * liste des gymnases (staleTime 300 s) doit quand même se recaler. On invalide
 * directement les gymnases (le gymnase perd un `externalLabels`) ET `["fixtures"]`
 * (le `suggestedVenueId` est DÉRIVÉ des alias à la lecture — sans ça Importer
 * pourrait re-proposer la salle dont on vient de retirer le libellé) — jamais le
 * helper `invalidateFixtures`, dont le volet équipes n'a rien à faire
 * ici. Toast de succès ; le message serveur (409 saison archivée…) est affiché tel quel.
 */
export function useDetachVenueLabel() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: matchesApi.DetachVenueLabelInput) => matchesApi.detachVenueLabel(input),
    onSuccess: () => toast.success("Libellé retiré."),
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: venuesKey });
      void queryClient.invalidateQueries({ queryKey: ["fixtures"] });
      void queryClient.invalidateQueries({ queryKey: VENUE_LABEL_INVENTORY_KEY });
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

// ── Capacity layer (P1-4 PR B) ───────────────────────────────────────────────

/** Match access windows of the club's venues — consumed by the placement panel,
 * the wizard gate exemption and the access editor. */
export function useVenueMatchWindows() {
  return useQuery({ queryKey: ["venue_match_windows"], queryFn: matchesApi.getVenueMatchWindows, staleTime: 300_000 });
}

/**
 * Les fenêtres d'accès nourrissent le RADAR autant que la liste : `ACCESS_WINDOW_LOST` est
 * dérivé d'elles (`App\Service\MatchConflictDetector::kickoffInsideWindow`, miroir front
 * `lib/matchAccess.ts`). Sans la 2e clé, `useConflicts` (staleTime 10 s) servait son cache —
 * un accès perdu passait en FAUX VERT, un conflit résolu restait affiché — jusqu'au prochain
 * remontage. C'était la SEULE écriture nourrissant le radar à ne pas l'invalider ; ses quatre
 * frères (`invalidateTravel`, `invalidateHabits`,
 * `invalidateTeamLinks`) le faisaient déjà (FRT-20, 2e tranche).
 */
function invalidateMatchWindows(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["venue_match_windows"] });
  void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
}

export function useCreateVenueMatchWindow() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.createVenueMatchWindow,
    onSuccess: () => invalidateMatchWindows(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useDeleteVenueMatchWindow() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.deleteVenueMatchWindow,
    onSuccess: () => invalidateMatchWindows(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** P4-300 — les fermetures de gymnase du calendrier : garde du geste de placement (une fermeture
 * refuse/grise la pose). Miroir du refus serveur. */
export function useVenueClosures(enabled = true) {
  return useQuery({ queryKey: ["venue_closures"], queryFn: matchesApi.getVenueClosures, staleTime: 60_000, enabled });
}

// ── Preferences layer (P1-4 PR C) ────────────────────────────────────────────

export function useTeamMatchHabits() {
  return useQuery({ queryKey: ["team_match_habits"], queryFn: matchesApi.getTeamMatchHabits, staleTime: 300_000 });
}

/** Habit writes move the radar (away estimation) and the grid ghosts. */
function invalidateHabits(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["team_match_habits"] });
  void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
  // P4-272 ③ — an ideal slot moving changes the club-rule coherence alerts.
  void queryClient.invalidateQueries({ queryKey: ["match_constraints", "coherence"] });
}

export function useCreateTeamMatchHabit() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.createTeamMatchHabit,
    onSuccess: () => invalidateHabits(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useUpdateTeamMatchHabit() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, input }: { id: string; input: matchesApi.TeamMatchHabitInput }) => matchesApi.updateTeamMatchHabit(id, input),
    onSuccess: () => invalidateHabits(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useDeleteTeamMatchHabit() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.deleteTeamMatchHabit,
    onSuccess: () => invalidateHabits(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Les passerelles du club : un objet de la structure, jamais d'un planning. */
export function useTeamLinks() {
  return useQuery({ queryKey: ["team_links"], queryFn: matchesApi.getTeamLinks, staleTime: 300_000 });
}

function invalidateTeamLinks(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["team_links"] });
  void queryClient.invalidateQueries({ queryKey: ["fixtures", "conflicts"] });
}

/** Une passerelle du club : le serveur refuse un planning envoyé (422). */
export function useCreateTeamLink() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.createTeamLink,
    onSuccess: () => invalidateTeamLinks(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useUpdateTeamLink() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ link, input }: { link: matchesApi.TeamLink; input: { linkType?: matchesApi.TeamLinkType; trainingIntensity?: ActiveRuleIntensity } }) =>
      matchesApi.updateTeamLink(link, input),
    onSuccess: () => invalidateTeamLinks(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useDeleteTeamLink() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.deleteTeamLink,
    onSuccess: () => invalidateTeamLinks(queryClient),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Les cases du planning nommé : une par passerelle du club (`participates`, intensité de CE planning). */
export function usePlanTeamLinks(planId: string) {
  return useQuery({ queryKey: ["plan_team_links", planId], queryFn: () => matchesApi.getPlanTeamLinks(planId), staleTime: 300_000 });
}

/** Coche, décoche ou règle l'intensité d'une case ; le bandeau des changements en attente du planning se relit. */
export function useUpdatePlanTeamLink(planId: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, ...input }: { id: string; participates?: boolean; trainingIntensity?: ActiveRuleIntensity }) => matchesApi.updatePlanTeamLink(id, input),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["plan_team_links", planId] });
      void queryClient.invalidateQueries({ queryKey: ["pending-changes", planId] });
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Le DERNIER run de placement du club+saison : « un placement est-il en cours, quel est le
 * résultat du dernier ? ». Lu au montage de l'écran (et relu à chaque bascule Mercure, qui
 * invalide cette clé). Ouvert à tout membre. `staleTime` court : une relecture déclenchée par
 * le flux doit refetcher, pas servir un cache figé. */
export function usePlacementRun() {
  return useQuery({ queryKey: ["fixtures", "placement-run"], queryFn: matchesApi.getPlacementRun, staleTime: 5_000 });
}

/** « Placer automatiquement » (P1-4 PR D, rail ASYNCHRONE ADR-0003) — enfile un run (202) ou
 * répond « aucun match à placer » (200). L'invalidation de `placement-run` fait passer l'écran en
 * « en cours » dès l'acquittement ; la fin arrive par Mercure. Un 409 (placement déjà en cours)
 * remonte par `onError`. L'orchestration (toast de fin, affichage du résultat) vit dans
 * `CalendarPage`, qui lit le run. */
export function usePlaceMatches() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: matchesApi.placeMatches,
    // onSettled (succès ET erreur) : relire le run. Après un 202 l'écran passe en « en cours » ;
    // après un 409 (un run a démarré ailleurs) il DÉCOUVRE ce run et garde le bouton bloqué.
    onSettled: () => void queryClient.invalidateQueries({ queryKey: ["fixtures", "placement-run"] }),
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Dry-run — writes nothing server-side, so no invalidation. */
export function useAnalyzeFbiFixtures() {
  return useMutation({
    mutationFn: (file: File) => matchesApi.analyzeFbiFixtures(file),
    // Surface the backend's actionable message (missing columns, bad format…),
    // not a fixed label — same pattern as cockpit/queries.
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useImportFbiFixtures() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ file, mappings, decisions, venueMappings, venueChoices }: { file: File; mappings: matchesApi.FbiMapping[]; decisions?: matchesApi.DeviationDecision[]; venueMappings?: matchesApi.ImportVenueMapping[]; venueChoices?: matchesApi.ImportVenueChoice[] }) =>
      matchesApi.importFbiFixtures(file, mappings, decisions ?? [], venueMappings ?? [], venueChoices ?? []),
    onSuccess: () => {
      invalidateFixtures(queryClient);
      // The import persists the new Division↔team mappings as competitions.
      void queryClient.invalidateQueries({ queryKey: ["competitions"] });
      // RMM-4 — every deposit is dated: the freshness feed just moved.
      void queryClient.invalidateQueries({ queryKey: ["fbi-ingestions", "latest"] });
      // E2 — un import fait naître/déplacer des libellés de salle : l'inventaire
      // (bandeau des non appariés, écran d'appariement) doit se recalculer.
      void queryClient.invalidateQueries({ queryKey: VENUE_LABEL_INVENTORY_KEY });
    },
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** RMM-4 — la fraîcheur : le dernier dépôt FBI du club+saison. Lecture légère,
 * ouverte au Membre ; rafraîchie après chaque import (invalidation ci-dessus). */
export function useLatestFbiIngestion() {
  return useQuery({ queryKey: ["fbi-ingestions", "latest"], queryFn: matchesApi.getLatestFbiIngestion, staleTime: 60_000 });
}
