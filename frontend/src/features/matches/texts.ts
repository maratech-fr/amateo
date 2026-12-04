/**
 * Textes centralisés des matchs — fondation PR7 (vague 1), écran ConflictLine ; étendu lot 5 PR B
 * aux écrans Adversaires (`OpponentsPage`) et Engagements FFBB (`FfbbEngagementsDialog`).
 * Clé par intention ; valeur = copie byte-identique du libellé rendu. Interpolation = fonction
 * typée. JAMAIS en valeur : jour (→ shared/lib/days), heure/durée (→ time/duration),
 * marque (→ product), identifiant interne (noms d'équipe/gymnase/adversaire restent des données).
 */

import { PRODUCT_NAME } from "@/shared/lib/product";

// Le libellé de la bascule d'alignement — partagé par la pastille ET l'annonce de la région live.
const LEVEL_WILL_ALIGN = "Sera aligné à la confirmation";

// Parenthèse des toasts de masse : au plus 3 noms, puis « et N autre(s) » pour le reste du total
// (noms inconnus compris) ; sans aucun nom, pas de parenthèse.
function boundedNames(names: string[], total: number): string {
  const shown = names.slice(0, 3);
  if (0 === shown.length) {
    return "";
  }
  const rest = total - shown.length;
  const more = rest > 0 ? ` et ${rest} autre${rest > 1 ? "s" : ""}` : "";
  return ` (${shown.join(", ")}${more})`;
}

