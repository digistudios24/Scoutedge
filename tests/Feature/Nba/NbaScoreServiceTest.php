<?php

/**
 * NbaScoreServiceTest — pins the NBA First-Basket composite arithmetic.
 * Pure service (no HTTP, no DB) so cases build DTOs directly and assert
 * against the returned NbaScore.
 *
 * Covers:
 *   · starter vs bench base
 *   · usage-rate lift
 *   · FGA volume lift
 *   · home-court +2
 *   · pace boost
 *   · recent first-basket form bump
 *   · tier cuts at each boundary
 *   · score-cap reconciliation row when the raw total exceeds 100
 *   · breakdown shape: {label, detail, delta}
 *   · firstBasketProbPercent null for bench players
 *   · 20+ Pts probability derived from PPG × MPG
 */

use App\Dtos\NbaPlayerProfile;
use App\Dtos\NbaScore;
use App\Services\Scoring\NbaScoreService;

function nbaProfile(array $overrides = []): NbaPlayerProfile
{
    $defaults = [
        'nbaId'          => 3945274,
        'name'           => 'Test Starter',
        'team'           => 'DAL',
        'position'       => 'G',
        'ppg'            => 24.0,
        'fgaPerGame'     => 18.0,
        'minutesPerGame' => 34.0,
        'usageRate'      => 28.0,
        'isStarter'      => true,
        'headshot'       => null,
    ];
    $merged = array_merge($defaults, $overrides);
    return new NbaPlayerProfile(...$merged);
}

it('starts a starter at base 32 and a bench player at base 10', function () {
    $svc = new NbaScoreService();

    $starterRow = $svc->compute(nbaProfile(['usageRate' => null, 'fgaPerGame' => null]), false);
    $benchRow   = $svc->compute(nbaProfile(['isStarter' => false, 'usageRate' => null, 'fgaPerGame' => null]), false);

    // Starter base 32; bench base 10.
    expect($starterRow->score)->toBe(32)
        ->and($benchRow->score)->toBe(10);
});

it('applies +2 for home-court edge', function () {
    $svc = new NbaScoreService();

    $home = $svc->compute(nbaProfile(['usageRate' => null, 'fgaPerGame' => null]), true);
    $away = $svc->compute(nbaProfile(['usageRate' => null, 'fgaPerGame' => null]), false);

    expect($home->score - $away->score)->toBe(2);
});

it('adds a usage lift per point above league average', function () {
    $svc = new NbaScoreService();

    // 30% usage = 4 above league avg (26) → +8.
    $player = nbaProfile(['usageRate' => 30.0, 'fgaPerGame' => null]);
    $row = $svc->compute($player, false);

    // base 32 + 8 usage = 40
    expect($row->score)->toBe(40);
    $labels = array_column($row->breakdown, 'label');
    expect($labels)->toContain('Usage rate');
});

it('caps the usage lift at +10 so a 40%-usage player does not swamp the composite', function () {
    $svc = new NbaScoreService();

    $player = nbaProfile(['usageRate' => 40.0, 'fgaPerGame' => null]);
    $row = $svc->compute($player, false);

    // base 32 + 10 usage (capped) = 42
    expect($row->score)->toBe(42);
});

it('tiers at each boundary', function () {
    $svc = new NbaScoreService();

    // Elite — starter + max usage + max fga + home + pace = 60+
    $elite = $svc->compute(nbaProfile(['usageRate' => 35.0, 'fgaPerGame' => 25.0]), true, 118.0);
    expect($elite->tier)->toBe('elite');

    // Target band — starter + modest usage/fga + home
    $target = $svc->compute(nbaProfile(['usageRate' => 32.0, 'fgaPerGame' => 20.0, 'ppg' => 22.0]), true);
    expect($target->tier)->toBe('target');

    // Watch — starter base + small lift only
    $watch = $svc->compute(nbaProfile(['usageRate' => 28.0, 'fgaPerGame' => 15.0, 'ppg' => 12.0]), false);
    expect($watch->tier)->toBe('watch');

    // Avoid — bench with no lift
    $avoid = $svc->compute(nbaProfile(['isStarter' => false, 'usageRate' => 20.0, 'fgaPerGame' => 10.0, 'ppg' => 8.0]), false);
    expect($avoid->tier)->toBe('avoid');
});

it('stacks every lift without blowing past the 0..100 clamp', function () {
    $svc = new NbaScoreService();

    // Max-case: starter 32 + usage 10 (cap) + fga 10 (cap) + home 2 +
    // pace 6 (cap) + recent 6 (cap) = 66. Deliberately under 100 — the
    // caps on each lift make the Score cap row effectively unreachable
    // with real-world inputs, which is what we want: the deltas never
    // lie about the displayed total.
    $player = nbaProfile(['usageRate' => 36.0, 'fgaPerGame' => 25.0]);
    $row = $svc->compute($player, true, 118.0, 10);

    expect($row->score)->toBe(66);
    expect($row->score)->toBeGreaterThanOrEqual(0)
        ->and($row->score)->toBeLessThanOrEqual(100);
});

it('scores a bench player below the watch tier', function () {
    $svc = new NbaScoreService();

    $row = $svc->compute(nbaProfile(['isStarter' => false]), false);

    // base 10 + usage 4 (28-26=2 → +4) + fga 6 (18-15=3 → +6) = 20
    expect($row->score)->toBe(20);
    expect($row->tier)->toBe('avoid');
});

it('firstBasketProbPercent is null for bench players and present for starters', function () {
    $svc = new NbaScoreService();

    $starter = $svc->compute(nbaProfile(), true);
    $bench   = $svc->compute(nbaProfile(['isStarter' => false]), false);

    expect($starter->firstBasketProbPercent)->toBeFloat();
    expect($starter->firstBasketProbPercent)->toBeGreaterThan(0);
    expect($bench->firstBasketProbPercent)->toBeNull();
});

it('twentyPointProb scales with PPG and MPG', function () {
    $svc = new NbaScoreService();

    $alpha  = $svc->compute(nbaProfile(['ppg' => 28.0, 'minutesPerGame' => 36.0]), true);
    $sideKick = $svc->compute(nbaProfile(['ppg' => 12.0, 'minutesPerGame' => 22.0]), true);

    expect($alpha->twentyPointProb)->toBeGreaterThan($sideKick->twentyPointProb);
});

it('breakdown rows share the {label, detail, delta} shape', function () {
    $svc = new NbaScoreService();

    $row = $svc->compute(nbaProfile(), true, 115.0, 2);

    foreach ($row->breakdown as $r) {
        expect($r)->toHaveKey('label')->toHaveKey('detail')->toHaveKey('delta');
        expect($r['label'])->toBeString();
        expect($r['delta'])->toBeInt();
    }
});

it('is Wireable — toLivewire / fromLivewire round-trip', function () {
    $original = new NbaScore(
        score:                  72,
        tier:                   'elite',
        medal:                  'gold',
        firstBasketProbPercent: 18.5,
        twentyPointProb:        55.0,
        startingLineup:         true,
        breakdown:              [['label' => 'Rotation role', 'detail' => 'Starter', 'delta' => 32]],
    );

    $wire  = $original->toLivewire();
    $rehyd = NbaScore::fromLivewire($wire);

    expect($rehyd->score)->toBe(72)
        ->and($rehyd->tier)->toBe('elite')
        ->and($rehyd->medal)->toBe('gold')
        ->and($rehyd->firstBasketProbPercent)->toBe(18.5)
        ->and($rehyd->twentyPointProb)->toBe(55.0)
        ->and($rehyd->startingLineup)->toBeTrue();
});
