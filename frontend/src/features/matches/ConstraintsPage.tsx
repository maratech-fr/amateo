import { AlertTriangle, Pencil, Plus, Trash2 } from "lucide-react";
import { type ReactNode, useState } from "react";
import { Link, useSearchParams } from "react-router";

import { AccordionSection } from "@/shared/components/ui/accordion";
import { StatusPill } from "@/shared/components/ui/badge";
import { Button } from "@/shared/components/ui/button";
import { ConfirmDialog } from "@/shared/components/ui/confirm-dialog";
import { DayMultiPicker } from "@/shared/components/ui/day-multi-picker";
import { EmptyHint } from "@/shared/components/ui/empty-hint";
import { Input } from "@/shared/components/ui/input";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { Select } from "@/shared/components/ui/select";
import { FullPageSpinner } from "@/shared/components/ui/spinner";
import { TeamSelect } from "@/shared/components/ui/team-select";
import { VenueSelect } from "@/shared/components/ui/venue-select";
import { DAYS, dayLabelLong } from "@/shared/lib/days";
import { readFailed } from "@/shared/lib/readState";
import type { ActiveRuleIntensity } from "@/shared/lib/ruleIntensity";
import { ManagerOnly } from "@/shared/session/ManagerOnly";
import { useMe, useWorkingSeason } from "@/shared/session/queries";
import { ReadOnlyNotice } from "@/shared/session/ReadOnlyNotice";

import type { ClubLeagueWindow, ClubLeagueWindowInput, LeagueWindowLevel, MatchConstraint, MatchConstraintInput, PriorityTier } from "./api";
import { type Coach, useCoaches, useTeamCoaches } from "@/shared/structure/coaches";
import { type Team, useTeams } from "@/shared/structure/teams";
import { useVenues, type Venue } from "@/shared/structure/venues";
import { clockLabel, clubRuleLabel } from "./lib/clubRuleLabel";
import { LeagueSuggestions } from "./LeagueSuggestions";
import { MATCHES_TEXTS } from "./texts";
import {
  useClubLeagueWindows,
  useCreateClubLeagueWindow,
  useCreateMatchConstraint,
  useDeleteClubLeagueWindow,
  useDeleteMatchConstraint,
  useLeagueWindows,
  useMatchConstraintCoherence,
  useMatchConstraints,
  usePriorityTiers,
  useUpdateClubLeagueWindow,
  useUpdateMatchConstraint,
} from "./queries";

/**
 * P4-272 — l'écran UNIQUE des contraintes de match, en accordéon (patron
 * `ConfigurationPage`, section ouverte ancrée `?section=`). Quatre sections, chacune
 * un CRUD gestionnaire : **Ligue** (copie club de l'enveloppe fédérale), **Club**
 * (règles de coup d'envoi), **Équipes** (interdictions de gymnase) et **Coachs**
 * (indisponibilités) — toutes lues par le placement, le radar et le calendrier.
 *
 * Le badge « modifié »/« ajouté » est calculé SERVEUR (`badge`) : le front
 * l'AFFICHE, il ne le redérive pas (.claude/rules/frontend.md).
 */
type ConstraintsSection = "ligue" | "club" | "equipes" | "coachs";

const SECTIONS: ConstraintsSection[] = ["ligue", "club", "equipes", "coachs"];

function isSection(value: string | null): value is ConstraintsSection {
  return null !== value && (SECTIONS as string[]).includes(value);
}

export function ConstraintsPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const me = useMe();
  // P4-271 — vérité serveur : n'annoter la cohérence d'une semaine A/B que si le club alterne.
  const weekendAlternates = me.data?.club?.weekendAlternates ?? false;
  const openSection = isSection(searchParams.get("section")) ? (searchParams.get("section") as ConstraintsSection) : null;

  const setOpenSection = (section: ConstraintsSection | null): void => {
    const next = new URLSearchParams(searchParams);
    if (null === section) {
      next.delete("section");
    } else {
      next.set("section", section);
    }
    setSearchParams(next, { replace: true });
  };
  const sectionProps = (key: ConstraintsSection) => ({
    open: openSection === key,
    onToggle: (next: boolean): void => setOpenSection(next ? key : null),
  });

  return (
    <div className="flex flex-col gap-3">
      {/* Un Membre lit les règles de matchs ; aucun ajout, aucune modification. */}
      <ReadOnlyNotice />
      <AccordionSection {...sectionProps("ligue")} title="Ligue">
        <LeagueSection />
      </AccordionSection>

      <AccordionSection {...sectionProps("club")} title="Club">
        <ClubSection weekendAlternates={weekendAlternates} />
      </AccordionSection>

      <AccordionSection {...sectionProps("equipes")} title="Équipes">
        <TeamsSection />
      </AccordionSection>

      <AccordionSection {...sectionProps("coachs")} title="Coachs">
        <CoachsSection />
      </AccordionSection>
    </div>
  );
}

const LEVELS: { value: LeagueWindowLevel; label: string }[] = [
  { value: "DEPARTEMENTAL", label: "Départemental" },
  { value: "REGIONAL", label: "Régional" },
];

const GENDERS: { value: string; label: string }[] = [
  { value: "", label: "Tous" },
  { value: "M", label: "Masculin" },
  { value: "F", label: "Féminin" },
  { value: "MIXTE", label: "Mixte" },
];

/** Libellé court d'un jour ISO (Lun…Dim) — foyer unique `DAYS`, pour les résumés compacts. */
const dayShort = (n: number): string => DAYS.find((d) => d.n === n)?.label ?? "";
const daysShort = (days: number[]): string =>
  [...days]
    .sort((a, b) => a - b)
    .map(dayShort)
    .join(", ");

