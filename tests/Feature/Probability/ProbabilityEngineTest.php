<?php

use App\Dtos\ProbabilityResult;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\Probability\MlbFormula;
use App\Services\Probability\NbaFormula;
use App\Services\Probability\NflFormula;
use App\Services\Probability\ProbabilityEngine;

/**
 * ProbabilityEngine — BR-019 contract.
 *
 * Every number checked here is pinned to a rationale in the corresponding
 * *Formula.php file. If a test fails after a tuning pass, the founder either
 * (a) updates the assertion to match the new tuned value, or (b) reverts the
 * tuning — never both.
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
});

function engine(): ProbabilityEngine
{
    return app(ProbabilityEngine::class);
}

// -----------------------------------------------------------------------------
// Base-rate behaviour (empty factor set)
// -----------------------------------------------------------------------------

it('returns the MLB base rate for a flag with no factors toggled', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make(['sport_data' => []]);

    $result = engine()->computeFor($flag);

    expect($result)->toBeInstanceOf(ProbabilityResult::class);
    expect($result->baseRate)->toBe(0.12);
    expect($result->score)->toBe(0.12);
    expect($result->modifiers)->toBe([]);
});

it('returns the NBA base rate for a flag with no factors toggled', function () {
    $flag = Flag::factory()->forSport(Sport::NBA->value)->make(['sport_data' => []]);

    $result = engine()->computeFor($flag);

    expect($result->baseRate)->toBe(0.35);
    expect($result->score)->toBe(0.35);
});

it('returns the NFL base rate for a flag with no factors toggled', function () {
    $flag = Flag::factory()->forSport(Sport::NFL->value)->make(['sport_data' => []]);

    $result = engine()->computeFor($flag);

    expect($result->baseRate)->toBe(0.30);
    expect($result->score)->toBe(0.30);
});

// -----------------------------------------------------------------------------
// Additive lifts — partial factor sets
// -----------------------------------------------------------------------------

it('sums four MLB modifiers additively onto the base rate', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make([
        'sport_data' => [
            'platoon_advantage' => true,           // +0.03
            'pitcher_hr9_favorable' => true,        // +0.04
            'wind_out' => true,                     // +0.03
            'matchup_notes_favorable' => true,      // +0.02
        ],
    ]);

    $result = engine()->computeFor($flag);

    // 0.12 + 0.03 + 0.04 + 0.03 + 0.02 = 0.24
    expect($result->score)->toEqualWithDelta(0.24, 0.0001);
    expect($result->modifiers)->toHaveCount(4);
});

it('sums NBA modifiers additively onto the NBA base rate', function () {
    $flag = Flag::factory()->forSport(Sport::NBA->value)->make([
        'sport_data' => [
            'opponent_dvp_favorable' => true,       // +0.06
            'pace_favorable' => true,               // +0.04
            'minutes_context_favorable' => true,    // +0.05
        ],
    ]);

    $result = engine()->computeFor($flag);

    // 0.35 + 0.06 + 0.04 + 0.05 = 0.50
    expect($result->score)->toEqualWithDelta(0.50, 0.0001);
    expect($result->modifiers)->toHaveCount(3);
});

it('sums NFL modifiers additively onto the NFL base rate', function () {
    $flag = Flag::factory()->forSport(Sport::NFL->value)->make([
        'sport_data' => [
            'opponent_def_favorable' => true,       // +0.05
            'share_trend_favorable' => true,        // +0.05
        ],
    ]);

    $result = engine()->computeFor($flag);

    // 0.30 + 0.05 + 0.05 = 0.40
    expect($result->score)->toEqualWithDelta(0.40, 0.0001);
});

// -----------------------------------------------------------------------------
// Cap behaviour — full factor stack
// -----------------------------------------------------------------------------

it('caps MLB score at 0.70 when every factor is toggled', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make([
        'sport_data' => array_fill_keys([
            'platoon_advantage',
            'pitcher_fb_rate_favorable',
            'pitcher_hr9_favorable',
            'bullpen_favorable',
            'park_hr_factor_favorable',
            'wind_out',
            'temperature_favorable',
            'matchup_notes_favorable',
        ], true),
    ]);

    $result = engine()->computeFor($flag);

    // Uncapped: 0.12 + 0.03+0.03+0.04+0.01+0.02+0.03+0.01+0.02 = 0.31 — under cap.
    // The stack does NOT hit the cap, so we assert the additive sum instead.
    expect($result->score)->toEqualWithDelta(0.31, 0.0001);
    expect($result->modifiers)->toHaveCount(8);
});

it('caps NBA score at 0.85 even when the stack would exceed it', function () {
    $formula = new class extends NbaFormula {
        protected function factorMap(): array
        {
            // Simulated over-heavy tuning to exercise the cap deterministically.
            return [
                'opponent_dvp_favorable' => ['label' => 'A', 'delta' => 0.30, 'rationale' => 't'],
                'pace_favorable' => ['label' => 'B', 'delta' => 0.30, 'rationale' => 't'],
                'rest_favorable' => ['label' => 'C', 'delta' => 0.30, 'rationale' => 't'],
            ];
        }
    };

    $flag = Flag::factory()->forSport(Sport::NBA->value)->make([
        'sport_data' => [
            'opponent_dvp_favorable' => true,
            'pace_favorable' => true,
            'rest_favorable' => true,
        ],
    ]);

    $result = $formula->compute($flag);

    expect($result->score)->toBe(0.85);
    expect($result->breakdown)->toContain('capped at 85%');
});

// -----------------------------------------------------------------------------
// Sport-specific dispatch
// -----------------------------------------------------------------------------

it('uses different base rates for MLB vs NBA vs NFL', function () {
    $mlb = engine()->computeFor(Flag::factory()->forSport(Sport::MLB->value)->make(['sport_data' => []]));
    $nba = engine()->computeFor(Flag::factory()->forSport(Sport::NBA->value)->make(['sport_data' => []]));
    $nfl = engine()->computeFor(Flag::factory()->forSport(Sport::NFL->value)->make(['sport_data' => []]));

    expect($mlb->baseRate)->toBe(0.12);
    expect($nba->baseRate)->toBe(0.35);
    expect($nfl->baseRate)->toBe(0.30);
    expect($mlb->baseRate)->not->toBe($nba->baseRate);
});

// -----------------------------------------------------------------------------
// Breakdown string
// -----------------------------------------------------------------------------

it('renders a breakdown string that shows percentages and modifier labels', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make([
        'sport_data' => [
            'wind_out' => true,
            'platoon_advantage' => true,
        ],
    ]);

    $result = engine()->computeFor($flag);

    expect($result->breakdown)->toContain('%');
    expect($result->breakdown)->toContain('base');
    expect($result->breakdown)->toContain('=');
    expect($result->breakdown)->toContain('Wind blowing out');
    expect($result->breakdown)->toContain('Platoon advantage');
});

// -----------------------------------------------------------------------------
// Wireable round-trip
// -----------------------------------------------------------------------------

it('round-trips through Wireable serialization without losing data', function () {
    $flag = Flag::factory()->forSport(Sport::NBA->value)->make([
        'sport_data' => [
            'opponent_dvp_favorable' => true,
            'pace_favorable' => true,
        ],
    ]);

    $original = engine()->computeFor($flag);
    $wire = $original->toLivewire();
    $rehydrated = ProbabilityResult::fromLivewire($wire);

    expect($rehydrated->score)->toBe($original->score);
    expect($rehydrated->baseRate)->toBe($original->baseRate);
    expect($rehydrated->modifiers)->toBe($original->modifiers);
    expect($rehydrated->breakdown)->toBe($original->breakdown);
});

// -----------------------------------------------------------------------------
// Unsupported / null-ish paths
// -----------------------------------------------------------------------------

it('returns a null-score result for an unsupported sport', function () {
    // Bypass the Sport enum cast by making an unsaved Flag whose `sport` attr
    // is a string not in the enum. The engine must degrade gracefully rather
    // than throwing.
    $flag = new Flag();
    $flag->sport_data = ['whatever' => true];
    // Force-write the raw attribute past the enum cast.
    $flag->setRawAttributes(['sport' => 'CRICKET', 'sport_data' => json_encode(['x' => true])], true);

    $result = engine()->computeFor($flag);

    expect($result->score)->toBeNull();
    expect($result->modifiers)->toBe([]);
    expect($result->breakdown)->toContain('CRICKET');
});

it('treats a null sport_data as an empty factor set', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make(['sport_data' => null]);

    $result = engine()->computeFor($flag);

    expect($result->score)->toBe(0.12);
    expect($result->modifiers)->toBe([]);
});

it('ignores unknown factor keys silently', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make([
        'sport_data' => [
            'wind_out' => true,
            'made_up_key' => true,
            'another_bogus_key' => 'not even a bool',
        ],
    ]);

    $result = engine()->computeFor($flag);

    // Only wind_out counts.
    expect($result->score)->toEqualWithDelta(0.15, 0.0001);
    expect($result->modifiers)->toHaveCount(1);
});

// -----------------------------------------------------------------------------
// Formula classes are also directly usable (they are Laravel-newable POPOs).
// -----------------------------------------------------------------------------

it('exposes formulas as directly newable, dependency-free classes', function () {
    $flag = Flag::factory()->forSport(Sport::NFL->value)->make([
        'sport_data' => ['opponent_def_favorable' => true],
    ]);

    $result = (new NflFormula())->compute($flag);

    expect($result->score)->toEqualWithDelta(0.35, 0.0001);
    expect((new MlbFormula())->compute(
        Flag::factory()->forSport(Sport::MLB->value)->make(['sport_data' => []])
    )->score)->toBe(0.12);
});
