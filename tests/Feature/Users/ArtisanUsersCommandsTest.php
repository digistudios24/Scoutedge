<?php

use App\Models\User;

/**
 * Artisan command contracts for the users:* commands Omar owns.
 *
 * See docs/security/OWNER-MGMT.md and FOUNDER-DECISIONS-LOG.md #S1:
 *   - There is exactly ONE owner in Phase 1 (unless --allow-multiple-owners).
 *   - Subscription state transitions happen ONLY through these commands (no
 *     mass-assignment via the User model — HARDENING-CHECKLIST §mass-assignment).
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
});

// -----------------------------------------------------------------------------
// users:make-owner
// -----------------------------------------------------------------------------

it('users:make-owner promotes an existing user to owner', function () {
    $u = User::factory()->create(['role' => 'subscriber']);

    $this->artisan('users:make-owner', ['email' => $u->email])
        ->assertSuccessful();

    expect($u->refresh()->role)->toBe('owner');
});

it('users:make-owner refuses if another owner already exists', function () {
    User::factory()->create(['email' => 'existing-owner@example.test', 'role' => 'owner']);
    $u = User::factory()->create(['role' => 'subscriber']);

    $this->artisan('users:make-owner', ['email' => $u->email])
        ->assertFailed();

    expect($u->refresh()->role)->toBe('subscriber');
});

it('users:make-owner allows a second owner when --allow-multiple-owners is passed', function () {
    User::factory()->create(['email' => 'existing-owner@example.test', 'role' => 'owner']);
    $u = User::factory()->create(['role' => 'subscriber']);

    $this->artisan('users:make-owner', [
        'email' => $u->email,
        '--allow-multiple-owners' => true,
    ])->assertSuccessful();

    expect($u->refresh()->role)->toBe('owner');
});

it('users:make-owner fails when the email does not exist', function () {
    $this->artisan('users:make-owner', ['email' => 'nobody@example.test'])
        ->assertFailed();
});

// -----------------------------------------------------------------------------
// users:activate-subscription
// -----------------------------------------------------------------------------

it('users:activate-subscription sets status=active and stamps subscription_started_at', function () {
    $u = User::factory()->create(['role' => 'subscriber', 'subscription_status' => 'none']);

    $this->artisan('users:activate-subscription', ['email' => $u->email])
        ->assertSuccessful();

    $u->refresh();
    expect($u->subscription_status)->toBe('active')
        ->and($u->subscription_started_at)->not->toBeNull();
});

it('users:activate-subscription refuses on an owner (owners are not subscribers, BR-011)', function () {
    $owner = User::factory()->create(['role' => 'owner', 'subscription_status' => 'none']);

    $this->artisan('users:activate-subscription', ['email' => $owner->email])
        ->assertFailed();

    expect($owner->refresh()->subscription_status)->toBe('none');
});

// -----------------------------------------------------------------------------
// users:cancel-subscription
// -----------------------------------------------------------------------------

it('users:cancel-subscription sets status=cancelled on an active subscriber', function () {
    $u = User::factory()->create([
        'role' => 'subscriber',
        'subscription_status' => 'active',
        'subscription_started_at' => now()->subDays(30),
    ]);

    $this->artisan('users:cancel-subscription', ['email' => $u->email])
        ->assertSuccessful();

    expect($u->refresh()->subscription_status)->toBe('cancelled');
});

it('users:cancel-subscription refuses on an owner', function () {
    $owner = User::factory()->create(['role' => 'owner', 'subscription_status' => 'none']);

    $this->artisan('users:cancel-subscription', ['email' => $owner->email])
        ->assertFailed();

    expect($owner->refresh()->subscription_status)->toBe('none');
});
