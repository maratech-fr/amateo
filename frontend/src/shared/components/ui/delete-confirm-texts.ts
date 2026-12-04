import type { LockedSession } from "@/shared/api/deletionImpact";
import { dayLabelLong } from "@/shared/lib/days";

/** « U15, mardi 18:00 ; U13, mardi 19:30 » : les séances verrouillées dans l'ordre servi par le serveur. */
const lockedSessionList = (sessions: readonly LockedSession[]): string =>
  sessions.map((s) => `${s.teamName}, ${dayLabelLong(s.dayOfWeek)} ${s.startTime}`).join(" ; ");

/**
 * Textes de la fenêtre de suppression partagée (`delete-confirm.tsx`), rendue par plusieurs écrans.
 */
export const DELETE_CONFIRM_TEXTS = {
  // Lot 6, PR 2 — la suppression d'un gymnase qui accueille des matchs : le geste conseillé à la place.
  venueUncheckAdvice: "Pour qu'il ne serve plus aux entraînements sans toucher aux matchs, décochez-le dans vos plannings au lieu de le supprimer.",
  lockedSessionList,
  /** « 1 séance verrouillée : U15, mardi 18:00 » — la ligne d'un créneau qui en porte (remplace la ligne comptée). */
  lockedSessionsLine: (sessions: readonly LockedSession[]) =>
    `${sessions.length} ${sessions.length > 1 ? "séances verrouillées" : "séance verrouillée"} : ${lockedSessionList(sessions)}`,
  /** La séance verrouillée part de toutes les versions du planning, celle en vigueur comprise (cascade de la couche). */
  lockedSessionsLeaveEveryVersion: (count: number) =>
    `${count > 1 ? "Elles seront retirées" : "Elle sera retirée"} de toutes les versions de ce planning, y compris celle en vigueur.`,
} as const satisfies Record<string, string | ((...args: never[]) => string)>;
