import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";

import { listboxTrigger, openListbox, pickListboxOption } from "@/test/pickListboxOption";

import type { Fixture, TeamMatchHabit, VenueClosure, VenueMatchWindow } from "./api";
import type { Venue } from "@/shared/structure/venues";
import type { EnvelopeResult } from "./lib/envelope";
import { PlacementPanel } from "./PlacementPanel";
import { MATCHES_TEXTS } from "./texts";

const fixture: Fixture = {
  id: "fx-1",
  teamId: "team-1",
  seasonId: "s",
  // Match de compétition par défaut : les gardes DURES (enveloppe, fenêtre
  // d'accès) s'appliquent. Un amical (competitionId null) les assouplit — testé
  // à part (P4-193).
  competitionId: "comp-1",
  matchDate: "2026-10-03", // a Saturday
  homeAway: "HOME",
  opponentLabel: "Voisins",
  status: "UNPLACED",
  venueId: null,
  kickoffTime: null,
  externalRef: null,
  fbiVenueLabel: null,
  placementSource: null,
  unplacedReason: null,
  neutralGround: false,
  reviewState: "NEW" as const,
  reviewedAt: null,
  pendingDeviations: [],
  ffbbRencontreId: null, opponentOrganismeCode: null, opponentTeamKey: null, suggestedVenueId: null,
};
const venues: Venue[] = [
  { id: "venue-1", name: "Gymnase Alpha", color: null, externalLabels: [], canSplit: false },
  { id: "venue-2", name: "Gymnase Beta", color: null, externalLabels: [], canSplit: false },
];

// Mapped envelope: 14:00 is inside, 20:00 is outside.
const mappedEnvelope: EnvelopeResult = {
  mapped: true,
  windows: [{ id: "w", league: "AURA", category: "U13", level: "DEPARTEMENTAL", gender: null, dayOfWeek: 6, kickoffMin: "13:00", kickoffMax: "18:00" }],
  dayOk: true,
  timeOk: (k) => "14:00" === k,
  holiday: false,
};
const openEnvelope: EnvelopeResult = { mapped: false, windows: [], dayOk: false, timeOk: () => false, holiday: false };

interface Overrides {
  matchWindows?: VenueMatchWindow[];
  closures?: VenueClosure[];
  /** PR2 — les dates `Y-m-d` fériées (feed GET /api/public-holidays) portées par les gardes. */
  holidays?: string[];
  guardState?: "loading" | "failed" | "ready";
  retry?: () => void;
  habits?: TeamMatchHabit[];
  fixture?: Fixture;
  onUnplace?: () => void;
  onToggleLock?: () => void;
  onStartSwap?: () => void;
  onEdit?: () => void;
  onDelete?: () => void;
  onSubmit?: () => void;
  onReopen?: () => void;
}

function renderPanel(envelope: EnvelopeResult, onPlace = vi.fn(), overrides: Overrides = {}) {
  render(
    <PlacementPanel
      matchMinutes={90}
      conflicts={[]}
      fixture={overrides.fixture ?? fixture}
      venues={venues}
      guards={{
        state: overrides.guardState ?? "ready",
        matchWindows: overrides.matchWindows ?? [],
        closures: overrides.closures ?? [],
        holidays: overrides.holidays ?? [],
        retry: overrides.retry ?? vi.fn(),
      }}
      habits={overrides.habits ?? []}
      teamLabel="U13"
      categoryLabel="U13"
      envelope={envelope}
      busy={false}
      onClose={vi.fn()}
      onPlace={onPlace}
      onUnplace={overrides.onUnplace ?? vi.fn()}
      onToggleLock={overrides.onToggleLock ?? vi.fn()}
      onStartSwap={overrides.onStartSwap ?? vi.fn()}
      onEdit={overrides.onEdit ?? vi.fn()}
      onDelete={overrides.onDelete ?? vi.fn()}
      onSubmit={overrides.onSubmit ?? vi.fn()}
      onReopen={overrides.onReopen ?? vi.fn()}
    />,
  );
  return onPlace;
}

