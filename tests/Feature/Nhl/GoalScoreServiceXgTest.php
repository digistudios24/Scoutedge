<?php

/**
 * GoalScoreServiceXgTest — pins the NHL expected-goals nudge in the
 * anytime-goal composite score.
 *
 * Shot-quality signal from Rudebets' xG surface:
 *   · xG/game >= 0.60  → +4 to score, "Expected goals" breakdown line
 *   · xG/game <= 0.20  → -3 to score
 *   · null (upstream didn't ship xG for this season/player) → no delta
 *     and no breakdown line
 *
 * GoalScoreService is pure (no HTTP, no DB) so every case here builds
 * DTOs directly and asserts against the returned GoalScore.
 */

use App\Dtos\SkaterProfile;
use App\Services\Scoring\GoalScoreService;

function xgSkater(?float $xg, ?float $xgPerShot = null, ?int $sample = 10): SkaterProfile
{
    return new SkaterProfile(
        nhlId:         8478402,
        name:          'Connor McDavid',
        team:          'EDM',
        position:      'C',
        goalsPerGame:  0.30,
        shotsPerGame:  3.2,
        ppTime:        150.0,
        gamesPlayed:   20,
        headshot:      null,
        xgPerGame:     $xg,
        xgPerShot:     $xgPerShot,
        xgSampleGames: $sample,
    );
}

function hasBreakdown(array $breakdown, string $label): bool
{
    foreach ($breakdown as $row) {
        if (($row['label'] ?? null) === $label) {
            return true;
        }
    }
    return false;
}

function breakdownDelta(array $breakdown, string $label): ?int
{
    foreach ($breakdown as $row) {
        if (($row['label'] ?? null) === $label) {
            return (int) ($row['delta'] ?? 0);
        }
    }
    return null;
}

// -----------------------------------------------------------------------------
// positive nudge
// -----------------------------------------------------------------------------

it('adds +4 when xG per game clears the shot-quality threshold', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(xgSkater(null), null, null, false, null);
    $elite    = $svc->compute(xgSkater(0.65), null, null, false, null);

    expect($elite->score - $baseline->score)->toBe(4)
        ->and(breakdownDelta($elite->breakdown, 'Expected goals'))->toBe(4);
});

it('still adds +4 right at the 0.60 boundary', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(xgSkater(null), null, null, false, null);
    $onEdge   = $svc->compute(xgSkater(0.60), null, null, false, null);

    expect($onEdge->score - $baseline->score)->toBe(4);
});

// -----------------------------------------------------------------------------
// negative nudge
// -----------------------------------------------------------------------------

it('subtracts 3 when xG per game is low-danger volume', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(xgSkater(null), null, null, false, null);
    $weak     = $svc->compute(xgSkater(0.15), null, null, false, null);

    expect($weak->score - $baseline->score)->toBe(-3)
        ->and(breakdownDelta($weak->breakdown, 'Expected goals'))->toBe(-3);
});

// -----------------------------------------------------------------------------
// no-op
// -----------------------------------------------------------------------------

it('leaves the score untouched when xG per game sits in the neutral band', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(xgSkater(null), null, null, false, null);
    $neutral  = $svc->compute(xgSkater(0.35), null, null, false, null);

    expect($neutral->score)->toBe($baseline->score)
        ->and(hasBreakdown($neutral->breakdown, 'Expected goals'))->toBeFalse();
});

it('skips the xG nudge entirely when the field is null', function () {
    $svc = new GoalScoreService();

    $out = $svc->compute(xgSkater(null), null, null, false, null);

    expect(hasBreakdown($out->breakdown, 'Expected goals'))->toBeFalse();
});
