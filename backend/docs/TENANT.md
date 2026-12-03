# Amateo — Tenant Isolation Architecture

## Overview

Amateo is a **multi-tenant** application where every business entity belongs to exactly one club. Tenant isolation has **two layers, both active today**:

1. **Application layer (ACTIVE)** — A Doctrine SQL filter (`TenantFilter`) transparently appends `club_id = ?` to every DQL/SQL query on entities that own a `club_id` column. **This is the effective tenant barrier.**
2. **Database layer (ACTIVE since `Version20260703120000` — SEC-03 fixed)** — PostgreSQL Row-Level Security. Every `club_id` table carries `FORCE ROW LEVEL SECURITY` + a `tenant_isolation` policy keyed on the `app.club_id` GUC, the runtime connects as the restricted `amateo_app`, and the GUC is set via `TenantConnectionContext` (`set_config`, session-scoped — the old out-of-transaction `SET LOCAL` was a no-op). Workers set their own GUC from the message's `clubId`. See `docs/security/rls.md` for the full architecture, the `club_user` bootstrap exception and the `amateo_owner` superadmin door.

Tenant entities also carry the explicit `App\Entity\TenantOwnedInterface` marker (BCK-03): the generic State providers/processors gate item reads and `Put`/`Delete` by `instanceof TenantOwnedInterface` (replacing `method_exists('getClubId')`), a type-safe app-layer check layered on the column-based filter + RLS. `TenantOwnedInterfaceCompletenessTest` (phase1) keeps the marker set identical to the `club_id`-column set, so no tenant entity can slip past the app-layer guards.

⚠ Entities **without** a `club_id` column (`Club`, `User`) are NOT covered by the Doctrine filter — the tenant barrier does not apply to them. Their access control is enforced explicitly in their API Platform state provider/processor (SEC-01/SEC-02, fixed):
- **Club** (`ClubStateProvider` / `ClubStateProcessor`): the collection is bounded to the caller's active `ClubUser` memberships (resolved via `ClubUserRepository::findActiveClubIds`, a raw query so the tenant filter does not narrow a multi-club member to one club); item read requires an active membership (else 404); `Put` requires an active **management role** — `admin` only, i.e. `ClubRole::isManager()` (404 if no membership, 403 if `member`). No bare `Post`/`Delete` (a club is created via `/api/register`; deletion needs a dedicated cascade flow, not yet exposed).
- **User** (`UserStateProvider`): self-only, **read-only** — `Get` restricted to the caller's own id (else 404); no `GetCollection` (email enumeration), no bare `Post`, no `Put` (the profile is edited via `PATCH /api/me`, not this resource — nettoyage API), and **no `Delete` on the resource** (would orphan `ClubUser` rows — no FK cascade — and could lock a club out). Account erasure **is shipped**, but deliberately off API Platform: `DELETE /api/me` (`DeleteAccountController`) — self-only, the target is ALWAYS the JWT user (no id in input, so no IDOR), confirmed by **re-authentication** (the current password is required — a stolen JWT is not enough), immediate and irreversible anonymisation via `AccountErasureService`, and the club left orphaned is purged after a **30-day grace period** (`app:clubs:purge-erased`).
- **Import** (`ImportController`, `POST /clubs/{id}/import-teams`): requires an active management-role membership in the club named in the path (SEC-04) — the listener validates the header/JWT club, not the path `{id}`. No active membership → **404** (same no-existence-oracle semantics as the Club `Put` path); member but not a management role → 403.

The shared membership lookups (`findActiveMembership`, `findActiveClubIds`) live in `ClubUserRepository` and the management test is `ClubRole::isManager()` (`ClubUser::getRole()` returns the enum) — one source of truth for the Club provider, processor, and import controller.

## Components

### 1. `TenantFilter` (Doctrine SQL Filter)

**File:** `backend/src/Doctrine/Filter/TenantFilter.php`

- Extends `Doctrine\ORM\Query\Filter\SQLFilter`.
- Dynamically detects whether an entity has a `club_id` column by inspecting `ClassMetadata`.
- When the filter is enabled, every query on entities that own `club_id` receives an extra `AND club_id = '<uuid>'` predicate.
- The filter is **disabled by default** and activated per-request by `TenantFilterListener`.

