<?php

use App\Dtos\BaselineResult;
use App\Enums\Sport;
use App\Enums\Verdict;
use App\Models\Flag;
use App\Models\User;
use App\Services\HistoricalBaselineService;

/**
 * HistoricalBaselineService — user-scoped, factor-conditioned hit-rate lookup.
 *
 * Pins BR-002 (never cache) and the cross-tenant boundary. The service must
 * count only the caller's own decided flags whose sport_data map has ALL of
 * the requested factor keys strictly === true.
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
});

function baselineSvc(): HistoricalBaselineService
{
    return app(HistoricalBaselineService::class);
}

/**
 * Helper: create $n decided flags for $user, all with the given factor map
 * merged into sport_data. $hits of them get Verdict::Hit, the rest Miss.
 *
 * @param  array<string, bool>  $sportData
 */
function makeDecidedFlags(User $user, string $sport, array $sportData, int $hits, int $misses): void
{
    if ($hits > 0) {
        Flag::factory()
            ->count($hits)
            ->hit()
            ->forSport($sport)
            ->for($user)
            ->state(['sport_data' => $sportData])
            ->create();
    }
    if ($misses > 0) {
        Flag::factory()
            ->count($misses)
            ->miss()
            ->forSport($sport)
            ->for($user)
            ->state(['sport_data' => $sportData])
            ->create();
    }
}

// -----------------------------------------------------------------------------
// Happy path
// -----------------------------------------------------------------------------

it('returns hit rate and sample size when enough decided flags match all factors', function () {
    $user = User::factory()->create();
    $factors = ['wind_out' => true, 'platoon_advantage' => true];

    makeDecidedFlags($user, Sport::MLB->value, $factors, hits: 6, misses: 9);

    $result = baselineSvc()->forFactors($user, Sport::MLB->value, $factors);

    expect($result)->toBeInstanceOf(BaselineResult::class)
        ->and($result->rate)->toBe(0.4)
        ->and($result->sample_size)->toBe(15)
        ->and($result->hit_count)->toBe(6)
        ->and($result->miss_count)->toBe(9);
});

// -----------------------------------------------------------------------------
// Minimum sample gate
// -----------------------------------------------------------------------------

it('returns null when the matching sample is below the minimum', function () {
    $user = User::factory()->create();
    $factors = ['wind_out' => true, 'platoon_advantage' => true];

    // 3 hits + 5 misses = 8 decided flags, below the default minSample of 10.
    makeDecidedFlags($user, Sport::MLB->value, $factors, hits: 3, misses: 5);

    $result = baselineSvc()->forFactors($user, Sport::MLB->value, $factors);

    expect($result)->toBeNull();
});

it('honors a custom minSample threshold', function () {
    $user = User::factory()->create();
    $factors = ['wind_out' => true];

    makeDecidedFlags($user, Sport::MLB->value, $factors, hits: 2, misses: 3);

    // With minSample=5, sample=5 clears the bar.
    $result = baselineSvc()->forFactors($user, Sport::MLB->value, $factors, minSample: 5);

    expect($result)->not->toBeNull()
        ->and($result->sample_size)->toBe(5)
        ->and($result->rate)->toBe(0.4);
});

// -----------------------------------------------------------------------------
// Cross-tenant boundary
// -----------------------------------------------------------------------------

it('never leaks another user\'s decided flags into the sample', function () {
    $userA = User::factory()->create();
    $userB = User::factory()->create();
    $factors = ['wind_out' => true, 'platoon_advantage' => true];

    // User A has only 4 matching decided flags.
    makeDecidedFlags($userA, Sport::MLB->value, $factors, hits: 2, misses: 2);

    // User B has plenty — but they must NOT count for user A.
    makeDecidedFlags($userB, Sport::MLB->value, $factors, hits: 20, misses: 0);

    $result = baselineSvc()->forFactors($userA, Sport::MLB->value, $factors);

    // 4 < 10 → null. If we leaked user B's rows we'd have gotten 24.
    expect($result)->toBeNull();
});

// -----------------------------------------------------------------------------
// Expired flags never enter the denominator (SSOT BR-002)
// -----------------------------------------------------------------------------

it('excludes expired flags from the sample even when they match all factors', function () {
    $user = User::factory()->create();
    $factors = ['wind_out' => true, 'platoon_advantage' => true];

    // 6 hits + 4 misses = 10 decided → meets the min sample.
    makeDecidedFlags($user, Sport::MLB->value, $factors, hits: 6, misses: 4);

    // 20 expired flags with the same factors — must be invisible.
    Flag::factory()
        ->count(20)
        ->expired()
        ->forSport(Sport::MLB->value)
        ->for($user)
        ->state(['sport_data' => $factors])
        ->create();

    $result = baselineSvc()->forFactors($user, Sport::MLB->value, $factors);

    expect($result)->not->toBeNull()
        ->and($result->sample_size)->toBe(10)
        ->and($result->hit_count)->toBe(6)
        ->and($result->miss_count)->toBe(4)
        ->and($result->rate)->toBe(0.6);
});

