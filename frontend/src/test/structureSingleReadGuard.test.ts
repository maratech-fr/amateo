import { readFileSync, readdirSync } from "node:fs";
import { join } from "node:path";

import { describe, expect, it } from "vitest";

/**
 * Promesse : une écriture du Wizard (équipe, gymnase, coach, lien coach) rafraîchit aussitôt
 * Planning, Matchs et les doléances, parce que tous lisent ces familles sous UNE seule clé de cache,
 * celle de `shared/structure/` (`teamsKey`, `venuesKey`, `coachesKey`, `teamCoachesKey`,
 * `coachPlayersKey`), que chaque écriture invalide.
 *
 * Le bug qu'elle empêche de revenir (D-25) : le Wizard lisait sous `["wizard", …]`, les autres
 * écrans sous `["teams"]`/`["venues"]`/`["coaches"]` avec un `staleTime` de cinq minutes ; un
 * gymnase ajouté dans le Wizard manquait à Matchs pendant cinq minutes. Il ne peut revenir que par
 * une seconde lecture : un écran qui appelle lui-même la collection, ou qui pose (ou invalide) une
 * clé à lui pour l'une de ces familles. Cette garde rougit sur les trois.
 *
 * Que chaque écriture invalide bien la clé unique : `features/wizard/queries.test.tsx`
 * (« mutations, payloads & invalidations ») et `features/wizard/coachLinkInvalidation.test.tsx`.
 */
const SRC_ROOT = join(import.meta.dirname, "..");
const HOME = "shared/structure/";

const FAMILIES = "teams|venues|coaches|team_coaches|coach_players|coach_player_memberships";
/** Les cinq lectures de collection, déclarées dans `shared/structure/api.ts`. */
const FETCHER = /\blist(?:Teams|Venues|Coaches|TeamCoaches|CoachPlayers)\b/;
/** Un appel direct à la collection : `collectionAll<…>("teams")`, `api.get("venues?…")`. */
const DIRECT_READ = new RegExp(`(?:\\bcollection(?:All)?\\s*(?:<[^>]*>)?|\\bapi\\.get)\\(\\s*["'\`](?:${FAMILIES})["'\`?]`);
/** Une clé de cache posée à la main pour l'une des familles : `queryKey: ["teams"]`, `["wizard", "venues"]`. */
const OWN_KEY = new RegExp(`queryKey:\\s*\\[\\s*(?:["'][\\w-]+["']\\s*,\\s*)?["'](?:${FAMILIES})["']`);

function sourceFiles(dir: string): string[] {
  const out: string[] = [];
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const full = join(dir, entry.name);
    if (entry.isDirectory()) {
      out.push(...sourceFiles(full));
    } else if (/\.tsx?$/.test(entry.name) && !/\.d\.ts$/.test(entry.name) && !/\.test\.tsx?$/.test(entry.name)) {
      out.push(full);
    }
  }
  return out;
}

function filesMatching(pattern: RegExp): string[] {
  return sourceFiles(SRC_ROOT)
    .filter((f) => pattern.test(readFileSync(f, "utf8")))
    .map((f) => f.slice(SRC_ROOT.length + 1).replace(/\\/g, "/"))
    .sort();
}

describe("équipes, gymnases et coachs : une seule lecture, une seule clé (D-25)", () => {
  it("seul shared/structure/ appelle les lectures de collection", () => {
    const callers = filesMatching(FETCHER);

    // Témoin : le motif trouve bien la maison, sinon un vert ne prouverait rien.
    expect(callers).toContain(`${HOME}api.ts`);
    expect(callers.filter((f) => !f.startsWith(HOME)), "un écran qui lit lui-même la collection pose sa propre clé : il reste périmé après une écriture du Wizard").toEqual([]);
  });

  it("seul shared/structure/api.ts interroge les cinq collections", () => {
    expect(filesMatching(DIRECT_READ)).toEqual([`${HOME}api.ts`]);
  });

  it("aucun écran ne pose ni n'invalide une clé à lui pour ces familles", () => {
    expect(filesMatching(OWN_KEY), "une clé hors shared/structure/ n'est ni lue ni invalidée par les autres écrans").toEqual([]);
  });
});
