<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// BR-006 — nightly expiry sweep. Runs at 00:05 in the app timezone
// (America/New_York) so a flag with window_closes_at = 2026-09-07 flips
// to 'expired' at the first tick of 2026-09-08 ET. See QUERY-PATTERNS.md §11.
Schedule::command('flags:expire')
    ->dailyAt('00:05')
    ->timezone(config('scoutedge.timezone'))
    ->onFailure(fn () => \Log::warning('flags:expire failed — stale actives may linger until the next run'));

// Nightly verdict-reminder nudge. Runs at 20:00 ET — early enough that the
// owner still has evening screen time before the 00:05 expiry sweep silently
// flips their unresolved flags to 'expired' and drops them from hit-rate.
Schedule::command('flags:remind')
    ->dailyAt('20:00')
    ->timezone(config('scoutedge.timezone'))
    ->onFailure(fn () => \Log::warning('flags:remind failed — owner may miss tonight nudge'));

// Player-roster refresh. Fetches MLB (StatsAPI), NBA + NFL (ESPN) and writes
// public/players/*.json. Runs before the day's slate so the autocomplete
// always reflects same-day trades / call-ups.
Schedule::command('players:sync all')
    ->dailyAt('05:00')
    ->timezone(config('scoutedge.timezone'))
    ->onFailure(fn () => \Log::warning('players:sync failed — autocomplete will keep the last-cached roster'));

