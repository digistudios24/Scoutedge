<?php

/**
 * EdgeComputationService — pin the edge + Kelly math on known inputs.
 *
 * These are the formulas the whole /edges page is built on; if they drift
 * silently every row's edge display drifts with them. Each test picks a
 * score + book price combination the owner has reasoned about by hand so
 * a regression in MoneylineMath or the Kelly formula shows up here first.
 */

use App\Services\Edge\EdgeComputationService;
use App\Support\MoneylineMath;

function edgeSvc(): EdgeComputationService
{
    return app(EdgeComputationService::class);
}

/**
 * Minimal slate row shaped like TodaySlateService's output. The scoring
 * payload key varies per sport (hrScore / tdScore / goalScore / nbaScore).
 *
 * @param  array<string, mixed>  $extras
 * @return array<string, mixed>
 */
function fakeMlbPick(int $score, string $tier = 'target', array $extras = []): array
{
    return array_merge([
        'name'     => 'Test Hitter',
        'mlb_id'   => 621043,
        'team'     => 'NYY',
        'position' => 'DH',
        'hrScore'  => [
            'score' => $score,
            'tier'  => $tier,
            'medal' => null,
        ],
    ], $extras);
}

it('computes model probability + fair american odds from the sport-specific curve', function () {
    $row = edgeSvc()->compute('MLB', fakeMlbPick(80));

    // MoneylineMath::mlbHrProbability(80) → ~0.164. probabilityToAmerican
    // of ~0.164 → around +510. Pin against MoneylineMath directly so a
    // calibration change ripples here without a hardcoded number drifting.
    $expectedProb = MoneylineMath::mlbHrProbability(80);
    $expectedOdds = MoneylineMath::probabilityToAmericanOdds($expectedProb);

    expect($row->model_probability)->toEqualWithDelta($expectedProb, 1e-6);
    expect($row->model_american_odds)->toBe($expectedOdds);
    expect($row->market)->toBe('Anytime HR');
    expect($row->sport)->toBe('MLB');
});

it('returns a no-line row when no book price is supplied', function () {
    $row = edgeSvc()->compute('MLB', fakeMlbPick(80), null);

    expect($row->hasBookLine())->toBeFalse();
    expect($row->best_book_name)->toBeNull();
    expect($row->best_book_american_odds)->toBeNull();
    expect($row->best_book_implied_probability)->toBeNull();
    expect($row->edge_percentage_points)->toBeNull();
    expect($row->kelly_stake_percent)->toBeNull();
});

it('computes a positive edge when the book pays more than model probability', function () {
    // mlbHrProbability(80) → ~0.164 (16.4%). Book at +600 implies 100/700
    // ≈ 14.29%. Edge should be positive, ~2 pp.
    $row = edgeSvc()->compute('MLB', fakeMlbPick(80), [
        'book'          => 'FanDuel',
        'american_odds' => 600,
    ]);

    expect($row->hasBookLine())->toBeTrue();
    expect($row->best_book_name)->toBe('FanDuel');
    expect($row->best_book_american_odds)->toBe(600);
    expect($row->edge_percentage_points)->not->toBeNull();
    expect($row->edge_percentage_points)->toBeGreaterThan(0.0);
    // Kelly on a positive-edge long shot should produce a real stake
    // percent — quarter-Kelly of a small edge on a 7x payout.
    expect($row->kelly_stake_percent)->not->toBeNull();
    expect($row->kelly_stake_percent)->toBeGreaterThan(0.0);
});

it('computes a negative edge when the book line is tighter than model probability', function () {
    // mlbHrProbability(80) → ~0.164. Book at +200 implies 1/3 → 33.33%. Model
    // under book → edge negative. Kelly collapses to null (no +EV position).
    $row = edgeSvc()->compute('MLB', fakeMlbPick(80), [
        'book'          => 'DraftKings',
        'american_odds' => 200,
    ]);

    expect($row->hasBookLine())->toBeTrue();
    expect($row->edge_percentage_points)->toBeLessThan(0.0);
    expect($row->kelly_stake_percent)->toBeNull();
});

it('caps the displayed Kelly stake at 5 percent of bankroll', function () {
    // Force a huge edge: NFL TD prop at an absurd +900 line (10% implied)
    // with a strong model score. Quarter-Kelly on a huge edge still should
    // never recommend over 5% in the DISPLAY.
    $row = edgeSvc()->compute('NFL', [
        'name'    => 'Big Edge RB',
        'espn_id' => 4567,
        'team'    => 'KC',
        'position'=> 'RB',
        'tdScore' => ['score' => 95, 'tier' => 'elite'],
    ], [
        'book'          => 'BetMGM',
        'american_odds' => 900,
    ]);

    expect($row->kelly_stake_percent)->not->toBeNull();
    expect($row->kelly_stake_percent)->toBeLessThanOrEqual(5.0);
});

it('reads the tier and headshot off the slate row sport-aware', function () {
    // NHL slate rows carry 'headshot' directly on the row.
    $row = edgeSvc()->compute('NHL', [
        'name'      => 'Elite Scorer',
        'nhl_id'    => 8477934,
        'team'      => 'TBL',
        'position'  => 'C',
        'headshot'  => 'https://nhl.example/headshot.jpg',
        'goalScore' => ['score' => 72, 'tier' => 'elite', 'medal' => null],
    ]);

    expect($row->sport)->toBe('NHL');
    expect($row->tier)->toBe('elite');
    expect($row->score)->toBe(72);
    expect($row->headshot)->toBe('https://nhl.example/headshot.jpg');
    expect($row->market)->toBe('Anytime Goal');
});

it('synthesizes an MLB headshot URL from mlb_id when the slate row omits one', function () {
    $row = edgeSvc()->compute('MLB', fakeMlbPick(60));

    expect($row->headshot)->not->toBeNull();
    expect($row->headshot)->toContain('621043');
    expect($row->headshot)->toStartWith('https://');
});

it('maps NBA to the first-basket market and reads nbaScore', function () {
    $row = edgeSvc()->compute('NBA', [
        'name'     => 'Starting PG',
        'nba_id'   => 203999,
        'team'     => 'DEN',
        'position' => 'PG',
        'headshot' => null,
        'nbaScore' => ['score' => 85, 'tier' => 'elite'],
    ]);

    expect($row->market)->toBe('First Basket');
    expect($row->score)->toBe(85);
    expect($row->tier)->toBe('elite');
});

it('rejects malformed book price shapes as if no line was supplied', function () {
    // "N/A" is not a valid American-odds integer — parse fails, row
    // collapses to the no-line shape instead of crashing the slate.
    $row = edgeSvc()->compute('MLB', fakeMlbPick(75), [
        'book'          => 'DraftKings',
        'american_odds' => 'N/A',
    ]);

    expect($row->hasBookLine())->toBeFalse();
    expect($row->edge_percentage_points)->toBeNull();
    expect($row->kelly_stake_percent)->toBeNull();
});

it('preserves the raw slate payload under pick_payload', function () {
    $pick = fakeMlbPick(70, 'target', ['top_modifiers' => ['Platoon edge', 'Launch angle']]);

    $row = edgeSvc()->compute('MLB', $pick);

    expect($row->pick_payload)->toBe($pick);
});
