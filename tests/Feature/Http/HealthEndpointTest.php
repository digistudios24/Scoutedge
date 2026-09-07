<?php

/**
 * /health — deploy-and-monitoring smoke endpoint.
 *
 * The runbook & Hostinger deploy scripts hit this endpoint to confirm the
 * app boot, DB connection, and cache backend are alive. Shape and status
 * code are contract; the checks themselves are Omar's implementation.
 */
it('GET /health returns 200 with status=ok, db=ok, cache=ok when the app is healthy', function () {
    $res = $this->get('/health');

    $res->assertStatus(200)
        ->assertJson([
            'status' => 'ok',
            'db' => 'ok',
            'cache' => 'ok',
        ]);
});
