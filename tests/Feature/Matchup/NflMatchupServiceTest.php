<?php

/**
 * NflMatchupService — ESPN public-feed integration for the NFL flag form.
 *
 * The service is best-effort: any upstream failure that would leave the DTO
 * useless (unknown team, unknown position, schedule fetch failure) yields
 * null; every other partial failure drops the affected field to null on
 * the DTO. These tests pin:
 *   · position parsing (WR / RB / TE / QB pick different stat columns)
 *   · wrong-sport → null (guard runs before any HTTP)
 *   · WR happy path — opponent, defensive rank, yards allowed, share trend
 *   · RB happy path uses rushing stats + carries column
 *   · 6-hour per-(team, pos, date, player) cache — second call skips HTTP
 *   · schedule endpoint 500 → null (nothing to render)
 *   · defensive stats missing → DTO still returns with the rest of the
 *     numbers, just with null in the rank / yards fields
 *   · game-script risk derivation from a spread string
 */

use App\Dtos\NflMatchupContext;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\Matchup\NflMatchupService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Build an in-memory Flag WITHOUT touching the DB — the service reads
 * scalar properties only, and this test file must never touch FlagLog /
 * active-flags / migrations / Flag persistence (per the delivery contract).
 */
function nflFlag(array $overrides = []): Flag
{
    $flag = new Flag();
    $flag->forceFill(array_merge([
        'player_name' => 'Aaron Rodgers',
        'sport'       => Sport::NFL->value,
        'team'        => 'PIT',
        'position'    => 'QB',
    ], $overrides));
    // Cast to the enum so the service's `instanceof Sport` branch runs.
    $flag->sport = Sport::from($flag->sport instanceof Sport ? $flag->sport->value : $flag->sport);

    return $flag;
}

/**
 * Complete fake for a "healthy" opponent + athlete lookup. Sport-independent
 * skeleton: individual tests can override slots via a second Http::fake().
 */
