import type { ReactNode } from "react";

import { useCanWrite } from "./canWrite";
import { useCanManage } from "./queries";

/**
 * Un geste d'ÉCRITURE réservé aux gestionnaires : rendu tel quel pour un gestionnaire, MASQUÉ
 * (absent du DOM, jamais grisé) pour un Membre. Affichage seul — le serveur refuse de toute façon
 * (403) ; on évite seulement de proposer un geste voué à l'échec.
 */
export function ManagerOnly({ children }: { children: ReactNode }): ReactNode {
  return useCanManage() ? children : null;
}

/**
 * Un geste d'ÉCRITURE dans la saison de travail : comme {@link ManagerOnly}, et masqué aussi quand
 * la saison est archivée (`useCanWrite`). Pour les éditeurs de la structure d'une saison ; un geste
 * qui ne dépend pas de la saison (réglages du club, membres) reste sous `ManagerOnly`.
 */
export function SeasonWriteOnly({ children }: { children: ReactNode }): ReactNode {
  return useCanWrite() ? children : null;
}
