<?php

/**
 * HrScoreServiceTest — pins the propalytics-style composite HR score
 * arithmetic. HrScoreService is pure (no HTTP, no DB), so every case here
 * builds DTOs directly and asserts against the returned HrScore.
 *
 * Covers:
 *   · base score = round(probability * 100), tier bucketing
 *   · recent-form lifts at each threshold (0, 1, 2, 3+), null-signal no-op
 *   · split lifts at each threshold (hot / good / bad / neutral),
 *     wrong-hand collapse to null
 *   · cap at 100 and floor at 0
 *   · pitcher tag classification for every branch
 *   · service ALWAYS returns medal=null (ranking artefact assigned by caller)
 *   · breakdown row shape (label + delta), lifts only appended when nonzero
 */

use App\Dtos\BatterSplits;
use App\Dtos\HrScore;
use App\Dtos\ProbabilityResult;
use App\Dtos\RecentForm;
use App\Services\Scoring\HrScoreService;

function makeProbability(float $score): ProbabilityResult
{
    return new ProbabilityResult(
        score: $score,
        baseRate: 0.10,
        modifiers: [],
        breakdown: '',
    );
}

// -----------------------------------------------------------------------------
// base score + tier
// -----------------------------------------------------------------------------

it('scales the probability score to 0..100 and buckets the tier', function (
    float $probability,
    int $expectedScore,
    string $expectedTier,
) {
    $svc = new HrScoreService();

    $hr = $svc->compute(
        makeProbability($probability),
        recentForm: null,
        splits: null,
        pitcherHrPer9: null,
        pitcherHand: 'U',
        batterHand: 'R',
    );

    expect($hr)->toBeInstanceOf(HrScore::class)
        ->and($hr->score)->toBe($expectedScore)
        ->and($hr->tier)->toBe($expectedTier);
})->with([
    'elite'  => [0.90, 90, 'elite'],
    'target' => [0.75, 75, 'target'],
    'watch'  => [0.60, 60, 'watch'],
    'avoid'  => [0.30, 30, 'avoid'],
    'edge-elite'  => [0.85, 85, 'elite'],
    'edge-target' => [0.70, 70, 'target'],
    'edge-watch'  => [0.50, 50, 'watch'],
]);

it('treats a null probability score as zero', function () {
    $svc = new HrScoreService();
    $prob = new ProbabilityResult(score: null, baseRate: 0.10, modifiers: [], breakdown: '');

    $hr = $svc->compute($prob, null, null, null, 'U', 'R');

    expect($hr->score)->toBe(0)
        ->and($hr->tier)->toBe('avoid');
});

// -----------------------------------------------------------------------------
// recent-form modifier
// -----------------------------------------------------------------------------

it('applies the recent-form modifier at each HR threshold', function (
    int $hrCount,
    int $expectedDelta,
) {
    $svc = new HrScoreService();
    $recent = new RecentForm(hrCount: $hrCount, gamesCounted: 10);

    $hr = $svc->compute(makeProbability(0.50), $recent, null, null, 'U', 'R');

    expect($hr->score)->toBe(50 + $expectedDelta)
        ->and($hr->recentHr)->toBe($hrCount);
})->with([
    'zero HR'  => [0, 0],
    'one HR'   => [1, 1],
    'two HR'   => [2, 3],
    'three HR' => [3, 5],
    'four HR — treated same as 3+' => [4, 5],
]);

it('leaves the score untouched when recent form is null (no signal)', function () {
    $svc = new HrScoreService();
    $hr = $svc->compute(makeProbability(0.50), null, null, null, 'U', 'R');

    expect($hr->score)->toBe(50)
        ->and($hr->recentHr)->toBeNull();
});

it('does not append a recent-form breakdown row when the delta is zero', function () {
    $svc = new HrScoreService();
    $recent = new RecentForm(hrCount: 0, gamesCounted: 10);

    $hr = $svc->compute(makeProbability(0.50), $recent, null, null, 'U', 'R');

    $labels = array_column($hr->breakdown, 'label');
    foreach ($labels as $label) {
        expect(str_contains($label, 'Recent form'))->toBeFalse();
    }
});

// -----------------------------------------------------------------------------
// split modifier
// -----------------------------------------------------------------------------

it('applies the split modifier at each OPS threshold', function (
    float $opsVsRhp,
    int $expectedDelta,
) {
    $svc = new HrScoreService();
    $splits = new BatterSplits(opsVsRhp: $opsVsRhp);

    $hr = $svc->compute(makeProbability(0.60), null, $splits, null, 'R', 'L');

    expect($hr->score)->toBe(60 + $expectedDelta)
        ->and($hr->splitOps)->toBe($opsVsRhp);
})->with([
    'hot'      => [0.950, 5],
    'good'     => [0.850, 3],
    'neutral'  => [0.750, 0],
    'bad'      => [0.550, -3],
    'edge-hot' => [0.900, 5],
    'edge-good'=> [0.800, 3],
    'edge-bad' => [0.600, -3],
]);

it('picks the split matching the opposing pitcher hand', function () {
    $svc = new HrScoreService();
    // vs LHP: hot (.950). vs RHP: bad (.550).
    $splits = new BatterSplits(opsVsLhp: 0.950, opsVsRhp: 0.550);

    $vsL = $svc->compute(makeProbability(0.60), null, $splits, null, 'L', 'R');
    $vsR = $svc->compute(makeProbability(0.60), null, $splits, null, 'R', 'L');

    expect($vsL->score)->toBe(65)   // 60 + 5
        ->and($vsL->splitOps)->toBe(0.950)
        ->and($vsR->score)->toBe(57) // 60 - 3
        ->and($vsR->splitOps)->toBe(0.550);
});

