<?php

/**
 * NflDefenseEpaServiceTest — pins the opponent EPA/play proxy derivation for
 * the pick-analysis drawer's "Opponent Defense · EPA" section.
 *
 * The concrete service DEGRADES to a yards-allowed proxy (see
 * NflDefenseEpaService docblock) because ESPN's free byteam endpoint does
 * NOT ship per-position EPA/play. Every fixture here feeds that proxy path
 * via a synthetic byteam payload the service parses the same way
 * NflMatchupService + NflDefenseService do.
 *
 * Covers:
 *   · happy path for each difficulty tier (EASY / NEUTRAL / TOUGH / BRUTAL)
 *   · pool fetchMany — one request per phase, warm cache for every pair
 *   · cache hit skips HTTP
 *   · proxy fallback when EPA field is absent (always, today — service
 *     carries the "proxy · yards-allowed composite" source label)
 *   · unknown team / position returns null
 *   · never throws on upstream failure — collapses to null
 */

use App\Dtos\NflDefenseEpa;
use App\Services\Nfl\NflDefenseEpaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Shape a byteam defense payload the service parses. We generate 32 teams
 * with a passing-yards-per-game spread centered on $leagueAvg plus the
 * target team's value spiked to $targetYpg. Rushing block is included for
 * RB tests.
 *
 * @param  array<int, array{team_id:int, pass_ypg:float, rush_ypg:float}>  $teams
 */
function fakeNflByteamDefense(array $teams): void
{
    $teamBlocks = [];
    foreach ($teams as $t) {
        $teamBlocks[] = [
            'team' => ['id' => (int) $t['team_id']],
            'categories' => [
                [
                    'name'        => 'passing',
                    'displayName' => 'Opponent Passing',
                    'values'      => [$t['pass_ypg']],
                ],
                [
                    'name'        => 'rushing',
                    'displayName' => 'Opponent Rushing',
                    'values'      => [$t['rush_ypg']],
                ],
            ],
        ];
    }

    Http::fake([
        'site.web.api.espn.com/apis/common/v3/sports/football/nfl/statistics/byteam*' => Http::response([
            'categories' => [
                ['name' => 'passing', 'names' => ['passingYardsPerGame']],
                ['name' => 'rushing', 'names' => ['rushingYardsPerGame']],
            ],
            'teams' => $teamBlocks,
        ]),
    ]);
}

/**
 * Generate 31 "league avg" filler teams plus one target team with the
 * requested passing yards/game. Rushing is parked at the league avg so
 * passing-tier tests aren't noisy on the rush side.
 *
 * @return array<int, array{team_id:int, pass_ypg:float, rush_ypg:float}>
 */
function nflEpaFillerTeams(int $targetId, float $targetPassYpg, float $leagueAvgPass = 230.0, float $leagueAvgRush = 115.0): array
{
    $teams = [];
    // 31 league-avg teams.
    $otherIds = range(1, 34);
    $otherIds = array_values(array_filter($otherIds, fn ($id) => $id !== $targetId && $id !== 32)); // 32 missing from ESPN mapping
    $otherIds = array_slice($otherIds, 0, 31);
    foreach ($otherIds as $id) {
        $teams[] = ['team_id' => $id, 'pass_ypg' => $leagueAvgPass, 'rush_ypg' => $leagueAvgRush];
    }
    $teams[] = ['team_id' => $targetId, 'pass_ypg' => $targetPassYpg, 'rush_ypg' => $leagueAvgRush];
    return $teams;
}

// -----------------------------------------------------------------------------
// difficulty tiers (happy path)
// -----------------------------------------------------------------------------

