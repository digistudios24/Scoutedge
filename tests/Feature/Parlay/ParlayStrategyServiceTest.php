<?php

/**
 * ParlayStrategyService — four strategy modes against fixture slates.
 *
 * Keeps the fixture arrays tiny on purpose: each test shapes exactly
 * the data a given strategy needs so the assertion isolates the
 * selection rule under test. Shapes mirror the real TodaySlate*
 * payloads (hrScore/tdScore/goalScore sub-arrays, team_implied,
 * player ids).
 */

use App\Services\Parlay\ParlayStrategyService;

function parlaySvc(): ParlayStrategyService
{
    return app(ParlayStrategyService::class);
}

/**
 * MLB fixture builder — one or two games with per-player hrScore shape.
 *
 * @param  array<int, array<int, array<string, mixed>>>  $gamesPlayers
 * @return array<int, array<string, mixed>>
 */
function mlbSlate(array $gamesPlayers): array
{
    $out = [];
    foreach ($gamesPlayers as $gi => $players) {
        $out[] = [
            'game_id'   => 1000 + $gi,
            'home_team' => 'HOM'.$gi,
            'away_team' => 'AWY'.$gi,
            'players'   => $players,
        ];
    }
    return $out;
}

function mlbPlayer(string $name, string $team, int $score, int $recentHr = 2, float $teamImplied = 5.0, int $mlbId = 0): array
{
    static $idSeq = 1;
    return [
        'name'         => $name,
        'team'         => $team,
        'mlb_id'       => $mlbId > 0 ? $mlbId : ($idSeq++),
        'team_implied' => $teamImplied,
        'headshot'     => null,
        'hrScore'      => ['score' => $score, 'tier' => 'elite', 'recentHr' => $recentHr],
    ];
}

function nflPlayer(string $name, string $team, string $pos, int $score, int $recentTd = 1, float $teamImplied = 24.0): array
{
    static $idSeq = 1;
    return [
        'name'         => $name,
        'team'         => $team,
        'espn_id'      => $idSeq++,
        'position'     => $pos,
        'team_implied' => $teamImplied,
        'headshot'     => null,
        'tdScore'      => ['score' => $score, 'tier' => 'elite', 'recentTd' => $recentTd],
    ];
}

function nhlPlayer(string $name, string $team, int $score, string $ppRole = 'PP1', int $recentGoals = 1, float $teamImplied = 3.5): array
{
    static $idSeq = 1;
    return [
        'name'         => $name,
        'team'         => $team,
        'nhl_id'       => $idSeq++,
        'position'     => 'C',
        'team_implied' => $teamImplied,
        'headshot'     => null,
        'goalScore'    => ['score' => $score, 'tier' => 'elite', 'recentGoals' => $recentGoals, 'ppRole' => $ppRole],
    ];
}

// ---------------------------------------------------------------
// Empty-slate / insufficient-leg behaviour
// ---------------------------------------------------------------

it('returns null when the slate is empty', function () {
    $result = parlaySvc()->build('MLB', ParlayStrategyService::MODE_CHALK, []);
    expect($result)->toBeNull();
});

it('returns null when chalk stack can find fewer than three elite legs on one team', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('A', 'NYY', 90),
            mlbPlayer('B', 'NYY', 85),
            // Third NYY is below elite cut (70) → chalk should fail.
            mlbPlayer('C', 'NYY', 60),
            mlbPlayer('D', 'LAD', 90),
            mlbPlayer('E', 'LAD', 88),
        ],
    ]);

    $result = parlaySvc()->build('MLB', ParlayStrategyService::MODE_CHALK, $slate);
    expect($result)->toBeNull();
});

// ---------------------------------------------------------------
// CHALK STACK
// ---------------------------------------------------------------

it('picks three elite legs from the single eligible team for chalk stack', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('Judge', 'NYY', 92, teamImplied: 5.8),
            mlbPlayer('Stanton', 'NYY', 88, teamImplied: 5.8),
            mlbPlayer('Soto', 'NYY', 85, teamImplied: 5.8),
            mlbPlayer('Freeman', 'LAD', 90, teamImplied: 5.5),
            // LAD only has two elites so chalk must pick NYY.
            mlbPlayer('Betts', 'LAD', 86, teamImplied: 5.5),
            mlbPlayer('Smith', 'LAD', 60, teamImplied: 5.5),
        ],
    ]);

    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_CHALK, $slate);
    expect($parlay)->not->toBeNull();
    expect($parlay['legs'])->toHaveCount(3);
    expect(collect($parlay['legs'])->pluck('team')->unique()->values()->all())->toBe(['NYY']);
    expect(collect($parlay['legs'])->pluck('name')->all())->toContain('Judge', 'Stanton', 'Soto');
});

