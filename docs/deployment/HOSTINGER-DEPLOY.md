# HOSTINGER-DEPLOY.md — ScoutEdge on Hostinger Shared Hosting

Owner: devops-lead (Jonas) | Status: draft for founder review | Version: 0.1
Project: The Scouting Log (UI wordmark "ScoutEdge") | Stack: Laravel 12 + Livewire + MySQL 8
Target: Hostinger shared hosting (Business/Premium tier, hPanel + Git integration)
Sibling reference: `projects/digistudios24-website/` (already live on Hostinger)

> **Read first.** Shared hosting has no root, no systemd, no persistent Node process,
> and no WebSocket server. Everything below is designed to work inside those limits.
> Secrets are NEVER committed — `.env` lives outside the web root, in a sibling
> `private/` directory. This runbook uses `__PLACEHOLDER__` tokens; fill values on
> the server only.

---

## 1. Directory layout on Hostinger

On Hostinger shared hosting, each domain gets a folder tree under
`/home/<HOSTINGER_USER>/domains/<DOMAIN>/`. Laravel's public/ directory MUST be the
web root; the rest of the application MUST sit outside of it.

### Recommended layout (Option A — hPanel subdomain webroot override)

```mermaid
flowchart TD
    Home["/home/USER/"]
    Domain["/home/USER/domains/DOMAIN/"]
    Home --> Domain
    Domain --> Private["private/<br/>.env (chmod 600)"]
    Domain --> AppRoot["scouting-log/<br/>(Laravel app root — git working tree)"]
    Domain --> Pub["public_html/<br/>(hPanel default webroot — unused OR redirect)"]
    AppRoot --> Artisan["artisan"]
    AppRoot --> App["app/"]
    AppRoot --> Vendor["vendor/ (tracked in git)"]
    AppRoot --> Storage["storage/"]
    AppRoot --> Bootstrap["bootstrap/cache/"]
    AppRoot --> PubDir["public/<br/>(Laravel's public — real webroot)"]
    PubDir --> Build["build/ (Vite dist, tracked in git)"]
    PubDir --> StorageLink["storage -> ../storage/app/public"]
```

**How it works.** In hPanel → Domains → Subdomains (or the main domain's advanced
settings), point the **Document Root** to
`/home/USER/domains/DOMAIN/scouting-log/public`. The default `public_html/` becomes
unused (leave empty or drop a `index.html` redirect). This is the cleanest option
and mirrors a standard Laravel VPS layout.

### Fallback layout (Option B — flattened, no webroot change)

If Hostinger's plan does not let you retarget the primary domain's document root,
put Laravel's app files one level above `public_html/`, then move the contents of
Laravel's `public/` INTO `public_html/` and edit `public_html/index.php` to point
back at the app root:

```php
// public_html/index.php — two edits:
require __DIR__.'/../scouting-log/vendor/autoload.php';
$app = require_once __DIR__.'/../scouting-log/bootstrap/app.php';
```

Same principle for `public_html/storage` symlink and `public_html/build/` assets
(either symlink or committed copy). This works but is fragile — a `composer install`
that rewrites `public/index.php` will not touch `public_html/index.php`, so day-2
maintenance is more error-prone.

### RECOMMENDATION

**Use Option A.** Retarget the subdomain's document root in hPanel. It keeps the
Laravel tree canonical, makes upgrades trivial, and matches the sibling project's
working pattern.

---

## 2. PHP version

Laravel 12 requires **PHP 8.2+**; we target **PHP 8.3** for parity with the sibling
project and forward-compatibility.

**Verify current setting in hPanel:**

1. hPanel → Advanced → PHP Configuration → **PHP version** must read `8.3` (or `8.4`).
2. In the same panel, **PHP options** → confirm these extensions are ON:
   `pdo_mysql`, `mbstring`, `bcmath`, `gd`, `intl`, `zip`, `curl`, `xml`, `openssl`,
   `fileinfo`, `tokenizer`, `ctype`, `json`.
3. Recommended php.ini values (set in the same panel):
   - `memory_limit = 256M`
   - `max_execution_time = 60`
   - `upload_max_filesize = 20M`, `post_max_size = 20M`
   - `opcache.enable = 1`, `opcache.validate_timestamps = 0` (invalidate on deploy — see §7)

