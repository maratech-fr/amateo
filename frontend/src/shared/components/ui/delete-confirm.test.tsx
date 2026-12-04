import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";

import { DeleteConfirm } from "./delete-confirm";

describe("DeleteConfirm", () => {
  const impact = (over = {}) => ({ blocked: false, reason: null, lines: [], plans: [], placedFixtures: 0, declaredFixtures: 0, playedFixtures: 0, strong: false, confirmToken: "", lockedSessions: [], ...over });

  /**
   * Lot 6, PR 2 (ligne 9 du plan) — une suppression FORTE (le serveur dit `strong`) ne se confirme qu'après avoir écrit
   * « supprimer » ; la confirmation renvoie le jeton de l'annonce affichée, que le serveur exige
   * (jumeau serveur : `backend/tests/Api/StrongDeletionTest.php`).
   */
  it("une suppression forte n'est confirmable qu'une fois « supprimer » écrit, et confirme avec le jeton de l'annonce", async () => {
    const user = userEvent.setup();
    const onConfirm = vi.fn();
    render(
      <DeleteConfirm
        open
        entityName="SM1"
        impact={impact({ strong: true, confirmToken: "jeton-sm1", lines: [{ key: "team_fixture", count: 3, one: "match", many: "matchs" }] })}
        onConfirm={onConfirm}
        onCancel={vi.fn()}
      />,
    );

    const confirm = screen.getByRole("button", { name: "Supprimer" });
    expect(confirm).toBeDisabled();
    await user.type(screen.getByRole("textbox"), "supprime");
    expect(confirm).toBeDisabled();
    await user.type(screen.getByRole("textbox"), "r");
    expect(confirm).toBeEnabled();
    await user.click(confirm);
    expect(onConfirm).toHaveBeenCalledWith("jeton-sm1");
  });

  /** Lot 6, PR 2 (détail tranché 2) — une suppression qui n'emporte rien se confirme d'un clic, sans mot à écrire. */
  it("une suppression simple n'a pas de mot à écrire : confirmer est permis d'emblée", async () => {
    const onConfirm = vi.fn();
    render(<DeleteConfirm open entityName="Lou" impact={impact({ strong: false, confirmToken: "jeton-lou" })} onConfirm={onConfirm} onCancel={vi.fn()} />);

    expect(screen.queryByRole("textbox")).not.toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "Supprimer" }));
    expect(onConfirm).toHaveBeenCalledOnce();
  });

  /**
   * Bulle, PR 2 (ligne 9 du plan, ADR-0008 décision 4) — avant une suppression, la fenêtre liste CHAQUE planning touché
   * servi par le serveur (`plans`), période terminée comprise et dite terminée ; elle ne parle plus du seul planning
   * « en vigueur ». La liste vient du serveur (jumeau : `backend/tests/Integration/Service/DeletionImpactParityTest.php`).
   */
  it("liste chaque planning touché servi par le serveur, une période terminée dite terminée", () => {
    render(
      <DeleteConfirm
        open
        entityName="Gymnase Nord"
        impact={impact({
          plans: [
            { planId: "p-season", name: "Planning de la saison", finished: false, sessions: 6, settings: 1, rules: 0 },
            { planId: "p-feb", name: "Vacances de février", finished: false, sessions: 2, settings: 0, rules: 0 },
            { planId: "p-xmas", name: "Vacances de Noël", finished: true, sessions: 3, settings: 0, rules: 0 },
          ],
        })}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );

    const christmas = screen.getByText(/Vacances de Noël/);
    const february = screen.getByText(/Vacances de février/);
    expect(screen.getByText(/Planning de la saison/).closest("li")).not.toBeNull();
    expect(christmas.closest("li")?.textContent).toMatch(/terminé/);
    expect(february.closest("li")?.textContent).not.toMatch(/terminé/);
    expect(screen.queryByText(/en vigueur/)).not.toBeInTheDocument();
  });

  /**
   * P3-16 — les comptes ET les libellés viennent du serveur : une famille ajoutée à la
   * cascade s'affiche d'office, au lieu de disparaître faute de traduction côté écran.
   */
  it("affiche l'impact SERVEUR et l'alerte fédération", () => {
    render(
      <DeleteConfirm
        open
        entityName="Matéo"
        impact={impact({
          lines: [{ key: "venue_slot", count: 12, one: "créneau de disponibilité", many: "créneaux de disponibilité" }],
          placedFixtures: 5,
          declaredFixtures: 2,
        })}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );

    expect(screen.getByText(/12 créneaux de disponibilité/)).toBeInTheDocument();
    // P4-270 — les matchs placés redeviennent « à placer », dont le sous-ensemble déclaré.
    expect(screen.getByText(/5 matchs prévus dans ce gymnase/)).toBeInTheDocument();
    expect(screen.getByText(/déjà déclarés/)).toBeInTheDocument();
  });

  it("P4-270 — au singulier, accorde « match placé »/« redeviendra » et « déjà déclaré »", () => {
    render(
      <DeleteConfirm
        open
        entityName="Gymnase A"
        impact={impact({ placedFixtures: 1, declaredFixtures: 1 })}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );
    expect(screen.getByText(/1 match prévu dans ce gymnase redeviendra/)).toBeInTheDocument();
    expect(screen.getByText(/Dont 1 déjà déclaré,/)).toBeInTheDocument();
  });

  it("P4-270 — des matchs placés mais AUCUN déclaré : la phrase « à placer » sans la mention fédération", () => {
    render(
      <DeleteConfirm
        open
        entityName="Gymnase A"
        impact={impact({ placedFixtures: 3, declaredFixtures: 0 })}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );
    expect(screen.getByText(/3 matchs prévus dans ce gymnase redeviendront/)).toBeInTheDocument();
    expect(screen.queryByText(/déclaré/)).not.toBeInTheDocument();
  });

  it("P4-270 — la phrase placedFixtures REMPLACE la puce cascade venue_fixture (une seule mention des matchs)", () => {
    render(
      <DeleteConfirm
        open
        entityName="Gymnase A"
        impact={impact({
          lines: [
            { key: "venue_slot", count: 3, one: "créneau de disponibilité", many: "créneaux de disponibilité" },
            { key: "venue_fixture", count: 5, one: "match qui perdra sa salle", many: "matchs qui perdront leur salle" },
          ],
          placedFixtures: 5,
          declaredFixtures: 2,
        })}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );
    // La phrase dédiée est là…
    expect(screen.getByText(/5 matchs prévus dans ce gymnase/)).toBeInTheDocument();
    expect(screen.getByText(/déjà déclarés/)).toBeInTheDocument();
    // …et la puce cascade des mêmes matchs a DISPARU (pas de redite).
    expect(screen.queryByText(/qui perdront leur salle/)).not.toBeInTheDocument();
    // Les AUTRES puces de cascade restent.
    expect(screen.getByText("3 créneaux de disponibilité")).toBeInTheDocument();
  });

  it("P4-270 — zéro match placé : aucune phrase de matchs", () => {
    render(<DeleteConfirm open entityName="SM1" impact={impact({ placedFixtures: 0, declaredFixtures: 0 })} onConfirm={vi.fn()} onCancel={vi.fn()} />);
    expect(screen.queryByText(/dans ce gymnase/)).not.toBeInTheDocument();
    expect(screen.queryByText(/déclaré/)).not.toBeInTheDocument();
  });

  it("n'offre PAS de confirmer tant que l'impact n'a pas répondu — ni quand le serveur refusera", async () => {
    const onConfirm = vi.fn();
    const { rerender } = render(<DeleteConfirm open entityName="Matéo" impactLoading onConfirm={onConfirm} onCancel={vi.fn()} />);
    await userEvent.click(screen.getByRole("button", { name: "Supprimer" }));
    expect(onConfirm).not.toHaveBeenCalled();

    // Périmètre engagé : le geste rendrait 409 — on l'annonce au lieu de l'offrir.
    rerender(
      <DeleteConfirm
        open
        entityName="SM1"
        impact={impact({ blocked: true, reason: "Cette équipe joue en compétition." })}
        onConfirm={onConfirm}
        onCancel={vi.fn()}
      />,
    );
    expect(screen.getByText(/joue en compétition/)).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "Supprimer" }));
    expect(onConfirm).not.toHaveBeenCalled();
  });

  it("ne présente JAMAIS un impact inconnu comme un impact vide", () => {
    render(<DeleteConfirm open entityName="Matéo" impactFailed onConfirm={vi.fn()} onCancel={vi.fn()} />);

    expect(screen.getByText(/Impossible de vérifier/)).toBeInTheDocument();
  });

  it("lists only the non-zero impact lines, pluralised", () => {
    render(
      <DeleteConfirm
        open
        entityName="SM1"
        impact={impact({
          lines: [
            { key: "team_reservation", count: 2, one: "créneau réservé", many: "créneaux réservés" },
            { key: "team_coach", count: 1, one: "coach lié", many: "coachs liés" },
          ],
        })}
        onConfirm={vi.fn()}
        onCancel={vi.fn()}
      />,
    );
    expect(screen.getByRole("dialog", { name: /Supprimer .*SM1/ })).toBeInTheDocument();
    expect(screen.getByText("2 créneaux réservés")).toBeInTheDocument();
    expect(screen.getByText("1 coach lié")).toBeInTheDocument();
    // Une ligne à zéro n'existe pas : le serveur ne l'émet pas (P3-16), la modale n'a plus
    // rien à filtrer — elle affiche ce qu'on lui donne.
    expect(screen.queryByText(/coach-joueur/)).not.toBeInTheDocument();
    // The permanence caution shows EVEN with collateral (the dangerous case).
    expect(screen.getByText(/Cette action est définitive/)).toBeInTheDocument();
  });

  it("always warns it is definitive, even when nothing is linked", () => {
    render(<DeleteConfirm open entityName="Gymnase A" impact={impact()} onConfirm={vi.fn()} onCancel={vi.fn()} />);
    expect(screen.getByText(/Cette action est définitive/)).toBeInTheDocument();
    expect(screen.queryByRole("list")).not.toBeInTheDocument();
  });

  it("names period-plan reservations in the caution when affectsPeriodPlans is set", () => {
    render(<DeleteConfirm open entityName="SM1" affectsPeriodPlans impact={impact()} onConfirm={vi.fn()} onCancel={vi.fn()} />);
    expect(screen.getByText(/plannings de période/)).toBeInTheDocument();
  });

  it("wires confirm and cancel", async () => {
    const onConfirm = vi.fn();
    const onCancel = vi.fn();
    render(<DeleteConfirm open entityName="X" impact={impact()} onConfirm={onConfirm} onCancel={onCancel} />);
    await userEvent.click(screen.getByRole("button", { name: "Supprimer" }));
    expect(onConfirm).toHaveBeenCalledOnce();
    await userEvent.click(screen.getByRole("button", { name: "Annuler" }));
    expect(onCancel).toHaveBeenCalledOnce();
  });
});
