<?php

use App\Models\Flag;
use App\Models\User;
use App\Services\Stats\BankrollTrendService;
use App\Support\MoneylineMath;
use Illuminate\Support\Carbon;

/**
 * BankrollTrendService — the CLV-overlaid bankroll trend graph service.
 *
 * The series is the proof surface at the top of /stats. These tests pin
 * the math and the fail-soft behavior so the KPI tiles never lie.
 *
 * Timezone pinned to America/New_York per DB-DESIGN §2 so verdict_date
 * cutoffs are deterministic between SQLite CI and the production MySQL
 * copy.
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Carbon::setTestNow(Carbon::create(2026, 10, 2, 12, 0, 0, 'America/New_York'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function bankrollSvc(): BankrollTrendService
{
    return app(BankrollTrendService::class);
}

// -----------------------------------------------------------------------------
// Empty / no-data path
// -----------------------------------------------------------------------------

it('returns empty points + null KPIs when the user has zero graded flags', function () {
    $u = User::factory()->create();

    $out = bankrollSvc()->timeseries($u, 60);

    expect($out['points'])->toBe([])
        ->and($out['kpis']['current_roi'])->toBeNull()
        ->and($out['kpis']['avg_clv'])->toBeNull()
        ->and($out['kpis']['flags_graded'])->toBe(0)
        ->and($out['kpis']['flags_with_clv'])->toBe(0);
});

it('ignores active (verdict-null) flags and flags outside the window', function () {
    $u = User::factory()->create();

    // Active — must be excluded from the trend
    Flag::factory()->for($u)->active()
        ->state(['odds_at_flag' => +120, 'odds_at_close' => +100])
        ->create();

    // Decided but 120 days ago — outside a 60-day window
    Flag::factory()->for($u)->hit()
        ->state([
            'odds_at_flag'  => -110,
            'odds_at_close' => -120,
            'verdict_date'  => Carbon::now()->subDays(120)->toDateString(),
        ])
        ->create();

    $out = bankrollSvc()->timeseries($u, 60);
    expect($out['kpis']['flags_graded'])->toBe(0);
});

// -----------------------------------------------------------------------------
// ROI math — mix of hits and misses with known odds
// -----------------------------------------------------------------------------

it('computes cumulative ROI correctly across a hit/miss mix', function () {
    $u = User::factory()->create();

    // 1u staked each; +150 hit returns +1.5, -200 miss returns -1, +100 hit returns +1.
    // Order the service reads them in: by verdict_date asc, then id asc.
    $base = Carbon::now()->subDays(10);

    Flag::factory()->for($u)->hit()
        ->state([
            'odds_at_flag' => 150,
            'verdict_date' => $base->copy()->addDays(0)->toDateString(),
        ])->create();
    Flag::factory()->for($u)->miss()
        ->state([
            'odds_at_flag' => -200,
            'verdict_date' => $base->copy()->addDays(1)->toDateString(),
        ])->create();
    Flag::factory()->for($u)->hit()
        ->state([
            'odds_at_flag' => 100,
            'verdict_date' => $base->copy()->addDays(2)->toDateString(),
        ])->create();

    $out = bankrollSvc()->timeseries($u, 60);

    // Running cumulative P&L in units: +1.5, +0.5, +1.5 → ROI%: 150, 25, 50.
    expect($out['points'])->toHaveCount(3)
        ->and($out['points'][0]['cum_roi'])->toBe(150.0)
        ->and($out['points'][1]['cum_roi'])->toBe(25.0)
        ->and($out['points'][2]['cum_roi'])->toBe(50.0)
        ->and($out['kpis']['current_roi'])->toBe(50.0)
        ->and($out['kpis']['flags_graded'])->toBe(3);
});

// -----------------------------------------------------------------------------
// CLV math + rolling window + handling of null close odds
// -----------------------------------------------------------------------------

it('computes per-flag CLV% and skips flags with null odds_at_close for the CLV line', function () {
    $u = User::factory()->create();
    $base = Carbon::now()->subDays(5);

    // Flag at +150 (implied 40%), close +100 (implied 50%) → CLV = +10pp
    // We flagged BEFORE the market moved to a shorter line → we beat the close.
    Flag::factory()->for($u)->hit()
        ->state([
            'odds_at_flag'  => 150,
            'odds_at_close' => 100,
            'verdict_date'  => $base->copy()->addDays(0)->toDateString(),
        ])->create();

    // Flag at -110 (implied ~52.38%), close null → contributes to ROI only.
    Flag::factory()->for($u)->miss()
        ->state([
            'odds_at_flag'  => -110,
            'odds_at_close' => null,
            'verdict_date'  => $base->copy()->addDays(1)->toDateString(),
        ])->create();

    // Flag at +200 (implied ~33.33%), close +250 (implied ~28.57%)
    //   → CLV = (0.2857 - 0.3333) * 100 = -4.76 (we got WORSE than the close).
    Flag::factory()->for($u)->hit()
        ->state([
            'odds_at_flag'  => 200,
            'odds_at_close' => 250,
            'verdict_date'  => $base->copy()->addDays(2)->toDateString(),
        ])->create();

    $out = bankrollSvc()->timeseries($u, 60);

    expect($out['kpis']['flags_graded'])->toBe(3)
        ->and($out['kpis']['flags_with_clv'])->toBe(2);

    // Expected CLV via the service's own math helper, to avoid duplicating
    // rounding assumptions here.
    $p1Flag  = MoneylineMath::impliedFromAmericanOdds(150);
    $p1Close = MoneylineMath::impliedFromAmericanOdds(100);
    $p3Flag  = MoneylineMath::impliedFromAmericanOdds(200);
    $p3Close = MoneylineMath::impliedFromAmericanOdds(250);
    $clv1 = ($p1Close - $p1Flag) * 100.0;
    $clv3 = ($p3Close - $p3Flag) * 100.0;
    $expectedAvg = round(($clv1 + $clv3) / 2, 3);

    expect($out['kpis']['avg_clv'])->toBe($expectedAvg)
        ->and($clv1)->toBeGreaterThan(0.0)
        ->and($clv3)->toBeLessThan(0.0);

    // Rolling CLV on the middle point (null-close flag) carries the last
    // trailing mean — just the one data point from flag #1 at that moment.
    expect($out['points'][0]['rolling_clv'])->toBe(round($clv1, 3))
        ->and($out['points'][1]['rolling_clv'])->toBe(round($clv1, 3))
        ->and($out['points'][2]['rolling_clv'])->toBe(round(($clv1 + $clv3) / 2, 3));
});

it('rolling CLV only averages the most recent CLV_WINDOW close-odds flags', function () {
    $u = User::factory()->create();
    $base = Carbon::now()->subDays(20);

    // Twelve flags with close odds. First two have CLV = +10pp (via +150→+100),
    // next ten have CLV = 0 (same line both times). Rolling window = 10 should
    // drop the two +10 CLV entries once we're past flag #10.
    for ($i = 0; $i < 2; $i++) {
        Flag::factory()->for($u)->hit()
            ->state([
                'odds_at_flag'  => 150,
                'odds_at_close' => 100,
                'verdict_date'  => $base->copy()->addDays($i)->toDateString(),
            ])->create();
    }
    for ($i = 2; $i < 12; $i++) {
        Flag::factory()->for($u)->miss()
            ->state([
                'odds_at_flag'  => -110,
                'odds_at_close' => -110,
                'verdict_date'  => $base->copy()->addDays($i)->toDateString(),
            ])->create();
    }

    $out = bankrollSvc()->timeseries($u, 60);

    expect($out['points'])->toHaveCount(12);

    // At index 11 (last point) the trailing-10 window is flags #2..#11,
    // all of which have CLV = 0 → rolling CLV = 0.
    expect($out['points'][11]['rolling_clv'])->toBe(0.0);

    // Avg CLV across ALL 12 close-odds flags: two at +10pp, ten at 0.
    $p1Flag  = MoneylineMath::impliedFromAmericanOdds(150);
    $p1Close = MoneylineMath::impliedFromAmericanOdds(100);
    $clv1 = ($p1Close - $p1Flag) * 100.0;
    $expectedAvg = round((2 * $clv1) / 12, 3);
    expect($out['kpis']['avg_clv'])->toBe($expectedAvg);
});
