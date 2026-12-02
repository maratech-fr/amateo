import { Building2, Flag, LogOut, Menu as MenuIcon, Moon, Settings, Sparkles, Sun, User, ShieldCheck } from "lucide-react";
import { useId, useState } from "react";
import { NavLink, Outlet, useNavigation } from "react-router";

import { useLogout } from "@/features/auth/queries";
import { MailboxNavItem } from "@/features/mailbox/MailboxNavItem";
import { useMe } from "@/shared/session/queries";
import { FeedbackDialog } from "@/shared/feedback/FeedbackDialog";
import { ModalReportProvider } from "@/shared/feedback/ModalReportProvider";
import { WhatsNewModal } from "@/features/release-notes/WhatsNewModal";
import { BrandIcon } from "@/shared/components/ui/brand-icon";
import { Button } from "@/shared/components/ui/button";
import { buttonVariants } from "@/shared/components/ui/button-variants";
import { Menu, MenuItem } from "@/shared/components/ui/menu";
import { CreditBadge } from "@/shared/credits/CreditBadge";
import { CreditsBanner } from "@/shared/credits/CreditsBanner";
import { TeamCapBanner } from "@/shared/credits/TeamCapBanner";
import { DeploymentNoticeBanner } from "@/shared/deployment/DeploymentNoticeBanner";
import { ClubClosingBanner } from "@/shared/session/ClubClosingBanner";
import { useApplyClubTheme } from "@/shared/hooks/useApplyClubTheme";
import { useApplySentryIdentity } from "@/shared/hooks/useApplySentryIdentity";
import { useApplySimulatedClock } from "@/shared/hooks/useApplySimulatedClock";
import { PRODUCT_NAME } from "@/shared/lib/product";
import { cn } from "@/shared/lib/utils";
import { useThemeStore } from "@/shared/stores/themeStore";

import { BetaBadge } from "./BetaBadge";
import { DemoBadge } from "./DemoBadge";
import { DemoClockWidget } from "./DemoClockWidget";
import { ReadonlySeasonBanner } from "./ReadonlySeasonBanner";
import { DevClock } from "./DevClock";
import { SeasonSelector } from "./SeasonSelector";
import { SeasonTransitionBanner } from "./SeasonTransitionBanner";

/**
 * M13 — « Matchs » était trop discret, caché dans la grappe de droite (les gestionnaires ne
 * savaient pas que le module existait) : il SORT de cette grappe, prend l'ASPECT d'un
 * bouton SECONDAIRE (variante `outline` du système, aucune couleur neuve) et se place SEUL au CENTRE
 * du bandeau pour ressortir : même hauteur que les autres contrôles de l'en-tête, texte franc,
 * alors que le sélecteur de saison à côté reste un menu discret. Il GARDE son rôle de lien (NavLink → `<a>`) et son état actif (fond accent sur /matchs).
 *
 * Mise en page (passe `ui-ux-pro-max`, option B tranchée) : grille 3 colonnes
 * `minmax(0,1fr) auto minmax(0,1fr)` à partir de `lg` (1024-1920 px) — centrage géométrique réel,
 * « Matchs » pile au milieu quelles que soient les largeurs inégales gauche/droite, les colonnes
 * latérales se rétractant sans jamais forcer de scroll horizontal. Sous `lg` (téléphone/tablette),
 * pas de place pour un vrai centrage : flex simple où la MARQUE prend l'espace restant (`flex-1`,
 * nom tronqué par `min-w-0`+`truncate` AVANT tout chevauchement) et pousse « Matchs » puis la nav à
 * DROITE — « Matchs » se place alors proprement en TÊTE de la grappe de droite (jamais chevauché).
 * Les puces secondaires se masquent par palier pour garder « Matchs » et la nav à leur place sans
 * débordement (cf. plus bas : offre sous `md`, horloges sous `xl`). « Matchs » reste dans un
 * wrapper SIMPLE, pas un 2ᵉ repère de navigation (`<nav>`) : un lien unique n'est pas un repère, et
 * deux repères sans nom distinct nuiraient au lecteur d'écran — la grappe de droite reste l'unique
 * `<nav>`.
 */
function NavItem({ to, children, end = true }: { to: string; children: string; end?: boolean }) {
  return (
    <NavLink
      to={to}
      end={end}
      className={({ isActive }) =>
        cn(buttonVariants({ variant: "outline", size: "default" }), "px-2.5 font-semibold md:px-5", isActive ? "bg-accent text-accent-foreground hover:bg-accent-hover" : "text-foreground hover:bg-muted")
      }
    >
      {children}
    </NavLink>
  );
}

