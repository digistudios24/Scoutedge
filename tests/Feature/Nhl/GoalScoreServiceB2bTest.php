<?php

/**
 * GoalScoreServiceB2bTest — pins the opposing-goalie back-to-back
 * fatigue bump.
 *
 * A goalie starting their 2nd game in 2 nights historically bleeds
 * ~30 percentage-points of save %. Public pools don't price it in, so
 * GoalScoreService adds +4 to the opposing skater's anytime-goal score
 * with a "Goalie fatigue · B2B start" breakdown line.
 *
 * Covered:
 *   · B2B true on opposing goalie   → +4 and the breakdown line
 *   · B2B null  (unknown)           → no change
 *   · B2B false (fresh goalie)      → no change
 *   · No opposing goalie at all     → no change, no breakdown line
 */

use App\Dtos\GoalieContext;
use App\Dtos\SkaterProfile;
use App\Services\Scoring\GoalScoreService;

function b2bSkater(): SkaterProfile
{
    return new SkaterProfile(
        nhlId:         8478402,
        name:          'Auston Matthews',
        team:          'TOR',
        position:      'C',
        goalsPerGame:  0.45,
        shotsPerGame:  4.1,
        ppTime:        200.0,
        gamesPlayed:   15,
        headshot:      null,
        xgPerGame:     null,
        xgPerShot:     null,
        xgSampleGames: null,
    );
}

function neutralGoalie(?bool $b2b): GoalieContext
{
    // sv% .910 → NEUTRAL tag, no "Opposing goalie" delta — isolates the
    // fatigue bump cleanly in the assertions.
    return new GoalieContext(
        nhlId:        30,
        name:         'Starter Mcname',
        savePct:      0.910,
        goalsAgainst: null,
        tag:          GoalieContext::tagFor(0.910),
        isBackToBack: $b2b,
    );
}

function b2bBreakdownRow(array $breakdown): ?array
{
    foreach ($breakdown as $row) {
        if (($row['label'] ?? null) === 'Goalie fatigue') {
            return $row;
        }
    }
    return null;
}

// -----------------------------------------------------------------------------
// positive — opponent on B2B
// -----------------------------------------------------------------------------

it('adds +4 when the opposing goalie is on back-to-back nights', function () {
    $svc = new GoalScoreService();

    $fresh = $svc->compute(b2bSkater(), neutralGoalie(false), null, false, null);
    $tired = $svc->compute(b2bSkater(), neutralGoalie(true),  null, false, null);

    expect($tired->score - $fresh->score)->toBe(4);

    $row = b2bBreakdownRow($tired->breakdown);
    expect($row)->not->toBeNull()
        ->and($row['detail'])->toBe('B2B start')
        ->and((int) $row['delta'])->toBe(4);
});

// -----------------------------------------------------------------------------
// no-op cases
// -----------------------------------------------------------------------------

it('does not bump when the opposing goalie B2B flag is null (unknown)', function () {
    $svc = new GoalScoreService();

    $baseline = $svc->compute(b2bSkater(), neutralGoalie(false), null, false, null);
    $unknown  = $svc->compute(b2bSkater(), neutralGoalie(null),  null, false, null);

    expect($unknown->score)->toBe($baseline->score)
        ->and(b2bBreakdownRow($unknown->breakdown))->toBeNull();
});

it('does not bump when the opposing goalie is explicitly fresh', function () {
    $svc = new GoalScoreService();

    $out = $svc->compute(b2bSkater(), neutralGoalie(false), null, false, null);

    expect(b2bBreakdownRow($out->breakdown))->toBeNull();
});

it('does not bump when no opposing goalie is attached at all', function () {
    $svc = new GoalScoreService();

    $out = $svc->compute(b2bSkater(), null, null, false, null);

    expect(b2bBreakdownRow($out->breakdown))->toBeNull();
});
