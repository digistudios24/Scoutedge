<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Registration gate (BR-010)
    |--------------------------------------------------------------------------
    | When true, /register returns 404. Phase 1 default. Phase 2 flips this
    | OFF or introduces a distinct signed-invite path (see
    | FOUNDER-DECISIONS-LOG.md #S1).
    */
    'invite_required' => (bool) env('INVITE_CODE_REQUIRED', false),

    /*
    |--------------------------------------------------------------------------
    | Application timezone for date math (BR-013)
    |--------------------------------------------------------------------------
    | All *_date columns and expiry math run in this zone. Defaults to
    | APP_TIMEZONE which is set to America/New_York per SSOT §BR-013.
    */
    'timezone' => env('APP_TIMEZONE', 'America/New_York'),

    /*
    |--------------------------------------------------------------------------
    | Dark-shippable feature flags
    |--------------------------------------------------------------------------
    | Features that ship behind a flag so prod stays dark until the flip. See
    | each service's `isEnabled()` for the exact gate. Flipping these on at
    | runtime also requires `php artisan config:cache` if the app is cached.
    |
    |   mlb_umpire_panel — MLB "Home Plate Umpire" drawer section + the HR
    |                       score ±2 nudge. OFF between seasons so winter
    |                       dev stays invisible; FEATURE_MLB_UMPIRE=true on
    |                       the MLB opening-day env flip lights it up.
    */
    'features' => [
        'mlb_umpire_panel' => (bool) env('FEATURE_MLB_UMPIRE', false),

        /*
         | daily_digest — 09:00 ET morning email with top-3 picks per in-
         | season sport. Default ON because the whole point is a passive
         | habit loop; the env override is an emergency kill switch if
         | SMTP goes sideways or we need to pause the batch (set
         | FEATURE_DAILY_DIGEST=false and the scheduled command no-ops).
         */
        'daily_digest' => filter_var(env('FEATURE_DAILY_DIGEST', true), FILTER_VALIDATE_BOOLEAN),

        /*
         | nba_slate — NBA First-Basket + 20+ Points surface on /today.
         | Default ON: this is a user-facing new sport, not a dark-ship
         | experiment. The env override exists only as an emergency
         | kill switch if ESPN's NBA stack goes sideways mid-season
         | (set FEATURE_NBA_SLATE=false and the chip bar hides the
         | NBA tab + the scheduler no-ops the warm/snapshot/grade).
         */
        'nba_slate' => filter_var(env('FEATURE_NBA_SLATE', true), FILTER_VALIDATE_BOOLEAN),
    ],


];
