# CI-CD-PLAN.md — Minimum-Viable CI/CD for ScoutEdge

Owner: devops-lead (Jonas) | Status: draft for founder approval | Version: 0.1
Scope: PR checks + main-branch deploy. Solo developer, one environment
(production on Hostinger shared hosting). No preview environments, no staging
— that would be over-engineering for this scale.

---

## 1. Pipeline overview

```
┌────────────────────┐   push/PR    ┌──────────────────────────────────┐
│  Local dev (main)  │──────────────>│ GitHub Actions: PR checks (CI)  │
└────────────────────┘               │  - composer install              │
         │                           │  - php artisan test (Pest)      │
         │                           │  - laravel pint --test          │
         │                           │  - npm ci && npm run build      │
         │                           └──────────────────────────────────┘
         │
         │ merge to main
         v
┌────────────────────┐   webhook    ┌──────────────────────────────────┐
│ GitHub repo `main` │──────────────>│  Hostinger hPanel Git auto-pull │
└────────────────────┘               │  (pulls into scouting-log/)     │
                                     └──────────────────────────────────┘
                                                    │
                                                    v
                                     ┌──────────────────────────────────┐
                                     │  SSH: run post-deploy commands  │
                                     │  (migrate, cache, queue:restart)│
                                     └──────────────────────────────────┘
```

---

## 2. PR checks — GitHub Actions

**File:** `.github/workflows/ci.yml` (to be created when repo is initialized).

**Runs on:** every PR against `main`, and every push to `main` (belt-and-suspenders).

**Jobs:**

```yaml
name: CI
on:
  pull_request:
    branches: [main]
  push:
    branches: [main]

jobs:
  php:
    name: PHP tests + lint
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4

      - name: Set up PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.3'
          extensions: pdo_mysql, mbstring, bcmath, gd, intl, zip, curl, xml
          coverage: none
          tools: composer:v2

      - name: Cache composer
        uses: actions/cache@v4
        with:
          path: ~/.composer/cache/files
          key: composer-${{ hashFiles('composer.lock') }}

      # NOTE: repo ships composer.json.dist to keep Hostinger hands-off.
      # CI needs the real composer.json to run — copy it first.
      - name: Restore composer.json
        run: cp composer.json.dist composer.json

      - name: Composer install
        run: composer install --no-interaction --no-progress --prefer-dist

      - name: Copy .env for testing
        run: cp .env.example .env && php artisan key:generate

      - name: Laravel Pint (lint)
        run: vendor/bin/pint --test

      - name: Pest tests
        run: php artisan test --parallel

      - name: Composer audit (vulnerability scan)
        run: composer audit --no-dev --format=plain
        # SECURITY-STANDARDS #7 — every PR blocks on known CVEs in composer.lock

  assets:
    name: Frontend build
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: actions/setup-node@v4
        with:
          node-version: '20'
          cache: 'npm'
      - run: npm ci
      - name: npm audit
        run: npm audit --audit-level=high
        # SECURITY-STANDARDS #7 — block on high/critical npm vulnerabilities
      - run: npm run build
```

**Failure policy.** A red job blocks merge — GitHub branch protection on `main`
must require both `php` and `assets` to pass. No `continue-on-error: true`.
No allowed-failure steps.

**Now in v1 (per governance sweep 2026-09-07):**
- **Security scanning:** `composer audit` and `npm audit` block every PR.
  Moved in from the previous "defer to Phase 4" position, per
  SECURITY-STANDARDS #7 (mandatory baseline).

**Not in v1** (add when justified):
- Static analysis (PHPStan/Larastan) — add at Phase 3 when the code base is
  large enough that manual review misses regressions.
- E2E / Dusk tests — Livewire-heavy app; add if a specific critical flow
  starts breaking under refactors.

---

## 3. Deploy trigger — Option A vs Option B

### Option A — Hostinger hPanel Git auto-pull (RECOMMENDED)

