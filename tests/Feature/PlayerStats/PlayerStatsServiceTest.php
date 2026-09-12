<?php

/**
 * PlayerStatsService — MLB StatsAPI integration for the flag form's
 * compact scouting card.
 *
 * These tests pin:
 *   · season / gameLog / statSplits payload parsing
 *   · L15 aggregate formatting from per-game splits
 *   · vs LHP / vs RHP split rendering
 *   · hot_streak detection (last-15 SLG − season SLG ≥ .100)
 *   · null-on-failure for HTTP errors and missing hitting stats
 *   · 6-hour per-(mlb_id, season) cache
 *   · NBA / NFL stubs return null
 */

use App\Dtos\PlayerStats;
use App\Services\PlayerStatsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * A "healthy" fake — season line, 15 game logs whose SLG far exceeds the
 * season SLG (to trip hot_streak), and both LHP + RHP split blocks.
 */
function fakeMlbStatsApi(): void
{
    Http::fake([
        // ---- season line ------------------------------------------------
        'statsapi.mlb.com/api/v1/people/*/stats?stats=season*' => Http::response([
            'stats' => [[
                'group'  => ['displayName' => 'hitting'],
                'splits' => [[
                    'stat' => [
                        'avg'      => '.287',
                        'homeRuns' => 34,
                        'rbi'      => 92,
                        'slg'      => '.487',
                        'ops'      => '.842',
                    ],
                ]],
            ]],
        ]),

        // ---- last-N game log (15 rows, all doubles + HR + BB) ----------
        'statsapi.mlb.com/api/v1/people/*/stats?stats=gameLog*' => Http::response([
            'stats' => [[
                'group'  => ['displayName' => 'hitting'],
                'splits' => array_fill(0, 15, [
                    'stat' => [
                        'atBats'      => 4,
                        'hits'        => 2,   // 15 games × 2 = 30 hits / 60 AB → .500 avg
                        'doubles'     => 1,   // aggregate: 15 doubles
                        'triples'     => 0,
                        'homeRuns'    => 1,   // aggregate: 15 HR
                        'baseOnBalls' => 1,   // aggregate: 15 BB
                    ],
                ]),
            ]],
        ]),

        // ---- LHP / RHP splits ------------------------------------------
        'statsapi.mlb.com/api/v1/people/*/stats?stats=statSplits*' => Http::response([
            'stats' => [[
                'group'  => ['displayName' => 'hitting'],
                'splits' => [
                    [
                        'split' => ['code' => 'vl', 'description' => 'vs Left'],
                        'stat'  => ['avg' => '.312', 'ops' => '.922'],
                    ],
                    [
                        'split' => ['code' => 'vr', 'description' => 'vs Right'],
                        'stat'  => ['avg' => '.269', 'ops' => '.812'],
                    ],
                ],
            ]],
        ]),
    ]);
}

// -----------------------------------------------------------------------------
// happy path
// -----------------------------------------------------------------------------

it('parses season line, last-15 aggregate, and both splits from StatsAPI', function () {
    fakeMlbStatsApi();

    $card = app(PlayerStatsService::class)->forMlbPlayer(660271, 2026);

    expect($card)->toBeInstanceOf(PlayerStats::class)
        ->and($card->season_line)->toBe('.287 · 34 HR · 92 RBI')
        // 15 games, 15 doubles, 15 HR, 15 BB, .500 avg from 30/60.
        ->and($card->last_15)->toBe('L15: 15-2B, 15-HR, 15-BB, .500')
        ->and($card->vs_lhp)->toBe('.312 · .922 OPS')
        ->and($card->vs_rhp)->toBe('.269 · .812 OPS');
});

// -----------------------------------------------------------------------------
// hot_streak detection
// -----------------------------------------------------------------------------

