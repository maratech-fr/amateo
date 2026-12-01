import { useCanManage, useWorkingSeason } from "./queries";

/**
 * « Ce compte peut-il écrire dans la saison de travail ? » : gestionnaire (`useCanManage`) ET saison
 * non archivée. Une saison quittée se consulte : le serveur y refuse l'écriture (409), l'écran n'en
 * propose aucun geste — un gestionnaire y voit ce que voit un Membre. Affichage seul.
 */
export function useCanWrite(): boolean {
  const canManage = useCanManage();
  const readonly = true === useWorkingSeason()?.isReadonly;
  return canManage && !readonly;
}
