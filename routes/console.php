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
    ->timezone(config('scoutedge.timezone'));

// Nightly verdict-reminder nudge. Runs at 20:00 ET — early enough that the
// owner still has evening screen time before the 00:05 expiry sweep silently
// flips their unresolved flags to 'expired' and drops them from hit-rate.
Schedule::command('flags:remind')
    ->dailyAt('20:00')
    ->timezone(config('scoutedge.timezone'));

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