function fakeEspn(array $opts = []): void
{
    // Today's date in UTC-ish for the schedule payload — the service treats
    // "today or +24h" as the current game window.
    $today = now()->addHours(6)->toIso8601String();

    $scheduleTeamId = $opts['schedule_team_id'] ?? 23;      // PIT
    $teamAbbr       = $opts['team_abbr']        ?? 'PIT';
    $oppTeamId      = $opts['opp_team_id']      ?? 26;      // SEA
    $oppAbbr        = $opts['opp_abbr']         ?? 'SEA';
    $oddsDetails    = $opts['odds_details']     ?? 'PIT -3.0';
    $teamStatsId    = $opts['team_stats_id']    ?? $oppTeamId;

    // Build a "byteam" league-wide defense payload with all 32 teams. The
    // opponent's own value is fixed to $oppPassYds / $oppRushYds so the
    // test can assert on both the raw yards-allowed AND the derived rank.
    // Every other team's value is offset so the opponent falls at the
    // desired rank on ASC sort.
    $oppPassYds = $opts['opp_pass_yds'] ?? 241.3;   // WR/TE/QB flow value
    $oppRushYds = $opts['opp_rush_yds'] ?? 92.4;    // RB flow value
    $wantPassRank = $opts['want_pass_rank'] ?? 27;  // opp should rank 27 (soft)
    $wantRushRank = $opts['want_rush_rank'] ?? 8;   // opp should rank 8 (tough)

    // Positional stat columns — match ESPN's byteam glossary shape. The
    // stat we care about is at a fixed index; every team's values array
    // aligns to this ordering.
    $passingNames = ['passingYards', 'passingYardsPerGame', 'passingAttempts'];
    $rushingNames = ['rushingYards', 'rushingYardsPerGame', 'rushingAttempts'];
    $passIdx = 1; // passingYardsPerGame
    $rushIdx = 1; // rushingYardsPerGame

    $buildTeam = function (int $teamId, string $abbr, float $passYds, float $rushYds, ?int $passRankExplicit = null, ?int $rushRankExplicit = null) use ($passIdx, $rushIdx): array {
        // Build ranks arrays with the explicit rank at the stat index (or
        // 0 for "unknown" so the service falls back to sort-derived rank).
        $mkRanks = function (int $len, int $idx, ?int $rank): array {
            $r = array_fill(0, $len, 0);
            if ($rank !== null) {
                $r[$idx] = $rank;
            }
            return $r;
        };

        return [
            'team' => ['id' => (string) $teamId, 'abbreviation' => $abbr],
            'categories' => [
                [
                    'name'        => 'passing',
                    'displayName' => 'Opponent Passing',
                    'values'      => [$passYds * 17, $passYds, 500],
                    'ranks'       => $mkRanks(3, $passIdx, $passRankExplicit),
                ],
                [
                    'name'        => 'rushing',
                    'displayName' => 'Opponent Rushing',
                    'values'      => [$rushYds * 17, $rushYds, 400],
                    'ranks'       => $mkRanks(3, $rushIdx, $rushRankExplicit),
                ],
            ],
        ];
    };

    $teamsPayload = [];
    // The 32 unique team ids from our TEAM_IDS map — any distinct set
    // works as long as $oppTeamId is one of them.
    $allTeamIds = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17,
                    18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30, 33, 34];

    // Force the opponent to sit at the desired rank on both stats by
    // stamping ranks explicitly — the service prefers ESPN-provided ranks
    // when they're present.
    $rankPos = 1;
    foreach ($allTeamIds as $tid) {
        if ($tid === $oppTeamId) {
            $teamsPayload[] = $buildTeam($tid, 'OPP', $oppPassYds, $oppRushYds, $wantPassRank, $wantRushRank);
            continue;
        }
        // Fill in placeholder yards + ranks; the specific numbers don't
        // matter because the opponent's own rank is stamped above.
        if ($rankPos === $wantPassRank) { $rankPos++; }
        $teamsPayload[] = $buildTeam($tid, 'T'.$tid, 200.0 + $rankPos, 100.0 + $rankPos);
        $rankPos++;
    }

    $teamStatsResponse = array_key_exists('team_stats_response', $opts)
        ? $opts['team_stats_response']
        : Http::response([
            // Top-level glossary — column layout the service uses to
            // resolve stat name → positional index.
            'categories' => [
                ['name' => 'passing', 'names' => $passingNames],
                ['name' => 'rushing', 'names' => $rushingNames],
            ],
            'teams' => $teamsPayload,
        ]);

    // ---- schedule -------------------------------------------------------
    Http::fake([
        "site.api.espn.com/apis/site/v2/sports/football/nfl/teams/{$scheduleTeamId}/schedule" => Http::response([
            'events' => [
                [
                    'id'   => '401700001',
                    'date' => $today,
                    'competitions' => [[
                        'competitors' => [
                            ['id' => (string) $scheduleTeamId, 'team' => ['id' => (string) $scheduleTeamId, 'abbreviation' => $teamAbbr], 'homeAway' => 'away'],
                            ['id' => (string) $oppTeamId,      'team' => ['id' => (string) $oppTeamId,      'abbreviation' => $oppAbbr],  'homeAway' => 'home'],
                        ],
                        'odds' => [
                            ['details' => $oddsDetails, 'overUnder' => 44.5],
                        ],
                    ]],
                ],
            ],
        ]),

        // ---- opponent team defense stats (league-wide byteam) ----------
        'site.web.api.espn.com/apis/common/v3/sports/football/nfl/statistics/byteam*' => $teamStatsResponse,

        // ---- athlete search --------------------------------------------
        'site.web.api.espn.com/apis/common/v3/search*' => Http::response([
            'results' => [[
                'contents' => [[
                    'id'    => '8439',
                    'sport' => 'nfl',
                    'displayName' => 'Aaron Rodgers',
                ]],
            ]],
        ]),

        // ---- athlete gamelog -------------------------------------------
        // 3+ games; the service pulls the last 3 in order. Column 0 = ATT.
        'site.web.api.espn.com/apis/common/v3/sports/football/nfl/athletes/*/gamelog' => Http::response(
            $opts['gamelog_body'] ?? [
                'names' => ['ATT', 'CMP', 'YDS', 'TD', 'INT'],
                'seasonTypes' => [[
                    'categories' => [[
                        'events' => [
                            ['eventId' => 'g1', 'stats' => [30, 20, 250, 2, 0]],
                            ['eventId' => 'g2', 'stats' => [34, 24, 302, 3, 1]],
                            ['eventId' => 'g3', 'stats' => [38, 27, 341, 2, 0]],
                        ],
                    ]],
                ]],
            ]
        ),
    ]);
}

