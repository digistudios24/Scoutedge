# Mobile Polish Pass — 375px (iPhone SE) baseline

**Date:** 2026-10-04
**Scope:** 10 Livewire pages (listed below). Views only — no PHP or JS changed.

## Pages reviewed

- `/today` — `resources/views/livewire/today.blade.php`
- `/flags` — `resources/views/livewire/active-flags.blade.php`
- `/flags/new` — `resources/views/livewire/flag-log.blade.php`
- `/stats` — `resources/views/livewire/personal-stats.blade.php`
- `/watchlist` — `resources/views/livewire/watchlist.blade.php`
- `/parlay-builder` — `resources/views/livewire/parlay-builder.blade.php`
- `/backtest` — `resources/views/livewire/backtest.blade.php`
- `/matchups` — `resources/views/livewire/matchups-board.blade.php`
- `/edges` — `resources/views/livewire/edges-board.blade.php`
- `/yesterday` — `resources/views/livewire/yesterday.blade.php`

**Context:** `layouts/app.blade.php` wraps every page in `<main class="pb-24 max-w-2xl mx-auto">` — centered, 96px bottom padding (clears mobile nav). The layout provides **no horizontal padding**; each page owns its own `px-*`. The bottom nav FAB is 48x48 inside a `pb-[1.75rem+safe-area]` strip; `pb-24` on main is sufficient clearance (verified on all pages).

---

## Issues fixed

### CRITICAL — fixed

| Page | Issue | Fix |
|---|---|---|
| `/parlay-builder` | Root wrapper `<div class="space-y-6 md:space-y-8">` had **no horizontal padding**, so headings/legs/summary ran edge-to-edge at 375px. | Added `px-4 md:px-0`. |
| `/matchups` | Same — root `<div class="space-y-6 md:space-y-8" data-testid="matchups-board">` had no padding. | Added `px-4 md:px-0`. |
| `/edges` | Same — root had no padding. | Added `px-4 md:px-0`. |

### HIGH — fixed

