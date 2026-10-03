<?php

/**
 * NhlBackToBackDetectionTest — pins the opposing-goalie back-to-back
 * detection path.
 *
 * The flag flows:
 *   NhlTodaySlateService::fetchYesterdayGoalieIds()
 *     → GoalieContext::isBackToBack (true/false)
 *     → serialized onto game['home_goalie'] / game['away_goalie']
 *     → read by GoalScoreService (+4) and by the drawer / pick-card UI
 *
 * Data source compromise: NHL's `/schedule/{date}` surface carries
 * `winningGoalie.playerId` and `losingGoalie.playerId` on completed
 * games. We union those into a flat set. A goalie who DID appear but
 * neither won nor lost (very rare, mid-game pulls) is still visible
 * on the game's live boxscore but out of scope for this proxy — a
 * known conservative edge, documented alongside the service.
 *
 * This test drives the service via reflection on the private
 * fetchYesterdayGoalieIds so we don't need a full-slate HTTP fixture
 * (roster + landing + pool fetches) to pin the b2b logic.
 */

use App\Dtos\GoalieContext;
use App\Services\Betting\VegasImpliedService;
use App\Services\Nhl\NhlLineChemistryService;
use App\Services\Nhl\NhlPowerPlayUnitsService;
use App\Services\NhlRecentFormService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\Scoring\GoalScoreService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Build a stub NHL schedule response with the given goalie ids on
 * the yesterday-date's games.
 *
 * @param  array<int, array{winning:?int, losing:?int}>  $games
 */
function fakeNhlYesterdaySchedule(string $date, array $games): array
{
    $gameRows = [];
    foreach ($games as $i => $g) {
        $gameRows[] = [
            'id' => 100 + $i,
            'homeTeam' => ['abbrev' => 'HOM'],
            'awayTeam' => ['abbrev' => 'AWY'],
            'winningGoalie' => $g['winning'] !== null ? ['playerId' => $g['winning']] : null,
            'losingGoalie'  => $g['losing']  !== null ? ['playerId' => $g['losing']]  : null,
        ];
    }

    return [
        'gameWeek' => [
            ['date' => $date, 'games' => $gameRows],
        ],
    ];
}

/** Resolve a slate-service instance with minimal collaborators. */
function nhlSlateSvc(): NhlTodaySlateService
{
    return new NhlTodaySlateService(
        new GoalScoreService(),
        app(VegasImpliedService::class),
        app(NhlRecentFormService::class),
        app(NhlLineChemistryService::class),
        app(NhlPowerPlayUnitsService::class),
    );
}

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

// -----------------------------------------------------------------------------
// yesterday-set extraction
// -----------------------------------------------------------------------------

it('unions winning + losing goalie ids from yesterday\'s schedule', function () {
    $yesterday = '2026-10-01';

    Http::fake([
        "api-web.nhle.com/v1/schedule/{$yesterday}" => Http::response(fakeNhlYesterdaySchedule($yesterday, [
            ['winning' => 8475831, 'losing' => 8477465],
            ['winning' => 8476412, 'losing' => 8471695],
        ])),
    ]);

    $svc = nhlSlateSvc();
    $m = new ReflectionMethod($svc, 'fetchYesterdayGoalieIds');
    $m->setAccessible(true);

    $set = $m->invoke($svc, CarbonImmutable::parse($yesterday));

    expect($set)->toBe([
        8475831 => true,
        8477465 => true,
        8476412 => true,
        8471695 => true,
    ]);
});

it('ignores null / zero goalie blocks (no mid-game pull data)', function () {
    $yesterday = '2026-10-01';

    Http::fake([
        "api-web.nhle.com/v1/schedule/{$yesterday}" => Http::response(fakeNhlYesterdaySchedule($yesterday, [
            ['winning' => 8475831, 'losing' => null],
            ['winning' => null,    'losing' => 8471695],
            ['winning' => 0,       'losing' => 0],
        ])),
    ]);

    $svc = nhlSlateSvc();
    $m = new ReflectionMethod($svc, 'fetchYesterdayGoalieIds');
    $m->setAccessible(true);

    $set = $m->invoke($svc, CarbonImmutable::parse($yesterday));

    expect($set)->toBe([
        8475831 => true,
        8471695 => true,
    ]);
});

it('returns an empty set when yesterday\'s schedule 500s (no throw)', function () {
    $yesterday = '2026-10-01';

    Http::fake([
        "api-web.nhle.com/v1/schedule/{$yesterday}" => Http::response(null, 500),
    ]);

    $svc = nhlSlateSvc();
    $m = new ReflectionMethod($svc, 'fetchYesterdayGoalieIds');
    $m->setAccessible(true);

    $set = $m->invoke($svc, CarbonImmutable::parse($yesterday));

    expect($set)->toBe([]);
});

// -----------------------------------------------------------------------------
// goalieContext — the actual flip
// -----------------------------------------------------------------------------

it('flips GoalieContext::isBackToBack true when the goalie id is in the yesterday set', function () {
    // Stub landing so savePct fetch doesn't fire a stray request.
    Http::fake([
        'api-web.nhle.com/v1/player/*/landing' => Http::response([
            'featuredStats' => [
                'regularSeason' => ['subSeason' => ['savePercentage' => 0.910]],
            ],
        ]),
    ]);

    $svc = nhlSlateSvc();
    $m = new ReflectionMethod($svc, 'goalieContext');
    $m->setAccessible(true);

    $ctx = $m->invoke($svc, ['nhl_id' => 8475831, 'name' => 'Igor Shesterkin'], [8475831 => true]);

    expect($ctx)->toBeInstanceOf(GoalieContext::class)
        ->and($ctx->isBackToBack)->toBeTrue()
        ->and($ctx->nhlId)->toBe(8475831);
});

it('leaves isBackToBack false when the goalie did not play yesterday', function () {
    Http::fake([
        'api-web.nhle.com/v1/player/*/landing' => Http::response([
            'featuredStats' => [
                'regularSeason' => ['subSeason' => ['savePercentage' => 0.925]],
            ],
        ]),
    ]);

    $svc = nhlSlateSvc();
    $m = new ReflectionMethod($svc, 'goalieContext');
    $m->setAccessible(true);

    // Pass a non-empty set — the service's "unknown" (null) path only
    // triggers when the set is empty entirely (schedule fetch missed).
    $ctx = $m->invoke($svc, ['nhl_id' => 8470000, 'name' => 'Linus Ullmark'], [8475831 => true]);

    expect($ctx->isBackToBack)->toBeFalse();
});

it('leaves isBackToBack null (unknown) when yesterday\'s schedule returned nothing', function () {
    Http::fake([
        'api-web.nhle.com/v1/player/*/landing' => Http::response([
            'featuredStats' => [
                'regularSeason' => ['subSeason' => ['savePercentage' => 0.912]],
            ],
        ]),
    ]);

    $svc = nhlSlateSvc();
    $m = new ReflectionMethod($svc, 'goalieContext');
    $m->setAccessible(true);

    // Empty yesterday-set → honest "unknown" instead of a false negative.
    $ctx = $m->invoke($svc, ['nhl_id' => 8475831, 'name' => 'Igor Shesterkin'], []);

    expect($ctx->isBackToBack)->toBeNull();
});
