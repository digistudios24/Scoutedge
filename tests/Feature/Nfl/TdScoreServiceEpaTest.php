<?php

/**
 * TdScoreServiceEpaTest — pins the opponent-EPA difficulty-tag nudge the
 * TdScoreService adds on top of the rank-based defense delta.
 *
 * EPA nudge calibration (per feature spec):
 *   · EASY   → +4
 *   · NEUTRAL → 0 (no breakdown row)
 *   · TOUGH  → -3
 *   · BRUTAL → -6
 *
 * All four tiers are verified against the same WR base rate so the delta
 * is isolated. A separate case asserts the breakdown row carries both
 * `label` and `detail`, which the drawer renders as "Opponent EPA · BRUTAL".
 */

use App\Dtos\NflDefenseEpa;
use App\Dtos\TdScore;
use App\Services\Scoring\TdScoreService;

/** Build a bare EPA DTO carrying only the tag the service needs. */
function epa(string $tag): NflDefenseEpa
{
    return new NflDefenseEpa(
        epaPerPlayVsPosition: 0.0,
        epaPerPlayLeagueAvg:  0.0,
        leagueRank:           16,
        difficultyTag:        $tag,
        position:             'WR',
        sourceLabel:          'proxy · yards-allowed composite',
    );
}

it('applies +4 for an EASY opponent EPA tag', function () {
    $svc = new TdScoreService();
    $base = $svc->compute('WR', null, null, false, false);  // 44
    $with = $svc->compute('WR', null, null, false, false, defenseEpa: epa('EASY'));

    expect($with->score - $base->score)->toBe(4);
});

it('applies -3 for a TOUGH opponent EPA tag', function () {
    $svc = new TdScoreService();
    $base = $svc->compute('WR', null, null, false, false);
    $with = $svc->compute('WR', null, null, false, false, defenseEpa: epa('TOUGH'));

    expect($with->score - $base->score)->toBe(-3);
});

it('applies -6 for a BRUTAL opponent EPA tag', function () {
    $svc = new TdScoreService();
    $base = $svc->compute('WR', null, null, false, false);
    $with = $svc->compute('WR', null, null, false, false, defenseEpa: epa('BRUTAL'));

    expect($with->score - $base->score)->toBe(-6);
});

it('is a no-op for NEUTRAL (no delta, no breakdown row)', function () {
    $svc = new TdScoreService();
    $base = $svc->compute('WR', null, null, false, false);
    $with = $svc->compute('WR', null, null, false, false, defenseEpa: epa('NEUTRAL'));

    expect($with->score)->toBe($base->score);

    // No "Opponent EPA" row appended on NEUTRAL.
    $labels = array_map(fn ($r) => $r['label'] ?? '', $with->breakdown);
    expect($labels)->not->toContain('Opponent EPA');
});

it('records the EPA nudge in the breakdown with label + detail + delta', function () {
    $svc = new TdScoreService();
    $td = $svc->compute('WR', null, null, false, false, defenseEpa: epa('BRUTAL'));

    $epaRow = null;
    foreach ($td->breakdown as $row) {
        if (($row['label'] ?? '') === 'Opponent EPA') {
            $epaRow = $row;
            break;
        }
    }

    expect($epaRow)->not->toBeNull()
        ->and($epaRow['detail'] ?? null)->toBe('BRUTAL')
        ->and($epaRow['delta'] ?? null)->toBe(-6.0);
});

it('is null-safe — a missing defenseEpa behaves like NEUTRAL', function () {
    $svc = new TdScoreService();
    $base = $svc->compute('WR', null, null, false, false);
    $withNull = $svc->compute('WR', null, null, false, false, defenseEpa: null);

    expect($withNull->score)->toBe($base->score);
});

it('keeps the EPA nudge inside the pre-clamp block (score still clamps to 100)', function () {
    $svc = new TdScoreService();
    // RB base 52 is already far from 100, so pile every bonus on + EASY EPA
    // and verify the final score respects the clamp.
    $recent = new \App\Dtos\NflRecentForm(tdCount: 3, gamesCounted: 3);  // +8
    $def    = new \App\Dtos\NflDefenseProfile(positionRank: 1, tdsAllowedPerGame: 4.0); // +15
    $redZn  = new \App\Dtos\NflRedZoneProfile(
        espnId: 1,
        rzTargetsPerGame: 2.0,
        rzCarriesPerGame: 3.0,
        totalRzTouches:   5.0,
    ); // +8

    $td = $svc->compute('RB', $recent, $def, true, true, $redZn, epa('EASY'));

    expect($td)->toBeInstanceOf(TdScore::class)
        ->and($td->score)->toBeLessThanOrEqual(100)
        ->and($td->score)->toBeGreaterThanOrEqual(0);
});
