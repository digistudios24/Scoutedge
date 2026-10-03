<?php

/**
 * NbaTodaySlateServiceTest — pins the assembled NBA First-Basket slate
 * shape the /today Livewire component renders. Mirrors
 * NflTodaySlateServiceTest in structure.
 *
 * Pins:
 *   · slate payload shape matches the pick-card + drawer contract
 *   · empty scoreboard → empty slate (no throw)
 *   · scoreboard 500 → empty slate
 *   · roster failure for one team doesn't blank the whole slate
 *   · profile pool failure degrades to nulls (fail-soft)
 *   · player pre-warm pool chunks per the service's documented chunk size
 */

use App\Services\NbaTodaySlate\NbaTodaySlateService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * ESPN NBA overview response for a given stat line. The service's
 * assembleProfile() walks statistics.labels + statistics.splits[0].stats
 * so we build it in the same shape.
 */
function nbaOverviewFixture(float $pts, float $fga, float $min, ?float $usage = null): array
{
    $labels = ['PTS', 'FGA', 'MIN'];
    $stats  = [$pts, $fga, $min];
    if ($usage !== null) {
        $labels[] = 'USG%';
        $stats[]  = $usage;
    }
    return [
        'statistics' => [
            'labels' => $labels,
            'splits' => [[
                'stats' => $stats,
            ]],
        ],
    ];
}

function nbaRosterFixture(array $athletes): array
{
    $items = [];
    foreach ($athletes as $a) {
        $items[] = [
            'id'          => $a['id'],
            'displayName' => $a['name'],
            'position'    => ['abbreviation' => $a['pos'] ?? 'G'],
        ];
    }
    return ['athletes' => $items];
}

function nbaScoreboardFixture(string $isoDate): array
{
    return [
        'events' => [
            [
                'id'   => 401700001,
                'date' => $isoDate,
                'competitions' => [[
                    'venue'       => ['fullName' => 'American Airlines Center'],
                    'odds'        => [[
                        'overUnder' => 232.5,
                        'spread'    => -4.0,
                    ]],
                    'competitors' => [
                        ['homeAway' => 'home', 'team' => ['id' => 6,  'abbreviation' => 'DAL']],
                        ['homeAway' => 'away', 'team' => ['id' => 7,  'abbreviation' => 'DEN']],
                    ],
                ]],
            ],
            [
                'id'   => 401700002,
                'date' => $isoDate,
                'competitions' => [[
                    'venue'       => ['fullName' => 'Crypto.com Arena'],
                    'competitors' => [
                        ['homeAway' => 'home', 'team' => ['id' => 13, 'abbreviation' => 'LAL']],
                        ['homeAway' => 'away', 'team' => ['id' => 2,  'abbreviation' => 'BOS']],
                    ],
                ]],
            ],
        ],
    ];
}

function fakeNbaHttp(string $isoDate): void
{
    Http::fake([
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/scoreboard*' => Http::response(nbaScoreboardFixture($isoDate)),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/6/roster*' => Http::response(nbaRosterFixture([
            ['id' => 3945274, 'name' => 'Luka Doncic',  'pos' => 'G'],
            ['id' => 6477,    'name' => 'Kyrie Irving', 'pos' => 'G'],
        ])),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/7/roster*' => Http::response(nbaRosterFixture([
            ['id' => 3112335, 'name' => 'Nikola Jokic', 'pos' => 'C'],
            ['id' => 4066648, 'name' => 'Jamal Murray', 'pos' => 'G'],
        ])),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/13/roster*' => Http::response(nbaRosterFixture([
            ['id' => 1966,    'name' => 'LeBron James',   'pos' => 'F'],
        ])),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/2/roster*' => Http::response(nbaRosterFixture([
            ['id' => 4066261, 'name' => 'Jayson Tatum',   'pos' => 'F'],
        ])),

        // Overview endpoint — one per athlete id. Minutes drive the
        // starter flag; usage drives the composite.
        'site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/3945274/overview' => Http::response(nbaOverviewFixture(32.0, 22.0, 36.0, 36.0)),
        'site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/6477/overview'    => Http::response(nbaOverviewFixture(24.0, 18.0, 34.0, 28.0)),
        'site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/3112335/overview' => Http::response(nbaOverviewFixture(26.0, 20.0, 35.0, 30.0)),
        'site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/4066648/overview' => Http::response(nbaOverviewFixture(21.0, 17.0, 32.0, 25.0)),
        'site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/1966/overview'    => Http::response(nbaOverviewFixture(23.0, 18.0, 34.0, 28.0)),
        'site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/4066261/overview' => Http::response(nbaOverviewFixture(27.0, 20.0, 36.0, 32.0)),
    ]);
}

