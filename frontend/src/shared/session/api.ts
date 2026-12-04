/**
 * La SESSION — l'utilisateur courant, son club, sa saison, son plan — vit dans
 * `shared/`, pas chez `features/auth/`. Elle est consommée par `app/` (garde,
 * bandeaux, sélecteur de saison) ET par quatre modules `shared/` (`lib/socle`,
 * `hooks/useApplyClubTheme`, `hooks/useApplySimulatedClock`, `credits/useCredits`) :
 * c'était la plus grosse remontée `shared/ → features/` de l'audit AUD-FRT-21
 * (P4-123). Ce qui est lu de partout est du SOCLE, pas d'une feature.
 *
 * Le module est scindé api / queries (couture de mock D-31) : les tests mockent
 * les HOOKS (`@/shared/session/queries`) sans jamais charger la couche réseau —
 * `getMe` et les types de réponse restent ici, isolés du hook qui les appelle.
 *
 * Ce module ne porte QUE la session (`me`). L'authentification proprement dite —
 * login / register / logout / memberships / approbations — reste chez
 * `features/auth/` : ce sont des gestes de la feature auth, pas du socle partagé.
 */
import { api } from "@/shared/api/client";
import type { MembershipStatus } from "@/shared/stores/authStore";

export interface MeSeason {
  id: string;
  name: string;
  startDate: string;
  endDate: string;
  isCurrent: boolean;
  isReadonly: boolean;
  /** Saison quittée vidée de ses contacts par la tâche de nuit (téléphones, e-mails, adresses). */
  contactsCleared: boolean;
}

/** THE season's plan and where it stands (ADR-0002). See `MeResponse.seasonPlan`. */
export interface MeSeasonPlan {
  id: string;
  name: string;
  chosenScheduleId: string | null;
  hasFinishedVersion: boolean;
}

/**
 * P1-3 — droits de l'offre EFFECTIVE du club, calculés SERVEUR (PlanEntitlements)
 * et servis tels quels : le front n'en RECALCULE aucun (piège P2-8). `creditsMax`
 * n'est non-null qu'en Découverte bridée (pool de sorties actif) — null en
 * payant/bêta/démo, et c'est LE drapeau « faut-il afficher les mécanismes de
 * crédits ? ». Les booléens `can*` sont les seuls juges du « peut-on encore
 * sortir ? » ; `creditsMax - creditsUsed` n'est qu'un affichage.
 */
export interface ClubEntitlements {
  planCode: string;
  planName: string;
  /** Palier de l'offre payante pour la saison lue (`palier-1`…) ; null pour Découverte et la bêta. */
  tierCode: string | null;
  /** Plafond d'équipes du palier (null = aucun : Découverte, bêta, palier 3). */
  maxTeams: number | null;
  teamsUsed: number;
  /** Taille du pool de crédits ; null hors Découverte bridée. */
  creditsMax: number | null;
  creditsUsed: number;
  canGenerate: boolean;
  canPlaceMatches: boolean;
  canExportPdf: boolean;
  seasonTransition: boolean;
  /** Message du dépassement de palier (sorties suspendues), servi tel quel ; null sans dépassement. */
  teamCapMessage: string | null;
}

/** FFBB institutional contact block (lot C) — league or committee. */
export interface FfbbOrganisme {
  name: string;
  address: string | null;
  postalCode: string | null;
  city: string | null;
  phone: string | null;
  email: string | null;
  logoUrl: string | null;
  website: string | null;
}

