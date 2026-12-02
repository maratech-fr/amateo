import { keepPreviousData, useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useEffect, useState } from "react";

import { errorMessage } from "@/shared/lib/errorMessage";
import { generateCreatedVersion } from "@/features/planning/lib/generateCreatedVersion";
import { readState, type ReadState } from "@/shared/lib/readState";
import { useCanManage, useMe } from "@/shared/session/queries";
import { toast } from "@/shared/stores/toastStore";
import { updateVenue } from "@/shared/structure/api";
import { coachPlayersKey, teamCoachesKey, type TeamCoachRole } from "@/shared/structure/coaches";
import { type Team, teamsKey, useTeams } from "@/shared/structure/teams";
import { type Venue, type VenuePayload, venuesKey, useVenues } from "@/shared/structure/venues";
import { isScheduleStreamConnected, useScheduleStream } from "@/features/planning/lib/scheduleStream";

import { activeTeams, pausedTeamIds } from "./lib/activeLayer";
import { WIZARD_TEXTS } from "./texts";

import type { ConstraintPayload, SlotPayload, TeamImportOverride, VenueTravelTimePayload } from "./api";
import * as wizardApi from "./api";

/**
 * Le plan qu'une lecture ou une écriture vise à l'API : le plan nommé, sinon le planning de saison de la saison de
 * travail (`/api/me`). Côté écran, `null` désigne toujours le planning de saison ; l'API, elle, exige le plan visé,
 * planning de saison compris (lot 6, PR 8c). `undefined` tant que `/api/me` n'est pas lu : la lecture attend.
 */
function usePlanOrSeason(schedulePlanId: string | null | undefined): string | undefined {
  const seasonPlanId = useMe().data?.seasonPlan?.id;

  return schedulePlanId ?? seasonPlanId;
}

export function useSportCategories() {
  return useQuery({ queryKey: ["sport_categories"], queryFn: wizardApi.listSportCategories, staleTime: 300_000 });
}

export function usePriorityTiers() {
  return useQuery({ queryKey: ["priority_tiers"], queryFn: wizardApi.listPriorityTiers, staleTime: 300_000 });
}

// --- FFBB team import (P3-7) ---

/** Dry-run d'un dépôt FBI : la table des équipes du fichier. Aucune écriture, aucune invalidation. */
export function useAnalyzeTeamsImport() {
  return useMutation({
    mutationFn: ({ clubId, seasonId, file }: { clubId: string; seasonId: string; file: File }) =>
      wizardApi.analyzeTeamsImport(clubId, seasonId, file),
  });
}

/**
 * Import des lignes cochées. Au succès on invalide les équipes ET
 * `["sport_categories"]` : l'import fait naître les catégories sportives absentes, sans quoi le
 * sélecteur de catégorie du formulaire d'ajout ignorerait les nouvelles.
 */
export function useImportTeams() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ clubId, seasonId, file, rows, overrides }: { clubId: string; seasonId: string; file: File; rows: number[]; overrides: TeamImportOverride[] }) =>
      wizardApi.importTeams(clubId, seasonId, file, rows, overrides),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: teamsKey });
      void queryClient.invalidateQueries({ queryKey: ["sport_categories"] });
    },
  });
}

// --- Venues + slots (W2) ---

/** La grille du planning de saison. */
export function useVenueSlots() {
  const planId = usePlanOrSeason(null);
  return useQuery({ queryKey: ["wizard", "venue_slots", planId], queryFn: () => wizardApi.listVenueSlots(planId as string), enabled: undefined !== planId, staleTime: 30_000 });
}

/**
 * Les salles FFBB d'un CP (P2-20 — combobox de l'étape Gymnases). Désactivée
 * tant que le CP n'a pas 5 chiffres (le serveur refuserait de toute façon).
 * staleTime long : le référentiel des salles d'une commune ne bouge pas
 * pendant une session de saisie — une requête par commune consultée.
 */
export function useFfbbSalles(postalCode: string, enabled = true) {
  return useQuery({
    queryKey: ["wizard", "ffbb_salles", postalCode],
    queryFn: () => wizardApi.listFfbbSalles(postalCode),
    // `enabled` faux = désarmé (un Membre ne déclenche jamais d'appel FFBB sortant).
    enabled: enabled && /^\d{5}$/.test(postalCode),
    staleTime: 3_600_000,
    // Best-effort comme au register : la FFBB en panne ne doit ni retenter en
    // boucle ni faire du bruit — la saisie libre reste le chemin.
    retry: false,
  });
}

/** Salles proches du club (P2-21 lot D) — radius null = auto. Même profil best-effort que useFfbbSalles. */
export function useFfbbSallesProches(radiusKm: number | null, enabled = true) {
  return useQuery({
    queryKey: ["wizard", "ffbb_salles_proches", radiusKm],
    queryFn: () => wizardApi.listFfbbSallesProches(radiusKm),
    enabled,
    staleTime: 3_600_000,
    retry: false,
  });
}

/**
 * Retour Rillieux #20 — recherche d'une salle par son NOM dans TOUTE la FFBB (`/api/ffbb/salles?q=`),
 * en dernier recours quand le nom saisi n'est ni dans la commune ni à proximité. Active SEULEMENT à
 * partir de 3 caractères (même seuil que le serveur) et DÉBOUNCÉE (300 ms) : une frappe au clavier
 * ne lance pas une requête par caractère. Même profil best-effort que `useFfbbSalles` (`retry: false`,
 * `staleTime` de session — le référentiel des salles ne bouge pas pendant une saisie).
 */
export function useFfbbSallesByName(query: string) {
  const trimmed = query.trim();
  const [debounced, setDebounced] = useState(trimmed);
  useEffect(() => {
    const timer = setTimeout(() => setDebounced(trimmed), 300);
    return () => clearTimeout(timer);
  }, [trimmed]);
  return useQuery({
    queryKey: ["wizard", "ffbb_salles_by_name", debounced],
    queryFn: () => wizardApi.listFfbbSallesByName(debounced),
    enabled: debounced.length >= 3,
    staleTime: 3_600_000,
    retry: false,
  });
}

/**
 * Le contrôle de cohérence de position des gymnases FFBB (verdict SERVEUR). INVALIDÉ au succès de
 * toute écriture de gymnase : l'alerte « Position à vérifier » doit disparaître dès que le
 * gestionnaire corrige les coordonnées (collées ou relocalisées).
 */
