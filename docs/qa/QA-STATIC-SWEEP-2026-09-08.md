# QA Static Sweep — 2026-09-08

Scope: `app/Livewire/`, `app/Services/`, `app/Models/`, `app/Enums/`,
`app/Http/Middleware/`, `app/Http/Controllers/`, `resources/views/`,
`routes/`, `bootstrap/`. Vendor/build/storage/docs skipped.

## Confirmed bugs (must fix)

1. **resources/views/components/owner-bottom-nav.blade.php:8** — Board tab
   links to `url('/board')`, a route that does not exist. Every owner
   screen shows a bottom nav whose primary tab 404s. **Fix:** replace
   with `route('flags.index')`. (While here, lines 22, 31 use
   `url('/flags/new')` and `url('/stats')` — swap to `route('flags.new')`
   and `route('stats')` for consistency and portability.)

2. **resources/views/components/tier-dot.blade.php:36** — Yesterday's fix
   normalized `$tierKey` for `$bgMap` but left the label lookup at
   `$labelMap[$tier]`. If any caller passes a `ConfidenceTier` enum with
   `srLabel` defaulted to true, PHP fatals with "Cannot access offset of
   type App\Enums\ConfidenceTier on array". Currently every call site
   passes `:srLabel="false"` so the fatal is latent, but the fix is
   trivial and matches yesterday's intent. **Fix:** `$labelMap[$tierKey]`.

3. **resources/views/components/metric-tile.blade.php:1** — `@props`
   declares only `color`; the template references `$value` (line 19) and
   `$label` (line 22). Passing `<x-metric-tile value="73" label="Logged"/>`
   spills into `$attributes`, so `{{ $value ?? '' }}` and
   `{{ $label ?? '' }}` render blank. Only referenced by
   `design-system.blade.php` (dev-only route) — the personal-stats view
   already inlines its own tiles with a comment calling out this bug
   (`personal-stats.blade.php:212`). **Fix:** add
   `'value' => null, 'label' => null` to `@props`.

## Likely bugs (probably fix)

4. **Missing `wire:key` on `@foreach` in Livewire views.** Livewire 3
   diffing is safest with a stable key on the iterated root element.
   Static loops (hardcoded lists of 3 buttons) are usually fine, but the
   data-driven one below is the most concerning:
   - `resources/views/livewire/pick-card.blade.php:47` — iterates
     `$picks` and renders `<x-flag-card>` with no wrapping wire:key.
   Static / low-risk but still non-conforming:
   - `resources/views/livewire/flag-log.blade.php:66, 248, 288`
   - `resources/views/livewire/onboarding.blade.php:4, 55`
   - `resources/views/livewire/personal-stats.blade.php:138, 309, 350,
     376` (the SVG `@foreach` at :272 and :277 are harmless — inside a
     static SVG shell that isn't Livewire-managed).

5. **`resources/views/components/flag-card.blade.php:96, 192, 228`** —
   passes `:tier="$tier"` where `$tier` comes from `$get('confidence_tier')`
   on an Eloquent Flag model. That model casts `confidence_tier` to the
   `ConfidenceTier` enum, so `$tier` is an enum instance. Currently safe
   because every call sets `:srLabel="false"`, dodging bug #2. Fix #2
   above and this concern evaporates.

## False positives / already-OK patterns

- **Rule::in / Rule::enum** — the only `Rule::in()` left is
  `Rule::in([1, 2, 3])` for `conversion_window_days` (integers, not an
  enum) in `FlagLog.php:86`. Correct.
- **Unscoped `Flag::` queries** — all `Flag::query()` / static calls live
  in `FlagService`, `PickCardService`, or `ActiveFlags::ownedFlag()`.
  Every one is scoped by `user_id` (via `->forUser()` or `->where('user_id',
  …)`). No cross-tenant leaks.
- **`Cache::remember` on stats** — none. Only vendor hits (a Livewire
  `#[Computed]` cache option that ScoutEdge does not use).
- **Blade `route(...)` names** — every `route('…')` name in views
  resolves to a defined route in `routes/web.php` or `routes/auth.php`
  (`login`, `register`, `password.request`, `logout`, `flags.index`,
  `flags.new`, `dashboard`, `stats`, `pick.today`, `profile`, `home`,
  `onboarding`).
- **`{!! !!}`** — no occurrences under `resources/views/`.
- **Alpine `x-model` colliding with `wire:model`** — the FlagLog player
  input at `flag-log.blade.php:103` uses `x-model="query"` (local Alpine
  state) and syncs to Livewire manually via `$wire.set('player_name', …)`.
  No dual binding on the same field. Team/position inputs use
  `wire:model.blur` only. Clean.
- **Hardcoded `href="/…"` / `action="/…"` in Blade** — none.
  `owner-bottom-nav.blade.php` uses the `url()` helper (see #1) but
  that's the correct helper family; the underlying paths are the issue.
- **`User::$fillable`** — declared via `#[Fillable(['name','email',
  'password'])]`. `role`, `subscription_status`, `subscription_started_at`,
  `whop_customer_id` are all correctly excluded.
- **CSRF on non-Livewire forms** — both non-Livewire forms
  (`layouts/subscriber.blade.php:31`, `errors/subscription-inactive.blade.php:48`)
  carry `@csrf`. Every other `<form>` uses `wire:submit`.
- **`abort_unless` role checks in Livewire `mount()`** — present on
  every component: `FlagLog:62`, `ActiveFlags:61`, `PersonalStats:31`
  (all `role === 'owner'`), `PickCard:32` (subscriber + active/trialing),
  `Onboarding:35` (auth check only — appropriate, both roles onboard).

## Coverage notes

- Files scanned: all 5 Livewire full-page components; both Services;
  User + Flag models; all 3 enums; all 3 custom middleware;
  HealthController; every Blade view under `resources/views/`
  (components, livewire/, layouts/, errors/, auth pages, welcome,
  profile, dashboard, design-system); `routes/web.php`,
  `routes/auth.php`, `bootstrap/app.php`, `config/scoutedge.php`.
- Skipped per brief: `vendor/`, `node_modules/`, `public/build/`,
  `storage/`, `database/`, `docs/`.
- No grep pattern returned an unmanageable result set.
- `route:list` was not executed (task said "do not run the app");
  cross-referenced route names against the two route files directly.
