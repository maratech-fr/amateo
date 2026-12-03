import { closestCorners, DndContext, type DragEndEvent, DragOverlay, KeyboardSensor, PointerSensor, useDroppable, useSensor, useSensors } from "@dnd-kit/core";
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable";
import { CSS } from "@dnd-kit/utilities";
import { ArrowUpDown, ChevronDown, ChevronUp, FileUp, GripVertical, Link2, Lock, Plus, Sparkles, Trash2 } from "lucide-react";
import { type FormEvent, type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from "react";

import { SeasonWriteOnly } from "@/shared/session/ManagerOnly";
import { useCanWrite } from "@/shared/session/canWrite";
import { useMe, useWorkingSeason } from "@/shared/session/queries";
import { useTeamLinks } from "@/features/matches/queries";
import { INTENSITY_LABEL } from "@/features/matches/lib/teamLinkLabel";
import { Button } from "@/shared/components/ui/button";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { DeleteConfirm } from "@/shared/components/ui/delete-confirm";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { CtcMark } from "@/shared/components/ui/ctc-mark";
import { Input } from "@/shared/components/ui/input";
import { ReadOnlyFieldset } from "@/shared/components/ui/read-only-fieldset";
import { Select } from "@/shared/components/ui/select";
import { groupTeamsByTier, TIER_MEANING, tierGroupLabel } from "@/shared/lib/teamTiers";
import { cn } from "@/shared/lib/utils";

import { TEAM_COLUMNS } from "@/features/wizard/lib/teamColumns";

import type { Gender, PriorityTier, SportCategory, TeamLevel } from "@/features/wizard/api";
import { type Team, type TeamPayload, useCreateTeam, useDeleteTeam, useReorderTeams, useTeams, useUpdateTeam } from "@/shared/structure/teams";
import { useVenues } from "@/shared/structure/venues";
import { useWizardFooter } from "@/features/wizard/lib/footerSlot";
import { orderedTeams, teamsOfTier } from "@/features/wizard/lib/ranking";
import { mutualisedTeammateLabel } from "@/features/wizard/lib/sharedTraining";
import { useDeletionImpact, usePriorityTiers, useSharedTrainingBlocks, useSportCategories } from "@/features/wizard/queries";
import { WIZARD_TEXTS } from "@/features/wizard/texts";
import { TEAMS_TEXTS } from "@/features/wizard/texts/teams";
import { payload } from "@/features/wizard/lib/teamPayload";
import { ParcImportModal } from "@/features/wizard/parcImport/ParcImportModal";
import { DailyCapMarker } from "@/features/wizard/steps/TeamDailyCapPanel";
import { TeamLinksModal } from "@/features/wizard/steps/TeamLinksModal";
import { TeamsImportModal } from "@/features/wizard/steps/TeamsImportModal";
import { compareNamesFr } from "@/shared/lib/nameOrder";

// Les libellés de Genre/Niveau vivent dans TEAMS_TEXTS (genderLabel/levelLabel — migration texts
// D4, le niveau déléguant à la maison partagée LEVEL_LABEL) ; ici, seuls les VALEURS et leur ORDRE.
// Le niveau garde l'ordre car il sert aussi au tri `levelRank`. "" = non renseigné.
const GENDER_VALUES: (Gender | "")[] = ["", "M", "F", "MIXTE"];
// FFBB competition levels (backend App\Enum\TeamLevel).
const LEVEL_VALUES: (TeamLevel | "")[] = ["", "ELITE", "NATIONAL", "REGIONAL", "PRE_REGION", "DEPARTEMENTAL", "HONNEUR", "PROMOTION", "LOISIR_ADULTE", "LOISIR_JEUNE"];

/**
 * Une équipe qui JOUE déjà est inscrite sous son niveau auprès de la fédération : son
 * niveau ne bouge plus (le serveur le refuse, l'écran le grise). Elle se supprime, en
 * confirmant : ses matchs partent avec elle (lot 6, PR 2). Le POURQUOI affiché =
 * `TEAMS_TEXTS.engagedReason`.
 */

/**
 * « Modifier les données du club » (décision fondateur 2026-09-28) : par ce chemin (mode saison,
 * socle EN VIGUEUR), le nombre de séances par semaine d'une équipe se modifie comme le reste (lot 5) :
 * le planning validé reste en vigueur, la modification attend la validation.
 */

/** L'intitulé visible d'un champ du formulaire d'ajout, posé au-dessus de lui. */
const CAPTION_CLASS = "px-1 text-xs font-medium text-muted-foreground";

/** A team is "competitive" unless it plays at a loisir level (or has none set). */
const isCompetitive = (level: TeamLevel | null): boolean =>
  null !== level && "LOISIR_ADULTE" !== level && "LOISIR_JEUNE" !== level;

/** The "Bonus" tier is identified by its label ("D"), not a fixture row id. */
const isBonusTier = (tiers: PriorityTier[], tierId: number): boolean =>
  tiers.find((t) => t.id === tierId)?.label === "D";

const nextOrder = (teams: Team[], tierId: number): number => {
  const group = teamsOfTier(teams, tierId);
  return 0 === group.length ? 0 : Math.max(...group.map((t) => t.tierOrder)) + 1;
};

interface RowProps {
  team: Team;
  /** Position dans l'ordre par rang — absente en liste plate, où elle n'aurait pas de sens. */
  number?: number;
  categories: SportCategory[];
  tiers: PriorityTier[];
  onField: (team: Team, patch: Partial<TeamPayload>) => void;
  onDelete: (team: Team) => void;
  /** P2-45 — ouvre la modale « Liens » (passerelles + mutualisation) de cette équipe. */
  onOpenLinks: (team: Team) => void;
  /** Badge de rang : `short` sur la ligne (S/A/B/C/D), `full` en infobulle. */
  rankLabel: { short: string; full: string };
  /** Flèches ↑↓ : ABSENTES quand `onMove` l'est — hors ordre par rang, elles n'ont pas de sens. */
  onMove?: (dir: -1 | 1) => void;
  canUp?: boolean;
  canDown?: boolean;
  /** P2-45 — sous-ligne des liens : « Mutualisée avec … · Passerelle avec … (Préféré) ».
   *  null = ni groupe ni passerelle → aucun texte ajouté (densité nominale). */
  linksLabel?: string | null;
  /** Les colonnes du planning ouvert, rendues par l'écran hôte (aucune sur « Structure du club »). */
  planColumns?: (team: Team) => ReactNode;
  /** Vrai : nom, catégorie, genre, niveau et séances se lisent sans se modifier. */
  structureReadOnly: boolean;
  canDelete: boolean;
  /** Vrai dans un plan de période : les séances et le plafond de la saison cèdent la place à ceux des colonnes du plan. */
  inPeriod: boolean;
  /** Décochée dans le planning ouvert : la ligne s'atténue. */
  paused: boolean;
  /** Vrai quand l'en-tête ne réserve pas la place des flèches de rang : la colonne « Rang » s'élargit. */
  wideRank: boolean;
}

function TeamRow({ team, number, categories, tiers, onField, onDelete, onOpenLinks, rankLabel, canUp, canDown, onMove, linksLabel, planColumns, structureReadOnly, canDelete, inPeriod, paused, wideRank }: RowProps) {
  // Local edit buffers (saved on blur). name/sessions only change through this row ; l'entente
  // (CTC) a migré dans la modale Liens (D4), la ligne n'en porte plus que le REPÈRE.
  const [name, setName] = useState(team.name);
  const [sessions, setSessions] = useState(String(team.sessionsPerWeek));

  // Competitive team ranked "Bonus" (D) is likely a mistake — it will be
  // scheduled last. Non-blocking warning (the solver stays the authority).
  const bonusCompetitionWarning = isCompetitive(team.level) && isBonusTier(tiers, team.priorityTierId);
  // Le serveur le dit (TeamResource.isEngaged) — on ne le recalcule pas ici.
  const engaged = true === team.isEngaged;
  // Un Membre lit la ligne : champs en lecture, ni flèches, ni suppression (« Liens » reste, en lecture).
  const canWrite = useCanWrite();
  const dailyCap = inPeriod ? 1 : (team.maxSessionsPerDay ?? 1);

  return (
    // Décochée : fond atténué et texte estompé (les listes déroulantes en héritent, les champs le reçoivent).
    <div className={cn("border-t border-border py-1.5", paused && "rounded-md bg-surface-muted text-muted-foreground")}>
      <div className="flex flex-wrap items-center gap-2">
        {undefined === number ? null : <span className="w-6 shrink-0 text-center text-xs text-muted-foreground">{number}</span>}
        {/* P4-36 (b) — le rang n'existait que comme TITRE de section : invisible dès qu'on
            trie autrement, et illisible quand on cherche une équipe précise. Décision
            fondateur : un badge par ligne, et les flèches sorties du mode « Trier ». */}
        {/* `mr-6` : le badge reste étroit, sa colonne a la largeur de l'en-tête « Rang » (`w-12`, sans flèches de rang). */}
        <span className={cn("w-6 shrink-0 rounded border border-border text-center text-xs font-semibold text-muted-foreground", wideRank && "mr-6")} title={rankLabel.full}>
          {rankLabel.short}
        </span>
        {/* Les flèches ne servent QUE dans l'ordre par rang : elles déplacent au sein d'un
            rang, notion qui n'a pas de sens dans une liste triée par catégorie. Absentes
            plutôt qu'inertes — un bouton désactivé sans raison lisible est pire. */}
        {undefined !== onMove && canWrite ? (
          <span className="flex shrink-0">
            <Button size="icon" variant="ghost" className="size-7" aria-label={TEAMS_TEXTS.moveUpTeam(team.name)} disabled={true !== canUp} onClick={() => onMove(-1)}>
              <ChevronUp className="size-4" />
            </Button>
            <Button size="icon" variant="ghost" className="size-7" aria-label={TEAMS_TEXTS.moveDownTeam(team.name)} disabled={true !== canDown} onClick={() => onMove(1)}>
              <ChevronDown className="size-4" />
            </Button>
          </span>
        ) : null}
        {/* Repère d'entente (CTC), DEVANT le nom — « d'un coup d'œil » (D4, décision fondateur). */}
        {true === team.isCtc ? <CtcMark partner={team.ctcPartner} /> : null}
        {/* `grow basis-0` dès `sm` : la zone de saisie prend la place restante au lieu de se
            dimensionner sur son contenu — sinon le `pr-16` du champ du nom (repère « N/jour »)
            élargit la zone de 52 px et renvoie la corbeille à la ligne. Sous `sm`, pleine ligne. */}
        {/* Structure en lecture (plan de période) : les champs gelés prennent l'aspect d'un champ désactivé, la
            consultation d'un Membre garde le sien. */}
        <ReadOnlyFieldset
          readOnly={!canWrite || structureReadOnly}
          className={cn("flex grow basis-full flex-wrap items-center gap-2 sm:basis-0", structureReadOnly && "[&_:disabled]:cursor-not-allowed [&_:disabled]:opacity-50")}
        >
        {/* Repère « N/jour » (plus d'une séance le même jour, réglé dans Liens) : posé DANS la
            colonne du nom, à droite du champ, le texte coupé avant lui. */}
        <div className={cn("relative", TEAM_COLUMNS.name)}>
          <Input
            aria-label={TEAMS_TEXTS.colNameAria}
            compact
            className={cn(dailyCap > 1 && "pr-16 text-ellipsis", paused && "text-muted-foreground")}
            value={name}
            onChange={(e) => setName(e.target.value)}
            onBlur={() => name.trim() && name !== team.name && onField(team, { name: name.trim() })}
          />
          <span className="absolute inset-y-0 right-1.5 flex items-center">
            <DailyCapMarker max={dailyCap} />
          </span>
        </div>
        <Select aria-label={TEAMS_TEXTS.colCategory} compact className={TEAM_COLUMNS.category} value={team.sportCategoryId} onChange={(e) => onField(team, { sportCategoryId: e.target.value })}>
          {categories.map((c) => (
            <option key={c.id} value={c.id}>
              {c.name}
            </option>
          ))}
        </Select>
        <Select aria-label={TEAMS_TEXTS.colGender} compact className={TEAM_COLUMNS.gender} value={team.gender ?? ""} onChange={(e) => onField(team, { gender: (e.target.value || null) as Gender | null })}>
          {GENDER_VALUES.map((g) => (
            <option key={g} value={g}>
              {TEAMS_TEXTS.genderLabel(g)}
            </option>
          ))}
        </Select>
        <Select
            aria-label={TEAMS_TEXTS.colLevel}
            compact
            // Fond neutre : le seul grisé natif ne distinguait guère le niveau figé d'une équipe engagée.
            className={cn(TEAM_COLUMNS.level, engaged && "bg-muted text-muted-foreground")}
            value={team.level ?? ""}
            disabled={engaged}
            onChange={(e) => onField(team, { level: (e.target.value || null) as TeamLevel | null })}
          >
            {LEVEL_VALUES.map((l) => (
              <option key={l} value={l}>
                {TEAMS_TEXTS.levelLabel(l)}
              </option>
            ))}
          </Select>
        {inPeriod ? null : (
          <Input
            aria-label={TEAMS_TEXTS.colSessionsAria}
            type="number"
            min={1}
            compact
            className={cn(TEAM_COLUMNS.sessions, paused && "text-muted-foreground")}
            value={sessions}
            onChange={(e) => setSessions(e.target.value)}
            onBlur={() => Number(sessions) !== team.sessionsPerWeek && onField(team, { sessionsPerWeek: Number(sessions) })}
          />
        )}
        </ReadOnlyFieldset>
        {planColumns?.(team)}
        {/* Rang is not edited inline: changing a team's tier is done via the
            "Trier" mode (drag & drop between S/A/B/C/D zones). */}
        {/* P4-375 — le cadenas de l'équipe engagée : la raison est son nom accessible et son infobulle ;
            le pourquoi est aussi dit en texte, une fois, au-dessus de la liste. */}
        {engaged ? (
          <span role="img" aria-label={TEAMS_TEXTS.engagedRowMarker} title={TEAMS_TEXTS.engagedRowMarker} className="inline-flex shrink-0 text-muted-foreground">
            <Lock aria-hidden className="size-4" />
          </span>
        ) : (
          // Même largeur que le cadenas sur toutes les lignes : les colonnes restent alignées.
          <span aria-hidden="true" className="w-4 shrink-0" />
        )}
        {/* P2-45 — l'affordance « Liens » : une icône muette par ligne (densité nominale), à côté
            de la corbeille. Elle ouvre passerelles + mutualisation de CETTE équipe. */}
        {/* P2-45 — l'affordance « Liens » (passerelles · mutualisation · entente CTC depuis D4). */}
        <Button size="icon" variant="ghost" className="size-8" aria-label={TEAMS_TEXTS.linksOfTeam(team.name)} onClick={() => onOpenLinks(team)}>
          <Link2 className="size-4" />
        </Button>
        {canDelete ? (
          <SeasonWriteOnly>
            <Button size="icon" variant="ghost" className="size-8 text-destructive" aria-label={TEAMS_TEXTS.deleteTeam(team.name)} onClick={() => onDelete(team)}>
              <Trash2 className="size-4" />
            </Button>
          </SeasonWriteOnly>
        ) : null}
      </div>
      {linksLabel ? <p className="ml-8 mt-1 text-xs text-muted-foreground">{linksLabel}</p> : null}
      {bonusCompetitionWarning && (
        <p role="alert" className="ml-8 mt-1 text-xs text-warning">
          {TEAMS_TEXTS.bonusWarning}
        </p>
      )}
    </div>
  );
}

/** Les colonnes triables de la liste. `rang` est le défaut, et le seul qui garde les sections. */
type SortColumn = "rang" | "name" | "category" | "gender" | "level" | "sessions";

/**
 * Comparateur d'une colonne. ⚠ La catégorie se compare sur l'ORDRE SERVI par l'API (le
 * `sortOrder` du catalogue), jamais sur son nom : trier « U11 » avant « U9 » alphabétiquement
 * donnerait un second ordre de catégories dans la même application.
 */
/** Rang d'un niveau dans la hiérarchie FFBB affichée ; sans niveau ⇒ en fin. */
function levelRank(level: TeamLevel | null): number {
  const index = LEVEL_VALUES.findIndex((v) => v === level);

  return index < 0 ? Number.MAX_SAFE_INTEGER : index;
}

function compareOn(column: SortColumn, a: Team, b: Team, categoryRank: Map<string, number>): number {
  const byName = compareNamesFr(a.name, b.name);
  switch (column) {
    case "name":
      return byName;
    case "category":
      return (categoryRank.get(a.sportCategoryId) ?? Number.MAX_SAFE_INTEGER) - (categoryRank.get(b.sportCategoryId) ?? Number.MAX_SAFE_INTEGER) || byName;
    case "gender":
      return (a.gender ?? "").localeCompare(b.gender ?? "", "fr") || byName;
    case "level":
      // ⚠ Sur la HIÉRARCHIE déclarée (`LEVEL_VALUES`), pas sur l'alphabet : comparer les codes
      // de l'enum plaçait Départemental avant Élite, et les équipes sans niveau en tête
      // (revue #347). Sans niveau = en fin de liste, là où on va les compléter.
      return levelRank(a.level) - levelRank(b.level) || byName;
    case "sessions":
      return a.sessionsPerWeek - b.sessionsPerWeek || byName;
    default:
      return a.priorityTierId - b.priorityTierId || a.tierOrder - b.tierOrder || byName;
  }
}

/**
 * Un en-tête de colonne CLIQUABLE. `aria-sort` porte l'état pour les lecteurs d'écran —
 * une flèche dessinée ne dit rien à qui ne voit pas l'écran.
 */
function SortHeader({
  column,
  sort,
  onSort,
  className,
  label,
}: {
  column: SortColumn;
  sort: { column: SortColumn; dir: 1 | -1 };
  onSort: (next: { column: SortColumn; dir: 1 | -1 }) => void;
  className?: string;
  /** Libellé TEXTE (et non `children`) : il entre dans le nom accessible avec l'état. */
  label: string;
}) {
  const active = sort.column === column;
  // ⚠ `aria-sort` n'est reconnu que sur un `columnheader` — sur un span nu il est retiré de
  // l'arbre d'accessibilité (revue #347), et la flèche visible est `aria-hidden`. L'état
  // vit donc dans le NOM du bouton : sans lui, un lecteur d'écran entend « Rang, bouton »
  // avant et après le clic, et pour la colonne active comme pour les autres.
  // ⚠ Le nom dit l'ACTION, pas seulement la colonne : « Niveau de jeu » tout court entrait
  // en collision avec le champ du formulaire qui porte déjà ce nom — deux contrôles
  // différents, un seul nom, et un lecteur d'écran n'a plus de quoi les distinguer. Le test
  // l'a montré en trouvant deux éléments là où il en attendait un.
  const state = active ? (1 === sort.dir ? TEAMS_TEXTS.sortedAsc : TEAMS_TEXTS.sortedDesc) : "";

  return (
    <span className={className}>
      <button
        type="button"
        aria-label={TEAMS_TEXTS.sortByAria(label, state)}
        className={cn("inline-flex items-center gap-1 hover:text-foreground", active && "text-foreground")}
        onClick={() => onSort({ column, dir: active && 1 === sort.dir ? -1 : 1 })}
      >
        {label}
        {active ? <span aria-hidden="true">{1 === sort.dir ? "\u2191" : "\u2193"}</span> : null}
      </button>
    </span>
  );
}

// --- Sort mode (drag & drop, inter-tier) --------------------------------------

interface SortRowProps {
  team: Team;
  canUp: boolean;
  canDown: boolean;
  onArrow: (dir: -1 | 1) => void;
}

/** Compact sortable row: drag handle + name + up/down arrows (a11y fallback). No delete/edit. */
function SortableTeamRow({ team, canUp, canDown, onArrow }: SortRowProps) {
  // Glisser-déposer inerte pour un Membre : il ne réordonne rien.
  const canWrite = useCanWrite();
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({ id: team.id, disabled: !canWrite });
  const style = { transform: CSS.Transform.toString(transform), transition, opacity: isDragging ? 0.4 : 1 };
  return (
    <div ref={setNodeRef} style={style} className="flex items-center gap-2 rounded-md border border-border bg-background px-2 py-2">
      <button type="button" className="-m-1 cursor-grab touch-none rounded p-1 text-muted-foreground hover:text-foreground" aria-label={TEAMS_TEXTS.dragHandleAria} {...attributes} {...listeners}>
        <GripVertical className="size-4" />
      </button>
      <span className="flex flex-1 items-center text-sm">
        {true === team.isCtc ? <CtcMark partner={team.ctcPartner} /> : null}
        {team.name}
      </span>
      <Button size="icon" variant="ghost" className="size-7" aria-label={TEAMS_TEXTS.moveUp} disabled={!canUp} onClick={() => onArrow(-1)}>
        <ChevronUp className="size-4" />
      </Button>
      <Button size="icon" variant="ghost" className="size-7" aria-label={TEAMS_TEXTS.moveDown} disabled={!canDown} onClick={() => onArrow(1)}>
        <ChevronDown className="size-4" />
      </Button>
    </div>
  );
}

interface TierZoneProps {
  tier: PriorityTier;
  teamIds: string[];
  teamById: Map<string, Team>;
  onArrow: (tierId: number, teamId: string, dir: -1 | 1) => void;
  /** #7 — inverse l'ordre de CETTE zone de rang (jamais toute la liste). */
  onReverse: (tierId: number) => void;
}

/** A droppable tier zone — always visible during sort so teams can be dropped across tiers. */
function TierZone({ tier, teamIds, teamById, onArrow, onReverse }: TierZoneProps) {
  const { setNodeRef, isOver } = useDroppable({ id: `zone-${tier.id}` });
  return (
    <section>
      <div className="mb-1 flex items-center justify-between gap-2">
        <h3 className="text-sm font-semibold">{tierGroupLabel(tier)}</h3>
        {/* #7 — un bouton par zone : inverse l'ordre de CE rang seul. Nom accessible
            CONTEXTUALISÉ par le rang (A11Y-28), le libellé visible restant court. */}
        {teamIds.length > 1 ? (
          <Button size="sm" variant="ghost" aria-label={TEAMS_TEXTS.reverseRankOrder(tier.label)} onClick={() => onReverse(tier.id)}>
            <ArrowUpDown className="size-4" />
            {TEAMS_TEXTS.reverseOrder}
          </Button>
        ) : null}
      </div>
      <SortableContext items={teamIds} strategy={verticalListSortingStrategy}>
        <div ref={setNodeRef} className={cn("flex min-h-14 flex-col gap-1.5 rounded-lg border-2 border-dashed p-2 transition-colors", isOver ? "border-accent bg-accent/5" : "border-border")}>
          {0 === teamIds.length ? (
            <p className="py-2 text-center text-xs text-muted-foreground">{TEAMS_TEXTS.dropHere}</p>
          ) : (
            teamIds.map((id, i) => {
              const team = teamById.get(id);
              return team ? <SortableTeamRow key={id} team={team} canUp={i > 0} canDown={i < teamIds.length - 1} onArrow={(dir) => onArrow(tier.id, id, dir)} /> : null;
            })
          )}
        </div>
      </SortableContext>
    </section>
  );
}

const zoneTierId = (id: string): number | null => (id.startsWith("zone-") ? Number(id.slice(5)) : null);

interface TeamsEditorProps {
  /** Les colonnes du planning ouvert, rendues sur chaque ligne par l'écran hôte. */
  planColumns?: (team: Team) => ReactNode;
  /** Les en-têtes de ces colonnes, posés dans la rangée d'en-têtes à leur place. */
  planHeaders?: ReactNode;
  /** Les équipes décochées dans le planning ouvert : leur ligne s'atténue. */
  pausedTeamIds?: ReadonlySet<string>;
  /** `read` : ni ajout, ni import, ni modification du nom, des réglages ni de l'ordre d'une équipe. */
  structure: "edit" | "read";
  canDelete: boolean;
  /**
   * Le plan de période ouvert au Wizard : ses colonnes portent les séances et le plafond (la ligne n'affiche plus ceux de
   * la saison), la mutualisation et ses totaux sont ceux du plan, et la modale Liens s'y ancre (mutualisation) et
   * équipes décochées non offertes.
   */
  periodPlan?: { id: string; sessionsOf: (team: Team) => number };
  /** Le planning ouvert au Wizard (saison ou période) : la modale Liens y coche les passerelles du club pour ce planning. Absent (« Structure du club ») : elles s'y éditent. */
  linksPlanId?: string;
}

/**
 * L'éditeur des équipes du club, monté par « Structure du club » (onglet Équipes) et par l'étape
 * Équipes du Wizard du planning de saison. Un Membre le lit : chaque geste d'écriture est réservé
 * au gestionnaire dans une saison non archivée (`useCanWrite`, `SeasonWriteOnly`). Le bouton « Trier » se pose dans le pied de page
 * du Wizard (`useWizardFooter`) : hors Wizard, il n'est pas offert.
 */
export function TeamsEditor({ planColumns, planHeaders, pausedTeamIds, structure, canDelete, periodPlan, linksPlanId }: TeamsEditorProps) {
  const structureReadOnly = "read" === structure;
  const inPeriod = undefined !== periodPlan;
  const planAnchor = periodPlan?.id ?? null;
  const { data: teams = [] } = useTeams();
  const { data: categories = [], isLoading: categoriesLoading } = useSportCategories();
  const { data: tiers = [] } = usePriorityTiers();
  // P3-16 — ces trois collections n'étaient chargées ICI que pour compter l'impact d'une
  // suppression depuis le cache. Le serveur le fait désormais : trois requêtes de moins, et
  // surtout un compte qui ne peut plus sous-estimer ce qu'il ignore.
  // P2-27 — le repère « mutualisée » sur chaque ligne : les groupes du SOCLE (l'éditeur de saison
  // P2-51 — la sous-ligne « Mutualisée avec … » lit les blocs de mutualisation du SOCLE (SEULE
  // notion depuis PR-7). Sans param le provider renvoie socle ET périodes → on filtre. Dans un plan de
  // période, les blocs de CE plan.
  const { data: sharedBlocks = [] } = useSharedTrainingBlocks(planAnchor);
  // P2-45 — les passerelles du club, SERVIES par le module matchs (régime 1, aucune redérivation) : elles nourrissent
  // la sous-ligne « Passerelle avec … » et la modale Liens.
  const { data: teamLinks = [] } = useTeamLinks();
  const [linksTeam, setLinksTeam] = useState<Team | null>(null);
  // P3-7 — l'import FBI des équipes (onboarding). Jamais quand la structure se lit (`read`, plan de période).
  const [importOpen, setImportOpen] = useState(false);
  // Chantier G — l'import du parc par IA (onboarding). Même porte d'entrée saison-seule ; le prompt
  // embarque le périmètre DÉJÀ saisi (équipes/gymnases/coachs), d'où les deux lectures voisines.
  const [parcOpen, setParcOpen] = useState(false);
  const { data: parcVenues = [] } = useVenues();
  // La saison de TRAVAIL résolue (X-Season-Id, sinon saison courante serveur) : c'est
  // exactement ce que l'en-tête posera, donc le seasonId du corps que le serveur exige.
  const workingSeasonId = useWorkingSeason()?.id;
  const create = useCreateTeam();
  const update = useUpdateTeam();
  const del = useDeleteTeam();
  const reorder = useReorderTeams();
  const [toDelete, setToDelete] = useState<Team | null>(null);
  // P3-16 — l'impact vient du serveur (et dit si la suppression est forte).
  const teamImpact = useDeletionImpact("team", toDelete?.id ?? null);
  // Les matchs que la suppression emporte, comptés par le serveur (ligne `team_fixture` de l'annonce).
  const engagedFixtures = teamImpact.data?.lines.find((line) => "team_fixture" === line.key)?.count ?? 0;

  // P2-21 lot A — la modale d'annonce de l'import automatique FFBB (décision
  // fondateur 2026-08-04 : « le gestionnaire n'a rien à faire, il constate que
  // 10 équipes sont déjà chargées »). Gate = VÉRITÉ SERVEUR (`ffbbTeamsImported`,
  // posée par l'importeur) : la seule absence du flag localStorage faisait mentir
  // la modale à tout club à saisie manuelle vu d'un navigateur vierge — et
  // bloquait chaque spec e2e (CI suspendue 30 min, 2026-08-04). Le flag
  // localStorage ne sert plus qu'à la rendre one-shot par club.
  const { data: me } = useMe();
  const canWrite = useCanWrite();
  const clubId = me?.club?.id;
  const imported = true === me?.club?.ffbbTeamsImported;
  const onboarding = undefined !== me && !me.seasonPlan?.hasFinishedVersion;
  const [noticeDismissed, setNoticeDismissed] = useState(false);
  // Dérivé au render (pas de setState en effect) : le flag n'est posé qu'à la
  // FERMETURE — un refresh avant lecture re-montre la modale, c'est voulu.
  const noticeSeen = useMemo(
    () => (undefined === clubId ? true : null !== window.localStorage.getItem(`ffbb-teams-import-notice-${clubId}`)),
    [clubId],
  );
  const importNotice = canWrite && imported && onboarding && teams.length > 0 && !noticeSeen && !noticeDismissed;
  const dismissImportNotice = () => {
    setNoticeDismissed(true);
    if (undefined !== clubId) {
      window.localStorage.setItem(`ffbb-teams-import-notice-${clubId}`, "1");
    }
  };

  const [name, setName] = useState("");
  const [nameError, setNameError] = useState(false);
  const [catError, setCatError] = useState(false);
  const nameRef = useRef<HTMLInputElement>(null);
  const [catId, setCatId] = useState("");
  const [tierId, setTierId] = useState(1);
  const [gender, setGender] = useState<Gender | "">("");
  const [level, setLevel] = useState<TeamLevel | "">("");
  const [sessions, setSessions] = useState("2");
  // ⚠ PLUS de catégorie par défaut (revue #347). Le défaut valait `categories[0]`, ce que
  // le catalogue réordonné transforme en « Vétéran » pour TOUS les clubs : un club de jeunes
  // qui saisit ses vingt équipes d'affilée — le flux que ce lot optimise justement — les
  // classait toutes en vétéran, et la catégorie pilote les contraintes d'âge. L'ordre
  // précédent étant aléatoire, ce n'était pas une régression stricte : c'était un mauvais
  // défaut par hasard, que ce lot rendait mauvais par construction. On demande donc un
  // choix explicite, refusé à la soumission comme l'est déjà un nom vide.
  const effectiveCat = catId;

  // D-26 : la numérotation suit l'AFFICHAGE (groupTeamsByTier, seau « Autres » compris) —
  // sans les rangs elle triait par id brut et la colonne « # » se lisait 1, 2, 4, 5… 3.
  const numberOf = new Map(orderedTeams(teams, tiers).map((r) => [r.team.id, r.globalNumber]));

  // P4-36 (c) — trier par une AUTRE colonne que le rang est incompatible avec un affichage
  // en sections : « trié par catégorie » donnerait cinq listes triées séparément, ce qui ne
  // répond pas à la question posée. Décision fondateur : le rang garde les sections, toute
  // autre colonne bascule en LISTE PLATE — et le badge de rang, ajouté en (b), empêche d'y
  // perdre l'information que les titres de section portaient.
  const [sort, setSort] = useState<{ column: SortColumn; dir: 1 | -1 }>({ column: "rang", dir: 1 });
  const byRank = "rang" === sort.column;
  // La place des flèches de rang dans l'en-tête ; sans elle, la colonne « Rang » s'élargit (en-tête et badge).
  const reorderColumn = byRank && canWrite && !structureReadOnly;
  // ⚠ `groupTeamsByTier` et non `usedTiers`/`teamsOfTier` (revue #347) : le helper partagé
  // range les équipes au rang DÉRIVÉ dans un seau « Autres » et documente qu'aucune n'est
  // jamais perdue. Sans lui, une telle équipe était visible en liste plate et s'évanouissait
  // au retour sur « Rang » — ni supprimable ni reclassable depuis l'écran qui en a la charge.
  const rankGroups = -1 === sort.dir ? [...groupTeamsByTier(teams, tiers)].reverse() : groupTeamsByTier(teams, tiers);
  const rankLabelOf = (team: Team): { short: string; full: string } => {
    const tier = tiers.find((t) => t.id === team.priorityTierId) ?? null;

    return { short: tier?.label ?? "?", full: tierGroupLabel(tier ?? null) };
  };
  // Repère « mutualisée avec … » par équipe — nommer les co-équipières, jamais un simple pictogramme.
  // Portée : le socle, ou le plan de période ouvert.
  const baseBlocks = sharedBlocks.filter((b) => planAnchor === b.schedulePlanId);
  const teamNameById = new Map(teams.map((t) => [t.id, t.name]));
  const nameOf = (id: string): string => teamNameById.get(id) ?? "?";
  // #11 — le total M rapporté par la sous-ligne « … séance(s) sur M … » est celui du plan : la valeur de
  // saison de l'équipe sur le socle, les séances de la ligne dans un plan de période.
  const teamSessionsById = new Map(teams.map((t) => [t.id, periodPlan?.sessionsOf(t) ?? t.sessionsPerWeek]));
  // P2-51 PR-6 + #11 — la sous-ligne nomme, par bloc, le nombre de séances mutualisées sur M (helper pur, testé).
  const mutualiseLabelOf = (teamId: string): string | null => mutualisedTeammateLabel(teamId, baseBlocks, nameOf, teamSessionsById.get(teamId) ?? 0);
  // P2-45 — le repère « passerelle » : nomme la co-équipière ET l'INTENSITÉ (tranchage fondateur),
  // lue telle quelle du lien servi (jamais recalculée). Une équipe peut être passerelée à plusieurs.
  const bridgeLabelOf = (teamId: string): string | null => {
    const parts = teamLinks
      .filter((l) => l.teamAId === teamId || l.teamBId === teamId)
      .map((l) => {
        const other = l.teamAId === teamId ? l.teamBId : l.teamAId;
        return `${teamNameById.get(other) ?? "?"} (${INTENSITY_LABEL[l.trainingIntensity]})`;
      });
    return parts.length > 0 ? `Passerelle avec ${parts.join(", ")}` : null;
  };
  // D4 — le segment d'entente (CTC), EN TÊTE de la sous-ligne : « Entente (CTC) avec … » (ou
  // « Entente (CTC) » sans partenaire). Repère de club, jamais une règle moteur.
  const ctcLabelOf = (team: Team): string | null => {
    if (true !== team.isCtc) {
      return null;
    }
    const partner = team.ctcPartner?.trim();
    return partner ? TEAMS_TEXTS.ctcSublineWith(partner) : TEAMS_TEXTS.ctcSubline;
  };
  // La sous-ligne combinée : « Entente (CTC) avec … · Mutualisée avec … · Passerelle avec … (Préféré) ».
  // Sans entente, lien ni groupe, `null` → aucun texte (densité nominale, l'icône Liens suffit).
  const linksLabelOf = (team: Team): string | null => {
    const combined = [ctcLabelOf(team), mutualiseLabelOf(team.id), bridgeLabelOf(team.id)].filter((x): x is string => null !== x);
    return combined.length > 0 ? combined.join(" · ") : null;
  };
  const categoryRank = new Map(categories.map((c, index) => [c.id, index]));
  const flatTeams = [...teams].sort((a, b) => sort.dir * compareOn(sort.column, a, b, categoryRank));

  // Déplacer d'un rang : on renvoie l'ordre COMPLET, comme le mode « Trier » à sa sortie —
  // un envoi partiel laisserait les équipes sans `tierOrder` explicite là où elles sont.
  // ⚠ Les flèches se TAISENT tant qu'un ordre est en vol (revue #347). Deux pièges
  // sinon : juste après « Terminer le tri », la liste normale se réaffiche avec un `teams`
  // encore PÉRIMÉ (l'invalidation n'a lieu qu'au `onSuccess`), et un clic y reconstruirait
  // l'ordre complet depuis l'état d'AVANT le glisser-déposer — annulant en silence le
  // reclassement qu'on venait de faire. Le double-clic rapide a la même racine.
  const reorderBusy = reorder.isPending;
  const moveInTier = (team: Team, dir: -1 | 1) => {
    if (reorderBusy) {
      return;
    }
    const group = teamsOfTier(teams, team.priorityTierId);
    const from = group.findIndex((t) => t.id === team.id);
    const to = from + dir;
    if (from < 0 || to < 0 || to >= group.length) {
      return;
    }
    const swapped = [...group];
    [swapped[from], swapped[to]] = [swapped[to], swapped[from]];
    const items = tiers.flatMap((tier) =>
      (tier.id === team.priorityTierId ? swapped : teamsOfTier(teams, tier.id)).map((t, index) => ({ id: t.id, priorityTierId: tier.id, tierOrder: index })),
    );
    reorder.mutate(items);
  };

  const onField = (team: Team, patch: Partial<TeamPayload>) => {
    const extra: Partial<TeamPayload> = "priorityTierId" in patch ? { tierOrder: nextOrder(teams, patch.priorityTierId as number) } : {};
    update.mutate({ id: team.id, body: payload(team, { ...patch, ...extra }) });
  };

  const addTeam = (event: FormEvent) => {
    event.preventDefault();
    if ("" === name.trim()) {
      // Silent no-op was frustrating: surface why + jump to the empty field.
      setNameError(true);
      nameRef.current?.focus();
      return;
    }
    if ("" === effectiveCat) {
      setCatError(true);
      return;
    }
    setNameError(false);
    setCatError(false);
    create.mutate({
      name: name.trim(),
      sportCategoryId: effectiveCat,
      priorityTierId: tierId,
      tierOrder: nextOrder(teams, tierId),
      gender: gender || null,
      level: level || null,
      sessionsPerWeek: Number(sessions),
    });
    setName("");
    // Return focus to the name field so the next team can be typed straight away.
    nameRef.current?.focus();
  };

  // --- Sort mode: local reordering, committed atomically on exit ---
  const { setFooterExtra, setSuppressScrollJump } = useWizardFooter();
  const [sortMode, setSortMode] = useState(false);
  const [lanes, setLanes] = useState<Record<number, string[]>>({});
  const [activeId, setActiveId] = useState<string | null>(null);
  const lanesRef = useRef(lanes);
  const reorderRef = useRef(reorder);
  const tiersRef = useRef(tiers);
  // Dirty = the user reordered but hasn't committed yet. Guards the flush-on-exit.
  const dirtyRef = useRef(false);
  useEffect(() => {
    reorderRef.current = reorder;
    tiersRef.current = tiers;
  });

  // Build the atomic reorder payload from the current lanes and persist it.
  // Reads everything through refs so the callback is stable — the flush-on-exit
  // effect below must fire ONLY on unmount, never on a tiers refetch.
  const flushSort = useCallback(() => {
    if (!dirtyRef.current) {
      return;
    }
    const items: { id: string; priorityTierId: number; tierOrder: number }[] = [];
    for (const tier of tiersRef.current) {
      (lanesRef.current[tier.id] ?? []).forEach((id, index) => items.push({ id, priorityTierId: tier.id, tierOrder: index }));
    }
    dirtyRef.current = false;
    if (items.length > 0) {
      reorderRef.current.mutate(items);
    }
  }, []);

  // Commit any pending reorder when the step unmounts (e.g. the user clicks
  // "Suivant" while still in sort mode) — otherwise the order was lost.
  useEffect(() => () => flushSort(), [flushSort]);
  const sortedTiers = [...tiers].sort((a, b) => a.id - b.id);
  const teamById = new Map(teams.map((t) => [t.id, t] as const));

  const setBothLanes = (next: Record<number, string[]>) => {
    lanesRef.current = next;
    dirtyRef.current = true;
    setLanes(next);
  };

  // Enter → snapshot the current order into lanes; exit → persist the whole
  // ordering in ONE atomic call (every team gets an explicit tierOrder = index,
  // so anyone without a number gets one). Lanes are edited locally during sort;
  // the server is not re-read until exit, so manual order isn't reverted by the
  // name-sort.
  const toggleSort = useCallback(() => {
    if (sortMode) {
      flushSort();
      setSortMode(false);
      return;
    }
    const next: Record<number, string[]> = {};
    for (const tier of tiers) {
      next[tier.id] = teamsOfTier(teams, tier.id).map((t) => t.id);
    }
    lanesRef.current = next;
    dirtyRef.current = false;
    setLanes(next);
    setSortMode(true);
  }, [sortMode, teams, tiers, flushSort]);

  // Register the "Trier" toggle in the wizard footer, left of "Suivant".
  useEffect(() => {
    setFooterExtra(
      // « Trier » réordonne (écriture) : jamais offert à un Membre, ni quand la structure se lit.
      teams.length > 0 && canWrite && !structureReadOnly ? (
        <Button size="sm" variant={sortMode ? "default" : "outline"} onClick={toggleSort}>
          <ArrowUpDown className="size-4" />
          {sortMode ? TEAMS_TEXTS.sortFinish : TEAMS_TEXTS.sortTrier}
        </Button>
      ) : null,
    );
    return () => setFooterExtra(null);
  }, [sortMode, teams.length, canWrite, structureReadOnly, toggleSort, setFooterExtra]);

  // Hide the floating scroll-jump arrows during drag-reorder (they'd sit over
  // the drop zones and a mis-click would scroll-jump mid-sort).
  useEffect(() => {
    setSuppressScrollJump(sortMode);
    return () => setSuppressScrollJump(false);
  }, [sortMode, setSuppressScrollJump]);

  const laneOf = (id: string): number | null => {
    const zone = zoneTierId(id);
    if (null !== zone) {
      return zone;
    }
    for (const [t, ids] of Object.entries(lanesRef.current)) {
      if (ids.includes(id)) {
        return Number(t);
      }
    }
    return null;
  };

  const onDragEnd = (event: DragEndEvent) => {
    setActiveId(null);
    const { active, over } = event;
    if (null === over) {
      return;
    }
    const from = laneOf(String(active.id));
    const to = laneOf(String(over.id));
    if (null === from || null === to) {
      return;
    }
    const next = { ...lanesRef.current };
    if (from === to) {
      const items = [...(next[from] ?? [])];
      const oldIdx = items.indexOf(String(active.id));
      const overZone = zoneTierId(String(over.id));
      const newIdx = null !== overZone ? items.length - 1 : items.indexOf(String(over.id));
      if (oldIdx < 0 || newIdx < 0 || oldIdx === newIdx) {
        return;
      }
      next[from] = arrayMove(items, oldIdx, newIdx);
    } else {
      const src = [...(next[from] ?? [])];
      const dst = [...(next[to] ?? [])];
      src.splice(src.indexOf(String(active.id)), 1);
      const overZone = zoneTierId(String(over.id));
      let idx = null !== overZone ? dst.length : dst.indexOf(String(over.id));
      if (idx < 0) {
        idx = dst.length;
      }
      dst.splice(idx, 0, String(active.id));
      next[from] = src;
      next[to] = dst;
    }
    setBothLanes(next);
  };

  const moveInLane = (laneId: number, teamId: string, dir: -1 | 1) => {
    const items = [...(lanesRef.current[laneId] ?? [])];
    const idx = items.indexOf(teamId);
    const j = idx + dir;
    if (idx < 0 || j < 0 || j >= items.length) {
      return;
    }
    setBothLanes({ ...lanesRef.current, [laneId]: arrayMove(items, idx, j) });
  };

  // #7 — inverse l'ordre des équipes d'UNE SEULE zone de rang (jamais toute la liste), via le même
  // mécanisme que le glisser-déposer : on réécrit les lanes locales, la sortie du mode (flushSort)
  // persiste l'ordre COMPLET, les autres rangs intacts.
  const reverseLane = (laneId: number) => {
    const items = [...(lanesRef.current[laneId] ?? [])];
    if (items.length < 2) {
      return;
    }
    setBothLanes({ ...lanesRef.current, [laneId]: items.reverse() });
  };

  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 4 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates }),
  );

  return (
    <div className="@container">
      {/* No inner "Équipes" heading: the sticky wizard header already shows
          "Étape 1/6 · Équipes" (WizardLayout). Keep the contextual description. */}
      <p className="mb-2 text-sm text-muted-foreground">
        {TEAMS_TEXTS.introLead}
        <strong>{TEAMS_TEXTS.introRankWord}</strong>
        {TEAMS_TEXTS.introRankRest} {TEAMS_TEXTS.introLevelLead}
        <strong>{TEAMS_TEXTS.introLevelWord}</strong>
        {TEAMS_TEXTS.introLevelRest}
      </p>
      <div className="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-muted-foreground">
        {(Object.entries(TIER_MEANING) as [string, string][]).map(([label, meaning]) => (
          <span key={label}>
            <strong className="text-foreground">{label}</strong> {meaning}
          </span>
        ))}
      </div>

      {sortMode ? (
        <>
          <p className="mb-3 text-sm text-muted-foreground">
            {TEAMS_TEXTS.sortModeIntroLead}
            <strong>{TEAMS_TEXTS.sortModeIntroStrong}</strong>
            {TEAMS_TEXTS.sortModeIntroRest}
          </p>
          <DndContext
            sensors={sensors}
            collisionDetection={closestCorners}
            onDragStart={(event) => setActiveId(String(event.active.id))}
            onDragCancel={() => setActiveId(null)}
            onDragEnd={onDragEnd}
          >
            <div className="flex flex-col gap-4">
              {sortedTiers.map((tier) => (
                <TierZone key={tier.id} tier={tier} teamIds={lanes[tier.id] ?? []} teamById={teamById} onArrow={moveInLane} onReverse={reverseLane} />
              ))}
            </div>
            <DragOverlay>
              {null !== activeId ? <div className="rounded-md border border-accent bg-background px-3 py-2 text-sm shadow-lg">{teamById.get(activeId)?.name}</div> : null}
            </DragOverlay>
          </DndContext>
        </>
      ) : (
        <>
          {/* P3-7 — l'import FBI des équipes, au-dessus du formulaire d'ajout. Visible liste
              vide OU pleine ; hors mode « Trier ». Absent quand la structure se lit (plan de période). */}
          {structureReadOnly ? null : (
          <SeasonWriteOnly>
          <div className="mb-4 flex flex-wrap gap-2">
            <Button variant="outline" size="sm" onClick={() => setImportOpen(true)}>
              <FileUp className="size-4" />
              {TEAMS_TEXTS.importFromFbi}
            </Button>
            <Button variant="outline" size="sm" onClick={() => setParcOpen(true)}>
              <Sparkles className="size-4" />
              {WIZARD_TEXTS.importParcWithAi}
            </Button>
          </div>
          {/* P4-36 (a) — l'en-tête ne vivait QUE dans la branche « au moins une équipe »,
              alors que le formulaire est au-dessus et n'a que des placeholders : un club
              neuf saisissait sa première équipe à l'aveugle. Il nomme donc les champs DU
              FORMULAIRE, dont les colonnes diffèrent de celles de la liste (rang ici,
              numéro et suppression là-bas). */}
          {/* Chaque champ porte son intitulé au-dessus de lui (masqué aux lecteurs d'écran, qui lisent
              l'`aria-label`) : un en-tête de colonnes séparé se désaligne dès que la ligne passe à la
              ligne. Deux groupes : nom, catégorie, genre ; puis niveau, séances, rang et le bouton, à
              droite — sur une tablette, le second passe sous le premier, le bouton jamais seul. */}
          <form onSubmit={addTeam} className="mb-6 flex flex-wrap items-end gap-2 rounded-lg border border-border bg-card p-3 text-sm">
            <div className="flex min-w-0 flex-[1_1_28rem] items-end gap-2">
              <div className={cn("flex flex-col gap-0.5", TEAM_COLUMNS.name)}>
                <span aria-hidden="true" className={CAPTION_CLASS}>{TEAMS_TEXTS.colName}</span>
                <Input
                  ref={nameRef}
                  aria-label={TEAMS_TEXTS.colName}
                  aria-invalid={nameError}
                  aria-describedby={nameError ? "team-name-error" : undefined}
                  placeholder={TEAMS_TEXTS.colName}
                  compact
                  className={nameError ? "border-destructive focus-visible:ring-destructive" : ""}
                  value={name}
                  onChange={(e) => {
                    setName(e.target.value);
                    if (nameError) {
                      setNameError(false);
                    }
                  }}
                />
              </div>
              <div className={cn("flex shrink-0 flex-col gap-0.5", TEAM_COLUMNS.category)}>
                <span aria-hidden="true" className={CAPTION_CLASS}>{TEAMS_TEXTS.colCategory}</span>
                <Select
                  aria-label={TEAMS_TEXTS.colCategory}
                  aria-invalid={catError}
                  aria-describedby={catError ? "team-cat-error" : undefined}
                  compact
                  className={catError ? "border-destructive focus-visible:ring-destructive" : ""}
                  value={effectiveCat}
                  onChange={(e) => {
                    setCatId(e.target.value);
                    setCatError(false);
                  }}
                >
                  <option value="">{TEAMS_TEXTS.categoryPlaceholderOption}</option>
                  {categories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </Select>
              </div>
              <div className={cn("flex shrink-0 flex-col gap-0.5", TEAM_COLUMNS.gender)}>
                <span aria-hidden="true" className={CAPTION_CLASS}>{TEAMS_TEXTS.colGender}</span>
                <Select aria-label={TEAMS_TEXTS.colGender} compact value={gender} onChange={(e) => setGender(e.target.value as Gender | "")}>
                  {GENDER_VALUES.map((g) => (
                    <option key={g} value={g}>
                      {TEAMS_TEXTS.genderLabel(g)}
                    </option>
                  ))}
                </Select>
              </div>
            </div>
            <div className="flex flex-[1_1_auto] flex-wrap items-end gap-2">
              <div className={cn("flex flex-col gap-0.5", TEAM_COLUMNS.level)}>
                <span aria-hidden="true" className={CAPTION_CLASS}>{TEAMS_TEXTS.colLevel}</span>
                <Select aria-label={TEAMS_TEXTS.colLevel} compact value={level} onChange={(e) => setLevel(e.target.value as TeamLevel | "")}>
                  {LEVEL_VALUES.map((l) => (
                    <option key={l} value={l}>
                      {TEAMS_TEXTS.levelLabel(l)}
                    </option>
                  ))}
                </Select>
              </div>
              <div className={cn("flex flex-col gap-0.5", TEAM_COLUMNS.sessions)}>
                <span aria-hidden="true" className={CAPTION_CLASS}>{TEAMS_TEXTS.colSessions}</span>
                <Input aria-label={TEAMS_TEXTS.colSessionsAria} type="number" min={1} compact value={sessions} onChange={(e) => setSessions(e.target.value)} />
              </div>
              <div className={cn("flex flex-col gap-0.5", TEAM_COLUMNS.tier)}>
                <span aria-hidden="true" className={CAPTION_CLASS}>{TEAMS_TEXTS.colRank}</span>
                <Select aria-label={TEAMS_TEXTS.colRank} compact value={tierId} onChange={(e) => setTierId(Number(e.target.value))}>
                  {tiers.map((t) => (
                    <option key={t.id} value={t.id}>
                      {tierGroupLabel(t)}
                    </option>
                  ))}
                </Select>
              </div>
              {/* Désarmé tant que les catégories chargent : un submit précoce
                  enverrait sportCategoryId undefined → 422 (course vue en e2e). */}
              <Button type="submit" size="sm" className="ml-auto" disabled={create.isPending || categoriesLoading}>
                <Plus className="size-3.5" />
                {TEAMS_TEXTS.addTeam}
              </Button>
            </div>
          </form>
          </SeasonWriteOnly>
          )}
          {/* AUD-A11Y-13 — `aria-invalid` disait « ce champ est fautif » sans jamais dire
          POURQUOI : le message existait à côté, non relié. Un lecteur d'écran l'annonce
          une fois par `role="alert"` (interruption), puis le champ redevient muet — on
          revient dessus, on sait que c'est faux, on ne sait plus ce qu'on doit corriger.
          `aria-describedby` le rattache : le motif se relit avec le champ, à volonté. */}
          {nameError ? (
            <p id="team-name-error" role="alert" className="-mt-4 mb-4 text-sm text-destructive">
              {TEAMS_TEXTS.nameRequired}
            </p>
          ) : null}
          {catError ? (
            <p id="team-cat-error" role="alert" className="-mt-4 mb-4 text-sm text-destructive">
              {TEAMS_TEXTS.categoryRequired}
            </p>
          ) : null}

          {0 === teams.length ? (
            <EmptyHint>{TEAMS_TEXTS.noTeamsYet}</EmptyHint>
          ) : (
            <div className="flex flex-col gap-4">
              {teams.some((t) => true === t.isEngaged) && (
                // UNE fois pour la liste : après un import FBI, presque toutes les lignes
                // sont engagées — répéter les deux phrases sous chacune en ferait du bruit
                // qu'on ne lit plus. Chaque ligne porte son propre marqueur court.
                <p className="rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-muted-foreground">
                  {TEAMS_TEXTS.engagedReason}
                  {TEAMS_TEXTS.engagedListRest}
                </p>
              )}
              {/* Les en-têtes ne valent que si la ligne tient sur une rangée : sous ce palier (mesuré
                  sur la largeur de l'éditeur, Wizard avec son rail compris), les lignes passent sur deux
                  rangées et les en-têtes se masquent ; chaque champ garde son nom accessible. */}
              <div className="hidden items-center gap-2 px-2 text-xs font-medium text-muted-foreground @min-[62rem]:flex">
                {/* Le « # » est la position dans l'ordre par RANG : en liste plate il se
                    lirait 7, 3, 14, 1… soit comme un défaut d'affichage (revue #347). Il
                    sort avec les sections ; le badge, lui, garde le rang sur chaque ligne. */}
                {byRank ? <span className="w-6 text-center">#</span> : null}
                {/* Sans flèches de rang, `w-12` : « Rang » et sa flèche de tri tiennent dans la colonne, calés à gauche
                    comme le badge (`mr-6`). Avec elles, `w-6` : à 1280 en Wizard, 24 px de plus renvoient « Séances » à la ligne. */}
                <SortHeader column="rang" sort={sort} onSort={setSort} className={reorderColumn ? "w-6 text-center" : "w-12 shrink-0"} label={TEAMS_TEXTS.colRank} />
                {/* La place des flèches, seulement là où les lignes les portent. */}
                {reorderColumn ? <span className="w-14" /> : null}
                <SortHeader column="name" sort={sort} onSort={setSort} className={TEAM_COLUMNS.name} label={TEAMS_TEXTS.colName} />
                <SortHeader column="category" sort={sort} onSort={setSort} className={TEAM_COLUMNS.category} label={TEAMS_TEXTS.colCategory} />
                <SortHeader column="gender" sort={sort} onSort={setSort} className={TEAM_COLUMNS.gender} label={TEAMS_TEXTS.colGender} />
                <SortHeader column="level" sort={sort} onSort={setSort} className={TEAM_COLUMNS.level} label={TEAMS_TEXTS.colLevel} />
                {inPeriod ? null : <SortHeader column="sessions" sort={sort} onSort={setSort} className={TEAM_COLUMNS.sessions} label={TEAMS_TEXTS.colSessions} />}
                {planHeaders}
                <span aria-hidden="true" className="w-4 shrink-0" />
                {/* La place du bouton « Liens » de chaque ligne. */}
                <span aria-hidden="true" className="w-8 shrink-0" />
                {canDelete ? (
                  <SeasonWriteOnly>
                    <span className="w-8 text-right">{TEAMS_TEXTS.colDelete}</span>
                  </SeasonWriteOnly>
                ) : null}
              </div>
              {byRank ? (
                // Le SENS s'applique aussi au rang (revue #347) : sans ça, un second clic
                // peignait une flèche descendante et n'inversait rien — l'écran affirmait
                // avoir obéi, et le lecteur d'écran annonçait un tri inexistant.
                rankGroups.map(({ tier, teams: group }) => (
                  <section key={tier?.id ?? "orphan"}>
                    <h3 className="mb-1 text-sm font-semibold">{tierGroupLabel(tier)}</h3>
                    <div className="rounded-lg border border-border bg-card px-2">
                      {group.map((team, index) => (
                        <TeamRow
                          key={team.id}
                          team={team}
                          number={numberOf.get(team.id) ?? 0}
                          categories={categories}
                          tiers={tiers}
                          onField={onField}
                          onDelete={setToDelete}
                          onOpenLinks={setLinksTeam}
                          rankLabel={rankLabelOf(team)}
                          canUp={index > 0 && !reorderBusy}
                          canDown={index < group.length - 1 && !reorderBusy}
                          onMove={null === tier || structureReadOnly ? undefined : (dir) => moveInTier(team, dir)}
                          linksLabel={linksLabelOf(team)}
                          planColumns={planColumns}
                          structureReadOnly={structureReadOnly}
                          canDelete={canDelete}
                          inPeriod={inPeriod}
                          paused={true === pausedTeamIds?.has(team.id)}
                          wideRank={!reorderColumn}
                        />
                      ))}
                    </div>
                  </section>
                ))
              ) : (
                // Liste PLATE : les sections n'auraient plus de sens (le tri les traverserait),
                // et le badge de rang par ligne porte l'information qu'elles donnaient.
                <div className="rounded-lg border border-border bg-card px-2">
                  {flatTeams.map((team) => (
                    <TeamRow key={team.id} team={team} categories={categories} tiers={tiers} onField={onField} onDelete={setToDelete} onOpenLinks={setLinksTeam} rankLabel={rankLabelOf(team)} linksLabel={linksLabelOf(team)} planColumns={planColumns} structureReadOnly={structureReadOnly} canDelete={canDelete} inPeriod={inPeriod} paused={true === pausedTeamIds?.has(team.id)} wideRank={!reorderColumn} />
                  ))}
                </div>
              )}
            </div>
          )}
        </>
      )}

      {/* P2-21 lot A — l'annonce de l'import automatique, dans les mots du fondateur. */}
      <ConfirmDialog
        open={importNotice}
        title={TEAMS_TEXTS.importNoticeTitle}
        description={TEAMS_TEXTS.importNoticeDescription}
        confirmLabel={TEAMS_TEXTS.importNoticeConfirm}
        cancelLabel={TEAMS_TEXTS.importNoticeCancel}
        onConfirm={dismissImportNotice}
        onCancel={dismissImportNotice}
      />
      <DeleteConfirm
        open={toDelete !== null}
        entityName={toDelete?.name ?? ""}
        affectsPeriodPlans
        // P3-16 : le serveur compte ; lot 6, PR 2 : il dit si la suppression est forte et sert le jeton de l'annonce.
        impact={teamImpact.data ?? undefined}
        impactLoading={teamImpact.isPending && null !== toDelete}
        impactFailed={teamImpact.isError}
        note={true === toDelete?.isEngaged && engagedFixtures > 0 ? TEAMS_TEXTS.engagedDeleteNote(engagedFixtures) : undefined}
        onConfirm={(confirm) => {
          if (toDelete) {
            del.mutate({ id: toDelete.id, confirm });
          }
          setToDelete(null);
        }}
        onCancel={() => setToDelete(null)}
      />
      {/* P2-45 — la modale Liens de l'équipe : mutualisation du plan ouvert (socle en saison, schedulePlanId null ; le
          plan dans une période, équipes décochées non offertes) ; passerelles du club, cochées par planning dans un Wizard. */}
      {null !== linksTeam ? (
        <TeamLinksModal
          team={linksTeam}
          teams={teams}
          tiers={tiers}
          schedulePlanId={planAnchor}
          linksMode={undefined === linksPlanId ? "structure" : "plan"}
          linksPlanId={linksPlanId}
          pausedTeamIds={inPeriod ? pausedTeamIds : undefined}
          onClose={() => setLinksTeam(null)}
        />
      ) : null}
      {/* P3-7 — la modale d'import. Montée seulement club + saison connus (l'onboarding les a
          toujours) ; le bouton reste visible même sinon, mais n'ouvre rien à vide. */}
      {importOpen && undefined !== clubId && undefined !== workingSeasonId ? (
        <TeamsImportModal clubId={clubId} seasonId={workingSeasonId} onClose={() => setImportOpen(false)} />
      ) : null}
      {/* Chantier G — la modale d'import du parc par IA, même garde club + saison que l'import FBI. */}
      {parcOpen && undefined !== clubId && undefined !== workingSeasonId ? (
        <ParcImportModal
          origin="teams"
          clubId={clubId}
          seasonId={workingSeasonId}
          teams={teams.map((t) => ({ id: t.id, name: t.name }))}
          venues={parcVenues.map((v) => ({ id: v.id, name: v.name }))}
          club={{ name: me?.club?.name, city: me?.club?.city ?? undefined }}
          onClose={() => setParcOpen(false)}
        />
      ) : null}
    </div>
  );
}
