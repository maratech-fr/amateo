/**
 * P3-16 — ce qu'une suppression VA détruire, calculé par le SERVEUR.
 *
 * ⚑ Ces compteurs étaient dérivés côté écran, depuis le cache react-query : la modale
 * annonçait 2 ou 3 familles quand la cascade en emportait dix. L'écran ne pouvait pas dire
 * vrai — il n'a chargé ici ni les matchs, ni les contraintes, ni les séances des autres
 * plannings. Le front AFFICHE désormais ce que le backend a compté (règle 🔴 maison).
 *
 * Le TYPE vit dans `shared/api/` (descendu de `features/wizard/` le 2026-08-22, P4-123) :
 * la modale de confirmation partagée `shared/components/ui/delete-confirm` l'affiche, ce qui
 * faisait remonter `shared/ → features/`. Le geste (`fetchDeletionImpact`, `DeletableKind`)
 * reste chez le wizard, qui l'appelle.
 */
export interface DeletionImpactLine {
  key: string;
  count: number;
  /** Libellés PORTÉS PAR LE SERVEUR : une famille ajoutée au cascade s'affiche d'office. */
  one: string;
  many: string;
}

/** Un planning qu'une suppression touche (chantier « bulle », PR 2) — compté par le serveur. */
export interface DeletionImpactPlan {
  planId: string;
  name: string;
  finished: boolean;
  sessions: number;
  settings: number;
  /** Parmi `settings`, les règles de l'objet que le planning perd : la cause d'un planning touché sans séance. */
  rules: number;
}

/** Lot 6, PR 2 — une séance verrouillée qu'une suppression emporte de toutes les versions du planning (« 18:00 », jour ISO). */
export interface LockedSession {
  teamName: string;
  dayOfWeek: number;
  startTime: string;
}

export interface DeletionImpact {
  /** Le serveur REFUSERA le geste : ne pas l'offrir. Depuis le lot 6 (PR 2), toujours faux pour une équipe, un gymnase ou un coach. */
  blocked: boolean;
  reason: string | null;
  lines: DeletionImpactLine[];
  /**
   * Chaque planning touché, période terminée comprise, dans l'ordre servi (planning de saison, puis par date de début) :
   * séances de l'objet dans sa version en vigueur (à défaut chargée), autres lignes, « terminé ». Vide pour un créneau.
   */
  plans: DeletionImpactPlan[];
  /**
   * Les matchs qui désignent ce gymnase, quel que soit leur stade : tous redeviendront « à placer » à sa disparition.
   * `declaredFixtures` et `playedFixtures` en sont des sous-ensembles. Zéro hors gymnase.
   */
  placedFixtures: number;
  /** Parmi eux, ceux déjà déclarés à la fédération, à re-soumettre. */
  declaredFixtures: number;
  /** Parmi eux, ceux dont la date est passée. */
  playedFixtures: number;
  /** Lot 6, PR 2 : la suppression emporte quelque chose — la fenêtre demande d'écrire « supprimer », le serveur exige `confirmToken`. */
  strong: boolean;
  /** L'empreinte de cette annonce, renvoyée à la suppression (`?confirm=`). */
  confirmToken: string;
  /** Les séances verrouillées que la suppression d'un créneau emporte, sans doublon entre versions ; vide hors créneau. */
  lockedSessions: LockedSession[];
}
