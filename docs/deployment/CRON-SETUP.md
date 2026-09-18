# CRON-SETUP.md — hPanel Cron Entries for ScoutEdge

Owner: devops-lead (Jonas) | Status: draft for founder execution | Version: 0.1
Depends on: HOSTINGER-DEPLOY.md (must be fully deployed first)

> Hostinger has no systemd, no supervisor. Every background job on shared hosting
> is a cron entry set through **hPanel → Advanced → Cron Jobs**. Two entries
> below are the ScoutEdge minimum. The nightly `flags:expire` sweep and every
> other periodic task register through Laravel's Kernel and are fired by the
> every-minute scheduler entry — they do NOT need their own cron rows.

---

## Substitutions

Before pasting, replace:

- `USER` → your Hostinger username (from hPanel → File Manager path)
- `DOMAIN` → your domain, e.g. `scoutedge.example.com`

Confirm the PHP CLI path with `which php` over SSH. On Hostinger it is
typically `/usr/bin/php`, but on some plans it is `/opt/alt/php83/usr/bin/php`
(the alt-PHP path) — use whichever your `which php` returns.

---

## Entry 1 — Laravel scheduler (every minute)

**Purpose.** Runs Laravel's console kernel every minute. All scheduled tasks
declared in `app/Console/Kernel.php` (including the nightly `flags:expire`
sweep) fire from this one entry.

**hPanel → Advanced → Cron Jobs → Create a new cron job**

- Common settings: **Custom** — `* * * * *`
- Command:

```
* * * * * cd /home/USER/domains/DOMAIN/scouting-log && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

**Notes.**
- Do NOT log this cron's stdout to a file at every-minute cadence — you'll
  fill your quota. Route to `/dev/null 2>&1` and rely on Laravel's own log
  (`storage/logs/laravel.log`) for task-specific output.
- If you need to see what Laravel would run, SSH in and execute
  `php artisan schedule:list`.
- `slate:warm` — runs at 05:00 UTC (08:00 America/New_York) via the Laravel scheduler.

---

## Entry 2 — Queue worker (every 5 minutes, non-overlapping)

**Purpose.** Processes jobs queued to the `database` driver. `--stop-when-empty`
makes the worker exit as soon as the queue is drained, so it never overlaps
itself and never accumulates.

**hPanel → Advanced → Cron Jobs → Create a new cron job**

- Common settings: **Custom** — `*/5 * * * *`
- Command:

```
*/5 * * * * cd /home/USER/domains/DOMAIN/scouting-log && /usr/bin/php artisan queue:work --stop-when-empty --tries=3 --max-time=270 >> storage/logs/queue.log 2>&1
```

**Notes.**
- `--max-time=270` caps the worker's wall time at 4.5 minutes — safely under
  the 5-minute cron cadence, so a stuck job cannot overlap the next tick.
- `--tries=3` retries a failing job up to 3 times before pushing it to
  `failed_jobs` (view with `php artisan queue:failed`).
- After every deploy, run `php artisan queue:restart` (see HOSTINGER-DEPLOY §7)
  so any in-flight worker gracefully exits and the next cron tick picks up new
  code.
- `storage/logs/queue.log` grows unbounded; rotate weekly via Entry 3.

---

## Entry 3 (optional but recommended) — Log rotation

**Purpose.** `storage/logs/queue.log` and Laravel's own daily logs need pruning.
Laravel's `LOG_CHANNEL=daily` already caps at `LOG_DAILY_DAYS=14`. For
`queue.log` (which is appended by cron, not by Laravel's log driver), add:

**hPanel → Advanced → Cron Jobs → Create a new cron job**

- Common settings: **Weekly on Sunday at 03:00** — `0 3 * * 0`
- Command:

```
0 3 * * 0 find /home/USER/domains/DOMAIN/scouting-log/storage/logs -name '*.log' -mtime +14 -delete
```

---

## Entry 4 (optional) — Pre-deploy DB backup on-demand (NOT a cron)

Not a cron entry — a copy-paste command for the founder to run manually before
a risky deploy. Documented in HOSTINGER-DEPLOY §8 (`mysqldump ... | gzip`).

Hostinger's own nightly backups cover the routine case; this is defense in
depth for schema-changing deploys.

---

## Verification

After adding entries 1 and 2:

```bash
# 1. Wait 2 minutes, then check the scheduler ran:
tail -50 ~/domains/DOMAIN/scouting-log/storage/logs/laravel.log

# 2. Queue: dispatch a test job and watch it get picked up on the next 5-min tick:
php artisan tinker --execute="dispatch(function () { \Log::info('cron queue test ok'); });"
# ...wait <=5 minutes...
tail -20 ~/domains/DOMAIN/scouting-log/storage/logs/laravel.log | grep 'cron queue test'
tail -20 ~/domains/DOMAIN/scouting-log/storage/logs/queue.log
```

Both entries visible in **hPanel → Advanced → Cron Jobs** with a recent
"Last Run" timestamp confirms they're firing.
