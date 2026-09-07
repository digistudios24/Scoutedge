# Test Strategy — The Scouting Log (ScoutEdge)

- **Owner:** qa-lead (Hannah) · **Status:** ratified · **Version:** 1.0 · **Last updated:** 2026-09-07
- **Unlocks:** ADR-004 E4 exception
- **Companion:** `docs/adr/ADR-003-ssot-derivation-principle.md`, `docs/governance/STANDARDS-SWEEP.md`

## 1. Test-tier map

| Tier | Framework | Purpose | Runs |
|---|---|---|---|
| Unit + Feature | Pest 5 | Business logic, HTTP surfaces, artisan commands, middleware | Every PR (CI) + pre-push locally |
| Livewire component | Pest + `Livewire::test()` | Wire-payload correctness, action side-effects, cross-tenant guards | Every PR |
| Architectural | Pest arch + CI grep | Enforce ADR-003 (no cached stats) + PERMISSION-MATRIX ("no `Flag::` static calls") | Every PR |
| End-to-end | (deferred) | Full browser flow through login → file → verdict → stats | Phase 3 add via Laravel Dusk if a critical flow starts breaking |

## 2. Non-negotiable coverage (Phase 1)

These are the tests the release CANNOT ship without. All present today (**91 tests, 423 assertions, 100% pass, 5.7s locally**).

1. **`FlagService` write path** — createFlag persists all fields; window_closes_at = flagged_date + conversion_window_days; recordVerdict enforces hit|miss + immutability (BR-005); markExpired sets verdict='expired'; sweepExpiredFor idempotent.
2. **`FlagService` stat computations** — every stat method covers: **zero flags → null (never 0.0)**, all pending → null, all expired → null (expired NOT in denominator per BR-002), one sport only, perfect hit rate, zero hit rate, range filter honored. This is the credibility engine — the founder's brief specifies exactly these edge cases.
3. **Cross-tenant isolation** — every stat method includes a `user_A` vs `user_B` test that would fail if a `user_id` scope drops. See PERMISSION-MATRIX.md `must-scope` list.
4. **Owner-provisioning artisan commands** — `users:make-owner`, `users:activate-subscription`, `users:cancel-subscription` including the single-owner invariant guard.
5. **Registration feature-flag** — `INVITE_CODE_REQUIRED=true` returns 404 on `/register`; when flipped off, registration works (BR-010 / FOUNDER-DECISIONS-LOG.md #S1).
6. **Role gate** — non-owner gets 403 on `/dashboard` / `/flags` / `/stats`; subscriber gets 402 on `/pick` when inactive.
7. **Pick-Card paywall integrity** — subscriber view NEVER contains `observation_note`, `confidence_tier`, `conversion_window_days`, or `window_closes_at`. Enforced by DTO mapping in `PickCardService` + verified by inspecting rendered HTML.
8. **Health endpoint** — `/health` returns 200 with `{status, db, cache}` per ARCHITECTURE.md §5.

## 3. Test data

- **DB:** SQLite in-memory during tests (see `phpunit.xml`). Migrations rerun per test via `RefreshDatabase` trait.
- **Factory:** `FlagFactory` provides ergonomic states (`hit`, `miss`, `expired`, `active`, `forSport`, `filedOn`, `daysAgo`, `withWindow`, `highConfidence`, `mediumConfidence`, `watch`). All new tests should use these states rather than raw `->create()`.
- **User seed:** create via `User::factory()->create()` with explicit `['role' => 'owner']` when needed. **Never** rely on the `role` default in tests — it's `subscriber` and will silently fail owner-only routes if a test forgets.

## 4. Enforceable rules (grep-based CI checks)

The following patterns must fail CI when present in application code:

**ADR-003 (stats never cached):**
```regex
stats_cache|hit_rate_snapshots|daily_stats|verdict_history|flag_events
Cache::(remember|rememberForever)\s*\(\s*['"]stats
CREATE\s+MATERIALIZED\s+VIEW
```

**PERMISSION-MATRIX (cross-tenant leakage):**
```regex
\bFlag::(all|find|where|first|get)\b     # any static call outside FlagService/FlagPolicy/migrations
DB::table\(['"]flags['"]\)               # any raw query on flags
```

These become GitHub Actions steps in `.github/workflows/ci.yml` during Phase 1 close-out.

## 5. What we intentionally don't test yet

- **Full E2E via browser (Dusk / Playwright)** — Livewire's own `Livewire::test()` covers the interaction layer well enough at this scale. Add Dusk only if a specific flow starts breaking under refactors.
- **Static analysis (PHPStan / Larastan level 6+)** — deferred per CI-CD-PLAN.md's "Not in v1" list.
- **Load / stress tests** — deferred until real subscriber volume warrants; capacity targets in ARCHITECTURE.md §7 are the trigger.

## 6. How to add a test

1. If it's a stat calculation: extend `tests/Feature/Flag/FlagServiceStatsTest.php`, use `FlagFactory` states, assert against a manually-computed expected value.
2. If it's a Livewire component: `Livewire::test(ComponentClass::class, ['prop' => …])->call('action')->assertSet(…)`.
3. If it's a route guard: create user with explicit role, `$this->actingAs($user)->get('/route')->assertStatus(…)`.
4. Run: `/c/Users/doike/.config/herd/bin/php.bat artisan test --parallel` (or Herd's `php artisan test`).

## 7. Definition of "green" for a release

- All Pest tests pass (`--parallel`).
- Grep-based ADR-003 + PERMISSION-MATRIX checks return zero hits.
- `laravel pint --test` clean.
- `composer audit` + `npm audit --audit-level=high` clean.
- Manual smoke: log in → file a flag → mark hit → stats page updates.
