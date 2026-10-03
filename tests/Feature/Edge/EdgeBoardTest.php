<?php

/**
 * EdgeBoard — /edges owner surface.
 *
 * Pins:
 *   · Non-owner → 403 at mount (defense-in-depth with the route middleware).
 *   · Empty when all four slates are empty.
 *   · Filter chips narrow the visible list; the no-line toggle controls
 *     whether rows without a book price render at all.
 *   · Sort is edge DESC — the top row has the biggest positive edge.
 *   · A row with no book price still exists in the computed list (dimmed /
 *     tagged "No line") when the hide toggle is OFF.
 */

use App\Livewire\EdgeBoard;
use App\Models\User;
use App\Services\LineShoppingService;
use App\Services\NbaTodaySlate\NbaTodaySlateService;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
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

function makeEdgeOwner(): User
{
    return User::factory()->create([
        'role'                => 'owner',
        'subscription_status' => 'none',
    ]);
}

/**
 * Wire fake slate payloads for all four sports plus an optional per-player
 * price map (keyed by player name). The map lets us control which rows are
 * "no line" and which have book prices for the edge calculation.
 *
 * @param  array<string, array<int, array<string, mixed>>>  $slates   sport => slate
 * @param  array<string, array{book: string, american_odds: int}>  $prices  player name => price
 */
function stubEdgeBoard(array $slates = [], array $prices = []): void
{
    foreach ([
        'MLB' => TodaySlateService::class,
        'NFL' => NflTodaySlateService::class,
        'NHL' => NhlTodaySlateService::class,
        'NBA' => NbaTodaySlateService::class,
    ] as $sport => $class) {
        $m = Mockery::mock($class);
        $m->shouldReceive('slateFor')->andReturn($slates[$sport] ?? []);
        app()->instance($class, $m);
    }

    $ls = Mockery::mock(LineShoppingService::class);
    $ls->shouldReceive('bestPriceFor')
        ->andReturnUsing(function (string $sport, string $market, string $playerName, string $team) use ($prices) {
            return $prices[$playerName] ?? null;
        });
    app()->instance(LineShoppingService::class, $ls);
}

/** Build a one-game slate with the given players, shaped for the given sport. */
function fakeSlateGame(string $sport, array $players): array
{
    return [[
        'home_team' => 'HOM',
        'away_team' => 'AWY',
        'players'   => $players,
    ]];
}

/** Shape a single slate row for one sport. */
function fakeSlatePlayer(string $sport, string $name, int $score, string $team = 'HOM'): array
{
    $base = ['name' => $name, 'team' => $team];
    return match ($sport) {
        'MLB' => $base + ['mlb_id' => 100, 'position' => 'DH', 'hrScore' => ['score' => $score, 'tier' => 'target', 'medal' => null]],
        'NFL' => $base + ['espn_id' => 200, 'position' => 'RB', 'tdScore' => ['score' => $score, 'tier' => 'target', 'medal' => null]],
        'NHL' => $base + ['nhl_id' => 300, 'position' => 'C', 'headshot' => null, 'goalScore' => ['score' => $score, 'tier' => 'target', 'medal' => null]],
        'NBA' => $base + ['nba_id' => 400, 'position' => 'PG', 'headshot' => null, 'nbaScore' => ['score' => $score, 'tier' => 'target', 'medal' => null]],
    };
}

it('aborts non-owners with a 403', function () {
    $sub = User::factory()->create(['role' => 'subscriber', 'subscription_status' => 'active']);
    stubEdgeBoard();

    $this->actingAs($sub);

    Livewire::test(EdgeBoard::class)->assertStatus(403);
});

it('renders the empty-state card when all four slates are empty', function () {
    stubEdgeBoard();

    $this->actingAs(makeEdgeOwner());

    Livewire::test(EdgeBoard::class)
        ->assertSee('+EV board')
        ->assertSee('No picks match these filters');
});