const LEVEL_LABEL = new Map(LEVELS.map((l) => [l.value, l.label]));
const GENDER_LABEL = new Map(GENDERS.map((g) => [g.value, g.label]));

/**
 * La section Ligue : le tableau éditable de la copie club. Bandeau si la copie est
 * VIDE (le placement n'applique alors plus de règle fédérale). Le badge vient du
 * serveur ; l'écran l'affiche seulement.
 */
function LeagueSection() {
  const windows = useClubLeagueWindows();
  // Le repli de ligue est décidé par le SERVEUR (`leagueFallback`) : l'écran l'affiche, il ne le
  // redérive pas. Lecture annexe : son échec ne masque pas la copie club.
  const leagueFallback = useLeagueWindows().data?.leagueFallback ?? null;
  // « J'ai vérifié » : retenu dans CE navigateur, par club, saison et ligue de référence (un autre
  // poste revoit le bandeau ; une autre saison ou une autre ligue de référence aussi).
  const clubId = useMe().data?.club?.id;
  const seasonId = useWorkingSeason()?.id;
  const fallbackKey =
    null === leagueFallback || undefined === clubId || undefined === seasonId ? null : `league-fallback-checked-${clubId}-${seasonId}-${leagueFallback.referenceLeagueLabel}`;
  const [checkedKey, setCheckedKey] = useState<string | null>(null);
  const fallbackChecked = null !== fallbackKey && (checkedKey === fallbackKey || null !== window.localStorage.getItem(fallbackKey));
  const markFallbackChecked = () => {
    if (null !== fallbackKey) {
      window.localStorage.setItem(fallbackKey, "1");
      setCheckedKey(fallbackKey);
    }
  };

  if (readFailed(windows)) {
    return <LoadErrorHint onRetry={() => void windows.refetch()} />;
  }
  if (undefined === windows.data) {
    return <FullPageSpinner />;
  }

  const rows = windows.data;

  return (
    <div className="flex flex-col gap-3">
      {null !== leagueFallback && !fallbackChecked ? (
        <NoticeBanner tone="accent" role="status" message={MATCHES_TEXTS.leagueFallbackNotice(leagueFallback.referenceLeagueLabel)}>
          <div className="flex justify-end">
            <Button size="sm" variant="outline" onClick={markFallbackChecked}>
              {MATCHES_TEXTS.leagueFallbackChecked}
            </Button>
          </div>
        </NoticeBanner>
      ) : null}

      <p className="text-sm text-muted-foreground">
        Les fenêtres de coup d'envoi imposées par la ligue, copiées pour votre club — vous pouvez les corriger, en ajouter ou en retirer. Le
        placement des matchs et le radar suivent cette copie.
      </p>

      <LeagueSuggestions />

      {0 === rows.length ? (
        <NoticeBanner tone="warning" role="status" message="Aucune fenêtre ligue — le placement n'applique plus de règle fédérale." />
      ) : (
        <div className="flex flex-col gap-2">
          {rows.map((window) => (
            <LeagueWindowRow key={window.id} window={window} />
          ))}
        </div>
      )}

      <ManagerOnly>
        <AddLeagueWindowRow />
      </ManagerOnly>
    </div>
  );
}

function badgePill(badge: ClubLeagueWindow["badge"]): ReactNode {
  if ("modified" === badge) {
    return <StatusPill variant="warning">Modifié</StatusPill>;
  }
  if ("added" === badge) {
    return <StatusPill variant="accent">Ajouté</StatusPill>;
  }
  return null;
}

const emptyDraft = (window: ClubLeagueWindow | null): ClubLeagueWindowInput => ({
  category: window?.category ?? "",
  level: window?.level ?? "DEPARTEMENTAL",
  gender: window?.gender ?? "",
  dayOfWeek: window?.dayOfWeek ?? 6,
  kickoffMin: window?.kickoffMin ?? "",
  kickoffMax: window?.kickoffMax ?? "",
});

const isComplete = (draft: ClubLeagueWindowInput): boolean =>
  "" !== draft.category.trim() && "" !== draft.kickoffMin && "" !== draft.kickoffMax;

function DraftFields({ draft, set }: { draft: ClubLeagueWindowInput; set: (patch: Partial<ClubLeagueWindowInput>) => void }) {
  return (
    <>
      <Input aria-label="Catégorie" placeholder="Catégorie" value={draft.category} onChange={(e) => set({ category: e.target.value })} className="min-w-32" />
      <Select aria-label="Niveau" value={draft.level} onChange={(e) => set({ level: e.target.value as LeagueWindowLevel })}>
        {LEVELS.map((l) => (
          <option key={l.value} value={l.value}>
            {l.label}
          </option>
        ))}
      </Select>
      <Select aria-label="Genre" value={draft.gender ?? ""} onChange={(e) => set({ gender: e.target.value })}>
        {GENDERS.map((g) => (
          <option key={g.value} value={g.value}>
            {g.label}
          </option>
        ))}
      </Select>
      <Select aria-label="Jour" value={String(draft.dayOfWeek)} onChange={(e) => set({ dayOfWeek: Number(e.target.value) })}>
        {DAYS.map((d) => (
          <option key={d.n} value={d.n}>
            {dayLabelLong(d.n)}
          </option>
        ))}
      </Select>
      <Input aria-label="De" type="time" className="w-28" value={draft.kickoffMin} onChange={(e) => set({ kickoffMin: e.target.value })} />
      <Input aria-label="À" type="time" className="w-28" value={draft.kickoffMax} onChange={(e) => set({ kickoffMax: e.target.value })} />
    </>
  );
}