it('tags a tough-against-the-pass defense as BRUTAL for a WR', function () {
    // BAL = ESPN id 33. 160 ypg allowed vs league avg 230 → delta -70 ypg.
    // proxy_epa = (-70 / 35) * 0.07 = -0.14 EPA/play. League avg EPA ≈ 0.
    // delta = -0.14 - 0.0 = -0.14 ≤ -0.08 → BRUTAL.
    fakeNflByteamDefense(nflEpaFillerTeams(33, 160.0));

    $dto = app(NflDefenseEpaService::class)->fetch('BAL', 'WR');

    expect($dto)->toBeInstanceOf(NflDefenseEpa::class)
        ->and($dto->difficultyTag)->toBe('BRUTAL')
        ->and($dto->epaPerPlayVsPosition)->toBeLessThan(-0.08)
        ->and($dto->leagueRank)->toBe(1) // best (most negative) EPA = rank 1
        ->and($dto->position)->toBe('WR')
        ->and($dto->sourceLabel)->toStartWith('proxy');
});

it('tags a strong-against-the-pass defense as TOUGH for a WR', function () {
    // 200 ypg → delta -30 ypg. proxy_epa = (-30/35)*0.07 ≈ -0.06 → TOUGH
    // (between -0.08 and -0.03 inclusive on the TOUGH side).
    fakeNflByteamDefense(nflEpaFillerTeams(12, 200.0));

    $dto = app(NflDefenseEpaService::class)->fetch('KC', 'WR');

    expect($dto->difficultyTag)->toBe('TOUGH')
        ->and($dto->epaPerPlayVsPosition)->toBeLessThanOrEqual(-0.03)
        ->and($dto->epaPerPlayVsPosition)->toBeGreaterThan(-0.08);
});

it('tags a league-average defense as NEUTRAL for a WR', function () {
    // Target at the league avg → delta 0 → NEUTRAL.
    fakeNflByteamDefense(nflEpaFillerTeams(21, 230.0));

    $dto = app(NflDefenseEpaService::class)->fetch('PHI', 'WR');

    expect($dto->difficultyTag)->toBe('NEUTRAL')
        ->and($dto->epaPerPlayVsPosition)->toEqualWithDelta(0.0, 0.0001);
});

it('tags a leaky-against-the-pass defense as EASY for a WR', function () {
    // 290 ypg → delta +60. proxy_epa = (60/35)*0.07 = +0.12 → >= +0.05 → EASY.
    fakeNflByteamDefense(nflEpaFillerTeams(22, 290.0));

    $dto = app(NflDefenseEpaService::class)->fetch('ARI', 'WR');

    expect($dto->difficultyTag)->toBe('EASY')
        ->and($dto->epaPerPlayVsPosition)->toBeGreaterThanOrEqual(0.05)
        ->and($dto->leagueRank)->toBe(32); // worst (most positive) EPA = rank 32
});

it('routes RB queries through the rushing phase', function () {
    // Target rushes allowed at 85 ypg vs league avg 115 → delta -30.
    // proxy_epa = (-30/25)*0.07 = -0.084 → BRUTAL (<= -0.08).
    $teams = nflEpaFillerTeams(2, 230.0, leagueAvgPass: 230.0, leagueAvgRush: 115.0);
    // Override the target team's rush ypg.
    foreach ($teams as &$t) {
        if ($t['team_id'] === 2) {
            $t['rush_ypg'] = 85.0;
        }
    }
    unset($t);
    fakeNflByteamDefense($teams);

    $dto = app(NflDefenseEpaService::class)->fetch('BUF', 'RB');

    expect($dto)->toBeInstanceOf(NflDefenseEpa::class)
        ->and($dto->difficultyTag)->toBe('BRUTAL')
        ->and($dto->position)->toBe('RB');
});

// -----------------------------------------------------------------------------
// null / failure
// -----------------------------------------------------------------------------

it('returns null for an unknown team code', function () {
    // No Http::fake because preventStrayRequests throws on any HTTP call;
    // the service short-circuits on unknown team before dialing out.
    expect(app(NflDefenseEpaService::class)->fetch('XXX', 'WR'))->toBeNull();
});

it('returns null for an unknown position', function () {
    expect(app(NflDefenseEpaService::class)->fetch('KC', 'K'))->toBeNull();
});

