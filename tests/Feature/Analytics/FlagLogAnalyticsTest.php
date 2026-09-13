<?php

/**
 * Analytics wiring across Livewire screens.
 *
 * Guards the contract this thread owns:
 *   · FlagLog exposes `probability`, `matchupContext`, `historicalBaseline`
 *     props, refreshed by `recomputeAnalytics()` on every lifecycle hook
 *     that would change the tier (sport / team / factor toggle / odds).
 *   · ActiveFlags renders the "Model N% · Market M% · Edge ±K%" strip
 *     under each card ONLY when `odds_at_flag` is set.
 *   · DecidedFlags exposes a per-flag `probabilityForFlag()` and the
 *     history view carries a Model % column keyed by flag id.
 *
 * These tests assume the sibling agents' probability engine has landed
 * (it has: App\Services\Probability\ProbabilityEngine +
 * App\Dtos\ProbabilityResult). Matchup services and their DTOs are still
 * being built by another thread — the component tolerates their absence
 * with class_exists() guards, so nothing here needs to fake them.
 */

use App\Dtos\ProbabilityResult;
use App\Enums\Sport;
use App\Enums\Verdict;
use App\Livewire\ActiveFlags;
use App\Livewire\DecidedFlags;
use App\Livewire\FlagLog;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');

    // FlagLog auto-fetches ballpark weather on team change. Silence
    // the outbound HTTP so tests stay hermetic.
    Http::preventStrayRequests();
    Http::fake([
        'api.open-meteo.com/*' => Http::response([], 200),
    ]);
});

function analyticsOwner(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => 'owner',
        'subscription_status' => 'none',
    ], $overrides));
}

// =====================================================================
// FlagLog — analytics props + recomputeAnalytics()
// =====================================================================

it('FlagLog: recomputeAnalytics populates the probability prop when factors toggle', function () {
    $this->actingAs(analyticsOwner());

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->set('odds_at_flag', -110)
        ->call('toggleFactor', 'wind_out');

    $probability = $view->get('probability');

    // The engine is deterministic + registered for MLB — a toggle must
    // yield a ProbabilityResult with a numeric score.
    expect($probability)->toBeInstanceOf(ProbabilityResult::class);
    expect($probability->score)->toBeFloat();
    expect($probability->score)->toBeGreaterThanOrEqual(0.0);
    expect($probability->score)->toBeLessThanOrEqual(1.0);
});

it('FlagLog: the modifier list grows as more factors toggle on', function () {
    $this->actingAs(analyticsOwner());

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->set('odds_at_flag', -110)
        ->call('toggleFactor', 'wind_out');

    $one = $view->get('probability');
    $oneCount = is_array($one?->modifiers) ? count($one->modifiers) : 0;

    $view->call('toggleFactor', 'platoon_advantage');
    $two = $view->get('probability');
    $twoCount = is_array($two?->modifiers) ? count($two->modifiers) : 0;

    expect($twoCount)->toBeGreaterThan($oneCount);
});

it('FlagLog: switching sport clears stale matchupContext and historicalBaseline', function () {
    $owner = analyticsOwner();
    $this->actingAs($owner);

    // Seed enough decided MLB history so the HistoricalBaselineService
    // returns a real BaselineResult under an MLB form (its default
    // minSample is 10). This gives us a non-null historicalBaseline to
    // observe get cleared on the sport flip.
    Flag::factory()->count(6)->for($owner)->hit()->forSport('MLB')->create([
        'sport_data' => ['wind_out' => true],
    ]);
    Flag::factory()->count(6)->for($owner)->miss()->forSport('MLB')->create([
        'sport_data' => ['wind_out' => true],
    ]);

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('team', 'NYY')
        ->call('toggleFactor', 'wind_out');

    // MLB baseline should have hydrated from the seed history.
    expect($view->get('historicalBaseline'))->not->toBeNull();

    // Sport flip → updatedSport() nulls matchup + baseline before
    // recomputing under the new sport. No NBA history exists in this
    // fresh DB, so the recompute also yields null. Either way the MLB
    // shape is gone.
    $view->set('sport', 'NBA');

    expect($view->get('matchupContext'))->toBeNull();
    expect($view->get('historicalBaseline'))->toBeNull();
});

it('FlagLog: setting odds_at_flag triggers recomputeAnalytics', function () {
    $this->actingAs(analyticsOwner());

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->call('toggleFactor', 'wind_out');

    $before = $view->get('probability');
    expect($before)->toBeInstanceOf(ProbabilityResult::class);

    // Flipping odds re-fires updatedOddsAtFlag -> recomputeAnalytics.
    // The result should still be a valid ProbabilityResult even if the
    // score itself doesn't move (odds don't feed the MLB formula today).
    $view->set('odds_at_flag', '+120');
    $after = $view->get('probability');
    expect($after)->toBeInstanceOf(ProbabilityResult::class);
});

it('FlagLog: probability card renders on the form when factors are set', function () {
    $this->actingAs(analyticsOwner());

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->set('odds_at_flag', -110)
        ->call('toggleFactor', 'platoon_advantage')
        ->call('toggleFactor', 'wind_out');

    $html = $view->html();
    expect($html)->toContain('Model probability');
    expect($html)->toContain('analytics-probability');
});

