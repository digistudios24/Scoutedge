<?php

/**
 * BestPriceResolverTest — pins the fuzzy-match + best-price selection that
 * feeds the Edge Board.
 */

use App\Services\Odds\BestPriceResolver;
use App\Services\Odds\OddsApiClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
    config()->set('scoutedge.odds_api.enabled', true);
    config()->set('scoutedge.odds_api.base_url', 'https://api.the-odds-api.com/v4');
    config()->set('scoutedge.odds_api.api_key', 'test-key-abc');
    config()->set('scoutedge.odds_api.regions', 'us');
    config()->set('scoutedge.odds_api.min_credits_warn', 50);
});

function resolver(): BestPriceResolver
{
    return app(BestPriceResolver::class);
}

// -----------------------------------------------------------------------------
// tokenizer + name matching (pure)
// -----------------------------------------------------------------------------

it('strips accents, lowercases, splits on non-alphanumeric', function () {
    $r = resolver();
    expect($r->tokenize("Shōhei Ohtani"))->toBe(['shohei', 'ohtani'])
        ->and($r->tokenize("D'Andre Swift Jr."))->toBe(['andre', 'swift', 'jr'])
        ->and($r->tokenize('José Ramírez'))->toBe(['jose', 'ramirez']);
});

it('matches last-name + any-shared-first-token across accents', function () {
    $r = resolver();
    $tokens = $r->tokenize('Shohei Ohtani');
    expect($r->namesMatch($tokens, 'Shōhei Ohtani'))->toBeTrue()
        ->and($r->namesMatch($tokens, 'Ohtani, Shohei'))->toBeTrue()
        ->and($r->namesMatch($tokens, 'Mike Trout'))->toBeFalse();
});

it('requires BOTH last-name and >= 2 shared tokens — rejects shared-first-name noise', function () {
    $r = resolver();
    $tokens = $r->tokenize('Luis Garcia');
    // Different Luis — only one token in common. Reject.
    expect($r->namesMatch($tokens, 'Luis Severino'))->toBeFalse();
    // Same Luis — two tokens, surname shared. Accept.
    expect($r->namesMatch($tokens, 'Luis Garcia'))->toBeTrue();
});

it('tolerates Jr / III / middle-name variance', function () {
    $r = resolver();
    $tokens = $r->tokenize('Patrick Mahomes');
    expect($r->namesMatch($tokens, 'Patrick Mahomes II'))->toBeTrue();
});

// -----------------------------------------------------------------------------
// resolve — happy path, best-price selection
// -----------------------------------------------------------------------------

it('returns the best available American odds for a matched player', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/baseball_mlb/events*' => Http::response([
            ['id' => 'evt-1', 'home_team' => 'H', 'away_team' => 'A', 'commence_time' => ''],
        ], 200, ['x-requests-remaining' => '300']),

        'api.the-odds-api.com/v4/sports/baseball_mlb/events/evt-1/odds*' => Http::response([
            'bookmakers' => [
                [
                    'key' => 'dk', 'title' => 'DraftKings',
                    'markets' => [[
                        'key' => 'batter_home_runs',
                        'outcomes' => [
                            ['name' => 'Yes', 'description' => 'Aaron Judge', 'price' => 230],
                        ],
                    ]],
                ],
                [
                    'key' => 'fd', 'title' => 'FanDuel',
                    'markets' => [[
                        'key' => 'batter_home_runs',
                        'outcomes' => [
                            ['name' => 'Yes', 'description' => 'Aaron Judge', 'price' => 260],
                        ],
                    ]],
                ],
            ],
        ], 200, ['x-requests-remaining' => '299']),
    ]);

    $hit = resolver()->resolve('MLB', 'Aaron Judge', 'Anytime HR');

    // FanDuel's +260 is a bigger payout for the bettor than DraftKings' +230.
    expect($hit)->toBe(['book' => 'FanDuel', 'american_odds' => 260]);
});

