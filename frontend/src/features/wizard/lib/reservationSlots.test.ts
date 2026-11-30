import { describe, expect, it } from "vitest";

import type { PriorityTier, Reservation, TeamSoloBudget, VenueTrainingSlot } from "../api";
import type { Team } from "@/shared/structure/teams";
import { assignableTeams, effectiveSlotCapacity, freeSlotsBySlot, isFreeSlot, occupantsBySlot, reservedTeamsBySlot, sharedSlotStatuses, splitCascadePreview, teamReservationCount } from "./reservationSlots";

const slot = (id: string, venueId: string, dayOfWeek: number, startTime: string, capacity = 1): VenueTrainingSlot =>
  ({ id, venueId, dayOfWeek, startTime, durationMinutes: 90, capacity }) as VenueTrainingSlot;

const resa = (teamId: string, venueId: string, dayOfWeek: number, startTime: string): Reservation =>
  ({ id: `${teamId}-${venueId}-${dayOfWeek}-${startTime}`, teamId, label: null, venueId, dayOfWeek, startTime, durationMinutes: 90 }) as Reservation;

/** Lot 4bis — un créneau LIBRE (réservation sans équipe, nommée). */
const free = (label: string, venueId: string, dayOfWeek: number, startTime: string): Reservation =>
  ({ id: `free-${label}-${venueId}-${dayOfWeek}-${startTime}`, teamId: null, label, venueId, dayOfWeek, startTime, durationMinutes: 90 }) as Reservation;

const team = (id: string, name: string, priorityTierId: number, sessionsPerWeek: number, tierOrder = 0): Team =>
  ({ id, name, priorityTierId, tierOrder, sessionsPerWeek, sportCategoryId: "c" }) as Team;

const TIERS: PriorityTier[] = [
  { id: 1, label: "S", name: "Fanion", color: null },
  { id: 5, label: "D", name: "Bonus", color: null },
];

const NON_SPLIT = new Map([["v1", false]]);
const SPLIT = new Map([["v1", true]]);

/** Budget solo servi par le backend (P2-60) — R(T), posées, appartenance à un bloc. */
const soloBudget = (teamId: string, residual: number, individualUsed = 0, inBlock = false): TeamSoloBudget =>
  ({ teamId, schedulePlanId: null, effectiveSessions: residual, blockSessions: 0, residual, individualUsed, inBlock });
const budgets = (...bs: TeamSoloBudget[]): Map<string, TeamSoloBudget> => new Map(bs.map((b) => [b.teamId, b]));

describe("effectiveSlotCapacity", () => {
  it("caps a known non-divisible gym at 1, else trusts slot.capacity", () => {
    expect(effectiveSlotCapacity(slot("s", "v1", 2, "18:00", 2), NON_SPLIT)).toBe(1);
    expect(effectiveSlotCapacity(slot("s", "v1", 2, "18:00", 2), SPLIT)).toBe(2);
    expect(effectiveSlotCapacity(slot("s", "v1", 2, "18:00", 2), new Map())).toBe(2); // venue not loaded
  });
});

describe("splitCascadePreview (v2 — décocher terrain divisible)", () => {
  it("liste les créneaux à capacité ≥ 2 du gymnase et compte leurs réservations", () => {
    const slots = [slot("a", "v1", 1, "17:30", 2), slot("b", "v1", 3, "20:00", 2), slot("c", "v1", 2, "18:00", 1), slot("d", "v2", 1, "17:30", 2)];
    const reservations = [resa("t1", "v1", 1, "17:30"), resa("t2", "v1", 1, "17:30"), resa("t3", "v1", 3, "20:00"), resa("t4", "v1", 2, "18:00")];
    const preview = splitCascadePreview(slots, reservations, "v1");
    expect(preview.slots.map((s) => s.id)).toEqual(["a", "b"]); // ni le créneau à 1 (c), ni l'autre gymnase (d)
    expect(preview.reservationCount).toBe(3); // deux sur a, une sur b ; celle du créneau à 1 (c) ne compte pas
  });

  it("est vide quand aucun créneau du gymnase n'accueille 2 équipes (pas de modale)", () => {
    const slots = [slot("c", "v1", 2, "18:00", 1)];
    const preview = splitCascadePreview(slots, [resa("t1", "v1", 2, "18:00")], "v1");
    expect(preview.slots).toEqual([]);
    expect(preview.reservationCount).toBe(0);
  });
});

