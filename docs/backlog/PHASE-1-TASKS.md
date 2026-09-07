# Phase 1 Task Backlog — The Scouting Log

**Phase:** 1 — Auth + Flag logging system
**Owner:** Olivia (program-manager)
**Status:** DRAFT — awaiting Gate 11 ready-check by Rafael (engineering-manager)
**Founder plan:** parallel Agent A (Auth) / Agent B (Flag log UI + form) / Agent C
(Flag model + business logic) — see `docs/decisions/FOUNDER-DECISIONS-LOG.md`.

Legend: **Size** S ≤ half-day · M ≤ 1.5 days · L ≤ 3 days. Tasks are one-session-sized
by construction. Every `BR-nnn` reference resolves in `docs/ssot/SSOT.md §4`.

---

## Group 0 — Prerequisites (must land before any Group A/B/C task starts)

## TASK-001 — Author `docs/testing/TEST-STRATEGY.md`
- **Owner:** Hannah (qa-lead)
- **Depends on:** none
- **Why blocking:** ADR-004 exception **E4** requires the per-project TEST-STRATEGY
  before Gate 11 will pass any Phase 1 task.
- **Acceptance criteria:**
  - Pest as the test runner; unit vs feature vs browser split defined.
  - Coverage targets for FlagService (100% of BR-002, BR-005, BR-006, BR-012 math).
  - Test-data strategy: factories for `flags`, `users`; deterministic seeding for
    stat calcs.
  - Definition of "green build" for Gate 13.
- **Size:** M · **Mockup:** N/A

## TASK-002 — Laravel 12 scaffold (Wave 2C)
- **Owner:** Omar (backend-lead)
- **Depends on:** none (parallel with TASK-001)
- **Acceptance criteria:**
  - `composer create-project laravel/laravel` at repo root per `docs/deployment/REPO-SETUP.md`.
  - Breeze installed with **Blade + Livewire** stack per ADR-001.
  - `.env.example` includes `APP_TIMEZONE=America/New_York`, `INVITE_CODE_REQUIRED=true`
    per BR-013 / BR-010 / S1.
  - `php artisan test` green on a fresh install.
- **Size:** M · **Mockup:** N/A

## TASK-003 — Apply Chloe's `tailwind.config.js` from draft
- **Owner:** Chloe (frontend-lead)
- **Depends on:** TASK-002
- **Acceptance criteria:**
  - `docs/frontend/tailwind.config.js.draft` copied to project root `tailwind.config.js`.
  - Tokens compile; dark theme is the only theme (BR / DESIGN-SYSTEM: dark-only v1).
  - `npm run build` green.
- **Size:** S · **Mockup:** N/A

## TASK-004 — Build `/design-system` showcase page
- **Owner:** Chloe (frontend-lead)
- **Depends on:** TASK-002, TASK-003
- **Acceptance criteria:**
  - Route `/design-system` renders every anonymous Blade component from
    `resources/views/components/scoutedge/` per DESIGN-SYSTEM-SHOWCASE-PLAN.md.
  - All three confidence tiers (BR-003) shown side-by-side; window chips (BR-004);
    sport toggle (BR-009).
  - Route restricted to `local`/`staging` env; 404 in production.
- **Size:** L · **Mockup:** design-system reference page (per plan doc)

## TASK-005 — Apply Ingrid's draft migrations
- **Owner:** Boris (database-engineer) — reviewed by Ingrid
- **Depends on:** TASK-002
- **Acceptance criteria:**
  - `2026_09_07_000001_create_flags_table.php` and
    `2026_09_07_000002_add_role_and_subscription_to_users_table.php` copied from
    `docs/database/migrations-draft/` to `database/migrations/`.
  - `php artisan migrate:fresh` succeeds on MySQL 8; all indexes from DB-DESIGN §5
    present (checked via `SHOW INDEXES`).
  - `role ENUM('owner','subscriber')` and no `users.timezone` column (C1, C2).
- **Size:** S · **Mockup:** N/A

## TASK-006 — `git init` + push to `Daniel01315/scouting-log` (private)
- **Owner:** Jonas (devops-lead)
- **Depends on:** TASK-002, TASK-005
- **Acceptance criteria:**
  - Repo renamed locally per J4; remote created private on GitHub.
  - `main` branch protected; `.gitignore` per Laravel defaults + `/private`.
  - Baseline CI (composer install + `php artisan test`) green on first push per
    CI-CD-PLAN.md.
- **Size:** S · **Mockup:** N/A · **Waiting on:** none for creation; J2 for env
  wiring can defer.

---

## Group C — Flag model + business logic (Agent C track — parallel-safe)

