import { Check, Route } from "lucide-react";
import { type ReactNode, useEffect, useRef } from "react";

import { useCanManage, useWorkingSeason } from "@/shared/session/queries";
import { StatusPill } from "@/shared/components/ui/badge";
import { Button } from "@/shared/components/ui/button";
import { Input } from "@/shared/components/ui/input";
import { LoadErrorHint } from "@/shared/components/ui/load-error-hint";
import { Select } from "@/shared/components/ui/select";
import { isNeverMandatory } from "@/shared/lib/implicitRules";
import { readState } from "@/shared/lib/readState";
import type { RuleIntensity } from "@/shared/lib/ruleIntensity";
import { cn } from "@/shared/lib/utils";

import type { ImplicitRuleKey, ImplicitRuleSetting, ImplicitRuleSettingPayload } from "../api";
import { PRODUCT_RULES, WELLBEING_RULES, isWellbeingKey } from "../lib/implicitRules";
import { IMPLICIT_RULES_TEXTS as T } from "../texts/implicitRules";
import { useImplicitRuleSettings, useResetImplicitRuleSetting, useTravelRuleSetting, useUpdateImplicitRuleSetting, useUpdateTravelRuleSetting, useVenueTravelTimes } from "../queries";

/**
 * P2-28 — « les règles du système », remaniement de l'encart P4-55.
 *
 * Deux familles, la frontière est le MOTEUR, pas l'UI :
 *  - **Règles du produit** — LECTURE SEULE. Le solveur les pose d'office ; elles ne sont pas
 *    éditables côté moteur, un contrôle ici promettrait un réglage qui n'existe pas. Le texte
 *    est un CONTRAT (gelé par le test) : chaque ligne AFFIRME un comportement du solveur.
 *  - **Règles de bien-être** — RÉGLABLES (contrat moteur 2.7). Chacune porte une intensité
 *    (Obligatoire = HARD / Souhaitée = PREFERRED / Ignorée = OFF) et, pour deux d'entre elles, un
 *    seuil. Une règle qui ne peut jamais être obligatoire (`isNeverMandatory`) n'offre que Souhaitée
 *    et Ignorée.
 *
 * ⚠ **Régime 1 strict** (`.claude/rules/frontend.md`) : ce panneau N'INVENTE aucune règle. Il
 * AFFICHE la collection RÉSOLUE par le serveur (toujours 4 entrées, défauts inclus) et POSTE le
 * choix du gestionnaire. Les libellés/descriptions sont de la PRÉSENTATION (précédent P4-55). Les
 * bornes de seuil offertes ci-dessous ne sont qu'une ergonomie de saisie : le SERVEUR reste le
 * seul juge (422), il n'y a donc pas de règle métier redérivée ici.
 *
 * Deux verrous gardent l'accord avec le moteur : le gel Vitest de ce fichier, et le test
 * sémantique `engine/tests/semantic/test_implicit_rules_are_still_applied.py`.
 */
/** Les trois crans d'intensité, libellés humains, dans l'ordre « Obligatoire · Souhaitée · Ignorée ».
 *  Les valeurs techniques (HARD/PREFERRED/OFF) restent celles du contrat — jamais affichées telles quelles. */
const INTENSITY_CRANS: { value: RuleIntensity; label: string }[] = [
  { value: "HARD", label: T.cranMandatory },
  { value: "PREFERRED", label: T.cranPreferred },
  { value: "OFF", label: T.cranIgnored },
];

function cransFor(ruleKey: ImplicitRuleKey): { value: RuleIntensity; label: string }[] {
  return isNeverMandatory(ruleKey) ? INTENSITY_CRANS.filter((cran) => "HARD" !== cran.value) : INTENSITY_CRANS;
}

/** Le cran affiché : une règle jamais obligatoire servie HARD (son défaut non stocké) se lit Souhaitée,
 *  le moteur traitant les deux en un même objectif. */
function displayedIntensity(setting: ImplicitRuleSetting): RuleIntensity {
  return isNeverMandatory(setting.ruleKey) && "HARD" === setting.intensity ? "PREFERRED" : setting.intensity;
}

/** Bornes OFFERTES pour chaque seuil (ergonomie de saisie ; le serveur reste juge, 422). Clés =
 *  le champ du payload, pas un enum métier. */
