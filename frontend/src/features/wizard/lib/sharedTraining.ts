import type { TeamPeriodOverride } from "../api";
import type { Team } from "@/shared/structure/teams";

/**
 * P2-27 PR B — helpers PURS de la saisie de mutualisation au wizard (N équipes ensemble,
 * séances communes).
 *
 * 🔴 RIEN ICI N'AUTORISE NI N'INTERDIT — le serveur reste seul juge. La pré-validation de ce
 * module (séances communes plafonnées) est FAIL-SAFE : elle guide la saisie sans jamais remplacer
 * le verdict serveur `App\State\Processor\SharedTrainingBlockStateProcessor::assertBlockValid`
 * (2..10 équipes, doublon, Σ des séances communes > sessionsPerWeek effectif). Un 422 doit rester
 * géré et affiché côté écran, jamais supposé impossible.
 *
 * ⚠ Le CLASSEMENT des candidats (`splitByLinks`) est un ORDRE D'AFFICHAGE, jamais une permission :
 * « équipes liées » remonte en tête les équipes PASSERELÉES à l'ancre — une donnée SERVIE par le
 * backend (`GET /api/team_links`, `matches/api.ts`), jamais redérivée côté client (régime (1) de
 * `.claude/rules/frontend.md`) — et rien n'est interdit, tout reste cochable en un clic. C'est de
 * la présentation (cf. `matches/lib/diagnostic.ts`), pas une décision de comportement sur un enum
 * de contrainte : ce module n'est donc PAS un miroir déclaré, et il ne doit pas se déclarer comme
 * tel (le registre des miroirs se repère au NOM de son test de garde écrit en source — le citer
 * ici enrôlerait ce module par accident).
 *
 * Solde P2-34 : l'heuristique catégorie+genre (`rankCandidates`, supprimée avec `gendersCompatible`)
 * a cédé la place aux passerelles déclarées, le seul lien inter-équipes que le club a lui-même posé.
 */

/**
 * Séances/semaine EFFECTIVES d'une équipe — l'override de période est PRIORITAIRE. Miroir de
 * `EffectiveTeamSessions::perWeek` : un override qui porte un
 * `sessionsPerWeek` non nul l'emporte, sinon on retombe sur la valeur de saison. En portée socle
 * il n'y a pas d'override (la carte est vide) → toujours la valeur de saison.
 */
export function effectiveSessionsPerWeek(team: Team, override: TeamPeriodOverride | undefined): number {
  if (undefined !== override && null !== override.sessionsPerWeek) {
    return override.sessionsPerWeek;
  }

  return team.sessionsPerWeek;
}

/**
 * Le plus petit `sessionsPerWeek` effectif de la sélection = le plafond de K (au-delà, la
 * mutualisation exige plus de séances communes qu'une équipe n'en a → jamais satisfiable, le
 * serveur rend 422). 0 pour une sélection vide (aucun plafond signifiant).
 */
export function maxCommonSessions(teams: Team[], overrideByTeamId: ReadonlyMap<string, TeamPeriodOverride>): number {
  if (0 === teams.length) {
    return 0;
  }

  return Math.min(...teams.map((t) => effectiveSessionsPerWeek(t, overrideByTeamId.get(t.id))));
}

/**
 * P2-51 + #11 — la sous-ligne « Mutualisée : N séance(s) sur M avec … » d'une équipe, tirée des
 * BLOCS de mutualisation (SEULE notion depuis PR-7). Depuis #11 (améliorations légères, retour
 * Rillieux 2026-10-21) la sous-ligne NOMME le nombre de séances mutualisées rapporté au total de
 * l'équipe : chaque bloc où l'équipe figure porte SON propre `commonSessions`, donc son propre
 * SEGMENT « N séance(s) sur M avec … » (les segments sont joints par « · »). La fusion inter-blocs
 * des co-équipières d'avant #11 TOMBE — une même partenaire peut légitimement figurer dans deux
 * segments si deux blocs distincts la partagent (deux séances mutualisées différentes). `M` =
 * séances/semaine EFFECTIVES de l'équipe, fourni par l'APPELANT (valeur de saison côté socle,
 * override de période côté plan — d'où le paramètre, ce lib ne connaît pas la portée).
 * `null` si l'équipe n'appartient à AUCUN bloc. Présentation pure (patron `matches/lib/
 * diagnostic.ts`) : le serveur reste seul maître de la mutualisation, l'écran la reflète. Type
 * STRUCTUREL `{ teamIds, commonSessions }` pour lire le bloc par sa forme sans coupler ce lib à
 * l'entité.
 */
