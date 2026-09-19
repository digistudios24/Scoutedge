<?php

/**
 * NflTodaySlateService — pins the assembled NFL Anytime-TD slate shape that
 * the /today Livewire component (Agent 3) will render.
 *
 * Because Agent 1's NflRecentFormService / NflDefenseService concrete classes
 * may or may not have landed yet, the top of this file defines minimal shim
 * classes at those exact FQNs — but only if the real ones aren't autoloadable.
 * Once Agent 1's implementations land, the class_exists() guard picks them up
 * and the shim block is skipped. Either way, the tests below bind stub
 * instances of these types into the container so the slate service resolves.
 *
 * Pins:
 *   · slate shape matches the strict contract Agent 3 renders against
 *   · players sorted DESC by tdScore.score, top-10 per game
 *   · medals: top-3 across the WHOLE slate get gold / silver / bronze
 *   · is_indoor + weather_summary null for dome home teams
 *   · empty scoreboard → empty slate (no throw)
 *   · scoreboard 500 → empty slate
 *   · second call within 30 min hits cache (no new HTTP)
 *   · Friday routing → previews the upcoming Sunday
 *
 * See app/Services/NflTodaySlate/NflTodaySlateService.php for the producer.
 */

namespace App\Services {
    // Only defined if Agent 1 hasn't landed the real service yet. Autoload
    // is triggered by class_exists() with the default (true) second arg, so
    // when Agent 1's implementation exists on disk the shim block is bypassed.
    if (! \class_exists(\App\Services\NflRecentFormService::class)) {
        class NflRecentFormService
        {
            public function getRecentTds(int $espnAthleteId): ?\App\Dtos\NflRecentForm
            {
                return null;
            }
        }
    }

    if (! \class_exists(\App\Services\NflDefenseService::class)) {
        class NflDefenseService
        {
            public function getDefenseForPosition(string $team, string $position): ?\App\Dtos\NflDefenseProfile
            {
                return null;
            }
        }
    }
}

namespace {

    use App\Dtos\NflDefenseProfile;
    use App\Dtos\NflRecentForm;
    use App\Services\NflDefenseService;
    use App\Services\NflRecentFormService;
    use App\Services\NflTodaySlate\NflTodaySlateService;
    use Carbon\CarbonImmutable;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Http;

    /**
     * Fake NflRecentFormService — stamps a fixed recent-form for every id.
     */
    final class FakeNflRecentFormService extends NflRecentFormService
    {
        public function __construct(
            private readonly int $tdCount = 2,
            private readonly int $gamesCounted = 3,
        ) {
        }

        public function getRecentTds(int $espnPlayerId, int $lastNGames = 3): ?NflRecentForm
        {
            return new NflRecentForm(tdCount: $this->tdCount, gamesCounted: $this->gamesCounted);
        }
    }

    /**
     * Fake NflDefenseService — returns a fixed rank for any (team, position).
     * A rank of 9 is inside TdScoreService's ATTACK band so we get a
     * visible defense lift in the composite score.
     */
    final class FakeNflDefenseService extends NflDefenseService
    {
        public function __construct(
            private readonly int $positionRank = 9,
            private readonly float $tdsAllowed = 1.9,
        ) {
        }

        public function getDefenseForPosition(string $team, string $position): ?NflDefenseProfile
        {
            return new NflDefenseProfile(
                positionRank:      $this->positionRank,
                tdsAllowedPerGame: $this->tdsAllowed,
            );
        }
    }

    // -----------------------------------------------------------------------
    // Common HTTP fakes
    // -----------------------------------------------------------------------

