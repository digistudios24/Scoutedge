<?php

/**
 * AnalysisDrawer — pin the Livewire behavior that opens the pick analysis
 * drawer from /today.
 *
 * These tests pin:
 *   · initial state → analyzingIndex null, drawer HTML absent
 *   · analyze(0) → analyzingIndex === 0, analyzingItem returns first pick
 *   · closeAnalysis() → analyzingIndex back to null, drawer absent
 *   · negative / oversized indices are ignored (defensive against stale clicks)
 *   · null recentHr / splits / arsenal render as omitted sections in drawer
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

function makeOwnerForAnalysis(): User
{
    return User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
    ]);
}

/**
 * Swap TodaySlateService for a fake so we can hand the Livewire component
 * a deterministic slate without spinning up the full HTTP fake pyramid.
 * Only the fields the drawer + analyze() path read need to be populated.
 *
 * @param  array<int, array<string, mixed>>  $slate
 */
function stubSlate(array $slate): void
{
    $stub = new class($slate) extends TodaySlateService {
        /** @param array<int, array<string, mixed>> $slate */
        public function __construct(private array $slate) {}

        /** @return array<int, array<string, mixed>> */
        public function slateFor(?\Carbon\CarbonImmutable $date = null): array
        {
            return $this->slate;
        }
    };

    app()->instance(TodaySlateService::class, $stub);
}

