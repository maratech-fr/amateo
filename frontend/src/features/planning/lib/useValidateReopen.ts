import { useMemo, useState } from "react";
import type { NavigateFunction } from "react-router";

import { readFailed, readLoading } from "@/shared/lib/readState";

import { useValidateImpact, useValidateSchedule } from "../queries";

/**
 * Validation — le cœur du lifecycle : l'état de la modale, la mutation, l'impact de dépointage et
 * `validate()`. « Rouvrir » n'existe plus (lot 6) : la sortie de la version en vigueur est
 * « Retravailler », porté par la page. Entrées en paramètres individuels.
 * ⚠ `actionBusy` est recomposé au CALL-SITE depuis les mutations retournées (deleteMutation et
 * regenerateFromMutation restent en page).
 */
export function useValidateReopen(validScheduleId: string | null, navigate: NavigateFunction) {
  const validateMutation = useValidateSchedule();
  const [validateOpen, setValidateOpen] = useState(false);
  // P2-52 — l'impact de dépointage de la validation, interrogé UNIQUEMENT quand la modale « Valider »
  // est ouverte (le geste est envisagé). N=0 → l'annonce ne s'affiche pas ; N>0 → le confirm gagne
  // l'avertissement « salle perdue » ; en vol / échec → le bouton Valider reste désactivé.
  const validateImpactQuery = useValidateImpact(validateOpen ? validScheduleId : null);
  const orphanImpact = useMemo(
    () => ({
      orphanCount: validateImpactQuery.data?.orphanedFixtures ?? 0,
      declaredCount: validateImpactQuery.data?.declaredOrphanedFixtures ?? 0,
      loading: readLoading(validateImpactQuery),
      failed: readFailed(validateImpactQuery),
      onRetry: () => void validateImpactQuery.refetch(),
    }),
    [validateImpactQuery],
  );

  // Lot 5 — ce que la validation change par rapport au planning en vigueur, lu sur la même annonce, pour
  // information : valider ne supprime aucun planning de période et n'exige aucun jeton (ADR-0008).
  const announcement = useMemo(() => {
    const data = validateImpactQuery.data;
    return undefined === data ? null : { changes: data.changes ?? [], coachChanges: data.coachChanges ?? [] };
  }, [validateImpactQuery.data]);
  const validate = () => {
    if (!validScheduleId) {
      return;
    }
    validateMutation.mutate(
      { id: validScheduleId },
      {
        onSuccess: () => {
          setValidateOpen(false);
          // Validated → land on /planning, the screen of the version IN FORCE. Valider
          // est la SORTIE de l'espace de travail (l'étape Génération du wizard) : le socle
          // validé devient la version en vigueur, et /planning en porte le badge de statut
          // et « Retravailler » (lot 5).
          navigate("/planning");
        },
      },
    );
  };

  return { validateOpen, setValidateOpen, validateMutation, orphanImpact, announcement, validate };
}
