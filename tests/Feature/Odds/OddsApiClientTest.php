<?php

/**
 * OddsApiClientTest — pins the HTTP contract with The Odds API free tier.
 *
 * Covers the promises the Edge Board + BestPriceResolver ride on:
 *   · happy path — events + odds flatten into the expected shape
 *   · missing key → every method returns null/[] (no HTTP)
 *   · 429 → credits force to 0, isConfigured false
 *   · 404 on a market → returns [] (not throw)
 *   · credits-remaining header parsed into cache
 *   · cache hit skips HTTP
 *   · circuit breaker trips at < 20 credits
 */

use App\Services\Odds\OddsApiClient;
use App\Support\CacheSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();

    // Default config: enabled + a fake key. Individual tests override.
    config()->set('scoutedge.odds_api.enabled', true);
    config()->set('scoutedge.odds_api.base_url', 'https://api.the-odds-api.com/v4');
    config()->set('scoutedge.odds_api.api_key', 'test-key-abc');
    config()->set('scoutedge.odds_api.regions', 'us');
    config()->set('scoutedge.odds_api.min_credits_warn', 50);
});

function oddsClient(): OddsApiClient
{
    return app(OddsApiClient::class);
}

// -----------------------------------------------------------------------------
// isConfigured
// -----------------------------------------------------------------------------

it('isConfigured returns false when the API key is missing', function () {
    config()->set('scoutedge.odds_api.api_key', null);
    expect(oddsClient()->isConfigured())->toBeFalse();
});

it('isConfigured returns false when the feature flag is off', function () {
    config()->set('scoutedge.odds_api.enabled', false);
    expect(oddsClient()->isConfigured())->toBeFalse();
});

it('isConfigured returns true when key is set and credits unknown', function () {
    expect(oddsClient()->isConfigured())->toBeTrue();
});

it('isConfigured flips false once the circuit breaker trips (< 20 credits)', function () {
    Cache::put(CacheSchema::key('odds.credits.remaining'), 10, 7200);
    expect(oddsClient()->isConfigured())->toBeFalse();
});

// -----------------------------------------------------------------------------
// fetchEventsForSport
// -----------------------------------------------------------------------------

it('fetchEventsForSport returns [] when the client is not configured', function () {
    config()->set('scoutedge.odds_api.api_key', null);
    expect(oddsClient()->fetchEventsForSport('baseball_mlb'))->toBe([]);
});

it('fetchEventsForSport parses the happy-path payload into normalized rows', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/baseball_mlb/events*' => Http::response([
            [
                'id'            => 'evt-1',
                'home_team'     => 'Yankees',
                'away_team'     => 'Red Sox',
                'commence_time' => '2026-10-03T23:05:00Z',
            ],
            [
                'id'            => 'evt-2',
                'home_team'     => 'Dodgers',
                'away_team'     => 'Giants',
                'commence_time' => '2026-10-04T02:10:00Z',
            ],
        ], 200, ['x-requests-remaining' => '200', 'x-requests-last' => '1']),
    ]);

    $events = oddsClient()->fetchEventsForSport('baseball_mlb');

    expect($events)->toHaveCount(2)
        ->and($events[0])->toMatchArray([
            'event_id' => 'evt-1', 'home_team' => 'Yankees', 'away_team' => 'Red Sox',
        ])
        ->and($events[0]['commence_time'])->toBe('2026-10-03T23:05:00Z');
});

it('fetchEventsForSport caches the response — second call skips HTTP', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/baseball_mlb/events*' => Http::response([
            ['id' => 'evt-1', 'home_team' => 'H', 'away_team' => 'A', 'commence_time' => ''],
        ], 200, ['x-requests-remaining' => '400']),
    ]);

    oddsClient()->fetchEventsForSport('baseball_mlb');
    oddsClient()->fetchEventsForSport('baseball_mlb');

    Http::assertSentCount(1);
});

it('fetchEventsForSport returns [] on 404 (sport not on free tier)', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/basketball_nba/events*' => Http::response(
            ['error_code' => 'UNKNOWN_SPORT'], 404,
            ['x-requests-remaining' => '400']
        ),
    ]);

    expect(oddsClient()->fetchEventsForSport('basketball_nba'))->toBe([]);
});

// -----------------------------------------------------------------------------
// fetchOddsForEvent
// -----------------------------------------------------------------------------

it('fetchOddsForEvent flattens bookmakers/markets/outcomes into one list', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/baseball_mlb/events/evt-1/odds*' => Http::response([
            'id'         => 'evt-1',
            'bookmakers' => [
                [
                    'key'   => 'draftkings',
                    'title' => 'DraftKings',
                    'markets' => [
                        [
                            'key'      => 'batter_home_runs',
                            'outcomes' => [
                                ['name' => 'Yes', 'description' => 'Aaron Judge', 'price' => 240],
                                ['name' => 'No',  'description' => 'Aaron Judge', 'price' => -300],
                            ],
                        ],
                    ],
                ],
                [
                    'key'   => 'fanduel',
                    'title' => 'FanDuel',
                    'markets' => [
                        [
                            'key'      => 'batter_home_runs',
                            'outcomes' => [
                                ['name' => 'Yes', 'description' => 'Aaron Judge', 'price' => 260],
                            ],
                        ],
                    ],
                ],
            ],
        ], 200, ['x-requests-remaining' => '395']),
    ]);

    $rows = oddsClient()->fetchOddsForEvent('baseball_mlb', 'evt-1', 'batter_home_runs');

    // Only "Yes" outcomes survive; "No" is dropped.
    $judgeYes = array_values(array_filter($rows, fn ($r) => strtolower($r['player_name']) === 'aaron judge' && $r['american_odds'] > 0));
    expect($judgeYes)->toHaveCount(2);
    $books = array_column($judgeYes, 'bookmaker');
    expect($books)->toContain('DraftKings')->toContain('FanDuel');
});

it('fetchOddsForEvent returns [] when the market is 404 (free-tier gap)', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/basketball_nba/events/evt-1/odds*' => Http::response(
            ['error_code' => 'INVALID_MARKET'], 404,
            ['x-requests-remaining' => '395']
        ),
    ]);

    expect(oddsClient()->fetchOddsForEvent('basketball_nba', 'evt-1', 'player_first_basket_scorer'))->toBe([]);
});

it('fetchOddsForEvent returns [] with no bookmakers (empty market payload)', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/baseball_mlb/events/evt-1/odds*' => Http::response([
            'id'         => 'evt-1',
            'bookmakers' => [],
        ], 200, ['x-requests-remaining' => '395']),
    ]);

    expect(oddsClient()->fetchOddsForEvent('baseball_mlb', 'evt-1', 'batter_home_runs'))->toBe([]);
});

// -----------------------------------------------------------------------------
// credits + circuit breaker
// -----------------------------------------------------------------------------

it('parses x-requests-remaining into the credits cache', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/baseball_mlb/events*' => Http::response(
            [], 200, ['x-requests-remaining' => '123', 'x-requests-last' => '1']
        ),
    ]);

    oddsClient()->fetchEventsForSport('baseball_mlb');

    expect(oddsClient()->creditsRemaining())->toBe(123);
});

it('forces the credits cache to 0 on a 429 (hard cap) response', function () {
    Http::fake([
        'api.the-odds-api.com/*' => Http::response(['message' => 'cap'], 429),
    ]);

    oddsClient()->fetchEventsForSport('baseball_mlb');

    expect(oddsClient()->creditsRemaining())->toBe(0)
        ->and(oddsClient()->isConfigured())->toBeFalse();
});