### 2. `TenantFilterListener` (HTTP Event Subscriber)

**File:** `backend/src/EventListener/TenantFilterListener.php`

- Subscribes to `kernel.request` at **priority 7 — AFTER the security firewall** (priority 8), so the JWT user is authenticated by the time the tenant is resolved.
- **Returns immediately for `/api/admin/**`.** The super-admin console has no tenant by construction: separate identity (`SuperAdmin`, never a `User`), Doctrine `admin` connection which bypasses RLS, and the SA0 contract states the admin session never sets `app.club_id`. Guarded by `AdminRequestBoundaryTest::testAnAdminRequestNeverSetsTheTenantGuc`.
- On each **main HTTP request**:
  1. Resolves the current `club_id`: `_club_id` route attribute → **the authenticated JWT user's single active `ClubUser` membership** (oldest active membership, `AUD-BCK-10`) — there is **no client-supplied override anymore** (`X-Club-Id` removed server-side, AUD-SEC-25, `TenantFilterListener::resolveClubId`). Public token-controllers that set `_club_id` themselves are the only other source of this attribute.
  2. If a club came from the attribute and a user is present, validates the membership (403 if the user is not an active member — this belt stays defensive now that the only setter is the listener itself).
  3. Enables the `tenant_filter` SQL filter and sets its `club_id` parameter.
  4. Executes `set_config('app.club_id', '<uuid>', false)` (session-scoped, via `TenantConnectionContext`) on the PostgreSQL connection so that RLS policies are satisfied. *(The historical out-of-transaction `SET LOCAL` was a no-op — see point 2 above.)*
  5. Resolves the **season** (after the GUC — the season table is RLS-protected): explicit `_season_id` attribute / `X-Season-Id` header, **validated against the club** (unknown, malformed or foreign-club id → 403, never a silent fallback) → else the **calendar-derived current season** (`SeasonResolver`, July-15 pivot on `startDate` — `Season.status` is display metadata, never read for resolution). Sets `_season_id` + `_season_readonly` attributes and enables the **`season_filter`** SQL filter (clone of the tenant filter keyed on `season_id`) so every season-scoped read stays inside the selected season.
- Steps 3, 4 and the `season_filter` go through `TenantDoctrineScope` (`backend/src/Service/TenantDoctrineScope.php`), which remembers them for the request. ⚠ **Never call `ManagerRegistry::resetManager()` bare inside a tenant request**: the reset `EntityManager` comes back with NO filter, so a following `findBy([])` reads every season of the club. Use `TenantDoctrineScope::resetManager()`, which re-applies both filters and the GUC on the new manager (guarded by `LeagueReadAutoValidationTest::testAStaleVersionDuringTheSweepNeverMixesThePreviousSeasonIntoTheAnswer`).
- **Safety rule:** if no `club_id` can be resolved, the filters are **not** enabled and the GUC is **not** set. This prevents accidental cross-tenant queries. Same for the season: no resolvable season → `season_filter` stays off (mono-season behaviour unchanged).

### Season scoping (multi-season, transition P1)

