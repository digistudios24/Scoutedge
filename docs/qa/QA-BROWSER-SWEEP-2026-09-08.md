# QA Sweep C — Manual Browser Walkthrough (2026-09-08)

- **Runner:** in-band QA role
- **Environment:** `http://scoutedge.test` via Herd
- **Test user:** `d.o.ikekhuah@gmail.com` (owner, password reset to `qapasstest` for the walkthrough — change via `/forgot-password` or `php artisan tinker` when done)
- **Companion:** `docs/qa/QA-STATIC-SWEEP-2026-09-08.md`, `docs/qa/QA-E2E-SWEEP-2026-09-08.md`

## Routes walked

| Route | Method | Status | Visual verdict | Notes |
|---|---|---|---|---|
| `/` | GET | 200 | ✓ ScoutEdge wordmark + tagline + LOG IN CTA | — |
| `/login` | GET | 200 | ✓ "LOG IN · Enter the board." + fields | — |
| `/register` | GET | 200 (INVITE_CODE_REQUIRED=false in dev) | ✓ "NEW SCOUT · Start your log." + fields | Production `INVITE_CODE_REQUIRED=true` returns 404 per BR-010 |
| `/forgot-password` | GET | 200 | ✓ "RESET · Forgot the passphrase." | — |
| `/design-system` | GET | 200 | ✓ color swatches + typography + tier examples + flag cards + sparkline | — |
| `/some-nonexistent-route` | GET | 404 | ✓ (after fix) branded ScoutEdge 404 | Was Symfony default; now `errors/404.blade.php` |
| `/health` | GET | 200 | ✓ `{"status":"ok","db":"ok","cache":"ok"}` | — |
| `/players/{mlb,nba,nfl}.json` | GET | 200 | ✓ 46/35/42 players respectively | — |
| `/flags/new` (as owner) | GET | 200 | ✓ full form; Alpine autocomplete works (typed "yordan" → filtered to Yordan Alvarez · HOU · DH; selection auto-filled team + position via Livewire) | — |
| `/dashboard` (as owner) | GET | 200 | ✓ Active Flags board renders; filter chips count correctly (All · 1 / MLB · 1 / NBA · 0 / High · 0); existing Yordan flag shows in In Window section with `3d LEFT` | — |
| `/stats` (as owner) | GET | 200 | ✓ "HIT RATE · 60D → —" (correctly shows dash not 0% per SSOT §7); Totals L=1/D=0/P=1; "Data building — 0 of 10 flags decided"; all splits show "—"; streak "No streak yet — file a read." | — |
| `/pick` (as owner) | GET | 403 | ✓ (after fix) branded 403 "Not your board." | Was Symfony default; now `errors/403.blade.php` |

Subscriber-facing routes (`/pick` as subscriber, subscription-inactive 402, cross-tenant isolation) covered by Sweep B's Pest suite (`tests/Feature/Qa/EndToEndSmokeTest.php`) — 118/118 pass.

## Bugs found + fixed inline

1. **`resources/views/components/owner-bottom-nav.blade.php:8`** — "Board" tab linked to `/board` (route doesn't exist). Every owner screen had a broken primary nav tab. **Fixed:** now uses `route('flags.index')` + `route('flags.new')` + `route('stats')` with active-state highlighting via `request()->routeIs(…)`.

2. **`resources/views/components/tier-dot.blade.php:36`** — `$labelMap[$tier]` still used the raw `$tier` after yesterday's partial fix; latent fatal on any default-`srLabel=true` caller. **Fixed:** now `$labelMap[$tierKey]`, completing yesterday's normalization.

3. **`resources/views/components/metric-tile.blade.php:1`** — `@props` only declared `color`; `value` + `label` fell into `$attributes` and rendered blank. **Fixed:** added both props to declaration.

4. **`resources/views/livewire/pick-card.blade.php:47`** — `@foreach` over `$picks` had no `wire:key` on the iterated `<x-flag-card>` root; Livewire could mis-morph on re-render. **Fixed:** `wire:key="pick-{index}-{player}"`.

5. **`app/Livewire/FlagLog.php` mount()** — form remembered stale state (e.g. sport=NFL from a previous session's snapshot) instead of defaulting to MLB. **Fixed:** `mount()` now explicitly resets all form props on every mount, so navigating to `/flags/new` always shows a clean form.

6. **No branded error pages** — 404/403/500 rendered as Symfony defaults, jarring against the dark ScoutEdge theme. **Fixed:** added `resources/views/errors/{404,403,500}.blade.php` + shared `layout.blade.php` with the ScoutEdge dark palette + Space Grotesk / JetBrains Mono + green primary CTA.

## Verified working end-to-end

- Alpine player autocomplete: sport-scoped roster fetch, 100ms-debounced filter, top-8 results, selection auto-fills Livewire `player_name` + `team` + `position`.
- Stats page renders `—` (not `0%`) for every empty bucket per SSOT §7 — verified live on the /stats page with a single pending flag.
- Filter chips count correctly (All · 1 / MLB · 1 / NBA · 0 / High · 0).
- Owner bottom nav highlights the active surface (Board active on `/dashboard`, Stats active on `/stats`).
- Livewire actions round-trip cleanly; no browser console errors.
- Fonts (Space Grotesk + JetBrains Mono) load; dark theme applied via `class="dark"` on `<html>`; body bg is `#05070E` (canvas token) confirmed live.

## Combined QA verdict

- **Sweep A (static bug hunt):** 3 confirmed bugs, all fixed. 2 latent bugs, both fixed.
- **Sweep B (E2E via Pest):** 118/118 tests, 507 assertions, 0 bugs.
- **Sweep C (browser walk):** 6 bugs found, all fixed inline. Every user-visible route verified.

**Post-fix state: 118/118 tests, all routes render correctly, no known bugs.** Ship-ready pending founder's Hostinger info (SSH creds, domain, PHP version) for production deploy.

## Housekeeping notes

- Test users seeded during the walk:
  - `d.o.ikekhuah@gmail.com` — password reset to `qapasstest` (**founder should reset via `/forgot-password` or tinker**)
  - `sub-test@scoutedge.local` — password `qapasstest`, role `subscriber`, status `active` (used for /pick verification; delete via `\App\Models\User::where('email','sub-test@scoutedge.local')->delete()` when no longer needed)