it('tiebreaks chalk stack by team implied when score ties', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('A', 'LOW', 90, teamImplied: 4.6),
            mlbPlayer('B', 'LOW', 88, teamImplied: 4.6),
            mlbPlayer('C', 'LOW', 85, teamImplied: 4.6),
            mlbPlayer('D', 'HOT', 90, teamImplied: 6.1),
            mlbPlayer('E', 'HOT', 88, teamImplied: 6.1),
            mlbPlayer('F', 'HOT', 85, teamImplied: 6.1),
        ],
    ]);

    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_CHALK, $slate);
    expect($parlay['legs'][0]['team'])->toBe('HOT');
});

// ---------------------------------------------------------------
// LONGSHOT LOTTERY
// ---------------------------------------------------------------

it('picks three target-tier legs from different games and different teams for longshot', function () {
    $slate = mlbSlate([
        [
            // Target tier: 50 ≤ score < 70.
            mlbPlayer('T1', 'TEAMA', 65),
            mlbPlayer('T2', 'TEAMB', 62),
            // Elite — must be excluded from longshot.
            mlbPlayer('ElA', 'TEAMA', 90),
        ],
        [
            mlbPlayer('T3', 'TEAMC', 60),
            mlbPlayer('T4', 'TEAMD', 58),
        ],
        [
            mlbPlayer('T5', 'TEAME', 55),
        ],
    ]);

    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_LONGSHOT, $slate);
    expect($parlay)->not->toBeNull();

    $teams = collect($parlay['legs'])->pluck('team')->all();
    expect($teams)->toHaveCount(3);
    expect(count(array_unique($teams)))->toBe(3);

    foreach ($parlay['legs'] as $leg) {
        expect($leg['score'])->toBeLessThan(70);
    }
});

it('returns null for longshot when the slate has only elite picks', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('A', 'A', 92),
            mlbPlayer('B', 'B', 88),
            mlbPlayer('C', 'C', 85),
        ],
    ]);
    expect(parlaySvc()->build('MLB', ParlayStrategyService::MODE_LONGSHOT, $slate))->toBeNull();
});

// ---------------------------------------------------------------
// DUE STACK
// ---------------------------------------------------------------

it('surfaces three due picks across different games with recent production zero', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('Due1', 'A', 75, recentHr: 0),
            // Same game as Due1 — should not be picked (different games rule).
            mlbPlayer('Due1b', 'B', 72, recentHr: 0),
            // Hot, not due.
            mlbPlayer('Hot', 'A', 80, recentHr: 3),
        ],
        [
            mlbPlayer('Due2', 'C', 70, recentHr: 0),
        ],
        [
            mlbPlayer('Due3', 'D', 65, recentHr: 0),
            // Below DUE_MIN_SCORE → ignored.
            mlbPlayer('Cold', 'E', 40, recentHr: 0),
        ],
    ]);

    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_DUE, $slate);
    expect($parlay)->not->toBeNull();
    expect(collect($parlay['legs'])->pluck('name')->all())->toBe(['Due1', 'Due2', 'Due3']);
});

// ---------------------------------------------------------------
// CORRELATION MAX — happy path per sport
// ---------------------------------------------------------------

it('builds the NFL correlation stack as QB + top target + top RB on the same team', function () {
    $slate = [[
        'game_id'   => 1,
        'home_team' => 'KC',
        'away_team' => 'BUF',
        'players'   => [
            nflPlayer('Mahomes', 'KC', 'QB', 78),
            nflPlayer('Kelce',   'KC', 'TE', 76),
            nflPlayer('Pacheco', 'KC', 'RB', 70),
            nflPlayer('Allen',   'BUF', 'QB', 72),
            nflPlayer('Diggs',   'BUF', 'WR', 68),
        ],
    ]];

    $parlay = parlaySvc()->build('NFL', ParlayStrategyService::MODE_CORRELATION_MAX, $slate);
    expect($parlay)->not->toBeNull();
    expect(collect($parlay['legs'])->pluck('name')->all())
        ->toBe(['Mahomes', 'Kelce', 'Pacheco']);
    expect(collect($parlay['legs'])->pluck('team')->unique()->values()->all())->toBe(['KC']);
});

it('returns null for NFL correlation when no team fields a scored QB + target pair', function () {
    $slate = [[
        'game_id'   => 1,
        'home_team' => 'KC',
        'away_team' => 'BUF',
        'players'   => [
            // All WR, no QB with a scoring tdScore → nflSameGameStacks yields nothing.
            nflPlayer('Hill',  'KC', 'WR', 70),
            nflPlayer('Toney', 'KC', 'WR', 60),
        ],
    ]];
    expect(parlaySvc()->build('NFL', ParlayStrategyService::MODE_CORRELATION_MAX, $slate))->toBeNull();
});