- **Boundary type:** season isolation is an intra-club **correctness** boundary (a rolled-over club must never mix N-1/N/N+1 rows) — the **security** boundary stays the club (`tenant_filter` + RLS, which are club-only).
- `SeasonFilter` (`backend/src/Doctrine/Filter/SeasonFilter.php`) is column-based/fail-secure like the tenant filter: any entity with a `season_id` column is scoped; entities without it (Season, Club, ClubUser, SportCategory…) are untouched, so seasons stay listable for the selector.
- `SeasonResolver` (`backend/src/Service/SeasonResolver.php`): `seasonYear(d) = Y if d ≥ Y-07-15 else Y-1`; current = greatest `startDate` among non-future season-years; single-season club → current unconditionally; `isReadonly` = season-year strictly before the current one.
- **Read-only enforcement** (archived seasons, transition PR-3 + **SEC-13**): the listener stamps `_season_readonly` for the SELECTED season (true for N-1 and older), and `SeasonAccessGuard` turns a write into a **409** at two choke points — `AbstractStateProcessor` for every API Platform mutation on a season-scoped entity, and `SeasonReadonlyGuardListener` (kernel.controller) for the custom write controllers marked `SeasonScopedWriteInterface`. ⚠ **The header is not the only source (SEC-13, 2026-08-21).** Without an `X-Season-Id` header the selected season is the current one (writable by definition), yet the write may still TARGET a resource that lives in an archived season — `clear-grid`/`transcribe`/`/fill` on a period plan or schedule of a past season resolved their target 100 % in raw SQL, bypassing the `season_filter`. So the guard now takes the **stricter of two** seasons: the selected one AND the season of the WRITTEN RESOURCE. That target season is resolved filter-free (`WriteTargetSeasonResolver`, RLS-scoped to the club, raw SQL like `SchedulePlanProvisioner::fetchPlanContext`) — each `SeasonScopedWriteInterface` controller answers `writeTargetSeasonId()` (its schedule, its plan — for `clear-grid` the plan id lives in the request BODY, not the URL — or `null` for a collection write). A target that is unresolvable or another club's stays `null` (the guard is never an existence oracle; the controller's own tenant/404 guards keep the lead). `AbstractStateProcessor` mirrors this by passing the mutated entity's own `seasonId`. Reads stay open; current + draft seasons stay writable.
- **Retention** (`app:seasons:purge`, **automatic — daily at 03:00 via the `AdminJobCatalog` / `app:jobs:run-due` tick**): keeps current + N-1 + futures, deletes N-2 and older (Season row included) via `SeasonDataPurger` (the canonical delete-order list, shared with `ResetSeasonController`).
- Guarded by `tests/Security/SeasonIsolationTest.php` + `tests/Security/SeasonReadonlyTest.php` (blocking, phase1), `tests/Unit/Service/SeasonResolverTest.php`, `tests/Integration/Command/PurgeSeasonsCommandTest.php`.

> **Ordering is load-bearing: priority 7, strictly AFTER the firewall (priority 8).** Were this
> listener to run before authentication, a header-less request would have no authenticated user
> yet → no club resolved → the SQL filter would stay disabled and no RLS scope would be set →
> **collection reads would leak every club's data**. Guarded by `TenantJwtIsolationTest` (a real
> Bearer JWT) and `OnboardingFlowTest`.

### 3. CLI Context

Console commands do **not** trigger `kernel.request`. Therefore:

- The `tenant_filter` is **not** enabled automatically.
- the `app.club_id` GUC is **never** set without an HTTP context.
- CLI scripts that need tenant isolation must implement their own mechanism (e.g., explicit `--club-id` option, or `TenantConnectionContext::setClubId()` per club like the reminder crons). Maintenance tasks that must SEE ALL tenants run on the **`admin` Doctrine connection (`amateo_owner`, superuser — the only RLS bypass)**. ⚠ There is exactly **one** RLS bypass, and it is that `admin` connection. A second role (`migration_user`) does not exist: the init SQL used to create it with schema-wide `GRANT ALL` and no bypass and no configured connection — a dormant service account, **no longer present** (`Version20260731090000`). The read-only operator role `amateo_read` (P5-20) does **not** change this count: `NOBYPASSRLS` explicit, no `admin_all` policy — it stays scoped by club like `amateo_app`, see `docs/security/rls.md`.
- ⚠ **Corollary — a query issued on the `admin` connection stays cross-tenant unless it scopes itself by hand.** The bypass is unconditional: it does not know "which tenant this operation is about", so a `findOneBy`-shaped lookup that omits `clubId` from its criteria will happily return **another** club's row. `BcclSeeder` (dev/demo seed, runs on `admin` — see the GUC table above) scopes its `SportCategory` find-or-create by `(sportId, name, clubId)` for exactly this reason (`backend/src/Seed/BcclSeeder.php`), guarded by `BcclSeederIdempotenceTest::testSeedScopesSportCategoriesToTheirOwnClub`. The rule generalises: **any admin-connection code that must stay within one tenant scopes every query by `clubId` itself — the connection will not do it for you.**

