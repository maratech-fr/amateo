import { useState } from "react";

import { Button } from "@/shared/components/ui/button";
import { Input } from "@/shared/components/ui/input";
import { Modal } from "@/shared/components/ui/modal";
import { Select } from "@/shared/components/ui/select";
import { TeamSelect } from "@/shared/components/ui/team-select";

import type { Competition, Fixture, HomeAway, PriorityTier } from "./api";
import type { Team } from "@/shared/structure/teams";
import { engagementsOf } from "./api/competitions";
import { useCreateFixture, useUpdateFixture } from "./queries";
import { MATCHES_TEXTS } from "./texts";

interface FixtureFormDialogProps {
  teams: Team[];
  tiers: PriorityTier[];
  competitions: Competition[];
  /** P1-4 PR E1 — edit mode: the fixture whose identity fields are being changed
   * (HOME and AWAY alike). The team is fixed — another team is another engagement,
   * delete + recreate. A manual date change KEEPS the placement (the manager IS
   * the decision; the diagnostic flags what the new date breaks). */
  fixture?: Fixture | null;
  onClose: () => void;
}

/**
 * Manual entry / edition of a fixture. A friendly lives in « Amicaux », the season's default
 * competition: its option sends that competition's id when the season serves it, else "" (the
 * server creates it) — never null.
 */
export function FixtureFormDialog({ teams, tiers, competitions, fixture = null, onClose }: FixtureFormDialogProps) {
  const createFixture = useCreateFixture();
  const updateFixture = useUpdateFixture();
  const editing = null !== fixture;
  const friendlyValue = competitions.find((c) => true === c.defaultFriendly)?.id ?? "";
  const [teamId, setTeamId] = useState(fixture?.teamId ?? teams[0]?.id ?? "");
  const [matchDate, setMatchDate] = useState(fixture?.matchDate ?? "");
  const [homeAway, setHomeAway] = useState<HomeAway>(fixture?.homeAway ?? "HOME");
  const [opponentLabel, setOpponentLabel] = useState(fixture?.opponentLabel ?? "");
  const [competitionId, setCompetitionId] = useState(fixture?.competitionId ?? friendlyValue);

  const valid = "" !== teamId && "" !== matchDate && "" !== opponentLabel.trim();
  const busy = createFixture.isPending || updateFixture.isPending;
  // Les matchs d'une compétition FBI viennent de la fédération : le serveur refuse d'en créer ou d'y en ranger un.
  const teamCompetitions = competitions.filter((c) => true !== c.defaultFriendly && "FBI" !== c.source && engagementsOf(c).some((engagement) => engagement.teamId === teamId));

  const submit = (): void => {
    if (!valid) {
      return;
    }
    const fields = { matchDate, homeAway, opponentLabel: opponentLabel.trim(), competitionId };
    if (editing) {
      updateFixture.mutate({ fixture, input: fields }, { onSuccess: onClose });
    } else {
      createFixture.mutate({ teamId, ...fields }, { onSuccess: onClose });
    }
  };

  const title = editing ? "Modifier le match" : "Nouveau match";
  return (
    <Modal
      label={title}
      title={title}
      onClose={onClose}
      footer={
        <>
          <Button variant="outline" size="sm" onClick={onClose}>
            Annuler
          </Button>
          <Button size="sm" disabled={!valid || busy} onClick={submit}>
            {editing ? "Enregistrer" : "Créer"}
          </Button>
        </>
      }
    >
      <div className="flex flex-col gap-3">
        <label className="flex flex-col gap-1 text-sm">
          <span className="text-muted-foreground">Équipe</span>
          <TeamSelect
            aria-label="Équipe"
            teams={teams}
            tiers={tiers}
            value={teamId}
            disabled={editing}
            onValueChange={(v) => {
              setTeamId(v);
              setCompetitionId(friendlyValue); // the old team's competition no longer applies: back to « Amicaux »
            }}
          />
        </label>

        <label className="flex flex-col gap-1 text-sm">
          <span className="text-muted-foreground">Date</span>
          <Input aria-label="Date" type="date" value={matchDate} onChange={(e) => setMatchDate(e.target.value)} />
        </label>

        <label className="flex flex-col gap-1 text-sm">
          <span className="text-muted-foreground">Domicile / Extérieur</span>
          <Select aria-label="Domicile ou extérieur" value={homeAway} onChange={(e) => setHomeAway(e.target.value as HomeAway)}>
            <option value="HOME">Domicile</option>
            <option value="AWAY">Extérieur</option>
          </Select>
        </label>

        <label className="flex flex-col gap-1 text-sm">
          <span className="text-muted-foreground">Adversaire</span>
          <Input aria-label="Adversaire" type="text" value={opponentLabel} onChange={(e) => setOpponentLabel(e.target.value)} placeholder="Nom de l'équipe adverse" />
        </label>

        <label className="flex flex-col gap-1 text-sm">
          <span className="text-muted-foreground">{MATCHES_TEXTS.fixtureCompetitionLabel}</span>
          <Select aria-label={MATCHES_TEXTS.fixtureCompetitionLabel} value={competitionId} onChange={(e) => setCompetitionId(e.target.value)}>
            <option value={friendlyValue}>{MATCHES_TEXTS.friendlyCompetitionOption}</option>
            {teamCompetitions.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </Select>
        </label>

        {editing && "PLACED" === fixture.status && "HOME" !== homeAway ? (
          <p className="text-xs text-warning">Passer ce match à l'extérieur libèrera son créneau — il quittera la grille.</p>
        ) : null}

      </div>
    </Modal>
  );
}