Hostinger's Git integration (hPanel → Advanced → Git) supports **auto-deploy on
push**: when configured, hPanel receives a webhook from GitHub on every push
to the tracked branch and runs `git pull` in the install path.

**Setup (one-time, in hPanel):**
1. hPanel → Advanced → Git → **Create Repository** with:
   - URL: `git@github.com:<owner>/scouting-log.git`
   - Branch: `main`
   - Install path: `/home/USER/domains/DOMAIN/scouting-log`
2. hPanel generates a **webhook URL** — copy it.
3. On GitHub → repo Settings → Webhooks → **Add webhook** →
   Payload URL = the hPanel webhook URL, Content type = `application/json`,
   Trigger = "Just the push event".
4. Push a small commit to `main`; verify hPanel shows the pull happened.

**Post-deploy commands.** hPanel's auto-pull does NOT run migrations or clear
caches. You have two choices:

- **A1 (chosen for v1):** SSH in manually after each merge and run the
  HOSTINGER-DEPLOY §7 command block. Solo dev, low deploy frequency — this is
  a 30-second manual step and keeps failure modes visible.
- **A2 (later):** Add a `.hpanel-deploy.sh` in the repo root that hPanel runs
  automatically after pull. Requires confirming your plan tier supports post-pull
  hooks (some don't). Deferred.

### Option B — Custom `deploy.php` script called by GitHub webhook

A PHP endpoint at `public/deploy.php` (secured by a shared secret) that runs
`git pull` and post-deploy commands via `shell_exec`.

**Rejected because:**
- Adds attack surface (a public endpoint that runs shell commands).
- Requires shared-secret rotation and signature verification against GitHub's
  `X-Hub-Signature-256` header — real code to maintain.
- Solves a problem the founder doesn't have at this scale.

### RECOMMENDATION

**Use Option A (A1 variant).** hPanel Git + manual SSH post-deploy. Zero
custom code, zero secret to rotate, one place to look when a deploy misbehaves.

Upgrade path if manual post-deploy becomes annoying (>5 deploys/day, unlikely
for solo dev):
1. First try A2 (`.hpanel-deploy.sh`) — still zero custom infrastructure.
2. Only build B if A2 proves unsupported by the plan.

---

## 4. No preview / no staging — justification

Preview environments (per-PR ephemeral deployments) are excellent when:
- Multiple developers work in parallel and reviewers need to click through UI.
- Product/design stakeholders review before merge.
- The stack supports fast provisioning (Vercel, Fly.io, Kubernetes with
  automation).

**ScoutEdge has none of that:**
- Solo developer.
- No non-technical reviewer in the loop before merge.
- Hostinger shared hosting cannot spin up ephemeral environments — every
  preview would need its own subdomain, DB, and cron entries. Real cost per
  PR: 20 minutes of manual hPanel clicking.

**Local Laravel Herd + `main` deploying to production is enough.** If the
project scales to real staff, revisit with a proper staging tier
(DigitalOcean droplet + Terraform, per the sibling project's ADR-004 pattern).

---

## 5. Deploy failure playbook (summary)

Trigger: hPanel shows pull success but the site returns 500s, OR post-deploy
`php artisan test` on the server fails.

1. `php artisan down --render="errors::503" --retry=15` (maintenance mode).
2. Diagnose from `storage/logs/laravel.log` and Hostinger error log
   (hPanel → Advanced → Error Logs).
3. If code-only regression → rollback per HOSTINGER-DEPLOY §8 (fast path).
4. If migration + code regression → rollback per HOSTINGER-DEPLOY §8 (rollback DB first).
5. `php artisan up`.
6. Post-incident: write a two-line note in the project's STATUS.md and open a
   defect for the regression source.

Target: **deploy failure rate <5%, all failures rolled back cleanly.** Any
failure that we can't roll back within 15 minutes is a Sev-2 incident and
escalates to CTO.
