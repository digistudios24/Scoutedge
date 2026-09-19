<?php

/**
 * /today · NFL sport toggle wiring.
 *
 * Agent 3 wires the sport tab that Agents 1 (TdScore) and 2 (NflTodaySlateService)
 * feed. These tests pin the Livewire behaviour Agent 3 owns:
 *   · sport=MLB (default) hits TodaySlateService and renders MLB card markup.
 *   · sport=NFL routes to NflTodaySlateService and renders TD card markup —
 *     without ever calling TodaySlateService.
 *   · setSport('NFL') flips the sport, clears an open drawer, and re-fetches.
 *   · slate() filter/sort keys off tdScore.score for NFL rows.
 *   · topPicks() ranks NFL picks by tdScore.score.
 *   · flagPlayer('Player','KC', null, 'NFL', 'RB', 15847) redirects with the
 *     NFL query prefills the /flags/new page needs.
 *   · Empty NFL slate renders the "bye week" empty state, MLB slate still works.
 *
 * NflTodaySlateService is being built by Agent 2 in parallel — we bind a
 * Mockery mock keyed to the FQCN string, which the Livewire component reads
 * out of the container via `app(NflTodaySlateService::class)`. Mockery
 * creates a stub class carrying that name even when the real class hasn't
 * shipped yet, so this test can run before Agent 2's PR lands.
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

/** Build an owner user — /today gates on `role === 'owner'`. */
function makeNflOwner(): User
{
    return User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
    ]);
}

/**
 * @param array<int, array<string, mixed>> $slate
 */
function stubNflSlate(array $slate): void
{
    $stub = Mockery::mock('App\\Services\\TodaySlate\\NflTodaySlateService');
    $stub->shouldReceive('slateFor')->andReturn($slate);
    app()->instance('App\\Services\\TodaySlate\\NflTodaySlateService', $stub);
}

/**
 * @param array<int, array<string, mixed>> $slate
 */
function stubMlbSlate(array $slate): void
{
    $stub = Mockery::mock(TodaySlateService::class);
    $stub->shouldReceive('slateFor')->andReturn($slate);
    app()->instance(TodaySlateService::class, $stub);
}

/**
 * Two-player NFL game slate — Pacheco (RB, gold) + Kelce (TE, silver) — with
 * the tdScore shape TdScoreService produces.
 *
 * @return array<int, array<string, mixed>>
 */
function nflFixtureSlate(): array
{
    return [[
        'game_id'          => 401547401,
        'game_time'        => '20:15',
        'venue'            => 'Arrowhead Stadium',
        'home_team'        => 'KC',
        'away_team'        => 'BAL',
        'weather_summary'  => '48F wind 12mph',
        'game_script_hint' => 'Home favored',
        'players'          => [
            [
                'name'     => 'Isiah Pacheco',
                'espn_id'  => 4361307,
                'team'     => 'KC',
                'position' => 'RB',
                'opponent' => 'BAL',
                'is_home'  => true,
                'tdScore'  => [
                    'score'           => 78,
                    'tier'            => 'target',
                    'medal'           => 'gold',
                    'recentTd'        => 2,
                    'opponentDefRank' => 9,
                    'defenseTag'      => 'ATTACK',
                    'breakdown'       => [
                        ['label' => 'RB base rate',        'delta' => 40.0],
                        ['label' => 'Opp DEF #9 vs RB',    'delta' => 12.0],
                        ['label' => 'Recent (2 TD L3)',    'delta' => 8.0],
                        ['label' => 'Home + game script',  'delta' => 18.0],
                    ],
                ],
            ],
            [
                'name'     => 'Travis Kelce',
                'espn_id'  => 15847,
                'team'     => 'KC',
                'position' => 'TE',
                'opponent' => 'BAL',
                'is_home'  => true,
                'tdScore'  => [
                    'score'           => 62,
                    'tier'            => 'watch',
                    'medal'           => 'silver',
                    'recentTd'        => 1,
                    'opponentDefRank' => 18,
                    'defenseTag'      => 'NEUTRAL',
                    'breakdown'       => [
                        ['label' => 'TE base rate', 'delta' => 24.0],
                    ],
                ],
            ],
        ],
    ]];
}

it('defaults to MLB and does NOT call the NFL service', function () {
    // Bind an NFL stub that will fail the test if it's ever called.
    $nflStub = Mockery::mock('App\\Services\\TodaySlate\\NflTodaySlateService');
    $nflStub->shouldNotReceive('slateFor');
    app()->instance('App\\Services\\TodaySlate\\NflTodaySlateService', $nflStub);

    stubMlbSlate([]);

    $this->actingAs(makeNflOwner());

    Livewire::test(Today::class)
        ->assertSet('sport', 'MLB')
        ->assertSet('analyzingIndex', null);
});

it('routes sport=NFL to NflTodaySlateService and renders the slate', function () {
    stubNflSlate(nflFixtureSlate());

    $this->actingAs(makeNflOwner());

    $slate = Livewire::test(Today::class)
        ->set('sport', 'NFL')
        ->get('slate');

    expect($slate)->toHaveCount(1);
    expect($slate[0]['home_team'])->toBe('KC');
    expect($slate[0]['players'])->toHaveCount(2);
    expect($slate[0]['players'][0]['name'])->toBe('Isiah Pacheco');
});

