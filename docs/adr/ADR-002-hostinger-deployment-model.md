# ADR-002 — Hostinger shared-hosting deployment model

Owner: chief-architect (Sophia) | Status: accepted
Date: 2026-09-07 | Deciders: founder (Daniel), chief-architect (Sophia), devops-lead (Jonas)

## Context

ScoutEdge must deploy to the Hostinger shared-hosting account Digistudios24 already
pays for. Shared hosting has three properties that shape the entire operational
design:

1. Only the account's `public_html/` directory is web-accessible. Everything above it is safe from the browser but reachable from PHP.
2. There is no persistent process supervisor (no systemd, no PM2). Anything long-running has to be a cron-invoked process that terminates on its own.
3. There is no self-hosted Redis, no Node runtime, no WebSocket server — but there is MySQL, PHP 8.3, and cron with minute granularity.

Laravel assumes its own `public/` directory is the web root, and expects to run
workers via `queue:work` and scheduled tasks via `schedule:run`. This ADR captures
how those assumptions are satisfied on shared hosting without moving to a VPS.

## Options considered

| Option | Pros | Cons | Cost/risk |
|---|---|---|---|
| **A (chosen) — Deploy on Hostinger shared hosting; symlink `public/` into `public_html/`; `.env` outside webroot; queue + scheduler driven by cron; DB drivers for cache/session/queue** | Zero extra hosting spend; same account and Git-deploy flow as Digistudios24's other project; nothing new to learn operationally; deploy from GitHub via Hostinger's built-in Git integration | Cron granularity is 60 s (expirations lag up to a minute); shared CPU means noisy neighbours are possible; no WebSocket; per-process time limits mean workers must be bounded | Low. Matches capability constraints exactly. |
| B — Rent a Hostinger VPS (or DigitalOcean droplet) and run systemd-managed workers + Redis | Real supervised workers; Redis queue; WebSocket server possible; no cron granularity ceiling | New monthly bill; more surface area to secure (SSH, firewall, patches); founder becomes his own SRE for a one-user app | Overspend and over-scope for Phase 1 |
| C — Serverless (AWS Lambda / Vapor) | Elastic; no server to manage | Requires refactoring Laravel to Vapor's conventions; new billing model; introduces cold-start latency on the Flag form path that the design explicitly optimises against | High rewrite cost, wrong shape for a single-user app |

## Decision

Deploy ScoutEdge onto the existing Hostinger shared-hosting account using the
symlink-plus-cron model below. This is the smallest deployment footprint that
serves Phase 1 and 2 without changing hosting vendors.

**Directory layout:**

```
/home/<user>/
  domains/<domain>/
    private/
      .env                <- outside webroot; owner-only permissions (600)
    scoutedge/            <- Laravel app root
      app/ bootstrap/ config/ database/ resources/ routes/
      storage/            <- writable (775); storage/logs, storage/framework/*
      vendor/             <- committed at deploy time or composer-installed on the box
      public/             <- Laravel's front controller
    public_html/          <- Hostinger's web root
      index.php           <- symlink to ../scoutedge/public/index.php
      .htaccess           <- symlink to ../scoutedge/public/.htaccess
      build/              <- symlink to ../scoutedge/public/build (Vite output)
      favicon.ico, robots.txt, ...
```

`.env` lives at `/home/<user>/domains/<domain>/private/.env`. The app's
`bootstrap/app.php` (or a small custom loader) reads
`APP_ENV_PATH=/home/.../private/.env` from an env var set in `public_html/.htaccess`,
so a browser can never fetch `.env` even if the symlink model changes.

**Permissions:** `storage/` and `bootstrap/cache/` are 775 with the web-server user
in the group. Everything else is 644 (files) / 755 (directories). `.env` is 600.

**Cron entries (both installed via Hostinger's cron UI):**

```
* * * * * /usr/bin/php8.3 /home/<user>/domains/<domain>/scoutedge/artisan schedule:run >> /dev/null 2>&1
* * * * * /usr/bin/php8.3 /home/<user>/domains/<domain>/scoutedge/artisan queue:work --stop-when-empty --tries=3 --max-time=55 >> /home/<user>/domains/<domain>/scoutedge/storage/logs/worker.log 2>&1
```

`--stop-when-empty` and `--max-time=55` guarantee the worker exits inside the
minute window, so shared-hosting process kills never truncate a job mid-write.
Every queued job must be idempotent — Ingrid (data-architect) enforces this via
unique constraints where the job produces a row.

**Cache / sessions / queue drivers:** all `database`. MySQL already runs; adding
Redis is out of scope. The `cache`, `sessions`, and `jobs` tables are part of the
initial migration.

**Deploy flow (Jonas owns the runbook):** GitHub → Hostinger Git → post-deploy
hook runs `composer install --no-dev --optimize-autoloader`, `php artisan migrate --force`,
`php artisan config:cache route:cache view:cache`, `php artisan queue:restart`,
`npm ci && npm run build` (build assets only; no Node at runtime).

## Consequences

- **Positive:** No new bill; same operational model as Digistudios24's other project; deploy is a `git push`.
- **Positive:** Attack surface is minimal — only Apache/LiteSpeed and PHP-FPM are exposed; no SSH-facing worker daemon.
- **Negative / accepted trade-offs:** Background work lags up to 60 s; scheduler jobs must handle "may not have run last minute" gracefully. Flag expiration is derived from `expires_at` in queries (not from `status='expired'`) so the UI is correct even if the cron missed a tick.
- **Negative / accepted trade-offs:** No WebSocket / broadcasting; near-real-time UI uses `wire:poll` (HTTP).
- **Negative / accepted trade-offs:** No horizontal scaling — one Hostinger account, one MySQL, one PHP install. Accepted for Phase 1–2.
- **Follow-up tasks created:** devops-lead writes `docs/runbooks/DEPLOY.md`, permissions checklist, and rollback procedure. security-lead reviews `.env` placement and cron ownership at Gate 4.

## Revisit trigger

Move off shared hosting to a VPS (Hostinger KVM or equivalent) when **any one** is
true:

- Cron-driven queue backlog exceeds 60 s during a normal day.
- Pick-card p95 (Phase 2) exceeds 800 ms server time or Hostinger shows sustained CPU throttling.
- We add a feature that legitimately needs push (broadcasting) or Redis (rate-limiting, locks) and the workaround makes the code worse.
- Storage or database quota on the shared plan is > 70% used.