export const MATCHES_TEXTS = {
  venueOverlapTitle: "Deux matchs sur le même créneau",
  calendarToCheckTitle: "Calendrier à vérifier",
  calendarIncoherentTitle: "Calendrier incohérent",
  calendarIncompleteTitle: "Calendrier incomplet",
  accessWindowLostTitle: "Hors accès match",
  clubRuleViolationTitle: "Hors règle du club",
  leagueWindowViolationTitle: "Hors fenêtre autorisée par la ligue",
  teamVenueForbiddenTitle: "Gymnase interdit à l'équipe",
  awayNoFootprintTitle: "Extérieur sans heure ni habitude",
  friendlyOnMatchSlotTitle: "Amical sur un créneau de match",
  /** Lot 7, PR 4b — la règle des coupes : les heures viennent de `CUP_KICKOFF_MIN`/`CUP_KICKOFF_MAX`, les jours de `days.ts`. */
  cupKickoffOutOfHoursTitle: "Coupe hors horaires",
  cupKickoffOutOfHoursSummary: (team: string, date: string, kickoff: string, min: string, max: string) => `Match ${team} du ${date} à ${kickoff} : une coupe se joue entre ${min} et ${max}. Pose libre, à surveiller.`,
  panelCupWeekend: (saturday: string, sunday: string, min: string, max: string) => `Coupe : ${saturday} ou ${sunday} au choix, coup d'envoi entre ${min} et ${max}.`,
  panelCupWeekday: (min: string, max: string) => `Coupe : date imposée, coup d'envoi entre ${min} et ${max}.`,
  panelCupOut: (min: string, max: string) => `Coupe : coup d'envoi hors ${min}–${max}.`,
  /** Formulaire de match : la compétition d'office des amicaux, première option du sélecteur. */
  friendlyCompetitionOption: "Amicaux",
  fixtureCompetitionLabel: "Compétition",
  competitionsLoadError: "Les compétitions n'ont pas pu être chargées — la création d'un match est momentanément indisponible.",
  teamLevelMissingTitle: "Niveau non renseigné",
  newChip: "Nouveau",
  homeSide: "domicile",
  estimated: "estimé",
  estimatedTimeTag: "heure estimée",
  sideDetailCaption: "Détail par équipe",
  departureHeader: "Départ",
  kickoffHeader: "Coup d'envoi",
  endReturnHeader: "Fin / retour",
  durationHeader: "Durée",
  venueHeader: "Gymnase",
  dateHeader: "Date",
  slotHeader: "Créneau",
  versus: (opponent: string) => `vs ${opponent}`,
  awayAt: (city: string) => `extérieur à ${city}`,
  matchVsTrainingSummary: (match: string, training: string) => `Match ${match} × entraînement ${training}`,
  teamLevelMissingSummary: (team: string) => `${team} — ses matchs sont placés sans les créneaux de sa ligue`,
  coachUnavailableSummary: (team: string, moment: string) => `Indisponible pour le match de ${team}, ${moment}`,
  // M11 + M6 (retours Nico, BCCL 2026-10-27) : nomme l'équipe, la date (avec son jour) et le gymnase.
  accessWindowLostPhrase: (team: string, date: string, venue: string, windows: string) =>
    `${team} — match du ${date} placé hors des accès match de ${venue} (${windows}). Déplacez le match ou ajustez l'accès.`,
  // Un match encore à placer n'est pas « placé » : son gymnase et son heure sont seulement proposés.
  accessWindowLostProposedPhrase: (team: string, date: string, venue: string, windows: string) =>
    `${team} — match du ${date} proposé hors des accès match de ${venue} (${windows}). Choisissez un autre gymnase ou ouvrez-le ce jour-là.`,
  accessWindowLostOpenLink: "Ouvrir ce gymnase ce jour-là",
  accessWindowOpeningLine: (date: string, range: string) => `le ${date} ${range}`,
  accessWindowHolidayLine: (range: string) => `jours fériés ${range}`,
  venueTrainingOverlapTitle: "Entraînement dans le gymnase",
  venueTrainingOverlapSummary: (venue: string, date: string, match: string, training: string) => `${venue} · ${date} · match ${match} · entraînement ${training}`,
  venueUnavailableConflictTitle: (label: string | null | undefined) => `Gymnase indisponible${null != label && "" !== label ? ` (${label})` : ""}`,

  // ── Onglet Adversaires (OpponentsPage) ─────────────────────────────────────────────────────
  opponentsTitle: "Adversaires",
  opponentsIntro: "Le gymnase de chaque adversaire et le trajet depuis le siège du club — appariez une salle, corrigez, recalculez.",
  opponentsUpdating: "Mise à jour…",
  opponentsUpdate: "Mettre à jour les adversaires",
  travelComputing: "Calcul des trajets en cours…",
  travelComputed: "Trajets calculés.",
  travelComputedWithFailuresPrefix: "Trajets calculés — ",
  travelUnavailableCount: (n: number) => `${n} indisponibles`,
  travelProgress: (done: number, total: number) => `${done} / ${total} trajets calculés`,
  seatNotLocated: "Trajets indisponibles : l'adresse du siège du club n'est pas localisée.",
  fillSeat: "Renseigner le siège",
  travelFailuresBanner: (n: number) => `${n} trajet${n > 1 ? "s" : ""} n'${n > 1 ? "ont" : "a"} pas pu être calculé${n > 1 ? "s" : ""} — ces matchs n'entrent pas dans le radar.`,
  // M14 (retours Nico, BCCL 2026-10-27) — le bandeau distingue le budget worker épuisé (une relance
  // reprend) de l'introuvable (IGN muet / gymnase mal géolocalisé — une relance seule n'y change rien).
  travelFailuresByReason: (awaitingRetry: number, unroutable: number) => {
    const parts: string[] = [];
    if (awaitingRetry > 0) {
      parts.push(`${awaitingRetry} en attente de relance`);
    }
    if (unroutable > 0) {
      parts.push(`${unroutable} introuvable${unroutable > 1 ? "s" : ""}`);
    }
    return `Trajets non calculés : ${parts.join(", ")} — ces matchs n'entrent pas dans le radar.`;
  },
  // Les gymnases concernés, nommés (le gestionnaire sait lesquels corriger) — plafonnés pour rester lisibles.
  travelFailureVenues: (names: string[]) => {
    const shown = names.slice(0, 10);
    const overflow = names.length - shown.length;
    return `Gymnases : ${shown.join(", ")}${overflow > 0 ? ` + ${overflow} autre${overflow > 1 ? "s" : ""}` : ""}.`;
  },
  retryMissing: "Réessayer les manquants",
  // D7 (retours Nico, BCCL 2026-10-27, précisé fondateur) — au-delà de 60, un run calcule un POOL
  // de 60 trajets non calculés et laisse le reste « en attente de relance » ; cette invite (rendue
  // SEULEMENT s'il reste des paires en attente) dit qu'une relance reprendra le pool suivant.
  travelRelaunchToContinue: "Il reste des trajets à calculer — relancez pour continuer.",
  noAwayThisSeason: "Aucun match à l'extérieur cette saison.",
  searchOpponentOrVenue: "Rechercher un club ou un gymnase",
  filterOpponents: "Filtrer les adversaires",
  opponentFilterNoVenue: "Sans gymnase",
  opponentFilterToPair: "À apparier",
  opponentFilterTravelUnavailable: "Trajet indisponible",
  opponentFilterAll: "Tous",
  unitClubs: "clubs",
  unitVenues: "salles",
  segmentAriaLabel: (label: string, count: number, unit: string) => `${label} — ${count} ${unit}`,
  noSearchResult: (query: string) => `Aucun adversaire pour « ${query} ».`,
  columnLogo: "Logo",
  columnTravel: "Trajet",
  columnFixtures: "Rencontres",
  columnActions: "Actions",
  clubsWithoutGymHint: (n: number) => `${n} club${n > 1 ? "s" : ""} adverse${n > 1 ? "s" : ""} sans gymnase — leurs rencontres n'entrent pas dans le radar.`,
  noVenueKnown: "Aucun gymnase connu",
  addVenue: "Ajouter un gymnase",
  editVenue: "Modifier le gymnase",
  mergeInto: (label: string) => `Fusionner dans « ${label} »`,
  removeVenue: "Retirer ce gymnase",
  travelInProgress: "en cours…",
  travelUnavailable: "indisponible",
  toPair: "à apparier",
  pair: "Apparier",
  venueActionsMenu: (venueLabel: string, clubName: string) => `Actions pour ${venueLabel} — ${clubName}`,
  venueLabelQuoted: (label: string) => `« ${label} »`,
  fixtureCount: (n: number) => `${n} rencontre${n > 1 ? "s" : ""}`,
  venueSubline: (n: number, minutes: number | null, approximated: boolean) => `${n} rencontre${n > 1 ? "s" : ""}${null !== minutes ? ` · ${approximated ? "~" : ""}${minutes} min` : ""}`,
  removeVenueTitle: (venueLabel: string, clubName: string) => `Retirer « ${venueLabel} » de ${clubName} ?`,
  removeConfirm: "Retirer",
  venueRemoved: "Gymnase retiré.",
  mergeVenueTitle: (sourceLabel: string, targetLabel: string) => `Fusionner « ${sourceLabel} » dans « ${targetLabel} » ?`,
  mergeConfirm: "Fusionner",
  mergeSuccess: (targetLabel: string, count: number) => `Fusionné — « ${targetLabel} » porte ${count} rencontre${count > 1 ? "s" : ""}.`,
  removeDescNoFallback: (clubName: string, count: number) => `${clubName} n'aura plus aucun gymnase connu. Ses ${count} rencontre${count > 1 ? "s" : ""} sortiront du radar de conflits et n'auront plus de trajet estimé.`,
  removeDescNoFixtures: "Aucune rencontre n'est rattachée à ce gymnase.",
  removeDescFallback: (count: number, fallback: string) => `${count} rencontre${count > 1 ? "s" : ""} retomberont sur « ${fallback} », le gymnase le plus fréquent de ce club ; leur trajet deviendra approché. Le catalogue fédéral n'est pas modifié.`,
  mergeDesc: (sourceCount: number, sourceLabel: string, targetLabel: string, resulting: number) => `Les ${sourceCount} rencontre${sourceCount > 1 ? "s" : ""} de « ${sourceLabel} » rejoindront « ${targetLabel} », qui en portera ${resulting}. Le libellé « ${sourceLabel} » restera reconnu à l'import.`,

  // ── Modale Engagements FFBB (FfbbEngagementsDialog) ────────────────────────────────────────
  ffbbDialogTitle: "Engagements FFBB",
  ffbbClose: "Fermer",
  ffbbSaving: "Enregistrement…",
  ffbbConfirm: (n: number) => `Confirmer ${n} appariement${n > 1 ? "s" : ""}`,
  ffbbIntroLead: "Les équipes engagées telles que la ligue les connaît — rattachez chacune à votre équipe puis confirmez en bloc. À chaque nouvelle phase, ré-ouvrez : tout est pré-rempli.",
  ffbbIntroFbiSuggestion: "Les rattachements marqués proviennent de votre dernier import FBI. ",
  ffbbIntroLeagueData: "Données de la ligue — un écart se corrige auprès d'elle.",
  ffbbUnavailable: "FFBB indisponible — réessayez plus tard.",
  ffbbNoEngagement: "Aucun engagement trouvé pour cette saison (les poules sortent généralement après le 20 juillet).",
  ffbbAttachedCount: (attached: number, total: number) => `${attached} rattachée${attached > 1 ? "s" : ""} sur ${total}`,
  ffbbTeamForCompetition: (competition: string) => `Équipe pour ${competition}`,
  ffbbNotPaired: "Non rattachée",
  ffbbSuggestedFromImport: "suggéré depuis l'import FBI",
  levelWillAlignOnConfirm: LEVEL_WILL_ALIGN,
  levelAlignLiveAnnounce: (n: number) => `${n} alignement${n > 1 ? "s" : ""} de niveau en attente. ${LEVEL_WILL_ALIGN}.`,
  levelMissing: "Niveau non renseigné",
  levelOnFile: (label: string) => `Fiche : ${label}`,
  levelFillAction: (label: string) => `Renseigner : ${label}`,
  levelAlignAction: (label: string) => `Aligner sur ${label}`,
  cancel: "Annuler",

  // ── Modale Import FBI (ImportFbiDialog) — chantier A PR 2 ───────────────────────────────────
  importFbiModalLabel: "Importer FBI",
  importFbiTitle: "Importer un export FBI",
  importFbiClose: "Fermer",
  importFbiImport: "Importer",
  importFbiImportAnyway: "Importer quand même",
  importFbiIntro: "L’export FBI global du club (« Saisie des résultats », .xlsx). Chaque division se relie une seule fois à l’une de vos équipes ; les matchs connus sont mis à jour, jamais dupliqués.",
  importFbiFileLabel: "Fichier FBI (.xlsx)",
  importFbiFileAria: "Fichier FBI",
  importFbiAnalyzing: "Analyse du fichier…",
  importFbiReadError: "Le fichier n'a pas pu être lu — est-il ouvert dans un autre logiciel ?",
  importFbiAnalysisSummary: (rows: number, divisions: number, exempted: number) =>
    `${rows} rencontre${rows > 1 ? "s" : ""} · ${divisions} division${divisions > 1 ? "s" : ""}${exempted > 0 ? ` · ${exempted} exempt${exempted > 1 ? "s" : ""}` : ""}`,
  importFbiFamiliesAria: "Divisions et salles à domicile",
  importFbiSuggestedByFfbb: "proposé par la FFBB",
  importFbiTeamFor: (division: string) => `Équipe pour ${division}`,
  importFbiAssociateTo: "Associer à…",
  importFbiRowMatchCount: (n: number) => `${n} match${n > 1 ? "s" : ""}`,
  importFbiPouleCheckAria: "Vérification des poules",
  importFbiOutOfPoule: (division: string, opponents: string) => `${division} : hors poule — ${opponents}`,
  importFbiAnalysisErrorsAria: "Erreurs d'analyse",
  importFbiReportSummary: (created: number, updated: number, unchanged: number, exempted: number) =>
    `${created} créé${created > 1 ? "s" : ""} · ${updated} mis à jour · ${unchanged} inchangé${unchanged > 1 ? "s" : ""}${exempted > 0 ? ` · ${exempted} exempt${exempted > 1 ? "s" : ""}` : ""}`,
  importFbiRestored: (n: number) =>
    `${n} rencontre${n > 1 ? "s" : ""} rétablie${n > 1 ? "s" : ""} d'après FBI : l'adversaire de l'application ne correspondait pas.`,
  importFbiWarningsAria: "Avertissements de l'import",
  importFbiCompleteness: (name: string, imported: number, expected: number) => `${name} : ${imported}/${expected} journées — fichier partiel ou phase pas encore sortie.`,
  importFbiUnmapped: (list: string) => `Non associées : ${list}`,
  importFbiReportErrorsAria: "Erreurs de l'import",
  importFbiDeviations: (n: number) => `${n} écart${n > 1 ? "s" : ""} consigné${n > 1 ? "s" : ""} dans Importer — à traiter dans la file.`,
  importFbiOpenQueue: "Ouvrir la file",
  importFbiUnmappedTitle: "Des divisions restent sans équipe",
  importFbiUnmappedConfirm: (list: string) => `Les rencontres de ${list} ne seront pas importées — elles resteront à associer au prochain dépôt. Importer quand même ?`,
  // Section « Salles à domicile » : chaque salle à domicile → un gymnase, ou terrain neutre.
  importFbiVenuesTab: (paired: number, total: number) => `Salles (${paired}/${total})`,
  importFbiVenuesIntro: "Chaque salle à domicile se relie à un gymnase du club — ou se déclare « terrain neutre » si vous ne jouez pas chez vous.",
  importFbiVenueFor: (label: string) => `Gymnase pour ${label}`,
  importFbiHomesWithoutVenueFor: (division: string) => `Gymnase pour les domiciles sans salle de ${division}`,
  importFbiChooseVenue: "Associer à un gymnase…",
  importFbiNeutralGround: "Terrain neutre (pas chez nous)",
  importFbiHomesWithoutVenueCount: (n: number) => `${n} domicile${n > 1 ? "s" : ""} sans salle`,
  importFbiVenueMissingReason: "Associez un gymnase à chaque salle à domicile dans l'onglet Salles (ou déclarez-la « terrain neutre ») pour pouvoir importer.",
  importFbiVenuesRemaining: (n: number) => `${n} salle${n > 1 ? "s" : ""} encore sans gymnase — voir l'onglet Salles.`,
  // ── MatchesLayout (en-tête + navigation du module, migré P4-356) ──────────────────────────────
  pageTitle: "Matchs",
  pageTitleWithImport: (date: string) => `Matchs - (Dernier import FBI ${date})`,
  // ── ModuleVisitBanner (bandeau « depuis votre dernière visite ») ──────────────────────────────
  sinceLastVisit: "Depuis votre dernière visite :",
  // ── ConflictsPage — les conflits nouveaux depuis la dernière visite (`?nouveaux=1`) ───────────
  newConflictsGroupLabel: "Nouveautés",
  newConflictsChip: "Nouveaux",
  noNewConflicts: "Aucun nouveau conflit.",
  noNewConflictsHint: "Les nouveautés sont comptées depuis votre dernière visite ; après 30 minutes d'absence, le décompte repart de zéro.",
  showAllConflicts: "Voir tous les conflits",
  screenContext: (tab: string) => `Matchs · ${tab}`,
  lockedTitle: "Matchs verrouillés",
  lockedHint: "Validez d'abord votre planning de saison (accueil → Ouvrir) pour débloquer les matchs.",
  navAriaLabel: "Espaces matchs",
  tabConflicts: "Conflits",
  tabConflictsBadge: (n: number) => `Conflits · ${n}`,
  tabCalendar: "Calendrier",
  tabImport: "Importer",
  tabImportBadge: (n: number) => `Importer · ${n}`,
  tabConfiguration: "Configuration",
  tabOpponents: "Adversaires",
  tabTypicalWeek: "Semaine type",
  tabConstraints: "Contraintes",
  // Chantier H — écran MATCHS : l'indisponibilité d'un coach SEULEMENT adjoint ne bloque jamais un
  // MATCH (le mot juste sur cet écran), elle pèse seulement un peu au placement.
  adjointNeverBlocksMatch: "l'indisponibilité d'un adjoint ne bloque jamais un match — elle pèse peu au placement",
  // Chantier H — le tag d'un conflit de coach ADOUCI : un adjoint disponible peut tenir ce côté.
  // Rendu avec une icône (jamais la couleur seule, a11y).
  coachReliefTag: "Un adjoint peut couvrir",
  // Les lignes qu'un autre coach tient ce jour-là : rien à traiter, section à part sur l'écran Conflits.
  heldSectionTitle: (count: number) => `Un autre coach tient · ${count}`,
  heldSectionHint: "Quelqu'un tient chaque séance ou match listé ici ce jour-là : rien à traiter, le coach affiché sur le planning ne change pas.",
  heldSessionTag: (team: string, coach: string) => `Séance ${team} tenue par ${coach}`,
  heldGroupSessionTag: (team: string, coach: string, holderTeam: string) => `Séance commune ${team} tenue par ${coach} (${holderTeam})`,
  heldMatchTag: (team: string, coach: string) => `Match ${team} tenu par ${coach}`,

  // ── Lisibilité BCCL (PR1, 2026-10-27) — écrans migrés dans le même lot (la migration ne recule jamais) ──
  // WeekendGridLegend
  legendHabit: "Habitude — fenêtre protégée",
  legendTravel: "Trajet aller-retour — depuis/vers le siège du club",
  // LeagueValidation (rattrapage « déjà dans FBI »)
  leagueTreatInQueue: "Traiter dans la file",
  entryDeadlinesLink: "Échéances de saisie",
  entryDeadlinesPrompt: "Des échéances de saisie à renseigner ? Complétez-les pour ne rien manquer.",
  // ReviewQueue (file d'import = acquittement)
  reviewShowTreated: "Afficher les traitées",
  reviewHideAway: "Masquer les extérieurs",
  reviewNothingToTreatTitle: "Rien à traiter",
  reviewNothingToTreatDescription: "Toutes les rencontres importées sont à jour. Déposez un export FBI ou vérifiez via le Canal FFBB pour en apporter de nouvelles.",
  // État vide quand les extérieurs masqués ont encore des changements à marquer comme vus.
  reviewNothingToTreatAwayHiddenTitle: "Des changements à marquer comme vus",
  reviewNothingToTreatAwayHiddenDescription: "Les matchs à l'extérieur, masqués ici, ont des changements à marquer comme vus. Affichez-les, ou marquez-les tous d'un clic.",
  reviewHelp: "L'import a déjà mis à jour vos matchs. Marquez-les comme vus pour vider la liste ; les écarts, eux, demandent votre arbitrage.",
  reviewHelpMember: "L'import a déjà mis à jour vos matchs. Les gestionnaires du club vident cette liste et tranchent les écarts.",
  reviewMarkAllSeen: "Tout marquer comme vu",
  reviewMarkAwaySeen: "Tout marquer comme vu — extérieurs",
  reviewMarkAwaySeenDisabled: "Aucune rencontre à l'extérieur à marquer comme vue.",
  // Toast du geste « extérieurs » : chaque nombre s'accorde ; les laissées de côté sont nommées
  // « équipe date », au plus 3, le reste compté (une rencontre absente de la liste chargée n'a pas
  // de nom : elle est comptée, jamais nommée vide).
  reviewAwaySeenToast: (n: number, skipped: { team: string; date: string }[]): string => {
    if (0 === skipped.length) {
      if (0 === n) {
        return "Aucune rencontre à l'extérieur à marquer comme vue.";
      }
      return n > 1 ? `${n} rencontres à l'extérieur marquées comme vues.` : `${n} rencontre à l'extérieur marquée comme vue.`;
    }
    const seen = 0 === n ? "Aucune rencontre à l'extérieur marquée comme vue" : n > 1 ? `${n} rencontres à l'extérieur marquées comme vues` : `${n} rencontre à l'extérieur marquée comme vue`;
    const m = skipped.length;
    const names = skipped.map((s) => [s.team, s.date].filter((part) => "" !== part).join(" ")).filter((label) => "" !== label);
    const listed = boundedNames(names, m);
    return 1 === m ? `${seen} ; 1 laissée de côté${listed} — tranchez son écart.` : `${seen} ; ${m} laissées de côté${listed} — tranchez leurs écarts une par une.`;
  },
  // Toast du geste « équipe » : les rencontres à écart laissées de côté, nommées par leur date
  // (au plus 3, le reste compté).
  reviewSkippedToast: (team: string, n: number, dates: string[]): string => {
    const listed = boundedNames(dates, n);
    return n > 1
      ? `${team} : ${n} rencontres à écart laissées de côté${listed} — tranchez leurs écarts une par une.`
      : `${team} : ${n} rencontre à écart laissée de côté${listed} — tranchez son écart.`;
  },
  // ReviewQueueRow
  rowKickoffNotPublished: "heure non publiée",
  rowNeutralGround: "Terrain neutre",
  rowAmateoColumn: "Amateo",
  rowKeepAmateo: "Garder Amateo",
  rowChooseVenue: "Choisir un gymnase",
  rowAttach: "Rattacher",
  rowConfirm: "Confirmer",
  rowCancel: "Annuler",
  // ConflictsPage / ConflictRadar
  conflictsImportMissingTitle: "Importer les matchs manquants",
  noSeasonConflictsTitle: "Aucun conflit sur la saison",
  noSeasonConflictsDescription: "Tous les matchs placés respectent les gymnases, les coachs et les fenêtres ligue.",
  homeFilterGroupLabel: "Conflits à afficher",
  groupByLabel: "Regrouper par",
  familiesGroupLabel: "Familles",
  treatmentGroupLabel: "Traitement",
  radarToTreatSr: "à traiter",
  // MatchWindowsEditor (accès match d'un gymnase) — PR2 « jours fériés » (8ᵉ ligne)
  matchWindowsLoadError: "Les fenêtres d’accès match n’ont pas pu être chargées.",
  matchWindowsEmpty: "Aucun accès habituel : ce gymnase n'accueille des matchs que sur ses ouvertures exceptionnelles.",
  matchWindowDayLabel: "Jour",
  matchWindowStartLabel: "Début",
  matchWindowEndLabel: "Fin",
  matchWindowDayFieldName: "Jour de la fenêtre match",
  matchWindowStartFieldName: "Début de la fenêtre match",
  matchWindowEndFieldName: "Fin de la fenêtre match",
  matchWindowHolidayOption: "Jours fériés",
  matchWindowAdd: "Ajouter la fenêtre match",
  matchWindowRangeInvalid: "La fenêtre doit finir après son début, le même jour.",
  matchWindowDelete: (what: string) => `Supprimer la fenêtre ${what}`,
  matchWindowDeleteTitle: "Supprimer cette fenêtre d’accès match ?",
  matchWindowDeleteDescription: (what: string) => `La fenêtre ${what} sera retirée de ce gymnase.`,
  matchWindowDeleteConfirm: "Supprimer",
  // Ouverture datée d'un gymnase : éditeur.
  openingSectionTitle: "Ouvertures exceptionnelles",
  openingSectionHelp:
    "Pour un jour précis seulement. Ce jour-là, le gymnase accueille des matchs en plus de ses accès habituels. Les fenêtres de la ligue, les règles du club, les fermetures et les entraînements ne changent pas.",
  openingsEmpty: "Aucune ouverture exceptionnelle.",
  openingDateLabel: "Date",
  openingStartLabel: "Début",
  openingEndLabel: "Fin",
  openingLabelLabel: "Motif (facultatif)",
  openingLabelPlaceholder: "Coupe, tournoi…",
  openingAdd: "Ajouter l'ouverture",
  openingOutOfSeason: (from: string, to: string) => `Cette date est hors de la saison en cours (du ${from} au ${to}).`,
  openingDelete: (what: string) => `Supprimer l'ouverture du ${what}`,
  openingDeleteTitle: "Supprimer cette ouverture ?",
  openingDeleteDescription: (date: string, range: string) =>
    `L'ouverture du ${date} (${range}) sera retirée de ce gymnase. Les matchs placés sur cette ouverture restent placés et peuvent être signalés dans Conflits.`,
  // Ouverture datée : le raccourci du panneau.
  openVenueAction: "Ouvrir ce gymnase ce jour-là",
  venueNoAccessThatDay: "Pas d'accès match ce jour-là",
  leagueHolidayNote: "Jour férié — la fenêtre de ligue ne s'applique pas.",
  openVenueDialogTitle: (venue: string, date: string) => `Ouvrir ${venue} le ${date}`,
  openVenueDialogBody: (venue: string, start: string, end: string) =>
    `Ce jour-là seulement, ${venue} accueillera des matchs de ${start} à ${end}. Ses accès habituels, les entraînements, les fenêtres de la ligue et les règles du club ne changent pas.`,
  openVenueConfirm: "Ouvrir",
  openVenueCancel: "Annuler",
  trainingOverlapOne: (venue: string, details: string) => `Un entraînement occupe ${venue} ce jour-là (${details}). Le match reste placé.`,
  trainingOverlapTwo: (venue: string, details: string) => `Deux entraînements occupent ${venue} ce jour-là (${details}). Le match reste placé.`,
  trainingOverlapMany: (count: number, venue: string, details: string) => `${count} entraînements occupent ${venue} ce jour-là (${details}). Le match reste placé.`,
  // Panneau de pose d'un match.
  panelFallbackVenue: "ce gymnase",
  panelAnchorLock: "Ancre manuelle",
  panelClose: "Fermer",
  panelCategoryRow: "Catégorie",
  panelOpponentRow: "Adversaire",
  panelDateRow: "Date",
  panelSubmittedNote: "Ce match est ancré : les prochaines générations ne le déplaceront plus. À corriger seulement en cas d'erreur (gymnase indisponible, saisie erronée).",
  panelValidatedNote: "Ce match est ancré sur les date, heure et salle enregistrées côté ligue. Corrigez-le si l'une d'elles doit changer ; un futur import qui diverge le signalera dans Importer.",
  panelReopen: "Corriger — repasser en Placé",
  panelMarkSubmitted: "Marquer saisi dans FBI",
  panelVenueField: "Gymnase",
  panelVenuePlaceholder: "Gymnase…",
  panelKickoffField: "Heure de coup d'envoi",
  panelVenueLostHint: (reason: string) => `${reason} — choisissez-en un autre.`,
  panelHabit: (kickoff: string, venue: string | null) => `Habitude : ${kickoff}${null !== venue ? ` · ${venue}` : ""}`,
  panelGuardsFailed: "Impossible de vérifier les accès match et les indisponibilités de ce gymnase. Le placement est suspendu.",
  panelGuardsLoading: "Vérification des accès match…",
  panelImportConfirmHint: "Gymnase et heure repris de l'import — vérifiez, puis confirmez.",
  panelConfirmImport: "Confirmer ce placement",
  panelMove: "Déplacer",
  panelPlace: "Placer",
  panelUnplace: "Dé-placer",
  panelUnlockHint: "Le système pourra re-placer ce match au prochain passage",
  panelLockHint: "Figer ce placement — le système ne le bougera plus",
  panelUnlock: "Rendre au système",
  panelLock: "Verrouiller",
  panelSwap: "Échanger avec…",
  panelEdit: "Modifier",
  panelDelete: "Supprimer",
  panelDeleteTitle: (opponent: string) => `Supprimer le match contre «\u00A0${opponent}\u00A0»\u00A0?`,
  panelDeleteDescription: "Le match disparaît du calendrier. S'il vient d'un import FBI, le prochain import le recréera.",
  panelEnvelopeHintIndicative: (windows: string) => `Fenêtres ligue (indicatif) : ${windows}`,
  panelEnvelopeOk: "Dans la fenêtre autorisée par la ligue",
  panelEnvelopeOut: "Hors fenêtre autorisée (jour ou heure)",
  /** Le nom de la ligue de référence est servi par le serveur (`leagueFallback.referenceLeagueLabel`). */
  leagueFallbackNotice: (referenceLeagueLabel: string) =>
    `${PRODUCT_NAME} ne connaît pas les règles de votre ligue ; celles affichées sont celles de la ligue ${referenceLeagueLabel}, merci de les vérifier.`,
  leagueFallbackChecked: "J'ai vérifié",
} as const satisfies Record<string, string | ((...args: never[]) => string)>;