**Verify over SSH once connected:**

```bash
php -v                    # must be 8.3.x or 8.4.x
php -m | grep -E 'pdo_mysql|mbstring|bcmath|gd|intl|zip|curl|xml'
```

---

## 3. Composer strategy — commit `vendor/` (matches sibling)

Hostinger shared hosting historically has flaky Composer behavior (memory limits,
version drift, network hiccups). The sibling project (`digistudios24-website`)
solved this by **committing `/vendor` to the repo** and shipping `composer.json`
as `composer.json.dist` so Hostinger's auto-detected build step never runs.

### RECOMMENDATION for ScoutEdge: same pattern.

**Locally (dev machine):**

```bash
composer install --no-dev --optimize-autoloader --prefer-dist
git add vendor/
git commit -m "chore(vendor): refresh production vendor for deploy"
```

**Repo convention** (documented in REPO-SETUP.md):
- `/vendor` is TRACKED (not ignored).
- `composer.json` is renamed to `composer.json.dist` for deploys (or a hook renames
  it on push); the working copy in the repo keeps `.dist` so Hostinger's Git
  integration doesn't detect a PHP project and try to run Composer.
- Local dev uses `cp composer.json.dist composer.json` before running composer
  commands, then removes `composer.json` before commit. A pre-commit hook can
  enforce this — added in REPO-SETUP.md.

**Alternative (not chosen):** SSH in, `composer install --no-dev --optimize-autoloader`.
Reject because Hostinger's SSH sometimes ships old Composer (2.2.x) or hits the
`memory_limit` inside `post-install-cmd` scripts. Commit path is boring and works.

---

## 4. NPM / Tailwind / Vite build strategy — commit `public/build/`

Hostinger shared hosting **may not** have a working Node runtime on every plan
tier. Assume it does not.

### RECOMMENDATION for ScoutEdge: commit compiled assets.

**Locally (dev machine), before pushing:**

```bash
npm ci
npm run build              # Vite → writes public/build/manifest.json + hashed assets
git add public/build/
git commit -m "chore(assets): rebuild vite bundle for deploy"
```

**.gitignore rule:** `/public/build/` is **TRACKED** (do NOT ignore it).
**/node_modules** is ignored.

**Alternative (only if a later Hostinger plan proves Node available):** SSH in,
`npm ci --omit=dev && npm run build`. Not recommended for solo-developer minimum
friction.

---

## 5. `.env` placement + template

The `.env` file MUST live OUTSIDE the web root. Recommended path:

```
/home/USER/domains/DOMAIN/private/.env
```

And symlinked into the app root:

```bash
cd /home/USER/domains/DOMAIN/scouting-log
ln -s ../private/.env .env
chmod 600 ../private/.env
```

### `.env.example` (template shipped in the repo)

```dotenv
# --- APP ---
APP_NAME="ScoutEdge"
APP_ENV=production
APP_KEY=                                      # generated once: php artisan key:generate
APP_DEBUG=false
APP_URL=https://__DOMAIN__
APP_TIMEZONE=America/New_York
APP_LOCALE=en

# --- LOGGING ---
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=14

# --- DATABASE ---
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=__DB_NAME__
DB_USERNAME=__DB_USER__
DB_PASSWORD=__DB_PASSWORD__

# --- SESSION / CACHE / QUEUE (all database on shared hosting) ---
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax

CACHE_STORE=database
QUEUE_CONNECTION=database

# --- MAIL (Phase 2+; leave as log initially) ---
MAIL_MAILER=log
MAIL_FROM_ADDRESS="noreply@__DOMAIN__"
MAIL_FROM_NAME="${APP_NAME}"
# When SMTP provisioned (Brevo/SendGrid/Hostinger):
# MAIL_MAILER=smtp
# MAIL_HOST=__SMTP_HOST__
# MAIL_PORT=587
# MAIL_USERNAME=__SMTP_USER__
# MAIL_PASSWORD=__SMTP_PASSWORD__
# MAIL_ENCRYPTION=tls

# --- WHOP (Phase 4 — leave blank until then) ---
WHOP_WEBHOOK_SECRET=
WHOP_API_KEY=

# --- TRUSTED PROXIES (Hostinger sits behind their edge) ---
TRUSTED_PROXIES=*
```

