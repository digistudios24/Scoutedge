<?php

use App\Models\User;
use Livewire\Volt\Volt;

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response
        ->assertOk()
        ->assertSeeVolt('pages.auth.login');
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $component = Volt::test('pages.auth.login')
        ->set('form.email', $user->email)
        ->set('form.password', 'password');

    $component->call('login');

    $component
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $component = Volt::test('pages.auth.login')
        ->set('form.email', $user->email)
        ->set('form.password', 'wrong-password');

    $component->call('login');

    $component
        ->assertHasErrors()
        ->assertNoRedirect();

    $this->assertGuest();
});

test('owner can access dashboard (Active Flags)', function () {
    // BR-011 — /dashboard resolves to ActiveFlags under the `owner` middleware.
    // Default Breeze user (role=subscriber) gets 403. Only owners see the board.
    $owner = User::factory()->create(['role' => 'owner']);

    $this->actingAs($owner);

    $response = $this->get('/dashboard');

    $response->assertOk();
});

test('non-owner gets 403 on dashboard', function () {
    // Explicit test of the owner-only gate on the Active Flags route.
    $sub = User::factory()->create(['role' => 'subscriber']);

    $this->actingAs($sub);

    $this->get('/dashboard')->assertForbidden();
});

test('users can logout via POST /logout', function () {
    // Wave 3D added a POST /logout route so non-Volt surfaces (subscriber
    // layout, subscription-inactive page) can log users out. Volt's own
    // layout.navigation logout still works — this test covers the shared path.
    $user = User::factory()->create();

    $this->actingAs($user);

    $this->post('/logout')
        ->assertRedirect('/');

    $this->assertGuest();
});
