<?php

namespace Tests\Feature\Auth;

use Livewire\Volt\Volt;

// NOTE: Registration is feature-flagged OFF in Phase 1 per SSOT BR-010 +
// FOUNDER-DECISIONS-LOG.md #S1 (INVITE_CODE_REQUIRED=true → /register returns 404).
// The registration flow itself still works when the flag is off — these tests
// force the flag off, cover both open- and closed-registration states, and
// leave a marker for when Phase 2 flips the default.

test('registration screen returns 404 when INVITE_CODE_REQUIRED=true (Phase 1 default)', function () {
    config()->set('scoutedge.invite_required', true);

    $this->get('/register')->assertNotFound();
});

test('registration screen can be rendered when invite gate is open', function () {
    config()->set('scoutedge.invite_required', false);

    $response = $this->get('/register');

    $response
        ->assertOk()
        ->assertSeeVolt('pages.auth.register');
});

test('new users can register when invite gate is open', function () {
    config()->set('scoutedge.invite_required', false);

    $component = Volt::test('pages.auth.register')
        ->set('name', 'Test User')
        ->set('email', 'test@example.com')
        ->set('password', 'password')
        ->set('password_confirmation', 'password');

    $component->call('register');

    $component->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();
});