## Registration

### Doctrine Filter

`backend/config/packages/doctrine.yaml`:

```yaml
doctrine:
    orm:
        filters:
            tenant_filter:
                class: App\Doctrine\Filter\TenantFilter
                enabled: false
```

### Event Subscriber

`backend/config/services.yaml`:

```yaml
services:
    App\EventListener\TenantFilterListener:
        tags:
            - { name: kernel.event_subscriber }
```

> With `autoconfigure: true` the tag is redundant, but explicit registration documents the intent and survives future configuration changes.

## Behaviour Matrix

| Context | Filter Enabled | GUC set | RLS enforced | Notes |
|---------|---------------|-----------|------------|-------|
| HTTP (authenticated) | Yes | Yes (`TenantConnectionContext`, session-scoped) | **Yes** | Doctrine filter + RLS, defence in depth |
| HTTP (no club_id resolvable) | No | Cleared at request start | Yes | Fail-closed: tenant tables return 0 rows |
| Register (anonymous) | No | Yes, inside the transaction (AuthController) | Yes | WITH CHECK would reject the seeding otherwise |
| Public coach-wish page (anonymous) | No | Yes — from the `CoachWishToken`'s `clubId`, released in `finally` | Yes | `PublicCoachWishController`: no JWT at all, the token IS the tenant carrier. Per-IP rate limit + byte-identical 404 run BEFORE the lookup |
| Messenger worker | No | Yes — handler sets it from the message `clubId` | Yes | `GenerateScheduleHandler` / `ExportPdfHandler`, cleared in `finally`. Outside any message (worker-startup reconciler `PlacementRunStartupReconciler`, failure listeners): GUC alone, per club — never `TenantDoctrineScope` / `getFilters()->enable`, whose filter and remembered club would leak into the worker's first message (`WorkerStartupReconcilerNeverScopesDoctrineFiltersTest`) |
| CLI (`dbal:run-sql` default) | No | No | Yes | 0 rows on tenant tables — use `--connection admin` for ops |
| Tests | Yes | Yes | Yes | dama rollback also reverts the GUC (`set_config(..., false)` is transactional) |

## Security Considerations

- Defence in depth is real now: Doctrine filter (layer 2) **and** RLS (layer 3). Keep `TenantIsolationTest`, `TenantJwtIsolationTest` and `RlsIsolationTest` green — they are the blocking guards.
- **A row never designates another club's team, venue or coach (third layer, lot 6).** A foreign-key check ignores RLS, so every `#[RefersTo]` column toward `Team`, `Venue` or `Coach` carries a COMPOSITE key `(column, club_id)` → target `(id, club_id)` (`Version20261213120000`; the target side is `UNIQUE (id, club_id)`, also on `constraint`). The base refuses the row (SQLSTATE 23503); a write route must answer 4xx first — e.g. `TeamCoachStateProcessor` resolves the team and the coach under the club filters (422 « Équipe inconnue… »). Guarded by `ForeignKeyMatchesDeclarationTest`, `StructureReferenceTenantIsolationTest`, `StructureReferenceWriteRouteTest` (blocking); detail: `docs/security/rls.md` § « Les clés vers l'équipe, le gymnase et le coach ».
- **Identity of a coach lives on its season row `coach`** (first/last name, e-mail, phone, gender; ADR-0010) — no
  `person` table, no foreign key to compose. `Coach::identity()` returns a `PersonIdentity`; the raw read of the
  coaches' e-mails, `CoachRepository::emailsOfClub`, carries the club in an explicit clause, under RLS. Guarded by
  `CoachIdentityTenantIsolationTest` (blocking gate step); detail: `docs/security/rls.md` § « L'identité d'un coach ».
- **Address and position of a venue live on its season row `venue`** (`address`, `latitude`, `longitude`; ADR-0010) —
  no `place` table, no key to compose. They are copied to the next season, then independent.