    function fakeNflSlateHttp(): void
    {
        $scoreboard = [
            'events' => [
                [
                    'id'   => 401547500,
                    'date' => '2026-09-20T20:15:00Z', // Sunday 4:15pm ET
                    'competitions' => [[
                        'venue' => ['fullName' => 'Arrowhead Stadium'],
                        'odds'  => [[
                            'details'        => 'KC -3.5',
                            'homeTeamOdds'   => ['favorite' => true],
                            'awayTeamOdds'   => ['favorite' => false],
                        ]],
                        'competitors' => [
                            [
                                'homeAway' => 'home',
                                'team' => ['id' => 12, 'abbreviation' => 'KC'],
                            ],
                            [
                                'homeAway' => 'away',
                                'team' => ['id' => 33, 'abbreviation' => 'BAL'],
                            ],
                        ],
                    ]],
                ],
                [
                    'id'   => 401547501,
                    'date' => '2026-09-20T17:00:00Z', // Sunday 1:00pm ET
                    'competitions' => [[
                        'venue' => ['fullName' => 'Ford Field'],
                        'competitors' => [
                            [
                                'homeAway' => 'home',
                                'team' => ['id' => 8, 'abbreviation' => 'DET'], // dome
                            ],
                            [
                                'homeAway' => 'away',
                                'team' => ['id' => 7, 'abbreviation' => 'DAL'],
                            ],
                        ],
                    ]],
                ],
            ],
        ];

        $kcRoster = espnRosterFixture([
            ['id' => 4692009, 'name' => 'Isiah Pacheco',   'pos' => 'RB'],
            ['id' => 3116385, 'name' => 'Patrick Mahomes', 'pos' => 'QB'],
            ['id' => 4361307, 'name' => 'Rashee Rice',     'pos' => 'WR'],
            ['id' => 4361741, 'name' => 'Travis Kelce',    'pos' => 'TE'],
            ['id' => 999001,  'name' => 'Line Backer',     'pos' => 'LB'], // filtered out
        ]);
        $balRoster = espnRosterFixture([
            ['id' => 3916387, 'name' => 'Lamar Jackson', 'pos' => 'QB'],
            ['id' => 4241457, 'name' => 'Derrick Henry', 'pos' => 'RB'],
            ['id' => 4426515, 'name' => 'Zay Flowers',   'pos' => 'WR'],
            ['id' => 4241471, 'name' => 'Mark Andrews',  'pos' => 'TE'],
        ]);
        $detRoster = espnRosterFixture([
            ['id' => 4685720, 'name' => 'Jahmyr Gibbs',      'pos' => 'RB'],
            ['id' => 4239993, 'name' => 'Amon-Ra St. Brown', 'pos' => 'WR'],
        ]);
        $dalRoster = espnRosterFixture([
            ['id' => 4241985, 'name' => 'CeeDee Lamb',   'pos' => 'WR'],
            ['id' => 4361529, 'name' => 'Rico Dowdle',   'pos' => 'RB'],
        ]);

        Http::fake([
            'site.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard*' => Http::response($scoreboard),
            'site.api.espn.com/apis/site/v2/sports/football/nfl/teams/kc/roster*'  => Http::response($kcRoster),
            'site.api.espn.com/apis/site/v2/sports/football/nfl/teams/bal/roster*' => Http::response($balRoster),
            'site.api.espn.com/apis/site/v2/sports/football/nfl/teams/det/roster*' => Http::response($detRoster),
            'site.api.espn.com/apis/site/v2/sports/football/nfl/teams/dal/roster*' => Http::response($dalRoster),
            'api.open-meteo.com/*' => Http::response([
                'current' => [
                    'temperature_2m'     => 46.0,
                    'wind_speed_10m'     => 12.0,
                    'wind_direction_10m' => 210,
                ],
            ]),
        ]);
    }

    /**
     * Build the grouped-shape ESPN roster payload from a compact list.
     *
     * @param  array<int, array{id:int, name:string, pos:string}>  $players
     * @return array<string, mixed>
     */
    function espnRosterFixture(array $players): array
    {
        $items = [];
        foreach ($players as $p) {
            $items[] = [
                'id'          => $p['id'],
                'displayName' => $p['name'],
                'position'    => ['abbreviation' => $p['pos']],
            ];
        }

        return [
            'athletes' => [
                ['position' => 'offense', 'items' => $items],
            ],
        ];
    }

