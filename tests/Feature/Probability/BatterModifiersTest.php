<?php

use App\Dtos\BatterProfile;
use App\Dtos\ProbabilityResult;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\Probability\MlbFormula;
use App\Services\Probability\ProbabilityEngine;

/**
 * BatterModifiersTest — focused unit tests for the batter-level modifiers
 * MlbFormula appends when a BatterProfile is passed (BR-019 addendum).
 *
 * These tests pin the exact percentage-point lifts documented in the spec.
 * If a tuning pass changes a value, the founder updates BOTH the formula
 * and the assertion here in the same commit — never one without the other.
 *
 * All flags are neutral (empty sport_data) so the base rate is 0.12 and
 * every modifier's delta is visible arithmetically in the final score.
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
});

/** Build a neutral MLB flag whose only signal comes from the BatterProfile. */
function neutralMlbFlag(array $sportData = []): Flag
{
    return Flag::factory()->forSport(Sport::MLB->value)->make([
        'sport_data' => $sportData,
    ]);
}

function batter(array $overrides = []): BatterProfile
{
    return new BatterProfile(
        mlbId: (int)   ($overrides['mlbId']      ?? 100),
        name:  (string)($overrides['name']       ?? 'Test Hitter'),
        bats:  (string)($overrides['bats']       ?? 'R'),
        slg:            $overrides['slg']        ?? null,
        iso:            $overrides['iso']        ?? null,
        lineupSpot:     $overrides['lineupSpot'] ?? null,
        powerTier: (string)($overrides['powerTier'] ?? 'unknown'),
    );
}

// -----------------------------------------------------------------------------
// 1. Power-tier lifts
// -----------------------------------------------------------------------------

dataset('powerTierCases', [
    // [powerTier, expected delta pp, label fragment or null when no row]
    'elite'   => ['elite',   0.08, 'Elite power (ISO ≥ .250)'],
    'plus'    => ['plus',    0.05, 'Plus power (ISO .200-.249)'],
    'average' => ['average', 0.02, 'Average power (ISO .150-.199)'],
    'below'   => ['below',   0.00, null],   // spec: below is 0pp, no row
    'unknown' => ['unknown', 0.00, null],   // spec: unknown is 0pp, no row
]);

it('maps each power tier to the documented delta', function (string $tier, float $expected, ?string $label) {
    $flag = neutralMlbFlag();
    $result = (new MlbFormula())->compute($flag, batter(['powerTier' => $tier]));

    $delta = $result->score - 0.12; // baseRate
    expect($delta)->toEqualWithDelta($expected, 0.0001);

    if ($label === null) {
        // Zero-delta modifiers must NOT clutter the breakdown.
        expect($result->modifiers)->toBe([]);
    } else {
        expect(array_column($result->modifiers, 'label'))->toContain($label);
    }
})->with('powerTierCases');

// -----------------------------------------------------------------------------
// 2. Handedness matchup — full L/R/S x L/R matrix
// -----------------------------------------------------------------------------

dataset('handednessCases', [
    // [bats, pitcherHand, expected delta pp, label fragment or null]
    'L vs R (platoon)'   => ['L', 'R', 0.03, 'Handedness edge (L vs R)'],
    'R vs L (platoon)'   => ['R', 'L', 0.03, 'Handedness edge (R vs L)'],
    'R vs R (same)'      => ['R', 'R', 0.00, null],
    'L vs L (same)'      => ['L', 'L', 0.00, null],
    'S vs R (switch)'    => ['S', 'R', 0.02, 'Switch-hitter platoon edge'],
    'S vs L (switch)'    => ['S', 'L', 0.02, 'Switch-hitter platoon edge'],
]);

it('applies the correct handedness matchup delta', function (string $bats, string $pitcher, float $expected, ?string $label) {
    // pitcher_hand lives in sport_data — the formula reads it from there.
    $flag = neutralMlbFlag(['pitcher_hand' => $pitcher]);
    $result = (new MlbFormula())->compute($flag, batter(['bats' => $bats]));

    $delta = $result->score - 0.12;
    expect($delta)->toEqualWithDelta($expected, 0.0001);

    if ($label !== null) {
        expect(array_column($result->modifiers, 'label'))->toContain($label);
    } else {
        // Same-handed matchups add nothing and emit no row.
        expect($result->modifiers)->toBe([]);
    }
})->with('handednessCases');

