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

test('owner is redirected from /dashboard to Active Flags', function () {
    // /dashboard is now a role-aware trampoline — Breeze auth views default
    // to route('dashboard') on success and this closure lands each role on
    // the right surface.
    $owner = User::factory()->create(['role' => 'owner']);

    $this->actingAs($owner);

    $this->get('/dashboard')->assertRedirect(route('flags.index'));
});

test('active subscriber is redirected from /dashboard to Pick Card', function () {
    $sub = User::factory()->create([
        'role' => 'subscriber',
        'subscription_status' => 'active',
    ]);

    $this->actingAs($sub);

    $this->get('/dashboard')->assertRedirect(route('pick.today'));
});

test('inactive subscriber is redirected from /dashboard to home', function () {
    $sub = User::factory()->create([
        'role' => 'subscriber',
        'subscription_status' => 'none',
    ]);

    $this->actingAs($sub);

    $this->get('/dashboard')->assertRedirect(route('home'));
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
