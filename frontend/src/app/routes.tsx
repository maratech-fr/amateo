import { redirect, type RouteObject } from "react-router";

import { AppLayout } from "@/app/AppLayout";
import { AuthGuard } from "@/app/AuthGuard";
import { NotFoundPage } from "@/app/NotFoundPage";
import { RootShell } from "@/app/RootShell";
import { RouteErrorBoundary } from "@/app/RouteErrorBoundary";
import { AdminGuard } from "@/features/admin/AdminGuard";
import { LoginPage } from "@/features/auth/LoginPage";
import { FullPageSpinner } from "@/shared/components/ui/spinner";

/**
 * Découpage du bundle (P4-6) — un chunk unique de 834 kB partait à CHAQUE
 * première visite : console superadmin et wizard compris, y compris pour un
 * coach qui n'ouvre qu'une page publique de doléances.
 *
 * Reste EAGER ce qui sert au premier rendu du chemin d'entrée : `LoginPage`, le
 * garde d'auth et le shell applicatif. Tout le reste part en `lazy` de route —
 * react-router gère l'attente (pas de Suspense à câbler), et le chunk d'une
 * route jamais visitée n'est jamais téléchargé.
 *
 * Les gros gains : `/admin` (console superadmin — un gestionnaire de club ne
 * l'ouvre jamais), `/wizard` (la plus grosse feature), `/doleances/:token`
 * (page publique sans login : le coach n'a besoin de rien d'autre).
 *
 * Découper impose trois filets, sans lesquels le gain se paie en pannes muettes :
 *  - `errorElement` — un chunk 404 (déploiement pendant la session) remplaçait
 *    TOUTE l'app par l'écran anglais non stylé du router, invisible de Sentry ;
 *  - `HydrateFallback` — sans lui, react-router rend `null` : page BLANCHE à
 *    chaque ouverture directe ou F5 d'une route lazy ;
 *  - un indicateur d'attente (`useNavigation`, cf. AppLayout) — sinon un clic de
 *    navigation ne produit AUCUN retour tant que le chunk n'est pas là.
 *
 * Les GARDES restent eager (`AuthGuard`, `AdminGuard`) : leur code doit être là
 * pour décider. ⚠ Cela n'empêche PAS le téléchargement des chunks enfants : le
 * data router résout le `lazy` de TOUTES les routes appariées avant d'en rendre
 * une seule, donc un visiteur anonyme sur `/planning` télécharge la page avant
 * d'être redirigé vers `/login`. Ce n'est pas une fuite (ce JS est public et sans
 * donnée), c'est de la bande passante pour un cas rare — l'éviter demanderait de
 * dupliquer la décision d'auth dans un `loader` par route, ce qui remettrait la
 * garde à deux endroits. Compromis assumé, pas propriété acquise.
 */
