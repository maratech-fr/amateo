import { describe, expect, it } from "vitest";

import type { TeamPeriodOverride } from "../api";
import type { Team } from "@/shared/structure/teams";
import { effectiveMaxPerDay } from "./periodOverride";

/**
 * PROMESSE : le repère « séances max par jour » d'une équipe dans une période affiche la valeur de sa ligne dans le
 * plan si elle est posée, sinon celle de la saison (`effectiveMaxPerDay`).
 * (Lot 6, PR 8c : la ligne existe toujours et s'écrit champ par champ, `PUT /api/plan_teams/{id}` ; qu'un champ
 * changé ne perde jamais les autres est prouvé côté serveur, `backend/tests/Api/PeriodSettingUpsertTest.php`
 * `testPublishingTheSameTeamSettingTwiceUpdatesIt`.)
 */

const team = (patch: Partial<Team> = {}): Team =>
  ({ id: "t1", name: "U15", sportCategoryId: "c", priorityTierId: 1, tierOrder: 0, gender: null, level: null, sessionsPerWeek: 2, isActive: true, maxSessionsPerDay: 2, ...patch }) as Team;

const override = (patch: Partial<TeamPeriodOverride> = {}): TeamPeriodOverride =>
  ({ id: "o1", schedulePlanId: "plan-1", teamId: "t1", isActive: true, sessionsPerWeek: null, maxSessionsPerDay: 3, source: null, ...patch }) as TeamPeriodOverride;

describe("effectiveMaxPerDay — la valeur que la période applique", () => {
  it("sans surcharge : la valeur de saison", () => {
    expect(effectiveMaxPerDay(team({ maxSessionsPerDay: 2 }), undefined)).toBe(2);
  });

  it("surcharge sans plafond (null = saison) : la valeur de saison", () => {
    expect(effectiveMaxPerDay(team({ maxSessionsPerDay: 2 }), override({ maxSessionsPerDay: null }))).toBe(2);
  });

  it("surcharge à 3 : la valeur de la période", () => {
    expect(effectiveMaxPerDay(team({ maxSessionsPerDay: 2 }), override({ maxSessionsPerDay: 3 }))).toBe(3);
  });
});