const THRESHOLD_BOUNDS: Record<"minRestDays" | "maxConsecutive" | "maxConsecutiveDays", { min: number; max: number; label: string }> = {
  minRestDays: { min: 1, max: 4, label: T.thresholdRestDays },
  maxConsecutive: { min: 2, max: 6, label: T.thresholdConsecutiveSessions },
  maxConsecutiveDays: { min: 2, max: 5, label: T.thresholdConsecutiveDays },
};

/** Unité humaine du seuil, pour le repère « Saison : … » (PR2). Pure présentation. */
const THRESHOLD_UNIT: Record<"minRestDays" | "maxConsecutive" | "maxConsecutiveDays", (n: number) => string> = {
  minRestDays: T.unitDays,
  maxConsecutive: T.unitSessions,
  maxConsecutiveDays: T.unitDays,
};

/** Le seuil d'une règle est celui que le serveur a RÉSOLU (non-null) — on ne le devine pas. */
function thresholdOf(setting: ImplicitRuleSetting): { field: "minRestDays" | "maxConsecutive" | "maxConsecutiveDays"; value: number } | null {
  if (null !== setting.minRestDays) {
    return { field: "minRestDays", value: setting.minRestDays };
  }
  if (null !== setting.maxConsecutive) {
    return { field: "maxConsecutive", value: setting.maxConsecutive };
  }
  if (null !== setting.maxConsecutiveDays) {
    return { field: "maxConsecutiveDays", value: setting.maxConsecutiveDays };
  }
  return null;
}

/**
 * Compose le corps du PUT en PRÉSERVANT le seuil courant : le PUT n'accepte qu'un `intensity`
 * plus, optionnellement, un seuil ; l'omettre le ferait retomber au défaut. On renvoie donc
 * toujours le seuil résolu de la règle (ou la nouvelle valeur quand c'est lui qu'on change).
 */
function buildPayload(setting: ImplicitRuleSetting, intensity: RuleIntensity, nextThreshold?: number): ImplicitRuleSettingPayload {
  const threshold = thresholdOf(setting);
  const payload: ImplicitRuleSettingPayload = { intensity };
  if (null !== threshold) {
    payload[threshold.field] = nextThreshold ?? threshold.value;
  }
  return payload;
}

/**
 * Le REPÈRE « Saison : … » d'une règle en mode période (PR2) : d'où part la copie du plan. Décision
 * fondateur : la valeur de la saison affichée en repère, rien de plus (pas de bouton « revenir à la
 * saison », pas d'indicateur calculé). Reprend les libellés d'intensité du panneau (jamais l'enum).
 */
function seasonReference(setting: ImplicitRuleSetting): string {
  const intensity = cransFor(setting.ruleKey).find((cran) => cran.value === displayedIntensity(setting))?.label ?? setting.intensity;
  const threshold = thresholdOf(setting);

  return null === threshold ? T.seasonReference(intensity) : T.seasonReferenceWithThreshold(intensity, threshold.value, THRESHOLD_UNIT[threshold.field](threshold.value));
}

function range(min: number, max: number): number[] {
  return Array.from({ length: max - min + 1 }, (_, i) => min + i);
}

/**
 * Une règle réglable : intensité (3 crans, 2 pour une règle jamais obligatoire) + seuil optionnel
 * + « Réinitialiser ». En saison
 * archivée (`readOnly`), tout est désactivé — le serveur rendrait 409, l'écran ne le laisse pas
 * tenter en aveugle.
 */
