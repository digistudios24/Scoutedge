<?php

declare(strict_types=1);

/**
 * FilterCalibrationService — the backtest surface's math core.
 *
 * Pins:
 *   · Null-hit snapshots (pending / expired) are excluded from BOTH
 *     numerator and denominator.
 *   · Below MIN_SAMPLES the hit_rate is suppressed (empty state in UI).
 *   · Sport + date-window filters narrow the sample set.
 *   · Tier filter / rank filter / team-implied floor / medal filter
 *     each exclude correctly.
 *   · breakdown_by_tier / by_sport rows match the filter.
 */

use App\Models\SlateSnapshot;
use App\Services\Backtest\FilterCalibrationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Carbon::setTestNow(Carbon::create(2026, 10, 4, 12, 0, 0, 'America/New_York'));
    Cache::flush();
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Seed a batch of SlateSnapshot rows deterministically.
 *
 * @param array<string, mixed> $overrides merged over every row's defaults
 */
function seedSnapshots(int $count, array $overrides = []): void
{
    $today = CarbonImmutable::create(2026, 10, 4, 0, 0, 0, 'America/New_York');
    for ($i = 0; $i < $count; $i++) {
        $date = $today->subDays($i % 20)->toDateString();
        // Give each row a unique rank slot in [1..8] cycling.
        $rank = (($i % 8) + 1);
        SlateSnapshot::create(array_merge([
            'date'         => $date,
            'sport'        => 'mlb',
            'rank'         => $rank,
            'name'         => 'Player '.$i,
            'team'         => 'NYY',
            'position'     => 'DH',
            'player_id'    => 1000 + $i,
            'score'        => 60,
            'tier'         => 'target',
            'medal'        => null,
            'team_implied' => 4.5,
            'matchup'      => null,
            'hit'          => $i % 2 === 0,
            'graded_at'    => $today,
        ], $overrides, ['rank' => $rank, 'name' => 'Player '.$i, 'player_id' => 1000 + $i]));
    }
}

function svc(): FilterCalibrationService
{
    return app(FilterCalibrationService::class);
}

it('excludes null-hit (pending) snapshots from the sample', function () {
    seedSnapshots(10, ['hit' => true]);
    // Ungraded (pending) rows on a different sport so they don't collide
    // with the first batch on the (date, sport, rank) unique index.
    $base = CarbonImmutable::create(2026, 10, 4, 0, 0, 0, 'America/New_York');
    for ($i = 0; $i < 10; $i++) {
        SlateSnapshot::create([
            'date'  => $base->subDays($i)->toDateString(),
            'sport' => 'nfl',
            'rank'  => ($i % 8) + 1,
            'name'  => 'Pending '.$i,
            'score' => 60,
            'tier'  => 'target',
            'hit'   => null, // ungraded
        ]);
    }

    $r = svc()->calibrate([], 60);

    expect($r['samples'])->toBe(10);
    expect($r['hits'])->toBe(10);
    expect($r['hit_rate'])->toBe(1.0);
});

it('suppresses hit_rate when samples < MIN_SAMPLES', function () {
    seedSnapshots(5, ['hit' => true]);

    $r = svc()->calibrate([], 60);

    expect($r['samples'])->toBe(5);
    expect($r['hits'])->toBe(5);
    expect($r['hit_rate'])->toBeNull();
});

it('computes hit rate correctly over the sample', function () {
    // 20 rows: 10 hits, 10 misses — alternating by index.
    seedSnapshots(20);

    $r = svc()->calibrate([], 60);

    expect($r['samples'])->toBe(20);
    expect($r['hits'])->toBe(10);
    expect($r['hit_rate'])->toBe(0.5);
    // 50% ≈ -100 fair line (even).
    expect($r['implied_fair_odds'])->not->toBeNull();
});

it('narrows the sample set by sport', function () {
    seedSnapshots(10, ['sport' => 'mlb', 'hit' => true]);
    // Use NFL to coexist with the MLB rows under the unique index.
    for ($i = 0; $i < 10; $i++) {
        SlateSnapshot::create([
            'date'  => CarbonImmutable::create(2026, 10, 4)->subDays($i)->toDateString(),
            'sport' => 'nfl',
            'rank'  => ($i % 8) + 1,
            'name'  => 'NFL P'.$i,
            'score' => 60,
            'tier'  => 'target',
            'hit'   => false,
        ]);
    }

    $mlb = svc()->calibrate([], 60, 'mlb');
    expect($mlb['samples'])->toBe(10);
    expect($mlb['hit_rate'])->toBe(1.0);

    $nfl = svc()->calibrate([], 60, 'nfl');
    expect($nfl['samples'])->toBe(10);
    expect($nfl['hit_rate'])->toBe(0.0);
});

