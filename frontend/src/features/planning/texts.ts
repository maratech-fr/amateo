// Textes centralisés de la feature planning (PR7 — fondation des textes centralisés).
// Valeurs = copie BYTE-IDENTIQUE des littéraux rendus par les écrans (PlanningPage, SlotDetail,
// DiagnosticsPanel). Convention : clé camelCase par intention ; interpolation par fonctions typées.
// Pas de lib i18n. JAMAIS en valeur : jour (→ shared/lib/days), heure/durée (→ time/duration),
// marque (→ product), identifiant interne.
import { COCKPIT_TEXTS } from "@/features/cockpit/texts";
import { dayLabelLong } from "@/shared/lib/days";

import type { PlacedAbsence, SocleDeviationRank, SocleDeviationTeam } from "./api";

const frenchList = (items: string[]): string => (items.length < 2 ? (items[0] ?? "") : `${items.slice(0, -1).join(", ")} et ${items.at(-1)}`);
const plural = (n: number, one: string, many: string): string => `${n} ${1 === n ? one : many}`;
// « 2 séances sur 3 », « 1 séance sur 1 », « aucune séance sur 2 » (bilan par rang).
const sessionsOf = (kept: number, socle: number): string => `${0 === kept ? "aucune séance" : plural(kept, "séance", "séances")} sur ${socle}`;

