<?php

/**
 * NflUsageTrendServiceTest — pins the proxy snap-share / target-share trend
 * powering the pick-analysis drawer's "Usage Trend" section.
 *
 * The concrete service DEGRADES to a position-weighted proxy computed from
 * ESPN's public gamelog endpoint (see NflUsageTrendService docblock) — so
 * fixtures here mirror the same ESPN gamelog shape NflRecentFormService and
 * NflRedZoneService use.
 *
 * Covers:
 *   · happy path — WR targets normalise to a 0..1 snap share AND a 0..1
 *     target share, with L3 drawn from the tail of the gamelog
 *   · missing-player → non-2xx → null, never throws
 *   · cache-hit path — second call within TTL skips HTTP
 *   · QB → target share nulls out (no receiver prop driver)
 */

use App\Dtos\NflUsageTrend;
use App\Services\Nfl\NflUsageTrendService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Shape an ESPN gamelog response with the given column headers and events.
 *
 * `columns` is the ordered short-code label header (TGTS, REC, CAR, PA, …);
 * each event is a value row aligned to that order.
 *
 * @param  array<int, string>              $columns
 * @param  array<int, array<int, int>>     $events
 */
function fakeNflUsageGamelog(array $columns, array $events, array $longNames = []): void
{
    $labels = array_values($columns);
    $names  = $longNames !== [] ? $longNames : $labels;

    $eventRows = [];
    foreach ($events as $stats) {
        $eventRows[] = ['stats' => array_values($stats)];
    }

    Http::fake([
        'site.web.api.espn.com/apis/common/v3/sports/football/nfl/athletes/*/gamelog*' => Http::response([
            'labels'      => $labels,
            'names'       => $names,
            'seasonTypes' => [[
                'categories' => [[
                    'events' => $eventRows,
                ]],
            ]],
        ]),
    ]);
}

// -----------------------------------------------------------------------------
// happy path
// -----------------------------------------------------------------------------

it('returns a usage trend proxied from the gamelog targets for a WR', function () {
    // 5 games · targets: 4, 6, 8, 10, 12. L3 tail: 8, 10, 12 → avg 10
    // Season avg targets/g = 40 / 5 = 8.
    // Snap-share ceiling for WR = 10 targets/g (elite WR1).
    //   snapShareL3     = 10 / 10 = 1.0
    //   snapShareSeason = 8  / 10 = 0.8
    // Target-share denominator = 32 team pass attempts/g.
    //   targetShareL3     = 10 / 32 ≈ 0.3125
    //   targetShareSeason = 8  / 32 = 0.25
    fakeNflUsageGamelog(
        columns: ['TGTS', 'REC'],
        events: [
            [4, 2],
            [6, 4],
            [8, 5],
            [10, 7],
            [12, 9],
        ],
    );

    $trend = app(NflUsageTrendService::class)->fetch(3139477, 'WR');

    expect($trend)->toBeInstanceOf(NflUsageTrend::class)
        ->and($trend->snapShareL3)->toEqualWithDelta(1.0, 0.001)
        ->and($trend->snapShareSeason)->toEqualWithDelta(0.8, 0.001)
        ->and($trend->targetShareL3)->toEqualWithDelta(0.3125, 0.001)
        ->and($trend->targetShareSeason)->toEqualWithDelta(0.25, 0.001)
        ->and($trend->gamesSample)->toBe(5);
});

// -----------------------------------------------------------------------------
// failure / edge
// -----------------------------------------------------------------------------

it('returns null when the gamelog endpoint 404s (missing player)', function () {
    Http::fake([
        'site.web.api.espn.com/*' => Http::response(null, 404),
    ]);

    expect(app(NflUsageTrendService::class)->fetch(9999, 'WR'))->toBeNull();
});

it('returns null on a non-positive espn id without hitting the network', function () {
    // No Http::fake — preventStrayRequests would throw on any HTTP call.
    expect(app(NflUsageTrendService::class)->fetch(0, 'WR'))->toBeNull()
        ->and(app(NflUsageTrendService::class)->fetch(-10, 'WR'))->toBeNull();
});

it('never throws on upstream failure — collapses to null', function () {
    Http::fake([
        'site.web.api.espn.com/*' => fn () => Http::response(null, 503),
    ]);

    $trend = null;
    try {
        $trend = app(NflUsageTrendService::class)->fetch(3139477, 'WR');
    } catch (\Throwable $e) {
        $this->fail('fetch() leaked: '.$e->getMessage());
    }

    expect($trend)->toBeNull();
});

// -----------------------------------------------------------------------------
// cache
// -----------------------------------------------------------------------------

it('caches per (espnId, position, year) — repeated calls skip HTTP', function () {
    fakeNflUsageGamelog(
        columns: ['TGTS', 'REC'],
        events: [
            [5, 3],
            [7, 5],
            [9, 6],
        ],
    );

    $svc = app(NflUsageTrendService::class);
    $svc->fetch(3139477, 'WR');
    $svc->fetch(3139477, 'WR');
    $svc->fetch(3139477, 'WR');

    Http::assertSentCount(1);
});

// -----------------------------------------------------------------------------
// QB — no target share
// -----------------------------------------------------------------------------

it('nulls out target share for QBs (anytime-TD prop ≠ receiving prop)', function () {
    // 3 games · passing attempts 28, 32, 36. Season avg = 32 PA/g.
    // Snap ceiling QB = 35 → snapShareSeason = 32 / 35 ≈ 0.914.
    // Target share must be null regardless of any receiving columns.
    fakeNflUsageGamelog(
        columns: ['PA', 'REC', 'TGTS'],
        events: [
            [28, 0, 0],
            [32, 1, 1],
            [36, 0, 0],
        ],
    );

    $trend = app(NflUsageTrendService::class)->fetch(3918298, 'QB');

    expect($trend)->toBeInstanceOf(NflUsageTrend::class)
        ->and($trend->snapShareSeason)->toEqualWithDelta(32.0 / 35.0, 0.001)
        ->and($trend->targetShareL3)->toBeNull()
        ->and($trend->targetShareSeason)->toBeNull()
        ->and($trend->gamesSample)->toBe(3);
});

// -----------------------------------------------------------------------------
// Wireable round-trip
// -----------------------------------------------------------------------------

it('is Wireable — toLivewire / fromLivewire round-trips every field', function () {
    $original = new NflUsageTrend(
        snapShareL3:       0.82,
        snapShareSeason:   0.75,
        targetShareL3:     0.24,
        targetShareSeason: 0.20,
        gamesSample:       6,
    );

    $rehyd = NflUsageTrend::fromLivewire($original->toLivewire());

    expect($rehyd->snapShareL3)->toEqualWithDelta(0.82, 0.001)
        ->and($rehyd->snapShareSeason)->toEqualWithDelta(0.75, 0.001)
        ->and($rehyd->targetShareL3)->toEqualWithDelta(0.24, 0.001)
        ->and($rehyd->targetShareSeason)->toEqualWithDelta(0.20, 0.001)
        ->and($rehyd->gamesSample)->toBe(6);
});
