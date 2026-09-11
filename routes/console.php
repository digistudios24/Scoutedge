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

// Player-roster refresh. Fetches MLB (StatsAPI), NBA + NFL (ESPN) and writes
// public/players/*.json. Runs before the day's slate so the autocomplete
// always reflects same-day trades / call-ups.
Schedule::command('players:sync all')
    ->dailyAt('05:00')
    ->timezone(config('scoutedge.timezone'))
    ->onFailure(fn () => \Log::warning('players:sync failed — autocomplete will keep the last-cached roster'));
