import { AlertTriangle, ChevronDown, ChevronRight, Lock, LockOpen, Move, Trash2, Users, X } from "lucide-react";

import { useCanManage } from "@/shared/session/queries";
import { Spinner } from "@/shared/components/ui/spinner";
import { useEffect, useRef, useState } from "react";

import { StatusPill } from "@/shared/components/ui/badge";
import { Button } from "@/shared/components/ui/button";
import { CtcMark } from "@/shared/components/ui/ctc-mark";
import { Card, CardContent, CardHeader, CardTitle } from "@/shared/components/ui/card";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { formatDuration } from "@/shared/lib/duration";
import { WizardStepLink } from "@/features/wizard/WizardStepLink";

import type { Constraint, LockOrigin, MoveViolation, Slot } from "./api";
import type { Venue } from "@/shared/structure/venues";
import { applicableConstraints, isClubWide } from "./lib/applicableConstraints";
import { tagLabel } from "@/features/wizard/lib/tagLabels";
import { describeConstraint } from "./lib/describeConstraint";
import { type GridCell, NO_COACH_LABEL } from "./lib/grid";
import { PLANNING_TEXTS } from "./texts";

/** Map vide partagée : une CLUB+tag ne s'affiche nulle part tant que la résolution n'est pas fournie. */
const NO_TAGS: ReadonlyMap<string, ReadonlySet<string>> = new Map();

/**
 * L'état du dernier déplacement demandé, pour l'écran (F2b). `pending` = le moteur
 * délibère (~500 ms) ; `rejected` = refusé, avec les règles violées NOMMÉES ; `blocked` =
 * une génération tourne (réessayer ensuite) ; `error` = le moteur n'a pas répondu.
 */
export type MoveFeedback =
  | { status: "idle" }
  | { status: "pending" }
  | { status: "rejected"; violations: MoveViolation[] }
  | { status: "blocked" }
  // P4-119 (b) : l'attente a été coupée CÔTÉ CLIENT avant la réponse — DISTINCT d'un moteur muet
  // (`error`) : on ne sait rien de la santé du moteur, on le dit sans l'accuser.
  | { status: "interrupted" }
  // ENG-51 : le solveur n'a PAS tranché dans le temps imparti (ni accepté ni refusé). Ce n'est pas
  // un refus (aucune règle nommée) : rien n'a bougé, on invite à réessayer — bandeau NEUTRE.
  | { status: "indeterminate" }
  // P4-474 : un refus CODÉ du serveur (motif verbatim).
  | { status: "refused"; message: string }
  | { status: "error" };

