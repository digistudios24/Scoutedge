<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Odds ↔ probability conversions plus the two calibration curves that
 * turn our own 0-100 HrScore / TdScore into an estimated hit probability.
 *
 * The point isn't to replicate the sportsbook's number to the cent —
 * we don't have a market feed and pretending we do would be dishonest.
 * The point is to let the pick card say something like:
 *
 *     Model 12%  ·  Fair +720  ·  Beat this at your book
 *
 * so the bettor sees a concrete "what I need to beat" number instead of
 * an abstract "78 elite". The calibration curves were fitted from public
 * MLB HR-per-PA and NFL anytime-TD rates by tier + a linear ramp; they
 * will move once we have enough graded slate_snapshots to fit an
 * empirical curve (see EngineCalibrationService).
 */
final class MoneylineMath
{
    /**
     * Estimated MLB anytime-HR probability from an HrScore.score (0-100).
     * Anchored at league-average PA-HR rate for score 40 (2%), scaling
     * up to ~20% for elite grades. Bounded so garbage-in never returns
     * a garbage probability.
     */
    public static function mlbHrProbability(int $score): float
    {
        $clamped = max(0, min(100, $score));
        // Baseline 2% at score 40, +18 pp linearly to score 90+.
        $p = 0.02 + max(0.0, ($clamped - 40) / 50.0) * 0.18;
        return round(max(0.005, min(0.40, $p)), 4);
    }

    /**
     * Estimated NFL anytime-TD probability from a TdScore.score (0-100).
     * TD rates run much higher than HR rates — an RB1 in a decent game
     * clears 50% routinely. Anchored at 23% for score 40, ramping to
     * ~62% for elite.
     */
    public static function nflTdProbability(int $score): float
    {
        $clamped = max(0, min(100, $score));
        // Baseline 15% at score 30, +55 pp linearly to score 100.
        $p = 0.15 + max(0.0, ($clamped - 30) / 70.0) * 0.55;
        return round(max(0.05, min(0.85, $p)), 4);
    }

    /**
     * Estimated NHL anytime-goal probability from a GoalScore.score
     * (0-100). Goal rates run between MLB-HR and NFL-TD:
     * mid-tier skater on an average night ~15%, elite scorer in a
     * target matchup ~45%. Anchored at 8% for score 30, ramping to
     * ~45% for elite.
     */
    public static function nhlGoalProbability(int $score): float
    {
        $clamped = max(0, min(100, $score));
        $p = 0.08 + max(0.0, ($clamped - 30) / 70.0) * 0.37;
        return round(max(0.03, min(0.60, $p)), 4);
    }

    /**
     * Estimated NBA first-basket probability from an NbaScore.score
     * (0-100). First-basket is a true long-shot market — even the
     * highest-usage starter clears ~22% on a hot night, and a bench
     * player sits in the low single digits. Anchored at 5% for score 30,
     * ramping to ~22% for elite. Capped at 25% so we never pretend
     * first-basket is near a coin flip.
     */
    public static function nbaFirstBasketProbability(int $score): float
    {
        $clamped = max(0, min(100, $score));
        $p = 0.05 + max(0.0, ($clamped - 30) / 70.0) * 0.17;
        return round(max(0.02, min(0.25, $p)), 4);
    }

    /**
     * American odds for a fair market at the given probability. Positive
     * for underdogs (< 50%), negative for favorites. Returns a string
     * with the leading sign already applied ("+240", "-165") for direct
     * blade rendering.
     */
    public static function probabilityToAmericanOdds(float $probability): string
    {
        $p = max(0.001, min(0.999, $probability));
        if ($p >= 0.5) {
            $n = (int) round(-100.0 * $p / (1.0 - $p));
            return (string) $n;
        }
        $n = (int) round(100.0 * (1.0 - $p) / $p);
        return '+'.$n;
    }

    /**
     * Profit multiplier for a $1 stake at the given American-odds line.
     *   +150 → 1.50   (win $1.50 on a $1 stake)
     *   -110 → 0.9090909  (win $0.91 on a $1 stake)
     * Returns null when the input doesn't parse. Used by bankroll
     * accounting (FlagService::recordVerdict) to translate a `hit`
     * into a units_result number the /stats page can sum.
     */
    public static function americanOddsToMultiplier(int|string|null $odds): ?float
    {
        if ($odds === null) {
            return null;
        }
        $raw = is_int($odds) ? (string) $odds : trim($odds);
        if ($raw === '' || ! preg_match('/^[+-]?\d+$/', $raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n === 0) {
            return null;
        }
        if ($n > 0) {
            return round($n / 100.0, 4);
        }
        return round(100.0 / -$n, 4);
    }

    /**
     * Implied probability from an American-odds line. Accepts strings
     * with leading "+" ("+240"), plain integers, or negative integers
     * ("-165"). Returns a probability in (0, 1) or null when the input
     * doesn't parse to a valid line.
     */
    public static function impliedFromAmericanOdds(int|string|null $odds): ?float
    {
        if ($odds === null) {
            return null;
        }
        $raw = is_int($odds) ? (string) $odds : trim($odds);
        if ($raw === '') {
            return null;
        }
        // Accept +240, -165, or bare 240 (treated as +240).
        if (! preg_match('/^[+-]?\d+$/', $raw)) {
            return null;
        }
        $n = (int) $raw;
        if ($n === 0) {
            return null;
        }
        if ($n > 0) {
            return round(100.0 / ($n + 100.0), 4);
        }
        return round((-$n) / ((-$n) + 100.0), 4);
    }
}