export const PLANNING_TEXTS = {
  heldBy: (coach: string) => `tenue par ${coach}`,
  lockWillBeLost: "Elle est verrouillée — le verrou sera perdu.",
  emptyPlanningTitle: "Planning vide",
  emptyPlanningDescription: "Ce planning ne contient aucun créneau placé pour le moment.",
  noPlanning: "Aucun planning",
  noPlanningDescription: "Passez par le Wizard pour saisir vos données et générer un premier planning.",
  noPeriodVersionTitle: "Aucune version pour cette période",
  noPeriodVersionDescription: "Générez le planning de cette période pour le voir apparaître ici.",
  generationFailed: "Génération en échec",
  generationFailedDescription: "Aucun créneau n'a été placé, et ce planning n'a aucune réservation à afficher. Lisez les diagnostics, corrigez, puis régénérez.",
  generationFailedNoSlots:
    "La génération a échoué : aucun créneau n'a été placé. Seuls vos créneaux réservés sont affichés — ils restent acquis. Les exports sont vides pour ce planning. Ouvrez les diagnostics du système pour voir ce qui a été constaté.",
  scopeThisTeam: "Cette équipe",
  scopeWholeClub: "Tout le club",
  verifyTimeout: "La vérification a pris trop de temps, réessayez.",
  viaMutualization: "via mutualisation",
  mutualizedBadge: "Mutualisé",
  seasonPlanBadge: "saison",
  planningNameLabel: "Nom du planning",
  renamePlanning: "Renommer le planning",
  earlierVersionNotice: "Vous regardez une version antérieure du planning.",
  openLatestVersion: "Ouvrir la dernière version",
  // Lot 5 — le planning de saison en vigueur, regardé pendant qu'une version de travail existe.
  inForceWithWorkVersionNotice: "Vous regardez le planning en vigueur — vos modifications sont dans la version de travail.",
  openWorkVersion: "Ouvrir la version de travail",
  fillAutomatically: "Combler automatiquement",
  fillNoCreditLeft: "Vos crédits gratuits sont épuisés.",
  fillHint: "Place les séances à replacer sans toucher au reste du planning.",
  ignore: "Ignorer",
  diagnosticsSystemTitle: "Diagnostics du système",
  seeManualLocks: "Voir les verrous posés à la main",
  undoLastGesture: "Annuler le dernier geste",
  unlockReservedTitle: "Déverrouiller ce créneau réservé ?",
  unlockReservedDescription:
    "Ce créneau vient d'une réservation de gymnase. En le déverrouillant, la prochaine génération pourra le déplacer ou le libérer — vérifiez auprès du gymnase avant de continuer.",
  loadVersionTitle: "Charger cette version ?",
  loadVersionDescription:
    "Les réglages du planning reviennent à ceux de cette version, et son planning s'affiche. Aucune équipe, aucun gymnase, aucun coach n'est créé ni supprimé ; leurs noms et leurs contacts ne changent pas.",
  loadVersionUnsavedLost: "Vos modifications non générées seront perdues.",
  // Version chargée : une version non chargée se consulte, ne se modifie pas.
  notLoadedBanner: (viewed: string, loaded: string, canLoad: boolean, reason?: string | null): string =>
    canLoad
      ? `Vous consultez la version ${viewed} en lecture seule. La version chargée est la version ${loaded} : chargez la version ${viewed} pour la modifier, ou régénérez à partir de la version ${loaded}.`
      : `Vous consultez la version ${viewed} en lecture seule. Elle ne peut pas être chargée${null === reason || undefined === reason ? "." : ` : ${reason}`} La version chargée est la version ${loaded} : modifiez-la, ou régénérez à partir d'elle.`,
  notSourceBanner: (viewed: string, source: string, canLoad: boolean): string =>
    `Vous consultez la version ${viewed} en lecture seule. La version source est la version ${source}${canLoad ? ` : chargez la version ${viewed} pour la modifier, ou régénérez à partir de la version ${source}.` : ` : modifiez-la, ou régénérez à partir d'elle.`}`,
  openSourceVersion: "Ouvrir la version source",
  // Un geste grisé dit son motif en clair : une ligne par zone, seule dans son élément.
  notLoadedToolbarLine: "Version en consultation : chargez-la pour la modifier ou la valider.",
  cannotLoadLine: (reason: string): string => `Version en consultation, impossible à charger : ${reason}`,
  openLoadedVersion: "Ouvrir la version chargée",
  gesturesBlockedNotLoaded: "Chargez cette version pour la modifier.",
  validateNeedsLoad: "Chargez cette version pour la valider.",
  loadedVersionSuffix: (label: string): string => `(${label} chargée)`,
  sourceVersionSuffix: (label: string): string => `(${label} source)`,
  regenerateFromLoadedDescription: (o: { viewed: string; loaded: string; lockCount: number; viewedHasLocks: boolean; canLoad: boolean }): string =>
    [
      `Vous regardez la version ${o.viewed}, mais la version chargée est la version ${o.loaded}. La régénération repartira de la version ${o.loaded} (${o.lockCount} verrou${o.lockCount > 1 ? "s" : ""}).`,
      o.viewedHasLocks ? `Les verrous de la version ${o.viewed} ne seront pas repris.` : null,
      o.canLoad ? `Pour repartir de la version ${o.viewed}, chargez-la d'abord.` : `La version ${o.viewed} ne peut pas être chargée.`,
    ]
      .filter((sentence) => null !== sentence)
      .join(" "),
  regenerateFromLoadedConfirm: (label: string): string => `Régénérer depuis la version ${label}`,
  regenerateFromLoadedToast: (label: string): string => `Régénération lancée depuis la version ${label}.`,
  regenerateKeepsLoadedLocks: (label: string): string => `La régénération repart de la version ${label} : ses créneaux verrouillés sont conservés.`,
  deleteLoadedVersionNote: (next: string): string => `C'est la version chargée : la version ${next} prendra le relais.`,
  regenerateFromCurrentTitle: "Régénérer à partir des données en cours ?",
  // « Régénérer » depuis une version de départ modifiée à la main : on prévient avant de lancer.
  regenerateEditedTitle: "Régénérer un planning modifié à la main ?",
  regenerateEditedDescription: (label: string): string =>
    `Pour garder une séance là où vous l'avez mise, annulez, puis verrouillez-la depuis sa fiche : seules les séances verrouillées et les réservations gardent leur place. La version ${label} a été modifiée à la main depuis sa génération ; une séance déplacée ou posée sans verrou peut changer de place, et une séance retirée peut revenir. La version ${label} reste dans la liste des versions.`,
  regenerateEditedConfirm: "Régénérer quand même",
  regenerateLoadedEditedNote: (label: string): string => `La version ${label} a été modifiée à la main : seules ses séances verrouillées et les réservations gardent leur place.`,
  // Dialogues Rouvrir / Déverrouiller / Valider / Charger de PlanningPage.
  thisPlanningFallback: "ce planning",
  unlock: "Déverrouiller",
  load: "Charger",
  // PlanningToolbar
  viewByVenue: "Par gymnase",
  viewByCoach: "Par coach",
  viewByTeam: "Par équipe",
  viewByDay: "Par jour",
  viewByClub: "Par club",
  versionSelectLabel: "Version du planning",
  versionInForceSuffix: " · en vigueur",
  versionPeriodSuffix: " · période",
  deleteVersion: "Supprimer cette version",
  periodBadge: "Période",
  validate: "Valider",
  reopen: "Rouvrir",
  // Lot 5 — le planning de saison ne se rouvre plus : il se retravaille, la version validée reste en vigueur.
  rework: "Retravailler",
  reworkTitle: (plan: string) => `Retravailler « ${plan} » ?`,
  reworkDescription: "Une copie de travail est créée. Le planning validé reste en vigueur, et rien ne change tant que vous ne validez pas cette copie.",
  reworkKeepsPending: "Vos modifications en attente sont gardées.",
  pendingChangesBanner: "Des modifications attendent la validation.",
  // Lot 5, PR 6 — « Valider ces modifications », sans régénérer, et ce que dit une validation.
  applyPendingChanges: "Valider ces modifications",
  applyPendingChangesTitle: "Valider ces modifications ?",
  applyPendingChangesDescription: "Aucune séance ne change de place : rien n'est régénéré. Les modifications valent ensuite pour les matchs ; les plannings de période gardent leurs règles, leur grille et leurs séances.",
  noIncoherence: "Aucune incohérence avec le planning en vigueur.",
  incoherencesHeader: (n: number): string => (1 === n ? "1 incohérence avec le planning en vigueur :" : `${n} incohérences avec le planning en vigueur :`),
  incoherenceLine: (team: string, day: string, time: string, rule: string): string => `${team}, ${day} ${time} : ${rule}`,
  incoherencesFollowUp: "Vous pouvez valider quand même, ou régénérer pour que le système replace ces séances.",
  checkInconclusive: "Le contrôle n'a pas pu conclure. Vous pouvez valider, ou régénérer pour vérifier.",
  checkingCoherence: "Contrôle du planning en vigueur…",
  checkFailed: "Lecture impossible pour l'instant —",
  retry: "Réessayer",
  cancel: "Annuler",
  validateNothingChanges: "Rien ne change par rapport au planning en vigueur.",
  // La phrase de lecture seule du dialogue de validation : le planning de saison se retravaille (lot 5), une période se rouvre.
  validateReadOnlyNote: (isSeason: boolean): string => `Le planning passera en lecture seule (« Validé »). Vous pourrez le ${isSeason ? "retravailler" : "rouvrir"} pour le modifier.`,
  validateChangesHeader: "Ce qui change par rapport au planning en vigueur :",
  validateChangeLine: (changed: string, n: number): string => {
    const one = 1 === n;
    switch (changed) {
      case "PlanTeam":
        return one ? "1 équipe dont la participation ou les séances changent" : `${n} équipes dont la participation ou les séances changent`;
      case "VenueTrainingSlot":
        return one ? "1 créneau de gymnase ajouté, retiré ou modifié" : `${n} créneaux de gymnase ajoutés, retirés ou modifiés`;
      case "Constraint":
      case "PlanConstraint":
        return one ? "1 règle ajoutée, retirée ou modifiée" : `${n} règles ajoutées, retirées ou modifiées`;
      case "Reservation":
        return one ? "1 réservation ajoutée, retirée ou modifiée" : `${n} réservations ajoutées, retirées ou modifiées`;
      case "SharedTrainingBlock":
      case "SharedTrainingBlockTeam":
        return one ? "1 mutualisation ajoutée, retirée ou modifiée" : `${n} mutualisations ajoutées, retirées ou modifiées`;
      case "TeamLink":
        return one ? "1 passerelle ajoutée, retirée ou modifiée" : `${n} passerelles ajoutées, retirées ou modifiées`;
      case "TeamCoach":
        return one ? "1 équipe change de coach principal" : `${n} équipes changent de coach principal`;
      case "CoachPlayerMembership":
        return one ? "1 coach-joueur ajouté ou retiré" : `${n} coach-joueurs ajoutés ou retirés`;
      case "Team":
        return one ? "1 équipe change de catégorie, de niveau, de rang ou de gymnase imposé" : `${n} équipes changent de catégorie, de niveau, de rang ou de gymnase imposé`;
      case "VenueTravelRuleSetting":
        return "La règle de trajet change";
      case "ScheduleSlotTemplate":
        return one ? "1 séance déplacée" : `${n} séances déplacées`;
      case "Venue":
        return one ? "1 gymnase devient divisible ou non, actif ou non" : `${n} gymnases deviennent divisibles ou non, actifs ou non`;
      case "PlanVenue":
        return one ? "1 gymnase dont la participation change" : `${n} gymnases dont la participation change`;
      default:
        return one ? "1 réglage de bien-être modifié" : `${n} réglages de bien-être modifiés`;
    }
  },
  validateKeepsPeriodPlans: "Vos plannings de période gardent leurs règles, leur grille et leurs séances.",
  // Chantier « bulle », PR 2 — sous la liste, quand elle porte un changement de structure (équipe, gymnase, coach).
  validateStructureNote: "Ceux que ces changements concernent afficheront « La structure du club a changé : ce planning est à revoir. »",
  // Même annonce, autonome, dans « Valider ces modifications ».
  applyStructureNote: "Les plannings de période que ces changements concernent afficheront « La structure du club a changé : ce planning est à revoir. »",
  // Bandeau de /planning d'un planning marqué par le serveur (même phrase que la carte de l'accueil).
  structureChangedNotice: COCKPIT_TEXTS.structureChangedNotice,
  coachTakesOver: (team: string, coach: string): string => `Les séances de ${team} sont désormais tenues par ${coach}.`,
  noMainCoachAnyMore: (team: string): string => `Les séances de ${team} n'ont plus de coach principal.`,
  changesToConfirmAgain: "Ce qui change a bougé depuis l'annonce : relisez la liste avant de confirmer.",
  backToInForce: "Revenir au planning en vigueur",
  backToInForceTitle: "Revenir au planning en vigueur ?",
  backToInForceDescription: "Les réglages du planning reviennent à ceux de la version en vigueur. Vos modifications en attente sont perdues. Les versions de travail restent dans la liste.",
  planningViewLabel: "Vue du planning",
  generating: "Génération…",
  regenerate: "Régénérer",
  regenerateKeepsLocks: "Vos créneaux verrouillés sont conservés à la régénération.",
  loadVersion: "Charger cette version",
  loadVersionAlreadyCurrent: "Déjà le contexte courant — rien à recharger (utilisez « Régénérer »)",
  loadVersionHint: "Remet les réglages du planning comme à la génération de cette version, sans régénérer",
  // SlotDetail
  closeLabel: "Fermer",
  fixConstraintLink: "Corriger cette contrainte",
  noSlotConstraints: "Aucune contrainte spécifique à ce créneau.",
  readOnlyPlanningSlot: "Planning validé (lecture seule). Rouvrez-le pour modifier ce créneau.",
  escKey: "Échap",
  moveRejected: "Déplacement refusé — le créneau n’a pas bougé.",
  // Même chemin que le refus serveur `source_reserved` : le Wizard de la période pour une version de période.
  reservedSessionHint: (periodPlan: boolean): string =>
    `Ce créneau est réservé auprès du gymnase. Tant que sa réservation existe dans ce planning, il ne se déplace pas d'ici : retirez-la d'abord (${periodPlan ? "Wizard de la période" : "Wizard"}, étape Contraintes, onglet Réserver, ou Récapitulatif).`,
  moveBlocked: "Une génération est en cours pour ce club — réessayez le déplacement une fois qu’elle est terminée.",
  moveInterrupted: "La vérification a été interrompue avant la réponse — rien n’a été modifié, réessayez.",
  moveError: "Le système n’a pas répondu — rien n’a été modifié, réessayez.",
  // EvictConfirmDialog
  evictTitle: "Déplacer vers un créneau occupé ?",
  swapTitle: "Échanger les deux créneaux ?",
  evictRefusedTitle: "Déplacement impossible",
  swapRefusedTitle: "Échange impossible",
  evictFailedTitle: "La vérification n'a pas abouti",
  evictIndeterminateTitle: "La vérification a pris trop de temps",
  evictChecking: (seconds: number): string => `Vérification en cours — le système calcule, cela peut prendre jusqu'à ${seconds} s.`,
  swapAcceptedLead: "Échanger avec ",
  swapAcceptedTail: " ? Les deux séances troqueront leurs créneaux, sans perte.",
  evictOccupiedLead: "Ce créneau est occupé par ",
  evictGroupAcceptedTail: ". Le déplacer d'ici ? Ses séances passeront dans les séances à replacer.",
  evictTeamAcceptedTail: ". La déplacer d'ici ? Elle passera dans les séances à replacer.",
  evictNoCompromise: "Aucun compromis détecté.",
  evictRefusedReason: "Ce déplacement casse une règle du système — le créneau ne bougera pas.",
  evictFailedTimeout: "La vérification n'a pas abouti — le système n'a pas répondu à temps. Réessayez.",
  evictFailedInterrupted: "La vérification a été interrompue avant la réponse — réessayez.",
  evictFailedUnreachable: "La vérification n'a pas abouti — le système est indisponible. Réessayez.",
  evictClose: "Fermer",
  evictCancel: "Annuler",
  swapConfirm: "Échanger",
  evictConfirm: "Déplacer et évincer",
  evictRetry: "Réessayer",
  // DiagnosticsPanel
  collapseDiagnosticsLabel: "Réduire les diagnostics",
  collapseDiagnosticsTitle: "Réduire (plus de place pour la grille)",
  adjustRuleLink: "Ajuster cette règle",
  reservationCause: (what: string): string => `En cause : ${what}.`,
  reservationCauseFallback: "une séance fixée",
  showFixedSession: "Voir la séance fixée",
  validateMissingSessions: (team: string, n: number): string => `${team} : ${n} séance${n > 1 ? "s" : ""} non placée${n > 1 ? "s" : ""}`,
  fixRuleLink: "Corriger cette règle",
  diagnosticsLoading: "Lecture des diagnostics…",
  diagnosticsClean: "Aucun diagnostic — le planning est propre.",
  // ClubViewTable (lot 5 PR E — migration texts + primitive Table)
  clubViewEmpty: "Aucun créneau à afficher pour cette sélection.",
  clubViewFreeSlotWord: "créneau libre",
  clubViewTeamColumn: "Équipe",
  clubViewNoSession: "aucune séance",
  // ExportMenu (chantier E — migration en même temps que l'ajout de la case « coachs »)
  exportButton: "Exporter",
  exportOptionsGroup: "Options d'export",
  exportScopeFieldLabel: "Périmètre",
  exportScopeAriaLabel: "Périmètre de l'export",
  exportScopePlaceholder: "Tous les gymnases",
  exportBothViews: "Chaque export contient les deux vues : la grille (jours × gymnases) et la vue par club (équipes × jours).",
  exportOnePage: "Une page paysage, ajustée pour rester lisible.",
  exportShowCoaches: "Afficher le nom des coachs",
  exportShowOccupancies: "Afficher les occupations",
  exportScopeAll: "tous les gymnases",
  exportScopeOne: "un gymnase",
  exportScreenFilteredPrefix: (count: number): string =>
    `L'écran est filtré (${count} ${1 === count ? "ressource" : "ressources"}), mais l'export porte sur`,
  exportScreenFilteredSuffix: " — le filtre d'affichage ne le restreint pas.",
  absencesHeading: (count: number) => (1 === count ? "Une séance sans coach" : `${count} séances sans coach`),
  absenceLine: (absence: PlacedAbsence) =>
    `${frenchList(absence.coachNames)} ${1 === absence.coachNames.length ? "est indisponible" : "sont indisponibles"} le ${dayLabelLong(absence.dayOfWeek)} à ${absence.startTime} : personne pour tenir ${frenchList(absence.teamNames)} (${absence.venueName}).`,
  fillBlocked: (reason: string) => `Le comblement n'a pas été lancé : ${reason}`,
  seeRecap: "Voir le Récapitulatif",
  // Fermetures de gymnase (C5) — le plan affiché garde des séances au gymnase qu'une fermeture
  // DÉCLARÉE ferme ces jours-là : il est périmé (distinct de `stalenessMessage`).
  staleByClosure: (venue: string, from: string, to: string, teams: string[], sessions: number) =>
    `Ce planning est périmé : ${venue} est fermé ${from === to ? `le ${from}` : `du ${from} au ${to}`} (${
      teams.length <= 2 ? `${frenchList(teams)} y ${1 === teams.length ? "a" : "ont"} une séance` : `${sessions} séances`
    }). Rouvrez-le, puis régénérez.`,
  // Fermetures de gymnase (PR A) — le BILAN PAR RANG d'une version de fermeture vs le planning de
  // saison : comptes SERVIS (`teams[]`, `ranks[]`), le texte ne recompte rien.
  rankReportTitleWeek: (start: string) => `Bilan par rang — semaine du ${start}`,
  rankReportTitleWeeks: (start: string, end: string) => `Bilan par rang — chaque semaine du ${start} au ${end}`,
  rankReportSubtitle: "Semaine type, comparée au planning de saison.",
  rankReportLine: (rank: SocleDeviationRank): string => {
    const head = `${rank.tierLabel} — ${plural(rank.teams, "équipe", "équipes")} : `;
    if (rank.teams > 0 && rank.paused === rank.teams) {
      return `${head}${1 === rank.teams ? "en pause" : "toutes en pause"}`;
    }
    let line = `${head}${sessionsOf(rank.keptSessions, rank.socleSessions)}`;
    if (rank.lost > 0) {
      line += `, dont ${plural(rank.lost, "perdue", "perdues")}`;
    }
    if (rank.chosenReductions > 0) {
      line += ` (${plural(rank.chosenReductions, "séance retirée", "séances retirées")} par choix)`;
    }
    if (rank.newSessions > 0) {
      line += `, ${plural(rank.newSessions, "nouvelle", "nouvelles")}`;
    }
    if (rank.paused > 0) {
      line += `, ${rank.paused} en pause`;
    }
    return line;
  },
  teamReportLine: (name: string, team: SocleDeviationTeam, partnerNames: string[]): string => {
    if (team.paused) {
      return `${name} : en pause`;
    }
    if (0 === team.socleSessions) {
      return `${name} : ${1 === team.newSessions ? "1 nouvelle séance (absente du planning de saison)" : `${team.newSessions} nouvelles séances (absentes du planning de saison)`}`;
    }
    const parts: string[] = [];
    if (null !== team.daysKept) {
      parts.push(team.daysKept ? "jour gardé" : "jour changé");
    }
    parts.push(sessionsOf(team.keptSessions, team.socleSessions));
    if (team.lost > 0) {
      parts.push(`dont ${plural(team.lost, "perdue", "perdues")}`);
    }
    if (team.movedSessions > 0) {
      parts.push(plural(team.movedSessions, "déplacée", "déplacées"));
    }
    if (team.newSessions > 0) {
      parts.push(plural(team.newSessions, "nouvelle", "nouvelles"));
    }
    let line = `${name} : ${parts.join(", ")}`;
    if (team.reducedByChoice > 0 && null !== team.chosenSessions) {
      line += ` (réduction choisie à ${team.chosenSessions})`;
    }
    if (team.sharedKept > 0 && partnerNames.length > 0) {
      line += ` — ${plural(team.sharedKept, "commune", "communes")} avec ${frenchList(partnerNames)}`;
    }
    return line;
  },
  rankReportFooter: (touched: number, unchanged: number, paused: number): string =>
    [touched > 0 ? plural(touched, "équipe touchée", "équipes touchées") : null, unchanged > 0 ? `${unchanged} sans changement` : null, paused > 0 ? `${paused} en pause` : null]
      .filter((part): part is string => null !== part)
      .join(" · "),
  sharedWithDetail: (partnerNames: string[]) => `— commune avec ${frenchList(partnerNames)}`,
  changesOnly: "Seulement les séances qui ont changé",
  changesOnlyEmpty: "Aucune séance déplacée ni nouvelle : les changements sont des séances perdues, listées dans le bilan.",
  rankReportFailed: "Le bilan n'a pas pu être lu.",
} as const satisfies Record<string, string | ((...args: never[]) => string)>;