export function mutualisedTeammateLabel(
  teamId: string,
  blocks: readonly { teamIds: string[]; commonSessions: number }[],
  teamName: (id: string) => string,
  totalSessions: number,
): string | null {
  const segments: string[] = [];
  for (const block of blocks) {
    if (!block.teamIds.includes(teamId)) {
      continue;
    }
    const others = block.teamIds.filter((id) => id !== teamId).map(teamName);
    const n = block.commonSessions;
    segments.push(`${n} séance${n > 1 ? "s" : ""} sur ${totalSessions} avec ${others.join(", ")}`);
  }
  if (0 === segments.length) {
    return null;
  }

  return `Mutualisée : ${segments.join(" · ")}`;
}

/** Libellé d'un groupe : « SM1 + SM2 — 1 séance commune » (pluriel géré). */
export function sharedGroupLabel(teamIds: string[], commonSessions: number, teamName: (id: string) => string): string {
  const names = teamIds.map(teamName).join(" + ");
  const sessions = `${commonSessions} séance${commonSessions > 1 ? "s" : ""} commune${commonSessions > 1 ? "s" : ""}`;

  return `${names} — ${sessions}`;
}

/**
 * Les ids des équipes PASSERELÉES à `anchorId` — l'autre bout de chaque lien qui la nomme. Données
 * SERVIES (les `TeamLink` du club+saison viennent du backend, jamais redérivées). Signature
 * structurelle `{ teamAId, teamBId }` pour ne pas coupler ce lib wizard au type `TeamLink` du module
 * matchs : c'est la MÊME donnée, lue par sa forme.
 */
export function teamsLinkedTo(links: readonly { teamAId: string; teamBId: string }[], anchorId: string): Set<string> {
  const linked = new Set<string>();
  for (const link of links) {
    if (link.teamAId === anchorId) {
      linked.add(link.teamBId);
    } else if (link.teamBId === anchorId) {
      linked.add(link.teamAId);
    }
  }

  return linked;
}

/**
 * Classe les candidats en deux blocs D'AFFICHAGE relativement à l'équipe d'ancrage (la première
 * cochée) : « liées » = équipes PASSERELÉES à l'ancre (`linkedIds`, servi par le backend), OU déjà
 * cochées (un candidat coché doit toujours rester atteignable pour être décoché) ; le reste va dans
 * « far », déplié en un clic. Sans ancre (rien de coché) : tout reste en `far` (liste plate, pas de
 * bloc « liées »). L'ORDRE des candidats est préservé dans chaque bloc.
 */
export function splitByLinks(
  candidates: Team[],
  anchor: Team | null,
  checkedIds: ReadonlySet<string>,
  linkedIds: ReadonlySet<string>,
): { near: Team[]; far: Team[] } {
  const near: Team[] = [];
  const far: Team[] = [];
  for (const candidate of candidates) {
    const isNear = null !== anchor && (checkedIds.has(candidate.id) || linkedIds.has(candidate.id));
    (isNear ? near : far).push(candidate);
  }

  return { near, far };
}

/** Minuscule + accents retirés, pour une recherche insensible à la CASSE ET aux ACCENTS. */
function normalizeForSearch(value: string): string {
  return value
    .normalize("NFD")
    .replace(/\p{Diacritic}/gu, "")
    .toLowerCase();
}

/**
 * Filtre les candidats de la mutualisation par une requête texte (insensible casse+accents).
 * Deux garde-fous d'ergonomie, jamais une permission (c'est de l'affichage) :
 *  - une requête VIDE (ou blanche) ne filtre rien — tous les candidats reviennent ;
 *  - une équipe COCHÉE est EXEMPTÉE du filtre — on ne perd jamais une sélection de vue, même quand
 *    son nom ne correspond pas à la requête (exigence fondateur).
 * L'ORDRE des candidats est préservé.
 */
export function filterCandidates(candidates: Team[], query: string, checkedIds: ReadonlySet<string>): Team[] {
  const needle = normalizeForSearch(query.trim());
  if ("" === needle) {
    return candidates;
  }

  return candidates.filter((t) => checkedIds.has(t.id) || normalizeForSearch(t.name).includes(needle));
}