describe("PlacementPanel — rappel de la raison venue_lost (P2-52)", () => {
  it("rappelle « le gymnase n'est plus affilié » tourné vers le prochain geste", () => {
    renderPanel(openEnvelope, vi.fn(), { fixture: { ...fixture, unplacedReason: "venue_lost" } });
    expect(screen.getByText(/Le gymnase n'est plus affilié au club — choisissez-en un autre\./)).toBeInTheDocument();
  });

  it("ne rappelle rien quand le match n'a pas perdu sa salle (falsification)", () => {
    renderPanel(openEnvelope, vi.fn(), { fixture: { ...fixture, unplacedReason: null } });
    expect(screen.queryByText(/n'est plus affilié au club/)).toBeNull();
  });
});

describe("PlacementPanel", () => {
  it("warns but no longer blocks a manual placement out of the league envelope (P4-272 ①)", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(mappedEnvelope);

    await pickListboxOption(user, "Gymnase", "Gymnase Alpha");
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "20:00");

    // L'avertissement reste visible…
    expect(screen.getByText(/Hors fenêtre autorisée/)).toBeInTheDocument();
    // …mais la pose n'est plus bloquée (le gestionnaire assume, le radar signale).
    const place = screen.getByRole("button", { name: "Placer" });
    expect(place).toBeEnabled();
    await user.click(place);
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-1", kickoffTime: "20:00" });
  });

  it("allows and emits a placement inside the envelope", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(mappedEnvelope);

    await pickListboxOption(user, "Gymnase", "Gymnase Alpha");
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "14:00");

    const place = screen.getByRole("button", { name: "Placer" });
    expect(place).toBeEnabled();
    await user.click(place);
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-1", kickoffTime: "14:00" });
  });

  it("never blocks an unmapped team (advisory only)", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope);

    await pickListboxOption(user, "Gymnase", "Gymnase Alpha");
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "23:00");

    expect(screen.getByRole("button", { name: "Placer" })).toBeEnabled();
    await user.click(screen.getByRole("button", { name: "Placer" }));
    expect(onPlace).toHaveBeenCalledOnce();
  });

  // ── Capacity guards (P1-4 PR B) ──────────────────────────────────────────

  it("only offers match venues once the club declared windows, and blocks outside them", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), {
      // venue-1 is a match venue on Saturdays 14:00-18:00; venue-2 is training-only.
      matchWindows: [{ id: "w1", venueId: "venue-1", dayOfWeek: 6, appliesOnPublicHolidays: false, openingDate: null, label: null, startTime: "14:00", endTime: "18:00" }],
    });

    // The selector masks the CHOICE: training-only venue-2 is not offered (open the listbox to see).
    const list = await openListbox(user, "Gymnase");
    expect(within(list).queryByRole("option", { name: "Gymnase Beta" })).not.toBeInTheDocument();
    await user.click(within(list).getByRole("option", { name: "Gymnase Alpha" }));
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "20:00");
    expect(screen.getByText(/Hors des accès match de ce jour \(14:00 – 18:00\)/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Placer" })).toBeDisabled();
    expect(onPlace).not.toHaveBeenCalled();
  });

  it("blocks a day without any access window on the venue", async () => {
    const user = userEvent.setup();
    // Sunday-only window; the fixture is on a Saturday.
    renderPanel(openEnvelope, vi.fn(), {
      matchWindows: [{ id: "w1", venueId: "venue-1", dayOfWeek: 7, appliesOnPublicHolidays: false, openingDate: null, label: null, startTime: "09:00", endTime: "18:00" }],
    });

    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "14:00");
    expect(screen.getByText(/Pas d'accès match le sam\. 3 oct\./)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Placer" })).toBeDisabled();
  });

  it("prefills venue and kickoff from the team's habit of that weekday — guards stay sovereign", async () => {
    // Saturday habit 15:30 at venue-2: both fields prefilled, hint shown.
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), {
      habits: [{ id: "h1", teamId: "team-1", dayOfWeek: 6, kickoffTime: "15:30", venueId: "venue-2", week: "A" }],
    });

    expect(screen.getByText(/Habitude : 15:30 · Gymnase Beta/)).toBeInTheDocument();
    expect(listboxTrigger("Gymnase")).toHaveTextContent("Gymnase Beta");
    expect(screen.getByLabelText("Heure de coup d'envoi")).toHaveValue("15:30");

    await user.click(screen.getByRole("button", { name: "Placer" }));
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-2", kickoffTime: "15:30" });
  });

  // Adapté de l'indisponibilité séparée (retirée, plan fermetures C1) vers la FERMETURE du calendrier,
  // seul fait saisi désormais : sans aucune fenêtre d'accès, la liste reste complète, le gymnase
  // fermé à la date du match est grisé (non choisissable) et l'autre reste plaçable.
  it("blocks a venue closed by the calendar and keeps the full list when no window exists", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), {
      // No window anywhere (club has not adopted the data) → full list, no
      // window guard — but the calendar closure still bites.
      closures: [{ id: "c1", venueId: "venue-1", title: "travaux", startDate: "2026-10-01", endDate: "2026-10-05" }],
    });

    const list = await openListbox(user, "Gymnase");
    expect(within(list).getByRole("option", { name: "Gymnase Beta" })).toBeInTheDocument();
    expect(within(list).getByRole("option", { name: /Gymnase Alpha/ })).toHaveAttribute("aria-disabled", "true");

    // The other venue stays placeable.
    await user.click(within(list).getByRole("option", { name: "Gymnase Beta" }));
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "14:00");
    expect(screen.getByRole("button", { name: "Placer" })).toBeEnabled();
    await user.click(screen.getByRole("button", { name: "Placer" }));
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-2", kickoffTime: "14:00" });
  });

  // ── Amical : placement libre hors créneau (P4-193) ───────────────────────

  const friendly: Fixture = { ...fixture, competitionId: null, competitionType: "FRIENDLY" };

  it("un amical hors fenêtre d'accès : avertissement NEUTRE, bouton ACTIF (placement libre)", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), {
      fixture: friendly,
      matchWindows: [{ id: "w1", venueId: "venue-1", dayOfWeek: 6, appliesOnPublicHolidays: false, openingDate: null, label: null, startTime: "14:00", endTime: "18:00" }],
    });

    const list = await openListbox(user, "Gymnase");
    await user.click(within(list).getByRole("option", { name: "Gymnase Alpha" }));
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "20:00");

    expect(screen.getByText("Amical hors créneau match — placement libre.")).toBeInTheDocument();
    // Jamais le message dur d'une compétition.
    expect(screen.queryByText(/Hors des accès match de ce jour/)).toBeNull();
    const place = screen.getByRole("button", { name: "Placer" });
    expect(place).toBeEnabled();
    await user.click(place);
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-1", kickoffTime: "20:00" });
  });

  it("un championnat hors fenêtre reste BLOQUÉ (contraste avec l'amical)", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), {
      fixture: { ...fixture, competitionId: "comp-1" },
      matchWindows: [{ id: "w1", venueId: "venue-1", dayOfWeek: 6, appliesOnPublicHolidays: false, openingDate: null, label: null, startTime: "14:00", endTime: "18:00" }],
    });

    const list = await openListbox(user, "Gymnase");
    await user.click(within(list).getByRole("option", { name: "Gymnase Alpha" }));
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "20:00");

    expect(screen.getByText(/Hors des accès match de ce jour \(14:00 – 18:00\)/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Placer" })).toBeDisabled();
    expect(onPlace).not.toHaveBeenCalled();
  });

  // Adapté de l'indisponibilité (retirée, C1) vers la fermeture du calendrier : même pour un amical
  // (placement libre hors créneau), un gymnase FERMÉ à la date du match reste le refus dur pour tous.
  it("un gymnase fermé par le calendrier bloque même un amical (le seul refus dur pour tous)", async () => {
    const user = userEvent.setup();
    renderPanel(openEnvelope, vi.fn(), {
      fixture: friendly,
      closures: [{ id: "c1", venueId: "venue-1", title: "travaux", startDate: "2026-10-01", endDate: "2026-10-05" }],
    });

    const list = await openListbox(user, "Gymnase");
    expect(within(list).getByRole("option", { name: /Gymnase Alpha/ })).toHaveAttribute("aria-disabled", "true");
    expect(within(list).getByText(/Fermée du .* au .* — travaux/)).toBeInTheDocument();
  });

  it("l'enveloppe ligue ne bloque JAMAIS un amical (mapped + hors fenêtre → bouton actif)", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(mappedEnvelope, vi.fn(), { fixture: friendly });

    await pickListboxOption(user, "Gymnase", "Gymnase Alpha");
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "20:00"); // hors enveloppe mappée

    const place = screen.getByRole("button", { name: "Placer" });
    expect(place).toBeEnabled();
    await user.click(place);
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-1", kickoffTime: "20:00" });
  });

  // ── Manual loop (P1-4 PR E1) ─────────────────────────────────────────────

  const placedFixture: Fixture = { ...fixture, status: "PLACED", venueId: "venue-1", kickoffTime: "16:00", placementSource: "MANUAL" };

  it("on a placed match the main action is Déplacer, disabled while nothing changed", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), { fixture: placedFixture });

    const move = screen.getByRole("button", { name: "Déplacer" });
    expect(move).toBeDisabled(); // unchanged placement — nothing to move

    await user.clear(screen.getByLabelText("Heure de coup d'envoi"));
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "18:00");
    expect(move).toBeEnabled();
    await user.click(move);
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-1", kickoffTime: "18:00" });
  });

  it("offers Dé-placer, swap and lock-toggle on a placed match", async () => {
    const user = userEvent.setup();
    const onUnplace = vi.fn();
    const onStartSwap = vi.fn();
    renderPanel(openEnvelope, vi.fn(), { fixture: placedFixture, onUnplace, onStartSwap });

    await user.click(screen.getByRole("button", { name: "Dé-placer" }));
    expect(onUnplace).toHaveBeenCalledOnce();
    await user.click(screen.getByRole("button", { name: "Échanger avec…" }));
    expect(onStartSwap).toHaveBeenCalledOnce();
  });

  it("shows « Rendre au système » on a manual anchor", async () => {
    const user = userEvent.setup();
    const onToggleLock = vi.fn();
    renderPanel(openEnvelope, vi.fn(), { fixture: placedFixture, onToggleLock });
    await user.click(screen.getByRole("button", { name: "Rendre au système" }));
    expect(onToggleLock).toHaveBeenCalledOnce();
  });

  it("shows « Verrouiller » on a SOLVER placement", () => {
    renderPanel(openEnvelope, vi.fn(), { fixture: { ...placedFixture, placementSource: "SOLVER" } });
    expect(screen.getByRole("button", { name: "Verrouiller" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Rendre au système" })).not.toBeInTheDocument();
  });

  it("deletes only after the confirmation dialog", async () => {
    const user = userEvent.setup();
    const onDelete = vi.fn();
    renderPanel(openEnvelope, vi.fn(), { fixture: placedFixture, onDelete });

    await user.click(screen.getByRole("button", { name: "Supprimer" }));
    expect(onDelete).not.toHaveBeenCalled(); // the dialog gates the gesture
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText(/Supprimer le match contre/)).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Supprimer" }));
    expect(onDelete).toHaveBeenCalledOnce();
  });

  // Lot 6, restes A2 : le serveur refuse toute modification à la main d'un match suivi par la fédération ; l'écran
  // n'offre donc plus « Modifier » sur lui, « Supprimer » reste. Critère unique : `fbiTracked`.
  it.each([
    { fbiTracked: true, editable: false },
    { fbiTracked: false, editable: true },
  ])("un match avec fbiTracked=$fbiTracked offre « Modifier » : $editable, et « Supprimer » toujours", ({ fbiTracked, editable }) => {
    renderPanel(openEnvelope, vi.fn(), { fixture: { ...placedFixture, fbiTracked } });
    const edit = screen.queryByRole("button", { name: MATCHES_TEXTS.panelEdit });
    if (editable) {
      expect(edit).toBeInTheDocument();
    } else {
      expect(edit).not.toBeInTheDocument();
    }
    expect(screen.getByRole("button", { name: MATCHES_TEXTS.panelDelete })).toBeInTheDocument();
  });

  // ── Weekly loop close (RMM-1 PR 1) ───────────────────────────────────────

  it("offers « Marquer saisi dans FBI » on a placed match and emits onSubmit", async () => {
    const user = userEvent.setup();
    const onSubmit = vi.fn();
    renderPanel(openEnvelope, vi.fn(), { fixture: placedFixture, onSubmit });

    const submit = screen.getByRole("button", { name: "Marquer saisi dans FBI" });
    await user.click(submit);
    expect(onSubmit).toHaveBeenCalledOnce();
  });

  // Lot 7, PR 6b : un match que la fédération ne suit pas s'arrête à « Placé » ; un champ absent se lit « suivi ».
  it.each([
    { fbiTracked: false, offered: false },
    { fbiTracked: true, offered: true },
    { fbiTracked: undefined, offered: true },
  ])("un match placé avec fbiTracked=$fbiTracked offre « Marquer saisi » : $offered", ({ fbiTracked, offered }) => {
    renderPanel(openEnvelope, vi.fn(), { fixture: undefined === fbiTracked ? placedFixture : { ...placedFixture, fbiTracked } });
    const submit = screen.queryByRole("button", { name: MATCHES_TEXTS.panelMarkSubmitted });
    if (offered) {
      expect(submit).toBeInTheDocument();
    } else {
      expect(submit).not.toBeInTheDocument();
      expect(screen.getByRole("button", { name: "Dé-placer" })).toBeInTheDocument(); // témoin : la fiche du match placé est rendue
    }
  });

  it("does not offer « Marquer saisi dans FBI » on an unplaced match (nothing placed yet)", () => {
    renderPanel(openEnvelope, vi.fn()); // default fixture is UNPLACED
    expect(screen.queryByRole("button", { name: "Marquer saisi dans FBI" })).not.toBeInTheDocument();
  });

  it("on a SUBMITTED match: French status, anchor sentence, and the « Corriger » exit — edit gestures gone", async () => {
    const user = userEvent.setup();
    const onReopen = vi.fn();
    renderPanel(openEnvelope, vi.fn(), { fixture: { ...placedFixture, status: "SUBMITTED" }, onReopen });

    expect(screen.getByText("Saisi dans FBI")).toBeInTheDocument();
    expect(screen.getByText(/les prochaines générations ne le déplaceront plus/)).toBeInTheDocument();

    // The edit gestures stay blocked while submitted.
    expect(screen.queryByRole("button", { name: "Déplacer" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Supprimer" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Marquer saisi dans FBI" })).not.toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "Corriger — repasser en Placé" }));
    expect(onReopen).toHaveBeenCalledOnce();
  });

  it("on a VALIDATED match: French status, anchored sentence, and the « Corriger » exit (founder decision, lot L) — edit gestures gone", async () => {
    const user = userEvent.setup();
    const onReopen = vi.fn();
    renderPanel(openEnvelope, vi.fn(), { fixture: { ...placedFixture, status: "VALIDATED" }, onReopen });

    expect(screen.getByText("Déjà dans FBI")).toBeInTheDocument();
    expect(screen.getByText(/ancré sur les date, heure et salle enregistrées côté ligue/)).toBeInTheDocument();

    // The edit gestures stay blocked while validated.
    expect(screen.queryByRole("button", { name: "Marquer saisi dans FBI" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Déplacer" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Supprimer" })).not.toBeInTheDocument();

    // But « Corriger » is now offered — a batch bascule can rest on an auto-matched
    // venue, so the manager must always be able to unwind it (never a dead end).
    await user.click(screen.getByRole("button", { name: "Corriger — repasser en Placé" }));
    expect(onReopen).toHaveBeenCalledOnce();
  });

  it("affiche la date formatée FR sur la ligne « Date », jamais l'ISO brut (UXC-19)", () => {
    // matchDate 2026-10-03 est un samedi. Falsification : rendre `fixture.matchDate` brut casse ce test.
    renderPanel(openEnvelope);

    expect(screen.getByText("sam. 3 oct.")).toBeInTheDocument();
    expect(screen.queryByText("2026-10-03")).toBeNull();
  });
});

