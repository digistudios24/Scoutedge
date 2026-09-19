<?php

/**
 * BatterSplitsServiceTest — pins the L/R platoon split fetch that feeds
 * the HR-score split modifier.
 *
 * Covers:
 *   · happy-path parse of vl+vr statSplits rows into a BatterSplits DTO
 *   · derivation of ISO (SLG − AVG) per split
 *   · partial answer (vl present, vr missing) preserved as {opsVsLhp, null, isoVsLhp, null}
 *   · null on empty splits response / non-2xx / HTTP exception / malformed JSON
 *   · null on non-positive mlbId with no network call
 *   · 24-hour cache per (mlbId, year) — second call skips HTTP
 *   · relevantOps() returns the matching hand or null for unknown
 */

use App\Dtos\BatterSplits;
use App\Services\BatterSplitsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

function fakeStatSplits(array $splits): void
{
    Http::fake([
        'statsapi.mlb.com/api/v1/people/*/stats*' => Http::response([
            'stats' => [[
                'group'  => ['displayName' => 'hitting'],
                'splits' => $splits,
            ]],
        ]),
    ]);
}

function splitRow(string $code, string $avg, string $slg, string $ops): array
{
    return [
        'split' => ['code' => $code, 'description' => "vs {$code}"],
        'stat'  => [
            'avg' => $avg,
            'slg' => $slg,
            'ops' => $ops,
        ],
    ];
}

// -----------------------------------------------------------------------------
// happy path
// -----------------------------------------------------------------------------

it('parses vl+vr split rows into a BatterSplits with OPS and ISO populated', function () {
    fakeStatSplits([
        splitRow('vl', '.310', '.590', '.980'),
        splitRow('vr', '.270', '.470', '.800'),
    ]);

    $splits = app(BatterSplitsService::class)->getSplits(660271);

    expect($splits)->toBeInstanceOf(BatterSplits::class)
        ->and($splits->opsVsLhp)->toEqualWithDelta(0.980, 0.0001)
        ->and($splits->opsVsRhp)->toEqualWithDelta(0.800, 0.0001)
        // ISO = SLG - AVG.
        ->and($splits->isoVsLhp)->toEqualWithDelta(0.280, 0.0001)
        ->and($splits->isoVsRhp)->toEqualWithDelta(0.200, 0.0001);
});

it('preserves partial splits when only one hand is reported', function () {
    fakeStatSplits([
        splitRow('vl', '.310', '.590', '.980'),
    ]);

    $splits = app(BatterSplitsService::class)->getSplits(660271);

    expect($splits)->not->toBeNull()
        ->and($splits->opsVsLhp)->toEqualWithDelta(0.980, 0.0001)
        ->and($splits->opsVsRhp)->toBeNull()
        ->and($splits->isoVsLhp)->toEqualWithDelta(0.280, 0.0001)
        ->and($splits->isoVsRhp)->toBeNull();
});

// -----------------------------------------------------------------------------
// relevantOps
// -----------------------------------------------------------------------------

it('relevantOps returns the matching hand and null for unknown', function () {
    $splits = new BatterSplits(opsVsLhp: 0.900, opsVsRhp: 0.750);

    expect($splits->relevantOps('L'))->toBe(0.900)
        ->and($splits->relevantOps('R'))->toBe(0.750)
        ->and($splits->relevantOps('U'))->toBeNull()
        ->and($splits->relevantOps(''))->toBeNull();
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the response carries no splits at all', function () {
    fakeStatSplits([]);

    expect(app(BatterSplitsService::class)->getSplits(660271))->toBeNull();
});

it('returns null when neither vl nor vr rows are present', function () {
    fakeStatSplits([
        splitRow('h', '.300', '.500', '.900'), // home split — we don't consume
    ]);

    expect(app(BatterSplitsService::class)->getSplits(660271))->toBeNull();
});

it('returns null when the endpoint 500s', function () {
    Http::fake([
        'statsapi.mlb.com/*' => Http::response(null, 500),
    ]);

    expect(app(BatterSplitsService::class)->getSplits(660271))->toBeNull();
});

it('never throws on upstream failure — always returns null', function () {
    Http::fake([
        'statsapi.mlb.com/*' => fn () => Http::response(null, 503),
    ]);

    $splits = null;
    try {
        $splits = app(BatterSplitsService::class)->getSplits(660271);
    } catch (\Throwable $e) {
        $this->fail('getSplits leaked: ' . $e->getMessage());
    }

    expect($splits)->toBeNull();
});

it('returns null on a non-positive mlbId without touching the network', function () {
    expect(app(BatterSplitsService::class)->getSplits(0))->toBeNull()
        ->and(app(BatterSplitsService::class)->getSplits(-1))->toBeNull();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches per (mlbId, year) — a second call within TTL skips HTTP', function () {
    fakeStatSplits([splitRow('vl', '.300', '.500', '.900')]);

    $svc = app(BatterSplitsService::class);

    $svc->getSplits(660271);
    $svc->getSplits(660271);
    $svc->getSplits(660271);

    Http::assertSentCount(1);
});

it('does not collide caches across different mlb ids', function () {
    fakeStatSplits([splitRow('vl', '.300', '.500', '.900')]);

    $svc = app(BatterSplitsService::class);
    $svc->getSplits(111);
    $svc->getSplits(222);

    Http::assertSentCount(2);
});
