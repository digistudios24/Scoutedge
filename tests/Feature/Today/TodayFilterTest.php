<?php

/**
 * /today filter + sort behaviour.
 *
 * Pins the Livewire filter layer (Today::$minScore, Today::$sortBy) that
 * lives *above* TodaySlateService — so the 30-minute service cache is not
 * invalidated when the founder plays with the slider. The service is
 * swapped out with a fake that returns a fixed 3-player slate so the
 * assertions are about ordering and cut-off, not scoring math.
 */

use App\Livewire\Today;
use App\Models\User;
use App\Services\TodaySlate\TodaySlateService;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
});

/** Build an owner user — /today gates on `role === 'owner'`. */
function makeFilterOwner(): User
{
    return User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
    ]);
}

/**
 * Swap TodaySlateService for a stub that returns a fixed slate with three
 * players carrying scores 90 / 70 / 40 and distinct recentHr / splitOps
 * values, so filter and sort assertions can be tight.
 */
function fakeTodaySlate(): void
{
    $slate = [[
        'home_team'             => 'NYY',
        'away_team'             => 'BOS',
        'starter_home'          => 'NYY Starter',
        'starter_home_hand'     => 'R',
        'starter_away'          => 'BOS Starter',
        'starter_away_hand'     => 'R',
        'starter_away_mlb_id'   => 100,
        'venue'                 => 'Yankee Stadium',
        'game_time'             => '18:40',
        'players'               => [
            [
                'name'              => 'Alpha Alonso',
                'mlb_id'            => 1,
                'team'              => 'NYY',
                'position'          => 'DH',
                'probability_score' => 0.90,
                'top_modifiers'     => [],
                'batter'            => null,
                'hrScore'           => [
                    'score'      => 90,
                    'tier'       => 'elite',
                    'medal'      => 'gold',
                    'recentHr'   => 2,
                    'splitOps'   => 0.850,
                    'pitcherTag' => 'ATTACK',
                    'breakdown'  => [],
                ],
            ],
            [
                'name'              => 'Bravo Betts',
                'mlb_id'            => 2,
                'team'              => 'NYY',
                'position'          => 'RF',
                'probability_score' => 0.70,
                'top_modifiers'     => [],
                'batter'            => null,
                'hrScore'           => [
                    'score'      => 70,
                    'tier'       => 'target',
                    'medal'      => 'silver',
                    'recentHr'   => 5,
                    'splitOps'   => 0.700,
                    'pitcherTag' => 'TARGET',
                    'breakdown'  => [],
                ],
            ],
            [
                'name'              => 'Charlie Chapman',
                'mlb_id'            => 3,
                'team'              => 'NYY',
                'position'          => '1B',
                'probability_score' => 0.40,
                'top_modifiers'     => [],
                'batter'            => null,
                'hrScore'           => [
                    'score'      => 40,
                    'tier'       => 'watch',
                    'medal'      => null,
                    'recentHr'   => 4,
                    'splitOps'   => 0.920,
                    'pitcherTag' => 'NEUTRAL',
                    'breakdown'  => [],
                ],
            ],
        ],
    ]];

    $stub = Mockery::mock(TodaySlateService::class);
    $stub->shouldReceive('slateFor')->andReturn($slate);
    app()->instance(TodaySlateService::class, $stub);
}

it('shows every pick when minScore is 0 (default)', function () {
    fakeTodaySlate();

    $owner = makeFilterOwner();
    $this->actingAs($owner);

    $players = Livewire::test(Today::class)
        ->get('slate')[0]['players'];

    expect($players)->toHaveCount(3);
});

it('filters picks below the minScore threshold', function () {
    fakeTodaySlate();

    $owner = makeFilterOwner();
    $this->actingAs($owner);

    $players = Livewire::test(Today::class)
        ->set('minScore', 60)
        ->get('slate')[0]['players'];

    expect($players)->toHaveCount(2);
    expect($players[0]['name'])->toBe('Alpha Alonso'); // score 90
    expect($players[1]['name'])->toBe('Bravo Betts');  // score 70
});

it('renders an empty per-game state when no pick clears the threshold', function () {
    fakeTodaySlate();

    $owner = makeFilterOwner();
    $this->actingAs($owner);

    $slate = Livewire::test(Today::class)
        ->set('minScore', 100)
        ->get('slate');

    expect($slate)->toHaveCount(1);
    expect($slate[0]['players'])->toBe([]);
});

it('sorts picks by recentHr desc when sortBy=recentHr', function () {
    fakeTodaySlate();

    $owner = makeFilterOwner();
    $this->actingAs($owner);

    $players = Livewire::test(Today::class)
        ->set('sortBy', 'recentHr')
        ->get('slate')[0]['players'];

    // recentHr values: Alpha 2, Bravo 5, Charlie 4 → desc: Bravo, Charlie, Alpha.
    expect(array_column($players, 'name'))->toBe([
        'Bravo Betts',
        'Charlie Chapman',
        'Alpha Alonso',
    ]);
});

it('sorts picks by splitOps desc when sortBy=splitOps', function () {
    fakeTodaySlate();

    $owner = makeFilterOwner();
    $this->actingAs($owner);

    $players = Livewire::test(Today::class)
        ->set('sortBy', 'splitOps')
        ->get('slate')[0]['players'];

    // splitOps values: Alpha .850, Bravo .700, Charlie .920 → Charlie, Alpha, Bravo.
    expect(array_column($players, 'name'))->toBe([
        'Charlie Chapman',
        'Alpha Alonso',
        'Bravo Betts',
    ]);
});

it('defaults sortBy to score (desc) — Alpha before Bravo before Charlie', function () {
    fakeTodaySlate();

    $owner = makeFilterOwner();
    $this->actingAs($owner);

    $players = Livewire::test(Today::class)
        ->get('slate')[0]['players'];

    expect(array_column($players, 'name'))->toBe([
        'Alpha Alonso',
        'Bravo Betts',
        'Charlie Chapman',
    ]);
});