interface SlotDetailProps {
  cell: GridCell;
  slot: Slot;
  venues: Venue[];
  categoryLabel: string;
  /** All club constraints — the applicable ones are composed here (F1). */
  constraints: Constraint[];
  /** tag NAME → équipes taguées (saison courante) : une CLUB+tag ne s'affiche que sur les
   *  équipes du tag, miroir de l'éclatement backend (cf. lib/applicableConstraints). */
  tagTeamIds?: ReadonlyMap<string, ReadonlySet<string>>;
  /** Résolveurs de NOM de la cible d'une contrainte (équipe / coach) — venant des lookups du
   *  planning. Absents (défaut) → la description rend le prédicat SEUL, jamais « ? · … ». */
  teamName?: (teamId: string) => string | undefined;
  coachName?: (coachId: string) => string | undefined;
  /** équipe → tous ses coachs principaux : une contrainte de l'un vaut pour les séances de l'équipe. */
  teamMainCoaches?: ReadonlyMap<string, readonly string[]>;
  busy: boolean;
  /** F2b : le retour du dernier déplacement (verdict moteur). Défaut = idle. */
  moveState?: MoveFeedback;
  /** La version affichée est une version de période : l'aide d'une réservation renvoie au Wizard de la période. */
  periodPlan?: boolean;
  /** VALIDATED schedule → the slot is read-only (no move/lock). */
  readOnly?: boolean;
  /** Version non chargée : les gestes restent visibles, grisés, avec ce motif. Null = gestes offerts. */
  gesturesBlockedReason?: string | null;
  /** P2-30 geste 1 : ce créneau est la SOURCE d'un mode cible armé — le bouton bascule sur
   *  une consigne de choix de cible, et une aide « Échap pour annuler » s'affiche. */
  armed?: boolean;
  /** P2-51 PR-6 (D11) — ce créneau appartient à une séance de BLOC de mutualisation (tous les
   *  membres co-localisés sur sa case) : « Déplacer » devient « Déplacer le groupe » (le déplacement
   *  individuel n'est plus proposé — le moteur le refuse). `memberCount` = nombre d'équipes du bloc,
   *  annoncé sur le bouton et en note. `null`/absent = créneau ordinaire. */
  groupSession?: { memberCount: number } | null;
  /** Lot 9 — cette séance fait DÉJÀ partie d'un groupe de mutualisation : le geste est désactivé
   *  (motif), et le nom du bloc + l'origine « via mutualisation » s'affichent. */
  inBlock?: boolean;
  /** Lot 9 — nom du bloc de mutualisation dont cette séance est membre (null = aucun / bloc sans nom). */
  blockLabel?: string | null;
  /** Lot 9 — cette équipe a été ACTIVÉE par la mutualisation (override `source = mutualisation`) :
   *  pastille « via mutualisation ». */
  viaMutualisation?: boolean;
  /** F4 — un retrait (essai dryRun ou geste réel) est en vol : le bouton « Retirer » tourne. */
  removePending?: boolean;
  onClose: () => void;
  onToggleLock: () => void;
  /** F4 — « Retirer » / « Retirer le groupe » : lance l'essai (dryRun) qui alimente le ConfirmDialog
   *  obligatoire (la page confirme PUIS retire). Sur une séance de bloc, retire TOUT le groupe. */
  onRemove: () => void;
  /** Lot 9 — ouvre la modale de mutualisation ancrée à cette case. Absent = geste indisponible. */
  onMutualize?: () => void;
  /** P2-30 : « Déplacer » n'ouvre plus de formulaire — il ARME le mode cible click-click (la
   *  cible se choisit sur la grille). Rappeler quand c'est armé = annuler (toggle côté page).
   *  P2-51 PR-6 : sur une séance de bloc, la page route ce geste vers le déplacement de GROUPE. */
  onArmMove: () => void;
}

/**
 * L'origine du verrou EN CLAIR (F1). ⚠ `UNKNOWN` se lit comme une IGNORANCE — le créneau EST
 * bien verrouillé, on ne sait simplement pas d'où vient le verrou : c'est cette nuance qui
 * décide si le gestionnaire ose y toucher. Jamais de code d'enum à l'écran.
 */
const lockOrigins = (periodPlan: boolean): Record<LockOrigin, { label: string; hint: string }> => ({
  RESERVATION: { label: "Réservation gymnase", hint: PLANNING_TEXTS.reservedSessionHint(periodPlan) },
  MANUAL: { label: "Épinglé manuellement", hint: "Vous (ou un gestionnaire) avez fixé ce créneau à la main. Vous pouvez le retirer." },
  UNKNOWN: { label: "Verrouillé — origine inconnue", hint: "Ce créneau est bien verrouillé, mais on ne sait pas pourquoi. Vérifiez avant d'y toucher." },
});

function ConstraintList({ label, items, describe }: { label: string; items: Constraint[]; describe: (c: Constraint) => string | null }) {
  return (
    <div className="mt-2 first:mt-0">
      <p className="text-[0.7rem] font-semibold uppercase tracking-wide text-muted-foreground">{label}</p>
      <ul className="mt-1 divide-y divide-border/60">
        {items.map((c) => {
          // B2 — UNE seule ligne de texte par contrainte : ce que la règle FAIT (dérivé de la
          // config, vérifiable) ou, faute de description fidèle (`null`), son nom libre. Le nom
          // libre ne double plus la description (doublon supprimé).
          const what = describe(c);

          return (
            <li key={c.id} className="flex flex-col gap-0.5 py-2 text-sm first:pt-0.5 last:pb-0.5">
              <div className="flex items-start justify-between gap-2">
                <span className="min-w-0">{what ?? c.name}</span>
                <StatusPill className="mt-0.5 shrink-0">{"HARD" === c.ruleType ? "obligatoire" : "préférence"}</StatusPill>
              </div>
              {/* P2-25 lien B — un problème DÉSIGNÉ (la règle qui contraint ce créneau) mène à son
                  lieu de correction : l'éditeur du wizard, ouvert PRÉ-REMPLI sur elle. Rattaché
                  visuellement à SA règle (même bloc, sous sa ligne). Retour nommé « ← Retour au
                  planning ». */}
              <WizardStepLink
                step="constraints"
                params={{ edit: c.id }}
                from="planning"
                className="self-start text-xs font-medium text-accent underline underline-offset-2 hover:text-accent"
              >
                {PLANNING_TEXTS.fixConstraintLink}
              </WizardStepLink>
            </li>
          );
        })}
      </ul>
    </div>
  );
}

