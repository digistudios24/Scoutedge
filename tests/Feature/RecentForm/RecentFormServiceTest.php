<?php

/**
 * RecentFormServiceTest — pins the last-N-games HR aggregator that feeds
 * the HR-score recent-form modifier.
 *
 * Covers:
 *   · happy-path parse of the gameLog endpoint into a RecentForm
 *   · aggregates only the LAST N game rows (older rows ignored)
 *   · empty splits response yields RecentForm(0, 0, null) — not null
 *   · null on non-2xx / HTTP exception / malformed JSON
 *   · null on non-positive mlbId with no network call
 *   · 1-hour cache per (mlbId, year, N) — second call skips HTTP
 */

use App\Dtos\RecentForm;
use App\Services\RecentFormService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

function fakeGameLog(array $splits): void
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

function gameRow(int $ab, int $h, int $hr, int $doubles = 0, int $triples = 0): array
{
    return [
        'stat' => [
            'atBats'   => $ab,
            'hits'     => $h,
            'homeRuns' => $hr,
            'doubles'  => $doubles,
            'triples'  => $triples,
        ],
    ];
}

// -----------------------------------------------------------------------------
// happy path
// -----------------------------------------------------------------------------

it('returns a RecentForm with HR totals across the last N games', function () {
    fakeGameLog([
        gameRow(ab: 4, h: 1, hr: 1),
        gameRow(ab: 4, h: 2, hr: 0),
        gameRow(ab: 3, h: 1, hr: 1),
        gameRow(ab: 4, h: 0, hr: 0),
        gameRow(ab: 5, h: 2, hr: 1),
    ]);

    $form = app(RecentFormService::class)->getRecentForm(660271, 10);

    expect($form)->toBeInstanceOf(RecentForm::class)
        ->and($form->hrCount)->toBe(3)
        ->and($form->gamesCounted)->toBe(5)
        ->and($form->recentSlg)->not->toBeNull();
});

it('takes only the LAST N game rows when the response carries more', function () {
    // 12 rows, but N=3 → only the last three matter (2 HR total).
    $splits = [];
    for ($i = 0; $i < 9; $i++) {
        $splits[] = gameRow(ab: 4, h: 1, hr: 5); // early rows, ignored
    }
    $splits[] = gameRow(ab: 4, h: 1, hr: 1);
    $splits[] = gameRow(ab: 4, h: 0, hr: 0);
    $splits[] = gameRow(ab: 4, h: 2, hr: 1);

    fakeGameLog($splits);

    $form = app(RecentFormService::class)->getRecentForm(660271, 3);

    expect($form->hrCount)->toBe(2)
        ->and($form->gamesCounted)->toBe(3);
});

it('returns a RecentForm(0, 0, null) when the response has no splits', function () {
    fakeGameLog([]);

    $form = app(RecentFormService::class)->getRecentForm(660271);

    expect($form)->not->toBeNull()
        ->and($form->hrCount)->toBe(0)
        ->and($form->gamesCounted)->toBe(0)
        ->and($form->recentSlg)->toBeNull();
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the gameLog endpoint 500s', function () {
    Http::fake([
        'statsapi.mlb.com/*' => Http::response(null, 500),
    ]);

    expect(app(RecentFormService::class)->getRecentForm(660271))->toBeNull();
});

it('returns null when the response body is malformed', function () {
    Http::fake([
        'statsapi.mlb.com/*' => Http::response(['stats' => 'not an array']),
    ]);

    expect(app(RecentFormService::class)->getRecentForm(660271))->toBeNull();
});

it('never throws on upstream failure — always returns null', function () {
    Http::fake([
        'statsapi.mlb.com/*' => fn () => Http::response(null, 503),
    ]);

    $form = null;
    try {
        $form = app(RecentFormService::class)->getRecentForm(660271);
    } catch (\Throwable $e) {
        $this->fail('getRecentForm leaked: ' . $e->getMessage());
    }

    expect($form)->toBeNull();
});

it('returns null on a non-positive mlbId without touching the network', function () {
    // No Http::fake — preventStrayRequests would throw if we hit HTTP.
    expect(app(RecentFormService::class)->getRecentForm(0))->toBeNull()
        ->and(app(RecentFormService::class)->getRecentForm(-5))->toBeNull();
});

it('returns null on a non-positive N without touching the network', function () {
    expect(app(RecentFormService::class)->getRecentForm(660271, 0))->toBeNull()
        ->and(app(RecentFormService::class)->getRecentForm(660271, -1))->toBeNull();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches per (mlbId, year, N) — a second call within TTL skips HTTP', function () {
    fakeGameLog([gameRow(ab: 4, h: 1, hr: 1)]);

    $svc = app(RecentFormService::class);

    $svc->getRecentForm(660271, 10);
    $svc->getRecentForm(660271, 10);
    $svc->getRecentForm(660271, 10);

    Http::assertSentCount(1);
});

it('does not collide caches across different N or mlbId', function () {
    fakeGameLog([gameRow(ab: 4, h: 1, hr: 1)]);

    $svc = app(RecentFormService::class);
    $svc->getRecentForm(111, 10);
    $svc->getRecentForm(111, 5);   // different N
    $svc->getRecentForm(222, 10);  // different id

    Http::assertSentCount(3);
});