const VENUE_GEO_CHECK_KEY = ["wizard", "venue_geo_check"] as const;

const invalidateVenueGeoCheck = (queryClient: ReturnType<typeof useQueryClient>): Promise<void> =>
  queryClient.invalidateQueries({ queryKey: VENUE_GEO_CHECK_KEY });

/**
 * Contrôle de cohérence de la position des gymnases rattachés à une salle FFBB (verdict serveur —
 * le front l'AFFICHE, il ne recalcule rien). `staleTime` de session : le référentiel FFBB/BAN ne
 * bouge pas pendant une saisie. Best-effort (`retry: false`) : management-only, un échec est muet.
 */
export function useVenueGeoCheck() {
  // Le contrôle interroge le géocodage (appel sortant serveur) : désarmé pour un Membre.
  const canManage = useCanManage();
  return useQuery({ queryKey: VENUE_GEO_CHECK_KEY, queryFn: wizardApi.geoCheckVenues, staleTime: Infinity, retry: false, enabled: canManage });
}

/**
 * P4-279 — géolocaliser un gymnase à l'étape « Gymnases » : même PUT partiel que `useUpdateVenue`
 * (mêmes invalidations), mais AU SUCCÈS un toast « Position enregistrée » confirme l'écriture.
 * Le toast vit AU NIVEAU HOOK (FRT-38 / `mutateOnErrorToastGuard`), jamais passé à
 * `mutate(vars, { onSuccess })`. Il ne redérive PAS « recalcul lancé » : le recalcul des trajets,
 * déclenché côté serveur par l'écriture géo, se signale par son flux Mercure (VenuesStep écoute
 * `useTravelStream` et toaste « Trajets recalculés. » au terminal). Les erreurs ont le même
 * traitement que `useUpdateVenue` : aucune `onError` locale, le filet global `MutationCache.onError`
 * les toaste une fois.
 */
export function useLocateVenue() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: VenuePayload }) => updateVenue(id, body),
    onSuccess: () => {
      toast.success(WIZARD_TEXTS.venuePositionSaved);
      return Promise.all([queryClient.invalidateQueries({ queryKey: venuesKey }), invalidateVenueGeoCheck(queryClient)]).then(() => undefined);
    },
  });
}

/**
 * P3-16 — l'impact d'une suppression, calculé par le serveur. Requête montée SEULEMENT quand
 * une suppression est en attente de confirmation (`id` non nul) : c'est une lecture par
 * entité, pas une donnée d'écran.
 *
 * ⚠ `staleTime: 0` DÉLIBÉRÉMENT : entre deux ouvertures de la modale, le club a pu changer.
 * Annoncer un impact périmé serait revenir au défaut qu'on corrige.
 */
export function useDeletionImpact(kind: wizardApi.DeletableKind, id: string | null) {
  return useQuery({
    queryKey: ["wizard", "deletion_impact", kind, id],
    queryFn: () => wizardApi.fetchDeletionImpact(kind, id ?? ""),
    enabled: null !== id,
    staleTime: 0,
    gcTime: 0,
  });
}

/**
 * Lot 6, PR 2 — les séances verrouillées que « Vider » / « Reprendre » la grille de la ligne `planVenueId` emporterait.
 * Lue seulement fenêtre ouverte (`null` = aucune lecture), relue à chaque ouverture (jamais servie du cache) ; l'écran
 * dit l'échec lui-même (`LoadErrorHint`, confirmation fermée) : pas de toast générique.
 */
export function useGridImpact(planVenueId: string | null) {
  return useQuery({
    queryKey: ["wizard", "grid_impact", planVenueId],
    queryFn: () => wizardApi.fetchGridImpact(planVenueId ?? ""),
    enabled: null !== planVenueId,
    staleTime: 0,
    gcTime: 0,
    meta: { ownsError: true },
  });
}

// --- Travel-time matrix + geocoding (P2-53 RMM-8) ---

const TRAVEL_TIMES_KEY = ["wizard", "venue_travel_times"] as const;

/** La matrice de trajet du club+saison courant (SeasonFilter serveur-side). */
export function useVenueTravelTimes() {
  return useQuery({ queryKey: TRAVEL_TIMES_KEY, queryFn: wizardApi.listVenueTravelTimes, staleTime: 30_000 });
}

export function useCreateVenueTravelTime() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: VenueTravelTimePayload) => wizardApi.createVenueTravelTime(body),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: TRAVEL_TIMES_KEY }),
    // FRT-27 — une minute saisie qui échoue (422/409/réseau) ne doit pas rater en
    // silence : la valeur affichée divergerait du serveur jusqu'au refetch. Toast,
    // patron du module matchs (matches/queries.ts).
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

export function useUpdateVenueTravelTime() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: VenueTravelTimePayload }) => wizardApi.updateVenueTravelTime(id, body),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: TRAVEL_TIMES_KEY }),
    // FRT-27 — cf. useCreateVenueTravelTime : un échec de mise à jour ne doit pas rester muet.
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** L'autofill IGN — remplit AUTO, préserve les MANUAL. Après coup la matrice est réinvalidée. */
export function useAutofillVenueTravelTimes() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: () => wizardApi.autofillVenueTravelTimes(),
    onSuccess: (result) => {
      void queryClient.invalidateQueries({ queryKey: TRAVEL_TIMES_KEY });
      // Sécurité H — un calcul déjà en cours n'a rien dispatché : on le dit (la modale, elle,
      // ne bascule pas en « Calcul en cours… » pour cette action).
      if (result.alreadyRunning) {
        toast.success("Un calcul de trajets est déjà en cours.");
      }
    },
  });
}

// `useGeocode` a migré dans la maison partagée `shared/hooks/useGeocode.ts` — ré-exporté pour
// les consommateurs wizard existants.
export { useGeocode } from "@/shared/hooks/useGeocode";

const TRAVEL_RULE_SETTING_KEY = ["wizard", "venue_travel_rule_setting"] as const;

/** Le levier d'intensité de la règle de trajet d'un plan, RÉSOLU (stocké OU défaut PREFERRED) ; `null` = le planning de saison. */
export function useTravelRuleSetting(schedulePlanId: string | null, enabled = true) {
  const planId = usePlanOrSeason(schedulePlanId);
  return useQuery({
    queryKey: [...TRAVEL_RULE_SETTING_KEY, schedulePlanId ?? "season", planId],
    queryFn: () => wizardApi.getTravelRuleSetting(planId as string),
    staleTime: 30_000,
    enabled: enabled && undefined !== planId,
  });
}