// Nightly /today cache-warmer. Pre-fetches the full slate (schedule +
// pitcher stats + weather + batter profiles) at 08:00 ET so the first owner
// visit of the day is a straight cache hit instead of paying for the
// several-second cold assembly. See WarmSlateCommand.
Schedule::command('slate:warm')
    ->dailyAt('08:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();

// NFL /today cache-warmer. Runs Thu / Fri / Sat / Sun / Mon at 08:00 ET so
// every day that could show a slate (TNF, Sunday preview, Sunday live, MNF)
// lands on a warm cache. NFL first-fetch is 30-60s because it's ~30 team
// rosters + ~200 player game logs across ESPN — a cold hit mid-week feels
// broken even though it isn't. Blanketing 5 mornings costs ~10 API calls a
// day (each service is cache-first) and buys instant loads every day. See
// WarmSlateCommand.
foreach (['thursdays', 'fridays', 'saturdays', 'sundays', 'mondays'] as $dayMethod) {
    Schedule::command('slate:warm --sport=nfl')
        ->{$dayMethod}()
        ->at('08:00')
        ->timezone(config('scoutedge.timezone'))
        ->onOneServer()
        ->withoutOverlapping()
        ->runInBackground();
}

// Nightly MLB snapshot at 23:30 ET — after every regular-season game has
// long finished (latest first pitch ~22:10 ET + 3h). Freezes the top-8
// podium into slate_snapshots so the /yesterday page and the calibration
// curve on /stats have durable memory of what the app recommended.
Schedule::command('slate:snapshot --sport=mlb')
    ->dailyAt('23:30')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// Morning-after MLB grading at 06:00 ET. Reads yesterday's snapshots,
// hits MLB StatsAPI's byDateRange endpoint once, flips hit true/false.
// Runs early enough that when the owner opens /yesterday over coffee
// the results are already there.
Schedule::command('slate:grade --sport=mlb')
    ->dailyAt('06:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// NFL snapshot windows — after each game window closes. TNF finishes
// ~23:30 ET Thu; Sunday+MNF close by 01:00 ET Tue. Snapshot once per
// window so no game slips through un-frozen.
foreach ([['thursdays', '23:45'], ['sundays', '23:45'], ['tuesdays', '01:00']] as [$day, $time]) {
    Schedule::command('slate:snapshot --sport=nfl')
        ->{$day}()
        ->at($time)
        ->timezone(config('scoutedge.timezone'))
        ->onOneServer()
        ->withoutOverlapping();
}

// NFL grading runs mornings after each game window. Only needs to hit
// ESPN once per event on the target date; commands are idempotent so
// firing multiple times per week is safe.
foreach (['fridays', 'mondays', 'tuesdays'] as $day) {
    Schedule::command('slate:grade --sport=nfl')
        ->{$day}()
        ->at('07:00')
        ->timezone(config('scoutedge.timezone'))
        ->onOneServer()
        ->withoutOverlapping();
}

// Sunday-morning weekly digest — every owner gets a 7-day summary of
// their logged flags + engine calibration. Fires at 08:00 ET so the
// Sunday NFL slate warm (also 08:00 ET Sundays) doesn't collide (each
// runs under withoutOverlapping and different signatures anyway).
Schedule::command('flags:weekly-digest')
    ->sundays()
    ->at('08:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// NHL slate warm — hockey plays Oct-June with games most nights (not
// every one). Warm every day at 08:00 ET; off-season dates fetch an
// empty schedule and cache that in ~1s so there's no cost. Game-day
// visitors never pay the cold-fetch tax.
Schedule::command('slate:warm --sport=nhl')
    ->dailyAt('08:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();

// NHL nightly snapshot — 00:30 ET so the previous day's late West
// Coast games (first puck ~22:30 ET + 2.5h) have fully finalized
// before we freeze the podium.
Schedule::command('slate:snapshot --sport=nhl')
    ->dailyAt('00:30')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// NHL morning grading at 07:00 ET. Reads yesterday's snapshots and
// hits the gamecenter boxscore for every game on that date to find
// goal scorers; flips hit true/false and populates extra_json with
// the goal count.
Schedule::command('slate:grade --sport=nhl')
    ->dailyAt('07:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// Daily morning digest — 09:00 ET. Fires AFTER the 08:00 ET warm
// scheduler (MLB + NHL always, NFL on game-day DOWs) so every slate
// the digest reads is a cache hit, not a cold several-second fetch.
// Fail-soft per-user inside the command (one bad SMTP response doesn't
// blank the batch); onFailure here only trips if the whole process
// crashes before the first user is handled.
Schedule::command('scoutedge:digest-daily')
    ->dailyAt('09:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->onFailure(fn () => \Log::warning('scoutedge:digest-daily failed — morning email batch skipped'));

// NBA slate warm — season runs Oct-Jun with games most nights (not
// every one). First tips are usually 19:00 ET; warming at 11:00 ET
// gives the pre-game roster + stat endpoints time to settle while
// still landing a cold-fetch 8h ahead of the first owner visit of
// the night. Off-season fetches an empty schedule and caches it in
// ~1s so there's no cost.
Schedule::command('slate:warm --sport=nba')
    ->dailyAt('11:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();

// NBA nightly snapshot — 00:30 ET so the previous day's late Pacific
// Time games (first tip ~22:30 ET + 2.5h) are fully final before we
// freeze the podium.
Schedule::command('slate:snapshot --sport=nba')
    ->dailyAt('00:30')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// NBA morning grading at 02:00 ET — after the latest West Coast game
// has ended but before any new morning traffic. Reads yesterday's
// snapshots and hits the summary endpoint for each game on that date
// to find the first-basket scorer; flips hit true/false.
Schedule::command('slate:grade --sport=nba')
    ->dailyAt('02:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping();

// Edge Board odds warm — WEEKLY on Saturdays at 08:30 ET.
//
// The Odds API free tier gives 500 credits/month. Player prop markets
// (anytime goal / anytime TD / HR / first basket) cost 10 credits per
// fetch, NOT 1 — a correction from the initial daily-schedule assumption.
// A single full-slate warm = ~50 fetches × 10 credits = ~500 credits.
// Daily = instant monthly burn-out.
//
// Weekly on Saturday fits the budget: Sat is the biggest slate day
// (NFL + NHL + NBA + any remaining MLB postseason), ~50 credits used,
// ~200 credits/month total — leaves ~300 credits of headroom for
// occasional manual refreshes via `php artisan odds:warm` when the
// owner wants fresh prices for a specific night.
//
// Between Saturdays the Edge Board renders against the warmed cache
// (6h odds TTL), then drops back to "No line" for the picks whose
// cached odds expired. Fine for a review tool.
Schedule::command('odds:warm')
    ->weeklyOn(6, '08:30') // 6 = Saturday
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground()
    ->onFailure(fn () => \Log::warning('odds:warm failed — Edge Board will show No line until next cycle'));
