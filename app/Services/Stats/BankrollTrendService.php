<?php

declare(strict_types=1);

namespace App\Services\Stats;

use App\Models\Flag;
use App\Models\User;
use App\Support\MoneylineMath;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BankrollTrendService — the "proof you beat the close" surface.
 *
 * Rudebets sells projections; ScoutEdge sells closing-line value. This
 * service produces the time series that powers the /stats top-of-page
 * trend graph: cumulative ROI over N days with a rolling 10-flag CLV%
 * overlay.
 *
 * Reads only `flags` for the authenticated user (per SSOT §BR-002 — no
 * cached aggregates; recomputed live per request). Every DB read is
 * wrapped in a try/catch so a schema hiccup or empty table degrades to
 * an empty payload instead of a 500 — the UI treats "no points" the
 * same as "not enough data yet."
 *
 * Math:
 *   · Unit size = 1u per flag. Payout on hit = decimal(odds_at_flag) − 1;
 *     loss on miss = −1. (Uses MoneylineMath::americanOddsToMultiplier
 *     which already encodes decimal_odds − 1.)
 *   · ROI%  = running sum of unit_result / running flag count × 100.
 *   · CLV%  = (implied_prob(odds_at_close) − implied_prob(odds_at_flag))
 *             × 100. Positive = you beat the close.
 *   · Rolling CLV% = trailing-10 mean of per-flag CLV, computed only
 *     over flags whose odds_at_close is non-null. Flags without close
 *     odds still contribute to ROI; they just don't move the CLV line.
 *
 * Output shape (what the Livewire computed binds and the blade reads):
 *   [
 *     'points' => [
 *       ['date' => 'YYYY-MM-DD', 'cum_roi' => float, 'rolling_clv' => ?float],
 *       ...
 *     ],
 *     'kpis'   => [
 *       'current_roi'   => ?float,   // last cum_roi, or null if empty
 *       'avg_clv'       => ?float,   // mean per-flag CLV% across the window
 *       'flags_graded'  => int,      // count of hit/miss flags in window
 *       'flags_with_clv'=> int,      // subset with odds_at_close populated
 *     ],
 *   ]
 */
final class BankrollTrendService
{
    /** Trailing window for the rolling CLV mean. */
    public const int CLV_WINDOW = 10;

    /** Minimum graded flags with close odds before the chart becomes meaningful. */
    public const int MIN_CLV_FLAGS = 5;

    /**
     * @return array{
     *   points: array<int, array{date:string, cum_roi:float, rolling_clv:?float}>,
     *   kpis: array{current_roi: ?float, avg_clv: ?float, flags_graded: int, flags_with_clv: int}
     * }
     */
    public function timeseries(User $user, int $days): array
    {
        $empty = [
            'points' => [],
            'kpis'   => [
                'current_roi'    => null,
                'avg_clv'        => null,
                'flags_graded'   => 0,
                'flags_with_clv' => 0,
            ],
        ];

        try {
            $tz   = config('app.timezone') ?? 'America/New_York';
            $from = CarbonImmutable::now($tz)->subDays(max(1, $days))->toDateString();

            $flags = Flag::query()
                ->forUser((int) $user->id)
                ->whereIn('verdict', ['hit', 'miss'])
                ->whereNotNull('odds_at_flag')
                ->whereNotNull('verdict_date')
                ->whereDate('verdict_date', '>=', $from)
                ->orderBy('verdict_date')
                ->orderBy('id')
                ->get(['id', 'verdict', 'verdict_date', 'odds_at_flag', 'odds_at_close']);
        } catch (Throwable $e) {
            Log::warning('BankrollTrendService: flag read failed', [
                'user_id' => $user->id ?? null,
                'error'   => $e->getMessage(),
            ]);
            return $empty;
        }

        if ($flags->isEmpty()) {
            return $empty;
        }

        $points        = [];
        $cumUnits      = 0.0;
        $n             = 0;
        $clvTrail      = [];      // last CLV_WINDOW per-flag CLV values (close-odds flags only)
        $clvSumAll     = 0.0;     // for KPI avg
        $clvCountAll   = 0;

        foreach ($flags as $flag) {
            $odds = (int) $flag->odds_at_flag;
            $mult = MoneylineMath::americanOddsToMultiplier($odds); // decimal − 1
            if ($mult === null) {
                // Unparseable odds → skip. Shouldn't happen with int casts
                // but fail-soft rather than divide-by-zero later.
                continue;
            }

            $verdictVal = $flag->verdict instanceof \BackedEnum
                ? $flag->verdict->value
                : (string) $flag->verdict;
            $isHit      = $verdictVal === 'hit';
            $unitResult = $isHit ? $mult : -1.0;
            $cumUnits  += $unitResult;
            $n++;

            // Per-flag CLV% — only when both lines are present and parseable.
            $perFlagClv = null;
            if ($flag->odds_at_close !== null) {
                $pFlag  = MoneylineMath::impliedFromAmericanOdds((int) $flag->odds_at_flag);
                $pClose = MoneylineMath::impliedFromAmericanOdds((int) $flag->odds_at_close);
                if ($pFlag !== null && $pClose !== null) {
                    // Positive = you beat the close (your implied < close implied).
                    $perFlagClv = ($pClose - $pFlag) * 100.0;
                    $clvTrail[] = $perFlagClv;
                    if (count($clvTrail) > self::CLV_WINDOW) {
                        array_shift($clvTrail);
                    }
                    $clvSumAll   += $perFlagClv;
                    $clvCountAll += 1;
                }
            }

            $rollingClv = $clvTrail === []
                ? null
                : round(array_sum($clvTrail) / count($clvTrail), 3);

            $vd = $flag->verdict_date;
            $dateStr = $vd instanceof \Carbon\CarbonInterface
                ? $vd->toDateString()
                : (string) $vd;

            $points[] = [
                'date'        => $dateStr,
                'cum_roi'     => round(($cumUnits / $n) * 100.0, 3),
                'rolling_clv' => $rollingClv,
            ];
        }

        $currentRoi = $points !== []
            ? end($points)['cum_roi']
            : null;
        $avgClv = $clvCountAll > 0
            ? round($clvSumAll / $clvCountAll, 3)
            : null;

        return [
            'points' => $points,
            'kpis'   => [
                'current_roi'    => $currentRoi,
                'avg_clv'        => $avgClv,
                'flags_graded'   => $n,
                'flags_with_clv' => $clvCountAll,
            ],
        ];
    }
}
