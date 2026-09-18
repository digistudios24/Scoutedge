<?php

use App\Dtos\BatterProfile;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\Probability\MlbFormula;

/**
 * MlbFormulaTest — narrows the ProbabilityEngine contract onto the MLB
 * formula's new batter-aware entry point (BR-019 addendum).
 *
 * The pitcher/park/weather modifier suite lives in ProbabilityEngineTest.
 * These cases only cover behaviour that arrived with BatterProfile support:
 *   - passing no batter is a strict no-op vs the original compute() path;
 *   - a known powerTier moves the score by the documented amount;
 *   - a batter whose signals are all "unknown" also produces a no-op.
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
});

it('MLB compute without a BatterProfile matches the game-only result exactly (backward compat)', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make([
        'sport_data' => [
            'pitcher_hr9_favorable' => true,   // +0.04
            'wind_out'              => true,   // +0.03
        ],
    ]);

    $before = (new MlbFormula())->compute($flag);
    $after  = (new MlbFormula())->compute($flag, null);

    // Adding the ?BatterProfile parameter must NOT drift any existing score,
    // modifier row, or breakdown string. Every field is byte-for-byte equal.
    expect($after->score)->toBe($before->score);
    expect($after->baseRate)->toBe($before->baseRate);
    expect($after->modifiers)->toBe($before->modifiers);
    expect($after->breakdown)->toBe($before->breakdown);

    // Sanity: 0.12 base + 0.04 + 0.03 = 0.19
    expect($before->score)->toEqualWithDelta(0.19, 0.0001);
    expect($before->modifiers)->toHaveCount(2);
});

it('MLB compute with an elite-power BatterProfile scores 0.08 higher than the null case', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make([
        'sport_data' => [
            'pitcher_hr9_favorable' => true,   // +0.04
        ],
    ]);

    $baseline = (new MlbFormula())->compute($flag, null);
    $elite    = (new MlbFormula())->compute($flag, new BatterProfile(
        mlbId: 605141,
        name: 'Test Slugger',
        bats: 'R',
        powerTier: 'elite',
    ));

    // Elite tier is worth +0.08 and nothing else on this profile applies.
    expect($elite->score - $baseline->score)->toEqualWithDelta(0.08, 0.0001);
    expect($elite->modifiers)->toHaveCount($baseline->modifiers ? count($baseline->modifiers) + 1 : 1);

    // The elite row is present with the exact label the UI expects.
    $labels = array_column($elite->modifiers, 'label');
    expect($labels)->toContain('Elite power (ISO ≥ .250)');

    // And it appears AFTER the game-level row (append order matters).
    $eliteIdx = array_search('Elite power (ISO ≥ .250)', $labels, true);
    $gameIdx  = array_search('HR-prone starter', $labels, true);
    expect($eliteIdx)->toBeGreaterThan($gameIdx);
});

it('BatterProfile with powerTier=unknown produces the same score as passing null', function () {
    $flag = Flag::factory()->forSport(Sport::MLB->value)->make([
        'sport_data' => [
            'park_hr_factor_favorable' => true,   // +0.02
        ],
    ]);

    $withNull    = (new MlbFormula())->compute($flag, null);
    $withUnknown = (new MlbFormula())->compute($flag, new BatterProfile(
        mlbId: 1,
        name: 'Rookie Callup',
        bats: 'R',           // right-handed, no pitcher hand set → 0
        powerTier: 'unknown',
        // no lineupSpot → 0
    ));

    // Every signal on the profile is "no data / no edge"; the result must
    // equal the null case down to the modifier list.
    expect($withUnknown->score)->toBe($withNull->score);
    expect($withUnknown->modifiers)->toBe($withNull->modifiers);
});
