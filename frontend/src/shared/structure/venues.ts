import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";

import * as structureApi from "./api";

/**
 * Le gymnase, déclaré une seule fois pour tous les écrans (Wizard, Planning, Matchs) : la forme que
 * sert `VenueResource`. Lu sous une seule clé de cache, `venuesKey`, trié par nom.
 */
export interface Venue {
  id: string;
  name: string;
  color: string | null;
  canSplit: boolean;
  /** Numéro fédéral FFBB (ancre P2-20/P2-21) — null pour un gymnase saisi à la main. */
  externalRef?: string | null;
  /** P2-53 RMM-8 — adresse saisie (géocodée en lat/long via GET /api/geocode). null tant que non renseignée. */
  address?: string | null;
  /** GPS posé par une salle FFBB (P2-20) OU par le géocodage d'une adresse (P2-53). Chaînes numériques. */
  latitude?: string | null;
  longitude?: string | null;
  /**
   * P4-187b — libellés FBI/FFBB confirmés qui désignent ce gymnase (lecture seule,
   * jamais écrit par un PUT ; normalisé/dédupliqué côté serveur). L'API l'omet quand
   * vide → `listVenues` le ramène à `[]`.
   */
  externalLabels: string[];
}

export interface VenuePayload {
  name: string;
  color?: string | null;
  canSplit?: boolean;
  // Ancrage FFBB (P2-20) : posés quand le gymnase est créé depuis une
  // suggestion de salle — numéro fédéral + GPS, colonnes déjà en base.
  externalRef?: string | null;
  latitude?: string | null;
  longitude?: string | null;
  /** P2-53 RMM-8 — adresse saisie, posée par le géocodage de `VenuesStep`. null = inchangée (PUT partiel). */
  address?: string | null;
  /**
   * v2 cohérence canSplit — confirme une transition « terrain divisible » true→false alors que
   * des créneaux du gymnase accueillent 2 équipes ou plus. Sans elle, le backend refuse (422) ;
   * avec elle, il ramène ces créneaux à 1 et vide leurs réservations. Posée par la modale de
   * confirmation de `VenuesStep` uniquement.
   */
  confirmSplitCascade?: boolean;
}

export const venuesKey = ["structure", "venues"] as const;

/**
 * Ce qu'une écriture de gymnase périme aussi, lu par le Wizard : le contrôle de cohérence de
 * position (l'alerte doit tomber dès que les coordonnées sont corrigées), la matrice de trajet
 * (« Dissocier » efface les trajets du gymnase) et la grille de créneaux (supprimer un gymnase
 * emporte ses créneaux).
 */
const venueGeoCheckKey = ["wizard", "venue_geo_check"] as const;
const venueTravelTimesKey = ["wizard", "venue_travel_times"] as const;
const venueSlotsKey = ["wizard", "venue_slots"] as const;

export function useVenues({ enabled = true }: { enabled?: boolean } = {}) {
  return useQuery({ queryKey: venuesKey, queryFn: structureApi.listVenues, staleTime: 30_000, enabled });
}

export function useCreateVenue() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (body: VenuePayload) => structureApi.createVenue(body),
    // L'ajout est acquis au POST : la promesse d'invalidation n'est PAS renvoyée, sinon le rappel de
    // `VenuesStep` (vide le champ, referme l'accordéon) n'arriverait qu'après le refetch, et effacerait
    // le gymnase suivant déjà en cours de saisie.
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: venuesKey });
      void queryClient.invalidateQueries({ queryKey: venueGeoCheckKey });
    },
  });
}

export function useUpdateVenue() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, body }: { id: string; body: VenuePayload }) => structureApi.updateVenue(id, body),
    onSuccess: () =>
      Promise.all([
        queryClient.invalidateQueries({ queryKey: venuesKey }),
        queryClient.invalidateQueries({ queryKey: venueGeoCheckKey }),
        queryClient.invalidateQueries({ queryKey: venueTravelTimesKey }),
      ]).then(() => undefined),
  });
}

export function useDeleteVenue() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, confirm }: { id: string; confirm?: string }) => structureApi.deleteVenue(id, confirm),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: venuesKey });
      void queryClient.invalidateQueries({ queryKey: venueGeoCheckKey });
      void queryClient.invalidateQueries({ queryKey: venueSlotsKey });
    },
  });
}
