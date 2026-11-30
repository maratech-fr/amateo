/**
 * Textes de la fenêtre de suppression partagée (`delete-confirm.tsx`), rendue par plusieurs écrans.
 */
export const DELETE_CONFIRM_TEXTS = {
  // Lot 6, PR 2 — la suppression d'un gymnase qui accueille des matchs : le geste conseillé à la place.
  venueUncheckAdvice: "Pour qu'il ne serve plus aux entraînements sans toucher aux matchs, décochez-le dans vos plannings au lieu de le supprimer.",
} as const satisfies Record<string, string | ((...args: never[]) => string)>;