// -----------------------------------------------------------------------------
// wrong-sport / guard clauses
// -----------------------------------------------------------------------------

it('returns null for a non-NFL flag without making any HTTP request', function () {
    // No Http::fake() — a stray request would throw and fail the test.
    $mlbFlag = nflFlag(['sport' => Sport::MLB, 'team' => 'NYY', 'position' => 'RF']);
    $mlbFlag->sport = Sport::MLB;

    expect(app(NflMatchupService::class)->forFlag($mlbFlag))->toBeNull();
    Http::assertNothingSent();
});

it('returns null on unknown team abbreviation or unsupported position', function () {
    $bad = nflFlag(['team' => 'ZZZ']);
    expect(app(NflMatchupService::class)->forFlag($bad))->toBeNull();

    $unsupported = nflFlag(['position' => 'K']); // kickers aren't in the position map
    expect(app(NflMatchupService::class)->forFlag($unsupported))->toBeNull();

    Http::assertNothingSent();
});

// -----------------------------------------------------------------------------
// happy path (QB / passing / attempts)
// -----------------------------------------------------------------------------

it('builds a full NflMatchupContext for a QB — opponent, def rank, yards allowed, attempts trend', function () {
    fakeEspn();

    $ctx = app(NflMatchupService::class)->forFlag(nflFlag());

    expect($ctx)->toBeInstanceOf(NflMatchupContext::class)
        ->and($ctx->opponent_team_abbr)->toBe('SEA')
        ->and($ctx->opponent_def_rank_at_pos)->toBe(27)
        ->and($ctx->opponent_yards_allowed_at_pos)->toEqualWithDelta(241.3, 0.01)
        ->and($ctx->share_metric)->toBe('attempts')
        ->and($ctx->share_trend_l3)->toBe([30, 34, 38])
        ->and($ctx->league_avg_yards_at_pos)->toEqualWithDelta(225.0, 0.01)
        ->and($ctx->game_script_risk)->toBe('medium'); // PIT -3.0 → medium
});

// -----------------------------------------------------------------------------
// position-specific parsing (RB uses rushing / carries)
// -----------------------------------------------------------------------------

it('parses an RB flag through the rushing stats and the carries column', function () {
    fakeEspn([
        'schedule_team_id' => 16,      // MIN
        'team_abbr'        => 'MIN',
        'opp_team_id'      => 3,       // CHI
        'opp_abbr'         => 'CHI',
        'odds_details'     => 'MIN -1.5',
        'gamelog_body' => [
            'names' => ['CAR', 'YDS', 'AVG', 'LNG', 'TD'],
            'seasonTypes' => [[
                'categories' => [[
                    'events' => [
                        ['eventId' => 'g1', 'stats' => [14, 65, 4.6, 22, 1]],
                        ['eventId' => 'g2', 'stats' => [18, 88, 4.9, 31, 0]],
                        ['eventId' => 'g3', 'stats' => [22, 110, 5.0, 45, 2]],
                    ],
                ]],
            ]],
        ],
    ]);

    // Aaron Jones Sr., MIN, RB — from public/players/nfl.json.
    $ctx = app(NflMatchupService::class)->forFlag(nflFlag([
        'player_name' => 'Aaron Jones Sr.',
        'team'        => 'MIN',
        'position'    => 'RB',
    ]));

    expect($ctx)->not->toBeNull()
        ->and($ctx->share_metric)->toBe('carries')
        ->and($ctx->share_trend_l3)->toBe([14, 18, 22])
        // RB pulls rushingYardsPerGame from the fake stats block.
        ->and($ctx->opponent_yards_allowed_at_pos)->toEqualWithDelta(92.4, 0.01)
        ->and($ctx->opponent_def_rank_at_pos)->toBe(8)
        ->and($ctx->league_avg_yards_at_pos)->toEqualWithDelta(115.0, 0.01);
});

