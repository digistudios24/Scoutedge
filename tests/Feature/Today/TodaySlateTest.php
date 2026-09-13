<?php

/**
 * TodaySlateService + /today Livewire component.
 *
 * Pins:
 *   · schedule parse → 2 games, home/away/starters shape
 *   · per-game hitter list is 3–5 rows drawn from public/players/mlb.json
 *   · probability_score ∈ [0, 1] (or null)
 *   · 30-minute per-date cache → 2nd call within window doesn't re-hit HTTP
 *   · schedule 500 / body empty → empty slate
 *   · /today owner-only (owner 200, non-owner 403)
 *   · flagPlayer() action redirects to /flags/new with query prefills
 */

use App\Livewire\Today;
use App\Models\User;
use App\Services\TodaySlate\TodaySlateService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');

    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Fake the entire external surface TodaySlateService touches:
 *   · MLB StatsAPI schedule — 2 games (NYY vs BOS, LAD vs SF)
 *   · MLB StatsAPI pitcher endpoints (all four) — empty splits so
 *     MlbMatchupService returns a benign context
 *   · Open-Meteo current-conditions — mild NYY / LAD payload
 */
function fakeSlateHttp(): void
{
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [
                    [
                        'teams' => [
                            'away' => [
                                'team' => ['abbreviation' => 'BOS', 'id' => 111],
                                'probablePitcher' => [
                                    'id' => 100, 'fullName' => 'BOS Ace',
                                    'pitchHand' => ['code' => 'R'],
                                ],
                            ],
                            'home' => [
                                'team' => ['abbreviation' => 'NYY', 'id' => 147],
                                'probablePitcher' => [
                                    'id' => 101, 'fullName' => 'NYY Lefty',
                                    'pitchHand' => ['code' => 'L'],
                                ],
                            ],
                        ],
                    ],
                    [
                        'teams' => [
                            'away' => [
                                'team' => ['abbreviation' => 'SF', 'id' => 137],
                                'probablePitcher' => [
                                    'id' => 200, 'fullName' => 'SF Ace',
                                    'pitchHand' => ['code' => 'R'],
                                ],
                            ],
                            'home' => [
                                'team' => ['abbreviation' => 'LAD', 'id' => 119],
                                'probablePitcher' => [
                                    'id' => 201, 'fullName' => 'LAD Righty',
                                    'pitchHand' => ['code' => 'R'],
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
        ]),
        // All pitcher endpoints — empty splits so the matchup service still
        // returns a valid (mostly-null) context without crashing the slate.
        'statsapi.mlb.com/api/v1/people/*' => Http::response([
            'stats' => [['splits' => []]],
        ]),
        // Weather — mild NYY / LAD readings.
        'api.open-meteo.com/*' => Http::response([
            'current' => [
                'temperature_2m'     => 72.0,
                'wind_speed_10m'     => 6.0,
                'wind_direction_10m' => 90,
            ],
        ]),
    ]);
}

function makeSlateOwner(): User
{
    return User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
    ]);
}

it('returns a slate of two games from the schedule fake', function () {
    fakeSlateHttp();

    $slate = app(TodaySlateService::class)->slateFor();

    expect($slate)->toBeArray()->toHaveCount(2);

    $nyy = $slate[0];
    expect($nyy['home_team'])->toBe('NYY')
        ->and($nyy['away_team'])->toBe('BOS')
        ->and($nyy['starter_home'])->toBe('NYY Lefty')
        ->and($nyy['starter_home_hand'])->toBe('L')
        ->and($nyy['starter_away'])->toBe('BOS Ace')
        ->and($nyy['starter_away_hand'])->toBe('R');

    $lad = $slate[1];
    expect($lad['home_team'])->toBe('LAD')
        ->and($lad['away_team'])->toBe('SF');
});

it('gives each game between 3 and 5 hitters', function () {
    fakeSlateHttp();

    $slate = app(TodaySlateService::class)->slateFor();

    foreach ($slate as $game) {
        $count = count($game['players']);
        expect($count)->toBeGreaterThanOrEqual(3);
        expect($count)->toBeLessThanOrEqual(5);
    }
});

it('gives every scored player a probability score in [0, 1]', function () {
    fakeSlateHttp();

    $slate = app(TodaySlateService::class)->slateFor();

    foreach ($slate as $game) {
        foreach ($game['players'] as $p) {
            $s = $p['probability_score'];
            // MLB formula always returns a numeric score; assert it lives
            // in the closed interval [0, 1].
            expect($s)->not->toBeNull();
            expect($s)->toBeGreaterThanOrEqual(0.0);
            expect($s)->toBeLessThanOrEqual(1.0);
        }
    }
});

it('caches the slate for 30 minutes per date', function () {
    fakeSlateHttp();

    $svc = app(TodaySlateService::class);

    $svc->slateFor();
    $first = count(Http::recorded());
    expect($first)->toBeGreaterThan(0);

    $svc->slateFor();
    $second = count(Http::recorded());

    // Second call must not have made new HTTP requests.
    expect($second)->toBe($first);
});

it('returns an empty slate when the schedule call fails', function () {
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response(null, 500),
    ]);

    $slate = app(TodaySlateService::class)->slateFor();

    expect($slate)->toBe([]);
});

it('owner can load /today', function () {
    fakeSlateHttp();

    $owner = makeSlateOwner();
    $this->actingAs($owner);

    $this->get('/today')->assertOk();
});

it('non-owner cannot load /today', function () {
    $user = User::factory()->create([
        'role' => 'subscriber',
        'subscription_status' => 'active',
    ]);
    $this->actingAs($user);

    $this->get('/today')->assertForbidden();
});

it('flagPlayer redirects to /flags/new with query prefills', function () {
    fakeSlateHttp();

    $owner = makeSlateOwner();
    $this->actingAs($owner);

    Livewire::test(Today::class)
        ->call('flagPlayer', 'Aaron Judge', 'NYY', 592450)
        ->assertRedirect('/flags/new?player=Aaron%20Judge&team=NYY&mlb_id=592450');
});

it('flagPlayer redirects without mlb_id when null', function () {
    fakeSlateHttp();

    $owner = makeSlateOwner();
    $this->actingAs($owner);

    Livewire::test(Today::class)
        ->call('flagPlayer', 'Some Player', 'NYY', null)
        ->assertRedirect('/flags/new?player=Some%20Player&team=NYY');
});