/** PUT du levier (cran OFF/PREFERRED/HARD + battement toléré + temps par défaut) ; sans plan nommé, le planning de saison. Réinvalide le levier après coup. */
export function useUpdateTravelRuleSetting() {
  const queryClient = useQueryClient();
  const seasonPlanId = usePlanOrSeason(null);
  return useMutation({
    mutationFn: (payload: wizardApi.VenueTravelRuleSettingPayload) => wizardApi.updateTravelRuleSetting({ ...payload, schedulePlanId: payload.schedulePlanId ?? seasonPlanId }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: TRAVEL_RULE_SETTING_KEY }),
    // FRT-27 — cf. useCreateVenueTravelTime : un échec du changement ne doit pas rester muet.
    onError: (error) => void errorMessage(error).then((message) => toast.error(message)),
  });
}

/** Un créneau de la grille du planning de saison. */
export function useCreateSlot() {
  const queryClient = useQueryClient();
  const seasonPlanId = usePlanOrSeason(null);
  return useMutation({
    mutationFn: (body: SlotPayload) => wizardApi.createSlot({ ...body, schedulePlanId: body.schedulePlanId ?? seasonPlanId }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["wizard", "venue_slots"] }),
  });
}

export function useUpdateSlot() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: SlotPayload }) => wizardApi.updateSlot(id, body),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["wizard", "venue_slots"] }),
  });
}

export function useDeleteSlot() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, confirm }: { id: string; confirm?: string }) => wizardApi.deleteSlot(id, confirm),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["wizard", "venue_slots"] }),
  });
}

// --- Occupations de gymnase : un moment où le gymnase n'est pas au club ---

/** Les occupations d'une couche : le planning de saison sans argument, sinon la grille de ce plan de période. */
export function useVenueOccupancies(schedulePlanId?: string) {
  const planId = usePlanOrSeason(schedulePlanId);
  return useQuery({
    queryKey: ["wizard", "venue_occupancies", schedulePlanId ?? "season", planId],
    queryFn: () => wizardApi.listVenueOccupancies(planId as string),
    enabled: undefined !== planId,
    staleTime: 30_000,
  });
}

/**
 * Après une écriture d'occupation : les listes des couches, et le compte du menu d'export du planning (sa clé à lui,
 * `["venue-occupancies", …]`) — la case « Afficher les occupations » suit aussitôt dans le même onglet. Toutes les
 * couches se relisent : une occupation porte le vrai plan, planning de saison compris, pas la clé de son lecteur.
 */
function invalidateOccupancies(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["wizard", "venue_occupancies"] });
  void queryClient.invalidateQueries({ queryKey: ["venue-occupancies"] });
}

/** Une occupation de la grille d'un plan de période, ou du planning de saison sans argument. */
export function useCreateVenueOccupancy(schedulePlanId?: string) {
  const queryClient = useQueryClient();
  const planId = usePlanOrSeason(schedulePlanId);
  return useMutation({
    mutationFn: (body: Omit<wizardApi.VenueOccupancyPayload, "schedulePlanId">) => wizardApi.createVenueOccupancy({ ...body, schedulePlanId: planId }),
    onSuccess: () => invalidateOccupancies(queryClient),
  });
}

export function useUpdateVenueOccupancy() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: Omit<wizardApi.VenueOccupancyPayload, "schedulePlanId"> }) => wizardApi.updateVenueOccupancy(id, body),
    onSuccess: () => invalidateOccupancies(queryClient),
  });
}

export function useDeleteVenueOccupancy() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => wizardApi.deleteVenueOccupancy(id),
    onSuccess: () => invalidateOccupancies(queryClient),
  });
}


// --- Period-editable structure (F1): slots + team overrides scoped to a period ---

export function usePeriodSlots(schedulePlanId: string | null) {
  return useQuery({
    queryKey: ["wizard", "period_slots", schedulePlanId],
    queryFn: () => wizardApi.listPeriodSlots(schedulePlanId as string),
    enabled: null !== schedulePlanId,
    staleTime: 30_000,
  });
}

/**
 * Les créneaux de la COUCHE qu'on est en train d'éditer : ceux du socle quand on
 * travaille la saison (`schedulePlanId` null), la grille que la période POSSÈDE quand
 * on travaille une période (#8 — copie du modèle de saison prise à la naissance du plan).
 *
 * Lire le socle depuis une période était sain tant que le backend unionnait les deux
 * couches. Il ne le fait plus : une réservation posée sur un créneau de saison absent
 * de la grille de la période devient un épinglage orphelin, et OrphanPinGuard refuse
 * alors DÉFINITIVEMENT de générer cette période (revue #8, round 4).
 */
export function useGridSlots(schedulePlanId: string | null) {
  const seasonal = useVenueSlots();
  const period = usePeriodSlots(schedulePlanId);

  return null === schedulePlanId ? seasonal : period;
}


// --- #8 : la ligne d'un gymnase dans une période (sa case, son masque) + les gestes de grille ---

/** La ligne d'un gymnase, vue par les écrans de période : décoché → `DISABLED`, fermeture levée → `BLANK`. */
function venueLineView(line: wizardApi.PlanVenue): wizardApi.VenuePeriodOverride {
  const mode = !line.participates ? "DISABLED" : line.closureLifted ? "BLANK" : null;

  return { id: line.id, schedulePlanId: line.schedulePlanId, venueId: line.venueId, mode, dayOverrides: line.dayOverrides };
}

/** Les lignes des gymnases d'un plan de période (`/api/plan_venues`), vues par les écrans de période. */
export function useVenuePeriodOverrides(schedulePlanId: string | null) {
  return useQuery({
    queryKey: ["wizard", "venue_period_overrides", schedulePlanId],
    queryFn: async () => (await wizardApi.listPlanVenues(schedulePlanId as string)).map(venueLineView),
    enabled: null !== schedulePlanId,
    staleTime: 30_000,
  });
}

