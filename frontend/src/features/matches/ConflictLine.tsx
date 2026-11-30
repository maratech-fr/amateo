import { Bus, ChevronDown, ChevronRight, Clock, Dumbbell, Home, MapPin, Settings2, Sparkles, UserCheck } from "lucide-react";
import { Fragment, type ReactNode, useState } from "react";
import { Link } from "react-router";

import { StatusPill } from "@/shared/components/ui/badge";
import { Button } from "@/shared/components/ui/button";
import { CtcMark } from "@/shared/components/ui/ctc-mark";
import { Table, TableBody, TableCaption, TableCell, TableHead, TableHeader, TableRow } from "@/shared/components/ui/table";
import { coachFullName, coachShortName } from "@/shared/lib/coachName";
import type { CoachGender } from "@/shared/lib/coachWording";
import { frDateShortNoYear, frDateWeekdayNoYear } from "@/shared/lib/date";
import { dayLabelLong } from "@/shared/lib/days";
import { formatDuration } from "@/shared/lib/duration";
import { formatMinutes } from "@/shared/lib/time";
import { cn } from "@/shared/lib/utils";

import type { Conflict, ConflictCore, ConflictSideRole, HeldConflict, LeagueKickoffWindow, VenueAccessWindow } from "./api";
import type { Coach } from "@/shared/structure/coaches";
import type { Team } from "@/shared/structure/teams";
import type { Venue } from "@/shared/structure/venues";
import { clubRuleLabel } from "./lib/clubRuleLabel";
import { sideRoleWord } from "./lib/conflictLabels";
import { buildConflictSideLines, type ConflictOverlapLine, type ConflictSideKind, type ConflictSideLine, type ConflictSideModel } from "./lib/conflictSideLines";
import { sortConflictsByDate } from "./lib/conflictOrder";
import { groupBySeverity, type DiagnosticGroup } from "./lib/diagnostic";
import { timeToMinutes } from "./lib/envelope";
import { MATCHES_TEXTS } from "./texts";

/**
 * PR A (onglet Conflits) — la LIGNE de conflit et son regroupement par gravité,
 * EXTRAITS du `ConflictRadar` (une seule maison : le radar les CONSOMME, rendu
 * identique). `ConflictLine` porte le titre, la phrase, la chip « Nouveau », le tag
 * « heure estimée », la plage horaire et la tonalité — plus un slot `trailing`
 * optionnel (le bouton « Voir la semaine » de l'onglet Conflits ; le radar n'en passe
 * pas → ligne identique). `ConflictSeverityGroups` groupe par gravité (gravités 6-7
 * repliées derrière un compte, patron radar), consommé par le radar ET l'onglet.
 */

function coachName(coaches: Map<string, Coach>, id: string): string {
  return coachFullName(coaches.get(id));
}

function teamName(teams: Map<string, Team>, id: string): string {
  return teams.get(id)?.name ?? "Équipe ?";
}