const noName = (): string | undefined => undefined;

export function SlotDetail({ cell, slot, venues, categoryLabel, constraints, tagTeamIds = NO_TAGS, teamName = noName, coachName = noName, teamMainCoaches, busy, moveState = { status: "idle" }, periodPlan = false, readOnly = false, gesturesBlockedReason = null, armed = false, groupSession = null, inBlock = false, blockLabel = null, viaMutualisation = false, removePending = false, onClose, onToggleLock, onArmMove, onRemove, onMutualize }: SlotDetailProps) {
  const gesturesBlocked = null !== gesturesBlockedReason;
  // Un Membre lit la séance (équipe, gymnase, coach, contraintes) : aucun geste de retouche,
  // quoi que l'écran passe en `readOnly` (la session suffit).
  const canManage = useCanManage();
  const blockedReasonProp = gesturesBlockedReason ?? undefined;
  // Repliées par défaut : ouvrir un créneau ne doit pas agrandir l'aside (retour fondateur).
  // Le compte reste visible replié pour savoir s'il y a quelque chose à ouvrir.
  const [constraintsOpen, setConstraintsOpen] = useState(false);

  const origin = null !== slot.lockOrigin ? lockOrigins(periodPlan)[slot.lockOrigin] : null;

  // Un refus (verdict du système ou refus codé du serveur) s'affiche sous les gestes : dans une fiche
  // courte qui défile (étape Génération du Wizard), il tomberait hors de vue. On l'amène à l'écran à
  // son apparition. La clé change à chaque nouveau refus (un geste repasse par « pending »), pas à
  // chaque rendu. `scrollIntoView`/`matchMedia` absents en jsdom : appels gardés.
  const refusalRef = useRef<HTMLDivElement>(null);
  const refusalKey = "refused" === moveState.status ? moveState.message : "rejected" === moveState.status ? moveState.violations : null;
  useEffect(() => {
    if (null === refusalKey) {
      return;
    }
    const reduceMotion = window.matchMedia?.("(prefers-reduced-motion: reduce)").matches ?? false;
    refusalRef.current?.scrollIntoView?.({ block: "nearest", behavior: reduceMotion ? "auto" : "smooth" });
  }, [refusalKey]);
  const applicable = applicableConstraints(slot, constraints, tagTeamIds, teamMainCoaches);
  // Ce que chaque règle FAIT se dérive de sa config ; le gymnase d'une règle FACILITY se nomme
  // depuis les gymnases connus du panneau (introuvable → on retombe sur le nom, pas d'invention).
  const venueNameById = new Map(venues.map((v) => [v.id, v.name]));
  // La description NOMME sa cible en tête (« <équipe/coach/Groupe X/Toutes les équipes> ·
  // <prédicat> »), pour que la boucle de correction pointe le bon objet ; le nom libre reste
  // en 2e ligne. Cible introuvable (résolveur absent) → prédicat seul.
  const describe = (c: Constraint): string | null => describeConstraint(c, { venueName: (id) => venueNameById.get(id), teamName, coachName, tagLabel });
  // « Tout le club » ne concerne pas l'équipe DIRECTEMENT (fondateur) : on sépare les deux
  // groupes pour que la distinction se lise sans lire. Une CLUB+tag est côté équipe (elle
  // vise les équipes taguées, comme l'éclatement backend), pas côté club.
  const teamConstraints = applicable.filter((c) => !isClubWide(c));
  const clubConstraints = applicable.filter((c) => isClubWide(c));

  return (
    // Borné à la hauteur de l'aside (= celle de la grille) et défile en INTERNE au-delà, au lieu
    // d'étirer la page (retour fondateur : « de la même taille que la grille »). Le contrat
    // flexbox : `min-h-0` sur le conteneur qui défile (`CardContent`), sinon `overflow-y-auto`
    // ne défile jamais — un enfant flex refuse de rétrécir sous son contenu. jsdom ne peut pas
    // l'attester (aucun moteur de layout) : garde de classes ici, effet prouvé en Playwright.
    <Card className="flex min-h-0 flex-col overflow-hidden">
      <CardHeader className="shrink-0 flex-row items-center justify-between">
        <CardTitle className="flex items-center gap-2">
          {cell.isCtc ? <CtcMark partner={cell.ctcPartner} /> : null}
          {cell.teamLabel}
          {cell.locked ? <Lock className="size-4 text-muted-foreground" /> : null}
        </CardTitle>
        <Button
          type="button"
          variant="ghost"
          size="icon-sm"
          onClick={onClose}
          aria-label={PLANNING_TEXTS.closeLabel}
          title={PLANNING_TEXTS.closeLabel}
          className="text-muted-foreground hover:text-foreground"
        >
          <X className="size-4" />
        </Button>
      </CardHeader>
      <CardContent className="min-h-0 flex-1 overflow-y-auto pt-0">
        {/* B1 — une seule ligne discrète sous le titre (au lieu de trois lignes étiquetées).
            Séparateurs « · », aucun libellé sauf le préfixe « Coach » ; un segment vide est
            omis sans « · » orphelin ; wrapping naturel (pas de troncature). Sans coach, le
            préfixe reste et le nom devient une croix rouge (décision fondateur 2026-08-16). */}
        <p className="text-sm text-muted-foreground">
          {[categoryLabel || null, formatDuration(slot.durationMinutes)].filter(Boolean).join(" · ")}
          {cell.coachLabel ? (
            <>
              {" · Coach "}
              {NO_COACH_LABEL === cell.coachLabel ? <X aria-label={NO_COACH_LABEL} className="inline size-3.5 align-text-bottom text-destructive" /> : cell.coachLabel}
            </>
          ) : null}
        </p>

        {/* Lot 9 — appartenance à un groupe de mutualisation : le nom du bloc (si nommé) et, pour une
            équipe activée par le geste, l'origine « via mutualisation ». Le front AFFICHE ce que le
            serveur a posé (lien du créneau au bloc, source de l'override) — aucune re-dérivation. */}
        {inBlock || viaMutualisation ? (
          <div className="mt-2 flex flex-wrap items-center gap-1.5">
            {inBlock ? (
              <StatusPill variant="accent" icon={<Users className="size-3" />}>
                {null !== blockLabel && "" !== blockLabel ? `Groupe « ${blockLabel} »` : "Mutualisé"}
              </StatusPill>
            ) : null}
            {viaMutualisation ? <StatusPill>{PLANNING_TEXTS.viaMutualization}</StatusPill> : null}
          </div>
        ) : null}

        {null !== origin ? (
          <div className="mt-3 border-t border-border pt-3">
            <div className="flex items-center gap-2 text-sm font-medium">
              <Lock className="size-4 text-muted-foreground" aria-hidden="true" />
              <span>{origin.label}</span>
            </div>
            <p className="mt-1 text-xs text-muted-foreground">{origin.hint}</p>
          </div>
        ) : null}

        <div className="mt-3 border-t border-border pt-3">
          <button
            type="button"
            aria-expanded={constraintsOpen}
            onClick={() => setConstraintsOpen((open) => !open)}
            className="flex w-full items-center gap-1.5 text-xs font-medium text-muted-foreground hover:text-foreground"
          >
            {constraintsOpen ? <ChevronDown className="size-3.5 shrink-0" aria-hidden="true" /> : <ChevronRight className="size-3.5 shrink-0" aria-hidden="true" />}
            Contraintes applicables ({applicable.length})
          </button>
          {constraintsOpen ? (
            applicable.length > 0 ? (
              // Plus de `max-h`/`overflow` ici : c'est désormais TOUT le panneau (`CardContent`)
              // qui est borné et défile (cf. la Card ci-dessus), donc pas de double ascenseur.
              <div className="mt-2">
                {teamConstraints.length > 0 ? <ConstraintList label={PLANNING_TEXTS.scopeThisTeam} items={teamConstraints} describe={describe} /> : null}
                {clubConstraints.length > 0 ? <ConstraintList label={PLANNING_TEXTS.scopeWholeClub} items={clubConstraints} describe={describe} /> : null}
              </div>
            ) : (
              <EmptyHint className="mt-1 text-xs">{PLANNING_TEXTS.noSlotConstraints}</EmptyHint>
            )
          ) : null}
        </div>

        {!canManage ? null : readOnly ? (
          <p className="mt-3 border-t border-border pt-3 text-xs text-muted-foreground">{PLANNING_TEXTS.readOnlyPlanningSlot}</p>
        ) : (
        <div className="mt-3 flex flex-col gap-2 border-t border-border pt-3">
          {/* Un geste grisé dit son motif en clair : une ligne pour tous les gestes de la fiche. */}
          {gesturesBlocked ? <p className="text-xs text-muted-foreground">{gesturesBlockedReason}</p> : null}
          {/* P2-30 (D11) : plus de formulaire jour/heure/gymnase — « Déplacer » ARME le mode
              cible click-click, la cible se choisit sur la grille. Armé, le bouton bascule sur
              une consigne, et une aide « Échap pour annuler » apparaît.
              P2-51 PR-6 (D11) : sur une séance de BLOC, ce bouton devient « Déplacer le groupe »
              (le déplacement d'une seule équipe serait refusé par le moteur — on ne le propose pas).
              L'action reste le MÊME geste click-click (la page l'aiguille vers le rail move-group). */}
          <div className="flex flex-wrap gap-2">
            <Button
              size="sm"
              variant={armed ? "default" : "outline"}
              className="flex-1"
              disabled={busy || gesturesBlocked}
              disabledReason={blockedReasonProp}
              onClick={onArmMove}
              aria-label={null !== groupSession && !armed ? `Déplacer le groupe, ${groupSession.memberCount} équipes` : undefined}
            >
              {"pending" === moveState.status ? (
                <>
                  <Spinner className="size-4" />
                  Vérification…
                </>
              ) : (
                <>
                  <Move className="size-4" aria-hidden="true" />
                  {armed ? "Choisir la case cible…" : null !== groupSession ? "Déplacer le groupe" : "Déplacer"}
                </>
              )}
            </Button>
            <Button size="sm" variant={cell.locked ? "default" : "outline"} className="flex-1" disabled={busy || gesturesBlocked} disabledReason={blockedReasonProp} onClick={onToggleLock}>
              {cell.locked ? <LockOpen className="size-4" /> : <Lock className="size-4" />}
              {cell.locked ? "Déverrouiller" : "Verrouiller"}
            </Button>
          </div>

          {/* Sur une séance de bloc, dire AVANT le geste que déplacer cette case bouge TOUT le groupe
              (retour design : la conséquence se révèle au point d'action). Masquée pendant le ciblage. */}
          {null !== groupSession && !armed ? (
            <p className="text-xs text-muted-foreground">Déplace les {groupSession.memberCount} équipes du groupe ensemble.</p>
          ) : null}

          {/* F4 — RETIRER (« vider le créneau »). Icône + TEXTE (norme N2), geste destructif confirmé
              PAR LA PAGE (ConfirmDialog alimenté par un essai dryRun). Sur une séance de bloc, retire
              TOUT le groupe. Masqué pendant le ciblage d'un déplacement (geste concurrent). */}
          {!armed ? (
            <>
              <Button
                size="sm"
                variant="outline"
                className="w-full text-destructive"
                disabled={busy || gesturesBlocked}
                disabledReason={blockedReasonProp}
                onClick={onRemove}
              >
                {removePending ? (
                  <>
                    <Spinner className="size-4" />
                    Vérification…
                  </>
                ) : (
                  <>
                    <Trash2 className="size-4" aria-hidden="true" />
                    {null !== groupSession ? "Retirer le groupe" : "Retirer"}
                  </>
                )}
              </Button>
              {null !== groupSession ? <p className="text-xs text-muted-foreground">Retire les {groupSession.memberCount} équipes du groupe.</p> : null}
            </>
          ) : null}

          {armed ? (
            <NoticeBanner
              tone="accent"
              message={
                <>
                  {null !== groupSession
                    ? "Cliquez la case cible de la grille pour y déplacer tout le groupe."
                    : "Cliquez une case libre de la grille pour y déplacer ce créneau, ou une séance à évincer."}{" "}
                  <span className="font-medium">{PLANNING_TEXTS.escKey}</span> pour annuler.
                </>
              }
            />
          ) : null}

          {/* Le déplacement passe sous le verdict du moteur (F2b) : ici le résultat du dernier
              essai. On ne le montre que hors « pending » (le bouton porte déjà l'attente). */}
          {"rejected" === moveState.status ? (
            <div ref={refusalRef}>
              <NoticeBanner tone="destructive" role="alert">
                <div className="flex items-center gap-2 font-medium text-destructive">
                  <AlertTriangle className="size-4" aria-hidden="true" />
                  <span>{PLANNING_TEXTS.moveRejected}</span>
                </div>
                <ul className="flex list-disc flex-col gap-1 pl-6 text-muted-foreground">
                  {moveState.violations.map((v, i) => (
                    <li key={`${v.rule}-${i}`}>{v.message}</li>
                  ))}
                </ul>
              </NoticeBanner>
            </div>
          ) : null}

          {/* P4-474 — un refus codé du serveur se lit ICI (plus en toast) : son motif verbatim. Mode
              cible encore armé : la consigne « Échap pour annuler » est déjà dans le bandeau au-dessus. */}
          {"refused" === moveState.status ? (
            <div ref={refusalRef}>
              <NoticeBanner tone="destructive" role="alert">
                <div className="flex items-center gap-2 font-medium text-destructive">
                  <AlertTriangle className="size-4" aria-hidden="true" />
                  <span>{PLANNING_TEXTS.moveRejected}</span>
                </div>
                <p className="text-muted-foreground">{moveState.message}</p>
              </NoticeBanner>
            </div>
          ) : null}

          {"blocked" === moveState.status ? (
            <NoticeBanner tone="warning" role="alert" message={PLANNING_TEXTS.moveBlocked} />
          ) : null}

          {"interrupted" === moveState.status ? (
            <NoticeBanner tone="warning" role="alert" message={PLANNING_TEXTS.moveInterrupted} />
          ) : null}

          {/* ENG-51 : verdict indéterminé — le solveur n'a pas tranché à temps. Ton NEUTRE (`muted`),
              jamais un style conflit : ce n'est pas un refus, rien n'a bougé, on invite à réessayer. */}
          {"indeterminate" === moveState.status ? (
            <NoticeBanner tone="muted" role="status" message={PLANNING_TEXTS.verifyTimeout} />
          ) : null}

          {"error" === moveState.status ? (
            <NoticeBanner tone="warning" role="alert" message={PLANNING_TEXTS.moveError} />
          ) : null}
        </div>
        )}

        {/* Lot 2 (2026-10-13) — « Mutualiser… » : disponible au planning de SAISON comme sur un plan
            de période / fermeture (c'est la page qui décide de fournir `onMutualize`). Désactivé AVEC
            MOTIF découvrable au clavier (disabledReason) si le planning est validé (lecture seule) ou
            si la séance fait déjà partie d'un groupe. Rendu même en lecture seule pour porter son
            motif, contrairement aux gestes Déplacer/Verrouiller (qui disparaissent). */}
        {undefined !== onMutualize && canManage ? (
          <div className="mt-3 border-t border-border pt-3">
            <Button
              size="sm"
              variant="outline"
              className="w-full"
              disabled={busy || readOnly || inBlock || gesturesBlocked}
              disabledReason={readOnly ? "Planning validé — retravaillez-le pour mutualiser ce créneau." : inBlock ? "Cette séance fait déjà partie d'un groupe de mutualisation." : blockedReasonProp}
              onClick={onMutualize}
            >
              <Users className="size-4" aria-hidden="true" />
              Mutualiser…
            </Button>
          </div>
        ) : null}
      </CardContent>
    </Card>
  );
}