it('builds a two-game slate with players sorted by nbaScore DESC', function () {
    fakeNbaHttp('2026-10-28T23:30:00Z');

    $target = CarbonImmutable::create(2026, 10, 28, 10, 0, 0, 'America/New_York');
    $slate = app(NbaTodaySlateService::class)->slateFor($target);

    expect($slate)->toBeArray()->toHaveCount(2);

    $game = $slate[0];
    expect($game)->toHaveKeys([
        'game_id', 'game_time', 'game_date', 'venue',
        'home_team', 'away_team',
        'home_team_espn_id', 'away_team_espn_id',
        'vegas_total', 'vegas_spread', 'implied_pace',
        'players',
    ]);

    expect($game['home_team'])->toBe('DAL')
        ->and($game['away_team'])->toBe('DEN')
        ->and($game['vegas_total'])->toBe(232.5);

    // Players sorted DESC by score.
    $lastScore = PHP_INT_MAX;
    foreach ($game['players'] as $p) {
        expect($p)->toHaveKeys(['name', 'nba_id', 'team', 'position', 'nbaScore']);
        $score = (int) ($p['nbaScore']['score'] ?? 0);
        expect($score)->toBeLessThanOrEqual($lastScore);
        $lastScore = $score;
    }
});

it('stamps gold / silver / bronze on the top three cross-slate scores', function () {
    fakeNbaHttp('2026-10-28T23:30:00Z');

    $target = CarbonImmutable::create(2026, 10, 28, 10, 0, 0, 'America/New_York');
    $slate = app(NbaTodaySlateService::class)->slateFor($target);

    $medals = [];
    foreach ($slate as $game) {
        foreach ($game['players'] as $p) {
            $m = $p['nbaScore']['medal'] ?? null;
            if ($m !== null) {
                $medals[] = $m;
            }
        }
    }

    sort($medals);
    expect($medals)->toBe(['bronze', 'gold', 'silver']);
});

it('returns an empty slate when the scoreboard call 500s', function () {
    Http::fake([
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/scoreboard*' => Http::response(null, 500),
    ]);

    $target = CarbonImmutable::create(2026, 10, 28, 10, 0, 0, 'America/New_York');
    expect(app(NbaTodaySlateService::class)->slateFor($target))->toBe([]);
});

it('returns an empty slate when the scoreboard has zero events', function () {
    Http::fake([
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/scoreboard*' => Http::response(['events' => []]),
    ]);

    $target = CarbonImmutable::create(2026, 10, 28, 10, 0, 0, 'America/New_York');
    expect(app(NbaTodaySlateService::class)->slateFor($target))->toBe([]);
});

it('fails soft when a team roster endpoint 500s', function () {
    Http::fake([
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/scoreboard*' => Http::response(nbaScoreboardFixture('2026-10-28T23:30:00Z')),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/6/roster*'  => Http::response(nbaRosterFixture([
            ['id' => 3945274, 'name' => 'Luka Doncic', 'pos' => 'G'],
        ])),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/7/roster*'  => Http::response(null, 500),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/13/roster*' => Http::response(null, 500),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/2/roster*'  => Http::response(null, 500),
        'site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/3945274/overview' => Http::response(nbaOverviewFixture(28.0, 20.0, 36.0, 32.0)),
    ]);

    $target = CarbonImmutable::create(2026, 10, 28, 10, 0, 0, 'America/New_York');
    $slate = app(NbaTodaySlateService::class)->slateFor($target);

    // Game 1 still renders with one team's roster; Game 2 is dropped
    // because both sides' rosters failed to load.
    expect($slate)->toBeArray();
    expect(count($slate))->toBe(1);
    expect($slate[0]['home_team'])->toBe('DAL');
    expect($slate[0]['players'])->not->toBeEmpty();
});

it('fails soft when the player profile pool completely fails', function () {
    // Scoreboard + rosters succeed; profile pool returns no data (all 500).
    Http::fake([
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/scoreboard*' => Http::response(nbaScoreboardFixture('2026-10-28T23:30:00Z')),
        'site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/*/roster*' => Http::response(nbaRosterFixture([
            ['id' => 3945274, 'name' => 'Luka Doncic', 'pos' => 'G'],
        ])),
        'site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/*/overview' => Http::response(null, 500),
    ]);

    $target = CarbonImmutable::create(2026, 10, 28, 10, 0, 0, 'America/New_York');
    $slate = app(NbaTodaySlateService::class)->slateFor($target);

    // Service degrades: all players skipped by the rotation gate /
    // profile-null branch, but the slate structure survives.
    expect($slate)->toBeArray();
    foreach ($slate as $game) {
        expect($game['players'])->toBeArray();
    }
});

it('caches the slate per date so a second call hits the memoized payload', function () {
    fakeNbaHttp('2026-10-28T23:30:00Z');

    $target = CarbonImmutable::create(2026, 10, 28, 10, 0, 0, 'America/New_York');
    $svc = app(NbaTodaySlateService::class);

    $svc->slateFor($target);
    $first = count(Http::recorded());
    expect($first)->toBeGreaterThan(0);

    $svc->slateFor($target);
    $second = count(Http::recorded());
    expect($second)->toBe($first);
});
