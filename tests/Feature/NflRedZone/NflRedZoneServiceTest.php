<?php

/**
 * NflRedZoneServiceTest — pins the season-long red-zone-usage profile that
 * feeds the TD-score red-zone modifier.
 *
 * The concrete service DEGRADES to a career-to-date proxy computed from
 * ESPN's public gamelog endpoint (see NflRedZoneService docblock) — so the
 * fixtures here mirror the ESPN gamelog shape NflRecentFormService uses.
 *
 * Covers:
 *   · happy-path parse into an NflRedZoneProfile with per-game rec/rush
 *     TDs scaled into approximate RZ target/carry shares
 *   · null when fewer than 2 games in the sample (insufficient signal)
 *   · null on non-2xx / HTTP exception / malformed JSON / non-positive id
 *   · never throws on upstream failure
 *   · 24h cache per (espnId, year) — second call skips HTTP
 *   · caches don't collide across different espn ids
 */

use App\Dtos\NflRedZoneProfile;
use App\Services\NflRedZoneService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Fake the ESPN athlete gamelog response with a labels + names header and
 * a single seasonType/category holding the given events.
 *
 * `columns` is the ordered list of stat column names — we build both the
 * short-code labels array and the longform names array from it, and each
 * event's `stats` is a value list aligned to columns.
 *
 * @param  array<int, string>              $columns  short codes, e.g. ['REC-TD','RUSH-TD']
 * @param  array<int, array<int, int>>     $events   each event = list of ints aligned to $columns
 * @param  array<int, string>              $longNames optional camelCase alias header
 */
function fakeNflRedZoneGamelog(array $columns, array $events, array $longNames = []): void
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

it('returns an NflRedZoneProfile derived from the season gamelog', function () {
    // 4 games, rec TDs: 1 + 0 + 1 + 0 = 2, rush TDs: 0 + 1 + 0 + 1 = 2
    // recTdPerGame = 0.5, rushTdPerGame = 0.5, scale factor = 4.0
    // → rzTargetsPerGame = 2.0, rzCarriesPerGame = 2.0, total = 4.0
    fakeNflRedZoneGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [
            [1, 0],
            [0, 1],
            [1, 0],
            [0, 1],
        ],
    );

    $profile = app(NflRedZoneService::class)->getProfileFor(3139477);

    expect($profile)->toBeInstanceOf(NflRedZoneProfile::class)
        ->and($profile->espnId)->toBe(3139477)
        ->and($profile->rzTargetsPerGame)->toEqualWithDelta(2.0, 0.001)
        ->and($profile->rzCarriesPerGame)->toEqualWithDelta(2.0, 0.001)
        ->and($profile->totalRzTouches)->toEqualWithDelta(4.0, 0.001);
});

it('resolves TD columns via longform names when short labels do not match', function () {
    fakeNflRedZoneGamelog(
        columns: ['A', 'B', 'C'],
        events: [
            [1, 2, 0],
            [0, 0, 1],
        ],
        longNames: ['RECEIVINGTOUCHDOWNS', 'RUSHINGTOUCHDOWNS', 'PASSINGTOUCHDOWNS'],
    );

    $profile = app(NflRedZoneService::class)->getProfileFor(3139477);

    // 2 games, rec: 1+0=1 → 0.5/g * 4 = 2.0; rush: 2+0=2 → 1.0/g * 4 = 4.0
    expect($profile)->not->toBeNull()
        ->and($profile->rzTargetsPerGame)->toEqualWithDelta(2.0, 0.001)
        ->and($profile->rzCarriesPerGame)->toEqualWithDelta(4.0, 0.001)
        ->and($profile->totalRzTouches)->toEqualWithDelta(6.0, 0.001);
});