/** "sam. 4 oct. 15:30" from an ISO datetime. */
function whenLabel(iso: string): string {
  const date = new Date(iso);
  return date.toLocaleString("fr-FR", { weekday: "short", day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" });
}

/** « SF2 (coach) » / « SM2 (joueuse) » — le rôle par côté annote l'équipe (P4-311 :
 *  « joueur » accordé au genre du coach du conflit, même personne des deux côtés). */
function annotateSide(name: string, role: ConflictSideRole | undefined, gender: CoachGender): string {
  return undefined !== role ? `${name} (${sideRoleWord(role, gender)})` : name;
}

function conflictTitle(conflict: ConflictCore, coaches: Map<string, Coach>): string {
  // Personne en double : le nom seul. Le rôle vit désormais PAR CÔTÉ dans le résumé
  // (« SF2 (coach) et SM2 (joueur) ») — la ligne ne relit plus `coachRole`.
  if (undefined !== conflict.coachId) {
    return coachName(coaches, conflict.coachId);
  }
  switch (conflict.type) {
    case "VENUE_OVERLAP":
      return MATCHES_TEXTS.venueOverlapTitle;
    case "LEAGUE_WINDOW_VIOLATION":
      return MATCHES_TEXTS.leagueWindowViolationTitle;
    case "CLUB_RULE_VIOLATION":
      return MATCHES_TEXTS.clubRuleViolationTitle;
    case "TEAM_VENUE_FORBIDDEN":
      return MATCHES_TEXTS.teamVenueForbiddenTitle;
    case "ACCESS_WINDOW_LOST":
      return MATCHES_TEXTS.accessWindowLostTitle;
    case "VENUE_TRAINING_OVERLAP":
      return MATCHES_TEXTS.venueTrainingOverlapTitle;
    case "COMPETITION_INCOMPLETE":
      return "OVER" === conflict.reason ? MATCHES_TEXTS.calendarToCheckTitle : "INCOHERENT" === conflict.reason ? MATCHES_TEXTS.calendarIncoherentTitle : MATCHES_TEXTS.calendarIncompleteTitle;
    case "AWAY_NO_FOOTPRINT":
      return MATCHES_TEXTS.awayNoFootprintTitle;
    case "FRIENDLY_ON_MATCH_SLOT":
      return MATCHES_TEXTS.friendlyOnMatchSlotTitle;
    case "TEAM_LEVEL_MISSING":
      return MATCHES_TEXTS.teamLevelMissingTitle;
    case "CUP_KICKOFF_OUT_OF_HOURS":
      return MATCHES_TEXTS.cupKickoffOutOfHoursTitle;
    default:
      return MATCHES_TEXTS.venueUnavailableConflictTitle(conflict.label);
  }
}

/** Une ligne d'accès selon sa sorte : « le 11 nov. 14:00–20:00 », « jours fériés 14:00–18:00 », « mercredi 14:00–18:00 ».
 *  Le serveur ne sert que les plages applicables à la date ; aucune → « aucun accès match ce jour-là ». */
function accessWindowsPhrase(conflict: ConflictCore): string {
  const windows = (conflict.windows ?? []) as VenueAccessWindow[];
  if (0 === windows.length) {
    return "aucun accès match ce jour-là";
  }
  return windows
    .map((w) => {
      const range = `${w.startTime}–${w.endTime}`;
      if (null != w.openingDate) {
        return MATCHES_TEXTS.accessWindowOpeningLine(frDateShortNoYear(w.openingDate), range);
      }
      return true === w.appliesOnPublicHolidays ? MATCHES_TEXTS.accessWindowHolidayLine(range) : `${dayLabelLong(w.dayOfWeek ?? 0)} ${range}`;
    })
    .join(", ");
}

function conflictSummary(conflict: ConflictCore, teams: Map<string, Team>, venues: Map<string, Venue>, coachGender: CoachGender): string {
  if ("VENUE_OVERLAP" === conflict.type && conflict.left && conflict.right) {
    return `${teamName(teams, conflict.left.teamId)} et ${teamName(teams, conflict.right.teamId)} — ${frDateWeekdayNoYear(conflict.left.matchDate)}`;
  }
  if ("MATCH_MATCH" === conflict.type && conflict.left && conflict.right) {
    // Tous MAIN → nu (« SF2 et SM2 ») ; sinon CHAQUE côté est annoté de son rôle
    // (« SF2 (coach) et SM2 (joueur) ») — jamais un seul côté. Un seul prédicat.
    const leftName = teamName(teams, conflict.left.teamId);
    const rightName = teamName(teams, conflict.right.teamId);
    const allMain = [conflict.left.role, conflict.right.role].every((role) => "MAIN" === role);
    const body = allMain ? `${leftName} et ${rightName}` : `${annotateSide(leftName, conflict.left.role, coachGender)} et ${annotateSide(rightName, conflict.right.role, coachGender)}`;
    return `${body} — ${frDateWeekdayNoYear(conflict.left.matchDate)}`;
  }
  if ("MATCH_TRAINING" === conflict.type && conflict.fixture && conflict.training) {
    // Le match d'abord, même règle d'annotation (nu si tout MAIN).
    const matchName = teamName(teams, conflict.fixture.teamId);
    const trainingName = teamName(teams, conflict.training.teamId);
    const matchRole = "role" in conflict.fixture ? conflict.fixture.role : undefined;
    const allMain = [matchRole, conflict.training.role].every((role) => "MAIN" === role);
    return allMain
      ? MATCHES_TEXTS.matchVsTrainingSummary(matchName, trainingName)
      : `Match ${annotateSide(matchName, matchRole, coachGender)} × entraînement ${annotateSide(trainingName, conflict.training.role, coachGender)}`;
  }
  if ("MATCH_COACH_UNAVAILABLE" === conflict.type && conflict.fixture) {
    const date = frDateWeekdayNoYear(conflict.fixture.matchDate);
    const moment = null != conflict.fixture.kickoffTime ? `${date} à ${conflict.fixture.kickoffTime}` : date;
    return MATCHES_TEXTS.coachUnavailableSummary(teamName(teams, conflict.fixture.teamId), moment);
  }
  if ("VENUE_UNAVAILABLE" === conflict.type && conflict.fixture) {
    return `Match ${teamName(teams, conflict.fixture.teamId)} du ${frDateWeekdayNoYear(conflict.fixture.matchDate)} — gymnase indisponible, à repositionner`;
  }
  if ("VENUE_TRAINING_OVERLAP" === conflict.type && conflict.fixture) {
    const venueName = venues.get(conflict.venueId ?? "")?.name ?? "ce gymnase";
    const trainings = (conflict.trainings ?? []).map((t) => `${teamName(teams, t.teamId)} ${t.start} – ${t.end}`).join(", ");
    return MATCHES_TEXTS.venueTrainingOverlapSummary(venueName, frDateWeekdayNoYear(conflict.fixture.matchDate), `${conflict.fixture.kickoffTime ?? "?"} – ${conflict.matchEnd ?? "?"}`, trainings);
  }
  if ("ACCESS_WINDOW_LOST" === conflict.type && conflict.fixture) {
    const venueName = venues.get(conflict.venueId ?? "")?.name ?? "ce gymnase";
    // M11 + M6 (retours Nico, BCCL 2026-10-27) : nomme l'ÉQUIPE et la DATE (avec son jour) de la
    // rencontre, en plus du gymnase touché — « Hors accès match » ne disait ni qui ni quand.
    const phrase = "status" in conflict.fixture && "UNPLACED" === conflict.fixture.status ? MATCHES_TEXTS.accessWindowLostProposedPhrase : MATCHES_TEXTS.accessWindowLostPhrase;
    return phrase(teamName(teams, conflict.fixture.teamId), frDateWeekdayNoYear(conflict.fixture.matchDate), venueName, accessWindowsPhrase(conflict));
  }
  if ("LEAGUE_WINDOW_VIOLATION" === conflict.type && conflict.fixture) {
    const windows = ((conflict.windows ?? []) as LeagueKickoffWindow[]).map((w) => `${w.kickoffMin}–${w.kickoffMax}`).join(", ");
    return `Match ${teamName(teams, conflict.fixture.teamId)} du ${frDateWeekdayNoYear(conflict.fixture.matchDate)} à ${conflict.fixture.kickoffTime ?? "?"} (fenêtres : ${windows}) — dérogation à demander tôt`;
  }
  if ("CUP_KICKOFF_OUT_OF_HOURS" === conflict.type && conflict.fixture) {
    // Les bornes servies par le radar, formatées comme toute heure.
    const bound = (value: string | undefined) => formatMinutes(timeToMinutes(value));
    return MATCHES_TEXTS.cupKickoffOutOfHoursSummary(teamName(teams, conflict.fixture.teamId), frDateWeekdayNoYear(conflict.fixture.matchDate), conflict.fixture.kickoffTime ?? "?", bound(conflict.kickoffMin), bound(conflict.kickoffMax));
  }
  if ("CLUB_RULE_VIOLATION" === conflict.type && conflict.fixture) {
    const labels = (conflict.rules ?? []).map((r) => `« ${clubRuleLabel(r)} »`).join(", ");
    const bounded = "" !== labels ? ` (règle : ${labels})` : "";
    return `Match ${teamName(teams, conflict.fixture.teamId)} du ${frDateWeekdayNoYear(conflict.fixture.matchDate)} à ${conflict.fixture.kickoffTime ?? "?"}${bounded} — pose libre, à surveiller`;
  }
  if ("TEAM_VENUE_FORBIDDEN" === conflict.type && conflict.fixture) {
    const venueName = venues.get(conflict.venueId ?? "")?.name ?? "ce gymnase";
    return `Match ${teamName(teams, conflict.fixture.teamId)} du ${frDateWeekdayNoYear(conflict.fixture.matchDate)} — posé dans ${venueName}, interdit à cette équipe. Pose libre, à surveiller.`;
  }
  if ("COMPETITION_INCOMPLETE" === conflict.type && undefined !== conflict.teamId) {
    const name = `${conflict.competitionName ?? "?"} (${teamName(teams, conflict.teamId)})`;
    const n = conflict.imported ?? 0;
    const twoAdv = conflict.expected ?? 0;
    const adv = Math.floor(twoAdv / 2); // adversaires réels (aller simple) ; expected = aller-retour
    if ("OVER" === conflict.reason) {
      return `${name} — ${n} matchs pour une poule de ${adv} adversaire${adv > 1 ? "s" : ""} : appariement ou rattachement à vérifier`;
    }
    if ("INCOHERENT" === conflict.reason) {
      return `${name} — ${n} matchs : ni aller simple (${adv}) ni aller-retour (${twoAdv}), et l'échéance de saisie est passée — à vérifier`;
    }
    return `${name} — ${n}/${twoAdv} journées attendues : la phase n'est pas encore entièrement sortie`;
  }
  if ("AWAY_NO_FOOTPRINT" === conflict.type && conflict.fixture) {
    return `${teamName(teams, conflict.fixture.teamId)} · ${frDateWeekdayNoYear(conflict.fixture.matchDate)} — invisible du radar, déclarez une habitude`;
  }
  if ("FRIENDLY_ON_MATCH_SLOT" === conflict.type && conflict.fixture) {
    const reasons = conflict.reasons ?? [];
    const bits: string[] = [];
    if (reasons.includes("MATCH_SLOT_WINDOW")) {
      bits.push("créneau d'accès match");
    }
    if (reasons.includes("MATCH_WEEKEND")) {
      bits.push("week-end de match");
    }
    const why = bits.length > 0 ? ` (${bits.join(", ")})` : "";
    return `Amical ${teamName(teams, conflict.fixture.teamId)} du ${frDateWeekdayNoYear(conflict.fixture.matchDate)}${why} — placement libre, à surveiller`;
  }
  if ("TEAM_LEVEL_MISSING" === conflict.type && undefined !== conflict.teamId) {
    return MATCHES_TEXTS.teamLevelMissingSummary(teamName(teams, conflict.teamId));
  }
  return "Conflit";
}

/** « heure estimée » when a side's window borrows the team's habit (P1-4 PR C). */
function estimatedTag(conflict: ConflictCore): boolean {
  return true === conflict.fixture?.estimatedKickoff || true === conflict.left?.estimatedKickoff || true === conflict.right?.estimatedKickoff;
}

/** Qui tient quoi sur une ligne tenue : le côté et le tenant viennent du serveur, ceci ne fait que les nommer. */
function heldTag(line: HeldConflict, teams: Map<string, Team>, coaches: Map<string, Coach>): string {
  const coach = coachShortName(coaches.get(line.heldBy));
  if ("training" === line.heldSide) {
    const team = teamName(teams, line.training?.teamId ?? "");
    return null === line.heldByTeamId ? MATCHES_TEXTS.heldSessionTag(team, coach) : MATCHES_TEXTS.heldGroupSessionTag(team, coach, teamName(teams, line.heldByTeamId));
  }
  const side = "left" === line.heldSide ? line.left : "right" === line.heldSide ? line.right : line.fixture;
  return MATCHES_TEXTS.heldMatchTag(teamName(teams, side?.teamId ?? ""), coach);
}

/** L'icône de lieu par côté (domicile/extérieur/entraînement) — TABLE, pas un décideur. */
const KIND_ICON: Record<ConflictSideKind, typeof Home> = {
  home: Home,
  away: Bus,
  training: Dumbbell,
};

/** La pastille « estimé » collée à l'heure du coup d'envoi emprunté à une habitude. */
function EstimatedPill(): ReactNode {
  return (
    <StatusPill variant="neutral" className="px-1.5 py-0" icon={<Clock className="size-3" aria-hidden="true" />}>
      {MATCHES_TEXTS.estimated}
    </StatusPill>
  );
}

/** La cellule d'un créneau : l'heure `tabular-nums`, ou « — » muet quand le créneau est absent. */
function TimeCell({ value, emphasis, children }: { value?: string; emphasis?: boolean; children?: ReactNode }) {
  const has = undefined !== value && "" !== value;
  return (
    <TableCell className={cn("whitespace-nowrap px-1.5 py-0.5 align-top tabular-nums", true === emphasis ? "font-semibold" : undefined)}>
      {true === emphasis ? (
        <span className="flex flex-wrap items-center gap-x-1 gap-y-0.5">
          {has ? <span className="text-foreground">{value}</span> : <span className="text-muted-foreground">—</span>}
          {children}
        </span>
      ) : has ? (
        <span className="text-foreground">{value}</span>
      ) : (
        <span className="text-muted-foreground">—</span>
      )}
    </TableCell>
  );
}

/**
 * Une ligne de côté = une ligne de tableau : `<th scope="row">` l'identité (équipe + rôle,
 * lieu · adversaire, « · trajet inconnu » le cas échéant), puis 4 cellules horaires à créneaux
 * FIXES — le coup d'envoi toujours colonne 2, pour que les heures s'alignent d'un côté à l'autre.
 */
function ConflictSideRow({ side }: { side: ConflictSideLine }) {
  const Icon = KIND_ICON[side.kind];
  return (
    <TableRow>
      <th scope="row" className="w-full px-1.5 py-0.5 text-left align-top font-normal">
        <span className="block">
          {true === side.isCtc ? <CtcMark partner={side.ctcPartner} /> : null}
          <span className="font-medium text-foreground">{side.teamName}</span>
          {undefined !== side.roleWord ? <span className="text-muted-foreground"> {side.roleWord}</span> : null}
        </span>
        {/* Ligne 2 : lieu · adversaire (jamais tronqué), puis « trajet inconnu » le cas échéant. */}
        <span className="flex min-w-0 flex-wrap items-center gap-x-1">
          <span className="flex items-center gap-1 whitespace-nowrap">
            <Icon className="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
            <span className="text-foreground">{side.place}</span>
          </span>
          {undefined !== side.opponent ? (
            <span className="min-w-0 text-foreground break-words">
              <span aria-hidden="true">· </span>
              {side.opponent}
            </span>
          ) : null}
          {true === side.travelUnknown ? (
            <span className="whitespace-nowrap text-muted-foreground">
              <span aria-hidden="true"> · </span>trajet inconnu
            </span>
          ) : null}
        </span>
      </th>
      <TimeCell value={side.times.departure} />
      <TimeCell value={side.times.kickoff.value} emphasis>
        {side.times.kickoff.estimated ? <EstimatedPill /> : null}
      </TimeCell>
      <TimeCell value={side.times.end} />
      {/* Colonne « Durée » masquée sous @sm (container query) : place au coup d'envoi d'abord. */}
      <td className="hidden whitespace-nowrap px-1.5 py-0.5 align-top tabular-nums @sm:table-cell">
        {undefined !== side.times.duration && "" !== side.times.duration ? <span className="text-foreground">{side.times.duration}</span> : <span className="text-muted-foreground">—</span>}
      </td>
    </TableRow>
  );
}

/**
 * Le DÉTAIL par côté d'un conflit de personne : un TABLEAU à créneaux fixes (le coup d'envoi
 * toujours colonne 2) + la ligne de chevauchement. Remplace, pour MATCH_MATCH / MATCH_TRAINING,
 * la ligne grise et la pastille globale « heure estimée » (le coup d'envoi porte sa pastille).
 * `@container` : la colonne « Durée » se replie sur la LARGEUR DU RADAR (colonne), pas du viewport.
 */
function ConflictSideDetail({ model }: { model: ConflictSideModel }) {
  const { overlap } = model;
  return (
    <div className="mt-1 @container text-xs">
      <Table variant="inline">
        <TableCaption className="sr-only">{MATCHES_TEXTS.sideDetailCaption}</TableCaption>
        <TableHeader>
          <TableRow>
            {/* Colonne d'identité SANS en-tête de colonne (un simple td) : les 4 en-têtes
                nommés correspondent aux 4 colonnes horaires. */}
            <td className="w-full px-1.5 py-0.5" />
            <TableHead className="px-1.5 py-0.5 normal-case">{MATCHES_TEXTS.departureHeader}</TableHead>
            <TableHead className="px-1.5 py-0.5 normal-case">{MATCHES_TEXTS.kickoffHeader}</TableHead>
            <TableHead className="px-1.5 py-0.5 normal-case">{MATCHES_TEXTS.endReturnHeader}</TableHead>
            <TableHead className="hidden px-1.5 py-0.5 normal-case @sm:table-cell">{MATCHES_TEXTS.durationHeader}</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {model.sides.map((side, index) => (
            <ConflictSideRow key={index} side={side} />
          ))}
        </TableBody>
      </Table>
      <OverlapPhrase overlap={overlap} />
    </div>
  );
}

/**
 * La ligne de chevauchement, partagée par le détail PERSONNE et le détail GYMNASE :
 * PAS de `text-warning` (sous AA sur fond teinté) ; la date n'est répétée que si le
 * recouvrement franchit minuit (`crossDay`).
 */
function OverlapPhrase({ overlap }: { overlap: ConflictOverlapLine }) {
  return (
    <p className="mt-1 font-medium text-foreground">
      Chevauchement <span className="sr-only">de </span>
      <span className="tabular-nums">
        {overlap.crossDay ? `${overlap.startDay} ` : null}
        {overlap.start}
      </span>
      <span aria-hidden="true"> → </span>
      <span className="sr-only"> à </span>
      <span className="tabular-nums">
        {overlap.crossDay ? `${overlap.endDay} ` : null}
        {overlap.end}
      </span>{" "}
      · <span className="font-semibold">{formatDuration(overlap.minutes)}</span>
    </p>
  );
}

/**
 * Une ligne de collision de gymnase = une ligne de tableau : `<th scope="row">` l'identité
 * (équipe + « vs adversaire »), puis Gymnase · Date · Créneau (coup d'envoi → fin). Le
 * gymnase et la date sont RÉPÉTÉS sur chaque ligne (forme imposée par le fondateur : les
 * deux rencontres sont au même gymnase, le même jour, mais chacune l'affiche).
 */
function ConflictVenueRow({ side }: { side: ConflictSideLine }) {
  return (
    <TableRow>
      {/* Identité : équipe et « vs adversaire » CÔTE À CÔTE (`flex`, une seule ligne au bureau) ;
          `flex-wrap` les empile en largeur téléphone (repli assumé). Pas de `w-full` : identité et
          Gymnase se partagent la largeur libre et se replient ; seuls Date et Créneau sont insécables
          (`whitespace-nowrap`) — un nom de gymnase de 78 caractères insécable écrasait l'identité. */}
      <th scope="row" className="px-1.5 py-0.5 text-left align-top font-normal">
        <span className="flex flex-wrap items-baseline gap-x-1.5">
          <span className="inline-flex items-baseline font-medium text-foreground">
            {true === side.isCtc ? <CtcMark partner={side.ctcPartner} /> : null}
            {side.teamName}
          </span>
          {undefined !== side.opponent ? <span className="min-w-0 text-foreground break-words">{side.opponent}</span> : null}
        </span>
      </th>
      <TableCell className="px-1.5 py-0.5 align-top">
        <span className="flex items-center gap-1">
          <MapPin className="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
          <span className="text-foreground">{side.place}</span>
        </span>
      </TableCell>
      <TableCell className="whitespace-nowrap px-1.5 py-0.5 align-top tabular-nums text-foreground">{side.date ?? "—"}</TableCell>
      <TableCell className="whitespace-nowrap px-1.5 py-0.5 align-top tabular-nums">
        {/* `inline-flex` SANS `flex-wrap` : le coup d'envoi, la flèche et la fin ne se cassent
            jamais autour de la flèche (la cellule elle-même reste `whitespace-nowrap`). */}
        <span className="inline-flex items-center gap-x-1">
          <span className="text-foreground">{undefined !== side.times.kickoff.value && "" !== side.times.kickoff.value ? side.times.kickoff.value : "—"}</span>
          {side.times.kickoff.estimated ? <EstimatedPill /> : null}
          {undefined !== side.times.end && "" !== side.times.end ? (
            <>
              <span aria-hidden="true">→</span>
              <span className="sr-only"> à </span>
              <span className="text-foreground">{side.times.end}</span>
            </>
          ) : null}
        </span>
      </TableCell>
    </TableRow>
  );
}

/**
 * Le DÉTAIL par côté d'une COLLISION DE GYMNASE : un tableau Gymnase · Date · Créneau,
 * une ligne par rencontre + le chevauchement. Remplace la ligne grise et la pastille
 * globale « heure estimée », exactement comme le détail personne (P4-207 lot N).
 */
function ConflictVenueDetail({ model }: { model: ConflictSideModel }) {
  return (
    <div className="mt-1 @container text-xs">
      <Table variant="inline">
        <TableCaption className="sr-only">{MATCHES_TEXTS.sideDetailCaption}</TableCaption>
        <TableHeader>
          <TableRow>
            {/* Colonne d'identité SANS en-tête nommé (identité et Gymnase se partagent la largeur
                libre ; Date et Créneau restent insécables) — les 3 en-têtes suivent les 3 colonnes. */}
            <td className="px-1.5 py-0.5" />
            <TableHead className="px-1.5 py-0.5 normal-case">{MATCHES_TEXTS.venueHeader}</TableHead>
            <TableHead className="px-1.5 py-0.5 normal-case">{MATCHES_TEXTS.dateHeader}</TableHead>
            <TableHead className="px-1.5 py-0.5 normal-case">{MATCHES_TEXTS.slotHeader}</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {model.sides.map((side, index) => (
            <ConflictVenueRow key={index} side={side} />
          ))}
        </TableBody>
      </Table>
      <OverlapPhrase overlap={model.overlap} />
    </div>
  );
}

const TONE_CLASSES = {
  destructive: "border-destructive/40 bg-surface-destructive",
  warning: "border-warning/30 bg-surface-warning",
  muted: "border-border bg-surface-muted",
} as const;

interface ConflictLineProps {
  conflict: Conflict | HeldConflict;
  teams: Map<string, Team>;
  coaches: Map<string, Coach>;
  /** Les gymnases — pour nommer le lieu d'un entraînement dans le détail par côté. */
  venues: Map<string, Venue>;
  tone: DiagnosticGroup["tone"];
  isNew: boolean;
  /** Slot d'action à droite (pastille/éditeur de traitement, « Voir la semaine ») — absent dans un rendu nu. */
  trailing?: ReactNode;
  /** Slot pleine largeur SOUS la ligne (P4-207 : la note de traitement). */
  below?: ReactNode;
  /** Une écriture est en cours sur ce conflit → `aria-busy` sur le `<li>` (P4-207). */
  ariaBusy?: boolean;
}

/**
 * Une ligne de conflit — le `<li>` du radar. Le slot `trailing` se pose à droite (et
 * passe SOUS la phrase à 400 px, `flex-col` → `sm:flex-row`) ; le slot `below` s'étend
 * en pleine largeur sous la ligne (la note). Sans trailing ni below, la structure et
 * le rendu sont ceux du radar d'origine.
 *
 * Familles à DÉTAIL par côté (`buildConflictSideLines`) : une LIGNE PAR CÔTÉ + une
 * ligne de chevauchement remplacent la ligne grise horaire et la pastille globale
 * « heure estimée ». Deux mises en page selon `model.kind` : PERSONNE (MATCH_MATCH /
 * MATCH_TRAINING, 4 colonnes horaires) et GYMNASE (VENUE_OVERLAP : Gymnase · Date ·
 * Créneau). Les autres familles gardent leur rendu ACTUEL (ligne grise + pastille).
 */
export function ConflictLine({ conflict, teams, coaches, venues, tone, isNew, trailing, below, ariaBusy }: ConflictLineProps) {
  // P4-311 — la personne en double est `conflict.coachId` (même coach des deux côtés) :
  // son genre accorde « joueur·euse » dans le titre, le résumé et le détail par côté.
  const coachGender: CoachGender = undefined !== conflict.coachId ? (coaches.get(conflict.coachId)?.gender ?? "UNSPECIFIED") : "UNSPECIFIED";
  const sideModel = buildConflictSideLines(conflict, teams, venues, coachGender);
  const content = (
    // min-w-0 flex-1 : la colonne texte rétrécit et rend la place au trailing shrink-0
    // (décision fondateur 2026-09-17 — les actions empilées gardent leur largeur propre).
    <div className="min-w-0 flex-1">
      <p className="flex flex-wrap items-center gap-1.5 font-medium">
        {conflictTitle(conflict, coaches)}
        {isNew ? (
          <StatusPill variant="accent" className="border-accent/30 px-1.5 text-[0.65rem] uppercase tracking-wide" icon={<Sparkles className="size-3 text-accent" aria-hidden="true" />}>
            {MATCHES_TEXTS.newChip}
          </StatusPill>
        ) : null}
        {/* Chantier H — un conflit de coach ADOUCI porte un TAG (icône + texte), jamais la couleur
            seule : « Un adjoint peut couvrir ». Distingue l'orange/jaune du rouge sans se fier au ton. */}
        {true === conflict.relief ? (
          <StatusPill variant="warning" className="px-1.5 text-[0.65rem]" icon={<UserCheck className="size-3" aria-hidden="true" />}>
            {MATCHES_TEXTS.coachReliefTag}
          </StatusPill>
        ) : null}
        {"heldBy" in conflict ? (
          <StatusPill variant="neutral" className="px-1.5 text-[0.65rem]" icon={<UserCheck className="size-3" aria-hidden="true" />}>
            {heldTag(conflict, teams, coaches)}
          </StatusPill>
        ) : null}
      </p>
      <p className="text-muted-foreground">
        {conflictSummary(conflict, teams, venues, coachGender)}
        {/* La pastille GLOBALE « heure estimée » disparaît pour les familles à détail par côté. */}
        {null === sideModel && estimatedTag(conflict) ? <span className="ml-1 rounded bg-muted px-1 text-xs uppercase tracking-wide">{MATCHES_TEXTS.estimatedTimeTag}</span> : null}
      </p>
      {/* M11 — « Hors accès match » offre un deep-link vers l'éditeur
          d'accès du GYMNASE touché, ligne d'ouverture préremplie (état dans l'URL, partageable). */}
      {"ACCESS_WINDOW_LOST" === conflict.type && undefined !== conflict.venueId ? (
        <Button variant="outline" size="sm" className="mt-1.5" asChild>
          <Link to={`/matchs/configuration?acces=${conflict.venueId}&date=${conflict.fixture?.matchDate ?? ""}&debut=${conflict.fixture?.kickoffTime ?? ""}`}>
            <Settings2 className="size-4" aria-hidden="true" />
            {MATCHES_TEXTS.accessWindowLostOpenLink}
          </Link>
        </Button>
      ) : null}
      {null !== sideModel ? (
        "venue" === sideModel.kind ? (
          <ConflictVenueDetail model={sideModel} />
        ) : (
          <ConflictSideDetail model={sideModel} />
        )
      ) : undefined !== conflict.start && undefined !== conflict.end ? (
        <p className="text-xs text-muted-foreground">
          {whenLabel(conflict.start)} → {whenLabel(conflict.end)}
        </p>
      ) : null}
    </div>
  );

  const topRow =
    undefined !== trailing ? (
      <div className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        {content}
        <div className="shrink-0 self-start">{trailing}</div>
      </div>
    ) : (
      content
    );

  return (
    <li aria-busy={true === ariaBusy || undefined} className={cn("rounded-md border px-3 py-2 text-sm", TONE_CLASSES[tone], undefined !== trailing || undefined !== below ? "flex flex-col gap-2" : undefined)}>
      {topRow}
      {undefined !== below ? <div>{below}</div> : null}
    </li>
  );
}

interface ConflictSeverityGroupsProps {
  conflicts: Conflict[];
  teams: Map<string, Team>;
  coaches: Map<string, Coach>;
  /** Les gymnases — pour nommer le lieu d'un entraînement dans le détail par côté. */
  venues: Map<string, Venue>;
  /** RMM-3 — empreintes des conflits NOUVEAUX (chip « Nouveau », ornement pur). */
  newFingerprints?: ReadonlySet<string>;
  /**
   * P4-207 — rendu d'un conflit délégué à l'appelant (radar ET onglet Conflits passent
   * un `ConflictResolutionControl`, qui compose lui-même la `ConflictLine` avec la
   * pastille/éditeur et la note). Absent = rendu nu d'une `ConflictLine` (usage pur).
   */
  renderConflict?: (conflict: Conflict, meta: { tone: DiagnosticGroup["tone"]; isNew: boolean }) => ReactNode;
}

/**
 * Le regroupement par gravité (1 = pire d'abord), gravités 6-7 repliées derrière un
 * compte — N angles morts se lisent en UNE ligne, pas N alertes. Maison unique
 * consommée par le `ConflictRadar` et par chaque entrée de l'onglet Conflits ; sans
 * `renderConflict`, elle rend des `ConflictLine` nues.
 */
export function ConflictSeverityGroups({ conflicts, teams, coaches, venues, newFingerprints, renderConflict }: ConflictSeverityGroupsProps) {
  const groups = groupBySeverity(conflicts);
  const [unfolded, setUnfolded] = useState<Set<string>>(new Set());

  const isNew = (conflict: Conflict): boolean => undefined !== conflict.fingerprint && true === newFingerprints?.has(conflict.fingerprint);

  return (
    <div className="flex flex-col gap-3">
      {groups.map((group) => {
        const folded = group.folded && !unfolded.has(group.key);
        return (
          <section key={group.key}>
            <h3 className="mb-1 flex items-center gap-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
              {group.folded ? (
                <button
                  type="button"
                  className="flex items-center gap-1.5"
                  aria-expanded={!folded}
                  onClick={() => {
                    const next = new Set(unfolded);
                    if (next.has(group.key)) {
                      next.delete(group.key);
                    } else {
                      next.add(group.key);
                    }
                    setUnfolded(next);
                  }}
                >
                  {folded ? <ChevronRight className="size-3" /> : <ChevronDown className="size-3" />}
                  {group.title}
                  <span className="rounded-full bg-muted px-1.5">{group.conflicts.length}</span>
                </button>
              ) : (
                <>
                  {group.title}
                  <span className="rounded-full bg-muted px-1.5">{group.conflicts.length}</span>
                </>
              )}
            </h3>
            {folded ? null : (
              <ul className="flex flex-col gap-2">
                {/* DANS un groupe de gravité : date croissante (l'ordre des groupes et des
                    entrées de pivot ne bouge pas). Décision fondateur 2026-09-17. */}
                {sortConflictsByDate(group.conflicts).map((conflict, index) => {
                  const key = conflict.fingerprint ?? `${conflict.type}-${conflict.coachId ?? conflict.unavailabilityId ?? ""}-${index}`;
                  const meta = { tone: group.tone, isNew: isNew(conflict) };
                  return undefined !== renderConflict ? (
                    <Fragment key={key}>{renderConflict(conflict, meta)}</Fragment>
                  ) : (
                    <ConflictLine key={key} conflict={conflict} teams={teams} coaches={coaches} venues={venues} tone={meta.tone} isNew={meta.isNew} />
                  );
                })}
              </ul>
            )}
          </section>
        );
      })}
    </div>
  );
}