it('FlagLog: toDraftFlag mirrors the current form state without hitting the DB', function () {
    $this->actingAs(analyticsOwner());

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('player_name', 'Aaron Judge')
        ->set('team', 'NYY')
        ->set('odds_at_flag', -110)
        ->call('toggleFactor', 'wind_out')
        ->call('toggleFactor', 'platoon_advantage');

    /** @var FlagLog $component */
    $component = $view->instance();
    $draft = $component->toDraftFlag();

    expect($draft)->toBeInstanceOf(Flag::class);
    expect($draft->exists)->toBeFalse();
    expect($draft->sport)->toBe(Sport::MLB);
    expect($draft->player_name)->toBe('Aaron Judge');
    expect($draft->team)->toBe('NYY');
    expect((int) $draft->odds_at_flag)->toBe(-110);
    expect(is_array($draft->sport_data))->toBeTrue();
    expect($draft->sport_data['wind_out'] ?? false)->toBeTrue();
    expect($draft->sport_data['platoon_advantage'] ?? false)->toBeTrue();

    // Draft flag construction is a pure DTO build — no rows persisted.
    expect(Flag::query()->count())->toBe(0);
});

it('FlagLog: trueFactorSubset returns only toggled-on keys, mapped to true', function () {
    $this->actingAs(analyticsOwner());

    $view = Livewire::test(FlagLog::class)
        ->set('sport', 'MLB')
        ->set('team', 'NYY')
        ->call('toggleFactor', 'wind_out')
        ->call('toggleFactor', 'platoon_advantage');

    /** @var FlagLog $component */
    $component = $view->instance();
    $subset = $component->trueFactorSubset();

    expect($subset)->toBeArray();
    expect($subset)->toHaveKey('wind_out');
    expect($subset)->toHaveKey('platoon_advantage');
    expect($subset['wind_out'])->toBeTrue();
    expect($subset['platoon_advantage'])->toBeTrue();
    // A factor that was never toggled MUST NOT appear.
    expect($subset)->not->toHaveKey('bullpen_favorable');
});

// =====================================================================
// ActiveFlags — Model % strip below each card
// =====================================================================

it('ActiveFlags: the Model / Market / Edge strip renders when odds_at_flag is set', function () {
    $owner = analyticsOwner();
    $this->actingAs($owner);

    Flag::factory()->for($owner)->active()->forSport('MLB')->create([
        'player_name' => 'Aaron Judge',
        'team' => 'NYY',
        'odds_at_flag' => -110,
        'odds_at_close' => null,
        'sport_data' => [
            'wind_out' => true,
            'platoon_advantage' => true,
        ],
    ]);

    $html = Livewire::test(ActiveFlags::class)->html();

    expect($html)->toContain('data-testid="model-strip"');
    expect($html)->toContain('Model:');
    expect($html)->toContain('Market:');
    expect($html)->toContain('Edge');
});

it('ActiveFlags: no Model strip renders when odds_at_flag is null', function () {
    $owner = analyticsOwner();
    $this->actingAs($owner);

    // FlagFactory default doesn't set odds; ensure it stays null.
    Flag::factory()->for($owner)->active()->forSport('MLB')->create([
        'player_name' => 'Aaron Judge',
        'team' => 'NYY',
        'odds_at_flag' => null,
        'odds_at_close' => null,
    ]);

    $html = Livewire::test(ActiveFlags::class)->html();

    expect($html)->not->toContain('data-testid="model-strip"');
});

it('ActiveFlags: probabilitiesFor returns a ProbabilityResult keyed by flag id', function () {
    $owner = analyticsOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->for($owner)->active()->forSport('MLB')->create([
        'odds_at_flag' => -110,
        'sport_data' => ['wind_out' => true],
    ]);

    $view = Livewire::test(ActiveFlags::class);
    $probs = $view->get('probabilitiesFor');

    expect($probs)->toBeArray();
    expect($probs)->toHaveKey($flag->id);
    expect($probs[$flag->id])->toBeInstanceOf(ProbabilityResult::class);
});

// =====================================================================
// DecidedFlags — Model % column
// =====================================================================

it('DecidedFlags: probabilityForFlag returns a ProbabilityResult for a decided flag', function () {
    $owner = analyticsOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->for($owner)->hit()->forSport('MLB')->create([
        'odds_at_flag' => -110,
        'sport_data' => ['wind_out' => true, 'platoon_advantage' => true],
    ]);

    $view = Livewire::test(DecidedFlags::class);
    /** @var DecidedFlags $component */
    $component = $view->instance();
    $result = $component->probabilityForFlag($flag->id);

    expect($result)->toBeInstanceOf(ProbabilityResult::class);
    expect($result->score)->toBeFloat();
});

it('DecidedFlags: the Model % column renders in the row for a decided flag', function () {
    $owner = analyticsOwner();
    $this->actingAs($owner);

    $flag = Flag::factory()->for($owner)->hit()->forSport('MLB')->create([
        'player_name' => 'Aaron Judge',
        'odds_at_flag' => -110,
        'sport_data' => ['wind_out' => true],
    ]);

    $html = Livewire::test(DecidedFlags::class)->html();

    expect($html)->toContain('data-testid="decided-model-pct"');
    expect($html)->toContain('data-flag-id="' . $flag->id . '"');
});