it('ignores passing TDs (rush-only QB sample stays honest)', function () {
    // 3 games. If we accidentally summed passing TDs the total would blow
    // up; here we only care that only rushingTouchdowns is credited.
    fakeNflRedZoneGamelog(
        columns: ['PASS-TD', 'RUSH-TD'],
        events: [
            [3, 0],
            [2, 1],
            [4, 0],
        ],
    );

    $profile = app(NflRedZoneService::class)->getProfileFor(3116385);

    // rec column not present → null; rush TDs 1 across 3 games → 0.33/g * 4 = 1.333
    expect($profile)->not->toBeNull()
        ->and($profile->rzTargetsPerGame)->toBeNull()
        ->and($profile->rzCarriesPerGame)->toEqualWithDelta(1.333, 0.01)
        ->and($profile->totalRzTouches)->toEqualWithDelta(1.333, 0.01);
});

// -----------------------------------------------------------------------------
// sample-size gating
// -----------------------------------------------------------------------------

it('returns null when the sample is below the 2-game minimum', function () {
    fakeNflRedZoneGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [
            [1, 1], // only one game — 3 TDs in 60 minutes is not a season signal
        ],
    );

    expect(app(NflRedZoneService::class)->getProfileFor(3139477))->toBeNull();
});

it('returns null on an empty gamelog', function () {
    fakeNflRedZoneGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [],
    );

    expect(app(NflRedZoneService::class)->getProfileFor(3139477))->toBeNull();
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the gamelog endpoint 500s', function () {
    Http::fake([
        'site.web.api.espn.com/*' => Http::response(null, 500),
    ]);

    expect(app(NflRedZoneService::class)->getProfileFor(3139477))->toBeNull();
});

it('returns null when the response body is not an array', function () {
    Http::fake([
        'site.web.api.espn.com/*' => Http::response('nope'),
    ]);

    expect(app(NflRedZoneService::class)->getProfileFor(3139477))->toBeNull();
});

it('never throws on upstream failure — always returns null', function () {
    Http::fake([
        'site.web.api.espn.com/*' => fn () => Http::response(null, 503),
    ]);

    $profile = null;
    try {
        $profile = app(NflRedZoneService::class)->getProfileFor(3139477);
    } catch (\Throwable $e) {
        $this->fail('getProfileFor leaked: '.$e->getMessage());
    }

    expect($profile)->toBeNull();
});

it('returns null on a non-positive espnId without touching the network', function () {
    // No Http::fake — preventStrayRequests would throw if we hit HTTP.
    expect(app(NflRedZoneService::class)->getProfileFor(0))->toBeNull()
        ->and(app(NflRedZoneService::class)->getProfileFor(-5))->toBeNull();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches per (espnId, year) — a second call within TTL skips HTTP', function () {
    fakeNflRedZoneGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [
            [1, 0],
            [0, 1],
        ],
    );

    $svc = app(NflRedZoneService::class);

    $svc->getProfileFor(3139477);
    $svc->getProfileFor(3139477);
    $svc->getProfileFor(3139477);

    Http::assertSentCount(1);
});

it('does not collide caches across different espn ids', function () {
    fakeNflRedZoneGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [
            [1, 0],
            [0, 1],
        ],
    );

    $svc = app(NflRedZoneService::class);
    $svc->getProfileFor(1000);
    $svc->getProfileFor(2000);
    $svc->getProfileFor(3000);

    Http::assertSentCount(3);
});

// -----------------------------------------------------------------------------
// Wireable round-trip
// -----------------------------------------------------------------------------

it('is Wireable — toLivewire / fromLivewire round-trip preserves fields', function () {
    $original = new NflRedZoneProfile(
        espnId:           3139477,
        rzTargetsPerGame: 2.1,
        rzCarriesPerGame: 1.3,
        totalRzTouches:   3.4,
    );

    $wire  = $original->toLivewire();
    $rehyd = NflRedZoneProfile::fromLivewire($wire);

    expect($rehyd->espnId)->toBe(3139477)
        ->and($rehyd->rzTargetsPerGame)->toEqualWithDelta(2.1, 0.001)
        ->and($rehyd->rzCarriesPerGame)->toEqualWithDelta(1.3, 0.001)
        ->and($rehyd->totalRzTouches)->toEqualWithDelta(3.4, 0.001);
});
