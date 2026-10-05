# Cron Setup (Hostinger)

ScoutEdge's nightly jobs — `slate:snapshot`, `slate:grade`, `watchlist:cleanup`,
and the queue worker heartbeat — are driven by Laravel's scheduler. The scheduler
is reached by a **single OS cron entry** that runs `php artisan schedule:run`
every minute; Laravel then decides internally which commands are due.

This is the one piece of hosting configuration that is NOT part of the Laravel
codebase. Without this cron, `/yesterday` stays empty forever and the hit-rate
log stops updating.

---

## 1. Create the cron job in hPanel

1. Log in to **hPanel** (https://hpanel.hostinger.com).
2. Pick the `scoutedge.site` hosting account.
3. **Advanced → Cron Jobs → Create a cron job**.
4. Fill in:

   | Field           | Value |
   |-----------------|-------|
   | **Type**        | Custom |
   | **Minute**      | `*` |
   | **Hour**        | `*` |
   | **Day**         | `*` |
   | **Month**       | `*` |
   | **Day of week** | `*` |

   (That's `* * * * *` — every minute.)

5. **Command to run:**

   ```
   cd ~/domains/scoutedge.site/public_html && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
   ```

   > **Note.** ScoutEdge Laravel lives at `~/domains/scoutedge.site/public_html/`
   > on this Hostinger plan — **not** the `scouting-log/` subfolder that some
   > older deployment notes describe. If `php artisan` from that path errors
   > with "could not open input file: artisan", you're in the wrong directory.

6. **Save**. Hostinger starts calling the command within a minute.

---

## 2. Verify it works

After waiting ~2 minutes:

```bash
# SSH into the host
ssh u<account>@scoutedge.site -p 65002

cd ~/domains/scoutedge.site/public_html

# Shows every command the scheduler knows about and its next due time.
php artisan schedule:list
```

A healthy install prints rows like:

```
  0 3 * * *  slate:snapshot  Next due: 10 hours from now
  5 3 * * *  slate:grade     Next due: 10 hours from now
  0 4 * * *  watchlist:cleanup
  ...
```

If the list is empty, the app itself has no scheduled tasks and the cron is
not the problem. If the list has rows but nothing is running, check:

- `tail -n 50 storage/logs/laravel.log` — scheduler errors land here.
- The cron command path. Hostinger occasionally rolls `/usr/bin/php` to a
  version-specific path like `/usr/bin/php8.3`. Check which binary artisan
  needs: `which php`.
- `.env` must have `APP_ENV=production` and a valid `DB_*` block, or
  commands that touch the DB will die silently under the `>> /dev/null`
  redirect — temporarily drop the redirect while debugging.

---

## 3. Backfill historical slate data

The nightly scheduler only populates **tonight going forward**. If you want
`/yesterday` and the backtest tool to have any depth of history, run the
backfill command once per sport after the cron is wired up:

```bash
cd ~/domains/scoutedge.site/public_html

php artisan slate:backfill --sport=mlb --days=7
php artisan slate:backfill --sport=nfl --days=7
php artisan slate:backfill --sport=nhl --days=7
php artisan slate:backfill --sport=nba --days=7
```

> **Undocumented but supported.** The `slate:backfill --help` text only lists
> `mlb`, `nfl`, and `nhl`, but `--sport=nba` is a valid option and populates
> NBA snapshots the same way. Run it alongside the others.

Each sport takes a few minutes depending on the public-API rate limits.
Re-run with a larger `--days=` once you've confirmed one sport worked end to
end; `--days=30` gives the Backtest page enough signal to be useful.

---

## 4. Expected behavior after setup

| Surface | Behavior |
|---|---|
| `/today`       | Works immediately — no scheduler dependency. |
| `/yesterday`   | **Empty until the first nightly `slate:snapshot` runs OR a backfill is executed.** This is the single most common "why is this page blank" question. |
| `/stats`       | Shows real numbers once the user has filed flags **and** `slate:grade` has run. |
| `/backtest`    | Needs at least a few days of snapshots to produce meaningful filter hit rates. Backfill is the fastest path. |
| `/watchlist`   | Resets to empty each night at the `watchlist:cleanup` run; this is intentional (watchlist is a today-only surface). |

---

## 5. One-off manual run

If you don't want to wait for the next scheduled slot while debugging:

```bash
cd ~/domains/scoutedge.site/public_html

# Run every command the scheduler would run right now, ignoring due time.
php artisan schedule:run

# Or trigger a specific job directly.
php artisan slate:snapshot --sport=mlb
php artisan slate:grade
```

Direct `artisan` runs log to `storage/logs/laravel.log` just like scheduled
ones. Tail it in another SSH session while a command runs if something is
misbehaving.

---

## 6. Changing the schedule

The schedule itself is defined in `app/Console/Kernel.php` (Laravel 11+ pattern:
`routes/console.php` for closures, Kernel for class-based schedules). To
change when a job runs, edit that file and redeploy. The OS cron entry never
changes — it's always `* * * * *`.

---

**Last updated:** 2026-10-04