it('renders NFL card markup — not MLB pitcher lines — when sport=NFL', function () {
    stubNflSlate(nflFixtureSlate());

    $this->actingAs(makeNflOwner());

    $html = Livewire::test(Today::class)
        ->set('sport', 'NFL')
        ->html();

    // TD card + NFL header + defense line render.
    expect($html)->toContain('Isiah Pacheco');
    expect($html)->toContain('anytime touchdown pick');   // td-pick-card aria-label
    expect($html)->toContain('Arrowhead Stadium');
    // "BAL" and " Defense" render with a font-mono span between them in the
    // td-pick-card, so we assert on the parts individually.
    expect($html)->toContain('>BAL<');
    expect($html)->toContain('Defense');
    expect($html)->toContain('Game script: Home favored');
    // Recent + Opp D stat tiles.
    expect($html)->toContain('2 TD');
    expect($html)->toContain('#9');
    // NFL leaderboard sub-labels replace MLB HR copy.
    expect($html)->toContain('Ranked by TD Score');
    // MLB-specific "home run" subtitle must NOT appear on the NFL surface.
    expect($html)->not->toContain('Most likely to home run');
});

it('setSport("NFL") flips the sport and closes any open drawer', function () {
    stubMlbSlate([]);
    stubNflSlate(nflFixtureSlate());

    $this->actingAs(makeNflOwner());

    Livewire::test(Today::class)
        ->set('analyzingIndex', 3)
        ->call('setSport', 'NFL')
        ->assertSet('sport', 'NFL')
        ->assertSet('analyzingIndex', null);
});

it('setSport ignores unsupported sport values', function () {
    stubMlbSlate([]);

    $this->actingAs(makeNflOwner());

    Livewire::test(Today::class)
        ->call('setSport', 'MLS')
        ->assertSet('sport', 'MLB');
});

it('slate filter uses tdScore.score for NFL rows', function () {
    stubNflSlate(nflFixtureSlate());

    $this->actingAs(makeNflOwner());

    $players = Livewire::test(Today::class)
        ->set('sport', 'NFL')
        ->set('minScore', 70)
        ->get('slate')[0]['players'];

    // Kelce (score 62) drops out; Pacheco (78) stays.
    expect($players)->toHaveCount(1);
    expect($players[0]['name'])->toBe('Isiah Pacheco');
});

it('slate default sort orders NFL picks by tdScore.score desc', function () {
    stubNflSlate(nflFixtureSlate());

    $this->actingAs(makeNflOwner());

    $players = Livewire::test(Today::class)
        ->set('sport', 'NFL')
        ->get('slate')[0]['players'];

    expect(array_column($players, 'name'))->toBe([
        'Isiah Pacheco',
        'Travis Kelce',
    ]);
});

it('topPicks ranks the NFL slate by tdScore.score', function () {
    stubNflSlate(nflFixtureSlate());

    $this->actingAs(makeNflOwner());

    $top = Livewire::test(Today::class)
        ->set('sport', 'NFL')
        ->get('topPicks');

    expect($top)->toHaveCount(2);
    expect($top[0]['name'])->toBe('Isiah Pacheco');
    expect($top[0]['_rank'])->toBe(1);
    expect($top[1]['name'])->toBe('Travis Kelce');
    expect($top[1]['_rank'])->toBe(2);
});

it('flagPlayer sends NFL sport + position + espn_id to /flags/new', function () {
    stubNflSlate(nflFixtureSlate());

    $this->actingAs(makeNflOwner());

    Livewire::test(Today::class)
        ->set('sport', 'NFL')
        ->call('flagPlayer', 'Isiah Pacheco', 'KC', null, 'NFL', 'RB', 4361307)
        ->assertRedirect('/flags/new?player=Isiah%20Pacheco&team=KC&sport=NFL&position=RB&espn_id=4361307');
});

it('renders an empty state when the NFL slate is empty (bye week)', function () {
    stubNflSlate([]);

    $this->actingAs(makeNflOwner());

    $html = Livewire::test(Today::class)
        ->set('sport', 'NFL')
        ->html();

    expect($html)->toContain('No games');
    expect($html)->toContain('No games on the NFL slate.');
    expect($html)->toContain('Check back on game day.');
});

it('MLB rendering path stays intact when sport=MLB (no NFL calls)', function () {
    $nflStub = Mockery::mock('App\\Services\\TodaySlate\\NflTodaySlateService');
    $nflStub->shouldNotReceive('slateFor');
    app()->instance('App\\Services\\TodaySlate\\NflTodaySlateService', $nflStub);

    stubMlbSlate([[
        'home_team'           => 'NYY',
        'away_team'           => 'BOS',
        'starter_home'        => 'NYY Ace',
        'starter_home_hand'   => 'R',
        'starter_away'        => 'BOS Lefty',
        'starter_away_hand'   => 'L',
        'starter_away_mlb_id' => 100,
        'venue'               => 'Yankee Stadium',
        'game_time'           => '18:40',
        'players'             => [[
            'name'              => 'Aaron Judge',
            'mlb_id'            => 592450,
            'team'              => 'NYY',
            'position'          => 'RF',
            'probability_score' => 0.85,
            'top_modifiers'     => [],
            'batter'            => ['bats' => 'R'],
            'hrScore'           => [
                'score' => 85, 'tier' => 'elite', 'medal' => 'gold',
                'recentHr' => 4, 'splitOps' => 0.900, 'pitcherTag' => 'ATTACK',
                'breakdown' => [],
            ],
        ]],
    ]]);

    $this->actingAs(makeNflOwner());

    $html = Livewire::test(Today::class)
        ->html();

    // MLB copy, MLB-only aria labels.
    expect($html)->toContain('Aaron Judge');
    expect($html)->toContain('home-run pick');            // hr-pick-card aria-label
    expect($html)->toContain('Most likely to home run');
    expect($html)->toContain('Ranked by HR Score');
    // NFL-specific card markup must NOT bleed into the MLB surface.
    expect($html)->not->toContain('anytime touchdown pick');
});
