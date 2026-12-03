import { useWizardStore } from "../store";
import { WIZARD_TEXTS } from "../texts";
import { StructureLink } from "./StructureLink";
import { ReadonlyCoaches } from "./StructureSummary";

/**
 * Étape Coachs : les coachs se lisent dans tous les plannings. Planning de saison (lot 11) : ajouter, modifier,
 * supprimer un coach se fait dans « Structure du club », où l'étape mène.
 */
export function CoachesStep() {
  const periodMode = useWizardStore((s) => s.mode === "period");
  if (periodMode) {
    return <ReadonlyCoaches />;
  }
  return (
    <>
      <StructureLink lead={WIZARD_TEXTS.coachStructureLinkLead} />
      <ReadonlyCoaches season />
    </>
  );
}