it('filters by date window', function () {
    $base = CarbonImmutable::create(2026, 10, 4, 0, 0, 0, 'America/New_York');

    // 10 rows inside a 30-day window.
    for ($i = 0; $i < 10; $i++) {
        SlateSnapshot::create([
            'date'  => $base->subDays($i)->toDateString(),
            'sport' => 'mlb',
            'rank'  => ($i % 8) + 1,
            'name'  => 'Recent '.$i,
            'score' => 60,
            'tier'  => 'target',
            'hit'   => true,
        ]);
    }

    // 10 rows older than 30 days — different sport so they can share rank.
    for ($i = 0; $i < 10; $i++) {
        SlateSnapshot::create([
            'date'  => $base->subDays(45 + $i)->toDateString(),
            'sport' => 'nfl',
            'rank'  => ($i % 8) + 1,
            'name'  => 'Old '.$i,
            'score' => 60,
            'tier'  => 'target',
            'hit'   => false,
        ]);
    }

    $r30 = svc()->calibrate([], 30);
    expect($r30['samples'])->toBe(10);

    $r60 = svc()->calibrate([], 60);
    // The older rows (45 days back) are now in-window.
    expect($r60['samples'])->toBe(20);
});

it('applies the tier filter — elite only', function () {
    seedSnapshots(10, ['tier' => 'elite', 'hit' => true]);
    // 10 more that WILL conflict on the unique index — swap sport.
    for ($i = 0; $i < 10; $i++) {
        SlateSnapshot::create([
            'date'  => CarbonImmutable::create(2026, 10, 4)->subDays($i)->toDateString(),
            'sport' => 'nfl',
            'rank'  => ($i % 8) + 1,
            'name'  => 'Target '.$i,
            'score' => 60,
            'tier'  => 'target',
            'hit'   => false,
        ]);
    }

    $r = svc()->calibrate(['tier' => 'elite'], 60);
    expect($r['samples'])->toBe(10);
    expect($r['hits'])->toBe(10);
});

it('applies the rank filter — top-1 only', function () {
    // seedSnapshots cycles rank through 1..8, so top-1 = every 8th row.
    seedSnapshots(16); // 16 rows → rank=1 appears twice.

    $r = svc()->calibrate(['rank' => 'top1'], 60);
    expect($r['samples'])->toBe(2);
});

it('applies the medal filter — gold only', function () {
    seedSnapshots(10, ['medal' => 'gold', 'hit' => true]);
    for ($i = 0; $i < 10; $i++) {
        SlateSnapshot::create([
            'date'  => CarbonImmutable::create(2026, 10, 4)->subDays($i)->toDateString(),
            'sport' => 'nfl',
            'rank'  => ($i % 8) + 1,
            'name'  => 'Silver '.$i,
            'score' => 60,
            'tier'  => 'target',
            'medal' => 'silver',
            'hit'   => false,
        ]);
    }

    $r = svc()->calibrate(['medal' => 'gold'], 60);
    expect($r['samples'])->toBe(10);
});

it('team-implied floor excludes nulls when floor > 0', function () {
    seedSnapshots(10, ['team_implied' => 5.0, 'hit' => true]);
    for ($i = 0; $i < 10; $i++) {
        SlateSnapshot::create([
            'date'          => CarbonImmutable::create(2026, 10, 4)->subDays($i)->toDateString(),
            'sport'         => 'nfl',
            'rank'          => ($i % 8) + 1,
            'name'          => 'Null '.$i,
            'score'         => 60,
            'tier'          => 'target',
            'team_implied'  => null,
            'hit'           => false,
        ]);
    }

    $r = svc()->calibrate(['min_team_implied' => 4.0], 60);
    expect($r['samples'])->toBe(10);
    expect($r['hits'])->toBe(10);

    // Floor at 0 includes everyone.
    $r0 = svc()->calibrate(['min_team_implied' => 0.0], 60);
    expect($r0['samples'])->toBe(20);
});

it('breakdown_by_tier counts match the filter', function () {
    seedSnapshots(8, ['tier' => 'elite', 'hit' => true]);
    for ($i = 0; $i < 8; $i++) {
        SlateSnapshot::create([
            'date'  => CarbonImmutable::create(2026, 10, 4)->subDays($i)->toDateString(),
            'sport' => 'nfl',
            'rank'  => ($i % 8) + 1,
            'name'  => 'Target '.$i,
            'score' => 60,
            'tier'  => 'target',
            'hit'   => $i % 2 === 0,
        ]);
    }

    $r = svc()->calibrate([], 60);
    expect($r['breakdown_by_tier']['elite']['samples'])->toBe(8);
    expect($r['breakdown_by_tier']['elite']['hits'])->toBe(8);
    expect($r['breakdown_by_tier']['target']['samples'])->toBe(8);
    expect($r['breakdown_by_tier']['target']['hits'])->toBe(4);
});

it('fair odds derive from the hit rate', function () {
    // 20 picks, 10 hits → 50% → fair line = -100.
    seedSnapshots(20);

    $r = svc()->calibrate([], 60);
    expect($r['hit_rate'])->toBe(0.5);
    expect($r['implied_fair_odds'])->toBe('-100');
});

it('empty filter result shape is stable', function () {
    $r = svc()->calibrate([], 60);
    expect($r['samples'])->toBe(0);
    expect($r['hits'])->toBe(0);
    expect($r['hit_rate'])->toBeNull();
    expect($r['breakdown_by_tier'])->toHaveKeys(['elite', 'target', 'watch', 'avoid']);
    expect($r['breakdown_by_sport'])->toHaveKeys(['mlb', 'nfl', 'nhl', 'nba']);
    expect($r['breakdown_by_rank'])->toHaveKeys(['#1', '#2-3', '#4-8']);
});