Where documented: this `.env.example` is committed at the repo root; the real
`.env` lives at `/home/USER/domains/DOMAIN/private/.env` and is created by hand
during initial setup.

---

## 6. Initial setup — first deploy, step by step

Assumes: hPanel Git integration is configured with the private GitHub repo
(see CI-CD-PLAN.md §2), and the subdomain document root is retargeted per §1
Option A.

### Step 1 — SSH in and lay down the tree

```bash
ssh USER@DOMAIN                              # Hostinger provides the SSH creds in hPanel
cd ~/domains/DOMAIN

mkdir -p private
chmod 700 private
```

### Step 2 — Clone the repo via hPanel Git

In hPanel → Advanced → Git → **Create Repository**:
- Repository URL: `git@github.com:<owner>/scouting-log.git`
- Branch: `main`
- Install path: `/home/USER/domains/DOMAIN/scouting-log`

(SSH deploy key: hPanel generates one; add it to GitHub → Settings → Deploy keys.)

### Step 3 — Create `.env`

```bash
cd ~/domains/DOMAIN
nano private/.env                            # paste .env.example, fill placeholders
chmod 600 private/.env
cd scouting-log
ln -s ../private/.env .env
```

### Step 4 — Prepare Composer / restore composer.json

```bash
cd ~/domains/DOMAIN/scouting-log
cp composer.json.dist composer.json          # required by artisan for autoload class map
# vendor/ is already present (committed) — do NOT run composer install
php -r "require 'vendor/autoload.php'; echo 'ok';"     # verifies autoload
```

### Step 5 — Generate APP_KEY, run migrations

```bash
php artisan key:generate                     # writes APP_KEY into private/.env
php artisan migrate --force                  # first schema; sessions/cache/jobs tables incl.
```

### Step 6 — Storage + symlinks + perms

```bash
php artisan storage:link                     # public/storage -> ../storage/app/public

# perms: shared hosting the web user IS your user; still ensure writable
chmod -R 775 storage bootstrap/cache
```

### Step 7 — Point subdomain webroot (hPanel, one time)

hPanel → Domains → Manage Domain → **Document Root** →
`/home/USER/domains/DOMAIN/scouting-log/public`.

### Step 8 — Cache for production

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

### Step 9 — Smoke test

```bash
curl -sI https://DOMAIN/ | head -5           # expect HTTP/2 200
php artisan about | grep -E 'Environment|Debug|Database'
```

### Step 10 — Install cron entries

See **CRON-SETUP.md**. Two entries: Laravel scheduler (every minute), queue
worker (every 5 minutes with `--stop-when-empty`).

---

## 7. Day-2 deploys (routine)

Push to `main` locally → hPanel auto-pulls (see CI-CD-PLAN.md §3) → then SSH in
and run this exact block:

```bash
cd ~/domains/DOMAIN/scouting-log

# 1. Verify latest sha
git log -1 --oneline

# 2. Restore composer.json (in case a fresh clone step happened)
[ -f composer.json ] || cp composer.json.dist composer.json

# 3. Migrations (safe — forward-only)
php artisan migrate --force

# 4. Refresh caches
php artisan config:clear && php artisan config:cache
php artisan route:clear && php artisan route:cache
php artisan view:clear && php artisan view:cache
php artisan event:clear && php artisan event:cache

# 5. Restart queue workers so they load new code
php artisan queue:restart

# 6. Opcache reset — since we set validate_timestamps=0 in §2
# Hostinger doesn't expose opcache_reset from CLI reliably; touch a marker file
# and let the next web request re-cache, OR restart PHP-FPM via hPanel if available.
# In practice, a fresh `php artisan config:cache` combined with hPanel's
# "Restart PHP" button (Advanced → PHP Configuration) is the reliable path.
```

**Deploy script** (`bin/deploy.sh` — created in a future task, not now) will chain
steps 2-5 into one command. Not built in this task per scope.

---

## 8. Rollback

Rollback on shared hosting is **not atomic** — there is no blue/green, no
symlinked release directories. Accept and mitigate:

### Fast rollback (code only, no schema change)

```bash
cd ~/domains/DOMAIN/scouting-log
git fetch origin
git reset --hard <PREVIOUS_GOOD_SHA>
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
```

### Rollback WITH a migration in flight

