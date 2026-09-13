<?php

/**
 * NbaMatchupService — ESPN NBA free-feed integration for the flag form's
 * matchup panel.
 *
 * The service is best-effort: an outright upstream failure returns null
 * so the form can render without a matchup card. On a successful-but-
 * empty response (preseason, off day) it returns a partial DTO with
 * mostly-null fields so the panel can render its empty state.
 *
 * These tests pin:
 *   · non-NBA sport short-circuits without any HTTP call
 *   · happy-path opponent + pace + DvP-proxy extraction
 *   · back-to-back detection when today + yesterday both have games
 *   · 6-hour per-(team, date) cache — 2nd call skips HTTP
 *   · null return on 500 schedule response
 *   · preseason / empty schedule → partial DTO (not null)
 *   · off-injury heuristic from athlete gamelog when an ESPN id is given
 *   · missing team code → null without any HTTP call
 */

use App\Dtos\NbaMatchupContext;
use App\Models\Flag;
use App\Models\User;
use App\Services\Matchup\NbaMatchupService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Build (but do not persist) a Flag with predictable NBA fields. Kept
 * out of the DB so the tests don't need migrations for what is really an
 * HTTP-boundary check.
 */
function nbaFlag(array $overrides = []): Flag
{
    $flag = new Flag();
    $flag->forceFill(array_merge([
        'id'                     => 1,
        'user_id'                => 1,
        'player_name'            => 'LeBron James',
        'sport'                  => 'NBA',
        'team'                   => 'LAL',
        'position'               => 'F',
        'observation_note'       => '',
        'confidence_tier'        => 'high',
        'conversion_window_days' => 2,
        'flagged_date'           => '2026-11-15',
        'window_closes_at'       => '2026-11-17',
        'sport_data'             => [],
    ], $overrides));

    return $flag;
}

/**
 * Standard schedule fixture: opponent = BOS on flag date (2026-11-15),
 * a prior game one day earlier (back-to-back), and a random future game.
 */
function fakeLalSchedule(): array
{
    return [
        'events' => [
            [
                'id'   => '401001',
                'date' => '2026-11-14T02:00Z',
                'competitions' => [[
                    'date' => '2026-11-14T02:00Z',
                    'competitors' => [
                        ['homeAway' => 'home', 'team' => ['id' => 13, 'abbreviation' => 'LAL']],
                        ['homeAway' => 'away', 'team' => ['id' => 15, 'abbreviation' => 'MIN']],
                    ],
                ]],
            ],
            [
                'id'   => '401002',
                'date' => '2026-11-15T03:00Z',
                'competitions' => [[
                    'date' => '2026-11-15T03:00Z',
                    'competitors' => [
                        ['homeAway' => 'home', 'team' => ['id' => 13, 'abbreviation' => 'LAL']],
                        ['homeAway' => 'away', 'team' => ['id' => 2,  'abbreviation' => 'BOS']],
                    ],
                ]],
            ],
            [
                'id'   => '401003',
                'date' => '2026-11-18T03:00Z',
                'competitions' => [[
                    'date' => '2026-11-18T03:00Z',
                    'competitors' => [
                        ['homeAway' => 'home', 'team' => ['id' => 13, 'abbreviation' => 'LAL']],
                        ['homeAway' => 'away', 'team' => ['id' => 14, 'abbreviation' => 'MIA']],
                    ],
                ]],
            ],
        ],
    ];
}

function fakeOpponentStatistics(): array
{
    return [
        'results' => [
            'stats' => [
                'categories' => [
                    [
                        'name'  => 'offensive',
                        'stats' => [
                            ['name' => 'pace',             'value' => 103.4, 'displayValue' => '103.4'],
                            ['name' => 'avgPoints',        'value' => 118.2],
                        ],
                    ],
                    [
                        'name'  => 'defensive',
                        'stats' => [
                            ['name' => 'avgPointsAgainst', 'value' => 117.8, 'displayValue' => '117.8'],
                        ],
                    ],
                ],
            ],
        ],
    ];
}

// -----------------------------------------------------------------------------
// guard rails
// -----------------------------------------------------------------------------

it('returns null for non-NBA flags without touching the network', function () {
    Http::fake();

    $flag = nbaFlag(['sport' => 'MLB']);

    expect(app(NbaMatchupService::class)->forFlag($flag))->toBeNull();

    Http::assertNothingSent();
});

it('returns null when the team code is missing without touching the network', function () {
    Http::fake();

    $flag = nbaFlag(['team' => '']);

    expect(app(NbaMatchupService::class)->forFlag($flag))->toBeNull();

    Http::assertNothingSent();
});

// -----------------------------------------------------------------------------
// happy path
// -----------------------------------------------------------------------------

