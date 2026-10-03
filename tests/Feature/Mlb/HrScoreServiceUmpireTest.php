<?php

/**
 * HrScoreServiceUmpireTest — pins the ±2 umpire-tendency nudge on the HR
 * composite score. HrScoreService is pure (no HTTP, no DB), so every case
 * builds DTOs directly and asserts against the returned HrScore.
 *
 * Tendency → score delta (pre-clamp so the breakdown sum reconciles with
 * the clamped final total):
 *   · HITTER_FRIENDLY  → +2  ("Umpire tendency (HITTER_FRIENDLY)")
 *   · PITCHER_FRIENDLY → -2  ("Umpire tendency (PITCHER_FRIENDLY)")
 *   · NEUTRAL          →  0  (no delta, NO breakdown row)
 *   · null DTO (flag off / lookup miss) → 0 (no delta, no row)
 *
 * Clamp binds post-nudge: a 99-base + 2 nudge still displays as 100, and
 * the tier bucketing is derived from the clamped score.
 */

use App\Dtos\BatterSplits;
use App\Dtos\HrScore;
use App\Dtos\ProbabilityResult;
use App\Dtos\RecentForm;
use App\Dtos\UmpireProfile;
use App\Services\Scoring\HrScoreService;

function makeProb(float $score): ProbabilityResult
{
    return new ProbabilityResult(
        score: $score,
        baseRate: 0.10,
        modifiers: [],
        breakdown: '',
    );
}

function ump(string $tag): UmpireProfile
{
    return new UmpireProfile(
        name:         'Test Ump',
        mlbId:        1,
        kRate:        0.22,
        bbRate:       0.08,
        babipAllowed: 0.29,
        gamesSample:  50,
        tendencyTag:  $tag,
        sourceLabel:  'fixture · 2026 season',
    );
}

function umpRow(array $breakdown): ?array
{
    foreach ($breakdown as $row) {
        if (str_contains((string) ($row['label'] ?? ''), 'Umpire tendency')) {
            return $row;
        }
    }
    return null;
}

// -----------------------------------------------------------------------------
// nudges
// -----------------------------------------------------------------------------

it('adds +2 for a HITTER_FRIENDLY umpire', function () {
    $svc = new HrScoreService();
    $baseline = $svc->compute(makeProb(0.60), null, null, null, 'U', 'R');
    $hitter   = $svc->compute(makeProb(0.60), null, null, null, 'U', 'R', ump(UmpireProfile::TAG_HITTER_FRIENDLY));

    expect($hitter->score - $baseline->score)->toBe(2);
    $row = umpRow($hitter->breakdown);
    expect($row)->not->toBeNull()
        ->and((float) $row['delta'])->toBe(2.0)
        ->and((string) $row['label'])->toContain('HITTER_FRIENDLY');
});

it('subtracts 2 for a PITCHER_FRIENDLY umpire', function () {
    $svc = new HrScoreService();
    $baseline = $svc->compute(makeProb(0.60), null, null, null, 'U', 'R');
    $pitcher  = $svc->compute(makeProb(0.60), null, null, null, 'U', 'R', ump(UmpireProfile::TAG_PITCHER_FRIENDLY));

    expect($pitcher->score - $baseline->score)->toBe(-2);
    $row = umpRow($pitcher->breakdown);
    expect($row)->not->toBeNull()
        ->and((float) $row['delta'])->toBe(-2.0)
        ->and((string) $row['label'])->toContain('PITCHER_FRIENDLY');
});

it('no-ops on NEUTRAL — no delta, no breakdown row', function () {
    $svc = new HrScoreService();
    $baseline = $svc->compute(makeProb(0.60), null, null, null, 'U', 'R');
    $neutral  = $svc->compute(makeProb(0.60), null, null, null, 'U', 'R', ump(UmpireProfile::TAG_NEUTRAL));

    expect($neutral->score)->toBe($baseline->score)
        ->and(umpRow($neutral->breakdown))->toBeNull();
});

// -----------------------------------------------------------------------------
// null-safe
// -----------------------------------------------------------------------------

it('is null-safe — no umpire DTO means no delta, no breakdown row', function () {
    $svc = new HrScoreService();
    $out = $svc->compute(makeProb(0.60), null, null, null, 'U', 'R', null);

    expect(umpRow($out->breakdown))->toBeNull();
});

// -----------------------------------------------------------------------------
// clamp binds post-nudge
// -----------------------------------------------------------------------------

it('clamps the final score at 100 after the +2 nudge', function () {
    $svc = new HrScoreService();
    $recent = new RecentForm(hrCount: 5, gamesCounted: 10); // +5
    $splits = new BatterSplits(opsVsRhp: 1.100);            // +5

    // Base 99 + 5 + 5 + 2 = 111 → clamp to 100.
    $hr = $svc->compute(makeProb(0.99), $recent, $splits, null, 'R', 'L', ump(UmpireProfile::TAG_HITTER_FRIENDLY));

    expect($hr->score)->toBe(100)
        ->and($hr->tier)->toBe('elite');

    // The umpire row IS in the breakdown — nudge is applied pre-clamp.
    expect(umpRow($hr->breakdown))->not->toBeNull();
});

it('clamps the final score at 0 after the -2 nudge', function () {
    $svc = new HrScoreService();
    $splits = new BatterSplits(opsVsRhp: 0.400); // -3

    // Base 1 - 3 - 2 = -4 → clamp to 0.
    $hr = $svc->compute(makeProb(0.01), null, $splits, null, 'R', 'L', ump(UmpireProfile::TAG_PITCHER_FRIENDLY));

    expect($hr->score)->toBe(0)
        ->and($hr->tier)->toBe('avoid');

    expect(umpRow($hr->breakdown))->not->toBeNull();
});
