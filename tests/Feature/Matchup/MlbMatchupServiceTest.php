<?php

/**
 * MlbMatchupService — MLB StatsAPI integration for the flag form's
 * "tonight's matchup" panel.
 *
 * These tests pin:
 *   · schedule → opponent + probable-pitcher parsing
 *   · pitchArsenal → four-bucket pitch mix parsing (with % normalisation)
 *   · season HR/9 + last-4-starts HR/9 (with IP fraction math)
 *   · vs LHB / vs RHB split rendering
 *   · null on non-MLB flag (no HTTP calls made)
 *   · null on empty team (no HTTP calls made)
 *   · null on schedule failure
 *   · 3-hour per-(team, date) cache
 */

use App\Dtos\MlbMatchupContext;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\Matchup\MlbMatchupService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Make an unsaved Flag with just the fields the matchup service reads.
 * We deliberately do NOT persist — the service takes the model directly
 * and never touches its relationships or the DB, so a hydrated-in-memory
 * instance is enough and keeps the test independent of the schema.
 */
function makeMlbFlag(string $team = 'NYY'): Flag
{
    $flag = new Flag();
    $flag->player_name = 'Aaron Judge';
    $flag->team = $team;
    $flag->sport = Sport::MLB;
    return $flag;
}

/**
 * A "healthy" fake — full happy-path payload for NYY (home vs BOS starter).
 *   · schedule: NYY home, BOS away, BOS starter is #1, RHP "Test Sox Ace"
 *   · season: 3.75 ERA, 1.20 HR/9
 *   · pitchArsenal: 55% FB, 25% SL, 15% CH, 5% CB
 *   · gameLog: 4 recent starts, each 5.0 IP + 2 HR → 60 outs total, 8 HR
 *              → HR/9 = 8 * 9 / (60/3) = 72 / 20 = 3.60
 *   · splits: vl (.220/.680/1.10), vr (.260/.720/1.30)
 */
function fakeMlbMatchupApi(): void
{
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'teams' => [
                        'away' => [
                            'team' => ['abbreviation' => 'BOS', 'id' => 111],
                            'probablePitcher' => [
                                'id' => 1,
                                'fullName' => 'Test Sox Ace',
                                'pitchHand' => ['code' => 'R'],
                            ],
                        ],
                        'home' => [
                            'team' => ['abbreviation' => 'NYY', 'id' => 147],
                            'probablePitcher' => [
                                'id' => 2,
                                'fullName' => 'Yankee Guy',
                                'pitchHand' => ['code' => 'L'],
                            ],
                        ],
                    ],
                ]],
            ]],
        ]),

        // Season pitching line for the OPPOSING pitcher (id=1).
        'statsapi.mlb.com/api/v1/people/1/stats?stats=season*' => Http::response([
            'stats' => [[
                'group' => ['displayName' => 'pitching'],
                'splits' => [[
                    'stat' => [
                        'era'          => '3.75',
                        'homeRunsPer9' => '1.20',
                    ],
                ]],
            ]],
        ]),

        // Pitch arsenal — decimals (0.55) to prove percentage normalisation.
        'statsapi.mlb.com/api/v1/people/1/stats?stats=pitchArsenal*' => Http::response([
            'stats' => [[
                'group' => ['displayName' => 'pitching'],
                'splits' => [
                    ['stat' => ['type' => ['code' => 'FF', 'description' => 'Four-Seam Fastball'], 'percentage' => 0.55]],
                    ['stat' => ['type' => ['code' => 'SL', 'description' => 'Slider'], 'percentage' => 0.25]],
                    ['stat' => ['type' => ['code' => 'CH', 'description' => 'Changeup'], 'percentage' => 0.15]],
                    ['stat' => ['type' => ['code' => 'CU', 'description' => 'Curveball'], 'percentage' => 0.05]],
                ],
            ]],
        ]),

        // Game log — 4 starts, each 5.0 IP and 2 HR.
        'statsapi.mlb.com/api/v1/people/1/stats?stats=gameLog*' => Http::response([
            'stats' => [[
                'group' => ['displayName' => 'pitching'],
                'splits' => array_fill(0, 4, [
                    'stat' => [
                        'inningsPitched' => '5.0',
                        'homeRuns'       => 2,
                    ],
                ]),
            ]],
        ]),

        // Batter-hand splits.
        'statsapi.mlb.com/api/v1/people/1/stats?stats=statSplits*' => Http::response([
            'stats' => [[
                'group' => ['displayName' => 'pitching'],
                'splits' => [
                    [
                        'split' => ['code' => 'vl', 'description' => 'vs Left'],
                        'stat'  => ['avg' => '.220', 'ops' => '.680', 'homeRunsPer9' => '1.10'],
                    ],
                    [
                        'split' => ['code' => 'vr', 'description' => 'vs Right'],
                        'stat'  => ['avg' => '.260', 'ops' => '.720', 'homeRunsPer9' => '1.30'],
                    ],
                ],
            ]],
        ]),
    ]);
}