// -----------------------------------------------------------------------------
// caching
// -----------------------------------------------------------------------------

it('caches results per (team, pos, date, player) — a second call within TTL skips HTTP', function () {
    fakeEspn();

    $svc = app(NflMatchupService::class);
    $flag = nflFlag();

    $svc->forFlag($flag);
    $svc->forFlag($flag);
    $svc->forFlag($flag);

    // First call: schedule + team defense + athlete search + gamelog = 4.
    // Subsequent calls: all served from cache.
    Http::assertSentCount(4);
});

// -----------------------------------------------------------------------------
// failure modes
// -----------------------------------------------------------------------------

it('returns null when the schedule endpoint fails (5xx)', function () {
    Http::fake([
        'site.api.espn.com/apis/site/v2/sports/football/nfl/teams/*/schedule' => Http::response('boom', 500),
        // All other endpoints intentionally omitted — they should NOT be
        // reached because the pipeline short-circuits on schedule failure.
        '*' => Http::response('should not be called', 500),
    ]);

    expect(app(NflMatchupService::class)->forFlag(nflFlag()))->toBeNull();
});

it('still returns a DTO with null rank / yards when the team-stats endpoint 500s', function () {
    // Reuse the healthy fakes except override team stats to a 500.
    fakeEspn([
        'team_stats_response' => Http::response('nope', 500),
    ]);

    $ctx = app(NflMatchupService::class)->forFlag(nflFlag());

    expect($ctx)->toBeInstanceOf(NflMatchupContext::class)
        ->and($ctx->opponent_team_abbr)->toBe('SEA')
        ->and($ctx->opponent_def_rank_at_pos)->toBeNull()
        ->and($ctx->opponent_yards_allowed_at_pos)->toBeNull()
        // The rest of the panel still fills in from the other endpoints.
        ->and($ctx->share_trend_l3)->toBe([30, 34, 38]);
});

// -----------------------------------------------------------------------------
// game-script risk derivation
// -----------------------------------------------------------------------------

it('derives game-script risk from a spread string relative to the player team', function () {
    $svc = app(NflMatchupService::class);

    // Player on KC, KC laying 7 → strong favorite → 'low' script risk.
    expect($svc->deriveGameScriptRisk('KC -7.0', 'KC'))->toBe('low');

    // Player on DEN, KC laying 7 → DEN is a 7-point dog → 'high' risk.
    expect($svc->deriveGameScriptRisk('KC -7.0', 'DEN'))->toBe('high');

    // Small line → 'medium' either way.
    expect($svc->deriveGameScriptRisk('KC -2.5', 'KC'))->toBe('medium');
    expect($svc->deriveGameScriptRisk('KC -2.5', 'DEN'))->toBe('medium');

    // No odds string → null (don't guess).
    expect($svc->deriveGameScriptRisk(null, 'KC'))->toBeNull();
    expect($svc->deriveGameScriptRisk('', 'KC'))->toBeNull();
    expect($svc->deriveGameScriptRisk('OFF', 'KC'))->toBeNull();
});
