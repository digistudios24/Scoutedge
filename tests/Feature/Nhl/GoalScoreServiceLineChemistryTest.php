<?php

/**
 * GoalScoreServiceLineChemistryTest — pins the NHL line-chemistry nudge
 * on the anytime-goal composite score.
 *
 * Chemistry tag → score delta:
 *   · ELITE   → +4   (top line in a scoring spot)
 *   · STRONG  → +2   (positive scoring driver)
 *   · NEUTRAL →  0   (no-op)
 *   · COLD    → -3   (line hasn't produced — fade or wait)
 *   · null     →  0   (no linemates resolved → no-op, no breakdown row)
 *
 * The nudge fires pre-clamp so the "Score cap" breakdown row at the
 * bottom of the audit still reconciles with the final 0..100 score.
 *
 * GoalScoreService is pure (no HTTP, no DB) so every case builds DTOs
 * directly and asserts against the returned GoalScore.
 */

use App\Dtos\NhlLineChemistry;
use App\Dtos\SkaterProfile;
use App\Services\Scoring\GoalScoreService;

function lineChemSkater(): SkaterProfile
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
        xgPerGame:     null,
        xgPerShot:     null,
        xgSampleGames: null,
    );
}

function chem(string $tag, float $xg = 2.5): NhlLineChemistry
{
    return new NhlLineChemistry(
        linematesLabel: 'with Draisaitl + Hyman',
        sharedXgPer60:  $xg,
        gamesTogether:  1,
        chemistryTag:   $tag,
        sourceLabel:    'proxy · recent linemate xG mean',
    );
}

function chemRow(array $breakdown): ?array
{
    foreach ($breakdown as $row) {
        if (($row['label'] ?? null) === 'Line chemistry') {
            return $row;
        }
    }
    return null;
}

// -----------------------------------------------------------------------------
// nudges
// -----------------------------------------------------------------------------

it('adds +4 for an ELITE line chemistry tag', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(lineChemSkater(), null, null, false, null, null);
    $elite    = $svc->compute(lineChemSkater(), null, null, false, null, chem('ELITE', 3.4));

    expect($elite->score - $baseline->score)->toBe(4);
    $row = chemRow($elite->breakdown);
    expect($row)->not->toBeNull()
        ->and($row['detail'])->toBe('ELITE')
        ->and((int) $row['delta'])->toBe(4);
});

it('adds +2 for a STRONG line chemistry tag', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(lineChemSkater(), null, null, false, null, null);
    $strong   = $svc->compute(lineChemSkater(), null, null, false, null, chem('STRONG', 2.5));

    expect($strong->score - $baseline->score)->toBe(2);
    $row = chemRow($strong->breakdown);
    expect($row)->not->toBeNull()
        ->and((int) $row['delta'])->toBe(2);
});

it('no-ops on NEUTRAL — no delta, no breakdown row', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(lineChemSkater(), null, null, false, null, null);
    $neutral  = $svc->compute(lineChemSkater(), null, null, false, null, chem('NEUTRAL', 2.0));

    expect($neutral->score)->toBe($baseline->score)
        ->and(chemRow($neutral->breakdown))->toBeNull();
});

it('subtracts 3 for a COLD line chemistry tag', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(lineChemSkater(), null, null, false, null, null);
    $cold     = $svc->compute(lineChemSkater(), null, null, false, null, chem('COLD', 1.2));

    expect($cold->score - $baseline->score)->toBe(-3);
    $row = chemRow($cold->breakdown);
    expect($row)->not->toBeNull()
        ->and((int) $row['delta'])->toBe(-3);
});

// -----------------------------------------------------------------------------
// null-safe
// -----------------------------------------------------------------------------

it('is null-safe — no chemistry DTO means no delta, no breakdown row', function () {
    $svc = new GoalScoreService();

    $out = $svc->compute(lineChemSkater(), null, null, false, null, null);

    expect(chemRow($out->breakdown))->toBeNull();
});

// -----------------------------------------------------------------------------
// clamp reconciliation — the nudge is applied pre-clamp
// -----------------------------------------------------------------------------

it('clamps the score at 100 and records the cap row so breakdown deltas still reconcile', function () {
    $svc = new GoalScoreService();

    // Stack every positive modifier: elite shots + goals + PP1 + ELITE
    // chemistry + hot recent form so the raw score blows past 100 and
    // the clamp fires. The audit sum must equal the displayed 100.
    $skater = new SkaterProfile(
        nhlId:         1,
        name:          'Stacked',
        team:          'EDM',
        position:      'C',
        goalsPerGame:  0.80,  // +18 cap
        shotsPerGame:  6.0,   // +18 cap
        ppTime:        240.0, // PP1 +8
        gamesPlayed:   30,
        headshot:      null,
        xgPerGame:     0.80,  // +4
        xgPerShot:     null,
        xgSampleGames: 20,
    );

    // Bump teamImplied to 5.5 so the implied delta hits +10 (vs +6 at 4.5)
    // and the raw score lands at ~104 — a clear clamp firing.
    $out = $svc->compute($skater, null, 5.5, true, 5, chem('ELITE', 3.5));

    $sum = 0;
    foreach ($out->breakdown as $r) {
        if (is_numeric($r['delta'] ?? null)) {
            $sum += (int) $r['delta'];
        }
    }

    expect($out->score)->toBe(100)
        ->and($sum)->toBe($out->score);

    // Line chemistry row must land in the audit before the Score cap row.
    $labels = array_map(fn ($r) => $r['label'] ?? '', $out->breakdown);
    $chemIdx = array_search('Line chemistry', $labels, true);
    $capIdx  = array_search('Score cap', $labels, true);
    expect($chemIdx)->not->toBeFalse()
        ->and($capIdx)->not->toBeFalse()
        ->and($chemIdx)->toBeLessThan($capIdx);
});
