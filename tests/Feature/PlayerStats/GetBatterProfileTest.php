<?php

/**
 * PlayerStatsService::getBatterProfile — batter-level modifier fetch used
 * by the /today probability formula to differentiate hitters facing the
 * same pitcher.
 *
 * These tests pin:
 *   · happy-path parsing of the season hitting endpoint into a
 *     BatterProfile (bats / slg / iso / name / powerTier)
 *   · fallback to the /people endpoint for batSide when the stats block
 *     omits it
 *   · null-on-failure for upstream 500 / empty-splits response
 *   · 3-hour cache per (mlb_id, current year) — second call skips HTTP
 *   · powerTier is computed from ISO (SLG − AVG), not read from upstream
 *   · lineupSpot is a pass-through parameter — the service never fetches
 *     it and stamps whatever the caller supplied onto the returned DTO
 */

use App\Dtos\BatterProfile;
use App\Services\PlayerStatsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Reusable OK-response builder. AVG/SLG numbers deliberately land in the
 * "plus" ISO bucket (.226) so tests can assert the tier classification
 * without duplicating threshold math.
 */
function fakeBatterStatsApi(array $overrides = []): void
{
    $avg   = $overrides['avg']   ?? '.280';
    $slg   = $overrides['slg']   ?? '.506';
    $bats  = $overrides['bats']  ?? 'R';
    $name  = $overrides['name']  ?? 'Test Batter';

    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats?stats=season*' => Http::response([
            'stats' => [[
                'group'  => ['displayName' => 'hitting'],
                'splits' => [[
                    'stat' => [
                        'avg'      => $avg,
                        'slg'      => $slg,
                        'homeRuns' => 30,
                        'rbi'      => 90,
                    ],
                ]],
            ]],
        ]),

        // /people/{id} — no query string; different pattern from /stats
        'statsapi.mlb.com/api/v1/people/*' => Http::response([
            'people' => [[
                'id'       => 123,
                'fullName' => $name,
                'batSide'  => ['code' => $bats, 'description' => 'Right'],
            ]],
        ]),
    ]);
}

// -----------------------------------------------------------------------------
// happy path
// -----------------------------------------------------------------------------

it('returns a BatterProfile with fields populated from the stats + people responses', function () {
    fakeBatterStatsApi([
        'avg'  => '.280',
        'slg'  => '.506', // ISO = .226 → "plus"
        'bats' => 'L',
        'name' => 'Test Hitter',
    ]);

    $profile = app(PlayerStatsService::class)->getBatterProfile(660271);

    expect($profile)->toBeInstanceOf(BatterProfile::class)
        ->and($profile->mlbId)->toBe(660271)
        ->and($profile->name)->toBe('Test Hitter')
        ->and($profile->bats)->toBe('L')
        ->and($profile->slg)->toEqualWithDelta(0.506, 0.0001)
        ->and($profile->iso)->toEqualWithDelta(0.226, 0.0001)
        ->and($profile->powerTier)->toBe('plus');
});

// -----------------------------------------------------------------------------
// powerTier from ISO — one representative case per bucket
// -----------------------------------------------------------------------------

it('computes powerTier from ISO for each documented bucket', function (
    string $avg,
    string $slg,
    string $expectedTier,
) {
    fakeBatterStatsApi(['avg' => $avg, 'slg' => $slg]);

    $profile = app(PlayerStatsService::class)->getBatterProfile(660271);

    expect($profile)->not->toBeNull()
        ->and($profile->powerTier)->toBe($expectedTier);
})->with([
    'elite'   => ['.300', '.560', 'elite'],   // iso = .260
    'plus'    => ['.280', '.500', 'plus'],    // iso = .220
    'average' => ['.270', '.450', 'average'], // iso = .180
    'below'   => ['.260', '.360', 'below'],   // iso = .100
]);

// -----------------------------------------------------------------------------
// lineupSpot pass-through
// -----------------------------------------------------------------------------

it('stamps the caller-supplied lineupSpot onto the returned DTO unchanged', function () {
    fakeBatterStatsApi();

    $profile = app(PlayerStatsService::class)->getBatterProfile(660271, 4);

    expect($profile)->not->toBeNull()
        ->and($profile->lineupSpot)->toBe(4);
});

