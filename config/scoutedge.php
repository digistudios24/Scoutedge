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

];