/** Le résumé compact d'une fenêtre ligue : « U13F1 · Départemental · Samedi… · 13:00–21:00 ». */
function leagueWindowSummary(window: ClubLeagueWindow): string {
  const parts = [window.category, LEVEL_LABEL.get(window.level) ?? window.level];
  if (null !== window.gender && "" !== window.gender) {
    parts.push(GENDER_LABEL.get(window.gender) ?? window.gender);
  }
  parts.push(`${daysShort([window.dayOfWeek])} ${clockLabel(window.kickoffMin)}–${clockLabel(window.kickoffMax)}`);
  return parts.join(" · ");
}

/** Une ligne éditable de la copie : compacte au repos (résumé + ✎ + 🗑), dépliée en champs à l'édition. */
function LeagueWindowRow({ window }: { window: ClubLeagueWindow }) {
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState<ClubLeagueWindowInput>(() => emptyDraft(window));
  const [confirmDelete, setConfirmDelete] = useState(false);
  const update = useUpdateClubLeagueWindow();
  const remove = useDeleteClubLeagueWindow();
  const set = (patch: Partial<ClubLeagueWindowInput>): void => setDraft((d) => ({ ...d, ...patch }));

  const openEdit = (): void => {
    setDraft(emptyDraft(window));
    setEditing(true);
  };

  const dirty =
    draft.category !== window.category ||
    draft.level !== window.level ||
    (draft.gender ?? "") !== (window.gender ?? "") ||
    draft.dayOfWeek !== window.dayOfWeek ||
    draft.kickoffMin !== window.kickoffMin ||
    draft.kickoffMax !== window.kickoffMax;

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-md border border-border bg-card px-3 py-2">
      {editing ? (
        <>
          <DraftFields draft={draft} set={set} />
          <div className="ml-auto flex items-center gap-2">
            {badgePill(window.badge)}
            <Button
              size="sm"
              disabled={!dirty || !isComplete(draft) || update.isPending}
              onClick={() => update.mutate({ id: window.id, input: { ...draft, gender: "" === draft.gender ? null : draft.gender } }, { onSuccess: () => setEditing(false) })}
            >
              Enregistrer
            </Button>
            <Button variant="outline" size="sm" onClick={() => setEditing(false)}>
              Annuler
            </Button>
          </div>
        </>
      ) : (
        <>
          <span className="text-sm text-foreground">{leagueWindowSummary(window)}</span>
          <div className="ml-auto flex items-center gap-2">
            {badgePill(window.badge)}
            <ManagerOnly>
            <Button variant="ghost" size="icon" className="size-8" aria-label={`Modifier la fenêtre d'accès : ${leagueWindowSummary(window)}`} title="Modifier" onClick={openEdit}>
              <Pencil className="size-3.5" />
            </Button>
            <Button variant="ghost" size="icon" className="size-8 text-destructive" aria-label={`Supprimer la fenêtre d'accès : ${leagueWindowSummary(window)}`} title="Supprimer" disabled={remove.isPending} onClick={() => setConfirmDelete(true)}>
              <Trash2 className="size-3.5" />
            </Button>
            </ManagerOnly>
          </div>
        </>
      )}
      <ConfirmDialog
        open={confirmDelete}
        title="Supprimer cette fenêtre de ligue ?"
        description="Le placement et le radar cesseront d'appliquer cette fenêtre."
        confirmLabel="Supprimer"
        destructive
        onConfirm={() => {
          setConfirmDelete(false);
          remove.mutate(window.id);
        }}
        onCancel={() => setConfirmDelete(false)}
      />
    </div>
  );
}

/** La ligne d'ajout d'une nouvelle fenêtre (POST). */
function AddLeagueWindowRow() {
  const [draft, setDraft] = useState<ClubLeagueWindowInput>(() => emptyDraft(null));
  const create = useCreateClubLeagueWindow();
  const set = (patch: Partial<ClubLeagueWindowInput>): void => setDraft((d) => ({ ...d, ...patch }));

  const submit = (): void => {
    create.mutate(
      { ...draft, gender: "" === draft.gender ? null : draft.gender },
      { onSuccess: () => setDraft(emptyDraft(null)) },
    );
  };

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-md border border-dashed border-border px-3 py-2">
      <DraftFields draft={draft} set={set} />
      <Button size="sm" className="ml-auto" disabled={!isComplete(draft) || create.isPending} onClick={submit}>
        <Plus className="size-3.5" />
        Ajouter
      </Button>
    </div>
  );
}

// ── Section Club (P4-272 ③) ──────────────────────────────────────────────────

const RULE_TYPES: { value: ActiveRuleIntensity; label: string }[] = [
  { value: "HARD", label: "Obligatoire" },
  { value: "PREFERRED", label: "Préférée" },
];

const RULE_TYPE_LABEL = new Map(RULE_TYPES.map((t) => [t.value, t.label]));

interface ClubRuleDraft {
  ruleType: ActiveRuleIntensity;
  daysOfWeek: number[];
  /** "" = borne ouverte de ce côté. */
  kickoffMin: string;
  kickoffMax: string;
}

const emptyRuleDraft = (rule: MatchConstraint | null): ClubRuleDraft => ({
  ruleType: rule?.ruleType ?? "HARD",
  daysOfWeek: rule?.daysOfWeek ?? [6],
  kickoffMin: rule?.kickoffMin ?? "",
  kickoffMax: rule?.kickoffMax ?? "",
});

/** Au moins un jour ET au moins une borne (le serveur refuse sinon). min ≤ max reste au serveur. */
const isRuleComplete = (draft: ClubRuleDraft): boolean => draft.daysOfWeek.length > 0 && ("" !== draft.kickoffMin || "" !== draft.kickoffMax);

const toRuleInput = (draft: ClubRuleDraft): MatchConstraintInput => ({
  ruleType: draft.ruleType,
  daysOfWeek: draft.daysOfWeek,
  kickoffMin: "" !== draft.kickoffMin ? draft.kickoffMin : null,
  kickoffMax: "" !== draft.kickoffMax ? draft.kickoffMax : null,
});