    function bindNflSlateFakes(): void
    {
        app()->instance(NflRecentFormService::class, new FakeNflRecentFormService());
        app()->instance(NflDefenseService::class,   new FakeNflDefenseService());
    }

    // -----------------------------------------------------------------------
    // Test suite
    // -----------------------------------------------------------------------

    beforeEach(function () {
        config(['app.timezone' => 'America/New_York']);
        date_default_timezone_set('America/New_York');
        Cache::flush();
        Http::preventStrayRequests();
        bindNflSlateFakes();
    });

    it('routes Friday previews to the upcoming Sunday and returns a two-game slate', function () {
        fakeNflSlateHttp();

        // Friday 2026-09-18 → next Sunday is 2026-09-20 (the scoreboard fake's date).
        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');

        $slate = app(NflTodaySlateService::class)->slateFor($friday);

        expect($slate)->toBeArray()->toHaveCount(2);

        // Games arrive in scoreboard order — KC/BAL first.
        $kc = $slate[0];
        expect($kc)
            ->toHaveKeys([
                'game_id', 'game_time', 'venue',
                'home_team', 'away_team',
                'home_team_espn_id', 'away_team_espn_id',
                'is_indoor', 'weather_summary',
                'game_script_hint', 'players',
            ]);

        expect($kc['home_team'])->toBe('KC')
            ->and($kc['away_team'])->toBe('BAL')
            ->and($kc['home_team_espn_id'])->toBe(12)
            ->and($kc['away_team_espn_id'])->toBe(33)
            ->and($kc['venue'])->toBe('Arrowhead Stadium')
            ->and($kc['is_indoor'])->toBeFalse()
            ->and($kc['game_script_hint'])->toBe('Home favored')
            ->and($kc['players'])->toBeArray();
    });

    it('emits the top-10 combined-team players sorted DESC by tdScore.score', function () {
        fakeNflSlateHttp();

        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');
        $slate = app(NflTodaySlateService::class)->slateFor($friday);

        $kc = $slate[0];
        expect(count($kc['players']))->toBeLessThanOrEqual(10);
        expect(count($kc['players']))->toBeGreaterThan(0);

        $lastScore = PHP_INT_MAX;
        foreach ($kc['players'] as $p) {
            expect($p)->toHaveKeys([
                'name', 'espn_id', 'team', 'position',
                'opponent', 'is_home', 'tdScore',
            ]);

            $td = $p['tdScore'];
            expect($td)->toHaveKeys([
                'score', 'tier', 'medal',
                'recentTd', 'opponentDefRank', 'defenseTag', 'breakdown',
            ]);

            expect($td['score'])->toBeLessThanOrEqual($lastScore);
            $lastScore = (int) $td['score'];
        }
    });

    it('stamps gold / silver / bronze on the top three players across the WHOLE slate', function () {
        fakeNflSlateHttp();

        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');
        $slate = app(NflTodaySlateService::class)->slateFor($friday);

        $medals = [];
        foreach ($slate as $game) {
            foreach ($game['players'] as $p) {
                $m = $p['tdScore']['medal'] ?? null;
                if ($m !== null) {
                    $medals[] = $m;
                }
            }
        }

        sort($medals);
        expect($medals)->toBe(['bronze', 'gold', 'silver']);
    });

    it('marks dome home teams as indoor with a null weather_summary', function () {
        fakeNflSlateHttp();

        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');
        $slate = app(NflTodaySlateService::class)->slateFor($friday);

        $det = collect($slate)->firstWhere('home_team', 'DET');
        expect($det)->not->toBeNull();
        expect($det['is_indoor'])->toBeTrue();
        expect($det['weather_summary'])->toBeNull();
    });

