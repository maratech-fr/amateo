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
} as const satisfies Record<string, string | ((...args: never[]) => string)>;