const sameDays = (a: number[], b: number[]): boolean => a.length === b.length && a.every((d) => b.includes(d));

/**
 * La section Club : le CRUD des règles de match du club (« pas après 21:00 », …). Chaque
 * règle porte un ou plusieurs JOURS, une fourchette de coup d'envoi (chaque borne
 * facultative) et un type Obligatoire (HARD, honorée par le solveur) / Préférée
 * (PREFERRED, une préférence). Sous une règle, l'ALERTE DE COHÉRENCE — les créneaux
 * idéaux qu'elle heurte — est CALCULÉE côté serveur (`/coherence`), l'écran l'affiche.
 */
function ClubSection({ weekendAlternates }: { weekendAlternates: boolean }) {
  const rules = useMatchConstraints();
  const coherence = useMatchConstraintCoherence();

  if (readFailed(rules)) {
    return <LoadErrorHint onRetry={() => void rules.refetch()} />;
  }
  if (undefined === rules.data) {
    return <FullPageSpinner />;
  }

  // byRule → Map<ruleId, habits>. L'alerte est calculée serveur ; on la POSE sous la règle.
  const alertsByRule = new Map((coherence.data?.byRule ?? []).map((r) => [r.ruleId, r.habits]));
  // La section Club ne montre QUE les règles de club (les interdictions de gymnase TEAM
  // vivent dans la section Équipes). Simple tri d'affichage en deux listes — jamais un
  // verdict solveur (le backend et le radar décident, .claude/rules/frontend.md).
  const clubRules = rules.data.filter((rule) => "CLUB" === rule.scope);

  return (
    <div className="flex flex-col gap-3">
      <p className="text-sm text-muted-foreground">
        Vos règles de match — par exemple « pas de match après 21h le samedi ». Une règle <strong>obligatoire</strong> est respectée par le
        placement ; une règle <strong>préférée</strong> est un souhait que le placement suit s'il le peut. Une pose manuelle hors d'une règle
        reste possible — le radar la signale.
      </p>

      {0 === clubRules.length ? (
        <EmptyHint>Aucune règle de club — le placement ne s'impose que les fenêtres de la ligue.</EmptyHint>
      ) : (
        <div className="flex flex-col gap-2">
          {clubRules.map((rule) => (
            <ClubRuleRow key={rule.id} rule={rule} alerts={alertsByRule.get(rule.id) ?? []} weekendAlternates={weekendAlternates} />
          ))}
        </div>
      )}

      <ManagerOnly>
        <AddClubRuleRow />
      </ManagerOnly>
    </div>
  );
}

/**
 * Les champs d'une règle (jours · type · de/à) — partagés par la ligne éditable et l'ajout.
 * Disposition en DEUX rangées explicites (décision fondateur 2026-10-01, série « uniformité »,
 * PR 7/7) : rangée 1 = la sélection (jours + type), rangée 2 = les valeurs (heures) + le bouton
 * d'action (`actions`, aligné à droite). Structure fixe, jamais un `flex-wrap` au hasard qui ferait
 * tomber le bouton seul sous la ligne.
 */
function RuleFields({ draft, set, idLabel, actions }: { draft: ClubRuleDraft; set: (patch: Partial<ClubRuleDraft>) => void; idLabel: string; actions: ReactNode }) {
  return (
    <div className="flex w-full flex-col gap-2">
      <div className="flex flex-wrap items-center gap-2">
        <DayMultiPicker legend={`Jours (${idLabel})`} value={draft.daysOfWeek} onChange={(daysOfWeek) => set({ daysOfWeek })} />
        <Select aria-label="Type" value={draft.ruleType} onChange={(e) => set({ ruleType: e.target.value as ActiveRuleIntensity })}>
          {RULE_TYPES.map((t) => (
            <option key={t.value} value={t.value}>
              {t.label}
            </option>
          ))}
        </Select>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        <label className="flex items-center gap-1 whitespace-nowrap text-sm text-muted-foreground">
          Pas avant
          <Input aria-label="Pas avant (heure de début)" type="time" className="w-28" value={draft.kickoffMin} onChange={(e) => set({ kickoffMin: e.target.value })} />
        </label>
        <label className="flex items-center gap-1 whitespace-nowrap text-sm text-muted-foreground">
          Pas après
          <Input aria-label="Pas après (heure de fin)" type="time" className="w-28" value={draft.kickoffMax} onChange={(e) => set({ kickoffMax: e.target.value })} />
        </label>
        {actions}
      </div>
    </div>
  );
}

/** L'alerte de cohérence sous une règle : les créneaux idéaux qu'elle heurte (calculée serveur). */
function ClubRuleAlerts({ alerts, weekendAlternates }: { alerts: { teamId: string; teamName: string; week: string; dayOfWeek: number; kickoff: string }[]; weekendAlternates: boolean }) {
  if (0 === alerts.length) {
    return null;
  }
  return (
    <NoticeBanner tone="warning" role="status" className="mt-1 w-full">
      <div className="flex flex-col gap-1">
        {alerts.map((h) => (
          <p key={`${h.teamId}-${h.dayOfWeek}-${h.kickoff}`} className="flex items-start gap-1.5">
            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
            <span>
              Cette règle heurte le créneau idéal des {h.teamName}
              {weekendAlternates ? ` (semaine ${h.week})` : ""} : {dayLabelLong(h.dayOfWeek)} {clockLabel(h.kickoff)}.
            </span>
          </p>
        ))}
      </div>
    </NoticeBanner>
  );
}

