<?php

declare(strict_types=1);

namespace App\Services\Edge;

use App\Dtos\EdgeRow;
use App\Support\MlbAssets;
use App\Support\MoneylineMath;

/**
 * EdgeComputationService — pure function from (slate row, sport, optional
 * book price) to an EdgeRow DTO.
 *
 * One place to put the formula so /edges and the future /today inline
 * calculator agree to the last decimal:
 *   1. Model probability — sport-specific calibration curve in MoneylineMath.
 *   2. Implied book probability — american → implied via MoneylineMath.
 *   3. Edge — model probability − implied probability, in percentage points
 *            (e.g. 22.0% − 16.6% = +5.4pp).
 *   4. Fair American odds — probabilityToAmericanOdds(model probability).
 *   5. Quarter-Kelly stake — fractional Kelly at 1/4 strength, capped at
 *            5% of bankroll. Standard conservative display since full-Kelly
 *            over-bets on a noisy model.
 *
 * The sport dispatch is the ONLY sport-aware branch — adding a 5th sport
 * means adding one `case` to {@see modelProbabilityFor()}. Everything else
 * is sport-agnostic math.
 *
 * No HTTP, no DB, no cache — safe to call from a Livewire render loop.
 */
final class EdgeComputationService
{
    /**
     * Market label the Blade renders in the "Market" column. Kept here so
     * the service owns the sport ↔ market mapping; adding a prop market
     * means adding one line.
     */
    private const MARKET_LABEL = [
        'MLB' => 'Anytime HR',
        'NFL' => 'Anytime TD',
        'NHL' => 'Anytime Goal',
        'NBA' => 'First Basket',
    ];

    /** Kelly fraction — 1/4 strength (quarter-Kelly). See class docblock. */
    private const KELLY_FRACTION = 0.25;

    /** Hard cap on the displayed Kelly stake, as a percentage of bankroll. */
    private const KELLY_CAP_PERCENT = 5.0;

    /**
     * Build an EdgeRow for one pick on today's slate.
     *
     * @param  string                $sport        One of MLB / NFL / NHL / NBA (case-insensitive).
     * @param  array<string, mixed>  $pick         A player row from a TodaySlate* service.
     * @param  array{book: string, american_odds: int}|null  $bookPrice  Best book
     *     price for this player's market, or null when no price has been
     *     resolved. Null → the row still renders, dimmed, with Edge / Kelly as "—".
     */
    public function compute(string $sport, array $pick, ?array $bookPrice = null): EdgeRow
    {
        $sportKey = strtoupper(trim($sport));
        $market = self::MARKET_LABEL[$sportKey] ?? 'Prop';

        $score = $this->scoreFor($sportKey, $pick);
        $tier  = $this->tierFor($sportKey, $pick);

        // Model probability from the sport-specific calibration curve.
        $modelProb = $this->modelProbabilityFor($sportKey, $score);
        $modelAmerican = MoneylineMath::probabilityToAmericanOdds($modelProb);

        // Book side — null-safe. A malformed bookPrice (missing american_odds
        // or an unparseable value) collapses to the "no line" path rather
        // than crashing the whole slate render.
        $bookName   = null;
        $bookOdds   = null;
        $bookImpl   = null;
        $edgePp     = null;
        $kelly      = null;

        if ($bookPrice !== null) {
            $bookName = isset($bookPrice['book']) && $bookPrice['book'] !== ''
                ? (string) $bookPrice['book']
                : null;
            $rawOdds = $bookPrice['american_odds'] ?? null;
            if ($rawOdds !== null) {
                $parsedOdds = $this->parseAmericanOdds($rawOdds);
                if ($parsedOdds !== null) {
                    $impliedProb = MoneylineMath::impliedFromAmericanOdds($parsedOdds);
                    if ($impliedProb !== null) {
                        $bookOdds = $parsedOdds;
                        $bookImpl = $impliedProb;
                        $edgePp   = round(($modelProb - $impliedProb) * 100.0, 2);
                        $kelly    = $this->quarterKellyPercent($modelProb, $parsedOdds);
                    }
                }
            }
        }

        return new EdgeRow(
            sport:                         $sportKey,
            player_name:                   (string) ($pick['name'] ?? ''),
            team:                          (string) ($pick['team'] ?? ''),
            position:                      $this->positionFor($pick),
            headshot:                      $this->headshotFor($sportKey, $pick),
            score:                         $score,
            tier:                          $tier,
            market:                        $market,
            model_probability:             $modelProb,
            model_american_odds:           $modelAmerican,
            best_book_name:                $bookName,
            best_book_american_odds:       $bookOdds,
            best_book_implied_probability: $bookImpl,
            edge_percentage_points:        $edgePp,
            kelly_stake_percent:           $kelly,
            pick_payload:                  $pick,
        );
    }

