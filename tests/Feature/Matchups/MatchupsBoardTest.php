<?php

/**
 * MatchupsBoard — /matchups weekly NFL difficulty board.
 *
 * Pins:
 *   · Non-owner → 403 at mount (defense-in-depth with the owner middleware).
 *   · Empty week → "No NFL games this week" empty state.
 *   · Mixed difficulty tags render as EASY/NEUTRAL/TOUGH/BRUTAL pills, each
 *     keyed by (team, position) through the opposing-defense column.
 *   · Filter chips (all / easy / brutal / weekend) narrow the visible game
 *     list, and the chip state is persisted on `#[Url]` so soft nav keeps it.
 *   · Clicking a today-game row calls openTodayFor() which redirects to
 *     /today?sport=NFL (the only surface where the drawer lives).
 */

use App\Dtos\NflDefenseEpa;
use App\Livewire\MatchupsBoard;
use App\Models\User;
use App\Services\Nfl\NflDefenseEpaService;
use App\Services\NflTodaySlate\NflTodaySlateService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Cache::flush();
    Http::preventStrayRequests();

    // Freeze "today" on a known Thursday so weekend filter and today-first
    // sort assertions are deterministic across runs.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-08 12:00', 'America/New_York'));
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function makeMatchupsOwner(): User
{
    return User::factory()->create([
        'role'                => 'owner',
        'subscription_status' => 'none',
    ]);
}

function makeEpaDto(string $pos, string $tag, int $rank): NflDefenseEpa
{
    return new NflDefenseEpa(
        epaPerPlayVsPosition: -0.05,
        epaPerPlayLeagueAvg:  0.0,
        leagueRank:           $rank,
        difficultyTag:        $tag,
        position:             $pos,
        sourceLabel:          'proxy · test',
    );
}

/**
 * Bind stub services so neither ESPN nor the EPA endpoint is hit during the
 * Livewire render. Returns the game list the stub schedule injects.
 *
 * @param  array<int, array<string, mixed>>  $schedule
 * @param  array<string, ?NflDefenseEpa>  $epaMap  keyed "{TEAM}.{POS}"
 */
function stubMatchups(array $schedule, array $epaMap): void
{
    $sched = Mockery::mock(NflTodaySlateService::class);
    $sched->shouldReceive('scheduleFor')->andReturn($schedule);
    app()->instance(NflTodaySlateService::class, $sched);

    $epa = Mockery::mock(NflDefenseEpaService::class);
    $epa->shouldReceive('fetchMany')->andReturn($epaMap);
    app()->instance(NflDefenseEpaService::class, $epa);
}

it('aborts non-owners with a 403', function () {
    $sub = User::factory()->create(['role' => 'subscriber', 'subscription_status' => 'active']);

    $this->actingAs($sub);

    Livewire::test(MatchupsBoard::class)
        ->assertStatus(403);
});

it('renders the empty-state card when the week has no NFL games', function () {
    stubMatchups([], []);

    $this->actingAs(makeMatchupsOwner());

    Livewire::test(MatchupsBoard::class)
        ->assertSee('No NFL games this week')
        ->assertSeeHtml('data-testid="matchups-empty-state"');
});

it('renders mixed difficulty tags per cell', function () {
    // Thursday night game (today) — KC @ BUF.
    $schedule = [[
        'game_id'          => 401500001,
        'game_time'        => '20:15',
        'game_date'        => '2026-10-08',
        'venue'            => 'Highmark Stadium',
        'home_team'        => 'BUF',
        'away_team'        => 'KC',
        'home_team_espn_id'=> 2,
        'away_team_espn_id'=> 12,
        'game_script_hint' => 'Neutral',
    ]];

    // KC off vs BUF D column:  QB→EASY, RB→BRUTAL, WR→TOUGH, TE→NEUTRAL
    // BUF off vs KC D column:  QB→NEUTRAL, RB→EASY, WR→BRUTAL, TE missing
    $epaMap = [
        'BUF.QB' => makeEpaDto('QB', 'EASY',    28),
        'BUF.RB' => makeEpaDto('RB', 'BRUTAL',   2),
        'BUF.WR' => makeEpaDto('WR', 'TOUGH',    7),
        'BUF.TE' => makeEpaDto('TE', 'NEUTRAL', 16),
        'KC.QB'  => makeEpaDto('QB', 'NEUTRAL', 15),
        'KC.RB'  => makeEpaDto('RB', 'EASY',    25),
        'KC.WR'  => makeEpaDto('WR', 'BRUTAL',   3),
        'KC.TE'  => null,
    ];

    stubMatchups($schedule, $epaMap);

    $this->actingAs(makeMatchupsOwner());

    Livewire::test(MatchupsBoard::class)
        ->assertSee('KC')
        ->assertSee('BUF')
        ->assertSee('EASY')
        ->assertSee('TOUGH')
        ->assertSee('BRUTAL')
        ->assertSee('NEUTRAL')
        // Missing-cell fallback: KC TE panel renders a dash.
        ->assertSee('—');
});