/** Le résumé compact d'une règle club : « Samedi · pas après 21:00 · Obligatoire ». */
function clubRuleSummary(rule: MatchConstraint): string {
  return `${daysShort(rule.daysOfWeek)} · ${clubRuleLabel(rule)} · ${RULE_TYPE_LABEL.get(rule.ruleType) ?? rule.ruleType}`;
}

/** Une règle éditable : compacte au repos (résumé + ✎ + 🗑), dépliée en champs à l'édition. */
function ClubRuleRow({ rule, alerts, weekendAlternates }: { rule: MatchConstraint; alerts: { teamId: string; teamName: string; week: string; dayOfWeek: number; kickoff: string }[]; weekendAlternates: boolean }) {
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState<ClubRuleDraft>(() => emptyRuleDraft(rule));
  const [confirmDelete, setConfirmDelete] = useState(false);
  const update = useUpdateMatchConstraint();
  const remove = useDeleteMatchConstraint();
  const set = (patch: Partial<ClubRuleDraft>): void => setDraft((d) => ({ ...d, ...patch }));

  const openEdit = (): void => {
    setDraft(emptyRuleDraft(rule));
    setEditing(true);
  };

  const dirty =
    draft.ruleType !== rule.ruleType ||
    !sameDays(draft.daysOfWeek, rule.daysOfWeek) ||
    draft.kickoffMin !== (rule.kickoffMin ?? "") ||
    draft.kickoffMax !== (rule.kickoffMax ?? "");

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-md border border-border bg-card px-3 py-2">
      {editing ? (
        <RuleFields
          draft={draft}
          set={set}
          idLabel="règle"
          actions={
            <div className="ml-auto flex items-center gap-2">
              <Button size="sm" disabled={!dirty || !isRuleComplete(draft) || update.isPending} onClick={() => update.mutate({ id: rule.id, input: toRuleInput(draft) }, { onSuccess: () => setEditing(false) })}>
                Enregistrer
              </Button>
              <Button variant="outline" size="sm" onClick={() => setEditing(false)}>
                Annuler
              </Button>
            </div>
          }
        />
      ) : (
        <>
          <span className="text-sm text-foreground">{clubRuleSummary(rule)}</span>
          <div className="ml-auto flex items-center gap-2">
            <ManagerOnly>
            <Button variant="ghost" size="icon" className="size-8" aria-label={`Modifier la règle de club : ${clubRuleSummary(rule)}`} title="Modifier" onClick={openEdit}>
              <Pencil className="size-3.5" />
            </Button>
            <Button variant="ghost" size="icon" className="size-8 text-destructive" aria-label={`Supprimer la règle de club : ${clubRuleSummary(rule)}`} title="Supprimer" disabled={remove.isPending} onClick={() => setConfirmDelete(true)}>
              <Trash2 className="size-3.5" />
            </Button>
            </ManagerOnly>
          </div>
        </>
      )}
      <ClubRuleAlerts alerts={alerts} weekendAlternates={weekendAlternates} />
      <ConfirmDialog
        open={confirmDelete}
        title="Supprimer cette règle de match ?"
        description="Le placement et le radar cesseront d'appliquer cette règle."
        confirmLabel="Supprimer"
        destructive
        onConfirm={() => {
          setConfirmDelete(false);
          remove.mutate(rule.id);
        }}
        onCancel={() => setConfirmDelete(false)}
      />
    </div>
  );
}

/** La ligne d'ajout d'une nouvelle règle (POST). */
function AddClubRuleRow() {
  const [draft, setDraft] = useState<ClubRuleDraft>(() => emptyRuleDraft(null));
  const create = useCreateMatchConstraint();
  const set = (patch: Partial<ClubRuleDraft>): void => setDraft((d) => ({ ...d, ...patch }));

  const submit = (): void => {
    create.mutate(toRuleInput(draft), { onSuccess: () => setDraft(emptyRuleDraft(null)) });
  };

  return (
    <div className="rounded-md border border-dashed border-border px-3 py-2">
      <RuleFields
        draft={draft}
        set={set}
        idLabel="nouvelle règle"
        actions={
          <Button size="sm" className="ml-auto" disabled={!isRuleComplete(draft) || create.isPending} onClick={submit}>
            <Plus className="size-3.5" />
            Ajouter
          </Button>
        }
      />
    </div>
  );
}

// ── Section Équipes (P4-272 ④) : interdictions de gymnase par équipe ─────────────

/**
 * La section Équipes : le CRUD des INTERDICTIONS de gymnase (« l'équipe X ne joue
 * jamais au gymnase Y »). Chaque interdiction est une règle de match de scope TEAM
 * (ruleType HARD, sans jour ni horaire) — le placement retire le gymnase du domaine
 * de l'équipe, le radar signale une pose manuelle qui l'enfreint. La PRÉFÉRENCE de
 * gymnase (à l'inverse d'une interdiction) reste l'habitude de la semaine type.
 */