// -----------------------------------------------------------------------------
// Exact-subset factor matching — partial matches don't count
// -----------------------------------------------------------------------------

it('does not count a flag that has only a subset of the required factors', function () {
    $user = User::factory()->create();

    // 12 flags where BOTH factors are true — sample of 12, hit rate = 0.5.
    makeDecidedFlags(
        $user,
        Sport::MLB->value,
        ['wind_out' => true, 'platoon_advantage' => true],
        hits: 6,
        misses: 6,
    );

    // 30 flags where ONLY wind_out is true — must NOT count for the query
    // {wind_out, platoon_advantage}.
    makeDecidedFlags(
        $user,
        Sport::MLB->value,
        ['wind_out' => true, 'platoon_advantage' => false],
        hits: 30,
        misses: 0,
    );

    $result = baselineSvc()->forFactors(
        $user,
        Sport::MLB->value,
        ['wind_out' => true, 'platoon_advantage' => true],
    );

    expect($result)->not->toBeNull()
        ->and($result->sample_size)->toBe(12)
        ->and($result->rate)->toBe(0.5);
});

it('ignores factor keys whose value is false or missing on the query side', function () {
    $user = User::factory()->create();

    // 11 flags matching just wind_out=true.
    makeDecidedFlags(
        $user,
        Sport::MLB->value,
        ['wind_out' => true],
        hits: 4,
        misses: 7,
    );

    // Query with a mix of true / false / null — only wind_out=true counts.
    $result = baselineSvc()->forFactors(
        $user,
        Sport::MLB->value,
        [
            'wind_out' => true,
            'platoon_advantage' => false,
            'temperature_favorable' => null,
        ],
    );

    expect($result)->not->toBeNull()
        ->and($result->sample_size)->toBe(11)
        ->and($result->hit_count)->toBe(4)
        ->and($result->miss_count)->toBe(7);
});

// -----------------------------------------------------------------------------
// Cross-sport isolation
// -----------------------------------------------------------------------------

it('does not leak flags from a different sport into the lookup', function () {
    $user = User::factory()->create();
    $factors = ['wind_out' => true];

    // Plenty of MLB history — must not answer an NBA lookup.
    makeDecidedFlags($user, Sport::MLB->value, $factors, hits: 15, misses: 5);

    $result = baselineSvc()->forFactors($user, Sport::NBA->value, $factors);

    expect($result)->toBeNull();
});

// -----------------------------------------------------------------------------
// Empty / all-false factor set
// -----------------------------------------------------------------------------

it('returns null when the factor set has no true entries', function () {
    $user = User::factory()->create();

    // A history that would qualify — but the query has no true factors.
    makeDecidedFlags(
        $user,
        Sport::MLB->value,
        ['wind_out' => true],
        hits: 6,
        misses: 6,
    );

    expect(baselineSvc()->forFactors($user, Sport::MLB->value, []))->toBeNull()
        ->and(baselineSvc()->forFactors($user, Sport::MLB->value, [
            'wind_out' => false,
            'platoon_advantage' => false,
        ]))->toBeNull();
});

// -----------------------------------------------------------------------------
// Benchmark — service must stay under 50 ms on 100 decided flags.
// -----------------------------------------------------------------------------

it('completes in under 50ms on 100 decided flags', function () {
    $user = User::factory()->create();
    $factors = ['wind_out' => true, 'platoon_advantage' => true];

    // 60 matching + 40 non-matching, mix of hits and misses.
    makeDecidedFlags($user, Sport::MLB->value, $factors, hits: 30, misses: 30);
    makeDecidedFlags(
        $user,
        Sport::MLB->value,
        ['wind_out' => true, 'platoon_advantage' => false],
        hits: 20,
        misses: 20,
    );

    // Warm the connection so we measure the query, not the bootstrap.
    baselineSvc()->forFactors($user, Sport::MLB->value, $factors);

    $start = hrtime(true);
    $result = baselineSvc()->forFactors($user, Sport::MLB->value, $factors);
    $elapsedMs = (hrtime(true) - $start) / 1_000_000;

    expect($result)->not->toBeNull()
        ->and($result->sample_size)->toBe(60)
        ->and($elapsedMs)->toBeLessThan(50.0);
});
