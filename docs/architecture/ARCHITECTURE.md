# Architecture — The Scouting Log (ScoutEdge)

Owner: chief-architect (Sophia) | Status: draft | Version: 0.1
Last updated: 2026-09-07 | Approved by: (cto at Gate 4)

## 1. Context

The Scouting Log is a personal sports scouting log. In Phase 1 it is a single-user
web app used by the founder (Daniel) to log "flags" — observations that a player is
due to convert — and to track whether those reads pay off. In Phase 2 a curated,
public-facing pick card is sold to subscribers through Whop; ScoutEdge remains the
system of record and Whop is the paywall/identity provider for subscribers.

```mermaid
graph LR
  Owner[Owner<br/>Daniel]
  Sub[Subscriber<br/>Phase 2]
  Whop[(Whop<br/>billing + identity)]
  Cron[Hostinger cron<br/>* * * * *]
  App[ScoutEdge<br/>Laravel + Livewire]
  DB[(MySQL 8<br/>flags, users, jobs, cache, sessions)]

  Owner -->|HTTPS<br/>owner UI| App
  Sub -->|HTTPS<br/>pick-card page| App
  Cron -->|schedule:run<br/>queue:work --stop-when-empty| App
  App --> DB
  Sub -.->|OAuth / license check| Whop
  Whop -.->|webhook: subscription events| App
```

Users: Phase 1 = one owner. Phase 2 = one owner + N subscribers (read-only pick
card, no logging). External systems: Whop (Phase 2 only). No real-time sports
data feed in v1 — verdicts are entered by the owner.

## 2. Stack selection

Locked by the founder before this doc; ADR-001 records the rationale.

| Layer | Choice | ADR |
|---|---|---|
| Language / runtime | PHP 8.3 | ADR-001 |
| Backend framework | Laravel 12 | ADR-001 |
| UI layer | Livewire 3 + Blade + Tailwind (compiled via Vite) | ADR-001 |
| Auth scaffolding | Laravel Breeze (Blade + Livewire stack) | ADR-001 |
| Database | MySQL 8 | ADR-001 |
| Cache / sessions / queue driver | `database` (MySQL-backed) | ADR-002 |
| Background workers | `php artisan queue:work --stop-when-empty` via cron | ADR-002 |
| Scheduler | `php artisan schedule:run` via cron (every minute) | ADR-002 |
| Hosting | Hostinger shared hosting | ADR-002 |
| CI/CD | GitHub → Hostinger Git deploy | ADR-002 |
| Testing | Pest | ADR-001 |
| Subscriber identity/billing (Phase 2) | Whop | future ADR |

## 3. Module map

The system is a modular monolith. One folder per module under `app/Domain/<Module>`,
one owning developer agent, one bounded set of entities. Cross-module traffic goes
through each module's public service class — never through another module's Eloquent
models.

| Module | Purpose | Owns entities | Public interface | Builder |
|---|---|---|---|---|
| Auth | Owner login, session, password reset | User, Session (session driver row) | Breeze routes + `AuthService` for programmatic checks | backend-lead |
| Flag | Create / list / decide / expire flags — the write path | Flag | `FlagService` (create, decide, list active), Livewire components: `FlagForm`, `ActiveBoard` | backend-lead + frontend-lead |
| Stats | Read-only derivations of hit rate, trend, splits | (none — computes from Flag) | `StatsService` (byRange, byConfidence, bySport, byWindow, trend, streak), Livewire `StatsPage` | backend-developer |
| Subscription (Phase 2) | Verify a Whop subscriber and gate the pick card | WhopWebhookEvent (audit) | `SubscriptionService::isEntitled(user)`, Whop webhook controller | backend-lead |
| PickCard (Phase 2) | Public/curated pick card page for subscribers | (none — reads Flag via a curated projection) | Livewire `PickCardPage`, `PickCardService::visibleToSubscribers()` | backend-developer + frontend-developer |