// Exporté pour le NR des filets (router.test.tsx) : la présence de `errorElement`
// et `HydrateFallback` ne casse aucun test de page si elle disparaît.
export const routes: RouteObject[] = [
  {
    // Route racine technique : aucune UI propre, elle porte les filets de TOUT
    // l'arbre — l'attente de navigation (RootShell) et l'erreur de route (une
    // erreur remonte au parent le plus proche qui en déclare une).
    element: <RootShell />,
    errorElement: <RouteErrorBoundary />,
    HydrateFallback: FullPageSpinner,
    children: [
      { path: "/login", element: <LoginPage /> },
      {
        path: "/admin/login",
        lazy: async () => ({ Component: (await import("@/features/admin/AdminLoginPage")).AdminLoginPage }),
      },
      {
        path: "/admin",
        element: <AdminGuard />,
        children: [
          {
            lazy: async () => ({ Component: (await import("@/features/admin/AdminShell")).AdminShell }),
            children: [
              {
                index: true,
                lazy: async () => ({ Component: (await import("@/features/admin/AdminDashboardPage")).AdminDashboardPage }),
              },
            ],
          },
          // Hors du shell LAZY : une URL admin inconnue ne doit pas télécharger la
          // console entière. Une vraie 404 (P5-14, EAGER, écran minuscule) plutôt
          // qu'une téléportation muette ; geste « Retour à la console » → /admin. Pas
          // de « Contacter le support » ici : l'admin a une identité séparée, sans
          // canal de signalement de club.
          { path: "*", element: <NotFoundPage homeTo="/admin" homeLabel="Retour à la console" showSupport={false} /> },
        ],
      },
      {
        path: "/register",
        lazy: async () => ({ Component: (await import("@/features/auth/RegisterPage")).RegisterPage }),
      },
      {
        path: "/forgot-password",
        lazy: async () => ({ Component: (await import("@/features/auth/ForgotPasswordPage")).ForgotPasswordPage }),
      },
      {
        path: "/reset-password/:token",
        lazy: async () => ({ Component: (await import("@/features/auth/ResetPasswordPage")).ResetPasswordPage }),
      },
      {
        path: "/verify-email/:token",
        lazy: async () => ({ Component: (await import("@/features/auth/VerifyEmailPage")).VerifyEmailPage }),
      },
      {
        // P4-74 — confirmer un changement d'e-mail (le token du lien reçu à la
        // nouvelle adresse est l'identité ; la bascule a lieu ici).
        path: "/confirm-email/:token",
        lazy: async () => ({ Component: (await import("@/features/auth/ConfirmEmailChangePage")).ConfirmEmailChangePage }),
      },
      {
        // P3-4 PR C — page PUBLIQUE d'approbation de création de club (le token
        // du mail officiel FFBB est l'identité, pas de compte).
        path: "/club-approval/:token",
        lazy: async () => ({ Component: (await import("@/features/auth/ClubApprovalPage")).ClubApprovalPage }),
      },
      {
        // P4-299 — page PUBLIQUE d'invitation (le token du mail EST l'identité de
        // l'adresse ; pas de session requise — le porteur crée son compte ou se connecte).
        path: "/invitation/:token",
        lazy: async () => ({ Component: (await import("@/features/auth/InvitationPage")).InvitationPage }),
      },
      {
        path: "/waiting",
        lazy: async () => ({ Component: (await import("@/features/auth/WaitingApprovalPage")).WaitingApprovalPage }),
      },
      {
        path: "/confidentialite",
        lazy: async () => ({ Component: (await import("@/features/legal/PrivacyPage")).PrivacyPage }),
      },
      // #10 C2 — page publique SANS login : le coach saisit ses disponibilités via son
      // lien personnel. Route plate, hors AuthGuard (aucune session requise).
      {
        path: "/doleances/:token",
        lazy: async () => ({ Component: (await import("@/features/coach-wishes/PublicWishPage")).PublicWishPage }),
      },
      {
        element: <AuthGuard />,
        children: [
          {
            // #10 D2 — aperçu coach par coach d'une campagne : page AUTHENTIFIÉE mais
            // STANDALONE (hors AppLayout, pas de chrome cockpit) — elle rend le formulaire
            // public en lecture seule. Le GET /preview authentifié tient lieu d'identité.
            path: "/doleances/apercu/:campaignId",
            lazy: async () => ({ Component: (await import("@/features/coach-wishes/PreviewWishPage")).PreviewWishPage }),
          },
          {
            element: <AppLayout />,
            // Filet IMBRIQUÉ : sans lui, l'échec du chunk d'UNE page démontait
            // l'en-tête, la navigation et les bandeaux — pour une panne réseau
            // passagère, avec le rechargement complet pour unique issue.
            errorElement: <RouteErrorBoundary />,
            children: [
          {
            path: "/",
            lazy: async () => ({ Component: (await import("@/features/cockpit/CockpitPage")).CockpitPage }),
          },
          {
            path: "/planning",
            lazy: async () => ({ Component: (await import("@/features/planning/PlanningPage")).PlanningPage }),
          },
          {
            // RMM-1 PR2 — « deux espaces ». `/matchs` est un LAYOUT (garde socle +
            // navigation) ; ses enfants sont des ROUTES lazy : la boucle hebdo (index),
            // la Configuration rare et la Réconciliation FBI (RMM-4), qui ne chargent
            // donc pas avec la boucle.
            // Les filets (errorElement, HydrateFallback) du parent couvrent les deux.
            path: "/matchs",
            lazy: async () => ({ Component: (await import("@/features/matches/MatchesLayout")).MatchesLayout }),
            children: [
              {
                // UXS-07 — l'index est une ROUTE D'ATTERRISSAGE conditionnelle
                // (`MatchesLanding`) : elle rend le Calendrier (écran unique, fusion
                // Semaine⇄Consulter) OU renvoie sur Conflits s'il y en a à traiter, une
                // fois par session, lien profond prioritaire. La décision vit là, PAS
                // dans le layout — la nav des sept onglets reste inchangée.
                index: true,
                lazy: async () => ({ Component: (await import("@/features/matches/MatchesLanding")).MatchesLanding }),
              },
              {
                // PR 3b — renvoi permanent de l'ancien « Consulter » vers le Calendrier,
                // query conservée (deep-links partagés) via un loader `redirect`.
                path: "consulter",
                loader: ({ request }) => redirect(`/matchs${new URL(request.url).search}`),
              },
              {
                // PR-3b — l'espace « Importer » : dépôt FBI / API FFBB + file de
                // traitement des rencontres (à valider, écarts). Route lazy sœur,
                // garde socle héritée du layout.
                path: "importer",
                lazy: async () => ({ Component: (await import("@/features/matches/ImportPage")).ImportPage }),
              },
              {
                path: "configuration",
                lazy: async () => ({ Component: (await import("@/features/matches/ConfigurationPage")).ConfigurationPage }),
              },
              {
                // P4-272 ① — l'écran unique des « Contraintes » de match, en accordéon
                // (section Ligue éditable + Club/Équipes/Coachs à venir). Garde socle
                // héritée du layout, section ouverte ancrée `?section=`.
                path: "contraintes",
                lazy: async () => ({ Component: (await import("@/features/matches/ConstraintsPage")).ConstraintsPage }),
              },
              {
                // C8 — les « Adversaires » (localisation + trajets), sortis de la Configuration
                // en page sœur lazy dédiée. Garde socle héritée du layout.
                path: "adversaires",
                lazy: async () => ({ Component: (await import("@/features/matches/OpponentsPage")).OpponentsPage }),
              },
              {
                // PR 2a — la « Semaine type » (gabarit idéal + créneaux partagés), sortie de la
                // Configuration en page sœur lazy. Garde socle héritée du layout.
                path: "semaine-type",
                lazy: async () => ({ Component: (await import("@/features/matches/TypicalWeekPage")).TypicalWeekPage }),
              },
              {
                // PR A — l'espace « Conflits » : tous les conflits de la saison, pivotés
                // (coach/équipe/gymnase/journée), en lecture seule. Route lazy sœur,
                // garde socle héritée du layout.
                path: "conflits",
                lazy: async () => ({ Component: (await import("@/features/matches/ConflictsPage")).ConflictsPage }),
              },
              {
                // RMM-4 — la vue dédiée de réconciliation FBI (garde socle héritée du
                // layout). Elle vit du payload d'analyse porté en mémoire (store) :
                // un accès direct sans payload renvoie proprement vers la boucle.
                path: "reconciliation",
                lazy: async () => ({ Component: (await import("@/features/matches/ReconciliationView")).ReconciliationView }),
              },
            ],
          },
          {
            path: "/wizard",
            lazy: async () => ({ Component: (await import("@/features/wizard/WizardLayout")).WizardPage }),
          },
          {
            path: "/club",
            lazy: async () => ({ Component: (await import("@/features/club/ClubPage")).ClubPage }),
          },
          {
            // « Structure du club » : équipes, gymnases et personnes, hors de tout planning (`?onglet=`).
            path: "/structure",
            lazy: async () => ({ Component: (await import("@/features/structure/StructurePage")).StructurePage }),
          },
          {
            path: "/profile",
            lazy: async () => ({ Component: (await import("@/features/profile/ProfilePage")).ProfilePage }),
          },
          {
            path: "/nouveautes",
            lazy: async () => ({ Component: (await import("@/features/release-notes/ReleaseNotesPage")).ReleaseNotesPage }),
          },
          {
            // P4-16 — la « Boîte aux lettres » d'un club à horloge simulée (e-mails interceptés).
            // L'entrée de nav ne s'affiche que pour un club à horloge ; la page reste atteignable
            // par URL (elle rend simplement une boîte vide pour un club sans horloge).
            path: "/boite-aux-lettres",
            lazy: async () => ({ Component: (await import("@/features/mailbox/MailboxPage")).MailboxPage }),
          },
          // URL authentifiée inconnue → une vraie 404 (P5-14, EAGER), sous AppLayout
          // (en-tête et navigation conservés). Plus de téléportation muette vers
          // l'accueil : une URL inconnue le DIT. Cette même 404 sert au refus tenant
          // (ressource d'un autre club → 404, jamais 403) — copie muette sur les droits.
          { path: "*", element: <NotFoundPage /> },
        ],
      },
        ],
      },
    ],
  },
];
