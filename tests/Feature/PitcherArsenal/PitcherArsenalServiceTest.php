<?php

/**
 * PitcherArsenalService — MLB StatsAPI pitchArsenal integration used by the
 * /today analysis drawer.
 *
 * These tests pin:
 *   · pitchArsenal → top-N sorted pitch list with usage %
 *   · HTTP failure → null (never throws)
 *   · Cache hit → second call within TTL does not re-hit HTTP
 *   · Fringe pitches (< 3% usage) are filtered out
 *   · Free-tier hrPer9 is null (drawer renders "—" gracefully)
 */

use App\Dtos\PitcherArsenal;
use App\Services\PitcherArsenalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Happy-path arsenal fake: 4 real pitches + 1 fringe (1% eephus).
 * Usage totals to 100 across the visible four so the sort assertion
 * is deterministic.
 */
function fakeArsenalOk(): void
{
    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats*' => Http::response([
            'stats' => [[
                'splits' => [
                    ['stat' => [
                        'type' => ['code' => 'FF', 'description' => 'Four-Seam Fastball'],
                        'percentage' => '0.55',
                    ]],
                    ['stat' => [
                        'type' => ['code' => 'SL', 'description' => 'Slider'],
                        'percentage' => '0.22',
                    ]],
                    ['stat' => [
                        'type' => ['code' => 'CU', 'description' => 'Curveball'],
                        'percentage' => '0.15',
                    ]],
                    ['stat' => [
                        'type' => ['code' => 'CH', 'description' => 'Changeup'],
                        'percentage' => '0.08',
                    ]],
                    ['stat' => [
                        'type' => ['code' => 'EPH', 'description' => 'Eephus'],
                        // Fringe — must be dropped by the service.
                        'percentage' => '0.01',
                    ]],
                ],
            ]],
        ]),
    ]);
}

it('returns a DTO with 4 pitches sorted by usage desc', function () {
    fakeArsenalOk();

    $svc = app(PitcherArsenalService::class);
    $arsenal = $svc->getArsenal(12345);

    expect($arsenal)->toBeInstanceOf(PitcherArsenal::class);
    expect($arsenal->pitches)->toHaveCount(4);

    $usages = array_column($arsenal->pitches, 'usage');
    // Sorted DESC.
    $sorted = $usages;
    rsort($sorted);
    expect($usages)->toBe($sorted);

    // The four bucketed labels came out non-empty.
    $names = array_column($arsenal->pitches, 'name');
    expect($names[0])->toBe('Four-Seam Fastball');
});

it('drops fringe pitches under 3% usage', function () {
    fakeArsenalOk();

    $svc = app(PitcherArsenalService::class);
    $arsenal = $svc->getArsenal(12345);

    expect($arsenal)->not->toBeNull();

    $names = array_column($arsenal->pitches, 'name');
    // The 1% Eephus must not appear.
    expect($names)->not->toContain('Eephus');
});

it('leaves hrPer9 null when the free-tier endpoint has no per-pitch HR data', function () {
    fakeArsenalOk();

    $svc = app(PitcherArsenalService::class);
    $arsenal = $svc->getArsenal(12345);

    foreach ($arsenal->pitches as $p) {
        expect($p['hrPer9'])->toBeNull();
    }
});

it('returns null on HTTP failure without throwing', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats*' => Http::response(null, 500),
    ]);

    $svc = app(PitcherArsenalService::class);
    $arsenal = $svc->getArsenal(999);

    expect($arsenal)->toBeNull();
});

it('returns null on empty splits payload', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
    ]);

    $svc = app(PitcherArsenalService::class);
    expect($svc->getArsenal(999))->toBeNull();
});

it('caches the arsenal so a second call in the TTL does not re-fetch', function () {
    fakeArsenalOk();

    $svc = app(PitcherArsenalService::class);

    $svc->getArsenal(555);
    $firstCount = count(Http::recorded());
    expect($firstCount)->toBeGreaterThan(0);

    $svc->getArsenal(555);
    expect(count(Http::recorded()))->toBe($firstCount);
});

it('returns null for a non-positive pitcher id without hitting the network', function () {
    Http::fake([]);

    $svc = app(PitcherArsenalService::class);
    expect($svc->getArsenal(0))->toBeNull();
    expect($svc->getArsenal(-1))->toBeNull();

    expect(Http::recorded())->toBeEmpty();
});