it('picks the closer-to-zero favorite price when both quotes are negative', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/americanfootball_nfl/events*' => Http::response([
            ['id' => 'evt-1', 'home_team' => 'H', 'away_team' => 'A', 'commence_time' => ''],
        ], 200, ['x-requests-remaining' => '300']),

        'api.the-odds-api.com/v4/sports/americanfootball_nfl/events/evt-1/odds*' => Http::response([
            'bookmakers' => [
                [
                    'key' => 'dk', 'title' => 'DraftKings',
                    'markets' => [[
                        'key' => 'player_anytime_td',
                        'outcomes' => [
                            ['name' => 'Yes', 'description' => 'Christian McCaffrey', 'price' => -140],
                        ],
                    ]],
                ],
                [
                    'key' => 'fd', 'title' => 'FanDuel',
                    'markets' => [[
                        'key' => 'player_anytime_td',
                        'outcomes' => [
                            ['name' => 'Yes', 'description' => 'Christian McCaffrey', 'price' => -120],
                        ],
                    ]],
                ],
            ],
        ], 200, ['x-requests-remaining' => '299']),
    ]);

    // -120 pays better than -140.
    expect(resolver()->resolve('NFL', 'Christian McCaffrey', 'Anytime TD'))
        ->toBe(['book' => 'FanDuel', 'american_odds' => -120]);
});

it('matches a player across accent-stripped first names', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/baseball_mlb/events*' => Http::response([
            ['id' => 'evt-1', 'home_team' => 'H', 'away_team' => 'A', 'commence_time' => ''],
        ], 200, ['x-requests-remaining' => '300']),

        'api.the-odds-api.com/v4/sports/baseball_mlb/events/evt-1/odds*' => Http::response([
            'bookmakers' => [[
                'key' => 'dk', 'title' => 'DraftKings',
                'markets' => [[
                    'key' => 'batter_home_runs',
                    'outcomes' => [
                        ['name' => 'Yes', 'description' => 'José Ramírez', 'price' => 500],
                    ],
                ]],
            ]],
        ], 200, ['x-requests-remaining' => '299']),
    ]);

    expect(resolver()->resolve('MLB', 'Jose Ramirez', 'Anytime HR'))
        ->toBe(['book' => 'DraftKings', 'american_odds' => 500]);
});

// -----------------------------------------------------------------------------
// resolve — unknown player / unknown sport / missing key → null
// -----------------------------------------------------------------------------

it('returns null when no bookmaker row matches the player name', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/baseball_mlb/events*' => Http::response([
            ['id' => 'evt-1', 'home_team' => 'H', 'away_team' => 'A', 'commence_time' => ''],
        ], 200, ['x-requests-remaining' => '300']),

        'api.the-odds-api.com/v4/sports/baseball_mlb/events/evt-1/odds*' => Http::response([
            'bookmakers' => [[
                'key' => 'dk', 'title' => 'DraftKings',
                'markets' => [[
                    'key' => 'batter_home_runs',
                    'outcomes' => [
                        ['name' => 'Yes', 'description' => 'Mike Trout', 'price' => 400],
                    ],
                ]],
            ]],
        ], 200, ['x-requests-remaining' => '299']),
    ]);

    expect(resolver()->resolve('MLB', 'Aaron Judge', 'Anytime HR'))->toBeNull();
});

it('returns null when the API key is missing', function () {
    config()->set('scoutedge.odds_api.api_key', null);
    expect(resolver()->resolve('MLB', 'Aaron Judge', 'Anytime HR'))->toBeNull();
});

it('returns null for an unknown sport slug', function () {
    expect(resolver()->resolve('MMA', 'Someone', 'KO'))->toBeNull();
});

it('bubbles up null when the sport has no events on the free tier', function () {
    Http::fake([
        'api.the-odds-api.com/v4/sports/icehockey_nhl/events*' => Http::response([], 200, ['x-requests-remaining' => '300']),
    ]);
    expect(resolver()->resolve('NHL', 'Connor McDavid', 'Anytime Goal'))->toBeNull();
});
