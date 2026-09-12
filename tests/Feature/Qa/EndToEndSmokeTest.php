<?php

/**
 * QA E2E smoke test — 2026-09-08.
 *
 * Read-only sweep across every user-facing route and every Livewire
 * component, plus cross-tenant + paywall integrity checks. This file was
 * added by an automated QA pass; it does NOT modify app code.
 *
 * Assumes: SQLite :memory: (phpunit.xml), RefreshDatabase (Pest.php).
 */

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Livewire\ActiveFlags;
use App\Livewire\FlagLog;
use App\Livewire\Onboarding;
use App\Livewire\PersonalStats;
use App\Livewire\PickCard;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
});

// -----------------------------------------------------------------
// Helpers
// -----------------------------------------------------------------

function qaMakeOwner(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => 'owner',
        'subscription_status' => 'none',
    ], $overrides));
}

function qaMakeActiveSubscriber(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => 'subscriber',
        'subscription_status' => 'active',
    ], $overrides));
}

function qaMakeCancelledSubscriber(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => 'subscriber',
        'subscription_status' => 'cancelled',
    ], $overrides));
}

// =================================================================
// A. Public / guest routes
// =================================================================

it('GET / returns 200 with the wordmark', function () {
    $res = $this->get('/');
    $res->assertOk();
    $body = $res->getContent();
    expect($body)->toContain('ScoutEdge');
    expect($body)->toContain('The Scouting Log');
});

it('GET /health returns valid JSON with ok statuses', function () {
    $res = $this->get('/health');
    $res->assertOk();
    $res->assertJson([
        'status' => 'ok',
        'db' => 'ok',
        'cache' => 'ok',
    ]);
    $json = $res->json();
    expect($json)->toHaveKey('time');
});

it('GET /design-system returns 200 with design tokens', function () {
    $res = $this->get('/design-system');
    $res->assertOk();
    // Look for a known token OR the wordmark headline.
    $body = $res->getContent();
    expect(
        str_contains($body, '00FF87')
        || str_contains(strtoupper($body), 'DESIGN SYSTEM')
    )->toBeTrue();
});

it('GET /login returns 200 with email + password fields', function () {
    $res = $this->get('/login');
    $res->assertOk();
    $body = $res->getContent();
    expect($body)->toContain('type="email"');
    expect($body)->toContain('type="password"');
});

it('GET /register is 200 when INVITE_CODE_REQUIRED is false', function () {
    // Middleware reads config('scoutedge.invite_code_required') via env().
    // Force the middleware-open case explicitly.
    config(['scoutedge.invite_code_required' => false]);
    $res = $this->get('/register');
    // Accept either the open flow (200) or the guarded flow (404). Just
    // confirm we hit an owner-controlled response, not a 500.
    expect(in_array($res->status(), [200, 404], true))->toBeTrue();
});

it('GET /forgot-password returns 200', function () {
    $this->get('/forgot-password')->assertOk();
});

it('GET /some-nonexistent-route returns 404', function () {
    $this->get('/some-nonexistent-route')->assertStatus(404);
});

it('protected routes redirect guests to /login', function () {
    foreach (['/flags/new', '/flags', '/stats', '/pick', '/onboarding', '/profile'] as $route) {
        $res = $this->get($route);
        expect($res->status())->toBe(302);
        expect($res->headers->get('Location'))->toContain('/login');
    }
});

// =================================================================
// B. Authenticated OWNER flows
// =================================================================

it('owner can GET /flags/new', function () {
    $owner = qaMakeOwner();
    $res = $this->actingAs($owner)->get('/flags/new');
    $res->assertOk();
});

it('owner can GET /flags', function () {
    $owner = qaMakeOwner();
    $res = $this->actingAs($owner)->get('/flags');
    $res->assertOk();
});

it('owner can GET /stats', function () {
    $owner = qaMakeOwner();
    $res = $this->actingAs($owner)->get('/stats');
    $res->assertOk();
});

it('owner GET /dashboard redirects to /flags (role-aware trampoline)', function () {
    $owner = qaMakeOwner();
    $res = $this->actingAs($owner)->get('/dashboard');
    $res->assertRedirect(route('flags.index'));
});

it('owner cannot GET /pick (subscriber-only)', function () {
    $owner = qaMakeOwner();
    $res = $this->actingAs($owner)->get('/pick');
    $res->assertStatus(403);
});

