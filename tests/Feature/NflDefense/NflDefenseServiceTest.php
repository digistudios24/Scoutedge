<?php

/**
 * NflDefenseServiceTest — pins the position-agnostic TDs-allowed defense
 * ranker that feeds the TD-score defense modifier.
 *
 * The service falls back to total offensive TDs (passing + rushing) allowed
 * per game, ranked across all 32 teams (see class doc — ESPN's public feed
 * doesn't expose per-position TDs-allowed at a stable URL). Position is
 * accepted for forward-compat but not used to shape the fetch today.
 *
 * Covers:
 *   · happy path — worst-defense team lands at rank 1
 *   · happy path — best-defense team lands at rank 32-shaped
 *   · unknown team → null (no HTTP)
 *   · empty position → null (no HTTP)
 *   · endpoint 500 → null
 *   · malformed / non-array body → null
 *   · 24h cache — second call skips HTTP
 *   · never throws — always returns null on failure
 */

use App\Dtos\NflDefenseProfile;
use App\Services\NflDefenseService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Build a fake ESPN "byteam" defense payload with a passing + rushing
 * category glossary, and one team block per entry in $teamsTds where the
 * "Opponent Passing" / "Opponent Rushing" categories carry the given
 * per-game numbers.
 *
 * @param  array<int, array{id:int, pass:float, rush:float}>  $teamsTds
 */
function fakeByteamDefense(array $teamsTds): void
{
    $teams = [];
    foreach ($teamsTds as $t) {
        $teams[] = [
            'team' => ['id' => $t['id']],
            'categories' => [
                [
                    'name'        => 'passing',
                    'displayName' => 'Opponent Passing',
                    'names'       => ['passingTouchdowns'],
                    'values'      => [$t['pass']],
                ],
                [
                    'name'        => 'rushing',
                    'displayName' => 'Opponent Rushing',
                    'names'       => ['rushingTouchdowns'],
                    'values'      => [$t['rush']],
                ],
            ],
        ];
    }

    Http::fake([
        'site.web.api.espn.com/apis/common/v3/sports/football/nfl/statistics/byteam*' => Http::response([
            'categories' => [
                ['name' => 'passing', 'names' => ['passingTouchdowns']],
                ['name' => 'rushing', 'names' => ['rushingTouchdowns']],
            ],
            'teams' => $teams,
        ]),
    ]);
}

// -----------------------------------------------------------------------------
// happy path
// -----------------------------------------------------------------------------

it('ranks the target team by TDs-allowed per game, worst defense at rank 1', function () {
    // Kansas City (ESPN id 12) allows the most TDs → rank 1.
    // Buffalo (id 2) allows the fewest → last rank.
    fakeByteamDefense([
        ['id' => 12, 'pass' => 2.5, 'rush' => 1.5],   // 4.0 TDs/g — worst
        ['id' => 21, 'pass' => 2.0, 'rush' => 1.0],   // 3.0 — mid
        ['id' => 4,  'pass' => 1.5, 'rush' => 0.5],   // 2.0 — better
        ['id' => 2,  'pass' => 1.0, 'rush' => 0.5],   // 1.5 — best
    ]);

    $svc = app(NflDefenseService::class);

    $kc  = $svc->getDefenseForPosition('KC',  'WR');
    $buf = $svc->getDefenseForPosition('BUF', 'WR');

    expect($kc)->toBeInstanceOf(NflDefenseProfile::class)
        ->and($kc->positionRank)->toBe(1)
        ->and($kc->tdsAllowedPerGame)->toBe(4.0)
        ->and($buf->positionRank)->toBe(4)
        ->and($buf->tdsAllowedPerGame)->toBe(1.5);
});