```bash
# 1. Roll DB back FIRST (before code, so old code sees expected schema):
php artisan migrate:rollback --step=1 --force

# 2. Then reset code:
git reset --hard <PREVIOUS_GOOD_SHA>
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan queue:restart
```

### Atomicity risk (be honest with yourself)

Between `git reset` starting and caches being rebuilt (typically 5–15 seconds),
users can hit stale routes / views / config. There is no way around this on
shared hosting without a symlinked release directory scheme, which Hostinger's
Git integration does not support natively. For solo-developer scale this is
acceptable — the failure mode is a handful of 500s in a ≤15-second window, not
data loss.

**Mitigation:** put the site in maintenance mode during any risky rollback:

```bash
php artisan down --render="errors::503" --retry=15
# ... do the rollback ...
php artisan up
```

### Database backups before every deploy

Hostinger auto-backups exist but are daily and NOT under your control. Before
any risky deploy, take an on-demand dump:

```bash
mkdir -p ~/domains/DOMAIN/private/backups
mysqldump --single-transaction -u __DB_USER__ -p __DB_NAME__ \
  | gzip > ~/domains/DOMAIN/private/backups/pre-deploy-$(date +%Y%m%dT%H%M%S).sql.gz
```

Retention: 14 days manual cleanup, or a `find ... -mtime +14 -delete` in a
weekly cron.

---

## 9. Secrets management

**Rule:** repos hold references only. Real values live on the server in
`private/.env` (chmod 600) and in the founder's password manager.

### Environment variables needed (by phase)

| Var | Phase | Source |
|---|---|---|
| `APP_KEY` | 1 (init) | `php artisan key:generate` — never manual |
| `APP_URL` | 1 | The actual domain, e.g. `https://scoutedge.example.com` |
| `APP_TIMEZONE` | 1 | `America/New_York` |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | 1 | hPanel → Databases → MySQL (create DB + user) |
| `MAIL_*` | 2+ | SMTP provider (Brevo free tier or Hostinger email); documented separately |
| `WHOP_WEBHOOK_SECRET`, `WHOP_API_KEY` | 4 | Whop dashboard; only needed at Phase 4 |

### Where documented

- **Template:** `/.env.example` in the repo root (committed) — no real values.
- **Values:** founder's password manager entry titled `ScoutEdge — Hostinger production .env`.
- **Never:** in chat, in docs, in commits, in issue trackers.

### Rotation policy (initial)

- `APP_KEY`: rotate only on suspected key compromise. Rotation invalidates all
  encrypted cookies/sessions — plan a forced logout window.
- `DB_PASSWORD`: rotate annually or on staff change (N/A for solo founder — annual).
- `WHOP_*`: rotate per Whop's guidance; document the last-rotated date next to
  the vault entry.

---

## 10. Verification checklist (first deploy)

- [ ] hPanel PHP version = 8.3+, required extensions ON (§2)
- [ ] Git repo cloned to `~/domains/DOMAIN/scouting-log/` (§6 step 2)
- [ ] `private/.env` exists, chmod 600, symlinked from app root (§5, §6 step 3)
- [ ] `composer.json` restored from `.dist`; autoload verified (§6 step 4)
- [ ] Migrations run clean; `sessions`, `cache`, `jobs`, `failed_jobs` tables present (§6 step 5)
- [ ] Storage symlink present; storage/ and bootstrap/cache/ writable (§6 step 6)
- [ ] Subdomain document root points at `.../scouting-log/public` (§6 step 7)
- [ ] Config, route, view caches built (§6 step 8)
- [ ] `curl -sI https://DOMAIN/` returns 200 with valid TLS (§6 step 9)
- [ ] Cron entries installed per CRON-SETUP.md
- [ ] `APP_DEBUG=false` confirmed in `php artisan about`
- [ ] Manual DB backup taken and stored in `private/backups/`

---

## Appendix — files that will live in this docs/deployment/ folder

| File | Purpose |
|---|---|
| `HOSTINGER-DEPLOY.md` | THIS FILE — the deploy runbook |
| `CRON-SETUP.md` | Exact hPanel cron entries |
| `CI-CD-PLAN.md` | GitHub Actions pipeline + hPanel auto-pull deploy trigger |
| `REPO-SETUP.md` | Git repo initialization plan (pending founder go-ahead) |
