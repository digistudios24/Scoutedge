<?php

/**
 * NflRecentFormServiceTest — pins the last-N-games TD aggregator that feeds
 * the TD-score recent-form modifier.
 *
 * Covers:
 *   · happy-path parse of the ESPN gamelog endpoint into an NflRecentForm
 *   · sums receivingTouchdowns + rushingTouchdowns (skips passingTouchdowns)
 *   · aggregates only the LAST N game rows
 *   · empty events yield NflRecentForm(0, 0) — not null
 *   · null on non-2xx / HTTP exception / malformed JSON
 *   · null on non-positive espnPlayerId with no network call
 *   · 1-hour cache per (espnId, week, N) — second call skips HTTP
 */

use App\Dtos\NflRecentForm;
use App\Services\NflRecentFormService;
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
 * `columns` is the ordered list of stat column names — we build both
 * the short-code labels array (upper-cased) and the longform names array
 * from it, and each event's `stats` is a value list aligned with columns.
 *
 * @param  array<int, string>              $columns  short codes, e.g. ['REC','REC-TD','RUSH-TD']
 * @param  array<int, array<int, int>>     $events   each event = list of ints aligned to $columns
 */
function fakeNflGamelog(array $columns, array $events, array $longNames = []): void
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

it('returns an NflRecentForm summing receiving + rushing TDs across the last N games', function () {
    // Columns: REC-TD, RUSH-TD, PASS-TD (should be ignored)
    fakeNflGamelog(
        columns: ['REC-TD', 'RUSH-TD', 'PASS-TD'],
        events: [
            [1, 0, 0],  // 1 rec TD
            [0, 1, 0],  // 1 rush TD
            [2, 0, 3],  // 2 rec TD, and 3 passing TDs are IGNORED
        ],
    );

    $form = app(NflRecentFormService::class)->getRecentTds(3139477, 3);

    expect($form)->toBeInstanceOf(NflRecentForm::class)
        ->and($form->tdCount)->toBe(4)   // 1 + 1 + 2 (no passing)
        ->and($form->gamesCounted)->toBe(3);
});

it('takes only the LAST N game rows when the response carries more', function () {
    // 6 rows total, N=3 → only the last three matter (0 + 1 + 2 = 3 TDs)
    fakeNflGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [
            [5, 5],  // ignored
            [5, 5],  // ignored
            [5, 5],  // ignored
            [0, 0],
            [1, 0],
            [1, 1],
        ],
    );

    $form = app(NflRecentFormService::class)->getRecentTds(3139477, 3);

    expect($form->tdCount)->toBe(3)
        ->and($form->gamesCounted)->toBe(3);
});

it('handles a QB rushing-TD-only gamelog correctly (passing TDs ignored)', function () {
    fakeNflGamelog(
        columns: ['PASS-TD', 'RUSH-TD'],
        events: [
            [3, 0],  // 3 pass TD, 0 rush TD → 0 counted
            [2, 1],  // 2 pass TD, 1 rush TD → 1 counted
            [4, 0],  // 4 pass TD, 0 rush TD → 0 counted
        ],
    );

    $form = app(NflRecentFormService::class)->getRecentTds(3139477, 3);

    expect($form->tdCount)->toBe(1);
});

it('resolves TD columns via longform names when the short labels do not match', function () {
    fakeNflGamelog(
        columns: ['A', 'B', 'C'],
        events: [
            [1, 2, 0],
            [0, 0, 1],
        ],
        longNames: ['RECEIVINGTOUCHDOWNS', 'RUSHINGTOUCHDOWNS', 'PASSINGTOUCHDOWNS'],
    );

    $form = app(NflRecentFormService::class)->getRecentTds(3139477, 5);

    // rec + rush = (1+2) + (0+0) = 3 total.
    expect($form->tdCount)->toBe(3)
        ->and($form->gamesCounted)->toBe(2);
});

it('returns an NflRecentForm(0, 0) when the response has no events', function () {
    fakeNflGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [],
    );

    $form = app(NflRecentFormService::class)->getRecentTds(3139477);

    expect($form)->not->toBeNull()
        ->and($form->tdCount)->toBe(0)
        ->and($form->gamesCounted)->toBe(0);
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the gamelog endpoint 500s', function () {
    Http::fake([
        'site.web.api.espn.com/*' => Http::response(null, 500),
    ]);

    expect(app(NflRecentFormService::class)->getRecentTds(3139477))->toBeNull();
});

it('returns null when the response body is not an array', function () {
    Http::fake([
        'site.web.api.espn.com/*' => Http::response('nope'),
    ]);

    expect(app(NflRecentFormService::class)->getRecentTds(3139477))->toBeNull();
});

it('never throws on upstream failure — always returns null', function () {
    Http::fake([
        'site.web.api.espn.com/*' => fn () => Http::response(null, 503),
    ]);

    $form = null;
    try {
        $form = app(NflRecentFormService::class)->getRecentTds(3139477);
    } catch (\Throwable $e) {
        $this->fail('getRecentTds leaked: ' . $e->getMessage());
    }

    expect($form)->toBeNull();
});

it('returns null on a non-positive espnPlayerId without touching the network', function () {
    // No Http::fake — preventStrayRequests would throw if we hit HTTP.
    expect(app(NflRecentFormService::class)->getRecentTds(0))->toBeNull()
        ->and(app(NflRecentFormService::class)->getRecentTds(-5))->toBeNull();
});

it('returns null on a non-positive N without touching the network', function () {
    expect(app(NflRecentFormService::class)->getRecentTds(3139477, 0))->toBeNull()
        ->and(app(NflRecentFormService::class)->getRecentTds(3139477, -1))->toBeNull();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches per (espnId, week, N) — a second call within TTL skips HTTP', function () {
    fakeNflGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [[1, 0]],
    );

    $svc = app(NflRecentFormService::class);

    $svc->getRecentTds(3139477, 3);
    $svc->getRecentTds(3139477, 3);
    $svc->getRecentTds(3139477, 3);

    Http::assertSentCount(1);
});

it('does not collide caches across different N or espnId', function () {
    fakeNflGamelog(
        columns: ['REC-TD', 'RUSH-TD'],
        events: [[1, 0]],
    );

    $svc = app(NflRecentFormService::class);
    $svc->getRecentTds(1000, 3);
    $svc->getRecentTds(1000, 5);   // different N
    $svc->getRecentTds(2000, 3);   // different id

    Http::assertSentCount(3);
});