it('returns a mid-band rank for a middle-of-the-pack team', function () {
    // Give 5 teams increasing TDs allowed — target team should land in
    // the middle of the ranking.
    fakeByteamDefense([
        ['id' => 21, 'pass' => 3.0, 'rush' => 2.0], // 5.0
        ['id' => 12, 'pass' => 2.5, 'rush' => 1.5], // 4.0
        ['id' => 4,  'pass' => 2.0, 'rush' => 1.0], // 3.0 ← target
        ['id' => 3,  'pass' => 1.5, 'rush' => 0.5], // 2.0
        ['id' => 2,  'pass' => 1.0, 'rush' => 0.5], // 1.5
    ]);

    $svc = app(NflDefenseService::class);
    $cin = $svc->getDefenseForPosition('CIN', 'RB');

    expect($cin->positionRank)->toBe(3)
        ->and($cin->tdsAllowedPerGame)->toBe(3.0);
});

// -----------------------------------------------------------------------------
// guard-rails (no HTTP)
// -----------------------------------------------------------------------------

it('returns null on an unknown team code without touching the network', function () {
    expect(app(NflDefenseService::class)->getDefenseForPosition('ZZZ', 'WR'))->toBeNull();
});

it('returns null on an empty position without touching the network', function () {
    expect(app(NflDefenseService::class)->getDefenseForPosition('KC', ''))->toBeNull();
});

it('returns null on an empty team code without touching the network', function () {
    expect(app(NflDefenseService::class)->getDefenseForPosition('', 'WR'))->toBeNull();
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the byteam endpoint 500s', function () {
    Http::fake([
        'site.web.api.espn.com/*' => Http::response(null, 500),
    ]);

    expect(app(NflDefenseService::class)->getDefenseForPosition('KC', 'WR'))->toBeNull();
});

it('returns null when the response body is not an array', function () {
    Http::fake([
        'site.web.api.espn.com/*' => Http::response('nope'),
    ]);

    expect(app(NflDefenseService::class)->getDefenseForPosition('KC', 'WR'))->toBeNull();
});

it('returns null when the payload carries no teams', function () {
    Http::fake([
        'site.web.api.espn.com/*' => Http::response([
            'categories' => [
                ['name' => 'passing', 'names' => ['passingTouchdowns']],
                ['name' => 'rushing', 'names' => ['rushingTouchdowns']],
            ],
            'teams' => [],
        ]),
    ]);

    expect(app(NflDefenseService::class)->getDefenseForPosition('KC', 'WR'))->toBeNull();
});

it('returns null when the target team is missing from the payload', function () {
    // KC (id 12) is absent — only Buffalo present.
    fakeByteamDefense([
        ['id' => 2, 'pass' => 1.0, 'rush' => 0.5],
    ]);

    expect(app(NflDefenseService::class)->getDefenseForPosition('KC', 'WR'))->toBeNull();
});

it('never throws on upstream failure — always returns null', function () {
    Http::fake([
        'site.web.api.espn.com/*' => fn () => Http::response(null, 503),
    ]);

    $prof = null;
    try {
        $prof = app(NflDefenseService::class)->getDefenseForPosition('KC', 'WR');
    } catch (\Throwable $e) {
        $this->fail('getDefenseForPosition leaked: ' . $e->getMessage());
    }

    expect($prof)->toBeNull();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches per (team, position, week) — a second call within TTL skips HTTP', function () {
    fakeByteamDefense([
        ['id' => 12, 'pass' => 2.5, 'rush' => 1.5],
        ['id' => 2,  'pass' => 1.0, 'rush' => 0.5],
    ]);

    $svc = app(NflDefenseService::class);

    $svc->getDefenseForPosition('KC', 'WR');
    $svc->getDefenseForPosition('KC', 'WR');
    $svc->getDefenseForPosition('KC', 'WR');

    Http::assertSentCount(1);
});

it('does not collide caches across different team codes or positions', function () {
    fakeByteamDefense([
        ['id' => 12, 'pass' => 2.5, 'rush' => 1.5],
        ['id' => 2,  'pass' => 1.0, 'rush' => 0.5],
    ]);

    $svc = app(NflDefenseService::class);
    $svc->getDefenseForPosition('KC',  'WR');
    $svc->getDefenseForPosition('KC',  'RB');   // different position
    $svc->getDefenseForPosition('BUF', 'WR');   // different team

    Http::assertSentCount(3);
});