Ownership rule enforced at review: no module ever queries another module's table
directly; it calls that module's service. This is the boundary that lets Phase 2
ship without touching Phase 1 logic — PickCard reads Flag through a
`PickCardService` projection so we can filter, delay, or redact without changing
the write path.

## 4. Deployment topology

Two environments: **local** (Herd or Laravel Sail on Daniel's Windows machine) and
**production** (Hostinger shared hosting, one domain). No staging in Phase 1; a
Whop-gated preview URL is added in Phase 2.

Layout on Hostinger (see ADR-002 for the why):

```
/home/<user>/
  domains/<domain>/
    private/
      .env
    scoutedge/            <- Laravel app root (NOT web-accessible)
      app/  bootstrap/  config/  routes/  storage/  vendor/  ...
      public/             <- symlinked into public_html
    public_html/          <- web root, contains Laravel's public/ contents
```

Processes:
- **Web** — Apache/LiteSpeed serves `public_html/index.php` (Laravel front controller).
- **Scheduler** — one cron entry, every minute: `php /home/.../scoutedge/artisan schedule:run >> /dev/null 2>&1`.
- **Queue worker** — a second cron entry, every minute: `php /home/.../scoutedge/artisan queue:work --stop-when-empty --tries=3 --max-time=55` (bounded so a shared-host process cap never kills a runaway).

Scaling strategy: none required in Phase 1 (single-user). Phase 2 revisit trigger:
sustained > 200 concurrent subscribers on pick-card refresh, or scheduler backlog
> 60s — either forces the VPS re-evaluation captured in ADR-002.

## 5. Cross-cutting decisions

- **Authentication.** Laravel Breeze (Blade + Livewire) for the owner. Phase 2 subscribers authenticate via Whop OAuth; we store a `whop_subscriber_id` on our `User` row and never mint our own password for them.
- **Authorization / tenancy.** Two contexts: **owner** and **subscriber**. Owner sees write UI (flag form, active board, personal stats). Subscriber sees only the PickCard route. Enforced by middleware (`role:owner`, `role:subscriber`) and by each Livewire component asserting context on mount. Full matrix owned by security-lead.
- **Background jobs.** Database queue. Uses: expiring stale flags at their `expires_at`, sending Whop webhook acknowledgements, future email digests. Jobs must be idempotent — the cron-driven `--stop-when-empty` worker may restart mid-batch.
- **Scheduled tasks.** `App\Console\Kernel` registers: `flags:expire` (every minute), `stats:warm-nothing` (deliberately empty — see ADR-003), Whop reconciliation (Phase 2, hourly).
- **File storage.** Local filesystem under `storage/app` in Phase 1 (no user uploads). Phase 2 revisit if we accept media.
- **Caching policy.** MySQL `cache` table for framework/Livewire needs only. **Stats are never cached.** ADR-003 is binding on this point.
- **Observability.** Laravel's daily log channel → `storage/logs/laravel-YYYY-MM-DD.log`, rotated 14 days. Sentry (free tier) for exceptions in production. No APM in Phase 1.
- **Health check.** Public `/health` endpoint returns HTTP 200 with `{"status":"ok","db":"ok","cache":"ok"}` when a `SELECT 1` on MySQL and a round-trip on the `cache` table both succeed within 500 ms; returns HTTP 503 with the same JSON (failing fields set to `"fail"`) otherwise. Used by an hPanel uptime monitor plus manual `curl` for on-call. No auth (returning DB liveness is not sensitive). Non-negotiable per SECURITY-STANDARDS #4.
- **Error tracking.** Sentry PHP SDK, DSN in `.env`.
- **Time zone.** Phase 1 uses a fixed `APP_TIMEZONE='America/New_York'` set in `.env`; all "close of day" and expiry calculations run in that zone. There is **no `users.timezone` column** in Phase 1 (single owner, East Coast). `_date` columns store calendar dates in APP_TIMEZONE. Phase 2 subscriber-facing dates render in the subscriber's browser TZ via a small Alpine snippet — server never assumes the subscriber's zone. If Phase 2+ introduces a non-EST owner or per-subscriber date computation, add `users.timezone VARCHAR(64) NULL` (see DB-DESIGN.md §2). Aligns with SSOT BR-013 and FOUNDER-DECISIONS-LOG.md #C1.
- **Dark-mode-only, mobile-first.** The Blade layout hard-sets `class="dark"` on `<html>` and Tailwind's screens are consumed mobile-first at the design breakpoints (390 / 375 px). No light-mode CSS is shipped in v1.
- **No real-time data feed.** No polling of a stats provider, no WebSocket server (Hostinger cannot host one). Verdicts are manual: the owner taps Hit/Miss on each flag card. Livewire's `wire:poll.30s` on the Active Board is the only "near-real-time" affordance and it is a plain HTTP request.

## 6. Request lifecycle & how Livewire fits

1. Browser requests a route (e.g. `/flags`). Apache hands the request to `public_html/index.php`, which boots Laravel via the framework path in `scoutedge/`.
2. The route resolves to a Blade view that renders one or more Livewire components (`<livewire:active-board />`).
3. On first render Livewire produces plain HTML with a serialized component state payload.
4. User interactions (`wire:click`, `wire:model`, `wire:submit`) POST to Livewire's `/livewire/update` endpoint with the payload; the component method runs server-side, mutates its state, and returns a diff of HTML that Livewire's client-side runtime patches into the DOM.
5. This is standard PHP request/response — no long-running process, no WebSocket — which is exactly why Livewire is the right fit for Hostinger.

Consequence: the "reactive UI" is server-driven. Every keystroke that participates in `wire:model.live` is a round-trip. We use `wire:model.blur` or `wire:model.debounce.400ms` on all Flag-form inputs to keep round-trips proportional to intent, not typing.

## 7. Capacity & performance targets

Phase 1 (one owner, low volume):
- p95 page render (Active Board with ≤ 50 flags): < 400 ms server time.
- Flag submit round-trip: < 500 ms server time.
- DB size in year one: < 50 MB (rough: 4 flags/day × 400 days × ~1 KB/row + indexes).

Phase 2 revisit triggers (any one forces the deployment ADR to be re-opened):
- Sustained > 5 req/s on the pick-card route.
- Stats query > 300 ms p95 (currently a live query against `flags`).
- Queue backlog > 60 s.
- Hostinger CPU throttling appears in logs.

## 8. Risks & open questions

| # | Risk | Mitigation | Status |
|---|---|---|---|
| R1 | Live stats query becomes slow as flags grow | Composite index `(user_id, decided_at)`; ADR-003 revisit trigger at 300 ms | open |
| R2 | Cron granularity is 1 min — expirations lag by up to 60 s | Acceptable; UI derives "closes tonight" from `expires_at`, not from `status='expired'` | accepted |
| R3 | Hostinger process caps kill `queue:work` mid-job | `--max-time=55` and idempotent jobs | mitigated |
| R4 | Design bundle references React + Supabase + Vercel (stale) | Frontend-lead re-derives Blade/Livewire components from tokens, not from HTML | open — must flag to head-of-product before Gate 4 |
| R5 | Timezone drift between "logged date" and "closes tonight" | Fixed `APP_TIMEZONE='America/New_York'`; `_date` columns store calendar dates in that zone; no per-user TZ conversion in Phase 1 | mitigated |
| R6 | Whop webhook replay / duplicate delivery (Phase 2) | Idempotency key on `WhopWebhookEvent`; ignore duplicates | planned |
| R7 | Founder is solo dev; bus factor 1 | Documentation-first; every module has a written interface | accepted |

## Linked ADRs

- `docs/adr/ADR-001-stack-choice.md` — Laravel + Livewire + MySQL.
- `docs/adr/ADR-002-hostinger-deployment-model.md` — shared-hosting deployment model.
- `docs/adr/ADR-003-ssot-derivation-principle.md` — flags are authoritative; stats are always live-derived.