describe("reservedTeamsBySlot / teamReservationCount", () => {
  it("groups teams per slot and counts per team", () => {
    const reservations = [resa("a", "v1", 2, "18:00"), resa("b", "v1", 2, "18:00"), resa("a", "v1", 4, "18:00")];
    expect(reservedTeamsBySlot(reservations).get("v1|2|18:00")).toEqual(["a", "b"]);
    expect(teamReservationCount(reservations).get("a")).toBe(2);
    expect(teamReservationCount(reservations).get("b")).toBe(1);
  });
});

describe("assignableTeams", () => {
  const teams = [team("d1", "Alpha", 5, 2), team("s1", "Zoulou", 1, 2)]; // Alpha=D, Zoulou=S(fanion)

  it("orders by rank (fanion first), not alphabetically, and carries N = résidu − posées", () => {
    const res = assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00"), [], NON_SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 2)), []);
    expect(res.map((a) => a.team.id)).toEqual(["s1", "d1"]);
    expect(res.map((a) => a.remaining)).toEqual([2, 2]);
  });

  it("excludes a team already reserved on the slot", () => {
    const reservations = [resa("s1", "v1", 2, "18:00")];
    // capacity 1 → slot full after one team → nothing offered
    expect(assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00", 1), reservations, NON_SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 2)), [])).toEqual([]);
  });

  it("keeps the free seat of a divisible slot for the OTHER team", () => {
    const reservations = [resa("s1", "v1", 2, "18:00")];
    expect(assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00", 2), reservations, SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 2)), []).map((a) => a.team.id)).toEqual(["d1"]);
  });

  it("retire une équipe dont le budget solo est épuisé (résidu − posées ≤ 0)", () => {
    // Zoulou : résidu 2 mais 2 réservations individuelles déjà posées (backend) → budget nul, retiré.
    expect(assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00"), [], NON_SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 2, 2)), []).map((a) => a.team.id)).toEqual(["d1"]);
  });

  it("retire un membre de bloc à résidu nul (residual 0 && inBlock) — proposé via son bloc, pas individuellement", () => {
    expect(assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00"), [], NON_SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 0, 0, true)), []).map((a) => a.team.id)).toEqual(["d1"]);
  });

  it("décrémente N des ajouts du brouillon, et retire l'équipe quand le brouillon épuise le résidu", () => {
    const one = assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00"), [], NON_SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 2)), ["s1"]);
    expect(one.find((a) => a.team.id === "s1")?.remaining).toBe(1);
    const none = assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00"), [], NON_SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 2)), ["s1", "s1"]);
    expect(none.map((a) => a.team.id)).toEqual(["d1"]);
  });

  it("porte dans N le résidu servi par le backend (override de période inclus via effective)", () => {
    // Un override de période a relevé S(T), donc le résidu, à 3 : N reflète ce résidu, pas sessionsPerWeek (2).
    const res = assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00"), [], NON_SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 3)), []);
    expect(res.find((a) => a.team.id === "s1")?.remaining).toBe(3);
  });

  it("n'offre pas une équipe sans ligne de budget (fail-closed sur une dérive)", () => {
    expect(assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00"), [], NON_SPLIT, budgets(soloBudget("d1", 2)), []).map((a) => a.team.id)).toEqual(["d1"]);
  });

  it("offers nothing once the slot is full", () => {
    const reservations = [resa("a", "v1", 2, "18:00"), resa("b", "v1", 2, "18:00")];
    expect(assignableTeams(teams, TIERS, slot("s", "v1", 2, "18:00", 2), reservations, SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 2)), [])).toEqual([]);
  });

  it("matches an ISO/seconds slot start against an HH:MM reservation (prod shape)", () => {
    // Slots carry an ISO datetime in prod; reservations store HH:MM. They must
    // collide so a team already pinned isn't re-offered on the same physical slot.
    const isoSlot = slot("s", "v1", 2, "1970-01-01T20:30:00+00:00", 1);
    const reservations = [resa("s1", "v1", 2, "20:30")];
    expect(assignableTeams(teams, TIERS, isoSlot, reservations, NON_SPLIT, budgets(soloBudget("d1", 2), soloBudget("s1", 2)), [])).toEqual([]); // slot full via the HH:MM reservation
  });
});

/**
 * Décision P3-8 (2026-08-04) — le récap AVERTIT sur les créneaux partagés, sans bloquer.
 * Deux cas distincts parce que leurs conséquences diffèrent : non réservé = le système
 * choisit les équipes (information) ; PARTIELLEMENT réservé = ALIGN-07 ferme le créneau
 * entier au système, la place restante est PERDUE (avertissement).
 */
describe("sharedSlotStatuses — les avertissements du récap sur créneau partagé", () => {
  it("signale « unreserved » un créneau capacité 2 sans réservation", () => {
    const statuses = sharedSlotStatuses([slot("s", "v1", 2, "18:00", 2)], [], SPLIT);
    expect(statuses).toHaveLength(1);
    expect(statuses[0]).toMatchObject({ kind: "unreserved", capacity: 2, reservedTeamIds: [] });
  });

  it("signale « partial » un créneau capacité 2 réservé par UNE seule équipe", () => {
    const statuses = sharedSlotStatuses([slot("s", "v1", 2, "18:00", 2)], [resa("s1", "v1", 2, "18:00")], SPLIT);
    expect(statuses).toHaveLength(1);
    expect(statuses[0]).toMatchObject({ kind: "partial", reservedTeamIds: ["s1"] });
  });

  it("se tait sur un créneau plein (2/2) comme sur un créneau capacité 1", () => {
    const full = [resa("a", "v1", 2, "18:00"), resa("b", "v1", 2, "18:00")];
    expect(sharedSlotStatuses([slot("s", "v1", 2, "18:00", 2)], full, SPLIT)).toEqual([]);
    expect(sharedSlotStatuses([slot("s", "v1", 2, "18:00", 1)], [], SPLIT)).toEqual([]);
  });

  it("ignore la capacité 2 STOCKÉE d'un gymnase non divisible (effectiveSlotCapacity force 1)", () => {
    expect(sharedSlotStatuses([slot("s", "v1", 2, "18:00", 2)], [], NON_SPLIT)).toEqual([]);
  });

  it("croise un start ISO côté créneau avec le HH:MM d'une réservation (forme prod)", () => {
    // Sans la normalisation, la réservation ne serait pas vue et le créneau crierait
    // « sans réservation » alors qu'il est plein.
    const isoSlot = slot("s", "v1", 2, "1970-01-01T20:30:00+00:00", 2);
    const full = [resa("a", "v1", 2, "20:30"), resa("b", "v1", 2, "20:30")];
    expect(sharedSlotStatuses([isoSlot], full, SPLIT)).toEqual([]);
  });
});

/**
 * #12 (retours Rillieux, décision fondateur 2026-10-13 « groupe mutualisé = une équipe ») — une case
 * BLOC-COMPLÈTE (l'ensemble réservé == les membres d'un bloc) compte pour UN occupant (le groupe) : le
 * récap ne doit JAMAIS la signaler « partiellement réservée, la place restante restera vide ». Sur un
 * gymnase divisible dont la capacité dépasse la taille du bloc, l'ancien calcul (par nombre d'équipes)
 * criait une fausse notice. Le serveur (règle b) ferme déjà la case à toute autre équipe.
 */
describe("sharedSlotStatuses — une case bloc-complète ne déclenche aucune notice (#12)", () => {
  const block = (id: string, teamIds: string[]): { id: string; teamIds: string[] } => ({ id, teamIds });

  it("se tait sur une case dont l'ensemble réservé est EXACTEMENT un bloc, même si la capacité la dépasse", () => {
    // Gymnase divisible, capacité 3 ; le bloc {a,b} (2 membres) occupe la case en entier (règle b) :
    // aucune 3ᵉ équipe ne peut s'y ajouter → pas de place « perdue », donc AUCUNE notice.
    const s = slot("s", "v1", 2, "18:00", 3);
    const reserved = [resa("a", "v1", 2, "18:00"), resa("b", "v1", 2, "18:00")];
    expect(sharedSlotStatuses([s], reserved, SPLIT, [block("g", ["a", "b"])])).toEqual([]);
  });

  it("CONTRÔLE — sans bloc déclaré, la même case reste « partielle » (la règle actuelle est préservée hors mutualisation)", () => {
    const s = slot("s", "v1", 2, "18:00", 3);
    const reserved = [resa("a", "v1", 2, "18:00"), resa("b", "v1", 2, "18:00")];
    const statuses = sharedSlotStatuses([s], reserved, SPLIT, []);
    expect(statuses).toHaveLength(1);
    expect(statuses[0]).toMatchObject({ kind: "partial", reservedTeamIds: ["a", "b"], capacity: 3 });
  });

  it("CONTRÔLE — une case PARTIELLE qui n'est PAS un bloc continue d'avertir, bloc présent ou non", () => {
    const s = slot("s", "v1", 2, "18:00", 3);
    const reserved = [resa("a", "v1", 2, "18:00")]; // 1 sur 3 : ce n'est pas le bloc {a,b}
    const statuses = sharedSlotStatuses([s], reserved, SPLIT, [block("g", ["a", "b"])]);
    expect(statuses).toHaveLength(1);
    expect(statuses[0]).toMatchObject({ kind: "partial", reservedTeamIds: ["a"] });
  });
});

describe("lot 4bis — créneaux libres", () => {
  it("isFreeSlot distingue un créneau sans équipe", () => {
    expect(isFreeSlot(free("Loto", "v1", 2, "18:00"))).toBe(true);
    expect(isFreeSlot(resa("t1", "v1", 2, "18:00"))).toBe(false);
  });

  it("reservedTeamsBySlot EXCLUT les créneaux libres (ce ne sont pas des équipes)", () => {
    const map = reservedTeamsBySlot([resa("t1", "v1", 2, "18:00"), free("Loto", "v1", 2, "18:00")]);
    expect(map.get("v1|2|18:00")).toEqual(["t1"]);
  });

  it("teamReservationCount ignore les créneaux libres", () => {
    const counts = teamReservationCount([resa("t1", "v1", 2, "18:00"), free("Loto", "v1", 3, "18:00")]);
    expect(counts.get("t1")).toBe(1);
    expect([...counts.keys()]).toEqual(["t1"]);
  });

  it("freeSlotsBySlot ne retient QUE les créneaux libres, par case", () => {
    const map = freeSlotsBySlot([resa("t1", "v1", 2, "18:00"), free("Loto", "v1", 2, "18:00")]);
    expect(map.get("v1|2|18:00")?.map((r) => r.label)).toEqual(["Loto"]);
  });

  it("occupantsBySlot mêle noms d'équipes ET libellés de créneaux libres", () => {
    const occ = occupantsBySlot([resa("t1", "v1", 2, "18:00"), free("Loto du club", "v1", 2, "18:00")], (id) => (id === "t1" ? "SM1" : "?"));
    expect(occ.get("v1|2|18:00")).toEqual(["SM1", "Loto du club"]);
  });

  it("un créneau libre OCCUPE une place : plus aucune équipe n'est assignable sur une case capacité 1", () => {
    const s = slot("s", "v1", 2, "18:00", 1);
    const teams = [team("t1", "SM1", 1, 2)];
    // Sans le créneau libre : t1 est assignable (résidu 2).
    expect(assignableTeams(teams, TIERS, s, [], NON_SPLIT, budgets(soloBudget("t1", 2)), []).map((a) => a.team.id)).toEqual(["t1"]);
    // Avec un créneau libre posé sur la case : la place est prise, plus personne d'assignable.
    expect(assignableTeams(teams, TIERS, s, [free("Loto", "v1", 2, "18:00")], NON_SPLIT, budgets(soloBudget("t1", 2)), [])).toEqual([]);
  });
});