// ── « Confirmer ce placement » : un UNPLACED déjà pré-rempli par l'import (lot 1) ────────
describe("PlacementPanel — confirmer un placement repris de l'import (2026-09-17)", () => {
  // UNPLACED mais gymnase + heure déjà connus (repris de l'import).
  const importFx: Fixture = { ...fixture, status: "UNPLACED", venueId: "venue-1", kickoffTime: "14:00" };

  it("intitule le bouton « Confirmer ce placement » + ligne d'aide quand rien n'a changé", () => {
    renderPanel(openEnvelope, vi.fn(), { fixture: importFx });
    expect(screen.getByRole("button", { name: "Confirmer ce placement" })).toBeEnabled();
    expect(screen.getByText("Gymnase et heure repris de l'import — vérifiez, puis confirmez.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Placer" })).toBeNull();
  });

  it("redevient « Placer » (et masque l'aide) dès qu'une valeur change", async () => {
    const user = userEvent.setup();
    renderPanel(openEnvelope, vi.fn(), { fixture: importFx });
    const kickoff = screen.getByLabelText("Heure de coup d'envoi");
    await user.clear(kickoff);
    await user.type(kickoff, "15:00");
    expect(screen.getByRole("button", { name: "Placer" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Confirmer ce placement" })).toBeNull();
    expect(screen.queryByText(/repris de l'import — vérifiez/)).toBeNull();
  });

  it("sans gymnase d'origine, rien à confirmer : le bouton reste « Placer » (flux e2e « créer puis placer »)", async () => {
    const user = userEvent.setup();
    // Le fixture par défaut est UNPLACED SANS gymnase ni heure (le match vient d'être créé).
    renderPanel(openEnvelope);
    await pickListboxOption(user, "Gymnase", "Gymnase Alpha");
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "14:00");
    expect(screen.getByRole("button", { name: "Placer" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Confirmer ce placement" })).toBeNull();
  });
});

describe("PlacementPanel — D2 : le geste de placement suspendu tant que les gardes ne sont pas prêtes", () => {
  it("failed : alerte de lecture (role=alert), Placer désactivé, Réessayer rappelle retry ; Supprimer reste actif", async () => {
    const user = userEvent.setup();
    const retry = vi.fn();
    const onPlace = renderPanel(openEnvelope, vi.fn(), { guardState: "failed", retry });

    // Le gymnase reste offert (liste complète) et l'heure saisissable : seul le GESTE est neutralisé.
    await pickListboxOption(user, "Gymnase", "Gymnase Alpha");
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "14:00");

    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent(/Impossible de vérifier les accès match/);
    expect(screen.getByRole("button", { name: "Placer" })).toBeDisabled();
    // Les autres gestes de la boucle restent actifs (le refus ne porte que sur le placement).
    expect(screen.getByRole("button", { name: "Supprimer" })).toBeEnabled();

    await user.click(within(alert).getByRole("button", { name: "Réessayer" }));
    expect(retry).toHaveBeenCalledOnce();
    expect(onPlace).not.toHaveBeenCalled();
  });

  it("loading : Placer désactivé + « Vérification des accès match… », aucune alerte", async () => {
    const user = userEvent.setup();
    renderPanel(openEnvelope, vi.fn(), { guardState: "loading" });

    await pickListboxOption(user, "Gymnase", "Gymnase Alpha");
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "14:00");

    expect(screen.getByText(/Vérification des accès match…/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Placer" })).toBeDisabled();
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("ready avec des listes RÉELLEMENT vides : Placer actif (vacuité réelle, pas fabriquée)", async () => {
    // Témoin qui distingue « la lecture a renvoyé [] » de « la lecture n'a pas abouti » :
    // gardes prêtes + aucun accès/indispo déclaré → rien à imposer → placement autorisé.
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), { guardState: "ready", matchWindows: [] });

    await pickListboxOption(user, "Gymnase", "Gymnase Alpha");
    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "14:00");

    expect(screen.queryByRole("alert")).toBeNull();
    const place = screen.getByRole("button", { name: "Placer" });
    expect(place).toBeEnabled();
    await user.click(place);
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-1", kickoffTime: "14:00" });
  });
});

describe("PlacementPanel — gymnase fermé ou indisponible grisé (P4-300)", () => {
  const windowVenue1: VenueMatchWindow[] = [{ id: "w1", venueId: "venue-1", dayOfWeek: 6, appliesOnPublicHolidays: false, openingDate: null, label: null, startTime: "14:00", endTime: "18:00" }];

  it("grise l'option d'un gymnase fermé par le calendrier à la date du match, avec la raison", async () => {
    const user = userEvent.setup();
    const closures: VenueClosure[] = [{ id: "c1", venueId: "venue-1", title: "Gymnase en travaux", startDate: "2026-08-31", endDate: "2026-10-16" }];
    renderPanel(openEnvelope, vi.fn(), { matchWindows: windowVenue1, closures });

    const list = await openListbox(user, "Gymnase");
    const option = within(list).getByRole("option", { name: /Gymnase Alpha/ });
    expect(option).toHaveAttribute("aria-disabled", "true");
    expect(within(list).getByText(/Fermée du .* au .* — Gymnase en travaux/)).toBeInTheDocument();
  });

  it("ne grise pas un gymnase dont la fermeture ne couvre pas la date du match (falsification)", async () => {
    const user = userEvent.setup();
    const closures: VenueClosure[] = [{ id: "c1", venueId: "venue-1", title: "Plus tard", startDate: "2026-11-01", endDate: "2026-11-30" }];
    renderPanel(openEnvelope, vi.fn(), { matchWindows: windowVenue1, closures });

    const list = await openListbox(user, "Gymnase");
    expect(within(list).getByRole("option", { name: /Gymnase Alpha/ })).not.toHaveAttribute("aria-disabled", "true");
  });
});

// ── Pose manuelle un JOUR FÉRIÉ (PR2) ───────────────────────────────────────
// Promesse fondateur : un match posé un jour férié se juge sur la ligne « Jours fériés » du
// gymnase (feed GET /api/public-holidays, porté par guards.holidays), JAMAIS la fenêtre du jour
// de semaine. venueAccessError sait déjà le faire ; ce bloc prouve que le PANNEAU lui passe bien
// les fériés. Décor : le 11 nov. 2026 est un MERCREDI férié ; venue-1 ouvre le mercredi
// 18:00–22:00 (fenêtre jour-de-semaine) ET les jours fériés 10:00–18:00 (ligne « Jours fériés »).
describe("PlacementPanel — pose manuelle un jour férié (PR2)", () => {
  const WED_HOLIDAY = "2026-11-11"; // mercredi (ISO 3) ET jour férié
  const WED_ORDINARY = "2026-11-18"; // mercredi ordinaire, pas férié
  const holidayVenueWindows: VenueMatchWindow[] = [
    { id: "w-wed", venueId: "venue-1", dayOfWeek: 3, appliesOnPublicHolidays: false, openingDate: null, label: null, startTime: "18:00", endTime: "22:00" },
    { id: "w-hol", venueId: "venue-1", dayOfWeek: null, appliesOnPublicHolidays: true, openingDate: null, label: null, startTime: "10:00", endTime: "18:00" },
  ];
  const holidayFixture: Fixture = { ...fixture, matchDate: WED_HOLIDAY };

  it("un férié : coup d'envoi dans la ligne « Jours fériés » (14:00) est ACCEPTÉ — jugé sur le férié, pas le mercredi", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), {
      fixture: holidayFixture,
      matchWindows: holidayVenueWindows,
      holidays: [WED_HOLIDAY],
    });

    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "14:00");

    // 14:00 ∈ [10:00, 18:00[ de la ligne férié → aucune raison d'accès, pose autorisée.
    expect(screen.queryByText(/Hors des accès match de ce jour/)).toBeNull();
    const place = screen.getByRole("button", { name: "Placer" });
    expect(place).toBeEnabled();
    await user.click(place);
    expect(onPlace).toHaveBeenCalledWith({ venueId: "venue-1", kickoffTime: "14:00" });
  });

  it("un férié : coup d'envoi HORS ligne férié (20:00) est REFUSÉ avec la raison d'accès de la ligne férié", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), {
      fixture: holidayFixture,
      matchWindows: holidayVenueWindows,
      holidays: [WED_HOLIDAY],
    });

    await user.type(screen.getByLabelText("Heure de coup d'envoi"), "20:00");

    // 20:00 ∉ [10:00, 18:00[ → la raison cite la ligne férié (10:00–18:00), PAS la fenêtre
    // du mercredi (18:00–22:00), et le bouton est désactivé.
    expect(screen.getByText(/Hors des accès match de ce jour \(10:00 – 18:00\)/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Placer" })).toBeDisabled();
    expect(onPlace).not.toHaveBeenCalled();
  });

  it("témoin : un mercredi ORDINAIRE reste jugé sur la fenêtre du mercredi (20:00 accepté, 14:00 refusé)", async () => {
    const user = userEvent.setup();
    const onPlace = renderPanel(openEnvelope, vi.fn(), {
      fixture: { ...fixture, matchDate: WED_ORDINARY },
      matchWindows: holidayVenueWindows,
      holidays: [], // aucun férié ce jour-là
    });

    const kickoff = screen.getByLabelText("Heure de coup d'envoi");
    // 20:00 ∈ [18:00, 22:00[ de la fenêtre du mercredi → accepté (la ligne férié reste ignorée).
    await user.type(kickoff, "20:00");
    expect(screen.queryByText(/Hors des accès match de ce jour/)).toBeNull();
    expect(screen.getByRole("button", { name: "Placer" })).toBeEnabled();

    // 14:00 ∉ [18:00, 22:00[ → refusé sur la fenêtre du mercredi (pas sur la ligne férié).
    await user.clear(kickoff);
    await user.type(kickoff, "14:00");
    expect(screen.getByText(/Hors des accès match de ce jour \(18:00 – 22:00\)/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Placer" })).toBeDisabled();
    expect(onPlace).not.toHaveBeenCalled();
  });
});