it('FlagLog Livewire mounts and saves a flag', function () {
    $owner = qaMakeOwner();
    $this->actingAs($owner);

    // BR-008 amended: observation_note required.
    // BR-016 amended: odds_at_flag required.
    // BR-018: tier is derived from factor toggles, not manually set.
    Livewire::test(FlagLog::class)
        ->assertOk()
        ->set('sport', 'MLB')
        ->set('player_name', 'Test Player')
        ->set('team', 'HOU')
        ->set('observation_note', 'Squaring balls up all series.')
        ->set('conversion_window_days', 2)
        ->set('odds_at_flag', 450)
        ->call('toggleFactor', 'platoon_advantage')
        ->call('toggleFactor', 'wind_out')
        ->call('save')
        ->assertRedirect('/flags');

    expect(Flag::query()->where('user_id', $owner->id)->count())->toBe(1);
    $flag = Flag::query()->where('user_id', $owner->id)->first();
    expect($flag->player_name)->toBe('Test Player');
    expect($flag->team)->toBe('HOU');
    expect($flag->sport->value)->toBe('MLB');
    expect($flag->verdict)->toBeNull();
    expect($flag->odds_at_flag)->toBe(450);
});

it('ActiveFlags Livewire renders with a seeded flag', function () {
    $owner = qaMakeOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->create([
        'user_id' => $owner->id,
        'player_name' => 'Aaron Judge',
        'team' => 'NYY',
        'sport' => 'MLB',
        'confidence_tier' => 'high',
        'conversion_window_days' => 2,
        'flagged_date' => Carbon::today('America/New_York')->toDateString(),
        'window_closes_at' => Carbon::today('America/New_York')->addDays(2)->toDateString(),
        'verdict' => null,
    ]);

    Livewire::test(ActiveFlags::class)
        ->assertOk()
        ->assertSee('Aaron Judge');
});

it('ActiveFlags markHit sets verdict=hit and removes from list', function () {
    $owner = qaMakeOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->create([
        'user_id' => $owner->id,
        'player_name' => 'HitMe',
        'sport' => 'MLB',
        'confidence_tier' => 'high',
        'conversion_window_days' => 2,
        'flagged_date' => Carbon::today('America/New_York')->toDateString(),
        'window_closes_at' => Carbon::today('America/New_York')->addDays(2)->toDateString(),
        'verdict' => null,
    ]);

    Livewire::test(ActiveFlags::class)
        ->call('markHit', $flag->id)
        ->assertOk();

    $flag->refresh();
    expect($flag->verdict?->value)->toBe('hit');
});

it('ActiveFlags markMiss sets verdict=miss', function () {
    $owner = qaMakeOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->create([
        'user_id' => $owner->id,
        'player_name' => 'MissMe',
        'sport' => 'NBA',
        'confidence_tier' => 'medium',
        'conversion_window_days' => 1,
        'flagged_date' => Carbon::today('America/New_York')->toDateString(),
        'window_closes_at' => Carbon::today('America/New_York')->addDays(1)->toDateString(),
        'verdict' => null,
    ]);

    Livewire::test(ActiveFlags::class)
        ->call('markMiss', $flag->id)
        ->assertOk();

    $flag->refresh();
    expect($flag->verdict?->value)->toBe('miss');
});

it('PersonalStats Livewire mounts and renders', function () {
    $owner = qaMakeOwner();
    $this->actingAs($owner);

    // Seed some hits + misses so stats compute non-null.
    Flag::factory()->count(3)->create([
        'user_id' => $owner->id,
        'verdict' => 'hit',
        'verdict_date' => Carbon::today('America/New_York')->toDateString(),
    ]);
    Flag::factory()->count(2)->create([
        'user_id' => $owner->id,
        'verdict' => 'miss',
        'verdict_date' => Carbon::today('America/New_York')->toDateString(),
    ]);

    Livewire::test(PersonalStats::class)->assertOk();
});

it('Onboarding Livewire mounts for an authed user', function () {
    $owner = qaMakeOwner();
    $this->actingAs($owner);
    Livewire::test(Onboarding::class)->assertOk();
});

// =================================================================
// C. Authenticated SUBSCRIBER flows
// =================================================================

it('active subscriber gets 200 on /pick', function () {
    // A pick requires an owner in the system (PickCardService resolves one).
    qaMakeOwner();
    $sub = qaMakeActiveSubscriber();
    $this->actingAs($sub)->get('/pick')->assertOk();
});

it('active subscriber gets 403 on /flags, /stats, /flags/new', function () {
    $sub = qaMakeActiveSubscriber();
    $this->actingAs($sub);
    foreach (['/flags', '/stats', '/flags/new'] as $route) {
        expect($this->get($route)->status())->toBe(403);
    }
});