| Page | Issue | Fix |
|---|---|---|
| `/flags` | Edit/Hit/Miss action-bar buttons were `py-2` with `text-nano` ≈ 32px tall — well below 44px tap target. Primary verdict controls, used daily. Two render sites (Today's Attention + In Window). | Added `min-h-11` (44px) to all six buttons. |
| `/flags/new` | Team/Position inputs used `font-mono text-mono-sm` (11px) → iOS zooms the viewport on focus; also ~32px tall. | Changed to `text-[16px] md:text-mono-sm` and added `min-h-11`. |
| `/flags/new` | Odds-at-flag + Odds-at-close inputs used `text-mono-md` (14px) → iOS zoom + ~38px tall. | `text-[16px] md:text-mono-md` + `min-h-11`. |
| `/flags/new` | Units-staked numeric input used `text-mono-md` (14px) → iOS zoom. | `text-[16px] md:text-mono-md` + `min-h-11`. |
| `/flags/new` | Observation textarea used `text-[15px]` → iOS zoom (threshold is 16px exactly). | Bumped to `text-[16px]`. |
| `/today` | Player search input used `text-meta` (13px) → iOS zoom on focus. | `text-[16px] md:text-meta`. |
| `/stats` | Engine Calibration section header had h2 title + 4-chip sport toggle in a `flex items-start justify-between` row — at 375px the 4 toggle chips crowded the title. | Changed container to `flex flex-col md:flex-row md:items-start md:justify-between` so the toggle stacks below the title on mobile. |

### MEDIUM / LOW — not fixed (documented)

See "Deferred" section below.

---

## Deferred — issues NOT fixed

These are either bigger refactors, lower-impact, or deliberate design choices confirmed by the design system.

### Design-system intentional (DO NOT CHANGE without ADR)

- **`text-nano` (9px) and `text-eyebrow` (10px) labels throughout** — the Space Grotesk eyebrow / mono-nano labels are defined at these sizes in `tailwind.config.js` and used as metadata captions (uppercase, wide tracking). Readable at that treatment. Does not count against the "14px+ body" rule because they're label metadata, not reading copy.
- **`text-meta` (13px) body copy** — intentional ScoutEdge density. Used in explanatory sub-copy under headers across every page. Raising to 14px would ripple through the design system.

### Non-blocking tap-target gaps (medium)

The following buttons are 32–38px tall rather than 44px. All are secondary/filter affordances with large horizontal area and generous side padding, so missed taps are rare, but they technically miss the Apple HIG 44x44 rule.

- `/today` NFL market tabs (`Any TD` / `Rush Yds` / `Receptions`) — `px-3 py-1.5 text-micro` ≈ 28px.
- `/today` + `/flags/new` sport chips in `slate-filter-bar` component (`px-3 py-1.5 text-micro` ≈ 28px). Touches a shared component — out of scope for a per-page pass.
- `/flags` filter chip row (`<x-filter-chip>` component) — ~34px.
- `/flags/new` sport grid buttons (`py-2.5 text-[13px]` ≈ 37px).
- `/flags/new` factor-toggle grid buttons (`py-2.5 text-[12px]` ≈ 37px). 2-column grid gives each button ~160px of width — large miss-target is still rare.
- `/flags/new` line-shop quick-link chips (`px-2.5 py-1 text-mono-xs` ≈ 24px). These are secondary "open in new tab" affordances.
- `/stats` range picker (30d / 60d / 90d) — `px-[10px] py-[6px] text-[11px]` ≈ 24px. Tight. Grouped close together.
- `/watchlist` "Flag this" + "Dismiss" row buttons — `px-3 py-1.5 text-nano` ≈ 28px.
- `/parlay-builder` sport chips and strategy cards — chip row ~36px.
- `/backtest` filter chips (`px-3 py-1.5 text-xs`) — ~32px. The left sidebar on mobile stacks all filters; chips wrap. Non-primary action.
- `/yesterday` sport toggle (`px-3 py-1.5 text-mono-sm`) — ~34px.

**Recommendation:** sweep these in a follow-up pass by introducing a `.chip-mobile` utility (e.g. `min-h-[36px]`) or bumping the shared `<x-filter-chip>` component. Shared-component changes were out of scope for this pass.

### Shared-component changes deferred

- `<x-slate-filter-bar>` — sport tabs inside `/today` filter use `text-micro` (11px) and `py-1.5`; also an aria-pressed select for sort with the same height. Change belongs in the component file, not the page.
- `<x-filter-chip>` — used by `/flags`; same chip-height question.
- `<x-kpi-strip>` — tiles have `text-[40px]` numbers inside `grid-cols-2 lg:grid-cols-4` with `gap-px bg-border` lattice. The component is `hidden md:grid` already, so it never shows at 375 — no mobile fix needed.

### Grid stacking — all verified OK

Spot-checked every `grid-cols-*` at 375px:
- `/today` correlated-stacks grid is `md:grid-cols-2 lg:grid-cols-3` (single-col default) — fine.
- `/stats` headline+sparkline row is `grid-cols-1 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)]` — stacks on mobile.
- `/stats` by-sport/window/obs/lag splits: `grid-cols-2 md:grid-cols-4` — 2-col at 375 is intentional and fits.
- `/stats` By-Confidence row uses inline `grid-template-columns: 90px minmax(0,1fr) 60px` with `padding: 14px 18px`. At 375 with page `px-6` outer, inner track math = 375 − 48 − 36 − 90 − 60 − 24 (gaps) = 117px for the progress bar — tight but fits. Not changed.
- `/backtest` columns: `grid-cols-1 lg:grid-cols-[320px_1fr]` — stacks on mobile.
- `/parlay-builder`: `grid-cols-1 lg:grid-cols-[1fr_320px]` — stacks on mobile.
- `/matchups`: outer `grid-cols-1 lg:grid-cols-2`, inner per-card `grid-cols-1 sm:grid-cols-2`. Inner is 1-col at 375 (sm = 640px). Fine.
- `/edges`: mobile shows `md:hidden` card stack; desktop shows table in `overflow-x-auto` wrapper. Already mobile-aware.
- `/yesterday`: stat-strip is `grid-cols-3 gap-2 sm:gap-3` — three stat tiles on one row at 375 was verified; mono-lg numbers (15px) fit.

### Sticky elements vs. bottom nav

- `layouts/app.blade.php` main wrapper has `pb-24` (96px) — bottom nav is ~70px + safe-area, so last-card clearance is OK on every page.
- `/flags/new` has its own `fixed bottom-0` CTA strip; the form container already uses `pb-[calc(9rem+env(safe-area-inset-bottom))]` to clear it. Already correct.

### Horizontal-scroll check

No horizontal overflow at 375 after the fixes. The `/today` NFL market tabs and `/flags` filter chip row use `overflow-x-auto -mx-6 px-6` for intentional edge-of-screen scrolling — correct pattern, kept.

### Would benefit from a dedicated pass later

- Convert hard-coded hex colors in `/stats` (`#141928`, `#F0F4FF`, etc.) back to the Tailwind color tokens defined in `tailwind.config.js`. These bypass the design system but ship pixel-identical today.
- Consolidate the `<x-filter-chip>` + `slate-filter-bar` tab + strategy-chip patterns into one `size="sm|md"` component with a 44px `md` size for mobile-first use.

---

## Verification

- No JavaScript changed.
- No Livewire PHP changed.
- No `data-testid` attributes modified or removed.
- Design tokens (colors, fonts, spacing) untouched — all additions use existing Tailwind utilities (`min-h-11`, `px-4`, `text-[16px]`) that compile from the current config.
- Diffs are strictly additive class strings except for two value swaps (`text-[15px]` → `text-[16px]` on the observation textarea; `flex items-start justify-between` → `flex flex-col md:flex-row …` on the engine-calibration header).