it('builds the MLB correlation stack as top-2 same-team plus one from a different hot team', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('Judge',  'NYY', 92, teamImplied: 6.0),
            mlbPlayer('Soto',   'NYY', 88, teamImplied: 6.0),
            mlbPlayer('Volpe',  'NYY', 50, teamImplied: 6.0),
            mlbPlayer('Freeman','LAD', 85, teamImplied: 5.8),
        ],
    ]);

    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_CORRELATION_MAX, $slate);
    expect($parlay)->not->toBeNull();
    $names = collect($parlay['legs'])->pluck('name')->all();
    expect($names)->toBe(['Judge', 'Soto', 'Freeman']);
});

it('returns null for MLB correlation max when no second hot team exists', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('Judge', 'NYY', 92, teamImplied: 6.0),
            mlbPlayer('Soto',  'NYY', 88, teamImplied: 6.0),
            // Only cold other-team options — gated out by the 4.5 implied floor.
            mlbPlayer('Cold',  'SF',  85, teamImplied: 3.0),
        ],
    ]);
    expect(parlaySvc()->build('MLB', ParlayStrategyService::MODE_CORRELATION_MAX, $slate))->toBeNull();
});

it('builds the NHL correlation stack as 2 PP1 skaters plus one from another team', function () {
    $slate = [[
        'game_id'   => 1,
        'home_team' => 'EDM',
        'away_team' => 'TOR',
        'players'   => [
            nhlPlayer('McDavid',   'EDM', 86, 'PP1', teamImplied: 3.6),
            nhlPlayer('Draisaitl', 'EDM', 84, 'PP1', teamImplied: 3.6),
            nhlPlayer('Hyman',     'EDM', 70, 'PP2', teamImplied: 3.6),
            nhlPlayer('Matthews',  'TOR', 78, 'PP1', teamImplied: 3.5),
        ],
    ]];

    $parlay = parlaySvc()->build('NHL', ParlayStrategyService::MODE_CORRELATION_MAX, $slate);
    expect($parlay)->not->toBeNull();
    expect(collect($parlay['legs'])->pluck('name')->all())->toBe(['McDavid', 'Draisaitl', 'Matthews']);
});

// ---------------------------------------------------------------
// Parlay math
// ---------------------------------------------------------------

it('assembles combined odds, probabilities, and edge for a successful parlay', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('A', 'NYY', 90, teamImplied: 5.8),
            mlbPlayer('B', 'NYY', 85, teamImplied: 5.8),
            mlbPlayer('C', 'NYY', 72, teamImplied: 5.8),
        ],
    ]);

    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_CHALK, $slate);
    expect($parlay)->not->toBeNull();
    expect($parlay)->toHaveKeys([
        'sport', 'mode', 'legs',
        'combined_decimal', 'combined_american',
        'model_prob', 'implied_prob', 'edge_pct',
        'correlation_bonus_applied', 'stack_pattern',
    ]);
    expect($parlay['combined_decimal'])->toBeGreaterThan(1.0);
    expect($parlay['model_prob'])->toBeGreaterThan(0.0)->and($parlay['model_prob'])->toBeLessThan(1.0);
    expect($parlay['combined_american'])->toBeString()->not->toBe('');
    // With same-team HR triple we now carry a +13% correlation bonus,
    // but the EDGE in percentage points stays small because the
    // independent product is already tiny (bonus × tiny ≈ tiny).
    expect(abs($parlay['edge_pct']))->toBeLessThan(5.0);
});

// ---------------------------------------------------------------
// Correlation bonus — applyCorrelationBonus helper + result shape
// ---------------------------------------------------------------

