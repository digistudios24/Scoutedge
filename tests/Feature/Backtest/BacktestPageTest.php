<?php

declare(strict_types=1);

/**
 * BacktestPage — /backtest owner surface.
 *
 * Pins:
 *   · Non-owner → 403 at mount (defense-in-depth with the route middleware).
 *   · Empty state when the filter yields fewer than MIN_SAMPLES.
 *   · Chip clicks propagate to the service — the computed result reflects
 *     the new filter immediately.
 *   · Url state round-trips (sport + window).
 */

use App\Livewire\BacktestPage;
use App\Models\SlateSnapshot;
use App\Models\User;
use App\Services\Backtest\FilterCalibrationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Carbon::setTestNow(Carbon::create(2026, 10, 4, 12, 0, 0, 'America/New_York'));
    Cache::flush();
});

afterEach(function () {
    Carbon::setTestNow();
});

function makeBacktestOwner(): User
{
    return User::factory()->create([
        'role'                => 'owner',
        'subscription_status' => 'none',
    ]);
}

/** Seed `count` graded SlateSnapshots on a single sport for the test. */
function seedBacktestSnaps(int $count, string $sport, array $overrides = []): void
{
    $base = CarbonImmutable::create(2026, 10, 4, 0, 0, 0, 'America/New_York');
    for ($i = 0; $i < $count; $i++) {
        SlateSnapshot::create(array_merge([
            'date'         => $base->subDays($i % 20)->toDateString(),
            'sport'        => $sport,
            'rank'         => ($i % 8) + 1,
            'name'         => $sport.' Player '.$i,
            'team'         => 'HOM',
            'position'     => 'DH',
            'score'        => 60,
            'tier'         => 'target',
            'medal'        => null,
            'team_implied' => 4.5,
            'hit'          => $i % 2 === 0,
        ], $overrides, [
            // Preserve uniqueness-driving fields regardless of overrides.
            'date'  => $base->subDays($i % 20)->toDateString(),
            'rank'  => ($i % 8) + 1,
            'name'  => $sport.' Player '.$i,
            'sport' => $sport,
        ]));
    }
}

it('aborts non-owners with a 403', function () {
    $sub = User::factory()->create(['role' => 'subscriber', 'subscription_status' => 'active']);
    $this->actingAs($sub);

    Livewire::test(BacktestPage::class)->assertStatus(403);
});

it('renders the empty state when no snapshots exist', function () {
    $this->actingAs(makeBacktestOwner());

    Livewire::test(BacktestPage::class)
        ->assertSee('Filter calibration')
        ->assertSee('Not enough samples');
});

it('shows the empty state when matched samples are below the minimum', function () {
    seedBacktestSnaps(5, 'mlb'); // 5 < MIN_SAMPLES
    $this->actingAs(makeBacktestOwner());

    Livewire::test(BacktestPage::class)
        ->assertSee('Not enough samples');
});

it('renders the headline tile when there are enough graded picks', function () {
    seedBacktestSnaps(20, 'mlb');
    $this->actingAs(makeBacktestOwner());

    $t = Livewire::test(BacktestPage::class);
    $r = $t->get('result');

    expect($r['samples'])->toBe(20);
    expect($r['hits'])->toBe(10);
    expect($r['hit_rate'])->toBe(0.5);

    $t->assertSee('Hit rate');
    // 50.0% rendered somewhere on the page
    $t->assertSee('50.0%');
});

it('narrows the result when a sport chip is clicked', function () {
    seedBacktestSnaps(20, 'mlb', ['hit' => true]);
    seedBacktestSnaps(20, 'nfl', ['hit' => false]);
    $this->actingAs(makeBacktestOwner());

    $t = Livewire::test(BacktestPage::class);
    // "all" sees both sports — 40 samples, 20 hits (MLB all hit, NFL all miss).
    expect($t->get('result')['samples'])->toBe(40);
    expect($t->get('result')['hits'])->toBe(20);

    $t->call('setSport', 'mlb');
    $r = $t->get('result');
    expect($r['samples'])->toBe(20);
    expect($r['hits'])->toBe(20);
    expect($r['hit_rate'])->toBe(1.0);

    $t->call('setSport', 'nfl');
    $r = $t->get('result');
    expect($r['samples'])->toBe(20);
    expect($r['hits'])->toBe(0);
});

it('narrows the result when the tier chip changes', function () {
    seedBacktestSnaps(10, 'mlb', ['tier' => 'elite', 'hit' => true]);
    seedBacktestSnaps(10, 'nfl', ['tier' => 'target', 'hit' => false]);
    $this->actingAs(makeBacktestOwner());

    $t = Livewire::test(BacktestPage::class);
    $t->call('setTier', 'elite');

    $r = $t->get('result');
    expect($r['samples'])->toBe(10);
    expect($r['hits'])->toBe(10);
});

it('rejects an unknown sport chip silently', function () {
    seedBacktestSnaps(20, 'mlb');
    $this->actingAs(makeBacktestOwner());

    $t = Livewire::test(BacktestPage::class);
    $t->call('setSport', 'cricket');

    expect($t->get('sport'))->toBe('all');
});

it('round-trips sport and days through the Url attributes', function () {
    seedBacktestSnaps(20, 'nfl');
    $this->actingAs(makeBacktestOwner());

    // Hydrate from Url params — Livewire reads #[Url] props from the query string.
    $t = Livewire::withQueryParams(['sport' => 'nfl', 'd' => 90])
        ->test(BacktestPage::class);

    expect($t->get('sport'))->toBe('nfl');
    expect($t->get('days'))->toBe(90);
});

it('resets filters back to defaults', function () {
    seedBacktestSnaps(20, 'mlb');
    $this->actingAs(makeBacktestOwner());

    $t = Livewire::test(BacktestPage::class);
    $t->call('setSport', 'mlb')
      ->call('setTier', 'elite')
      ->call('setDays', 90)
      ->call('setRank', 'top1');

    $t->call('resetFilters');

    expect($t->get('sport'))->toBe('all');
    expect($t->get('tier'))->toBe('all');
    expect($t->get('days'))->toBe(60);
    expect($t->get('rank'))->toBe('top8');
});

it('exposes filtersPayload shape matching the service contract', function () {
    $this->actingAs(makeBacktestOwner());

    $t = Livewire::test(BacktestPage::class);
    $payload = $t->instance()->filtersPayload();

    expect($payload)->toHaveKeys([
        'tier', 'min_score', 'rank', 'min_team_implied', 'medal', 'position',
    ]);
});