function WellbeingRuleRow({
  meta,
  setting,
  seasonSetting,
  readOnly,
  highlighted,
  onIntensity,
  onThreshold,
  onReset,
}: {
  meta: { ruleKey: ImplicitRuleKey; title: string; detail: string };
  setting: ImplicitRuleSetting;
  /** La valeur de saison, en repère — non-null UNIQUEMENT en mode période (d'où part la copie). */
  seasonSetting: ImplicitRuleSetting | null;
  readOnly: boolean;
  highlighted: boolean;
  onIntensity: (setting: ImplicitRuleSetting, intensity: RuleIntensity) => void;
  onThreshold: (setting: ImplicitRuleSetting, value: number) => void;
  onReset: (ruleKey: ImplicitRuleKey) => void;
}) {
  const threshold = thresholdOf(setting);
  // En période, toute règle porte son repère « Saison : », règle jamais obligatoire comprise.
  const seasonMark = seasonSetting;

  return (
    <div
      data-rule-key={meta.ruleKey}
      className={cn("flex flex-col gap-2 rounded-md border bg-card px-3 py-2", highlighted ? "border-accent ring-1 ring-accent" : "border-border")}
    >
      <div>
        <p className="text-sm font-medium text-foreground">{meta.title}</p>
        <p className="text-xs text-muted-foreground">{meta.detail}</p>
        {null !== seasonMark ? <p className="text-xs italic text-muted-foreground">{seasonReference(seasonMark)}</p> : null}
      </div>
      <div className="flex flex-wrap items-center gap-2">
        <div role="group" aria-label={T.intensityGroup(meta.title)} className="inline-flex overflow-hidden rounded-md border border-border">
          {cransFor(setting.ruleKey).map((cran) => {
            const active = displayedIntensity(setting) === cran.value;
            return (
              <button
                key={cran.value}
                type="button"
                aria-label={T.cranOf(cran.label, meta.title)}
                aria-pressed={active}
                disabled={readOnly}
                onClick={() => onIntensity(setting, cran.value)}
                className={cn(
                  "px-2.5 py-1 text-xs disabled:opacity-50",
                  active ? "bg-accent text-accent-foreground" : "bg-transparent text-muted-foreground hover:text-foreground",
                )}
              >
                {cran.label}
              </button>
            );
          })}
        </div>

        {null !== threshold ? (
          <label className="flex items-center gap-1 text-xs text-muted-foreground">
            {THRESHOLD_BOUNDS[threshold.field].label}
            <Select
              aria-label={T.thresholdOf(THRESHOLD_BOUNDS[threshold.field].label, meta.title)}
              wrapperClassName="w-16"
              value={String(threshold.value)}
              disabled={readOnly}
              onChange={(e) => onThreshold(setting, Number(e.target.value))}
            >
              {range(THRESHOLD_BOUNDS[threshold.field].min, THRESHOLD_BOUNDS[threshold.field].max).map((n) => (
                <option key={n} value={n}>
                  {n}
                </option>
              ))}
            </Select>
          </label>
        ) : null}

        {/* « Réinitialiser » n'apparaît que hors défaut (le GET porte `isDefault`) : rien à
            réinitialiser tant que la règle est au défaut. */}
        {!setting.isDefault ? (
          <Button size="sm" variant="ghost" className="ml-auto text-xs" disabled={readOnly} onClick={() => onReset(meta.ruleKey)}>
            {T.reset}
          </Button>
        ) : null}
      </div>
    </div>
  );
}

/**
 * Le CONTENU de l'onglet « Base » de l'étape Contraintes : les règles IMMUABLES, posées d'office,
 * en lecture seule. Décision fondateur : un onglet à gauche d'« Horaires », sans titre de section
 * redondant (le nom de l'onglet porte déjà l'information), juste une phrase d'intro.
 */