it('returns the raw independent product when no two legs share a team', function () {
    $legs = [
        ['team' => 'NYY'],
        ['team' => 'BOS'],
        ['team' => 'LAD'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.10, 'MLB', ParlayStrategyService::MODE_CHALK);
    expect($out)->toBe(0.10);
});

it('applies a +15% bonus to a 2-skater NHL same-line stack', function () {
    $legs = [
        ['team' => 'EDM'],
        ['team' => 'EDM'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.10, 'NHL', ParlayStrategyService::MODE_CORRELATION_MAX);
    expect(round($out, 4))->toBe(0.1150);
});

it('applies a +22% bonus to a 3-skater NHL same-line stack', function () {
    $legs = [
        ['team' => 'EDM'],
        ['team' => 'EDM'],
        ['team' => 'EDM'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.10, 'NHL', ParlayStrategyService::MODE_CHALK);
    expect(round($out, 4))->toBe(0.1220);
});

it('applies a +28% bonus to NFL QB+WR same team', function () {
    $legs = [
        ['team' => 'KC', 'position' => 'QB'],
        ['team' => 'KC', 'position' => 'WR'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.15, 'NFL', ParlayStrategyService::MODE_CORRELATION_MAX);
    expect(round($out, 4))->toBe(0.1920);
});

it('applies a +35% bonus to NFL QB+WR+RB same team', function () {
    $legs = [
        ['team' => 'KC', 'position' => 'QB'],
        ['team' => 'KC', 'position' => 'WR'],
        ['team' => 'KC', 'position' => 'RB'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.10, 'NFL', ParlayStrategyService::MODE_CORRELATION_MAX);
    expect(round($out, 4))->toBe(0.1350);
});

it('applies a +32% bonus to NFL QB + two pass-catchers same team', function () {
    $legs = [
        ['team' => 'KC', 'position' => 'QB'],
        ['team' => 'KC', 'position' => 'WR'],
        ['team' => 'KC', 'position' => 'TE'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.10, 'NFL', ParlayStrategyService::MODE_CORRELATION_MAX);
    expect(round($out, 4))->toBe(0.1320);
});

it('applies a +13% bonus to an MLB 3-HR same-team stack', function () {
    $legs = [
        ['team' => 'NYY'],
        ['team' => 'NYY'],
        ['team' => 'NYY'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.05, 'MLB', ParlayStrategyService::MODE_CHALK);
    expect(round($out, 4))->toBe(0.0565);
});

it('applies a +10% bonus to an MLB 2-HR same-team stack', function () {
    $legs = [
        ['team' => 'NYY'],
        ['team' => 'NYY'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.08, 'MLB', ParlayStrategyService::MODE_CHALK);
    expect(round($out, 4))->toBe(0.0880);
});

it('never applies a correlation bonus on Longshot Lottery even if legs share a team', function () {
    $legs = [
        ['team' => 'EDM'],
        ['team' => 'EDM'],
        ['team' => 'EDM'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.10, 'NHL', ParlayStrategyService::MODE_LONGSHOT);
    expect($out)->toBe(0.10);
});

it('never applies a correlation bonus on Due Stack even if legs share a team', function () {
    $legs = [
        ['team' => 'NYY'],
        ['team' => 'NYY'],
    ];
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.10, 'MLB', ParlayStrategyService::MODE_DUE);
    expect($out)->toBe(0.10);
});

it('caps the corrected probability at 0.95 when bonus would overshoot', function () {
    $legs = [
        ['team' => 'KC', 'position' => 'QB'],
        ['team' => 'KC', 'position' => 'WR'],
        ['team' => 'KC', 'position' => 'RB'],
    ];
    // 0.80 × 1.35 = 1.08 → must clamp to 0.95.
    $out = parlaySvc()->applyCorrelationBonus($legs, 0.80, 'NFL', ParlayStrategyService::MODE_CORRELATION_MAX);
    expect($out)->toBe(0.95);
});

it('exposes correlation_bonus_applied and stack_pattern on parlay result', function () {
    $slate = mlbSlate([
        [
            mlbPlayer('A', 'NYY', 90, teamImplied: 5.8),
            mlbPlayer('B', 'NYY', 85, teamImplied: 5.8),
            mlbPlayer('C', 'NYY', 72, teamImplied: 5.8),
        ],
    ]);
    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_CHALK, $slate);
    expect($parlay)->not->toBeNull();
    expect($parlay['correlation_bonus_applied'])->toBe(0.13);
    expect($parlay['stack_pattern'])->toBe('MLB 3-HR stack');
});

it('reports independent pattern on a longshot cross-game parlay', function () {
    $slate = mlbSlate([
        [mlbPlayer('T1', 'TEAMA', 65)],
        [mlbPlayer('T2', 'TEAMB', 62)],
        [mlbPlayer('T3', 'TEAMC', 60)],
    ]);
    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_LONGSHOT, $slate);
    expect($parlay)->not->toBeNull();
    expect($parlay['correlation_bonus_applied'])->toBe(0.0);
    expect($parlay['stack_pattern'])->toBe('Independent legs');
});

it('leaves cross-game longshot combined probability unchanged (no bonus applied)', function () {
    $slate = mlbSlate([
        [mlbPlayer('T1', 'TEAMA', 65)],
        [mlbPlayer('T2', 'TEAMB', 62)],
        [mlbPlayer('T3', 'TEAMC', 60)],
    ]);
    $parlay = parlaySvc()->build('MLB', ParlayStrategyService::MODE_LONGSHOT, $slate);
    expect($parlay)->not->toBeNull();

    // Model prob equals the independent product (= implied prob from
    // the fair-odds decimal), so edge is zero to a rounding tick.
    expect($parlay['model_prob'])->toEqualWithDelta($parlay['implied_prob'], 0.0005);
    expect(abs($parlay['edge_pct']))->toBeLessThan(0.5);
});