/**
 * Un geste de grille refait la grille du gymnase côté serveur (« Vider » la vide, « Reprendre » la recopie). On invalide
 * donc les créneaux de la période EN PLUS des lignes — sans quoi l'écran affiche une grille que le serveur vient de
 * détruire, et le gestionnaire épingle sur des créneaux qui n'existent plus.
 */
function invalidatePeriodGrid(queryClient: ReturnType<typeof useQueryClient>, schedulePlanId: string | null): void {
  void queryClient.invalidateQueries({ queryKey: ["wizard", "venue_period_overrides", schedulePlanId] });
  void queryClient.invalidateQueries({ queryKey: ["wizard", "plan_venues", schedulePlanId] });
  void queryClient.invalidateQueries({ queryKey: ["wizard", "period_slots", schedulePlanId] });
  // Indispo informative (2026-08-18) : un changement de case OU de masque jour change
  // l'ÉTAT EFFECTIF que `/calendar-entries/{id}/conflicts` sert (`effectiveClosedWeekdays`,
  // `disabledVenueIds`). La rangée de coches jour et le bandeau LISENT cet endpoint — sans
  // l'invalider, ils resteraient périmés (la clé est par entryId, on invalide le préfixe).
  void queryClient.invalidateQueries({ queryKey: ["entry-conflicts"] });
  // Vider ou reprendre une grille supprime EN CASCADE les réservations du gymnase côté
  // serveur (VenuePeriodGrid::clear → purgeChildrenOfSlot). Sans invalider leur cache,
  // l'onglet « Réserver » et le récap montrent des épinglages fantômes, et le décompte de
  // la confirmation suivante ment (invariant n°4 — revue #8 PR-B).
  void queryClient.invalidateQueries({ queryKey: ["wizard", "reservations", schedulePlanId] });
  // « Vider » supprime aussi les occupations du gymnase pour la période, « Reprendre » les
  // recrée (nouveaux identifiants) : sans relire leur liste, l'écran garderait des blocs gris
  // supprimés et ouvrirait au clic une occupation qui n'existe plus. Le compte du menu d'export
  // du planning (sa propre clé) suit.
  void queryClient.invalidateQueries({ queryKey: ["wizard", "venue_occupancies", schedulePlanId] });
  void queryClient.invalidateQueries({ queryKey: ["venue-occupancies"] });
}

/** Écrit la ligne d'un gymnase de la période (masque de jours, fermeture levée) : écriture partielle, la grille n'est jamais touchée. */
export function useUpdatePeriodVenueLine(schedulePlanId: string | null) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: wizardApi.PlanVenuePayload }) => wizardApi.updatePlanVenue(id, body),
    onSuccess: () => invalidatePeriodGrid(queryClient, schedulePlanId),
  });
}

/** « Reprendre la grille du planning principal » sur la ligne du gymnase — destructif, confirmé côté UI. */
export function useResetVenuePeriodGrid(schedulePlanId: string | null) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (lineId: string) => wizardApi.resetPlanVenueGrid(lineId),
    onSuccess: () => invalidatePeriodGrid(queryClient, schedulePlanId),
  });
}

/** « Vider la grille » sur la ligne du gymnase — ACTION atomique, rejouable. Destructif, confirmé côté UI. */
export function useClearVenuePeriodGrid(schedulePlanId: string | null) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (lineId: string) => wizardApi.clearPlanVenueGrid(lineId),
    onSuccess: () => invalidatePeriodGrid(queryClient, schedulePlanId),
  });
}


export function useCreatePeriodSlot(schedulePlanId: string | null) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: Omit<SlotPayload, "schedulePlanId">) => wizardApi.createSlot({ ...body, schedulePlanId }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["wizard", "period_slots", schedulePlanId] }),
  });
}

export function useUpdatePeriodSlot(schedulePlanId: string | null) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: Omit<SlotPayload, "schedulePlanId"> }) => wizardApi.updateSlot(id, { ...body, schedulePlanId }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "period_slots", schedulePlanId] });
      // Déplacer un créneau change quelles réservations retombent dessus (et le déplacement
      // en supprime) — rafraîchir leur cache, comme les autres gestes de grille (round 2).
      void queryClient.invalidateQueries({ queryKey: ["wizard", "reservations", schedulePlanId] });
    },
  });
}

export function useDeletePeriodSlot(schedulePlanId: string | null) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, confirm }: { id: string; confirm?: string }) => wizardApi.deleteSlot(id, confirm),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "period_slots", schedulePlanId] });
      // Supprimer un créneau emporte ses réservations en cascade — même raison que
      // invalidatePeriodGrid (revue #8 PR-B).
      void queryClient.invalidateQueries({ queryKey: ["wizard", "reservations", schedulePlanId] });
    },
  });
}

/**
 * P2-15 — CE QUE LA PÉRIODE CONTIENT, pour l'UI.
 *
 * Le backend filtre déjà correctement (`PeriodConstraintSelector`, #340) : le solveur ne
 * voit ni les équipes mises en pause, ni les gymnases désactivés. L'UI, elle, lisait les
 * listes de SAISON — d'où « 49 équipes » annoncées au récap quand 6 sont cochées, et des
 * gymnases désactivés encore proposés dans les sélecteurs.
 *
 * ⚠ Ces hooks n'implémentent AUCUNE règle métier : ils APPLIQUENT un override déjà chargé
 * (`isActive` d'un `TeamPeriodOverride`, `mode DISABLED` d'un `VenuePeriodOverride`). Les
 * vraies règles — défauts par type de période, résolution des tags, héritage des
 * contraintes — restent côté serveur, et doivent y rester : c'est ce qui les distingue
 * d'un quatrième miroir (cf. P2-14, P3-19).
 *
 * La RÈGLE elle-même vit dans `lib/activeLayer.ts` (fonctions pures, testables sans
 * React — les tests d'écran mockent ces hooks et ne gardent donc que le câblage).
 *
 * `schedulePlanId` null = mode socle : la liste complète, inchangée.
 *
 * FAIL-CLOSED : tant que les overrides ne sont pas LUS, on ne masque RIEN — masquer sur une
 * lecture ratée ferait croire à une période plus petite qu'elle n'est (P4-20/P4-1).
 *
 * ⚠ `layerRead` rend les TROIS états de `readState`, pas un booléen (revue #342 round 2) :
 * le premier jet repliait `loading` sur `failed`, et l'écran criait « n'a pas pu être lu »
 * à CHAQUE ouverture d'une période, sur une lecture simplement en vol. Un faux rapport
 * d'erreur récurrent apprend au gestionnaire à ignorer le bandeau — exactement le jour où
 * la lecture échoue vraiment. Charger et échouer ne se disent pas de la même façon.
 */
