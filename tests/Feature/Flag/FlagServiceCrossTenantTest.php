<?php

use App\Models\Flag;
use App\Models\User;
use App\Services\FlagService;
use Illuminate\Support\Carbon;

/**
 * SECURITY — cross-tenant isolation.
 *
 * Phase 1 has a single owner, but PERMISSION-MATRIX and DB-DESIGN §5 both
 * require every stats read and every write to be user-scoped. These tests keep
 * the code Phase-2-ready and prove there's no accidental cross-user leakage
 * even in the single-owner build.
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 12, 0, 0, 'America/New_York'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function tenantSvc(): FlagService
{
    return app(FlagService::class);
}

it("overallHitRate for user A does not include user B's flags", function () {
    $a = User::factory()->create();
    $b = User::factory()->create();

    // A: 1H, 1M → 0.5
    Flag::factory()->for($a)->hit()->create();
    Flag::factory()->for($a)->miss()->create();

    // B: 10H, 0M → would push A's rate up if leakage occurred
    Flag::factory()->count(10)->for($b)->hit()->create();

    expect(tenantSvc()->overallHitRate($a))->toBe(0.5)
        ->and(tenantSvc()->overallHitRate($b))->toBe(1.0);
});

it("hitRateBySport for user A does not include user B's flags", function () {
    $a = User::factory()->create();
    $b = User::factory()->create();

    Flag::factory()->for($a)->forSport('MLB')->hit()->create();
    Flag::factory()->for($b)->forSport('MLB')->miss()->create();

    expect(tenantSvc()->hitRateBySport($a)['MLB'])->toBe(1.0)
        ->and(tenantSvc()->hitRateBySport($b)['MLB'])->toBe(0.0);
});

it("currentStreak for user A does not include user B's decided flags", function () {
    $a = User::factory()->create();
    $b = User::factory()->create();

    Flag::factory()->for($a)->hit()->decidedOn('hit', Carbon::today()->subDays(1))->create();
    // B has 3 misses that are more recent — should be invisible to A's streak.
    Flag::factory()->for($b)->miss()->decidedOn('miss', Carbon::today())->create();
    Flag::factory()->for($b)->miss()->decidedOn('miss', Carbon::today())->create();
    Flag::factory()->for($b)->miss()->decidedOn('miss', Carbon::today())->create();

    $sA = tenantSvc()->currentStreak($a);
    expect($sA['type'])->toBe('hit')
        ->and($sA['count'])->toBe(1);
});

it("totals for user A does not include user B's flags", function () {
    $a = User::factory()->create();
    $b = User::factory()->create();

    Flag::factory()->count(2)->for($a)->hit()->create();
    Flag::factory()->count(50)->for($b)->hit()->create();

    expect(tenantSvc()->totals($a)['logged'])->toBe(2)
        ->and(tenantSvc()->totals($b)['logged'])->toBe(50);
});

it("sweepExpiredFor(userA) does NOT touch user B's flags", function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 0, 5, 0, 'America/New_York'));

    $a = User::factory()->create();
    $b = User::factory()->create();

    // Both users have an expired-eligible flag.
    $flagA = Flag::factory()->for($a)->active()
        ->state([
            'flagged_date' => '2026-09-05',
            'conversion_window_days' => 2,
            'window_closes_at' => '2026-09-07',
        ])
        ->create();

    $flagB = Flag::factory()->for($b)->active()
        ->state([
            'flagged_date' => '2026-09-05',
            'conversion_window_days' => 2,
            'window_closes_at' => '2026-09-07',
        ])
        ->create();

    $sweptA = tenantSvc()->sweepExpiredFor($a);

    expect($sweptA)->toBe(1)
        ->and($flagA->refresh()->verdict->value)->toBe('expired')
        ->and($flagB->refresh()->verdict)->toBeNull();
});
