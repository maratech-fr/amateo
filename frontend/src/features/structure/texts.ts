/**
 * Textes de l'écran « Structure du club » (`/structure`) et du champ téléphone de la carte d'un
 * coach. Les éditeurs d'équipes et de gymnases gardent les textes du Wizard (`TEAMS_TEXTS`,
 * `WIZARD_TEXTS`), qu'ils partagent avec ses étapes.
 */
export const STRUCTURE_TEXTS = {
  pageTitle: "Structure du club",
  tabsLabel: "Parties de la structure du club",
  tabTeams: "Équipes",
  tabVenues: "Gymnases",
  tabPeople: "Personnes",
  teamsLoadError: "Les équipes n'ont pas pu être chargées.",
  venuesLoadError: "Les gymnases n'ont pas pu être chargés.",
  peopleLoadError: "Les coachs n'ont pas pu être chargés.",
  coachPhoneLabel: "Téléphone",
  coachPhonePlaceholder: "téléphone (optionnel)",
  quittedSeasonNotice: "Saison terminée : les téléphones, les e-mails et les adresses ne sont plus conservés.",
  landingStructureFirst: "Commencez par la structure de votre club.",
  recapTitle: "Votre structure",
  recapIntro:
    "Commencez par décrire votre club : ses équipes, ses gymnases, ses coachs. Les créneaux et les contraintes viennent ensuite, dans le planning de saison.",
  recapTeams: (n: number) => (0 === n ? "Aucune équipe" : `${n} équipe${1 === n ? "" : "s"}`),
  recapVenues: (n: number) => (0 === n ? "Aucun gymnase" : `${n} gymnase${1 === n ? "" : "s"}`),
  recapCoaches: (n: number) => (0 === n ? "Aucun coach" : `${n} coach${1 === n ? "" : "s"}`),
  recapMissingTeam: "Ajoutez au moins une équipe.",
  recapMissingVenue: "Ajoutez au moins un gymnase.",
  recapMissingCoach: "Ajoutez au moins un coach.",
  recapTeamsWithoutMainCoach: (names: readonly string[]) =>
    `${names.length} équipe${1 === names.length ? "" : "s"} sans coach principal : ${names.join(", ")}.`,
  recapGoToSeasonPlan: "Passer au planning de saison",
} as const satisfies Record<string, string | ((...args: never[]) => string)>;