/**
 * Indispo INFORMATIVE (2026-08-18) — les DEUX causes d'indisponibilité sont désormais des CHAMPS
 * SERVIS par `/calendar-entries/{id}/conflicts`, plus une union recomposée localement :
 *  - `disabledVenueIds` : gymnases DÉSACTIVÉS (mode DISABLED) — le serveur les calcule (avant :
 *    dérivés localement des overrides, `activeLayer.disabledVenueIds`) ;
 *  - `fullyClosedVenueIds` : gymnases ENTIÈREMENT fermés sur la fenêtre (indisponibilité déclarée).
 * Un gymnase de l'une ou l'autre liste ne SERT pas : retiré de la liste active, présent dans
 * `disabledIds`. Le front ne redérive RIEN (règle d'or) : l'appelant passe ce qu'il a LU des
 * conflits. Défauts `[]` = mode socle ou conflits pas encore lus (fail-closed : on ne masque rien
 * tant qu'on ne sait pas). Le `layerRead` reste porté par la lecture des overrides de la période
 * (le signal fail-closed : les réglages de la période sont-ils chargés ?).
 */
export function useActiveVenues(
  schedulePlanId: string | null,
  disabledVenueIds: Iterable<string> = [],
  fullyClosedVenueIds: Iterable<string> = [],
): { venues: Venue[]; disabledIds: Set<string>; layerRead: ReadState } {
  const all = useVenues();
  const overrides = useVenuePeriodOverrides(schedulePlanId);
  const venues = all.data ?? [];

  if (null === schedulePlanId) {
    return { venues, disabledIds: new Set(), layerRead: "ready" };
  }
  const layerRead = readState(overrides);
  if ("ready" !== layerRead) {
    return { venues, disabledIds: new Set(), layerRead };
  }
  // Union de DEUX champs SERVIS (désactivé + entièrement fermé) — plus aucune dérivation locale.
  const disabledIds = new Set<string>([...disabledVenueIds, ...fullyClosedVenueIds]);

  return { venues: venues.filter((v) => !disabledIds.has(v.id)), disabledIds, layerRead };
}

/** Le pendant équipes — même contrat, même fail-closed. @see useActiveVenues */
export function useActiveTeams(schedulePlanId: string | null): { teams: Team[]; pausedIds: Set<string>; layerRead: ReadState } {
  const all = useTeams();
  const overrides = useTeamPeriodOverrides(schedulePlanId);
  const teams = all.data ?? [];

  if (null === schedulePlanId) {
    return { teams, pausedIds: new Set(), layerRead: "ready" };
  }
  const layerRead = readState(overrides);
  if ("ready" !== layerRead) {
    return { teams, pausedIds: new Set(), layerRead };
  }
  const pausedIds = pausedTeamIds(overrides.data ?? []);

  return { teams: activeTeams(teams, pausedIds), pausedIds, layerRead };
}

/** Les lignes des équipes d'un plan de période (`/api/plan_teams`), vues par les écrans de période (`isActive` = la case). */
export function useTeamPeriodOverrides(schedulePlanId: string | null) {
  return useQuery({
    queryKey: ["wizard", "team_period_overrides", schedulePlanId],
    queryFn: async (): Promise<wizardApi.TeamPeriodOverride[]> =>
      (await wizardApi.listPlanTeams(schedulePlanId as string)).map((line) => ({
        id: line.id,
        schedulePlanId: line.schedulePlanId,
        teamId: line.teamId,
        isActive: line.participates,
        sessionsPerWeek: line.sessionsPerWeek,
        maxSessionsPerDay: line.maxSessionsPerDay,
        source: line.source,
      })),
    enabled: null !== schedulePlanId,
    staleTime: 30_000,
  });
}

// --- Lot 6 : les lignes d'un planning (équipes, gymnases), planning de saison compris ---

/**
 * Les lignes suivent l'ensemble des équipes : une équipe créée, importée ou supprimée relit les lignes (le serveur pose
 * celle d'une équipe neuve) sans allonger l'écriture de l'équipe ; la liste d'avant reste affichée le temps de la relecture.
 */
export function usePlanTeams(planId: string) {
  const teamIds = useTeams().data?.map((team) => team.id).sort().join(",");
  return useQuery({
    queryKey: ["wizard", "plan_teams", planId, teamIds],
    queryFn: () => wizardApi.listPlanTeams(planId),
    enabled: undefined !== teamIds,
    placeholderData: keepPreviousData,
    staleTime: 30_000,
    // Chaque écran qui les lit DIT l'échec lui-même (`LoadErrorHint` + « Réessayer ») : pas de toast générique.
    meta: { ownsError: true },
  });
}

/**
 * Lot 6, PR 8d — ce que décocher la ligne `planTeamId` fait dans son planning, compté par le serveur. Lue seulement quand
 * une ligne est visée ; jamais en cache entre deux décochages (le planning a pu changer), comme `useDeletionImpact`.
 * L'écran DIT l'échec lui-même (fenêtre, « Décocher » inactif) : pas de toast générique.
 */
export function usePlanTeamUncheckImpact(planTeamId: string | null) {
  return useQuery({
    queryKey: ["wizard", "plan_team_uncheck_impact", planTeamId],
    queryFn: () => wizardApi.fetchPlanTeamUncheckImpact(planTeamId ?? ""),
    enabled: null !== planTeamId,
    staleTime: 0,
    gcTime: 0,
    meta: { ownsError: true },
  });
}

/**
 * Lot 6, PR 8d — la même annonce, lue à la demande pour plusieurs lignes (un préréglage de période décoche plusieurs
 * équipes d'un coup) ; jamais en cache, l'écran dit l'échec lui-même.
 */
export function useFetchPlanTeamUncheckImpact() {
  const queryClient = useQueryClient();
  return (planTeamId: string) =>
    queryClient.fetchQuery({
      queryKey: ["wizard", "plan_team_uncheck_impact", planTeamId],
      queryFn: () => wizardApi.fetchPlanTeamUncheckImpact(planTeamId),
      staleTime: 0,
      gcTime: 0,
      meta: { ownsError: true },
    });
}