function TeamsSection() {
  const rules = useMatchConstraints();
  const teams = useTeams();
  const venues = useVenues();
  const tiers = usePriorityTiers();

  if (readFailed(rules) || readFailed(teams) || readFailed(venues) || readFailed(tiers)) {
    return (
      <LoadErrorHint
        onRetry={() => {
          void rules.refetch();
          void teams.refetch();
          void venues.refetch();
          void tiers.refetch();
        }}
      />
    );
  }
  if (undefined === rules.data || undefined === teams.data || undefined === venues.data || undefined === tiers.data) {
    return <FullPageSpinner />;
  }

  // La section Équipes ne montre QUE les interdictions de gymnase (scope TEAM). Simple
  // tri d'affichage — jamais un verdict solveur (le backend décide, .claude/rules/frontend.md).
  const bans = rules.data.filter((rule) => "TEAM" === rule.scope);
  const teamsById = new Map(teams.data.map((t) => [t.id, t]));
  const venuesById = new Map(venues.data.map((v) => [v.id, v]));

  return (
    <div className="flex flex-col gap-3">
      <p className="text-sm text-muted-foreground">
        Interdisez à une équipe un gymnase où elle ne doit jamais jouer ses matchs. Le placement l'évite ; une pose manuelle qui l'enfreint
        reste possible — le radar la signale. La <strong>préférence</strong> de gymnase, elle, se règle dans la{" "}
        <Link className="text-accent underline" to="/matchs/semaine-type">
          Semaine type
        </Link>
        .
      </p>

      {0 === bans.length ? (
        <EmptyHint>Aucune interdiction — chaque équipe peut jouer dans n'importe quel gymnase du club.</EmptyHint>
      ) : (
        <div className="flex flex-col gap-2">
          {bans.map((ban) => (
            <TeamVenueBanRow key={ban.id} ban={ban} teamName={teamsById.get(ban.scopeTargetId ?? "")?.name ?? "Équipe ?"} venueName={venuesById.get(ban.venueId ?? "")?.name ?? "Gymnase ?"} />
          ))}
        </div>
      )}

      <ManagerOnly>
        <AddTeamVenueBanRow teams={teams.data} venues={venues.data} tiers={tiers.data} />
      </ManagerOnly>
    </div>
  );
}

/** Une interdiction existante : équipe → gymnase interdit, avec suppression (DELETE). */
function TeamVenueBanRow({ ban, teamName, venueName }: { ban: MatchConstraint; teamName: string; venueName: string }) {
  const [confirmDelete, setConfirmDelete] = useState(false);
  const remove = useDeleteMatchConstraint();

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-md border border-border bg-card px-3 py-2">
      <span className="text-sm text-foreground">
        <strong>{teamName}</strong> ne joue jamais à <strong>{venueName}</strong>
      </span>
      <ManagerOnly>
        <Button variant="outline" size="sm" aria-label={`Supprimer la règle : ${teamName} ne joue jamais à ${venueName}`} className="ml-auto" disabled={remove.isPending} onClick={() => setConfirmDelete(true)}>
          <Trash2 className="size-3.5" />
        </Button>
      </ManagerOnly>
      <ConfirmDialog
        open={confirmDelete}
        title="Lever cette interdiction ?"
        description="Le placement pourra de nouveau utiliser ce gymnase pour cette équipe."
        confirmLabel="Lever l'interdiction"
        destructive
        onConfirm={() => {
          setConfirmDelete(false);
          remove.mutate(ban.id);
        }}
        onCancel={() => setConfirmDelete(false)}
      />
    </div>
  );
}

/** La ligne d'ajout d'une interdiction (POST scope TEAM : équipe + gymnase, toujours HARD). */
function AddTeamVenueBanRow({ teams, venues, tiers }: { teams: Team[]; venues: Venue[]; tiers: PriorityTier[] }) {
  const [teamId, setTeamId] = useState("");
  const [venueId, setVenueId] = useState("");
  const create = useCreateMatchConstraint();

  const submit = (): void => {
    create.mutate(
      { scope: "TEAM", scopeTargetId: teamId, venueId, ruleType: "HARD", daysOfWeek: [], kickoffMin: null, kickoffMax: null },
      {
        onSuccess: () => {
          setTeamId("");
          setVenueId("");
        },
      },
    );
  };

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-md border border-dashed border-border px-3 py-2">
      <TeamSelect aria-label="Équipe" wrapperClassName="min-w-32" teams={teams} tiers={tiers} placeholder="Équipe…" value={teamId} onValueChange={setTeamId} />
      <span className="text-sm text-muted-foreground">ne joue jamais à</span>
      <VenueSelect aria-label="Gymnase interdit" wrapperClassName="min-w-32" venues={venues.map((v) => ({ id: v.id, name: v.name, color: v.color }))} placeholder="Gymnase…" value={venueId} onValueChange={setVenueId} />
      <Button size="sm" className="ml-auto" disabled={"" === teamId || "" === venueId || create.isPending} onClick={submit}>
        <Plus className="size-3.5" />
        Interdire
      </Button>
    </div>
  );
}

// ── Section Coachs (P4-272 ⑤) : indisponibilités d'entraîneur ─────────────────────

interface CoachUnavailabilityDraft {
  coachId: string;
  daysOfWeek: number[];
  /** "" = borne ouverte de ce côté. */
  kickoffMin: string;
  kickoffMax: string;
}

const emptyCoachDraft = (rule: MatchConstraint | null): CoachUnavailabilityDraft => ({
  coachId: rule?.scopeTargetId ?? "",
  daysOfWeek: rule?.daysOfWeek ?? [6],
  kickoffMin: rule?.kickoffMin ?? "",
  kickoffMax: rule?.kickoffMax ?? "",
});

/** Un coach, au moins un jour ET au moins une borne (le serveur refuse sinon). min ≤ max reste au serveur. */
const isCoachDraftComplete = (draft: CoachUnavailabilityDraft): boolean =>
  "" !== draft.coachId && draft.daysOfWeek.length > 0 && ("" !== draft.kickoffMin || "" !== draft.kickoffMax);

/** Une indisponibilité de coach = une règle de match scope COACH, TOUJOURS PREFERRED (SOFT). */
const toCoachInput = (draft: CoachUnavailabilityDraft): MatchConstraintInput => ({
  scope: "COACH",
  scopeTargetId: draft.coachId,
  ruleType: "PREFERRED",
  daysOfWeek: draft.daysOfWeek,
  kickoffMin: "" !== draft.kickoffMin ? draft.kickoffMin : null,
  kickoffMax: "" !== draft.kickoffMax ? draft.kickoffMax : null,
});

