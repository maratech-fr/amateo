import type { Fixture } from "../api";

/**
 * Un extérieur est-il MODIFIABLE ? Un match suivi par la fédération (`fbiTracked`, servi par le serveur, seul
 * critère) ne se modifie pas à la main : le serveur le refuse, l'écran l'ouvre en LECTURE SEULE. Ses références
 * d'import n'entrent pas dans la décision. `fbiTracked` absent = suivi (patron de `Fixture.fbiTracked`). Les
 * domiciles ne passent jamais par ce chemin : la grille les ouvre dans le panneau de placement.
 */
export function isEditableAway(fixture: Fixture): boolean {
  return "AWAY" === fixture.homeAway && false === fixture.fbiTracked;
}