export function AppLayout() {
  // `idle` = rien en vol ; toute autre valeur = une navigation attend (chunk lazy).
  const navigating = "idle" !== useNavigation().state;
  const { data } = useMe();
  const logout = useLogout();
  useApplyClubTheme();
  useApplySimulatedClock();
  useApplySentryIdentity();
  const mode = useThemeStore((state) => state.mode);
  const toggleMode = useThemeStore((state) => state.toggleMode);
  const [feedbackOpen, setFeedbackOpen] = useState(false);
  const matchsLockReasonId = useId();

  return (
    // D14 (PR B) — le provider du canal de signalement contextuel des modales enveloppe TOUT l'espace
    // club : chaque drapeau « Signaler » d'une modale descendante ouvre `FeedbackDialog` avec l'état de
    // la modale. Monté ici (hors console admin, qui n'a pas de canal de signalement de club).
    <ModalReportProvider>
    <div className="min-h-screen text-foreground">
      {/* En-tête OPAQUE (`bg-background`) posé sur le fond d'écran commun (P5-16) : le fond ne vit
          que dans les zones vides, jamais sous l'en-tête ni les cartes. La racine, elle, laisse
          passer le fond du `body`. */}
      <header className="border-b border-border bg-background">
        <div className="flex h-14 items-center gap-2 px-4 lg:grid lg:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] lg:gap-4 lg:px-6 xl:px-8">
          {/* L'en-tête = la marque PRODUIT, puis le club (décision fondateur DA) :
              [icône Amateo] · [blason du club, s'il existe] NOM DU CLUB. L'icône produit
              est TOUJOURS là ; le blason suit quand il existe. Le sens accessible du lien
              d'accueil vit sur son `aria-label` (nom du club sinon PRODUCT_NAME), à toutes
              les largeurs — icône + blason restent décoratifs. Sous `sm` (téléphone,
              desktop-first / mobile V2, P4-261) le MOT est masqué visuellement seulement
              (`hidden sm:inline`), pour ne plus se tronquer à « B… » ; le nom accessible ne
              bouge pas. La nav de droite ne se rétracte pas (décision fondateur). */}
          <div className="flex min-w-0 flex-1 items-center gap-2 lg:flex-none">
            <NavLink
              to="/"
              aria-label={data?.club?.name ?? PRODUCT_NAME}
              title="Retour à l'accueil (tableau de bord)"
              // PAS de `min-w-0` sur le lien : sinon les pastilles `shrink-0` de la grappe l'écrasent
              // à largeur NULLE et le lien devient HIDDEN à 360 px (régression e2e #1022). Sans
              // `min-w-0`, le plancher du lien est son contenu de largeur minimale = l'icône
              // (`shrink-0`), toujours visible ; c'est le SPAN qui porte `min-w-0` pour tronquer.
              className="flex items-center gap-2 rounded-md transition-opacity hover:opacity-80"
            >
              <BrandIcon className="size-6 shrink-0" />
              {/* Blason du club : suit le MOT (`hidden sm:…`) — sous `sm` (téléphone) la marque se
                  réduit au seul picto produit pour que « Matchs » + la nav tiennent sans
                  chevauchement à 360 px ; le nom du club reste porté par l'`aria-label` du lien. */}
              {data?.club?.logoUrl ? <img src={data.club.logoUrl} alt="" className="hidden size-6 shrink-0 rounded-full object-cover sm:inline-block" /> : null}
              <span className="hidden min-w-0 truncate text-sm font-semibold sm:inline">{data?.club?.name ?? PRODUCT_NAME}</span>
            </NavLink>
            {/* Pastilles d'OFFRE, juste après la marque/club : « BÊTA » (offre bêta),
                « Découverte · N crédits » (offre Découverte bridée) et « Démo » (club is_demo).
                Étroites, elles paraissent dès `md` ; sous `md` (téléphone) elles se masquent pour
                laisser « Matchs » + la nav tenir sans chevauchement à 360 px — le canal de
                signalement reste joignable par le menu du compte. Chacune décide elle-même sa
                visibilité (null hors de son offre), le wrapper ne fait que gérer le palier. */}
            {/* `shrink-0` : rétrécie, la grappe laissait sa pastille « Démo » glisser sous l'horloge ;
                c'est le nom du club qui se tronque. */}
            <div className="hidden shrink-0 items-center gap-2 md:flex">
              <BetaBadge onReport={() => setFeedbackOpen(true)} />
              <CreditBadge />
              <DemoBadge />
            </div>
            {/* Widgets d'HORLOGE (compte démo en prod + horloge dev) : LARGES (une date entière),
                réservés au très large bureau (1700 px) — jusqu'à 1536 px, à côté des pastilles
                « BÊTA » + « Démo », ils recouvraient « Matchs ». Chacun décide lui-même (null pour
                un vrai club / hors DEV). */}
            <div className="hidden items-center gap-2 min-[1700px]:flex">
              <DemoClockWidget />
              {import.meta.env.DEV ? <DevClock /> : null}
            </div>
          </div>
          {/* M13 — « Matchs » SEUL au CENTRE (colonne auto de la grille à partir de `lg`), hors de
              la grappe de droite, dans un wrapper SIMPLE (pas un 2ᵉ repère de navigation). Sous `lg`
              il reste `shrink-0` et, poussé par la marque `flex-1`, se range proprement en TÊTE de
              la grappe de droite. Matches stay locked until the season's plan points at a version —
              same condition the server enforces (SocleGuard). */}
          <div className="flex shrink-0 items-center">
            {null != data?.seasonPlan?.chosenScheduleId ? (
              // `end={false}` : « Matchs » reste la page courante sur tous ses onglets (/matchs/…).
              <NavItem to="/matchs" end={false}>
                Matchs
              </NavItem>
            ) : (
              // Désactivé mais DÉCOUVRABLE (A11Y-30) : focalisable (`tabIndex=0`), la raison
              // annoncée via `aria-describedby` vers un `<span sr-only>` frère — un `<span>` muet
              // avec seulement un `title` reste invisible au clavier/lecteur d'écran.
              <>
                <span
                  role="link"
                  aria-disabled="true"
                  tabIndex={0}
                  aria-describedby={matchsLockReasonId}
                  // M13 — mêmes aspect et dimensions de bouton secondaire que l'état débloqué, mais éteint
                  // (texte atténué, curseur interdit — sans opacité, qui ferait tomber le contraste) ;
                  // l'invariant A11Y-30 (focalisable + raison annoncée) est préservé.
                  className={cn(buttonVariants({ variant: "outline", size: "default" }), "cursor-not-allowed px-2.5 font-semibold text-muted-foreground md:px-5")}
                  title="Validez le planning de saison pour débloquer les matchs"
                >
                  Matchs
                </span>
                <span id={matchsLockReasonId} className="sr-only">
                  Validez le planning de saison pour débloquer les matchs
                </span>
              </>
            )}
          </div>
          <nav className="flex shrink-0 items-center justify-end gap-1">
            <SeasonSelector />
            {/* « Boîte aux lettres » : visible seulement si le club vit à une horloge simulée
                (P4-16), avec le compteur des e-mails interceptés. Décide elle-même (null sinon). */}
            <MailboxNavItem />
            <Button
              variant="ghost"
              size="icon"
              aria-label={mode === "dark" ? "Activer le thème clair" : "Activer le thème sombre"}
              title={mode === "dark" ? "Thème clair" : "Thème sombre"}
              onClick={toggleMode}
            >
              {mode === "dark" ? <Sun /> : <Moon />}
            </Button>
            <Menu label="Menu du compte" trigger={<MenuIcon />}>
              <MenuItem to="/club" icon={<Settings />}>
                Club
              </MenuItem>
              <MenuItem to="/structure" icon={<Building2 />}>
                Structure du club
              </MenuItem>
              <MenuItem to="/profile" icon={<User />}>
                Profil
              </MenuItem>
              <MenuItem to="/nouveautes" icon={<Sparkles />}>
                Nouveautés
              </MenuItem>
              <MenuItem icon={<Flag />} onSelect={() => setFeedbackOpen(true)}>
                Signaler un bug
              </MenuItem>
              <MenuItem to="/confidentialite" icon={<ShieldCheck />}>
                Confidentialité
              </MenuItem>
              <MenuItem icon={<LogOut />} className="text-destructive [&_svg]:text-destructive" onSelect={logout}>
                Se déconnecter
              </MenuItem>
            </Menu>
          </nav>
        </div>
      </header>
      <main className="px-4 py-8 lg:px-6 xl:px-8" aria-busy={navigating}>
        <ClubClosingBanner />
        <ReadonlySeasonBanner />
        <SeasonTransitionBanner />
        <CreditsBanner />
        <TeamCapBanner />
        <DeploymentNoticeBanner />
        <Outlet />
      </main>
      {/* P5-12 — la modale « quoi de neuf » se décide elle-même (rien si pas de
          note fraîche) ; montée une fois pour tout l'espace authentifié. */}
      <WhatsNewModal />
      {/* P5-6 — porte libre du canal de signalement (topic au choix, contexte léger). */}
      {feedbackOpen ? <FeedbackDialog variant="free" onClose={() => setFeedbackOpen(false)} /> : null}
    </div>
    </ModalReportProvider>
  );
}