const coachLabel = (coach: Coach | undefined): string => (undefined !== coach ? `${coach.firstName} ${coach.lastName}` : "Coach ?");

/**
 * La section Coachs : le CRUD des INDISPONIBILITÉS d'entraîneur (« pas avant 14h le
 * samedi »). Chaque indisponibilité vise un entraîneur, un ou plusieurs JOURS et une
 * fourchette de coup d'envoi (chaque borne facultative) — plusieurs plages par
 * entraîneur, même jour compris, sont légitimes. C'est une PRÉFÉRENCE (SOFT) : le
 * placement l'évite quand il le peut, il ne rend jamais un match impossible.
 */
function CoachsSection() {
  const rules = useMatchConstraints();
  const coaches = useCoaches();
  const teamCoaches = useTeamCoaches();

  if (readFailed(rules) || readFailed(coaches) || readFailed(teamCoaches)) {
    return (
      <LoadErrorHint
        onRetry={() => {
          void rules.refetch();
          void coaches.refetch();
          void teamCoaches.refetch();
        }}
      />
    );
  }
  if (undefined === rules.data || undefined === coaches.data || undefined === teamCoaches.data) {
    return <FullPageSpinner />;
  }

  // La section Coachs ne montre QUE les indisponibilités de coach (scope COACH). Simple tri
  // d'affichage — jamais un verdict solveur (le backend décide, .claude/rules/frontend.md).
  const unavailabilities = rules.data.filter((rule) => "COACH" === rule.scope);
  const coachesById = new Map(coaches.data.map((c) => [c.id, c]));

  // ALIGN-19 — les coachs ADJOINTS sur toutes leurs équipes (jamais principal). Le moteur de
  // placement ne distingue pas le rôle (toute indisponibilité coach y est SOFT, jamais
  // bloquante) ; la phrase reste donc vraie ici. On la montre quand une indisponibilité listée
  // vise un tel coach, pour lever le doute du gestionnaire (« ai-je bloqué le match ? »).
  const linkedCoaches = new Set(teamCoaches.data.map((tc) => tc.coachId));
  const mainCoaches = new Set(teamCoaches.data.filter((tc) => "MAIN" === tc.role).map((tc) => tc.coachId));
  const isAdjointOnly = (coachId: string): boolean => linkedCoaches.has(coachId) && !mainCoaches.has(coachId);
  const hasAdjointOnlyUnavailability = unavailabilities.some((rule) => isAdjointOnly(rule.scopeTargetId ?? ""));

  return (
    <div className="flex flex-col gap-3">
      <p className="text-sm text-muted-foreground">
        Indiquez quand un coach n'est pas disponible pour un match — par exemple « indisponible jusqu'à 14:00 le samedi » : le
        placement <strong>évitera</strong> alors un coup d'envoi avant 14h. Il évite ces plages quand il le peut, sans jamais rendre
        un match impossible. Vous pouvez déclarer plusieurs plages pour un même coach, y compris le même jour.
      </p>

      {hasAdjointOnlyUnavailability ? (
        <NoticeBanner tone="muted" role="status" message={MATCHES_TEXTS.adjointNeverBlocksMatch} />
      ) : null}

      {0 === unavailabilities.length ? (
        <EmptyHint>Aucune indisponibilité — chaque coach est réputé disponible pour tous les matchs.</EmptyHint>
      ) : (
        <div className="flex flex-col gap-2">
          {unavailabilities.map((rule) => (
            <CoachUnavailabilityRow key={rule.id} rule={rule} coaches={coaches.data} coachName={coachLabel(coachesById.get(rule.scopeTargetId ?? ""))} />
          ))}
        </div>
      )}

      <ManagerOnly>
        <AddCoachUnavailabilityRow coaches={coaches.data} />
      </ManagerOnly>
    </div>
  );
}

/**
 * Le sélecteur d'entraîneur + les champs jours/de/à — partagés par la ligne éditable et l'ajout.
 * Même disposition en DEUX rangées que `RuleFields` (décision fondateur 2026-10-01, même schéma
 * sélection/jours/heures) : rangée 1 = entraîneur + jours, rangée 2 = heures + bouton d'action.
 */
function CoachFields({ draft, set, coaches, idLabel, actions }: { draft: CoachUnavailabilityDraft; set: (patch: Partial<CoachUnavailabilityDraft>) => void; coaches: Coach[]; idLabel: string; actions: ReactNode }) {
  return (
    <div className="flex w-full flex-col gap-2">
      <div className="flex flex-wrap items-center gap-2">
        <Select aria-label="Coach" value={draft.coachId} onChange={(e) => set({ coachId: e.target.value })} wrapperClassName="min-w-32">
          <option value="">Coach…</option>
          {coaches.map((c) => (
            <option key={c.id} value={c.id}>
              {coachLabel(c)}
            </option>
          ))}
        </Select>
        <DayMultiPicker legend={`Jours (${idLabel})`} value={draft.daysOfWeek} onChange={(daysOfWeek) => set({ daysOfWeek })} />
      </div>
      <div className="flex flex-wrap items-center gap-2">
        <label className="flex items-center gap-1 whitespace-nowrap text-sm text-muted-foreground">
          Indisponible de
          <Input aria-label="Indisponible de (début de la plage)" type="time" className="w-28" value={draft.kickoffMin} onChange={(e) => set({ kickoffMin: e.target.value })} />
        </label>
        <label className="flex items-center gap-1 whitespace-nowrap text-sm text-muted-foreground">
          Indisponible jusqu'à
          <Input aria-label="Indisponible jusqu'à (fin de la plage)" type="time" className="w-28" value={draft.kickoffMax} onChange={(e) => set({ kickoffMax: e.target.value })} />
        </label>
        {actions}
      </div>
    </div>
  );
}

