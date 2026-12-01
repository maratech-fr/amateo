import { PLANNING_TEXTS } from "@/features/planning/texts";
import { LEVEL_LABEL, type Gender, type TeamLevel } from "@/shared/lib/teamIdentity";

/**
 * Textes centralisés de l'éditeur d'équipes (`TeamsStep`) et de la modale Liens
 * (`TeamLinksModal`) — chantier D (CTC) D4. Maison unique des libellés FR de ces deux écrans
 * (migration texts, règle `.claude/rules/frontend.md`) : une clé par intention, interpolation par
 * fonctions typées. Scindé du `texts.ts` de la feature (au-delà de ~300 lignes attendues côté
 * équipes), consommé par `TeamsStep.tsx` et `TeamLinksModal.tsx`.
 *
 * Les libellés de NIVEAU délèguent à la maison partagée `LEVEL_LABEL` (`shared/lib/teamIdentity`,
 * alignée sur `App\Enum\TeamLevel::label`) — on ne réinvente pas le vocabulaire métier ; seul le
 * placeholder « — » (hors niveau) vit ici. Les libellés de GENRE n'ont pas de maison partagée :
 * table inline typée.
 */
export const TEAMS_TEXTS = {
  // ── Entente (CTC) — D4 : la saisie vit dans la modale Liens, le repère sur la ligne ──
  /** Onglet (modale Liens) et libellé court du repère. */
  ctcTabLabel: "Entente (CTC)",
  /** Case de l'onglet Entente. */
  ctcCheckboxLabel: "Cette équipe joue en entente (CTC)",
  /** Phrase d'aide AVANT la case (reliée par aria-describedby). */
  ctcHelp:
    "Une entente (CTC) est un repère pour le club : elle s'affiche devant le nom de l'équipe, sans aucun effet sur le planning. Elle vaut pour toute la saison.",
  /** Libellé visible du champ partenaire (sert aussi de nom accessible via le <label>). */
  ctcPartnerLabel: "Partenaire(s)",
  ctcPartnerPlaceholder: "Avec qui ? (facultatif)",
  /** Segment de sous-ligne (ligne d'équipe) sans partenaire. */
  ctcSubline: "Entente (CTC)",
  /** Segment de sous-ligne avec partenaire. */
  ctcSublineWith: (partner: string) => `Entente (CTC) avec ${partner}`,

  // ── Modale Liens ──
  linksModalTitle: (name: string) => `Liens de ${name}`,
  linkTypeAria: "Type de lien",
  passerellesTab: "Passerelles",
  mutualisationTab: "Mutualisation",

  // ── Onglet « Séances par jour » (plafond de séances par jour et par équipe) ──
  dailyCapTab: "Séances par jour",
  dailyCapLabel: "Séances max par jour",
  dailyCapHelp: `Nombre maximum de séances le même jour pour cette équipe. 1 par défaut. Au-delà de 1, le planning évite quand même de placer deux séances le même jour : il le fait surtout pour placer une séance, respecter une autre de vos règles ou retrouver un créneau du planning de saison. Deux séances d'une même équipe ne se chevauchent jamais. Le planning cherche à laisser au moins 2 h entre la fin de l'une et le début de la suivante ; quand il ne le fait pas, il vous le signale. Deux séances que vous réservez ou verrouillez peuvent se suivre sans cet écart, sans signalement. Une équipe qui garde ses créneaux de saison garde aussi deux créneaux de saison qui se suivent, quand ils existent encore en période : le planning le signale sans les séparer, sauf avec « ${PLANNING_TEXTS.fillAutomatically} », qui place librement les séances manquantes.`,
  /** En période : la valeur de saison, rappelée sous le champ. */
  dailyCapPeriodScope: (seasonValue: number) => `Ce réglage ne vaut que pour cette période. Saison : ${seasonValue}.`,
  /** Repère de ligne (plafond > 1) et son nom accessible. */
  dailyCapMarker: (n: number) => `${n}/jour`,
  dailyCapMarkerAria: (n: number) => `${n} séances par jour au plus`,

  // ── Libellés d'enum (Genre : table inline ; Niveau : maison partagée + placeholder) ──
  genderLabel: (value: Gender | ""): string => {
    const table: Record<Gender | "", string> = { "": "—", M: "Homme", F: "Femme", MIXTE: "Mixte" };
    return table[value];
  },
  levelLabel: (value: TeamLevel | ""): string => ("" === value ? "—" : LEVEL_LABEL[value]),

  // ── Colonnes / champs (noms accessibles de la ligne et du formulaire) ──
  colNameAria: "Nom",
  colName: "Nom de l'équipe",
  colCategory: "Catégorie",
  colGender: "Genre",
  colLevel: "Niveau de jeu",
  colSessionsAria: "Séances/sem",
  colSessions: "Séances",
  colRank: "Rang",
  colDelete: "Suppr.",
  categoryPlaceholderOption: "— catégorie —",

  // ── Ligne d'équipe ──
  moveUpTeam: (name: string) => `Monter ${name}`,
  moveDownTeam: (name: string) => `Descendre ${name}`,
  linksOfTeam: (name: string) => `Liens de ${name}`,
  deleteTeam: (name: string) => `Supprimer l'équipe ${name}`,
  engagedRowMarker: "Engagée en compétition — niveau verrouillé.",
  /** Lot 6, PR 2 — la fenêtre de suppression d'une équipe engagée : ses matchs partent avec elle. */
  engagedDeleteNote: (fixtures: number) =>
    `Cette équipe joue en compétition. ${fixtures > 1 ? `Ses ${fixtures} matchs partent avec elle.` : "Son match part avec elle."} La fédération les connaît toujours : au prochain import, sa division reviendra sans correspondance.`,
  bonusWarning: "Équipe en compétition classée Bonus (D) — elle passera en dernier ; vérifiez le rang.",

  // ── Mode « Trier » (glisser-déposer) ──
  dragHandleAria: "Déplacer l'équipe",
  moveUp: "Monter",
  moveDown: "Descendre",
  reverseRankOrder: (label: string) => `Inverser l'ordre du rang ${label}`,
  reverseOrder: "Inverser l'ordre",
  dropHere: "Glissez une équipe ici",
  sortTrier: "Trier",
  sortFinish: "Terminer le tri",
  sortModeIntroLead: "Glissez une équipe par sa poignée pour la réordonner ",
  sortModeIntroStrong: "ou la déplacer dans un autre niveau",
  sortModeIntroRest: ". Les flèches restent disponibles.",

  // ── En-tête de tri (bouton de colonne) ──
  sortByAria: (label: string, state: string) => `Trier par ${label.toLocaleLowerCase("fr")}${state}`,
  sortedAsc: ", trié croissant",
  sortedDesc: ", trié décroissant",

  // ── Intro de l'étape ──
  introLead: "Listez vos équipes et donnez à chacune un ",
  introRankWord: "rang",
  introRankRest: " : il tranche quand les créneaux manquent — les mieux classées passent d'abord.",
  introLevelLead: "Le ",
  introLevelWord: "niveau de jeu",
  introLevelRest: " (division FFBB) est indépendant : il décrit la compétition, pas la priorité de placement.",

  // ── Imports (onboarding) ──
  importFromFbi: "Importer depuis FBI",
  addTeam: "Ajouter l'équipe",

  // ── Erreurs / états ──
  nameRequired: "Le nom de l'équipe est obligatoire.",
  categoryRequired: "Choisissez la catégorie de l'équipe.",
  noTeamsYet: "Aucune équipe pour le moment.",

  // ── Bandeaux (liste) ──
  engagedReason: "Cette équipe joue en compétition : ses matchs sont engagés auprès de la fédération.",
  engagedListRest:
    " Leur niveau de jeu est verrouillé ; le reste (nom, rang, créneaux, gymnase) se modifie librement. Pour (re)poser le niveau d'une équipe jeune depuis sa division, passez par Matchs › Importer › « Engagements FFBB ».",
  sessionsLockHint: "Retravaillez le planning de saison pour modifier le nombre de séances.",

  // ── Modale d'annonce de l'import automatique FFBB ──
  importNoticeTitle: "Équipes importées depuis la FFBB",
  importNoticeDescription:
    "Les équipes ont été importées automatiquement depuis la FFBB. Des erreurs ont pu se glisser — merci de corriger et de compléter cet écran (vos équipes loisir et école de basket ne sont pas connues de la fédération).",
  importNoticeConfirm: "Compris",
  importNoticeCancel: "Fermer",

  // ── Lot 6 : les colonnes du planning ouvert, et ce qui se fait dans « Structure du club » ──
  participates: "Participe",
  participatesAria: (name: string) => `${name} participe à ce planning`,
  // Lot 6, PR 8d : la fenêtre « décocher une équipe » (les lignes de l'annonce viennent du serveur).
  uncheckTitle: (name: string) => `Décocher ${name} de ce planning ?`,
  uncheckIntro: "Voici ce qui la concerne dans ce planning.",
  uncheckFoot: "Règles, passerelles et groupes reviennent tels quels si vous la recochez. Vos autres plannings ne changent pas.",
  uncheckImpactLoading: "Calcul de ce qui la concerne…",
  uncheckImpactLoadError: "Impossible de vérifier ce qui concerne cette équipe dans ce planning. Réessayez plus tard.",
  uncheckGroupRemoved: "Retiré",
  uncheckGroupDormant: "En sommeil",
  uncheckConfirm: "Décocher",
  uncheckCancel: "Annuler",
  // Lot 6, PR 8d : la même fenêtre pour un préréglage de période, qui décoche plusieurs équipes d'un coup.
  uncheckRampTitle: (count: number) => (count > 1 ? `Décocher ${count} équipes de ce planning ?` : "Décocher une équipe de ce planning ?"),
  uncheckRampIntro: "Voici ce qui concerne chacune dans ce planning.",
  uncheckRampOthersLoseNothing: (others: number) => (others > 1 ? "Les autres équipes décochées ne perdent rien." : "L'autre équipe décochée ne perd rien."),
  uncheckRampFoot: "Règles, passerelles et groupes reviennent tels quels si vous les recochez. Vos autres plannings ne changent pas.",
  uncheckRampImpactLoadError: "Impossible de vérifier ce qui concerne ces équipes dans ce planning. Réessayez plus tard.",
  planSessionsLabel: "séances",
  planSessionsAria: (name: string) => `Séances de ${name} dans ce planning`,
  planLinesLoadError: "Impossible de charger les équipes de ce planning.",
  structureLinkLeadDelete: "Pour supprimer une équipe, rendez-vous dans",
  structureLinkLeadPeriod: "Pour créer, renommer ou supprimer une équipe, rendez-vous dans",
  periodIntroClosure: "Tout le club reste actif sur cette période ; décochez les équipes qui ne s'entraînent pas (ex. loisir).",
  periodIntroHoliday:
    "Choisissez qui reprend sur cette période. Par défaut le Fanion et les équipes importantes reprennent ; cochez les autres au fur et à mesure de la montée en charge.",
  rampFanion: "Fanion seul",
  rampImportant: "+ importantes",
  rampAll: "Tout le club",
  rampApplying: "Application…",
  rampNothingToWrite: "Aucune modification à enregistrer",
  rampApplied: "Sélection appliquée",
  viaCoachWish: "via doléances",
  removeSeasonSlotsAria: (name: string) => `Ne plus garder les créneaux de saison de ${name}`,
  removeSeasonSlotsTitle: "Ne plus garder les créneaux de saison",
  removeSeasonSlotsDescription: (name: string) =>
    `L'équipe ${name} ne gardera plus ses créneaux de saison sur cette période. Vous pourrez la re-transférer depuis les doléances.`,
  removeSeasonSlotsConfirm: "Confirmer",
} as const satisfies Record<string, string | ((...args: never[]) => string)>;
