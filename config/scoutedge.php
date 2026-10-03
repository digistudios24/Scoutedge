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

    /*
    |--------------------------------------------------------------------------
    | The Odds API (free tier) — Edge Board price feed
    |--------------------------------------------------------------------------
    | Lights up `LineShoppingService::bestPriceFor()` by pulling player-prop
    | prices from https://the-odds-api.com. Free tier gives 500 credits/month;
    | OddsApiClient's circuit breaker stops making calls BEFORE the hard 429.
    |
    |   enabled           — kill switch (`ODDS_API_ENABLED=false` for an
    |                       emergency flip when credits run out or the vendor
    |                       is misbehaving). Default on.
    |   base_url          — root URL. Overridable mostly for tests.
    |   api_key           — Daniel's free-tier key. NEVER logged.
    |   regions           — Which book regions to pull. `us` is all we have.
    |   min_credits_warn  — Log level flips from info to warn at or below this
    |                       value so Daniel sees the budget curve in laravel.log.
    */
    'odds_api' => [
        'enabled'          => filter_var(env('ODDS_API_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'base_url'         => env('ODDS_API_BASE_URL', 'https://api.the-odds-api.com/v4'),
        'api_key'          => env('THE_ODDS_API_KEY'),
        'regions'          => env('ODDS_API_REGIONS', 'us'),
        'min_credits_warn' => (int) env('ODDS_API_MIN_CREDITS_WARN', 50),
    ],

];