/**
 * La plage d'INDISPONIBILITÉ d'un coach, nommée dans le SENS de sa disponibilité (ALIGN-17) —
 * présentation locale, distincte de `clubRuleLabel` (qui nomme une règle de match du club, dont
 * le sens est inverse : « pas avant/pas après »). Une borne min seule = indisponible À PARTIR DE ;
 * une borne max seule = indisponible JUSQU'À. Heures via `clockLabel` (foyer unique, N3).
 */
function coachUnavailabilityWindowLabel(rule: MatchConstraint): string {
  const { kickoffMin, kickoffMax } = rule;
  if (null !== kickoffMin && null !== kickoffMax) {
    return `indisponible de ${clockLabel(kickoffMin)} à ${clockLabel(kickoffMax)}`;
  }
  if (null !== kickoffMin) {
    return `indisponible à partir de ${clockLabel(kickoffMin)}`;
  }
  if (null !== kickoffMax) {
    return `indisponible jusqu'à ${clockLabel(kickoffMax)}`;
  }
  // Défensif : le serveur refuse une indisponibilité sans borne, mais ne jamais rendre vide.
  return "indisponibilité";
}

/** Le résumé compact d'une indisponibilité : « Mateo Durand · Sam · indisponible jusqu'à 14:00 ». */
function coachUnavailabilitySummary(rule: MatchConstraint, coachName: string): string {
  return `${coachName} · ${daysShort(rule.daysOfWeek)} · ${coachUnavailabilityWindowLabel(rule)}`;
}

/** Une indisponibilité éditable : compacte au repos (résumé + ✎ + 🗑), dépliée en champs à l'édition. */
function CoachUnavailabilityRow({ rule, coaches, coachName }: { rule: MatchConstraint; coaches: Coach[]; coachName: string }) {
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState<CoachUnavailabilityDraft>(() => emptyCoachDraft(rule));
  const [confirmDelete, setConfirmDelete] = useState(false);
  const update = useUpdateMatchConstraint();
  const remove = useDeleteMatchConstraint();
  const set = (patch: Partial<CoachUnavailabilityDraft>): void => setDraft((d) => ({ ...d, ...patch }));

  const openEdit = (): void => {
    setDraft(emptyCoachDraft(rule));
    setEditing(true);
  };

  const dirty =
    draft.coachId !== (rule.scopeTargetId ?? "") ||
    !sameDays(draft.daysOfWeek, rule.daysOfWeek) ||
    draft.kickoffMin !== (rule.kickoffMin ?? "") ||
    draft.kickoffMax !== (rule.kickoffMax ?? "");

  return (
    <div className="flex flex-wrap items-center gap-2 rounded-md border border-border bg-card px-3 py-2">
      {editing ? (
        <CoachFields
          draft={draft}
          set={set}
          coaches={coaches}
          idLabel={coachName}
          actions={
            <div className="ml-auto flex items-center gap-2">
              <Button size="sm" disabled={!dirty || !isCoachDraftComplete(draft) || update.isPending} onClick={() => update.mutate({ id: rule.id, input: toCoachInput(draft) }, { onSuccess: () => setEditing(false) })}>
                Enregistrer
              </Button>
              <Button variant="outline" size="sm" onClick={() => setEditing(false)}>
                Annuler
              </Button>
            </div>
          }
        />
      ) : (
        <>
          <span className="text-sm text-foreground">{coachUnavailabilitySummary(rule, coachName)}</span>
          <div className="ml-auto flex items-center gap-2">
            <ManagerOnly>
            <Button variant="ghost" size="icon" className="size-8" aria-label={`Modifier l'indisponibilité de coach : ${coachUnavailabilitySummary(rule, coachName)}`} title="Modifier" onClick={openEdit}>
              <Pencil className="size-3.5" />
            </Button>
            <Button variant="ghost" size="icon" className="size-8 text-destructive" aria-label={`Supprimer l'indisponibilité de coach : ${coachUnavailabilitySummary(rule, coachName)}`} title="Supprimer" disabled={remove.isPending} onClick={() => setConfirmDelete(true)}>
              <Trash2 className="size-3.5" />
            </Button>
            </ManagerOnly>
          </div>
        </>
      )}
      <ConfirmDialog
        open={confirmDelete}
        title="Supprimer cette indisponibilité ?"
        description="Le placement cessera d'éviter cette plage pour ce coach."
        confirmLabel="Supprimer"
        destructive
        onConfirm={() => {
          setConfirmDelete(false);
          remove.mutate(rule.id);
        }}
        onCancel={() => setConfirmDelete(false)}
      />
    </div>
  );
}

/** La ligne d'ajout d'une indisponibilité (POST scope COACH, toujours PREFERRED). */
function AddCoachUnavailabilityRow({ coaches }: { coaches: Coach[] }) {
  const [draft, setDraft] = useState<CoachUnavailabilityDraft>(() => emptyCoachDraft(null));
  const create = useCreateMatchConstraint();
  const set = (patch: Partial<CoachUnavailabilityDraft>): void => setDraft((d) => ({ ...d, ...patch }));

  const submit = (): void => {
    create.mutate(toCoachInput(draft), { onSuccess: () => setDraft(emptyCoachDraft(null)) });
  };

  return (
    <div className="rounded-md border border-dashed border-border px-3 py-2">
      <CoachFields
        draft={draft}
        set={set}
        coaches={coaches}
        idLabel="nouvelle indisponibilité"
        actions={
          <Button size="sm" className="ml-auto" disabled={!isCoachDraftComplete(draft) || create.isPending} onClick={submit}>
            <Plus className="size-3.5" />
            Ajouter
          </Button>
        }
      />
    </div>
  );
}
