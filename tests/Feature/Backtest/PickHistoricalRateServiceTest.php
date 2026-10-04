<?php

declare(strict_types=1);

/**
 * PickHistoricalRateService — the per-pick historical hit-rate math.
 *
 * Pins:
 *   · Happy path returns {rate, hits, samples} for a profile with
 *     enough graded snapshots in the window.
 *   · Below MIN_SAMPLES = 10 → null (no misleading noise).
 *   · Null-hit (pending) snapshots are excluded from both numerator
 *     and denominator.
 *   · 60-day window: a row dated 65 days ago is outside the window.
 *   · Unknown profile (tier/rank with no snapshots) → null.
 *   · 5-min cache: a second call does not re-query the DB.
 *   · Rank buckets map 1→#1, 2-3→#2-3, 4-8→#4-8, 9+→null.
 */

use App\Models\SlateSnapshot;
use App\Services\Backtest\PickHistoricalRateService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
 * Seed `$count` snapshots on consecutive days for a profile, cycling
 * hit true/false by index so (hits = ceil($count / 2)).
 *
 * Each row carries a unique date so the (date, sport, rank) unique
 * index does not clash.
 */
function seedProfile(
    int $count,
    string $sport = 'mlb',
    string $tier = 'target',
    int $rank = 1,
    ?int $hitEveryNth = 2, // every even index hits => ~50% rate
    int $startDaysAgo = 0,
): void {
    $base = CarbonImmutable::create(2026, 10, 4, 0, 0, 0, 'America/New_York');
    for ($i = 0; $i < $count; $i++) {
        SlateSnapshot::create([
            'date'         => $base->subDays($startDaysAgo + $i)->toDateString(),
            'sport'        => $sport,
            'rank'         => $rank,
            'name'         => $sport.' '.$tier.' r'.$rank.' p'.$i,
            'team'         => 'XYZ',
            'position'     => 'DH',
            'player_id'    => random_int(100000, 999999),
            'score'        => 70,
            'tier'         => $tier,
            'medal'        => null,
            'team_implied' => 4.5,
            'matchup'      => null,
            'hit'          => $hitEveryNth === null ? true : ($i % $hitEveryNth === 0),
            'graded_at'    => $base,
        ]);
    }
}

function pickSvc(): PickHistoricalRateService
{
    return app(PickHistoricalRateService::class);
}

it('returns rate/hits/samples for a profile with enough graded snapshots', function () {
    // 20 graded rows, half hits — 50% rate on tier=target, rank=1.
    seedProfile(20, 'mlb', 'target', 1);

    $r = pickSvc()->rateFor('mlb', 'target', 1, 60);

    expect($r)->not->toBeNull();
    expect($r['samples'])->toBe(20);
    expect($r['hits'])->toBe(10);
    expect($r['rate'])->toBe(0.5);
});

it('returns null when samples fall under MIN_SAMPLES', function () {
    // 9 rows, all hit — but 9 < 10 so suppression kicks in.
    seedProfile(9, 'mlb', 'elite', 1, hitEveryNth: 1);

    $r = pickSvc()->rateFor('mlb', 'elite', 1, 60);

    expect($r)->toBeNull();
});

it('excludes null-hit (pending) snapshots from the sample', function () {
    // 10 graded rows for the target profile.
    seedProfile(10, 'mlb', 'target', 1, hitEveryNth: 1);
    // 5 pending rows for the SAME profile but different dates so the
    // unique index (date, sport, rank) doesn't collide.
    $base = CarbonImmutable::create(2026, 10, 4, 0, 0, 0, 'America/New_York');
    for ($i = 0; $i < 5; $i++) {
        SlateSnapshot::create([
            'date'  => $base->subDays(20 + $i)->toDateString(),
            'sport' => 'mlb',
            'rank'  => 1,
            'name'  => 'Pending '.$i,
            'score' => 70,
            'tier'  => 'target',
            'hit'   => null, // ungraded
        ]);
    }

    $r = pickSvc()->rateFor('mlb', 'target', 1, 60);

    expect($r)->not->toBeNull();
    expect($r['samples'])->toBe(10);
    expect($r['hits'])->toBe(10);
});

