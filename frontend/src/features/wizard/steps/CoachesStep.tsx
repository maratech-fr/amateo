import { PeopleEditor } from "@/features/structure/PeopleEditor";

import { useWizardStore } from "../store";
import { ReadonlyCoaches } from "./StructureSummary";

/**
 * Étape Coachs : le planning de saison monte l'éditeur de « Structure du club » ; une période
 * lit les coachs sans les modifier.
 */
export function CoachesStep() {
  const periodMode = useWizardStore((s) => s.mode === "period");
  if (periodMode) {
    return <ReadonlyCoaches />;
  }
  return <PeopleEditor canDelete />;
}
