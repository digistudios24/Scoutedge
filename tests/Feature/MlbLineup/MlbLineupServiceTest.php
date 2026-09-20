<?php

/**
 * MlbLineupService — MLB StatsAPI confirmed-lineup pull.
 *
 * Pins:
 *   · schedule w/ lineups hydration → DTO with 9 home + 9 away batters,
 *     each mapped to its 1-9 batting slot
 *   · padded battingOrder ("100"/"200"/…) normalises to 1-9
 *   · lineups.homePlayers missing / empty → null
 *   · non-2xx / thrown request → null (never throws)
 *   · gamePk mismatch → null (right endpoint, wrong game)
 *   · 15-minute cache — a second call in-window makes no new HTTP hit
 *   · hasConfirmedLineup() differentiates posted vs empty
 */

use App\Dtos\MlbLineup;
use App\Services\MlbLineupService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');

    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Build a schedule payload with `dates[].games[].lineups.{home,away}Players`
 * populated for the given gamePk. Each side gets 9 hitters with batting
 * orders 1-9 (or the padded 100-900 form, per `$padded`).
 *
 * @return array<string, mixed>
 */
function fakeSchedulePayload(int $gamePk, bool $padded = false): array
{
    $order = fn (int $spot) => $padded ? (string) ($spot * 100) : (string) $spot;

    $mk = fn (int $baseId) => array_map(
        fn ($i) => [
            'id'           => $baseId + $i,
            'fullName'     => "Player {$baseId}-{$i}",
            'position'     => ['abbreviation' => $i === 1 ? 'DH' : 'RF'],
            'battingOrder' => $order($i),
        ],
        range(1, 9),
    );

    return [
        'dates' => [[
            'games' => [[
                'gamePk' => $gamePk,
                'teams' => [
                    'home' => ['team' => ['abbreviation' => 'NYY', 'id' => 147]],
                    'away' => ['team' => ['abbreviation' => 'BOS', 'id' => 111]],
                ],
                'lineups' => [
                    'homePlayers' => $mk(1000),
                    'awayPlayers' => $mk(2000),
                ],
            ]],
        ]],
    ];
}

it('parses a confirmed lineup into a DTO with 9 hitters per side', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response(fakeSchedulePayload(777001)),
    ]);

    $lineup = app(MlbLineupService::class)->getLineupForGame(777001);

    expect($lineup)->toBeInstanceOf(MlbLineup::class);
    expect($lineup->hasConfirmedLineup())->toBeTrue();
    expect($lineup->homePlayers)->toHaveCount(9);
    expect($lineup->awayPlayers)->toHaveCount(9);

    // Batting order surfaces cleanly as 1-9.
    expect(array_column($lineup->homePlayers, 'lineup_spot'))->toBe(range(1, 9));
    expect(array_column($lineup->awayPlayers, 'lineup_spot'))->toBe(range(1, 9));

    // ID → spot lookup is O(1) via lineupSpotMap.
    $homeMap = $lineup->lineupSpotMap('home');
    expect($homeMap[1001])->toBe(1);
    expect($homeMap[1009])->toBe(9);
});

it('normalises padded battingOrder values (100, 200, ...) to 1-9', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response(fakeSchedulePayload(777002, padded: true)),
    ]);

    $lineup = app(MlbLineupService::class)->getLineupForGame(777002);

    expect($lineup)->not->toBeNull();
    expect(array_column($lineup->homePlayers, 'lineup_spot'))->toBe(range(1, 9));
});

it('returns null when the schedule payload has no lineups block', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'gamePk' => 777003,
                    'teams' => [
                        'home' => ['team' => ['abbreviation' => 'NYY']],
                        'away' => ['team' => ['abbreviation' => 'BOS']],
                    ],
                    // No lineups block at all — pre-lineup window.
                ]],
            ]],
        ]),
    ]);

    expect(app(MlbLineupService::class)->getLineupForGame(777003))->toBeNull();
});

it('returns null when both sides carry empty homePlayers/awayPlayers arrays', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'gamePk' => 777004,
                    'lineups' => [
                        'homePlayers' => [],
                        'awayPlayers' => [],
                    ],
                ]],
            ]],
        ]),
    ]);

    expect(app(MlbLineupService::class)->getLineupForGame(777004))->toBeNull();
});

it('returns null on a 5xx from the schedule endpoint', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response(null, 503),
    ]);

    expect(app(MlbLineupService::class)->getLineupForGame(777005))->toBeNull();
});

it('returns null when the gamePk is not on today\'s schedule', function () {
    // Schedule returns a game — but for a different pk.
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response(fakeSchedulePayload(999999)),
    ]);

    expect(app(MlbLineupService::class)->getLineupForGame(777006))->toBeNull();
});

it('caches the lineup for 15 minutes per gamePk', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response(fakeSchedulePayload(777007)),
    ]);

    $svc = app(MlbLineupService::class);

    $svc->getLineupForGame(777007);
    $first = count(Http::recorded());
    expect($first)->toBeGreaterThan(0);

    $svc->getLineupForGame(777007);
    $second = count(Http::recorded());

    expect($second)->toBe($first);
});

it('gracefully returns null for an invalid gamePk', function () {
    // No Http::fake — a stray request would fail preventStrayRequests().
    expect(app(MlbLineupService::class)->getLineupForGame(0))->toBeNull();
    expect(app(MlbLineupService::class)->getLineupForGame(-5))->toBeNull();
});

it('drops lineup rows with missing id or invalid batting order', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'gamePk' => 777008,
                    'lineups' => [
                        'homePlayers' => [
                            ['id' => 1, 'fullName' => 'Valid Vic', 'position' => ['abbreviation' => 'DH'], 'battingOrder' => '1'],
                            ['id' => null, 'fullName' => 'Missing Id', 'battingOrder' => '2'], // dropped
                            ['id' => 3, 'fullName' => 'Bad Order', 'battingOrder' => 'abc'],   // dropped
                            ['id' => 4, 'fullName' => 'Out Of Range', 'battingOrder' => '99'], // dropped
                        ],
                        'awayPlayers' => [
                            ['id' => 10, 'fullName' => 'Solo Away', 'battingOrder' => '1'],
                        ],
                    ],
                ]],
            ]],
        ]),
    ]);

    $lineup = app(MlbLineupService::class)->getLineupForGame(777008);

    expect($lineup)->not->toBeNull();
    expect($lineup->homePlayers)->toHaveCount(1);
    expect($lineup->homePlayers[0])->toMatchArray([
        'mlb_id'      => 1,
        'lineup_spot' => 1,
    ]);
    expect($lineup->awayPlayers)->toHaveCount(1);
});

it('round-trips through Livewire wire/unwire', function () {
    $lineup = new MlbLineup(
        gamePk: 42,
        homePlayers: [['mlb_id' => 1, 'name' => 'A', 'position' => 'DH', 'lineup_spot' => 1]],
        awayPlayers: [['mlb_id' => 2, 'name' => 'B', 'position' => 'RF', 'lineup_spot' => 4]],
    );

    $rebuilt = MlbLineup::fromLivewire($lineup->toLivewire());

    expect($rebuilt->gamePk)->toBe(42);
    expect($rebuilt->homePlayers)->toBe($lineup->homePlayers);
    expect($rebuilt->awayPlayers)->toBe($lineup->awayPlayers);
    expect($rebuilt->hasConfirmedLineup())->toBeTrue();
});