it('starts with the drawer closed and no analyzingItem', function () {
    stubSlate([
        [
            'home_team' => 'NYY', 'away_team' => 'BOS',
            'starter_home' => 'Cole', 'starter_home_hand' => 'R', 'starter_home_mlb_id' => 1,
            'starter_away' => 'Sale', 'starter_away_hand' => 'L', 'starter_away_mlb_id' => 2,
            'starter_away_hr9' => 1.2, 'starter_away_arsenal' => null,
            'players' => [
                [
                    'name' => 'Aaron Judge', 'mlb_id' => 592450, 'team' => 'NYY',
                    'position' => 'RF', 'position_hand' => 'R',
                    'probability_score' => 0.42, 'top_modifiers' => [],
                    'batter' => ['powerTier' => 'elite', 'bats' => 'R', 'lineupSpot' => null, 'handedness_edge' => 'R vs L'],
                    'hrScore' => [
                        'score' => 87, 'tier' => 'elite', 'medal' => 'gold',
                        'recentHr' => 4, 'splitOps' => 0.912, 'pitcherTag' => 'ATTACK',
                        'breakdown' => [
                            ['label' => 'Base probability', 'delta' => 42.0],
                            ['label' => 'Recent form (4 HR L10)', 'delta' => 5.0],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $this->actingAs(makeOwnerForAnalysis());

    Livewire::test(Today::class)
        ->assertSet('analyzingIndex', null)
        ->assertDontSeeHtml('role="dialog"');
});

it('opens the drawer for a valid index and populates analyzingItem', function () {
    $slate = [
        [
            'home_team' => 'NYY', 'away_team' => 'BOS',
            'starter_home' => 'Cole', 'starter_home_hand' => 'R', 'starter_home_mlb_id' => 1,
            'starter_away' => 'Sale', 'starter_away_hand' => 'L', 'starter_away_mlb_id' => 2,
            'starter_away_hr9' => 1.2, 'starter_away_arsenal' => null,
            'players' => [
                [
                    'name' => 'Aaron Judge', 'mlb_id' => 592450, 'team' => 'NYY',
                    'position' => 'RF', 'position_hand' => 'R',
                    'probability_score' => 0.42, 'top_modifiers' => [],
                    'batter' => ['powerTier' => 'elite', 'bats' => 'R', 'lineupSpot' => null, 'handedness_edge' => 'R vs L'],
                    'hrScore' => [
                        'score' => 87, 'tier' => 'elite', 'medal' => 'gold',
                        'recentHr' => 4, 'splitOps' => 0.912, 'pitcherTag' => 'ATTACK',
                        'breakdown' => [
                            ['label' => 'Base probability', 'delta' => 42.0],
                            ['label' => 'Recent form (4 HR L10)', 'delta' => 5.0],
                        ],
                    ],
                ],
                [
                    'name' => 'Juan Soto', 'mlb_id' => 665742, 'team' => 'NYY',
                    'position' => 'LF', 'position_hand' => 'L',
                    'probability_score' => 0.38, 'top_modifiers' => [],
                    'batter' => ['powerTier' => 'plus', 'bats' => 'L', 'lineupSpot' => null, 'handedness_edge' => null],
                    'hrScore' => [
                        'score' => 75, 'tier' => 'target', 'medal' => 'silver',
                        'recentHr' => 2, 'splitOps' => 0.842, 'pitcherTag' => 'TARGET',
                        'breakdown' => [['label' => 'Base probability', 'delta' => 38.0]],
                    ],
                ],
            ],
        ],
    ];
    stubSlate($slate);

    $this->actingAs(makeOwnerForAnalysis());

    $comp = Livewire::test(Today::class)
        ->call('analyze', 0)
        ->assertSet('analyzingIndex', 0);

    // First pick should be Judge.
    $item = $comp->instance()->analyzingItem();
    expect($item)->not->toBeNull();
    expect($item['name'])->toBe('Aaron Judge');
    expect($item['_game']['starter_away'])->toBe('Sale');

    // Second pick.
    $comp->call('analyze', 1)->assertSet('analyzingIndex', 1);
    $item2 = $comp->instance()->analyzingItem();
    expect($item2['name'])->toBe('Juan Soto');
});

it('closeAnalysis clears analyzingIndex and analyzingItem', function () {
    stubSlate([
        [
            'home_team' => 'NYY', 'away_team' => 'BOS',
            'starter_home' => 'Cole', 'starter_home_hand' => 'R', 'starter_home_mlb_id' => 1,
            'starter_away' => 'Sale', 'starter_away_hand' => 'L', 'starter_away_mlb_id' => 2,
            'starter_away_hr9' => 1.2, 'starter_away_arsenal' => null,
            'players' => [
                [
                    'name' => 'Aaron Judge', 'mlb_id' => 592450, 'team' => 'NYY',
                    'position' => 'RF', 'position_hand' => 'R',
                    'probability_score' => 0.42, 'top_modifiers' => [],
                    'batter' => ['powerTier' => 'elite', 'bats' => 'R', 'lineupSpot' => null, 'handedness_edge' => 'R vs L'],
                    'hrScore' => [
                        'score' => 87, 'tier' => 'elite', 'medal' => null,
                        'recentHr' => 4, 'splitOps' => 0.912, 'pitcherTag' => 'ATTACK',
                        'breakdown' => [],
                    ],
                ],
            ],
        ],
    ]);

    $this->actingAs(makeOwnerForAnalysis());

    $comp = Livewire::test(Today::class)
        ->call('analyze', 0)
        ->assertSet('analyzingIndex', 0)
        ->call('closeAnalysis')
        ->assertSet('analyzingIndex', null);

    expect($comp->instance()->analyzingItem())->toBeNull();
});

it('ignores negative indices from stale clicks', function () {
    stubSlate([]);
    $this->actingAs(makeOwnerForAnalysis());

    Livewire::test(Today::class)
        ->call('analyze', -1)
        ->assertSet('analyzingIndex', null);
});

it('omits sections when recentHr / splits / arsenal are all null', function () {
    stubSlate([
        [
            'home_team' => 'NYY', 'away_team' => 'BOS',
            'starter_home' => 'Cole', 'starter_home_hand' => 'R', 'starter_home_mlb_id' => 1,
            'starter_away' => 'Sale', 'starter_away_hand' => 'L', 'starter_away_mlb_id' => 2,
            'starter_away_hr9' => null,
            'starter_away_arsenal' => null,
            'players' => [
                [
                    'name' => 'Rookie Bat', 'mlb_id' => 999999, 'team' => 'NYY',
                    'position' => 'DH', 'position_hand' => 'R',
                    'probability_score' => 0.20, 'top_modifiers' => [],
                    'batter' => null,
                    'hrScore' => [
                        // No recent form / no splits / neutral pitcher.
                        'score' => 55, 'tier' => 'watch', 'medal' => null,
                        'recentHr' => null, 'splitOps' => null, 'pitcherTag' => 'NEUTRAL',
                        'breakdown' => [['label' => 'Base probability', 'delta' => 20.0]],
                    ],
                ],
            ],
        ],
    ]);

    $this->actingAs(makeOwnerForAnalysis());

    $html = Livewire::test(Today::class)
        ->call('analyze', 0)
        ->assertSet('analyzingIndex', 0)
        ->assertSeeHtml('role="dialog"')
        // Score breakdown block should still render — it always exists.
        ->assertSee('Score Breakdown')
        // The three conditional sections must NOT appear.
        ->assertDontSee('Recent Form')
        ->assertDontSee('Last 10 Games')
        ->assertDontSee('Pitcher Arsenal')
        ->html();

    // Sanity: the drawer's identity still renders.
    expect($html)->toContain('ROOKIE BAT');
});