Tests-before-UI per founder's Phase 3 principle applied early: every stat/lifecycle
calc gets Pest coverage BEFORE the Group B UI can consume it.

## TASK-010 — Flag Eloquent model with query scopes
- **Owner:** Lucas (backend-developer) · reviewed by Omar
- **Depends on:** TASK-005
- **Acceptance criteria (map to SSOT):**
  - Scopes: `active`, `expiringToday`, `bySport`, `byConfidence`, `decided`, `pending`.
  - `$fillable` excludes `verdict`, `verdicted_at` (BR-005 correction path goes
    through FlagService, not mass-assign).
  - Soft-delete trait applied (BR-014).
  - `sport`, `confidence`, `window` casts / enum validation match BR-003/004/009.
- **Size:** M · **Mockup:** N/A

## TASK-011 — FlagService: create / decide / expire
- **Owner:** Omar (backend-lead)
- **Depends on:** TASK-010
- **Acceptance criteria:**
  - `create(array $attrs, User $owner): Flag` — enforces BR-007 (200-char cap),
    BR-008 (required fields), BR-009/003/004 enums.
  - `decide(Flag $flag, 'hit'|'miss', User $owner): Flag` — enforces BR-005 (no
    return to active), updates `verdicted_at`.
  - `expire(Flag $flag): Flag` — computed expiry logic (BR-006), idempotent.
  - Every call authorized against BR-011 (owner-only writes).
- **Size:** L · **Mockup:** N/A

## TASK-012 — FlagService: stats derivation
- **Owner:** Omar (backend-lead)
- **Depends on:** TASK-011
- **Acceptance criteria (BR-002 compliance):**
  - `hitRate(range, filters)`, `streak(range)`, `breakdownBySport(range)`,
    `breakdownByConfidence(range)`, `trendSeries(range)` — all computed from
    `flags` table on every read; no cache, no `stats_cache` table (ADR-003).
  - Empty-range returns "—" sentinel (SSOT §7), never a fake 0%.
  - Tiebreak in BR-012 (earliest filed wins) implemented via SQL `ORDER BY
    filed_at ASC`.
- **Size:** L · **Mockup:** N/A

## TASK-013 — Pest tests for FlagService (BEFORE any UI reads it)
- **Owner:** Tomas (test-automation-engineer) · pair with Hannah
- **Depends on:** TASK-011, TASK-012, TASK-001
- **Acceptance criteria:**
  - Coverage of BR-002/005/006/007/008/012 to 100% per TEST-STRATEGY.md.
  - Deterministic date fixtures anchored to `APP_TIMEZONE=America/New_York` (BR-013).
  - "Verdict correction" test proves updated_at moves; no history row (BR-005 / C-P2).
  - Green in CI (TASK-006).
- **Size:** L · **Mockup:** N/A

---

## Group A — Auth (Agent A track)

## TASK-020 — Laravel Breeze auth flows + owner/subscriber role middleware
- **Owner:** Omar (backend-lead)
- **Depends on:** TASK-002, TASK-005
- **Acceptance criteria:**
  - Breeze Blade+Livewire login, logout, password-reset flows working.
  - `EnsureOwner` middleware (BR-011) — reads `is_owner` accessor over `role` enum
    per C2 mapping. Applies to Flag Log / Active Flags / Stats routes.
  - `getIsOwnerAttribute()` accessor on `User` returns `role === 'owner'`.
  - `$fillable` excludes `role`, `subscription_status` (hardening checklist).
- **Size:** L · **Mockup:** login / auth screens per ScoutEdge.dc.html

## TASK-021 — `users:make-owner {email}` artisan command
- **Owner:** Lucas (backend-developer)
- **Depends on:** TASK-020
- **Acceptance criteria:**
  - `php artisan users:make-owner {email}` promotes an existing user to `role=owner`
    per OWNER-MGMT.md exactly. Errors if user missing.
  - Refuses in production unless `--force` supplied AND `APP_ENV=production` prompt
    confirmed (OWNER-MGMT).
  - Emits an `auth_events` row per THREAT-MODEL (S3 retention 1y).
- **Size:** S · **Mockup:** N/A

## TASK-022 — Feature-flag `/register` OFF via `INVITE_CODE_REQUIRED`
- **Owner:** Lucas (backend-developer) · security-reviewed by Aisha
- **Depends on:** TASK-020
- **Acceptance criteria (BR-010 / S1):**
  - When `INVITE_CODE_REQUIRED=true`, `/register` returns HTTP 404 (not 403 — do
    not advertise existence).
  - Password reset still works for existing users.
  - Feature test covers both env states.