it('sorts rows by edge DESC and hides no-line rows by default', function () {
    $slates = [
        'MLB' => fakeSlateGame('MLB', [
            fakeSlatePlayer('MLB', 'MLB Hitter', 80),         // priced, big edge
        ]),
        'NFL' => fakeSlateGame('NFL', [
            fakeSlatePlayer('NFL', 'NFL Rusher', 75),          // priced, smaller edge
            fakeSlatePlayer('NFL', 'NFL NoLine', 65),          // no line → hidden
        ]),
    ];

    // mlbHrProbability(80) ≈ 0.164, +600 implies 0.143 → edge +2.1pp
    // nflTdProbability(75) ≈ 0.504, -110 implies 0.524 → edge −2pp
    // So MLB wins the sort.
    $prices = [
        'MLB Hitter' => ['book' => 'FanDuel',   'american_odds' => 600],
        'NFL Rusher' => ['book' => 'DraftKings','american_odds' => -110],
    ];

    stubEdgeBoard($slates, $prices);

    $this->actingAs(makeEdgeOwner());

    $t = Livewire::test(EdgeBoard::class);

    $rows = $t->get('filteredRows');
    expect($rows)->toHaveCount(2); // No-line row hidden by default

    expect($rows[0]->player_name)->toBe('MLB Hitter');
    expect($rows[0]->edge_percentage_points)->toBeGreaterThan(0.0);
    expect($rows[1]->player_name)->toBe('NFL Rusher');
    expect($rows[1]->edge_percentage_points)->toBeLessThan(0.0);
});

it('includes no-line rows when the hide toggle is turned off', function () {
    $slates = [
        'NBA' => fakeSlateGame('NBA', [
            fakeSlatePlayer('NBA', 'NBA NoLine', 70),
        ]),
    ];

    stubEdgeBoard($slates, []);

    $this->actingAs(makeEdgeOwner());

    $t = Livewire::test(EdgeBoard::class);
    expect($t->get('filteredRows'))->toHaveCount(0);

    $t->call('toggleHideNoLine');
    $rows = $t->get('filteredRows');
    expect($rows)->toHaveCount(1);
    expect($rows[0]->hasBookLine())->toBeFalse();
    expect($rows[0]->sport)->toBe('NBA');
});

it('narrows the list to one sport via setSportFilter', function () {
    $slates = [
        'MLB' => fakeSlateGame('MLB', [fakeSlatePlayer('MLB', 'ML Hitter', 80)]),
        'NHL' => fakeSlateGame('NHL', [fakeSlatePlayer('NHL', 'NH Skater', 75)]),
    ];
    $prices = [
        'ML Hitter' => ['book' => 'FanDuel',    'american_odds' => 600],
        'NH Skater' => ['book' => 'DraftKings', 'american_odds' => 450],
    ];

    stubEdgeBoard($slates, $prices);

    $this->actingAs(makeEdgeOwner());

    $t = Livewire::test(EdgeBoard::class);
    expect($t->get('filteredRows'))->toHaveCount(2);

    $t->call('setSportFilter', 'MLB');
    $rows = $t->get('filteredRows');
    expect($rows)->toHaveCount(1);
    expect($rows[0]->sport)->toBe('MLB');
});

it('narrows the list to positive-edge rows via setEdgeFilter', function () {
    $slates = [
        'MLB' => fakeSlateGame('MLB', [
            fakeSlatePlayer('MLB', 'Over Market', 80),
            fakeSlatePlayer('MLB', 'Under Market', 80),
        ]),
    ];
    $prices = [
        'Over Market'  => ['book' => 'FanDuel',    'american_odds' => 600],  // +edge
        'Under Market' => ['book' => 'DraftKings', 'american_odds' => 200],  // −edge
    ];

    stubEdgeBoard($slates, $prices);

    $this->actingAs(makeEdgeOwner());

    $t = Livewire::test(EdgeBoard::class)->call('setEdgeFilter', 'positive');
    $rows = $t->get('filteredRows');
    expect($rows)->toHaveCount(1);
    expect($rows[0]->player_name)->toBe('Over Market');
});

it('fails soft when one of the slate services throws', function () {
    // MLB slate throws; the Edge Board should still render the NFL rows.
    $mlb = Mockery::mock(TodaySlateService::class);
    $mlb->shouldReceive('slateFor')->andThrow(new RuntimeException('boom'));
    app()->instance(TodaySlateService::class, $mlb);

    foreach ([
        NflTodaySlateService::class => fakeSlateGame('NFL', [fakeSlatePlayer('NFL', 'NFL Ok', 70)]),
        NhlTodaySlateService::class => [],
        NbaTodaySlateService::class => [],
    ] as $class => $slate) {
        $m = Mockery::mock($class);
        $m->shouldReceive('slateFor')->andReturn($slate);
        app()->instance($class, $m);
    }

    $ls = Mockery::mock(LineShoppingService::class);
    $ls->shouldReceive('bestPriceFor')
        ->andReturn(['book' => 'FanDuel', 'american_odds' => -110]);
    app()->instance(LineShoppingService::class, $ls);

    $this->actingAs(makeEdgeOwner());

    $t = Livewire::test(EdgeBoard::class);
    $rows = $t->get('rows');
    expect($rows)->toHaveCount(1);
    expect($rows[0]->sport)->toBe('NFL');
});