it('flags hot_streak when last-15 SLG exceeds season SLG by ≥ .100', function () {
    // Season SLG .400; last-15 SLG far higher.
    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats?stats=season*' => Http::response([
            'stats' => [[
                'splits' => [[
                    'stat' => ['avg' => '.250', 'homeRuns' => 10, 'rbi' => 30, 'slg' => '.400'],
                ]],
            ]],
        ]),
        'statsapi.mlb.com/api/v1/people/*/stats?stats=gameLog*' => Http::response([
            'stats' => [[
                'splits' => array_fill(0, 15, [
                    // 4 AB, 2 H, 1 2B, 1 HR — SLG = (0 singles + 2·1 + 0 + 4·1)/4 = 6/4 = 1.500
                    // Aggregate: 60 AB, 30 H (0 singles + 15 doubles + 15 HR)
                    // Total bases = 15·2 + 15·4 = 90, SLG = 90/60 = 1.500
                    'stat' => [
                        'atBats'   => 4,
                        'hits'     => 2,
                        'doubles'  => 1,
                        'triples'  => 0,
                        'homeRuns' => 1,
                    ],
                ]),
            ]],
        ]),
        'statsapi.mlb.com/api/v1/people/*/stats?stats=statSplits*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
    ]);

    $card = app(PlayerStatsService::class)->forMlbPlayer(101, 2026);

    expect($card)->not->toBeNull()
        ->and($card->hot_streak)->toBeTrue();
});

it('does NOT flag hot_streak when last-15 SLG matches season SLG', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats?stats=season*' => Http::response([
            'stats' => [[
                'splits' => [[
                    'stat' => ['avg' => '.250', 'homeRuns' => 10, 'rbi' => 30, 'slg' => '.400'],
                ]],
            ]],
        ]),
        'statsapi.mlb.com/api/v1/people/*/stats?stats=gameLog*' => Http::response([
            'stats' => [[
                // Empty game log → SLG null → never hot.
                'splits' => [],
            ]],
        ]),
        'statsapi.mlb.com/api/v1/people/*/stats?stats=statSplits*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
    ]);

    $card = app(PlayerStatsService::class)->forMlbPlayer(102, 2026);

    expect($card)->not->toBeNull()
        ->and($card->hot_streak)->toBeFalse();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches results per (mlb_id, season) — a second call within TTL skips HTTP', function () {
    fakeMlbStatsApi();

    $svc = app(PlayerStatsService::class);

    $svc->forMlbPlayer(660271, 2026);
    $svc->forMlbPlayer(660271, 2026);
    $svc->forMlbPlayer(660271, 2026);

    // 3 endpoints × 1 season = 3 HTTP calls total; the 2nd and 3rd
    // service calls are served from cache.
    Http::assertSentCount(3);
});

it('does NOT collide caches across different seasons or players', function () {
    fakeMlbStatsApi();

    $svc = app(PlayerStatsService::class);

    $svc->forMlbPlayer(660271, 2026);
    $svc->forMlbPlayer(660271, 2025); // different season → separate key
    $svc->forMlbPlayer(999999, 2026); // different player → separate key

    Http::assertSentCount(9); // 3 endpoints × 3 distinct keys
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the season endpoint fails', function () {
    Http::fake([
        'statsapi.mlb.com/*' => Http::response([], 500),
    ]);

    expect(app(PlayerStatsService::class)->forMlbPlayer(660271, 2026))
        ->toBeNull();
});

it('returns null when the response carries no hitting splits (rookie / non-batter)', function () {
    Http::fake([
        // Empty splits array → firstSplitStat returns null → service bails.
        'statsapi.mlb.com/api/v1/people/*/stats?stats=season*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
        'statsapi.mlb.com/api/v1/people/*/stats?stats=gameLog*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
        'statsapi.mlb.com/api/v1/people/*/stats?stats=statSplits*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
    ]);

    expect(app(PlayerStatsService::class)->forMlbPlayer(660271, 2026))
        ->toBeNull();
});

it('returns null on a non-positive mlb_id without hitting the network', function () {
    Http::preventStrayRequests();
    // No Http::fake — a stray request would throw. If the service short-
    // circuits on the guard, we never touch HTTP.
    expect(app(PlayerStatsService::class)->forMlbPlayer(0))->toBeNull();
    expect(app(PlayerStatsService::class)->forMlbPlayer(-5))->toBeNull();
});

// -----------------------------------------------------------------------------
// out-of-scope stubs
// -----------------------------------------------------------------------------

it('NBA and NFL stubs always return null (initial cut is MLB-only)', function () {
    $svc = app(PlayerStatsService::class);

    expect($svc->forNbaPlayer(203507))->toBeNull()
        ->and($svc->forNflPlayer(3116365))->toBeNull();
});
