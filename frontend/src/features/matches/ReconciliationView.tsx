import { ArrowLeft, CalendarPlus, FileWarning, Info, Radar } from "lucide-react";
import { useState } from "react";
import { useNavigate } from "react-router";

import { ReadOnlyFieldset } from "@/shared/components/ui/read-only-fieldset";
import { ManagerOnly } from "@/shared/session/ManagerOnly";
import { useCanManage } from "@/shared/session/queries";
import { ReadOnlyNotice } from "@/shared/session/ReadOnlyNotice";
import { StatusPill } from "@/shared/components/ui/badge";
import { Button } from "@/shared/components/ui/button";
import { EmptyState } from "@/shared/components/ui/empty-hint";
import { NoticeBanner } from "@/shared/components/ui/notice-banner";
import { TeamSelect } from "@/shared/components/ui/team-select";
import { toast } from "@/shared/stores/toastStore";

import type { PriorityTier, RencontreCreatable, RencontreCreation } from "./api";
import { type Team, useTeams } from "@/shared/structure/teams";
import { sortCreatable } from "./lib/creatableSort";
import { usePriorityTiers, useApplyFfbbRencontres } from "./queries";
import { useMatchesStore } from "./store";

/**
 * PR-3b (D3) — la vue d'INTÉGRATION des rencontres FFBB à créer. RMM-4 mêlait ici
 * l'arbitrage des écarts ; ces écarts vivent désormais PERSISTÉS sur les
 * rencontres (`Fixture.pendingDeviations`) et se traitent dans la file de l'onglet
 * Importer. Il ne reste donc ici qu'UN rôle : proposer à la création les
 * rencontres que la FFBB publie et que l'app n'a pas (souvent des amicaux), puis
 * « Intégrer » et renvoyer vers la file.
 *
 * Enfant de `MatchesLayout` (garde socle héritée). ZÉRO état serveur : la page vit
 * du payload porté EN MÉMOIRE (`store`). Arriver ici sans payload (accès
 * direct/refresh) est un « renvoi propre » vers la boucle.
 */
export function ReconciliationView() {
  const navigate = useNavigate();
  const payload = useMatchesStore((s) => s.reconciliation);
  const setReconciliation = useMatchesStore((s) => s.setReconciliation);
  const teams = useTeams();
  const tiers = usePriorityTiers();
  const applyFfbb = useApplyFfbbRencontres();
  // Un Membre lit les rencontres publiées : choix d'équipe en lecture, aucun « Intégrer ».
  const canManage = useCanManage();

  // rencontreId → teamId chosen for creation (missing/"" = not created).
  const [creationTeam, setCreationTeam] = useState<Record<string, string>>({});

  const backToLoop = (): void => {
    setReconciliation(null);
    void navigate("/matchs");
  };

  // Renvoi propre : pas de payload (accès direct / refresh / après abandon).
  if (null === payload) {
    return (
      <div className="flex flex-col gap-3">
        <ReadOnlyNotice />
        <EmptyState
          icon={FileWarning}
          title="Rien à examiner"
          description="Depuis Importer, relancez « Vérifier via le Canal FFBB » pour proposer les rencontres publiées absentes de l'app."
        />
        <Button variant="outline" size="sm" className="w-fit" onClick={() => void navigate("/matchs/importer")}>
          <ArrowLeft className="size-4" />
          Retour à Importer
        </Button>
      </div>
    );
  }

  // Ordre stable et lisible (date · heure · adversaire) — jamais l'ordre brut du backend.
  const creatable = sortCreatable(payload.creatable);

  // WYSIWYG: a line is created for exactly the team the select DISPLAYS — the
  // manager's pick, else the FFBB suggestion pre-fill, else « Ne pas créer » («»).
  const chosenTeam = (c: RencontreCreatable): string => creationTeam[c.rencontreId] ?? c.suggestedTeamId ?? "";
  const creations: RencontreCreation[] = creatable
    .map((c): RencontreCreation | null => {
      const teamId = chosenTeam(c);
      return "" === teamId ? null : { rencontreId: c.rencontreId, teamId };
    })
    .filter((c): c is RencontreCreation => null !== c);

  const nothingToApply = 0 === creations.length;

  const integrate = (): void => {
    applyFfbb.mutate(
      { decisions: [], creations },
      {
        onSuccess: (r) => {
          setReconciliation(null);
          toast.success(`${r.created} match${r.created > 1 ? "s" : ""} créé${r.created > 1 ? "s" : ""} depuis la FFBB.`);
          void navigate("/matchs/importer");
        },
      },
    );
  };

  return (
    <div className="flex flex-col gap-4">
      {/* Un Membre lit les rencontres publiées ; il n'intègre rien. */}
      <ReadOnlyNotice />
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
        <h2 className="text-base font-semibold">Rencontres publiées par la FFBB</h2>
        {/* Provenance — le gestionnaire sait toujours d'où vient ce qu'il regarde. */}
        <StatusPill variant="accent-solid" icon={<Radar className="size-3" aria-hidden="true" />}>
          Source : Canal FFBB
        </StatusPill>
      </div>

      {/* Bandeau d'honnêteté — INFO, pas alarme (role=status, ton accent). */}
      <NoticeBanner
        tone="accent"
        role="status"
        icon={<Info className="size-4" aria-hidden="true" />}
        message={
          <>
            Ce que la FFBB publie à cet instant — {formatFetchedAt(payload.fetchedAt)}. Une équipe absente ici peut avoir des matchs :
            la couverture fédérale n'est pas garantie. L'import FBI reste la référence.
          </>
        }
      />

      {/* Présents à la FFBB, absents de l'app — proposés à la création (jamais imposés). */}
      <ReadOnlyFieldset readOnly={!canManage}>
      <CreatableSection
        creatable={creatable}
        teams={teams.data ?? []}
        tiers={tiers.data ?? []}
        creationTeam={creationTeam}
        onPick={(rencontreId, teamId) => setCreationTeam((prev) => ({ ...prev, [rencontreId]: teamId }))}
      />
      </ReadOnlyFieldset>

      {/* Barre sticky : l'ACTION d'écriture + l'abandon. */}
      <div className="sticky bottom-0 flex flex-wrap items-center justify-end gap-2 border-t border-border bg-card/95 py-3 backdrop-blur">
        <Button variant="ghost" size="sm" onClick={backToLoop}>
          Abandonner
        </Button>
        <ManagerOnly>
          <Button size="sm" disabled={applyFfbb.isPending || nothingToApply} onClick={integrate}>
            {applyFfbb.isPending ? "Intégration…" : "Intégrer"}
          </Button>
        </ManagerOnly>
      </div>
    </div>
  );
}

