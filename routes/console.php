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

// Hourly top-up warms so the subscriber /pick slate (cache-only reads via
// peek()) stays fresh all day. A warm cache makes these near no-ops; an
// expired one rebuilds in the background instead of in a page request.
Schedule::command('slate:warm --sport=nhl')
    ->hourlyAt(5)
    ->between('9:00', '22:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('slate:warm --sport=nfl')
    ->hourlyAt(20)
    ->between('9:00', '21:00')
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

// NHL learning loop. Log every slate skater with raw signal values twice
// before game time (NHL 17:30 after morning skates and injury updates, 18:45
// for late scratches; reruns overwrite), grade them from box scores the
// next morning, and refit the per-signal weights every Monday. The fit
// stays a no-op until 2,000 graded player-games exist and only saves
// weights that beat the current ones on a holdout.
// Pregame log times per sport (ET). NFL logs at 12:30 for Sunday early
// kickoffs and 19:30 for the night games; MLB at 12:00 and 18:00 for day
// and night slates; NBA at 18:30 and 21:30 (confirmed lineups for late tips).
// A later run overwrites the earlier one.
$featureLogTimes = [
    'nhl' => ['17:30', '18:45'],
    'nfl' => ['12:30', '19:30'],
    'nba' => ['18:30', '21:30'],
    'mlb' => ['12:00', '18:00'],
];
foreach ($featureLogTimes as $sport => $times) {
    foreach ($times as $time) {
        Schedule::command("picks:log-features --sport={$sport}")
            ->dailyAt($time)
            ->timezone(config('scoutedge.timezone'))
            ->onOneServer()
            ->withoutOverlapping();
    }
}
foreach (['nhl' => '07:15', 'nfl' => '07:25', 'nba' => '07:35', 'mlb' => '07:45'] as $sport => $time) {
    Schedule::command("picks:grade-features --sport={$sport}")
        ->dailyAt($time)
        ->timezone(config('scoutedge.timezone'))
        ->onOneServer()
        ->withoutOverlapping();
}
foreach (['nhl' => '08:30', 'nfl' => '08:40', 'nba' => '08:50', 'mlb' => '09:00'] as $sport => $time) {
    Schedule::command("picks:learn-weights --sport={$sport}")
        ->weeklyOn(1, $time)
        ->timezone(config('scoutedge.timezone'))
        ->onOneServer()
        ->withoutOverlapping();
}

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

// NBA lineup refresh — every 15 minutes through the evening. NBA.com
// posts expected starters in the afternoon and confirms them ~30 minutes
// before each tip; the slate rebuilds itself (rescore only, profiles stay
// cached) whenever the published lineups change.
Schedule::command('slate:warm --sport=nba')
    ->everyFifteenMinutes()
    ->between('16:00', '22:30')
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

// Watchlist nightly cleanup — 03:00 ET. The latest Pacific-time game
// window closes by 01:30 ET; sweeping at 03:00 leaves a 90-minute buffer
// and still runs well before the 08:00 slate warm. Fail-soft inside the
// command — a DB error logs and exits SUCCESS so the scheduler doesn't
// retry and double-sweep.
Schedule::command('watchlist:cleanup')
    ->dailyAt('03:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->onFailure(fn () => \Log::warning('watchlist:cleanup failed — stale entries will linger until the next run'));

// Odds API integration removed 2026-10-03 — player-prop credit cost (10/fetch)
// made the free tier unsustainable. Picks Board now renders as a cross-sport
// model-probability ranking without edge calculation. See LineShoppingService
// ::bestPriceFor() docblock for re-wiring notes if a free odds source lands.

// Public verified track record (/record). Lock each game date's top 8 and
// 3-leg parlay 45 minutes before its first game (a date locks once and is
// never rewritten), then grade from final box scores the next morning.
// Hourly grading through midday catches late finals and Monday Night
// Football.
Schedule::command('record:lock')
    ->everyFiveMinutes()
    ->between('8:00', '23:55')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('record:grade')
    ->hourlyAt(55)
    ->between('6:00', '14:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping();