it('leaves lineupSpot null when the caller supplies none', function () {
    fakeBatterStatsApi();

    $profile = app(PlayerStatsService::class)->getBatterProfile(660271);

    expect($profile)->not->toBeNull()
        ->and($profile->lineupSpot)->toBeNull();
});

// -----------------------------------------------------------------------------
// batSide fallback
// -----------------------------------------------------------------------------

it('reads batSide from the /people endpoint when the stats split omits it', function () {
    // Stats response has no batSide; only /people does.
    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats?stats=season*' => Http::response([
            'stats' => [[
                'splits' => [[
                    'stat' => ['avg' => '.280', 'slg' => '.500'],
                ]],
            ]],
        ]),
        'statsapi.mlb.com/api/v1/people/*' => Http::response([
            'people' => [[
                'fullName' => 'Switch Player',
                'batSide'  => ['code' => 'S', 'description' => 'Switch'],
            ]],
        ]),
    ]);

    $profile = app(PlayerStatsService::class)->getBatterProfile(660271);

    expect($profile)->not->toBeNull()
        ->and($profile->bats)->toBe('S');
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the stats endpoint 500s', function () {
    Http::fake([
        'statsapi.mlb.com/*' => Http::response([], 500),
    ]);

    expect(app(PlayerStatsService::class)->getBatterProfile(660271))
        ->toBeNull();
});

it('returns null when the stats response carries no hitting splits', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats?stats=season*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
        'statsapi.mlb.com/api/v1/people/*' => Http::response([
            'people' => [['fullName' => 'x', 'batSide' => ['code' => 'R']]],
        ]),
    ]);

    expect(app(PlayerStatsService::class)->getBatterProfile(660271))
        ->toBeNull();
});

it('returns null on a non-positive mlb_id without hitting the network', function () {
    // No Http::fake — preventStrayRequests would throw if we touch HTTP.
    expect(app(PlayerStatsService::class)->getBatterProfile(0))->toBeNull()
        ->and(app(PlayerStatsService::class)->getBatterProfile(-1))->toBeNull();
});

it('never throws on upstream failure — always returns null', function () {
    Http::fake([
        'statsapi.mlb.com/*' => fn () => Http::response(null, 503),
    ]);

    // If getBatterProfile leaked an exception, this test would fail
    // with the exception rather than the expectation.
    $profile = null;
    try {
        $profile = app(PlayerStatsService::class)->getBatterProfile(660271);
    } catch (\Throwable $e) {
        $this->fail('getBatterProfile leaked: ' . $e->getMessage());
    }

    expect($profile)->toBeNull();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches per (mlbId, year) — a second call within TTL skips HTTP', function () {
    fakeBatterStatsApi();

    $svc = app(PlayerStatsService::class);

    $svc->getBatterProfile(660271);
    $svc->getBatterProfile(660271);
    $svc->getBatterProfile(660271);

    // Two endpoints (stats + person) × one distinct key = 2 HTTP calls.
    Http::assertSentCount(2);
});

it('re-uses the cached profile even when a different lineupSpot is supplied', function () {
    fakeBatterStatsApi();

    $svc = app(PlayerStatsService::class);

    $first  = $svc->getBatterProfile(660271, 2);
    $second = $svc->getBatterProfile(660271, 6);

    // Still only the initial 2 HTTP calls — the second call is served
    // from cache, with the new lineupSpot layered on.
    Http::assertSentCount(2);

    expect($first->lineupSpot)->toBe(2)
        ->and($second->lineupSpot)->toBe(6)
        // Everything else stays identical between calls.
        ->and($second->mlbId)->toBe($first->mlbId)
        ->and($second->slg)->toBe($first->slg)
        ->and($second->iso)->toBe($first->iso)
        ->and($second->powerTier)->toBe($first->powerTier);
});

it('does not collide caches across different mlb ids', function () {
    fakeBatterStatsApi();

    $svc = app(PlayerStatsService::class);

    $svc->getBatterProfile(111);
    $svc->getBatterProfile(222);

    // 2 endpoints × 2 distinct keys = 4 HTTP calls.
    Http::assertSentCount(4);
});