- **Size:** S · **Mockup:** N/A

## TASK-023 — Protected route registration + smoke tests
- **Owner:** Yuki (frontend-developer)
- **Depends on:** TASK-020
- **Acceptance criteria:**
  - `/flag-log`, `/active-flags`, `/stats` all require auth + `EnsureOwner`.
  - Unauth request redirects to `/login`; subscriber-role request returns 404
    (BR-011).
- **Size:** S · **Mockup:** N/A

---

## Group B — Flag log UI + form (Agent B track)

## TASK-030 — `App\Livewire\ScoutEdge\FlagLog` + layout wiring
- **Owner:** Chloe (frontend-lead)
- **Depends on:** TASK-004, TASK-020
- **Acceptance criteria:**
  - Route `/flag-log` renders inside `owner.blade.php` layout per
    COMPONENT-ARCHITECTURE §2.
  - Renders all four states (loading / empty / error / success) via `@switch($state)`
    (§5 template convention).
- **Size:** M · **Mockup:** ScoutEdge.dc.html screen 1 (Daily Flag Log)

## TASK-031 — `App\Livewire\ScoutEdge\FlagForm` nested component
- **Owner:** Yuki (frontend-developer)
- **Depends on:** TASK-030, TASK-011
- **Acceptance criteria:**
  - Fields: `sport` (BR-009 toggle), `player_name` (required),
    `confidence` (BR-003 three-tier), `window` (BR-004 1/2/3 chip),
    `observation` (BR-007 200-char cap with live counter).
  - Client cap turns amber at 90%, red at 100%; server rejects >200 (BR-007).
  - Time-to-file target ≤ 30s on mobile per SSOT §6 — no page reload, submit is
    Livewire action calling `FlagService::create`.
  - Emits `flag-filed` event; parent refreshes list.
- **Size:** L · **Mockup:** ScoutEdge.dc.html screen 1 (Flag form)

## TASK-032 — Today's-flags list on Flag Log screen
- **Owner:** Yuki (frontend-developer)
- **Depends on:** TASK-030, TASK-010
- **Acceptance criteria:**
  - Below the form, list of today's flags (owner-filed, `filed_date = today` in
    `APP_TIMEZONE`).
  - Uses shared anonymous `<x-scoutedge.flag-card>` in `flag-log-today` variant.
  - Empty state renders per COMPONENT-ARCHITECTURE §5.
- **Size:** M · **Mockup:** ScoutEdge.dc.html screen 1 (Today's flags)

## TASK-033 — Mobile responsive pass on Flag Log
- **Owner:** Yuki (frontend-developer)
- **Depends on:** TASK-031, TASK-032
- **Acceptance criteria:**
  - Renders correctly at 375×812 (iPhone 13 mini baseline).
  - Bottom-nav shell visible from `owner.blade.php`.
  - 30-second time-to-file measured on real mobile emulation — recorded in
    QA notes for Gate 13.
- **Size:** S · **Mockup:** ScoutEdge.dc.html screen 1 mobile view

---

## Group Z — Phase 1 close-out

## TASK-090 — Phase 1 exploratory QA pass
- **Owner:** Hannah (qa-lead)
- **Depends on:** TASK-023, TASK-033, TASK-013
- **Acceptance criteria:**
  - Manual pass against SSOT §6 Phase 1 success criteria (excluding the 21-day
    live run — that starts after ship).
  - Known-defects list produced; Gate 13 verdict issued.
- **Size:** M

## TASK-091 — AppSec review of auth + flag write paths
- **Owner:** Dmitri (appsec-reviewer)
- **Depends on:** TASK-020, TASK-021, TASK-022, TASK-011
- **Acceptance criteria:**
  - Gate 14 review per HARDENING-CHECKLIST; mass-assignment audit, session config,
    CSRF on Livewire actions, `/register` feature-flag confirmed OFF.
- **Size:** M

## TASK-092 — Deploy Phase 1 to Hostinger
- **Owner:** Owen (release-manager) · with Jonas
- **Depends on:** TASK-091, and founder items **J1 / J2 / J3** resolved
- **Acceptance criteria:**
  - Deploy per HOSTINGER-DEPLOY.md; `users:make-owner` run for Daniel's email;
    smoke test the file→verdict loop.
  - Gate 17 sign-off recorded.
- **Size:** M · **Blocked until:** J1 (SSH), J2 (domain), J3 (PHP + cron).

---

_Total: 20 tasks._ Group C (10–13) and Group A (20–23) may run parallel once
prerequisites land; Group B (30–33) begins the moment TASK-004 and TASK-011 exist.