export function ProductRulesPanel() {
  return (
    <div>
      <p className="mb-3 text-xs text-muted-foreground">{T.productRulesIntro}</p>
      <ul className="flex flex-col gap-2">
        {PRODUCT_RULES.map((rule) => (
          <li key={rule.id} className="text-sm">
            <span className="font-medium text-foreground">{rule.title}</span>
            <span className="text-muted-foreground">{T.productRuleDetail(rule.detail)}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}

const TRAVEL_INTENSITY_CRANS: { value: RuleIntensity; label: string }[] = [
  { value: "HARD", label: T.cranMandatory },
  { value: "PREFERRED", label: T.cranPreferred },
  { value: "OFF", label: T.cranIgnored },
];

const TRAVEL_TOLERANCE_BOUNDS = { min: 0, max: 60 } as const;
const TRAVEL_DEFAULT_BOUNDS = { min: 1, max: 120 } as const;

function clampMinutes(raw: string, bounds: { min: number; max: number }, fallback: number): number {
  const n = Number.parseInt(raw, 10);
  if (Number.isNaN(n)) {
    return fallback;
  }
  return Math.min(bounds.max, Math.max(bounds.min, n));
}

/**
 * P2-53 RMM-8 — l'encart de la règle « Trajet entre gymnases », dans l'onglet Bien-être.
 *
 * ⚠ Régime 1 (`.claude/rules/frontend.md`) : le front N'INVENTE aucune règle. L'ACTIVATION possible
 * est DÉRIVÉE serveur-side de la présence de matrice (`ScheduleConstraintBuilder` — ≥1 ligne) : cet
 * encart n'apparaît QUE si la matrice servie porte au moins une ligne. Le cran, le battement toléré
 * et le temps par défaut ne sont pas redérivés non plus — ils sont LUS du backend (la règle du
 * plan affiché, résolue défauts PREFERRED/20/20) et POSTÉS au choix du gestionnaire.
 *
 * Trois réglages (décision fondateur 2026-09-30) : le cran Obligatoire/Souhaitée/Ignorée, le
 * battement toléré (retranché du barème pour l'écart exigé) et le temps par défaut d'un couple sans
 * temps. Écriture management ; désactivé (lecture) sur une saison archivée, comme les règles
 * bien-être.
 *
 * Lot 9 : chaque planning a sa règle. `schedulePlanId` non-null (une période) : l'encart lit et règle
 * celle de ce plan, et montre en repère celle du planning de saison ; `null` : le planning de saison.
 */
export function TravelRuleNotice({ schedulePlanId }: { schedulePlanId: string | null }) {
  const { data: matrix = [] } = useVenueTravelTimes();
  const hasMatrix = matrix.length > 0;
  const periodMode = null !== schedulePlanId;
  // Le levier n'est lu QUE si une matrice existe (l'encart n'apparaît pas sinon) : `enabled`
  // évite une requête inutile chez un club sans matrice.
  const settingQuery = useTravelRuleSetting(schedulePlanId, hasMatrix);
  // La règle du planning de saison, en repère d'une période (même clé de cache hors période : aucun appel de plus).
  const seasonQuery = useTravelRuleSetting(null, hasMatrix && periodMode);
  const update = useUpdateTravelRuleSetting();
  // Saison archivée OU Membre (consultation) : tout se lit, rien ne se règle.
  const canManage = useCanManage();
  const readOnly = true === useWorkingSeason()?.isReadonly || !canManage;

  const intensity: RuleIntensity = settingQuery.data?.intensity ?? "PREFERRED";
  const tolerance = settingQuery.data?.toleranceMinutes ?? 20;
  const defaultMinutes = settingQuery.data?.defaultMinutes ?? 20;
  const season = periodMode ? seasonQuery.data : undefined;

  if (!hasMatrix) {
    return null;
  }

  const off = "OFF" === intensity;
  const commit = (patch: Partial<{ intensity: RuleIntensity; toleranceMinutes: number; defaultMinutes: number }>) =>
    update.mutate({ intensity, toleranceMinutes: tolerance, defaultMinutes, ...patch, ...(null !== schedulePlanId ? { schedulePlanId } : {}) });

  const applyIntensity = (next: RuleIntensity) => {
    if (next !== intensity) {
      commit({ intensity: next });
    }
  };
  // Champs NON contrôlés (commit au blur, bornés) : leur `key` change avec la valeur serveur, ce qui
  // les re-sème après une écriture — sans setState dans un effet.
  const commitTolerance = (raw: string) => {
    const n = clampMinutes(raw, TRAVEL_TOLERANCE_BOUNDS, tolerance);
    if (n !== tolerance) {
      commit({ toleranceMinutes: n });
    }
  };
  const commitDefault = (raw: string) => {
    const n = clampMinutes(raw, TRAVEL_DEFAULT_BOUNDS, defaultMinutes);
    if (n !== defaultMinutes) {
      commit({ defaultMinutes: n });
    }
  };

  return (
    <div className="mb-3 flex flex-col gap-2 rounded-md border border-border bg-card px-3 py-2">
      <div className="flex flex-wrap items-center gap-2">
        <Route className="size-4 shrink-0 text-muted-foreground" aria-hidden="true" />
        <p className="text-sm font-medium text-foreground">{T.travelTitle}</p>
        {off ? (
          <StatusPill variant="neutral">{T.cranIgnored}</StatusPill>
        ) : (
          <StatusPill variant="accent" icon={<Check className="size-3 text-accent" aria-hidden="true" />}>
            {T.travelActive}
          </StatusPill>
        )}
      </div>
      <p className="text-xs text-muted-foreground">{T.travelIntro}</p>

      <div className="flex flex-wrap items-center gap-2">
        <span className="text-xs font-medium text-foreground">{T.travelLevel}</span>
        <div role="group" aria-label={T.travelLevelGroup} className="inline-flex overflow-hidden rounded-md border border-border">
          {TRAVEL_INTENSITY_CRANS.map((cran) => {
            const active = intensity === cran.value;
            return (
              <button
                key={cran.value}
                type="button"
                aria-label={T.travelCranOf(cran.label)}
                aria-pressed={active}
                disabled={readOnly || update.isPending}
                onClick={() => applyIntensity(cran.value)}
                className={cn(
                  "px-2.5 py-1 text-xs disabled:opacity-50",
                  active ? "bg-accent text-accent-foreground" : "bg-transparent text-muted-foreground hover:text-foreground",
                )}
              >
                {cran.label}
              </button>
            );
          })}
        </div>
      </div>
      {/* Le repère de la saison, collé au niveau qu'il compare (même style que les repères des règles de bien-être). */}
      {undefined !== season ? (
        <p className="text-xs italic text-muted-foreground">
          {T.travelSeasonReference(TRAVEL_INTENSITY_CRANS.find((cran) => cran.value === season.intensity)?.label ?? season.intensity, season.toleranceMinutes, season.defaultMinutes)}
        </p>
      ) : null}

      <div className="flex flex-wrap items-end gap-4">
        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
          <span className="font-medium text-foreground">{T.travelToleranceLabel}</span>
          <Input
            key={`tolerance-${tolerance}`}
            type="number"
            inputMode="numeric"
            aria-label={T.travelToleranceAria}
            className="h-9 w-20"
            min={TRAVEL_TOLERANCE_BOUNDS.min}
            max={TRAVEL_TOLERANCE_BOUNDS.max}
            defaultValue={String(tolerance)}
            disabled={readOnly || off || update.isPending}
            onBlur={(e) => commitTolerance(e.target.value)}
          />
        </label>
        <label className="flex flex-col gap-1 text-xs text-muted-foreground">
          <span className="font-medium text-foreground">{T.travelDefaultLabel}</span>
          <Input
            key={`default-${defaultMinutes}`}
            type="number"
            inputMode="numeric"
            aria-label={T.travelDefaultAria}
            className="h-9 w-20"
            min={TRAVEL_DEFAULT_BOUNDS.min}
            max={TRAVEL_DEFAULT_BOUNDS.max}
            defaultValue={String(defaultMinutes)}
            disabled={readOnly || off || update.isPending}
            onBlur={(e) => commitDefault(e.target.value)}
          />
        </label>
      </div>

      <p className="text-xs text-muted-foreground">
        {T.travelHelpTolerance}<em>{T.travelToleranceTerm}</em>{T.travelHelpDefault}<em>{T.travelDefaultTerm}</em>{T.travelHelpPreferred}<em>{T.cranPreferred}</em>{T.travelHelpMandatory}<em>{T.cranMandatory}</em>{T.travelHelpInactive}<em>{T.cranIgnored}</em>{T.travelHelpEnd}
      </p>
    </div>
  );
}

/**
 * Le CONTENU de l'onglet « Bien-être » : les 4 règles RÉGLABLES (contrat moteur 2.7). Il ne crée
 * AUCUNE contrainte : il RÈGLE les `implicit_rule_settings`. Un deep-link `?rule=<ruleKey>` (depuis
 * un diagnostic du planning) ouvre cet onglet — géré par `ConstraintsStep` —, surligne la règle
 * visée et l'amène à l'écran. Pas de titre de section : l'onglet le porte déjà.
 */
export function WellbeingRulesPanel({
  ruleTarget = null,
  schedulePlanId = null,
  children = null,
}: {
  ruleTarget?: string | null;
  schedulePlanId?: string | null;
  /** Rendu sous la phrase de période (l'encart du trajet du plan affiché), au-dessus des règles. */
  children?: ReactNode;
}) {
  // PR2 — en période (`schedulePlanId` non-null) le panneau règle la COPIE du plan ; sinon la
  // saison (comportement historique). La portée entre dans les trois appels et dans le cache.
  const periodMode = null !== schedulePlanId;
  const settingsQuery = useImplicitRuleSettings(schedulePlanId);
  // La valeur de SAISON, en repère (« Saison : … ») quand on règle une période. En portée saison,
  // même clé de cache que `settingsQuery` (react-query dédoublonne) — donc aucun appel réseau en
  // plus ; on ne la LIT que `periodMode`.
  const seasonQuery = useImplicitRuleSettings(null);
  const update = useUpdateImplicitRuleSetting(schedulePlanId);
  const reset = useResetImplicitRuleSetting(schedulePlanId);
  // Saison archivée OU Membre (consultation) : tout se lit, rien ne se règle.
  const canManage = useCanManage();
  const readOnly = true === useWorkingSeason()?.isReadonly || !canManage;

  const settings = settingsQuery.data ?? [];
  const byKey = new Map(settings.map((s) => [s.ruleKey, s]));
  const seasonByKey = new Map((seasonQuery.data ?? []).map((s) => [s.ruleKey, s]));
  const state = readState(settingsQuery);

  // Amène la LIGNE ciblée à l'écran (centrée), une seule fois. La ligne n'existe qu'une fois les
  // règles RENDUES : tant que la lecture est en vol (row absente), on ne consomme pas — l'effet
  // retente quand la donnée arrive (dép. `state`). rAF + `scrollIntoView` optionnel (absent en
  // jsdom) : même patron que l'atterrissage `edit=` (P4-95).
  const consumedRuleRef = useRef<string | null>(null);
  useEffect(() => {
    if (!isWellbeingKey(ruleTarget) || consumedRuleRef.current === ruleTarget) {
      return;
    }
    const el = document.querySelector(`[data-rule-key="${ruleTarget}"]`);
    if (null === el) {
      return;
    }
    consumedRuleRef.current = ruleTarget;
    requestAnimationFrame(() => el.scrollIntoView?.({ block: "center", behavior: "smooth" }));
  }, [ruleTarget, state]);

  const applyIntensity = (setting: ImplicitRuleSetting, intensity: RuleIntensity) => {
    if (setting.intensity === intensity) {
      return;
    }
    update.mutate({ ruleKey: setting.ruleKey, body: buildPayload(setting, intensity) });
  };
  const applyThreshold = (setting: ImplicitRuleSetting, value: number) => {
    update.mutate({ ruleKey: setting.ruleKey, body: buildPayload(setting, setting.intensity, value) });
  };
  const applyReset = (ruleKey: ImplicitRuleKey) => reset.mutate(ruleKey);

  return (
    <div>
      {periodMode ? (
        <p className="mb-3 rounded-md border border-border bg-muted/40 px-3 py-2 text-xs text-foreground">{T.periodScope}</p>
      ) : null}
      {children}
      <p className="mb-3 text-xs text-muted-foreground">{T.wellbeingIntro}</p>

      {"failed" === state ? (
        <LoadErrorHint onRetry={() => void settingsQuery.refetch()}>{T.loadError}</LoadErrorHint>
      ) : "loading" === state ? (
        <p className="text-xs text-muted-foreground">{T.loading}</p>
      ) : (
        <div className="flex flex-col gap-2">
          {WELLBEING_RULES.map((meta) => {
            const setting = byKey.get(meta.ruleKey);
            return undefined === setting ? null : (
              <WellbeingRuleRow
                key={meta.ruleKey}
                meta={meta}
                setting={setting}
                seasonSetting={periodMode ? (seasonByKey.get(meta.ruleKey) ?? null) : null}
                readOnly={readOnly}
                highlighted={ruleTarget === meta.ruleKey}
                onIntensity={applyIntensity}
                onThreshold={applyThreshold}
                onReset={applyReset}
              />
            );
          })}
        </div>
      )}
    </div>
  );
}