export interface MeResponse {
  id: string;
  email: string;
  /** P4-74 — adresse en attente de confirmation (le compte garde son adresse actuelle). null = aucune. */
  pendingEmail: string | null;
  firstName: string;
  lastName: string;
  /**
   * SEC-28 — ce compte est un compte de DÉMONSTRATION : il ne peut ni changer de
   * prénom/nom, d'e-mail ou de mot de passe, ni se supprimer (le backend refuse ces
   * gestes en 403). Le profil désactive alors ces actions et l'explique.
   */
  isDemo: boolean;
  membershipStatus: MembershipStatus;
  role: string | null;
  /**
   * P3-4 : la demande de CRÉATION du club (la plus récente) — null dès qu'un membership existe.
   * `superseded` : le club existait déjà, la demande est devenue une adhésion transmise à ses
   * gestionnaires ; `cancelled` (compte effacé) n'est jamais servi, mais fait partie du contrat.
   */
  clubRequest: {
    status: "pending" | "approved" | "refused" | "expired" | "superseded" | "cancelled";
    clubName: string;
    ara: string;
    clubEmailKnown: boolean;
  } | null;
  /**
   * P4-301 — échéance (Y-m-d) de suppression d'un compte sans club (préavis + 30 j).
   * null si aucun préavis n'est en cours ou si le compte est actif. La salle d'attente
   * l'affiche à un désactivé / orphelin / refusé pour dire la date butoir.
   */
  accountDeletionScheduledFor?: string | null;
  /**
   * Chantier Membre (PR 3) — la demande du Membre à devenir gestionnaire de son club courant,
   * calculée par le SERVEUR (null : aucune demande, ou compte gestionnaire). `pending` : auprès des
   * gestionnaires ; `club_pending` : à l'adresse officielle du club (club sans gestionnaire, ou
   * `escalated` après 14 jours sans réponse — `since` est alors la date de transmission) ;
   * `expired` : l'adresse officielle n'a pas répondu (renvoyable) ; `refused` : refus officiel,
   * renouvelable à partir de `until`. Dates RFC 3339.
   */
  managerRequest?: {
    status: "pending" | "club_pending" | "expired" | "refused";
    since: string;
    escalated: boolean;
    until?: string;
    clubEmailKnown?: boolean;
  } | null;
  /** Les clubs dont ce compte est le SEUL gestionnaire actif (ils fermeraient s'il partait). */
  soleManagerClubs?: { id: string; name: string }[];
  club: {
    id: string;
    name: string;
    /** Nom COURT (libellé d'e-mail) — null = repli sur le nom long. Saisi dans la fiche club. */
    shortName: string | null;
    onboardingCompleted: boolean;
    /** P4-271 — modèle de week-end sur deux semaines (A/B) : aide visuelle « Semaine type ». */
    weekendAlternates: boolean;
    logoUrl: string | null;
    accentColor: string | null;
    accentColorDark: string | null;
    accentPalette: string[] | null;
    schoolZone: string | null;
    /** P2-21 lot A — vérité serveur : les équipes viennent de l'import FFBB. */
    ffbbTeamsImported?: boolean;
    /** P4-16/P2-4 — « aujourd'hui » simulé d'un club démo (null = horloge réelle). */
    simulatedToday?: string | null;
    /** Vrai pour un club de DÉMONSTRATION (is_demo) — la pastille « Démo » de l'en-tête s'y adosse. */
    isDemo: boolean;
    league: string | null;
    ffbbClubCode: string | null;
    committeeCode: string | null;
    contactPhone: string | null;
    contactEmail: string | null;
    address: string | null;
    // FFBB autofill (lot C): institutional club data + shared league/committee blocks.
    postalCode: string | null;
    city: string | null;
    website: string | null;
    latitude: number | null;
    longitude: number | null;
    ffbbCommittee: FfbbOrganisme | null;
    ffbbLeague: FfbbOrganisme | null;
    /** P1-3 — droits de l'offre effective ; absent tant qu'aucune saison n'est résolue. */
    entitlements?: ClubEntitlements;
    /**
     * Date (Y-m-d) d'effacement du club quand il n'a PLUS de gestionnaire actif — null dès qu'un
     * gestionnaire est actif. Le bandeau `ClubClosingBanner` l'annonce sur chaque écran.
     */
    closingOn?: string | null;
  } | null;
  /**
   * THE season's plan (ADR-0002) for the SELECTED season (X-Season-Id), else the
   * current one — the single seam onto "where is this season at?".
   *
   * `chosenScheduleId` = the version the manager settled on; it IS the season's
   * calendar, and null means the plan is still an espace de travail.
   * `hasFinishedVersion` = the club has generated at least once, which is what
   * unlocks the cockpit — independent of the pointer, so reopening a plan does
   * not throw the manager back into the guided wizard.
   *
   * null only for a season with no plan row at all: every creation path provisions
   * one, so treat it as an empty plan rather than a special case.
   */
  seasonPlan: MeSeasonPlan | null;
  hasGenerated: boolean;
  /** All the club's seasons, startDate ASC. */
  seasons: MeSeason[];
  currentSeasonId: string | null;
  /**
   * Date (Y-m-d) d'ouverture de la préparation de la saison suivante, à l'horloge du club : le
   * serveur refuse la bascule avant. Null sans saison en cours. Aucun verdict « ouvert » :
   * paiement et offre restent des refus distincts, dits au moment du geste.
   */
  seasonPreparationOpensOn: string | null;
}

export function getMe(): Promise<MeResponse> {
  return api.get("me").json();
}

/**
 * Pose (`{date}`) ou relâche (`{clear:true}`) l'horloge simulée du club COURANT — réservé
 * aux comptes de DÉMONSTRATION (le serveur refuse 403 un vrai club), posé par le gestionnaire
 * depuis le widget d'en-tête. Le tenant est résolu côté serveur (JWT), jamais envoyé.
 */
export function setClubClock(body: { date: string } | { clear: true }): Promise<{ simulatedToday: string | null }> {
  return api.post("club/clock", { json: body }).json();
}

/** Réponse d'une demande à devenir gestionnaire (`POST /api/memberships/me/manager-request`). */
export interface ManagerRequestResponse {
  status: "pending" | "club_pending";
  since: string;
  clubEmailKnown?: boolean;
}

/**
 * Chantier Membre (PR 3) — un Membre ACTIF demande à devenir gestionnaire de son club courant
 * (club géré : ses gestionnaires décident ; club sans gestionnaire : l'adresse officielle).
 */
export function requestManagerRole(): Promise<ManagerRequestResponse> {
  return api.post("memberships/me/manager-request").json();
}

/** Le Membre annule sa demande (204). */
export async function cancelManagerRequest(): Promise<void> {
  await api.delete("memberships/me/manager-request");
}