it('degrades to 0 when the pitcher hand is not stored in sport_data', function () {
    // No pitcher_hand key at all → handedness modifier must NOT apply,
    // even for what would otherwise be an L-vs-R platoon.
    $flag = neutralMlbFlag();
    $result = (new MlbFormula())->compute($flag, batter(['bats' => 'L']));

    expect($result->score)->toBe(0.12);
    expect($result->modifiers)->toBe([]);
});

it('ignores garbage pitcher_hand values instead of crashing', function () {
    $flag = neutralMlbFlag(['pitcher_hand' => 'switch']); // not L/R
    $result = (new MlbFormula())->compute($flag, batter(['bats' => 'L']));

    expect($result->score)->toBe(0.12);
    expect($result->modifiers)->toBe([]);
});

// -----------------------------------------------------------------------------
// 3. Lineup spot bands
// -----------------------------------------------------------------------------

dataset('lineupCases', [
    // [spot, expected delta pp, label or null]
    'spot 1' => [1, 0.02, 'Top-of-order (spot 1-4)'],
    'spot 4' => [4, 0.02, 'Top-of-order (spot 1-4)'],
    'spot 5' => [5, 0.00, null],
    'spot 6' => [6, 0.00, null],
    'spot 7' => [7, -0.02, 'Bottom-of-order (spot 7-9)'],
    'spot 9' => [9, -0.02, 'Bottom-of-order (spot 7-9)'],
]);

it('applies the correct lineup-spot delta', function (int $spot, float $expected, ?string $label) {
    $flag = neutralMlbFlag();
    $result = (new MlbFormula())->compute($flag, batter(['lineupSpot' => $spot]));

    $delta = $result->score - 0.12;
    expect($delta)->toEqualWithDelta($expected, 0.0001);

    if ($label === null) {
        expect($result->modifiers)->toBe([]);
    } else {
        expect(array_column($result->modifiers, 'label'))->toContain($label);
    }
})->with('lineupCases');

it('treats a null lineup spot as no data (no row)', function () {
    $flag = neutralMlbFlag();
    $result = (new MlbFormula())->compute($flag, batter(['lineupSpot' => null]));

    expect($result->score)->toBe(0.12);
    expect($result->modifiers)->toBe([]);
});

// -----------------------------------------------------------------------------
// 4. Everything null — batter present but every signal is empty
// -----------------------------------------------------------------------------

it('emits zero batter rows when every batter signal is null/unknown', function () {
    $flag = neutralMlbFlag();
    $result = (new MlbFormula())->compute($flag, batter([
        'bats'       => 'R',        // no pitcher_hand → no matchup
        'powerTier'  => 'unknown',  // spec: 0
        'lineupSpot' => null,       // spec: 0
    ]));

    expect($result->score)->toBe(0.12);
    expect($result->modifiers)->toBe([]);
});

// -----------------------------------------------------------------------------
// 5. Cap logic — maxed-out modifiers cannot exceed the MLB 0.70 cap
// -----------------------------------------------------------------------------

