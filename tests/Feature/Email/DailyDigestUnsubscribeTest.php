<?php

declare(strict_types=1);

/**
 * GET /email/unsubscribe/{token} — one-click opt-out.
 *
 * Pinned behaviour:
 *   - Valid token flips email_opt_in → false and shows the confirmation page.
 *   - Bad / unknown token 404s so the endpoint never leaks account existence.
 *   - Confirmation page echoes the user's email (so they know which address
 *     they just unsubscribed).
 */

use App\Models\User;

it('flips email_opt_in off and renders the confirmation page on a valid token', function () {
    $token = str_repeat('u', 32);
    $user = User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => $token,
        'email' => 'opted-in@example.com',
    ]);

    $response = $this->get('/email/unsubscribe/'.$token);

    $response->assertOk();
    $response->assertSee('Unsubscribed');
    $response->assertSee('opted-in@example.com');

    expect($user->refresh()->email_opt_in)->toBeFalse();
});

it('404s on an unknown token', function () {
    User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
        'email_opt_in' => true,
        'email_unsubscribe_token' => str_repeat('v', 32),
    ]);

    $this->get('/email/unsubscribe/'.str_repeat('z', 32))
        ->assertNotFound();
});