    it('populates a weather_summary string for outdoor stadiums when Open-Meteo returns data', function () {
        fakeNflSlateHttp();

        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');
        $slate = app(NflTodaySlateService::class)->slateFor($friday);

        $kc = collect($slate)->firstWhere('home_team', 'KC');
        expect($kc)->not->toBeNull();
        expect($kc['is_indoor'])->toBeFalse();
        expect($kc['weather_summary'])->toBeString();
        expect($kc['weather_summary'])->toContain('°F');
        expect($kc['weather_summary'])->toContain('mph');
    });

    it('caches the slate for 30 minutes per date', function () {
        fakeNflSlateHttp();

        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');
        $svc = app(NflTodaySlateService::class);

        $svc->slateFor($friday);
        $first = count(Http::recorded());
        expect($first)->toBeGreaterThan(0);

        $svc->slateFor($friday);
        $second = count(Http::recorded());
        expect($second)->toBe($first);
    });

    it('returns an empty slate when the scoreboard call 500s', function () {
        Http::fake([
            'site.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard*' => Http::response(null, 500),
        ]);

        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');

        expect(app(NflTodaySlateService::class)->slateFor($friday))->toBe([]);
    });

    it('returns an empty slate when the scoreboard has zero events', function () {
        Http::fake([
            'site.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard*' => Http::response(['events' => []]),
        ]);

        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');

        expect(app(NflTodaySlateService::class)->slateFor($friday))->toBe([]);
    });

    it('never throws when the fake fetchers return null for every player', function () {
        // Replace the "always returns data" fakes with real-shim nulls so we
        // exercise TdScoreService's null-signal branches through the slate.
        app()->instance(NflRecentFormService::class, new NflRecentFormService());
        app()->instance(NflDefenseService::class,   new NflDefenseService());

        fakeNflSlateHttp();

        $friday = CarbonImmutable::create(2026, 9, 18, 10, 0, 0, 'America/New_York');
        $slate = app(NflTodaySlateService::class)->slateFor($friday);

        expect($slate)->toBeArray();
        foreach ($slate as $game) {
            foreach ($game['players'] as $p) {
                expect($p['tdScore']['score'])->toBeGreaterThanOrEqual(0);
                expect($p['tdScore']['score'])->toBeLessThanOrEqual(100);
            }
        }
    });

    it('honors Thursday routing → same-day (TNF) instead of previewing later', function () {
        // Thursday scoreboard with a single game.
        Http::fake([
            'site.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard*' => Http::response([
                'events' => [[
                    'id'   => 401547600,
                    'date' => '2026-09-17T20:15:00Z',
                    'competitions' => [[
                        'venue' => ['fullName' => 'Highmark Stadium'],
                        'competitors' => [
                            ['homeAway' => 'home', 'team' => ['id' => 2, 'abbreviation' => 'BUF']],
                            ['homeAway' => 'away', 'team' => ['id' => 21, 'abbreviation' => 'MIA']],
                        ],
                    ]],
                ]],
            ]),
            'site.api.espn.com/apis/site/v2/sports/football/nfl/teams/buf/roster*' => Http::response(espnRosterFixture([
                ['id' => 3918298, 'name' => 'Josh Allen',        'pos' => 'QB'],
                ['id' => 4361307, 'name' => 'Khalil Shakir',    'pos' => 'WR'],
            ])),
            'site.api.espn.com/apis/site/v2/sports/football/nfl/teams/mia/roster*' => Http::response(espnRosterFixture([
                ['id' => 4241474, 'name' => 'Tyreek Hill',       'pos' => 'WR'],
                ['id' => 4362249, 'name' => 'De\'Von Achane',   'pos' => 'RB'],
            ])),
            'api.open-meteo.com/*' => Http::response([
                'current' => ['temperature_2m' => 55.0, 'wind_speed_10m' => 8.0, 'wind_direction_10m' => 45],
            ]),
        ]);

        $thursday = CarbonImmutable::create(2026, 9, 17, 10, 0, 0, 'America/New_York');
        $slate = app(NflTodaySlateService::class)->slateFor($thursday);

        expect($slate)->toHaveCount(1);
        expect($slate[0]['home_team'])->toBe('BUF');
    });
}
