<?php

/**
 * FlagLog Livewire component — form behaviour (create + edit).
 *
 * Covers the SSOT amendments from 2026-09-11:
 *   · window ∈ {1, 2} — 3-day option unreachable
 *   · observation_note REQUIRED
 *   · odds_at_flag REQUIRED, odds_at_close optional
 *   · confidence_tier mechanically derived from factor toggles
 *   · edit mode: prefill, save via FlagService::updateFlag, 403 on
 *     decided-flag or cross-tenant edit attempts
 */

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Enums\Verdict;
use App\Livewire\FlagLog;
use App\Models\Flag;
use App\Models\User;
use App\Services\FlagService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');

    // FlagLog now auto-fetches ballpark weather when the MLB team
    // changes. These tests don't care about that side-effect — fake
    // any outbound HTTP with an empty body so the WeatherService
    // parses to null and leaves sport_data / factor state untouched.
    Http::preventStrayRequests();
    Http::fake([
        'api.open-meteo.com/*' => Http::response([], 200),
    ]);
});

function flogMakeOwner(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => 'owner',
        'subscription_status' => 'none',
    ], $overrides));
}

// =====================================================================
// CREATE MODE
// =====================================================================

it('create-mode: filling all required fields hands FlagService::createFlag the right shape', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    // Spy on FlagService — we care about the arguments the component passes.
    $spy = Mockery::mock(FlagService::class)->makePartial();
    $spy->shouldReceive('createFlag')
        ->once()
        ->withArgs(function ($user, $data) use ($owner) {
            expect($user->id)->toBe($owner->id);
            expect($data['sport'])->toBe('MLB');
            expect($data['player_name'])->toBe('Aaron Judge');
            expect($data['team'])->toBe('NYY');
            expect($data['observation_note'])->toBe('Barrel back on inside pitches.');
            expect($data['conversion_window_days'])->toBe(2);
            expect($data['odds_at_flag'])->toBe(-110);
            expect($data['odds_at_close'])->toBeNull();
            // Mechanical tier: 3 factors → medium.
            expect($data['confidence_tier'])->toBe('medium');
            expect($data['factors_aligned'])->toBe(3);
            expect($data['factors_total'])->toBe(8);
            expect($data['sport_data']['platoon_advantage'] ?? false)->toBeTrue();
            expect($data['sport_data']['wind_out'] ?? false)->toBeTrue();
            expect($data['sport_data']['matchup_notes_favorable'] ?? false)->toBeTrue();
            return true;
        })
        ->andReturn(Flag::factory()->for($owner)->make(['id' => 999, 'player_name' => 'Aaron Judge']));
    $this->app->instance(FlagService::class, $spy);

    Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->set('observation_note', 'Barrel back on inside pitches.')
        ->set('conversion_window_days', 2)
        ->set('odds_at_flag', -110)
        ->call('toggleFactor', 'platoon_advantage')
        ->call('toggleFactor', 'wind_out')
        ->call('toggleFactor', 'matchup_notes_favorable')
        ->call('save')
        ->assertRedirect('/flags');
});

it('create-mode: window=3 is unreachable — the button is not rendered', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    $view = Livewire::test(FlagLog::class);

    // The two valid window buttons carry their day count as text; a
    // third-day button would too. Assert the DOM has 1 DAY and 2 DAYS
    // but no 3 DAYS button.
    $html = $view->html();
    expect($html)->toContain('conversion_window_days'); // hidden marker
    expect(strpos($html, "\$set('conversion_window_days', 1)"))->not->toBeFalse();
    expect(strpos($html, "\$set('conversion_window_days', 2)"))->not->toBeFalse();
    expect(strpos($html, "\$set('conversion_window_days', 3)"))->toBeFalse();
});

it('create-mode: window=3 is rejected by validation even if a client forces it', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->set('observation_note', 'Line has moved.')
        ->set('odds_at_flag', -110)
        ->set('conversion_window_days', 3)
        ->call('save')
        ->assertHasErrors(['conversion_window_days']);

    expect(Flag::query()->count())->toBe(0);
});

it('create-mode: submit is blocked without observation_note', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->set('conversion_window_days', 2)
        ->set('odds_at_flag', -110)
        // observation_note left blank
        ->call('save')
        ->assertHasErrors(['observation_note']);

    expect(Flag::query()->count())->toBe(0);
});

it('create-mode: submit is blocked without odds_at_flag', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->set('observation_note', 'ok')
        ->set('conversion_window_days', 2)
        // odds_at_flag left null
        ->call('save')
        ->assertHasErrors(['odds_at_flag']);

    expect(Flag::query()->count())->toBe(0);
});