/** Écrit la ligne d'une équipe ; les réglages de période servis depuis ces lignes et le budget solo se relisent. */
export function useUpdatePlanTeam(planId: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body, confirmToken }: { id: string; body: wizardApi.PlanTeamPayload; confirmToken?: string }) => wizardApi.updatePlanTeam(id, body, confirmToken),
    onSuccess: (_line, { confirmToken }) => {
      // Un décochage confirmé a retiré des réservations de ce planning : leur liste se relit.
      if (undefined !== confirmToken) {
        void queryClient.invalidateQueries({ queryKey: ["wizard", "reservations"] });
      }
      void queryClient.invalidateQueries({ queryKey: ["wizard", "plan_teams", planId] });
      void queryClient.invalidateQueries({ queryKey: ["wizard", "team_period_overrides", planId] });
      invalidateSoloBudgets(queryClient);
    },
  });
}

/** Les lignes suivent l'ensemble des gymnases, pour la même raison que `usePlanTeams`. */
export function usePlanVenues(planId: string) {
  const venueIds = useVenues().data?.map((venue) => venue.id).sort().join(",");
  return useQuery({
    queryKey: ["wizard", "plan_venues", planId, venueIds],
    queryFn: () => wizardApi.listPlanVenues(planId),
    enabled: undefined !== venueIds,
    placeholderData: keepPreviousData,
    staleTime: 30_000,
    // Chaque écran qui les lit DIT l'échec lui-même (`LoadErrorHint` + « Réessayer ») : pas de toast générique.
    meta: { ownsError: true },
  });
}

/** Écrit la case d'un gymnase ; les réglages et l'état des gymnases servis depuis ces lignes se relisent. */
export function useUpdatePlanVenue(planId: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, participates }: { id: string; participates: boolean }) => wizardApi.updatePlanVenue(id, { participates }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "plan_venues", planId] });
      void queryClient.invalidateQueries({ queryKey: ["wizard", "venue_period_overrides", planId] });
      void queryClient.invalidateQueries({ queryKey: ["entry-conflicts"] });
    },
  });
}

// --- Coaches + links (W3) ---

/**
 * Un lien coach (rôle d'équipe ou « joue aussi dans ») change le radar « personne à deux endroits »
 * du planning en vigueur : l'encart de l'étape Coachs se rafraîchit dans la foulée (P4-269).
 */
const invalidateCoachLinks = (queryClient: ReturnType<typeof useQueryClient>, linkKey: readonly string[]): Promise<void> =>
  Promise.all([queryClient.invalidateQueries({ queryKey: linkKey }), queryClient.invalidateQueries({ queryKey: ["training", "placed-conflicts"] })]).then(() => undefined);

export function useCreateTeamCoach() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: { teamId: string; coachId: string; role: TeamCoachRole }) => wizardApi.createTeamCoach(body),
    onSuccess: () => invalidateCoachLinks(queryClient, teamCoachesKey),
  });
}

export function useDeleteTeamCoach() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => wizardApi.deleteTeamCoach(id),
    onSuccess: () => invalidateCoachLinks(queryClient, teamCoachesKey),
  });
}

export function useCreateCoachPlayer() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: { teamId: string; coachId: string; isActive: boolean }) => wizardApi.createCoachPlayer(body),
    onSuccess: () => invalidateCoachLinks(queryClient, coachPlayersKey),
  });
}

export function useDeleteCoachPlayer() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => wizardApi.deleteCoachPlayer(id),
    onSuccess: () => invalidateCoachLinks(queryClient, coachPlayersKey),
  });
}

// --- Constraints (W4) ---

/**
 * Les règles d'un planning, celles que sa génération lit (lot 6, PR 8b) : pour une période, ses copies et les règles
 * datées de son entrée et de sa mère (chacune dit `dated`, `calendarEntryId`, `copiedFromId`) ; `null` = le planning de
 * saison, ses règles permanentes. `enabled` faux coupe la lecture (un plan de période pas encore résolu).
 */
export function useWizardConstraints(planId: string | null, enabled = true) {
  return useQuery({
    queryKey: ["wizard", "constraints", "plan", planId],
    queryFn: () => wizardApi.listConstraints(null === planId ? { permanent: "1" } : { schedulePlanId: planId }),
    enabled,
    staleTime: 30_000,
    // L'écran qui les lit DIT l'échec lui-même (`LoadErrorHint` + « Réessayer ») : pas de toast générique.
    meta: { ownsError: true },
  });
}

/**
 * In period mode, list the period's dated constraints; else base-plan (permanent) constraints.
 *
 * P2-59 — le modèle FAIT/GENÈSE lit DEUX natures par deux appels : les GENÈSES d'une semaine
 * (`calendarEntryId` = la semaine) et les FAITS de sa mère (`calendarEntryId` = la mère). Une
 * entrée RACINE n'a pas de mère : l'appel « faits » est alors DÉSACTIVÉ (`enabled = false`) pour
 * ne pas retomber sur la clé « base » (contraintes permanentes de saison) — l'appelant écarte
 * de toute façon sa donnée, mais couper la requête évite un fetch inutile.
 */
export function useEntryConstraints(calendarEntryId?: string | null, enabled = true) {
  return useQuery({
    queryKey: ["wizard", "constraints", calendarEntryId ?? "base"],
    queryFn: () => wizardApi.listConstraints(calendarEntryId ? { calendarEntryId } : { permanent: "1" }),
    enabled,
    staleTime: 30_000,
  });
}

/**
 * Server-backed reservations (team→slot HARD pins) d'un planning : le planning de saison (`schedulePlanId` null), ou
 * un plan de période.
 *
 * `enabled` n'est PAS déductible de `schedulePlanId` : `null` y est AMBIGU — c'est le planning de saison, et aussi ce
 * que vaut un plan de période pas encore résolu. Sans ce drapeau, la fenêtre de chargement d'une période sert les
 * réservations DU PLANNING DE SAISON en les faisant passer pour celles de la période (récap faux, avertissements faux).
 * L'appelant tranche avec l'état de `usePeriodAnchor` — lui seul sait s'il est en mode période.
 */
export function useReservations(schedulePlanId?: string | null, enabled = true) {
  const planId = usePlanOrSeason(schedulePlanId);
  return useQuery({
    queryKey: ["wizard", "reservations", schedulePlanId ?? "base", planId],
    queryFn: () => wizardApi.listReservations({ schedulePlanId: planId as string }),
    enabled: enabled && undefined !== planId,
    staleTime: 30_000,
  });
}