it('never throws on upstream failure — collapses to null', function () {
    Http::fake([
        'site.web.api.espn.com/*' => fn () => Http::response(null, 503),
    ]);

    $dto = null;
    try {
        $dto = app(NflDefenseEpaService::class)->fetch('KC', 'WR');
    } catch (\Throwable $e) {
        $this->fail('fetch() leaked: '.$e->getMessage());
    }

    expect($dto)->toBeNull();
});

// -----------------------------------------------------------------------------
// cache + proxy label
// -----------------------------------------------------------------------------

it('caches by (team, position, year) — a second fetch skips HTTP', function () {
    fakeNflByteamDefense(nflEpaFillerTeams(33, 160.0));

    $svc = app(NflDefenseEpaService::class);
    $svc->fetch('BAL', 'WR');
    $svc->fetch('BAL', 'WR');
    $svc->fetch('BAL', 'WR');

    // One passing-phase request only. Sibling positions on the same phase
    // (QB / TE) are also warmed by the same call, so they also skip HTTP.
    Http::assertSentCount(1);

    $qb = $svc->fetch('BAL', 'QB');
    expect($qb)->toBeInstanceOf(NflDefenseEpa::class);
    Http::assertSentCount(1);
});

it('labels every emitted DTO with the proxy source — no real EPA on the free feed', function () {
    fakeNflByteamDefense(nflEpaFillerTeams(33, 200.0));

    $dto = app(NflDefenseEpaService::class)->fetch('BAL', 'WR');

    expect($dto->sourceLabel)->toBe('proxy · yards-allowed composite');
});

// -----------------------------------------------------------------------------
// fetchMany pool
// -----------------------------------------------------------------------------

it('fetchMany warms the cache for every pair in one request per phase', function () {
    fakeNflByteamDefense(array_merge(
        nflEpaFillerTeams(33, 200.0),  // BAL
        [['team_id' => 12, 'pass_ypg' => 240.0, 'rush_ypg' => 115.0]], // KC override via appended block (same id handled below)
    ));

    $svc = app(NflDefenseEpaService::class);
    $result = $svc->fetchMany([
        ['team' => 'BAL', 'position' => 'WR'],
        ['team' => 'BAL', 'position' => 'TE'],
        ['team' => 'KC',  'position' => 'RB'],
    ]);

    // Both passing (BAL WR + BAL TE share one call) and rushing (KC RB)
    // get one request each — 2 HTTP calls total.
    Http::assertSentCount(2);

    expect($result)->toHaveKey('BAL.WR')
        ->and($result)->toHaveKey('BAL.TE')
        ->and($result)->toHaveKey('KC.RB');

    // Subsequent single fetches hit cache (no new HTTP).
    $svc->fetch('BAL', 'WR');
    $svc->fetch('BAL', 'TE');
    Http::assertSentCount(2);
});

// -----------------------------------------------------------------------------
// Wireable round-trip
// -----------------------------------------------------------------------------

it('is Wireable — toLivewire / fromLivewire round-trips every field', function () {
    $original = new NflDefenseEpa(
        epaPerPlayVsPosition: -0.11,
        epaPerPlayLeagueAvg:   0.00,
        leagueRank:            4,
        difficultyTag:         'BRUTAL',
        position:              'WR',
        sourceLabel:           'proxy · yards-allowed composite',
    );

    $rehyd = NflDefenseEpa::fromLivewire($original->toLivewire());

    expect($rehyd->epaPerPlayVsPosition)->toEqualWithDelta(-0.11, 0.001)
        ->and($rehyd->epaPerPlayLeagueAvg)->toEqualWithDelta(0.0, 0.001)
        ->and($rehyd->leagueRank)->toBe(4)
        ->and($rehyd->difficultyTag)->toBe('BRUTAL')
        ->and($rehyd->position)->toBe('WR')
        ->and($rehyd->sourceLabel)->toBe('proxy · yards-allowed composite');
});