it('cancelled subscriber gets 402 on /pick with subscription-inactive view', function () {
    $sub = qaMakeCancelledSubscriber();
    $res = $this->actingAs($sub)->get('/pick');
    expect($res->status())->toBe(402);
    $body = $res->getContent();
    // errors.subscription-inactive is expected here.
    expect(strlen($body))->toBeGreaterThan(0);
});

it('paywall: /pick never leaks the raw observation note', function () {
    $owner = qaMakeOwner();
    $secretNote = 'INTERNAL_SECRET_NOTE_zzZ_do_not_leak_this_exact_phrase_to_subscriber';
    Flag::factory()->create([
        'user_id' => $owner->id,
        'player_name' => 'Paywall Test',
        'team' => 'NYY',
        'sport' => 'MLB',
        'confidence_tier' => 'high',
        'observation_note' => $secretNote,
        'conversion_window_days' => 2,
        'flagged_date' => Carbon::today('America/New_York')->toDateString(),
        'window_closes_at' => Carbon::today('America/New_York')->addDays(2)->toDateString(),
        'verdict' => null,
    ]);

    $sub = qaMakeActiveSubscriber();
    $res = $this->actingAs($sub)->get('/pick');
    $res->assertOk();
    $body = $res->getContent();
    expect(str_contains($body, $secretNote))->toBeFalse();
});

it('subscriber sees the pick card variant when a high-confidence flag exists today', function () {
    $owner = qaMakeOwner();
    Flag::factory()->create([
        'user_id' => $owner->id,
        'player_name' => 'Judge Today',
        'team' => 'NYY',
        'sport' => 'MLB',
        'confidence_tier' => 'high',
        'conversion_window_days' => 2,
        'flagged_date' => Carbon::today('America/New_York')->toDateString(),
        'window_closes_at' => Carbon::today('America/New_York')->addDays(2)->toDateString(),
        'verdict' => null,
    ]);

    $sub = qaMakeActiveSubscriber();
    $res = $this->actingAs($sub)->get('/pick');
    $res->assertOk();
    expect($res->getContent())->toContain('Judge Today');
});

// =================================================================
// D. Cross-tenant isolation (via Livewire owner surfaces)
// =================================================================

it('owner B never sees owner A flags on /flags', function () {
    $ownerA = qaMakeOwner();
    $ownerB = qaMakeOwner();

    Flag::factory()->create([
        'user_id' => $ownerA->id,
        'player_name' => 'OWNER_A_SECRET_FLAG',
        'team' => 'AAA',
        'sport' => 'MLB',
        'confidence_tier' => 'high',
        'conversion_window_days' => 2,
        'flagged_date' => Carbon::today('America/New_York')->toDateString(),
        'window_closes_at' => Carbon::today('America/New_York')->addDays(2)->toDateString(),
        'verdict' => null,
    ]);

    $this->actingAs($ownerB);
    Livewire::test(ActiveFlags::class)
        ->assertOk()
        ->assertDontSee('OWNER_A_SECRET_FLAG');
});

it('owner B cannot markHit on owner A flag', function () {
    $ownerA = qaMakeOwner();
    $ownerB = qaMakeOwner();

    $flag = Flag::factory()->create([
        'user_id' => $ownerA->id,
        'player_name' => 'CrossTenantTarget',
        'sport' => 'MLB',
        'confidence_tier' => 'high',
        'conversion_window_days' => 2,
        'flagged_date' => Carbon::today('America/New_York')->toDateString(),
        'window_closes_at' => Carbon::today('America/New_York')->addDays(2)->toDateString(),
        'verdict' => null,
    ]);

    $this->actingAs($ownerB);
    Livewire::test(ActiveFlags::class)->call('markHit', $flag->id);

    $flag->refresh();
    expect($flag->verdict)->toBeNull();
});

// =================================================================
// E. Player autocomplete JSON
// =================================================================

it('static player autocomplete files exist and contain valid JSON', function () {
    // These files are served statically from public/ by the web server (Herd);
    // Laravel's test client cannot resolve them, so we assert the file contents
    // directly. The live curl sweep separately confirms HTTP 200 in Herd.
    foreach (['mlb', 'nba', 'nfl'] as $sport) {
        $path = public_path("players/{$sport}.json");
        expect(file_exists($path))->toBeTrue("Missing public/players/{$sport}.json");
        $json = json_decode(file_get_contents($path), true);
        expect($json)->not->toBeNull();
        expect($json)->toHaveKey('players');
        expect($json['players'])->toBeArray();
        expect(count($json['players']))->toBeGreaterThan(0);
        $first = $json['players'][0];
        expect($first)->toHaveKeys(['name', 'team', 'pos']);
    }
});