it('caps the final score at 0.70 even with every batter and game modifier maxed', function () {
    // Every game-level factor toggled true. Uncapped baseline sum = 0.31.
    $flag = neutralMlbFlag(array_merge(
        array_fill_keys([
            'platoon_advantage',
            'pitcher_fb_rate_favorable',
            'pitcher_hr9_favorable',
            'bullpen_favorable',
            'park_hr_factor_favorable',
            'wind_out',
            'temperature_favorable',
            'matchup_notes_favorable',
        ], true),
        ['pitcher_hand' => 'R'], // enable platoon lift for the L batter
    ));

    // Batter: elite (+0.08) + L vs R (+0.03) + top-of-order (+0.02) = +0.13
    // Uncapped total: 0.31 + 0.13 = 0.44 — still below cap in current tuning.
    // Bump to demonstrate the cap by using a formula whose factor sum blows
    // past 0.70; we assert directly against the real formula with an
    // anonymous subclass that inflates lifts, mirroring the NBA-cap test.
    $formula = new class extends MlbFormula {
        protected function factorMap(): array
        {
            // 8 factors x 0.10pp = 0.80pp on top of the 0.12 base. Add batter
            // 0.13pp on top of that → 1.05, must clamp to 0.70.
            return array_map(
                fn ($row) => ['label' => $row['label'], 'delta' => 0.10, 'rationale' => $row['rationale']],
                parent::factorMap(),
            );
        }
    };

    $result = $formula->compute($flag, batter([
        'bats'       => 'L',
        'powerTier'  => 'elite',
        'lineupSpot' => 1,
    ]));

    expect($result->score)->toBe(0.70);
    expect($result->breakdown)->toContain('capped at 70%');
});

it('still caps at 0.70 with only batter modifiers if they overshoot on their own', function () {
    // Prove the cap applies AFTER batter modifiers by feeding the base plus
    // a synthetic modifier map that alone breaches the cap.
    $formula = new class extends MlbFormula {
        protected function factorMap(): array
        {
            return [
                'x' => ['label' => 'x', 'delta' => 0.55, 'rationale' => 't'], // 0.12 + 0.55 = 0.67
                'y' => ['label' => 'y', 'delta' => 0.05, 'rationale' => 't'], // 0.72 — over cap
            ];
        }
    };
    $flag = neutralMlbFlag(['x' => true, 'y' => true, 'pitcher_hand' => 'R']);

    // Batter adds +0.13 more; final uncapped 0.85, cap 0.70.
    $result = $formula->compute($flag, batter([
        'bats' => 'L', 'powerTier' => 'elite', 'lineupSpot' => 1,
    ]));

    expect($result->score)->toBe(0.70);
});

// -----------------------------------------------------------------------------
// 6. ProbabilityEngine::computeForWithBatter integration
// -----------------------------------------------------------------------------

it('ProbabilityEngine::computeForWithBatter dispatches MLB through the batter-aware formula', function () {
    $engine = app(ProbabilityEngine::class);
    $flag = neutralMlbFlag(['pitcher_hand' => 'R']);

    $result = $engine->computeForWithBatter($flag, batter([
        'bats' => 'L', 'powerTier' => 'plus',
    ]));

    // 0.12 base + 0.05 plus power + 0.03 L-vs-R = 0.20
    expect($result)->toBeInstanceOf(ProbabilityResult::class);
    expect($result->score)->toEqualWithDelta(0.20, 0.0001);
    expect($result->modifiers)->toHaveCount(2);
});

it('ProbabilityEngine::computeForWithBatter ignores the batter for NBA and NFL flags', function () {
    $engine = app(ProbabilityEngine::class);

    $nba = $engine->computeForWithBatter(
        Flag::factory()->forSport(Sport::NBA->value)->make(['sport_data' => ['pace_favorable' => true]]),
        batter(['powerTier' => 'elite']), // must NOT apply
    );
    $nfl = $engine->computeForWithBatter(
        Flag::factory()->forSport(Sport::NFL->value)->make(['sport_data' => ['snap_trend_favorable' => true]]),
        batter(['powerTier' => 'elite']),
    );

    // NBA: 0.35 + 0.04 = 0.39. NFL: 0.30 + 0.04 = 0.34. No batter lift.
    expect($nba->score)->toEqualWithDelta(0.39, 0.0001);
    expect($nfl->score)->toEqualWithDelta(0.34, 0.0001);
});

it('ProbabilityEngine::computeFor is unchanged — no batter modifiers ever appear on that path', function () {
    $engine = app(ProbabilityEngine::class);
    $flag = neutralMlbFlag(['pitcher_hand' => 'R']);

    // If we called computeFor (legacy), no batter data should slip in.
    $result = $engine->computeFor($flag);

    expect($result->score)->toBe(0.12);
    expect($result->modifiers)->toBe([]);
});
