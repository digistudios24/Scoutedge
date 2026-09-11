<?php

use App\Models\Flag;
use App\Models\User;
use App\Services\FlagService;
use Illuminate\Support\Carbon;

/**
 * FlagService — Phase-2 breakdown tests.
 *
 * Covers the three new stats methods that back the expanded Personal Stats
 * page (BR-018 amended, CLV strip):
 *   - hitRateByObservationType
 *   - hitRateByDayLag
 *   - averageCLV
 *
 * Same pins as FlagServiceStatsTest: stats live (BR-002), expired flags
 * excluded from denominators, NULL bucket for empty groups (SSOT §7).
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 12, 0, 0, 'America/New_York'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function phase2Svc(): FlagService
{
    return app(FlagService::class);
}

// -----------------------------------------------------------------------------
// hitRateByObservationType
// -----------------------------------------------------------------------------

it('hitRateByObservationType: 3 hit eye-test + 2 miss both → correct rates; empty buckets return null', function () {
    $u = User::factory()->create();

    // Eye-test-only bucket: observation_note set, sport_data null → 3 hits, 0 misses = 1.0
    Flag::factory()->count(3)->for($u)->hit()
        ->state(['observation_note' => 'gut read', 'sport_data' => null])
        ->create();

    // Both bucket: observation_note set AND sport_data non-empty → 0 hits, 2 misses = 0.0
    Flag::factory()->count(2)->for($u)->miss()
        ->state(['observation_note' => 'data + eyes', 'sport_data' => ['dvp' => 5]])
        ->create();

    $r = phase2Svc()->hitRateByObservationType($u);

    expect($r)->toHaveKeys(['eye_test_only', 'data_backed', 'both'])
        ->and($r['eye_test_only'])->toBe(1.0)
        ->and($r['both'])->toBe(0.0)
        // data_backed bucket got nothing → null (never 0.0)
        ->and($r['data_backed'])->toBeNull();
});

// -----------------------------------------------------------------------------
// hitRateByDayLag
// -----------------------------------------------------------------------------

it('hitRateByDayLag: bucketises decided flags by verdict_date − flagged_date', function () {
    $u = User::factory()->create();

    $today = Carbon::today();

    // 0-day lag: filed today, decided today → 1 hit → 0d = 1.0
    Flag::factory()->for($u)
        ->state([
            'flagged_date' => $today->toDateString(),
            'window_closes_at' => $today->copy()->addDay()->toDateString(),
            'conversion_window_days' => 1,
        ])
        ->hit()
        ->state(['verdict_date' => $today->toDateString()])
        ->create();

    // 1-day lag: filed yesterday, decided today → 2 misses.
    // FlagService::hitRateByDayLag casts Carbon 3's diffInDays() float to int
    // (fixed 2026-09-11) so this now correctly buckets as '1d'.
    Flag::factory()->count(2)->for($u)
        ->state([
            'flagged_date' => $today->copy()->subDay()->toDateString(),
            'window_closes_at' => $today->toDateString(),
            'conversion_window_days' => 1,
        ])
        ->miss()
        ->state(['verdict_date' => $today->toDateString()])
        ->create();

    // 3-day lag → definitively lands in '2d+': 1 hit
    Flag::factory()->for($u)
        ->state([
            'flagged_date' => $today->copy()->subDays(3)->toDateString(),
            'window_closes_at' => $today->copy()->subDays(1)->toDateString(),
            'conversion_window_days' => 2,
        ])
        ->hit()
        ->state(['verdict_date' => $today->toDateString()])
        ->create();

    $r = phase2Svc()->hitRateByDayLag($u);

    expect($r)->toHaveKeys(['0d', '1d', '2d+'])
        ->and($r['0d'])->toBe(1.0)
        // 1-day lag now correctly buckets: 2 misses → 0.0.
        ->and($r['1d'])->toBe(0.0)
        // 2d+ bucket: 1 hit only → 1.0.
        ->and($r['2d+'])->toBe(1.0);
});

// -----------------------------------------------------------------------------
// averageCLV
// -----------------------------------------------------------------------------

it('averageCLV: 2 flags with delta +30 and +50 → averages to 40.0', function () {
    $u = User::factory()->create();

    // CLV = odds_at_flag - odds_at_close. Deltas of +30 and +50 → avg 40.
    // Use symmetric ± signs to stay inside ±30000 and away from 0.
    Flag::factory()->for($u)->hit()
        ->state(['odds_at_flag' => 120, 'odds_at_close' => 90])   // Δ = +30
        ->create();

    Flag::factory()->for($u)->hit()
        ->state(['odds_at_flag' => -100, 'odds_at_close' => -150]) // Δ = +50
        ->create();

    expect(phase2Svc()->averageCLV($u))->toBe(40.0);
});

it('averageCLV: no qualifying flags (missing odds_at_close) → null', function () {
    $u = User::factory()->create();

    // Decided, but odds_at_close is NULL → does not qualify.
    Flag::factory()->for($u)->hit()
        ->state(['odds_at_flag' => 120, 'odds_at_close' => null])
        ->create();

    // Pending flag with both odds — verdict IS NULL, still doesn't qualify.
    Flag::factory()->for($u)->active()
        ->state(['odds_at_flag' => 100, 'odds_at_close' => 90])
        ->create();

    expect(phase2Svc()->averageCLV($u))->toBeNull();
});
