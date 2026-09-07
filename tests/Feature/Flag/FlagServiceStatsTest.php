<?php

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Models\Flag;
use App\Models\User;
use App\Services\FlagService;
use Illuminate\Support\Carbon;

/**
 * FlagService — stats-computation tests.
 *
 * This file is the credibility engine. If any test here regresses, the number
 * on the Stats page is lying and the whole product's claim is broken (per
 * founder mandate: "the stats must be mathematically correct — this is the
 * number that sells the subscription").
 *
 * Rules pinned:
 *   BR-002 — stats live, never cached
 *   BR-005 — verdict states hit|miss|expired
 *   Query pattern #5-8 — expired NOT in hit-rate denominator
 *   Query pattern #9 — streak walks only hit|miss (expired invisible)
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    // Fixed "now" so trend windows and streak ordering are deterministic.
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 12, 0, 0, 'America/New_York'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function stats(): FlagService
{
    return app(FlagService::class);
}

// -----------------------------------------------------------------------------
// overallHitRate — the headline number
// -----------------------------------------------------------------------------

it('overallHitRate: zero flags returns NULL (never divides by zero)', function () {
    $u = User::factory()->create();
    expect(stats()->overallHitRate($u))->toBeNull();
});

it('overallHitRate: 10 pending (verdict NULL), 0 decided → NULL', function () {
    $u = User::factory()->create();
    Flag::factory()->count(10)->for($u)->active()->create();
    expect(stats()->overallHitRate($u))->toBeNull();
});

it('overallHitRate: 10 expired, 0 hit/miss → NULL (expired NOT in denominator, BR-002)', function () {
    $u = User::factory()->create();
    Flag::factory()->count(10)->for($u)->expired()->create();
    expect(stats()->overallHitRate($u))->toBeNull();
});

it('overallHitRate: 1 hit + 1 miss → 0.5 exactly', function () {
    $u = User::factory()->create();
    Flag::factory()->for($u)->hit()->create();
    Flag::factory()->for($u)->miss()->create();
    expect(stats()->overallHitRate($u))->toBe(0.5);
});

it('overallHitRate: 10 hit, 0 miss → 1.0 (perfect)', function () {
    $u = User::factory()->create();
    Flag::factory()->count(10)->for($u)->hit()->create();
    expect(stats()->overallHitRate($u))->toBe(1.0);
});

it('overallHitRate: 0 hit, 10 miss → 0.0 (zero, not null — we HAVE decisions)', function () {
    $u = User::factory()->create();
    Flag::factory()->count(10)->for($u)->miss()->create();
    expect(stats()->overallHitRate($u))->toBe(0.0);
});

it('overallHitRate: expired flags do NOT drag the rate down', function () {
    $u = User::factory()->create();
    Flag::factory()->count(3)->for($u)->hit()->create();
    Flag::factory()->count(1)->for($u)->miss()->create();
    Flag::factory()->count(10)->for($u)->expired()->create();

    // 3H, 1M, 10Expired: rate = 3 / (3+1) = 0.75. Expired ignored.
    expect(stats()->overallHitRate($u))->toBe(0.75);
});

it('overallHitRate: $days=30 window ignores flags decided outside the window', function () {
    $u = User::factory()->create();

    // Inside 30-day window: 2H, 2M → 0.5
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(5))->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(10))->create();
    Flag::factory()->for($u)->miss()->decidedOn('miss', Carbon::today()->subDays(15))->create();
    Flag::factory()->for($u)->miss()->decidedOn('miss', Carbon::today()->subDays(20))->create();

    // OUTSIDE: 10H — should be ignored, else the rate would climb above 0.5.
    Flag::factory()->count(10)->for($u)->hit()
        ->decidedOn('hit', Carbon::today()->subDays(60))->create();

    expect(stats()->overallHitRate($u, 30))->toBe(0.5);
});

// -----------------------------------------------------------------------------
// hitRateBySport — must include all sports as keys (SSOT §7: "shows '—' never 0%")
// -----------------------------------------------------------------------------

it('hitRateBySport: returns entry for every sport; null when no decided flags for it', function () {
    $u = User::factory()->create();

    // MLB: 3H 2M → 0.6
    Flag::factory()->count(3)->for($u)->forSport('MLB')->hit()->create();
    Flag::factory()->count(2)->for($u)->forSport('MLB')->miss()->create();

    $r = stats()->hitRateBySport($u);

    expect($r)->toHaveKeys(['MLB', 'NBA', 'NFL'])
        ->and($r['MLB'])->toBe(0.6)
        ->and($r['NBA'])->toBeNull()
        ->and($r['NFL'])->toBeNull();
});

it('hitRateBySport: expired flags are excluded from every sport bucket', function () {
    $u = User::factory()->create();

    Flag::factory()->count(1)->for($u)->forSport('MLB')->hit()->create();
    Flag::factory()->count(1)->for($u)->forSport('MLB')->miss()->create();
    Flag::factory()->count(9)->for($u)->forSport('MLB')->expired()->create();

    // 1H, 1M, 9E → 0.5 for MLB
    expect(stats()->hitRateBySport($u)['MLB'])->toBe(0.5);
});

// -----------------------------------------------------------------------------
// hitRateByConfidence
// -----------------------------------------------------------------------------

it('hitRateByConfidence: returns high/medium/watch with correct rates and nulls', function () {
    $u = User::factory()->create();

    Flag::factory()->count(5)->for($u)->highConfidence()->hit()->create();
    Flag::factory()->count(5)->for($u)->highConfidence()->miss()->create();
    // medium: nothing decided
    Flag::factory()->count(1)->for($u)->watch()->hit()->create();
    Flag::factory()->count(4)->for($u)->watch()->miss()->create();

    $r = stats()->hitRateByConfidence($u);

    expect($r)->toHaveKeys(['high', 'medium', 'watch'])
        ->and($r['high'])->toBe(0.5)
        ->and($r['medium'])->toBeNull()
        ->and($r['watch'])->toBe(0.2);
});

// -----------------------------------------------------------------------------
// hitRateByWindow (1/2/3)
// -----------------------------------------------------------------------------

it('hitRateByWindow: returns entry for windows 1, 2, 3 with correct rates', function () {
    $u = User::factory()->create();

    // 1-day: 4H, 6M → 0.4
    Flag::factory()->count(4)->for($u)->withWindow(1)->hit()->create();
    Flag::factory()->count(6)->for($u)->withWindow(1)->miss()->create();
    // 2-day: 3H, 7M → 0.3
    Flag::factory()->count(3)->for($u)->withWindow(2)->hit()->create();
    Flag::factory()->count(7)->for($u)->withWindow(2)->miss()->create();
    // 3-day: 5H, 5M → 0.5
    Flag::factory()->count(5)->for($u)->withWindow(3)->hit()->create();
    Flag::factory()->count(5)->for($u)->withWindow(3)->miss()->create();

    $r = stats()->hitRateByWindow($u);

    expect($r)->toHaveKeys([1, 2, 3])
        ->and($r[1])->toBe(0.4)
        ->and($r[2])->toBe(0.3)
        ->and($r[3])->toBe(0.5);
});

it('hitRateByWindow: window with no decided flags → null (never 0.0)', function () {
    $u = User::factory()->create();
    Flag::factory()->for($u)->withWindow(1)->hit()->create();
    // no window=2, no window=3 decided
    Flag::factory()->for($u)->withWindow(2)->active()->create();

    $r = stats()->hitRateByWindow($u);
    expect($r[1])->toBe(1.0)
        ->and($r[2])->toBeNull()
        ->and($r[3])->toBeNull();
});

// -----------------------------------------------------------------------------
// currentStreak
// -----------------------------------------------------------------------------

it('currentStreak: last 4 decisions all hits → {type: hit, count: 4}', function () {
    $u = User::factory()->create();

    // Older loss:
    Flag::factory()->for($u)->miss()->decidedOn('miss', Carbon::today()->subDays(10))->create();
    // 4 recent hits:
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(4))->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(3))->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(2))->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(1))->create();

    $s = stats()->currentStreak($u);
    expect($s['type'])->toBe('hit')
        ->and($s['count'])->toBe(4);
});

it('currentStreak: last decision is a miss, prior 3 hits → {type: miss, count: 1}', function () {
    $u = User::factory()->create();

    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(4))->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(3))->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(2))->create();
    Flag::factory()->for($u)->miss()->decidedOn('miss', Carbon::today()->subDays(1))->create();

    $s = stats()->currentStreak($u);
    expect($s['type'])->toBe('miss')
        ->and($s['count'])->toBe(1);
});

it('currentStreak: no decided flags → {type: null, count: 0}', function () {
    $u = User::factory()->create();
    Flag::factory()->count(3)->for($u)->active()->create();
    Flag::factory()->count(2)->for($u)->expired()->create();

    $s = stats()->currentStreak($u);
    expect($s['type'])->toBeNull()
        ->and($s['count'])->toBe(0);
});

it('currentStreak: an expired flag between hits does NOT break the streak (expired excluded, QUERY-PATTERNS #9)', function () {
    $u = User::factory()->create();

    // In verdict_date order: hit, hit, EXPIRED, hit, hit — the expired is invisible
    // to the streak walk, so the streak = 4 consecutive hits (all four hit rows).
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(5))->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(4))->create();
    Flag::factory()->for($u)->expired()
        ->state(['flagged_date' => Carbon::today()->subDays(5)->toDateString(),
                 'window_closes_at' => Carbon::today()->subDays(3)->toDateString(),
                 'verdict_date' => Carbon::today()->subDays(3)->toDateString()])
        ->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(2))->create();
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(1))->create();

    $s = stats()->currentStreak($u);
    expect($s['type'])->toBe('hit')
        ->and($s['count'])->toBe(4);
});

it("currentStreak.sport: single-sport streak → sport is that sport's code", function () {
    $u = User::factory()->create();

    Flag::factory()->for($u)->forSport('MLB')->hit()->decidedOn('hit', Carbon::today()->subDays(3))->create();
    Flag::factory()->for($u)->forSport('MLB')->hit()->decidedOn('hit', Carbon::today()->subDays(2))->create();
    Flag::factory()->for($u)->forSport('MLB')->hit()->decidedOn('hit', Carbon::today()->subDays(1))->create();

    $s = stats()->currentStreak($u);
    expect($s['type'])->toBe('hit')
        ->and($s['count'])->toBe(3)
        ->and($s['sport'])->toBe('MLB');
});

it('currentStreak.sport: mixed-sport streak → sport is null', function () {
    $u = User::factory()->create();

    Flag::factory()->for($u)->forSport('MLB')->hit()->decidedOn('hit', Carbon::today()->subDays(3))->create();
    Flag::factory()->for($u)->forSport('NBA')->hit()->decidedOn('hit', Carbon::today()->subDays(2))->create();
    Flag::factory()->for($u)->forSport('MLB')->hit()->decidedOn('hit', Carbon::today()->subDays(1))->create();

    $s = stats()->currentStreak($u);
    expect($s['type'])->toBe('hit')
        ->and($s['count'])->toBe(3)
        ->and($s['sport'])->toBeNull();
});

// -----------------------------------------------------------------------------
// trendSeries
// -----------------------------------------------------------------------------

it('trendSeries: returns a per-day series covering the requested range', function () {
    $u = User::factory()->create();

    // Sprinkle a few decided flags to make the series non-null on some days:
    Flag::factory()->for($u)->hit()->decidedOn('hit', Carbon::today()->subDays(10))->create();
    Flag::factory()->for($u)->miss()->decidedOn('miss', Carbon::today()->subDays(9))->create();

    $series = stats()->trendSeries($u, 60, 7);

    // At LEAST 30 entries — implementations differ on whether the array is
    // exactly $days long or $days - $window + 1; both are documented as
    // acceptable by the founder brief.
    expect($series)->toBeArray()
        ->and(count($series))->toBeGreaterThanOrEqual(30);

    foreach ($series as $entry) {
        expect($entry)->toHaveKeys(['date', 'rate']);
        expect($entry['rate'] === null || is_float($entry['rate']))->toBeTrue();
    }
});

it('trendSeries: days whose rolling window has 0 decided → rate is NULL (never 0.0)', function () {
    $u = User::factory()->create();
    // No flags at all: every day's rolling rate must be null.
    $series = stats()->trendSeries($u, 30, 7);

    foreach ($series as $entry) {
        expect($entry['rate'])->toBeNull();
    }
});

it('trendSeries: a single hit decided 2 days ago yields rate=1.0 on that day', function () {
    $u = User::factory()->create();
    Flag::factory()->for($u)->hit()
        ->decidedOn('hit', Carbon::today()->subDays(2))->create();

    $series = stats()->trendSeries($u, 30, 7);

    // Find the row for the day the hit landed.
    $target = Carbon::today()->subDays(2)->toDateString();
    $row = collect($series)->firstWhere('date', $target);

    expect($row)->not->toBeNull()
        ->and($row['rate'])->toBe(1.0);
});

// -----------------------------------------------------------------------------
// totals
// -----------------------------------------------------------------------------

it('totals: returns {logged, decided, pending, expired} with the right counts', function () {
    $u = User::factory()->create();

    Flag::factory()->count(4)->for($u)->hit()->create();
    Flag::factory()->count(2)->for($u)->miss()->create();
    Flag::factory()->count(3)->for($u)->active()->create();
    Flag::factory()->count(1)->for($u)->expired()->create();

    $t = stats()->totals($u);

    expect($t)->toHaveKeys(['logged', 'decided', 'pending', 'expired'])
        ->and($t['logged'])->toBe(10)
        ->and($t['decided'])->toBe(6) // hit + miss only
        ->and($t['pending'])->toBe(3)
        ->and($t['expired'])->toBe(1);
});