it('parses opponent, pace, DvP proxy, and back-to-back from ESPN feeds', function () {
    Http::fake([
        'site.api.espn.com/*teams/lal/schedule*'   => Http::response(fakeLalSchedule()),
        'site.api.espn.com/*teams/2/statistics*'   => Http::response(fakeOpponentStatistics()),
    ]);

    $ctx = app(NbaMatchupService::class)->forFlag(nbaFlag());

    expect($ctx)->toBeInstanceOf(NbaMatchupContext::class)
        ->and($ctx->opponent_team_abbr)->toBe('BOS')
        ->and($ctx->opponent_pace)->toEqualWithDelta(103.4, 0.01)
        ->and($ctx->opponent_dvp_at_pos)->toEqualWithDelta(117.8, 0.01)
        ->and($ctx->back_to_back)->toBeTrue()
        // Consecutive-calendar-day games ⇒ 1 day since last game. The B2B
        // signal is carried by back_to_back, not by clamping this to 0.
        ->and($ctx->rest_days)->toBe(1)
        ->and($ctx->off_injury)->toBeNull();
});

it('detects a non back-to-back when yesterday has no game', function () {
    // Same fixture, but drop yesterday's game so only today remains.
    $schedule = fakeLalSchedule();
    array_splice($schedule['events'], 0, 1);

    Http::fake([
        'site.api.espn.com/*teams/lal/schedule*' => Http::response($schedule),
        'site.api.espn.com/*teams/2/statistics*' => Http::response(fakeOpponentStatistics()),
    ]);

    $ctx = app(NbaMatchupService::class)->forFlag(nbaFlag());

    expect($ctx)->not->toBeNull()
        ->and($ctx->back_to_back)->toBeFalse()
        // rest_days is null when no PRIOR game exists on the schedule.
        ->and($ctx->rest_days)->toBeNull();
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches per (team, date) — a second forFlag() call skips the HTTP layer', function () {
    Http::fake([
        'site.api.espn.com/*teams/lal/schedule*' => Http::response(fakeLalSchedule()),
        'site.api.espn.com/*teams/2/statistics*' => Http::response(fakeOpponentStatistics()),
    ]);

    $svc = app(NbaMatchupService::class);

    $svc->forFlag(nbaFlag());
    $svc->forFlag(nbaFlag());
    $svc->forFlag(nbaFlag());

    // schedule (1) + opponent stats (1) — cached for the two follow-ups.
    Http::assertSentCount(2);
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the schedule call fails with a 500', function () {
    Http::fake([
        'site.api.espn.com/*teams/lal/schedule*' => Http::response('boom', 500),
    ]);

    expect(app(NbaMatchupService::class)->forFlag(nbaFlag()))->toBeNull();
});

it('returns a partial context on preseason / empty schedule', function () {
    Http::fake([
        // Successful schedule but no events — the preseason case.
        'site.api.espn.com/*teams/lal/schedule*' => Http::response(['events' => []]),
    ]);

    $ctx = app(NbaMatchupService::class)->forFlag(nbaFlag());

    expect($ctx)->toBeInstanceOf(NbaMatchupContext::class)
        ->and($ctx->opponent_team_abbr)->toBeNull()
        ->and($ctx->opponent_pace)->toBeNull()
        ->and($ctx->opponent_dvp_at_pos)->toBeNull()
        ->and($ctx->back_to_back)->toBeNull()
        ->and($ctx->rest_days)->toBeNull()
        ->and($ctx->off_injury)->toBeNull();
});

it('degrades pace + DvP to null when opponent stats endpoint fails but keeps opponent + b2b', function () {
    Http::fake([
        'site.api.espn.com/*teams/lal/schedule*' => Http::response(fakeLalSchedule()),
        'site.api.espn.com/*teams/2/statistics*' => Http::response('boom', 502),
    ]);

    $ctx = app(NbaMatchupService::class)->forFlag(nbaFlag());

    expect($ctx)->not->toBeNull()
        ->and($ctx->opponent_team_abbr)->toBe('BOS')
        ->and($ctx->back_to_back)->toBeTrue()
        ->and($ctx->opponent_pace)->toBeNull()
        ->and($ctx->opponent_dvp_at_pos)->toBeNull();
});

// -----------------------------------------------------------------------------
// athlete gamelog (opt-in via sport_data.espn_athlete_id)
// -----------------------------------------------------------------------------

it('flags off_injury=true when the most recent gamelog row has minutes < 15', function () {
    Http::fake([
        'site.api.espn.com/*teams/lal/schedule*'          => Http::response(fakeLalSchedule()),
        'site.api.espn.com/*teams/2/statistics*'          => Http::response(fakeOpponentStatistics()),
        'site.api.espn.com/*athletes/1966/gamelog*'       => Http::response([
            'events' => [
                ['gameDate' => '2026-11-10T03:00Z', 'minutes' => 32],
                ['gameDate' => '2026-11-14T03:00Z', 'minutes' => 8],   // <- most recent, low minutes
            ],
        ]),
    ]);

    $flag = nbaFlag(['sport_data' => ['espn_athlete_id' => 1966]]);

    $ctx = app(NbaMatchupService::class)->forFlag($flag);

    expect($ctx)->not->toBeNull()
        ->and($ctx->off_injury)->toBeTrue();
});