- **The travel time of a season lives on `venue_travel_time`**, between two venues of that season. A plain tenant
  table (`Entity/VenueTravelTime.php`, filter + RLS) with two COMPOSITE foreign keys `(venue_a_id, club_id)` /
  `(venue_b_id, club_id)` → `venue (id, club_id)`, so a travel time can never link the venues of two clubs. Served
  per season by `VenueTravelTimeRepository::forSeason` (club and season in an explicit clause). Guarded by
  `VenueTravelTimeTenantIsolationTest` (blocking gate step); detail: `docs/security/rls.md` § `venue_travel_time`.
- **The teams of a plan live on `plan_team`.** A plain tenant table (`Entity/PlanTeam.php`, filter + RLS) with a
  COMPOSITE foreign key `(schedule_plan_id, club_id)` → `schedule_plan (id, club_id)`, so a line can never point at
  another club's plan; no key to `team` (the lines are written only by `PlanComposition::ensureLines`).
  `/api/plan_teams` (any plan, `?schedulePlanId=` required) answers another club's line or plan exactly like an unknown
  one (404, never an empty list) and writes nothing; `GET /api/plan_teams/{id}/uncheck-impact` answers another club's
  line like an unknown one too (404). Guarded by
  `PlanCompositionTenantIsolationTest`; detail: `docs/security/rls.md` § `plan_team`.
- **The venues of a plan live on `plan_venue`** (the season plan included since lot 6, PR 4). Same pattern: a plain tenant table (`Entity/PlanVenue.php`,
  filter + RLS), COMPOSITE foreign key `(schedule_plan_id, club_id)` → `schedule_plan (id, club_id)`, no key to `venue`
  (lines written only by `PlanComposition::ensureLines`). `/api/plan_venues` (any plan, `?schedulePlanId=` required) is
  club-scoped by the same filter and RLS: another club's line or plan answers like an unknown one (404) and nothing is
  written; so do `reset-grid` and `clear-grid` (the line is read bound to the club, before the season-plan 422). Guarded by
  `PlanCompositionTenantIsolationTest`; detail: `docs/security/rls.md` § `plan_venue`.
- **The rules live in their plan; the team links live in the season structure.** `constraint` carries a NOT NULL
  `schedule_plan_id` with a COMPOSITE foreign key `(schedule_plan_id, club_id)` → `schedule_plan (id, club_id)`,
  `ON DELETE CASCADE`. Every read names its plan (`ConstraintRepository::permanentOfPlan`), guarded by `PlanRulesDoorTest`.
  A period plan carries COPIES of the rules (`copied_from_id`, no key); `GET /api/constraints?schedulePlanId=` serves them,
  and answers 404, identical, for a plan that is unknown, another club's or another season's (`PlanRulesApiTest`);
  `POST /api/schedule_plans/{id}/retake-season-rules` resolves its plan the same way. A `team_link` has no plan: it is read by
  season (`TeamLinkRepository::ofSeason`, club and season filters) and a `schedulePlanId` sent to `/api/team_links` is a 422.
  What a plan keeps of a link is its box, `plan_team_link` (same composite key to the plan, under RLS, read by plan through
  `PlanLinks` or `InForce`, never directly: `PlanRulesDoorTest`, `InForceDoorTest`).
  The `plan_constraint` table is no longer written (empty once `app:plans:convert-period-rules` has run). Guarded by
  `PlanCompositionTenantIsolationTest`; detail:
  `docs/security/rls.md` § `constraint`, `team_link` et `plan_team_link`.
- **The « structure changed » mark lives on `schedule_plan.structure_changed_at`.** Written and cleared only by
  `App\Plans\StructureMark`, in raw SQL outside the unit of work; every write is bounded to the club of the context
  (`p.club_id::text = current_setting('app.club_id', true)`, the GUC RLS reads), so a plan id of another club is never
  written and nothing throws; RLS stays the guard (the club clause is a belt). Guarded by
  `PlanCompositionTenantIsolationTest`; detail: `docs/security/rls.md` § `schedule_plan.structure_changed_at`.