it('filters the visible game list with the chip row', function () {
    $schedule = [
        // Today Thu — only NEUTRAL tags.
        [
            'game_id' => 401500010, 'game_time' => '20:15', 'game_date' => '2026-10-08',
            'venue' => '', 'home_team' => 'DAL', 'away_team' => 'PHI',
            'home_team_espn_id' => 6, 'away_team_espn_id' => 21, 'game_script_hint' => 'Neutral',
        ],
        // Sunday — has an EASY cell.
        [
            'game_id' => 401500011, 'game_time' => '13:00', 'game_date' => '2026-10-11',
            'venue' => '', 'home_team' => 'MIA', 'away_team' => 'NYJ',
            'home_team_espn_id' => 15, 'away_team_espn_id' => 20, 'game_script_hint' => 'Home favored',
        ],
    ];

    $epaMap = [
        'DAL.QB' => makeEpaDto('QB', 'NEUTRAL', 16), 'DAL.RB' => makeEpaDto('RB', 'NEUTRAL', 17),
        'DAL.WR' => makeEpaDto('WR', 'NEUTRAL', 15), 'DAL.TE' => makeEpaDto('TE', 'NEUTRAL', 18),
        'PHI.QB' => makeEpaDto('QB', 'NEUTRAL', 14), 'PHI.RB' => makeEpaDto('RB', 'NEUTRAL', 13),
        'PHI.WR' => makeEpaDto('WR', 'NEUTRAL', 12), 'PHI.TE' => makeEpaDto('TE', 'NEUTRAL', 19),

        'MIA.QB' => makeEpaDto('QB', 'EASY',    28), 'MIA.RB' => makeEpaDto('RB', 'NEUTRAL', 20),
        'MIA.WR' => makeEpaDto('WR', 'NEUTRAL', 21), 'MIA.TE' => makeEpaDto('TE', 'NEUTRAL', 22),
        'NYJ.QB' => makeEpaDto('QB', 'TOUGH',    8), 'NYJ.RB' => makeEpaDto('RB', 'TOUGH',    9),
        'NYJ.WR' => makeEpaDto('WR', 'TOUGH',    6), 'NYJ.TE' => makeEpaDto('TE', 'TOUGH',    7),
    ];

    stubMatchups($schedule, $epaMap);

    $this->actingAs(makeMatchupsOwner());

    // Default (all): both games present.
    Livewire::test(MatchupsBoard::class)
        ->assertSee('DAL')
        ->assertSee('MIA')
        ->call('setFilter', 'easy')
        // EASY-only: Sunday MIA/NYJ game stays, Thursday DAL/PHI drops.
        ->assertSee('MIA')
        ->assertDontSee('DAL @ PHI')
        ->call('setFilter', 'weekend')
        // Weekend-only: Sunday still visible, Thursday still dropped.
        ->assertSee('MIA')
        ->assertDontSee('DAL @ PHI')
        ->call('setFilter', 'all')
        ->assertSee('DAL')
        ->assertSee('MIA');
});

it('navigates to /today?sport=NFL when a today-game row is clicked', function () {
    $schedule = [[
        'game_id'          => 401500099,
        'game_time'        => '20:15',
        'game_date'        => '2026-10-08',       // today in our frozen clock
        'venue'            => '',
        'home_team'        => 'BUF',
        'away_team'        => 'KC',
        'home_team_espn_id'=> 2,
        'away_team_espn_id'=> 12,
        'game_script_hint' => 'Neutral',
    ]];

    $epaMap = [
        'BUF.QB' => makeEpaDto('QB', 'EASY', 28), 'BUF.RB' => makeEpaDto('RB', 'EASY', 26),
        'BUF.WR' => makeEpaDto('WR', 'EASY', 27), 'BUF.TE' => makeEpaDto('TE', 'EASY', 29),
        'KC.QB'  => makeEpaDto('QB', 'EASY', 24), 'KC.RB'  => makeEpaDto('RB', 'EASY', 23),
        'KC.WR'  => makeEpaDto('WR', 'EASY', 25), 'KC.TE'  => makeEpaDto('TE', 'EASY', 22),
    ];

    stubMatchups($schedule, $epaMap);

    $this->actingAs(makeMatchupsOwner());

    Livewire::test(MatchupsBoard::class)
        ->call('openTodayFor', 401500099)
        ->assertRedirect(route('today', ['sport' => 'NFL']));
});