it('honours the 60-day window — older rows are excluded', function () {
    // 10 recent rows (hits) + 5 old rows (misses) seeded way outside
    // the 60-day window. The service should only see the recent 10.
    seedProfile(10, 'nfl', 'elite', 1, hitEveryNth: 1); // recent, all hit
    seedProfile(5, 'nfl', 'elite', 1, hitEveryNth: null, startDaysAgo: 90); // ancient, all hit too but outside window

    $r = pickSvc()->rateFor('nfl', 'elite', 1, 60);

    expect($r)->not->toBeNull();
    expect($r['samples'])->toBe(10);
    expect($r['rate'])->toBe(1.0);
});

it('returns null for an unknown (empty) profile', function () {
    seedProfile(20, 'mlb', 'target', 1);

    $r = pickSvc()->rateFor('mlb', 'avoid', 1, 60);

    expect($r)->toBeNull();
});

it('returns null for ranks outside the 1..8 snapshot pool', function () {
    seedProfile(20, 'mlb', 'target', 1);

    expect(pickSvc()->rateFor('mlb', 'target', 9, 60))->toBeNull();
    expect(pickSvc()->rateFor('mlb', 'target', 0, 60))->toBeNull();
});

it('buckets ranks 2 and 3 together under #2-3', function () {
    // 5 hits at rank 2 + 5 hits at rank 3 == 10 graded samples in the
    // #2-3 bucket, all hits. Below 10 for either rank alone, above the
    // floor combined, so returning rate 1.0 proves the bucket spans
    // both ranks.
    seedProfile(5, 'mlb', 'target', 2, hitEveryNth: 1);
    seedProfile(5, 'mlb', 'target', 3, hitEveryNth: 1);

    expect(pickSvc()->rateFor('mlb', 'target', 2, 60))->toMatchArray([
        'rate'    => 1.0,
        'hits'    => 10,
        'samples' => 10,
    ]);
    expect(pickSvc()->rateFor('mlb', 'target', 3, 60))->toMatchArray([
        'rate'    => 1.0,
        'hits'    => 10,
        'samples' => 10,
    ]);
});

it('buckets ranks 4..8 together under #4-8', function () {
    // 2 hits at rank 4, 2 at 5, 2 at 6, 2 at 7, 3 at 8 == 11 samples,
    // all hits. The #4-8 bucket should see them all.
    seedProfile(2, 'mlb', 'watch', 4, hitEveryNth: 1);
    seedProfile(2, 'mlb', 'watch', 5, hitEveryNth: 1);
    seedProfile(2, 'mlb', 'watch', 6, hitEveryNth: 1);
    seedProfile(2, 'mlb', 'watch', 7, hitEveryNth: 1);
    seedProfile(3, 'mlb', 'watch', 8, hitEveryNth: 1);

    $r = pickSvc()->rateFor('mlb', 'watch', 5, 60);

    expect($r)->not->toBeNull();
    expect($r['samples'])->toBe(11);
    expect($r['rate'])->toBe(1.0);
});

it('separates sport buckets so an MLB profile does not pollute NFL', function () {
    seedProfile(10, 'mlb', 'target', 1, hitEveryNth: 1);
    seedProfile(10, 'nfl', 'target', 1, hitEveryNth: null); // seed value irrelevant — all hits

    // Give NFL a mix so the rates diverge: overwrite half NFL rows to misses.
    SlateSnapshot::where('sport', 'nfl')->orderBy('id')->limit(5)->update(['hit' => false]);

    $mlb = pickSvc()->rateFor('mlb', 'target', 1, 60);
    $nfl = pickSvc()->rateFor('nfl', 'target', 1, 60);

    expect($mlb['rate'])->toBe(1.0);
    expect($nfl['rate'])->toBe(0.5);
});

it('caches results so a second call does not re-query the DB', function () {
    seedProfile(10, 'mlb', 'elite', 1, hitEveryNth: 1);

    $first = pickSvc()->rateFor('mlb', 'elite', 1, 60);
    expect($first)->not->toBeNull();

    // Count queries on the second call — the cached result should
    // short-circuit the SlateSnapshot query entirely.
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $second = pickSvc()->rateFor('mlb', 'elite', 1, 60);
    expect($second)->toEqual($first);
    expect($queries)->toBe(0);
});