- **The cold copy of a version lives on `schedule_state`.** A plain tenant table (`Entity/ScheduleState.php`, filter +
  RLS), one row per finished version, simple foreign key to `schedule (id)` `ON DELETE CASCADE`; written only by
  `PlanStates::store` (generation result, period transcription, sibling copy, seeds). No route, no free-text name.
  Guarded by `RlsIsolationTest` and `PurgeCompletenessTest`; detail: `docs/security/rls.md` § `schedule_state`.
- **Role layer on top of the membership (P1-1):** the role is decided **centrally**. Every `^/api/`
  route declares its module and audience (`#[ClubFunction]`, `#[ClubResource]`, `#[AccountFunction]`,
  `src/Access/`) and `ClubAccessListener` (`kernel.request`, **priority 4**, main request only;
  `backend/src/Access/ClubAccessListener.php`) answers 403 to a member calling a manager function,
  and to everyone for a route with no declaration, before any controller runs. Listener order on
  `kernel.request`: router 32, firewall 8, tenant 7, rate limit 6, caps 5, access control 4 — the
  tenant (club and season on the request) and the caps must have run, the controller must not have.
  Inside that one listener the refusals come in a fixed order, read from the function's declaration:
  role (403) → demonstration (403: a third-party send, `ClubFunction::$thirdParty`, from a demo club
  **or** a demo account, `DemoRegime::forbidsThirdPartySend`; an account gesture flagged
  `AccountFunction::$protectedInDemo` from a demo account) → module closed (409, `SocleGuard` text:
  `ClubFunction::$refusedWhenModuleClosed` on a module that `Module::requiresSocleInForce()`, i.e.
  Matches only) → credits (403, Discovery club at zero). A member therefore gets the role refusal,
  never the demo, socle or credit one. The credit itself is taken when the output is obtained
  (`kernel.response` for a synchronous output, the result transaction in the worker). Complete
  catalogue and limits: `backend/docs/backend-controllers.md` § Déclarer l'accès d'une route.
  No `assertManager()` and no management default in `AbstractStateProcessor` remain; what is left in
  code are guards that *route* (not-stored opponent logo → 404, coach personal links served to the
  manager only, generation/placement cap) and guards on the club named by the URL (`ClubStateProcessor`,
  the import gates). A non-management member reads everything, writes nothing. Guarded by
  `ClubAccessListenerTest`, `ManagementRoleTest` (blocking gate steps). The sweep `MemberWriteSweepTest`
  compares the router to a named table in both directions (every `^/api/` write is decided: 403, open
  with its dedicated test, or out of club scope), `AccessDeclarationSweepTest` plays a member on every
  declared route, and `MemberReadsAreSideEffectFreeTest` proves the opened reads write and send nothing.
  Convention: `backend/docs/backend-controllers.md` § Déclarer l'accès d'une route.
  A member never triggers an outbound call (FFBB, geocoding stay manager-only; an unstored opponent
  logo is not downloaded for them) and never receives a coach's personal wish link.
  A member asks to become a manager through the member-open `POST|DELETE /api/memberships/me/manager-request`; the manager-only `POST …/{id}/manager-request/refuse` and the role selector decide (`ManagerRoleRequestTest`, blocking gate step). The official-address approval of an escalated request promotes the requester with a raw UPDATE **outside the tenant filter but under `setClubId(club)`** (RLS is `FORCE` on `club_user`; exactly one row must be touched, else it throws) — same pattern as the win-back `reprise`.
- **Connection separation (wired):** runtime = `amateo_app` (`DATABASE_URL`), migrations/ops/fixtures = `amateo_owner` via the Doctrine `admin` connection (`DATABASE_ADMIN_URL`). `amateo_owner` bypasses RLS — that is the deliberate superadmin supervision door (see `docs/security/rls.md`).
- ⚠ pgbouncer transaction-pooling is incompatible with the session-scoped GUC — redesign before introducing a pooler.

## See Also

- `backend/docs/RLS.md` — PostgreSQL RLS setup and troubleshooting
- `docker/postgres/init/02-users.sh` — `amateo_app` creation (`migration_user` does not exist, cf. RLS.md)
