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

// NFL /today cache-warmer. Runs Thursday and Sunday at 08:00 ET — the two
// mornings whose kickoffs the slate router surfaces (TNF + Sunday games).
// See WarmSlateCommand.
Schedule::command('slate:warm --sport=nfl')
    ->thursdays()
    ->at('08:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('slate:warm --sport=nfl')
    ->sundays()
    ->at('08:00')
    ->timezone(config('scoutedge.timezone'))
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();