/** Une réservation ; sans plan nommé, celle du planning de saison. */
export function useCreateReservation() {
  const queryClient = useQueryClient();
  const seasonPlanId = usePlanOrSeason(null);
  return useMutation({
    mutationFn: (body: wizardApi.ReservationPayload) => wizardApi.createReservation({ ...body, schedulePlanId: body.schedulePlanId ?? seasonPlanId }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "reservations"] });
      invalidateSoloBudgets(queryClient);
    },
  });
}

export function useDeleteReservation() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => wizardApi.deleteReservation(id),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "reservations"] });
      // Le verdict du Récap (blocages, lignes désignées) dépend des réservations : il se rafraîchit au retrait.
      void queryClient.invalidateQueries({ queryKey: ["wizard", "constraint_validation"] });
      invalidateSoloBudgets(queryClient);
    },
  });
}

/** P2-46 PR-3 — pose un groupe de mutualisation sur une case : UN appel au rail batch pour ses N réservations ; sans plan nommé, au planning de saison. */
export function useCreateGroupReservation() {
  const queryClient = useQueryClient();
  const seasonPlanId = usePlanOrSeason(null);
  return useMutation({
    mutationFn: (body: wizardApi.GroupReservationPayload) => wizardApi.createGroupReservation({ ...body, schedulePlanId: body.schedulePlanId ?? seasonPlanId }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "reservations"] });
      invalidateSoloBudgets(queryClient);
    },
  });
}

/**
 * Les BLOCS de mutualisation (P2-51) d'un planning — le planning de saison (`schedulePlanId` null) ou un plan de
 * période. Même patron que `useReservations`, y compris l'ambiguïté du `null` (`enabled` non déductible de
 * `schedulePlanId`). Le serveur ne sert que les blocs du planning lu.
 */
export function useSharedTrainingBlocks(schedulePlanId?: string | null, enabled = true) {
  const planId = usePlanOrSeason(schedulePlanId);
  return useQuery({
    queryKey: ["wizard", "shared_training_blocks", schedulePlanId ?? "base", planId],
    queryFn: () => wizardApi.listSharedTrainingBlocks({ schedulePlanId: planId as string }),
    enabled: enabled && undefined !== planId,
    staleTime: 30_000,
  });
}

/** Un bloc ; sans plan nommé, celui du planning de saison. */
export function useCreateSharedTrainingBlock() {
  const queryClient = useQueryClient();
  const seasonPlanId = usePlanOrSeason(null);
  return useMutation({
    mutationFn: (body: wizardApi.SharedTrainingBlockPayload) => wizardApi.createSharedTrainingBlock({ ...body, schedulePlanId: body.schedulePlanId ?? seasonPlanId }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "shared_training_blocks"] });
      invalidateSoloBudgets(queryClient);
    },
    // Le panneau affiche le refus dans le formulaire : ce hook garde son erreur, pas de toast en plus.
    onError: () => undefined,
  });
}

export function useUpdateSharedTrainingBlock() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: { teamIds: string[]; commonSessions: number; label?: string | null } }) => wizardApi.updateSharedTrainingBlock(id, body),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "shared_training_blocks"] });
      invalidateSoloBudgets(queryClient);
    },
    // Le panneau affiche le refus dans le formulaire : ce hook garde son erreur, pas de toast en plus.
    onError: () => undefined,
  });
}

export function useDeleteSharedTrainingBlock() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => wizardApi.deleteSharedTrainingBlock(id),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["wizard", "shared_training_blocks"] });
      invalidateSoloBudgets(queryClient);
    },
  });
}

/**
 * P2-60 — le budget de réservation individuelle par équipe (résidu R(T), posées, appartenance à un
 * bloc), servi par le backend. Même patron que `useSharedTrainingBlocks`, y compris l'ambiguïté du
 * `null` (`enabled` non déductible de `schedulePlanId`). Le sélecteur de Réservation l'AFFICHE : le
 * front n'invente pas la règle « s'entraîne uniquement en groupe ».
 */
export function useTeamSoloBudgets(schedulePlanId?: string | null, enabled = true) {
  const planId = usePlanOrSeason(schedulePlanId);
  return useQuery({
    queryKey: ["wizard", "team_solo_budgets", schedulePlanId ?? "base", planId],
    queryFn: () => wizardApi.listTeamSoloBudgets(planId as string),
    enabled: enabled && undefined !== planId,
    staleTime: 30_000,
  });
}

/**
 * P2-60 — invalide le budget solo après TOUT geste qui déplace R(T) : réservation individuelle
 * (create/delete), réservation de groupe, déclaration/édition/suppression d'un bloc, et override de
 * séances de période (change S(T), donc le résidu). Clé ciblée (patron `invalidateConstraints`),
 * jamais une famille entière.
 */
function invalidateSoloBudgets(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["wizard", "team_solo_budgets"] });
}

export function useWizardTeamTags() {
  return useQuery({ queryKey: ["wizard", "team_tags"], queryFn: wizardApi.listTeamTags, staleTime: 30_000 });
}

export function useWizardTeamTagAssignments() {
  return useQuery({ queryKey: ["wizard", "team_tag_assignments"], queryFn: wizardApi.listTeamTagAssignments, staleTime: 30_000 });
}

// P2-22 D7 — une contrainte DATÉE (fermeture de gymnase) modifie les `closures` servies par
// /calendar-entries/{id}/conflicts. La grille de la période lit cet endpoint : sans invalider
// ["entry-conflicts"], elle reste périmée après la saisie/suppression d'une fermeture.
function invalidateConstraints(queryClient: ReturnType<typeof useQueryClient>): void {
  void queryClient.invalidateQueries({ queryKey: ["wizard", "constraints"] });
  void queryClient.invalidateQueries({ queryKey: ["entry-conflicts"] });
}

export function useCreateConstraint() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: ConstraintPayload) => wizardApi.createConstraint(body),
    onSuccess: () => invalidateConstraints(queryClient),
  });
}

export function useUpdateConstraint() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: ConstraintPayload }) => wizardApi.updateConstraint(id, body),
    onSuccess: () => invalidateConstraints(queryClient),
  });
}

