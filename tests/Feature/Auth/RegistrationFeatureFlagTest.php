<?php

/**
 * BR-010 + FOUNDER-DECISIONS-LOG #S1:
 *
 * Phase 1 is single-owner. `/register` MUST return 404 while the env flag
 * INVITE_CODE_REQUIRED=true is set, so attack surface is closed until
 * subscribers arrive in Phase 2. The route itself stays wired (Breeze
 * default) — only the flag gates access.
 */
it('GET /register returns 404 when INVITE_CODE_REQUIRED=true', function () {
    // Match Omar's config binding in config/scoutedge.php.
    config(['scoutedge.invite_required' => true]);

    $this->get('/register')->assertStatus(404);
});

it('GET /register returns a non-404 response when INVITE_CODE_REQUIRED=false', function () {
    config(['scoutedge.invite_required' => false]);

    // Breeze/Volt returns a 200 (or a redirect); both are acceptable —
    // the load-bearing assertion is that the flag opens the gate: NOT 404.
    $status = $this->get('/register')->status();

    expect($status)->not->toBe(404)
        ->and($status)->toBeLessThan(500);
});