/** Presents the FFBB rencontres absent of the app, one row + TeamSelect each. */
function CreatableSection({
  creatable,
  teams,
  tiers,
  creationTeam,
  onPick,
}: {
  creatable: RencontreCreatable[];
  teams: Team[];
  tiers: PriorityTier[];
  creationTeam: Record<string, string>;
  onPick: (rencontreId: string, teamId: string) => void;
}) {
  return (
    <div className="flex flex-col gap-2">
      <div className="flex items-center gap-2">
        <CalendarPlus className="size-4 text-muted-foreground" aria-hidden="true" />
        <h3 className="text-sm font-medium">Présents à la FFBB, absents de l'app</h3>
      </div>
      {creatable.length > 0 ? (
        <p className="text-xs text-muted-foreground">
          Souvent des amicaux — choisissez l'équipe pour les créer, laissez « Ne pas créer » pour ignorer.
        </p>
      ) : null}
      {0 === creatable.length ? (
        <EmptyState
          icon={CalendarPlus}
          title="Rien à ajouter"
          description="La FFBB ne publie rien que vous n'ayez déjà. Ce n'est pas une erreur — sa couverture n'est simplement pas garantie."
        />
      ) : (
        <ul className="flex flex-col gap-2">
          {creatable.map((c) => {
            const chosen = creationTeam[c.rencontreId] ?? c.suggestedTeamId ?? "";
            return (
              <li key={c.rencontreId} className="flex flex-col gap-2 rounded-md border border-border bg-card p-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex flex-col gap-0.5 text-sm">
                  <span className="font-medium">
                    {"HOME" === c.homeAway ? "Domicile" : "Extérieur"} vs {c.opponentLabel}
                  </span>
                  <span className="text-xs text-muted-foreground">
                    {formatDate(c.date)}
                    {null !== c.kickoff ? ` · ${c.kickoff}` : ""}
                    {"" !== c.competitionNom ? ` · ${c.competitionNom}` : ""}
                    {null !== c.venueLabel ? ` · ${c.venueLabel}` : ""}
                  </span>
                </div>
                <div className="w-full sm:w-56">
                  <TeamSelect
                    aria-label={`Créer le match vs ${c.opponentLabel} pour l'équipe`}
                    teams={teams}
                    tiers={tiers}
                    placeholder="Ne pas créer"
                    value={chosen}
                    onValueChange={(v) => onPick(c.rencontreId, v)}
                  />
                </div>
              </li>
            );
          })}
        </ul>
      )}
    </div>
  );
}

/** « 27 août 2026 » from an ISO date. */
function formatDate(iso: string): string {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString("fr-FR", { day: "numeric", month: "long", year: "numeric" });
}

/** « 27 août 2026 à 14:05 » from an ISO datetime — the honesty banner instant. */
function formatFetchedAt(iso: string): string {
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString("fr-FR", { day: "numeric", month: "long", hour: "2-digit", minute: "2-digit" });
}