it('create-mode: factor toggles update factors_aligned and the derived confidence_tier', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB');

    // Watch: 0 aligned.
    expect($view->get('confidence_tier')->value)->toBe('watch');
    expect($view->instance()->factorsAligned)->toBe(0);

    // 1 factor → still watch (≤ 2).
    $view->call('toggleFactor', 'platoon_advantage');
    expect($view->get('confidence_tier')->value)->toBe('watch');
    expect($view->instance()->factorsAligned)->toBe(1);

    // 3 factors → medium.
    $view->call('toggleFactor', 'wind_out')
        ->call('toggleFactor', 'pitcher_hr9_favorable');
    expect($view->get('confidence_tier')->value)->toBe('medium');
    expect($view->instance()->factorsAligned)->toBe(3);

    // All 8 MLB factors → high.
    $view->call('toggleFactor', 'pitcher_fb_rate_favorable')
        ->call('toggleFactor', 'bullpen_favorable')
        ->call('toggleFactor', 'park_hr_factor_favorable')
        ->call('toggleFactor', 'temperature_favorable')
        ->call('toggleFactor', 'matchup_notes_favorable');
    expect($view->instance()->factorsAligned)->toBe(8);
    expect($view->get('confidence_tier')->value)->toBe('high');

    // Toggling one off drops back to medium.
    $view->call('toggleFactor', 'wind_out');
    expect($view->instance()->factorsAligned)->toBe(7);
    expect($view->get('confidence_tier')->value)->toBe('medium');
});

it('create-mode: switching sport resets sport_data to that sport is factor map', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->call('toggleFactor', 'platoon_advantage');

    expect($view->get('sport_data'))->toHaveKey('platoon_advantage');
    expect($view->get('sport_data')['platoon_advantage'])->toBeTrue();

    // Switching to NBA should clear the MLB-specific keys.
    $view->set('sport', 'NBA');
    expect($view->get('sport_data'))->not->toHaveKey('platoon_advantage');
    expect($view->get('sport_data'))->toHaveKey('opponent_dvp_favorable');
    expect($view->instance()->factorsAligned)->toBe(0);
    expect($view->get('confidence_tier')->value)->toBe('watch');
});

// =====================================================================
// EDIT MODE
// =====================================================================

it('edit-mode: mounting with a Flag prefills every form prop', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->for($owner)->create([
        'player_name' => 'Jose Altuve',
        'sport' => 'MLB',
        'team' => 'HOU',
        'position' => '2B',
        'observation_note' => 'Line drives to right returning.',
        'confidence_tier' => 'medium',
        'conversion_window_days' => 2,
        'odds_at_flag' => -140,
        'odds_at_close' => -155,
        'sport_data' => [
            'platoon_advantage' => true,
            'wind_out' => true,
            'pitcher_fb_rate_favorable' => false,
        ],
        'factors_aligned' => 2,
        'factors_total' => 8,
        'verdict' => null,
    ]);

    $view = Livewire::test(FlagLog::class, ['flag' => $flag]);

    expect($view->get('flagId'))->toBe($flag->id);
    expect($view->get('player_name'))->toBe('Jose Altuve');
    expect($view->get('team'))->toBe('HOU');
    expect($view->get('position'))->toBe('2B');
    expect($view->get('observation_note'))->toBe('Line drives to right returning.');
    expect($view->get('conversion_window_days'))->toBe(2);
    // Boundary props are now ?string ("-140") so Livewire's wire:model can
    // safely round-trip a leading "+" or blank; cast back to int in save().
    expect($view->get('odds_at_flag'))->toBe('-140');
    expect($view->get('odds_at_close'))->toBe('-155');
    expect($view->get('sport_data')['platoon_advantage'])->toBeTrue();
    expect($view->get('sport_data')['wind_out'])->toBeTrue();
    expect($view->get('sport_data')['pitcher_fb_rate_favorable'])->toBeFalse();
    // Tier follows factors_aligned=2 → watch.
    expect($view->get('confidence_tier')->value)->toBe('watch');
    expect($view->instance()->isEditMode)->toBeTrue();
});

it('edit-mode: save hands the update to FlagService::updateFlag', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->for($owner)->create([
        'player_name' => 'Jose Altuve',
        'sport' => 'MLB',
        'team' => 'HOU',
        'observation_note' => 'first read',
        'confidence_tier' => 'medium',
        'conversion_window_days' => 2,
        'odds_at_flag' => -140,
        'verdict' => null,
    ]);

    $spy = Mockery::mock(FlagService::class)->makePartial();
    $spy->shouldNotReceive('createFlag');
    $spy->shouldReceive('updateFlag')
        ->once()
        ->withArgs(function ($f, $data) use ($flag) {
            expect($f->id)->toBe($flag->id);
            expect($data['observation_note'])->toBe('revised read');
            expect($data['odds_at_flag'])->toBe(-160);
            expect($data['conversion_window_days'])->toBe(1);
            return true;
        })
        ->andReturn($flag);
    $this->app->instance(FlagService::class, $spy);

    Livewire::test(FlagLog::class, ['flag' => $flag])
        ->set('observation_note', 'revised read')
        ->set('odds_at_flag', -160)
        ->set('conversion_window_days', 1)
        ->call('save')
        ->assertRedirect('/flags');
});

it('edit-mode: mounting with a DECIDED flag aborts 403', function () {
    $owner = flogMakeOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->for($owner)->hit()->create([
        'sport' => 'MLB',
        'team' => 'HOU',
    ]);

    Livewire::test(FlagLog::class, ['flag' => $flag])
        ->assertStatus(403);
});

it('edit-mode: mounting with another user is flag aborts 403', function () {
    $owner = flogMakeOwner();
    $other = flogMakeOwner();

    $foreignFlag = Flag::factory()->for($other)->create([
        'sport' => 'MLB',
        'team' => 'NYY',
        'verdict' => null,
    ]);

    $this->actingAs($owner);

    Livewire::test(FlagLog::class, ['flag' => $foreignFlag])
        ->assertStatus(403);
});