// -----------------------------------------------------------------------------
// happy path
// -----------------------------------------------------------------------------

it('assembles opponent, starter, pitch mix, HR/9 and splits from StatsAPI', function () {
    fakeMlbMatchupApi();

    $ctx = app(MlbMatchupService::class)->forFlag(makeMlbFlag('NYY'));

    expect($ctx)->toBeInstanceOf(MlbMatchupContext::class);

    // Opponent + starter block.
    expect($ctx->opponent_team_abbr)->toBe('BOS')
        ->and($ctx->starter_name)->toBe('Test Sox Ace')
        ->and($ctx->starter_hand)->toBe('R');

    // Pitch mix normalised to 4 buckets in fixed order.
    expect($ctx->pitch_mix)->toHaveCount(4)
        ->and($ctx->pitch_mix[0])->toMatchArray(['pitch' => 'Fastball', 'usage_pct' => 55.0])
        ->and($ctx->pitch_mix[1])->toMatchArray(['pitch' => 'Slider',   'usage_pct' => 25.0])
        ->and($ctx->pitch_mix[2])->toMatchArray(['pitch' => 'Changeup', 'usage_pct' => 15.0])
        ->and($ctx->pitch_mix[3])->toMatchArray(['pitch' => 'Curveball', 'usage_pct' => 5.0]);

    // HR/9 season vs L4: season 1.20, L4 = 8 HR × 9 / 20 IP = 3.60
    expect($ctx->season_hr9)->toBe(1.20)
        ->and($ctx->l4_hr9)->toBe(3.60)
        ->and($ctx->l4WorseThanSeason())->toBeTrue();

    // Splits shape.
    expect($ctx->vs_lhb)->toBe(['avg' => '.220', 'ops' => '.680', 'hr9' => '1.10'])
        ->and($ctx->vs_rhb)->toBe(['avg' => '.260', 'ops' => '.720', 'hr9' => '1.30']);

    // Park index — Yankee Stadium row is 115 in MlbStadiums.
    expect($ctx->park_hr_index)->toBe(115);
});