it('collapses to no split signal when the pitcher hand is unknown', function () {
    $svc = new HrScoreService();
    $splits = new BatterSplits(opsVsLhp: 0.950, opsVsRhp: 0.950);

    $hr = $svc->compute(makeProbability(0.60), null, $splits, null, 'U', 'R');

    expect($hr->score)->toBe(60)
        ->and($hr->splitOps)->toBeNull();
});

it('collapses to no split signal when the matching split is null', function () {
    $svc = new HrScoreService();
    // vs LHP known, vs RHP null. Facing RHP → no lift.
    $splits = new BatterSplits(opsVsLhp: 0.950, opsVsRhp: null);

    $hr = $svc->compute(makeProbability(0.60), null, $splits, null, 'R', 'L');

    expect($hr->score)->toBe(60)
        ->and($hr->splitOps)->toBeNull();
});

// -----------------------------------------------------------------------------
// cap + floor
// -----------------------------------------------------------------------------

it('caps the final score at 100 even when all modifiers pile on', function () {
    $svc = new HrScoreService();
    $recent = new RecentForm(hrCount: 5, gamesCounted: 10);    // +5
    $splits = new BatterSplits(opsVsRhp: 1.100);               // +5

    // Base 98 + 5 + 5 = 108 → clamp to 100.
    $hr = $svc->compute(makeProbability(0.98), $recent, $splits, null, 'R', 'L');

    expect($hr->score)->toBe(100)
        ->and($hr->tier)->toBe('elite');
});

it('floors the final score at 0 even when the split penalty pushes below zero', function () {
    $svc = new HrScoreService();
    $splits = new BatterSplits(opsVsRhp: 0.400); // -3

    // Base 1 - 3 = -2 → clamp to 0.
    $hr = $svc->compute(makeProbability(0.01), null, $splits, null, 'R', 'L');

    expect($hr->score)->toBe(0)
        ->and($hr->tier)->toBe('avoid');
});

// -----------------------------------------------------------------------------
// pitcher tag
// -----------------------------------------------------------------------------

it('classifies the pitcher tag by HR/9 for each documented branch', function (
    ?float $hrPer9,
    string $expectedTag,
) {
    $svc = new HrScoreService();
    $hr = $svc->compute(makeProbability(0.50), null, null, $hrPer9, 'U', 'R');

    expect($hr->pitcherTag)->toBe($expectedTag);
})->with([
    'attack'   => [1.60, 'ATTACK'],
    'target'   => [1.20, 'TARGET'],
    'neutral'  => [0.90, 'NEUTRAL'],
    'avoid'    => [0.60, 'AVOID'],
    'null → neutral' => [null, 'NEUTRAL'],
    'edge-attack'  => [1.50, 'ATTACK'],
    'edge-target'  => [1.00, 'TARGET'],
    'edge-avoid'   => [0.74, 'AVOID'],
]);

// -----------------------------------------------------------------------------
// medal contract
// -----------------------------------------------------------------------------

it('never assigns a medal — that is a ranking artefact the caller stamps on', function () {
    $svc = new HrScoreService();
    $recent = new RecentForm(hrCount: 5, gamesCounted: 10);
    $splits = new BatterSplits(opsVsRhp: 0.950);

    $hr = $svc->compute(makeProbability(0.99), $recent, $splits, 2.0, 'R', 'L');

    expect($hr->medal)->toBeNull();
});

it('withMedal() rebuilds the DTO with the medal populated', function () {
    $hr = new HrScore(score: 95, tier: 'elite');
    $gold = $hr->withMedal('gold');

    expect($gold)->not->toBe($hr)
        ->and($gold->medal)->toBe('gold')
        ->and($gold->score)->toBe(95)
        ->and($gold->tier)->toBe('elite');
});

// -----------------------------------------------------------------------------
// breakdown shape
// -----------------------------------------------------------------------------

it('always includes the base probability row in the breakdown', function () {
    $svc = new HrScoreService();
    $hr = $svc->compute(makeProbability(0.50), null, null, null, 'U', 'R');

    expect($hr->breakdown)->not->toBeEmpty();
    $first = $hr->breakdown[0];
    expect($first['label'])->toBe('Base probability')
        ->and($first['delta'])->toBe(50.0);
});

it('appends a breakdown row per applied lift (recent form + split)', function () {
    $svc = new HrScoreService();
    $recent = new RecentForm(hrCount: 3, gamesCounted: 10); // +5
    $splits = new BatterSplits(opsVsRhp: 0.950);            // +5

    $hr = $svc->compute(makeProbability(0.50), $recent, $splits, null, 'R', 'L');

    $labels = array_column($hr->breakdown, 'label');
    expect($labels)->toContain('Base probability');
    expect(collect($labels)->contains(fn ($l) => str_contains($l, 'Recent form')))->toBeTrue();
    expect(collect($labels)->contains(fn ($l) => str_contains($l, 'Split OPS')))->toBeTrue();

    // All rows share the {label, delta} shape.
    foreach ($hr->breakdown as $row) {
        expect($row)->toHaveKey('label')->toHaveKey('delta');
        expect($row['label'])->toBeString();
        expect($row['delta'])->toBeFloat();
    }
});