    /**
     * Model-probability calibration dispatch. Each sport's own curve lives
     * in MoneylineMath; this is the one place /edges knows the mapping.
     */
    private function modelProbabilityFor(string $sport, int $score): float
    {
        return match ($sport) {
            'MLB' => MoneylineMath::mlbHrProbability($score),
            'NFL' => MoneylineMath::nflTdProbability($score),
            'NHL' => MoneylineMath::nhlGoalProbability($score),
            'NBA' => MoneylineMath::nbaFirstBasketProbability($score),
            default => 0.0,
        };
    }

    /**
     * Pull the sport-specific composite score (0-100) from the slate row.
     * Returns 0 when the score isn't present — a 0-score pick produces a
     * floor probability and a sensible (negative) edge against any real
     * book line, which is the honest display.
     *
     * @param  array<string, mixed>  $pick
     */
    private function scoreFor(string $sport, array $pick): int
    {
        $key = match ($sport) {
            'MLB' => 'hrScore',
            'NFL' => 'tdScore',
            'NHL' => 'goalScore',
            'NBA' => 'nbaScore',
            default => null,
        };
        if ($key === null) {
            return 0;
        }
        $sub = is_array($pick[$key] ?? null) ? $pick[$key] : [];
        return (int) ($sub['score'] ?? 0);
    }

    /**
     * Pull the tier label (elite / target / watch / avoid) from the
     * sport-specific score payload. Defaults to 'avoid' when the row
     * carries no tier field.
     *
     * @param  array<string, mixed>  $pick
     */
    private function tierFor(string $sport, array $pick): string
    {
        $key = match ($sport) {
            'MLB' => 'hrScore',
            'NFL' => 'tdScore',
            'NHL' => 'goalScore',
            'NBA' => 'nbaScore',
            default => null,
        };
        if ($key === null) {
            return 'avoid';
        }
        $sub = is_array($pick[$key] ?? null) ? $pick[$key] : [];
        $tier = $sub['tier'] ?? null;
        return is_string($tier) && $tier !== '' ? $tier : 'avoid';
    }

    /**
     * The MLB slate doesn't carry `headshot` directly on the player row;
     * the NFL slate doesn't carry one at all. We synthesize MLB's CDN URL
     * from mlb_id so the Edge Board rows still show a face, and let NFL
     * fall through to null (the view renders an initial-avatar fallback).
     * NBA and NHL both already pass `headshot` on the row.
     *
     * @param  array<string, mixed>  $pick
     */
    private function headshotFor(string $sport, array $pick): ?string
    {
        $explicit = $pick['headshot'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            return $explicit;
        }
        if ($sport === 'MLB') {
            $mlbId = $pick['mlb_id'] ?? null;
            if (is_numeric($mlbId) && (int) $mlbId > 0) {
                return MlbAssets::headshot((int) $mlbId);
            }
        }
        return null;
    }

    /**
     * @param  array<string, mixed>  $pick
     */
    private function positionFor(array $pick): ?string
    {
        $pos = $pick['position'] ?? null;
        if (! is_string($pos) || $pos === '') {
            return null;
        }
        return strtoupper($pos);
    }

    /**
     * Quarter-Kelly stake as a percentage of bankroll. Returns null when the
     * math breaks down — negative edge, non-finite decimal odds, divide-by-zero.
     * The caller treats null the same as "no line" (dim the Kelly cell).
     *
     * Kelly for a positive-edge bet:  (p * d - 1) / (d - 1)
     * where p = model probability, d = decimal odds (b + 1). We bet-size at
     * 1/4 of that fraction and cap the display at 5% so even a huge edge on
     * a long-shot market never flashes "bet 40% of bankroll".
     */
    private function quarterKellyPercent(float $modelProb, int $americanOdds): ?float
    {
        $multiplier = MoneylineMath::americanOddsToMultiplier($americanOdds);
        if ($multiplier === null || $multiplier <= 0.0) {
            return null;
        }
        // Decimal odds = profit multiplier + stake (1.0).
        $decimal = $multiplier + 1.0;
        if ($decimal <= 1.0) {
            return null;
        }
        $kellyFraction = ($modelProb * $decimal - 1.0) / ($decimal - 1.0);
        if ($kellyFraction <= 0.0) {
            return null;
        }
        $percent = $kellyFraction * self::KELLY_FRACTION * 100.0;
        $capped  = min(self::KELLY_CAP_PERCENT, $percent);
        return round($capped, 2);
    }

    /**
     * Accept +240 / -165 / 240 / "+240" / "-165"; reject the rest. Mirrors
     * MoneylineMath's input tolerance so the Blade can hand through whatever
     * shape an odds feed happens to use.
     */
    private function parseAmericanOdds(int|string $odds): ?int
    {
        $raw = is_int($odds) ? (string) $odds : trim($odds);
        if ($raw === '' || ! preg_match('/^[+-]?\d+$/', $raw)) {
            return null;
        }
        $n = (int) $raw;
        return $n === 0 ? null : $n;
    }
}