it('flips l4WorseThanSeason to false when L4 is at or below season baseline', function () {
    // Same schedule + arsenal + splits, but L4 rate stays even with season.
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'teams' => [
                        'away' => [
                            'team' => ['abbreviation' => 'BOS'],
                            'probablePitcher' => ['id' => 1, 'fullName' => 'Steady Eddie', 'pitchHand' => ['code' => 'R']],
                        ],
                        'home' => ['team' => ['abbreviation' => 'NYY']],
                    ],
                ]],
            ]],
        ]),
        'statsapi.mlb.com/api/v1/people/1/stats?stats=season*' => Http::response([
            'stats' => [[ 'splits' => [['stat' => ['homeRunsPer9' => '2.00']]] ]],
        ]),
        'statsapi.mlb.com/api/v1/people/1/stats?stats=pitchArsenal*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
        // L4 → 4 starts × 5 IP × 1 HR = 4 HR / 20 IP → HR/9 = 1.80  (< 2.00)
        'statsapi.mlb.com/api/v1/people/1/stats?stats=gameLog*' => Http::response([
            'stats' => [[
                'splits' => array_fill(0, 4, ['stat' => ['inningsPitched' => '5.0', 'homeRuns' => 1]]),
            ]],
        ]),
        'statsapi.mlb.com/api/v1/people/1/stats?stats=statSplits*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
    ]);

    $ctx = app(MlbMatchupService::class)->forFlag(makeMlbFlag('NYY'));

    expect($ctx)->not->toBeNull()
        ->and($ctx->season_hr9)->toBe(2.00)
        ->and($ctx->l4_hr9)->toBe(1.80)
        ->and($ctx->l4WorseThanSeason())->toBeFalse();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches results per (team, date) — a second call within TTL skips HTTP', function () {
    fakeMlbMatchupApi();

    $svc = app(MlbMatchupService::class);

    $svc->forFlag(makeMlbFlag('NYY'));
    $svc->forFlag(makeMlbFlag('NYY'));
    $svc->forFlag(makeMlbFlag('NYY'));

    // First call: 1 schedule + 4 pooled pitcher endpoints = 5 requests.
    // Second and third calls hit the cache — total stays at 5.
    Http::assertSentCount(5);
});

// -----------------------------------------------------------------------------
// guards — no HTTP allowed
// -----------------------------------------------------------------------------

it('returns null for a non-MLB flag without hitting the network', function () {
    // Http::preventStrayRequests is on from beforeEach — a stray call would
    // throw. If the guard short-circuits, we never touch HTTP.
    $flag = new Flag();
    $flag->player_name = 'LeBron James';
    $flag->team = 'LAL';
    $flag->sport = Sport::NBA;

    expect(app(MlbMatchupService::class)->forFlag($flag))->toBeNull();
});

it('returns null when the flag has no team', function () {
    $flag = new Flag();
    $flag->player_name = 'Nobody';
    $flag->team = '';
    $flag->sport = Sport::MLB;

    expect(app(MlbMatchupService::class)->forFlag($flag))->toBeNull();
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the schedule endpoint fails', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([], 500),
    ]);

    expect(app(MlbMatchupService::class)->forFlag(makeMlbFlag('NYY')))->toBeNull();
});

it('returns null when today has no game for the flagged team', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'teams' => [
                        'away' => ['team' => ['abbreviation' => 'LAD']],
                        'home' => ['team' => ['abbreviation' => 'SD']],
                    ],
                ]],
            ]],
        ]),
    ]);

    // NYY isn't in the schedule → service must bail before any pitcher fetch.
    expect(app(MlbMatchupService::class)->forFlag(makeMlbFlag('NYY')))->toBeNull();
    Http::assertSentCount(1); // only the schedule call fires
});

it('returns a partial context (no pitcher fields) when starter is TBA', function () {
    // Game exists for NYY (home) but the away probablePitcher block is absent.
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'teams' => [
                        'away' => ['team' => ['abbreviation' => 'BOS']],
                        'home' => ['team' => ['abbreviation' => 'NYY']],
                    ],
                ]],
            ]],
        ]),
    ]);

    $ctx = app(MlbMatchupService::class)->forFlag(makeMlbFlag('NYY'));

    expect($ctx)->toBeInstanceOf(MlbMatchupContext::class)
        ->and($ctx->opponent_team_abbr)->toBe('BOS')
        ->and($ctx->starter_name)->toBeNull()
        ->and($ctx->starter_hand)->toBeNull()
        ->and($ctx->pitch_mix)->toBe([])
        ->and($ctx->season_hr9)->toBeNull()
        ->and($ctx->l4_hr9)->toBeNull()
        ->and($ctx->park_hr_index)->toBe(115); // Yankee Stadium still resolves.

    // No pitcher endpoints should have been called.
    Http::assertSentCount(1);
});