export function useDeleteConstraint() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (id: string) => wizardApi.deleteConstraint(id),
    onSuccess: () => invalidateConstraints(queryClient),
  });
}

/**
 * « Reprendre les règles du planning de saison » dans une période (lot 6, PR 8b) : ses règles et ses passerelles
 * redeviennent celles du planning de saison en vigueur ; les deux lectures se relisent.
 */
export function useRetakeSeasonRules(planId: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: () => wizardApi.retakeSeasonRules(planId),
    onSuccess: () => {
      toast.success(WIZARD_TEXTS.retakeSeasonRulesDone);
      invalidateConstraints(queryClient);
      void queryClient.invalidateQueries({ queryKey: ["team_links", planId] });
    },
  });
}

// --- Implicit "well-being" rules, adjustable (P2-28) — scoped season / period (PR2) ---

/**
 * Les 4 règles bien-être RÉSOLUES (défauts inclus) pour la PORTÉE courante : saison (`null`) ou la
 * copie d'un plan de période (un UUID).
 *
 * ⚠ La portée entre dans la CLÉ DE CACHE (`… ?? "season"`) — sans quoi le cache de saison et celui
 * d'une période se contamineraient l'un l'autre (le panneau afficherait les valeurs de l'autre en
 * basculant). Même patron que `useReservations`/`useSharedTrainingBlocks`.
 */
export function useImplicitRuleSettings(schedulePlanId: string | null = null) {
  const planId = usePlanOrSeason(schedulePlanId);
  return useQuery({
    queryKey: ["wizard", "implicit_rule_settings", schedulePlanId ?? "season", planId],
    queryFn: () => wizardApi.listImplicitRuleSettings(planId as string),
    enabled: undefined !== planId,
    staleTime: 30_000,
  });
}

/** PUT d'un réglage. La portée voyage dans le CORPS, planning de saison compris. */
export function useUpdateImplicitRuleSetting(schedulePlanId: string | null = null) {
  const queryClient = useQueryClient();
  const planId = usePlanOrSeason(schedulePlanId);
  return useMutation({
    mutationFn: ({ ruleKey, body }: { ruleKey: string; body: wizardApi.ImplicitRuleSettingPayload }) => wizardApi.updateImplicitRuleSetting(ruleKey, { ...body, schedulePlanId: planId }),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["wizard", "implicit_rule_settings", schedulePlanId ?? "season"] }),
  });
}

/**
 * « Réinitialiser » une règle : DELETE par clé (`?schedulePlanId=`). Planning de saison → suppression (retour au
 * défaut) ; plan de période → le serveur RE-COPIE la valeur de saison.
 */
export function useResetImplicitRuleSetting(schedulePlanId: string | null = null) {
  const queryClient = useQueryClient();
  const planId = usePlanOrSeason(schedulePlanId);
  return useMutation({
    mutationFn: (ruleKey: string) => wizardApi.resetImplicitRuleSetting(ruleKey, planId as string),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["wizard", "implicit_rule_settings", schedulePlanId ?? "season"] }),
  });
}

// --- Recap + generate (W5) ---

export function useConstraintValidation(enabled: boolean, calendarEntryId?: string | null) {
  return useQuery({
    queryKey: ["wizard", "constraint_validation", calendarEntryId ?? "base"],
    queryFn: () => wizardApi.validateConstraints(calendarEntryId ?? undefined),
    enabled,
    staleTime: 0,
  });
}

/**
 * Follow a schedule's status while it is queued/generating; stops once terminal.
 * FRT-04 : le flux Mercure pousse l'avancement et invalide ce cache ; le poll ne
 * meurt pas (publieur best-effort), il ralentit tant que le flux est connecté.
 */
export function useScheduleStatus(id: string | null) {
  const query = useQuery({
    queryKey: ["wizard", "schedule_status", id],
    queryFn: () => wizardApi.getSchedule(id ?? ""),
    enabled: null !== id,
    // Lot C PR-2 : son premier fetch vit SOUS GenerationWaiting — le voiler par-dessus clignoterait.
    meta: { veil: false },
    refetchInterval: (query) => {
      const status = query.state.data?.status;
      if ("PENDING" !== status && "GENERATING" !== status) {
        return false;
      }

      return isScheduleStreamConnected() ? 15_000 : 2500;
    },
  });
  const status = query.data?.status;
  useScheduleStream(null !== id && ("PENDING" === status || "GENERATING" === status));

  return query;
}

/**
 * Create a fresh schedule then queue its generation; resolves to the schedule id.
 * Reservations are NO LONGER materialised here — they are persisted server-side
 * (Reservation entity) and gathered by the backend at build time (base/overlay),
 * so they survive reloads and are seedable by fixtures.
 */
export function useLaunchGeneration() {
  const queryClient = useQueryClient();
  return useMutation({
    // Lot C PR-2 : rend 202 puis passe la main à GenerationWaiting — exempté du voile bloquant.
    meta: { veil: false },
    mutationFn: async ({
      schedulePlanId,
      existingScheduleId,
    }: {
      schedulePlanId?: string;
      existingScheduleId?: string;
    }) => {
      // Period mode reuses the entry's existing overlay schedule (regenerate);
      // otherwise create a fresh version under its plan (base plan, or first overlay).
      if (undefined !== existingScheduleId) {
        await wizardApi.generateSchedule(existingScheduleId);
        return existingScheduleId;
      }
      const scheduleId = (await wizardApi.createSchedule(schedulePlanId)).id;
      await generateCreatedVersion(scheduleId, wizardApi.generateSchedule, wizardApi.deleteSchedule);
      return scheduleId;
    },
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["schedules"] }),
  });
}

/**
 * P2-44 (ADR-0004) — « Partir du planning de saison » : transcrit la version pointée du socle vers
 * la V1 d'un plan de PÉRIODE vierge, SANS solveur. On invalide la liste des versions ET le
 * calendrier : l'écran embarqué atterrit alors sur la nouvelle V1 (règle « embarqué = la plus
 * récente »). Le résultat porte la liste « à replacer », que l'appelant garde pour l'afficher.
 */
export function useTranscribeFromSocle() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (schedulePlanId: string) => wizardApi.transcribeFromSocle(schedulePlanId),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: ["schedules"] });
      void queryClient.invalidateQueries({ queryKey: ["calendar-entries"] });
    },
  });
}
