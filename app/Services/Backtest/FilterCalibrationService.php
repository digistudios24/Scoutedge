<?php

declare(strict_types=1);

namespace App\Services\Backtest;

use App\Models\SlateSnapshot;
use App\Support\MoneylineMath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * FilterCalibrationService — "which combinations of model attributes
 * historically produced winners?"
 *
 * Reads slate_snapshots (the nightly top-8-per-sport archive, graded the
 * following morning by slate:grade), applies the user's filter chip
 * state, and returns an empirical hit rate on that exact filter plus a
 * fair-odds derivation and a few breakdown slices for the UI.
 *
 * Guardrails:
 *   · Only graded rows count — `hit` is strictly NOT NULL. Pending or
 *     expired picks are excluded from BOTH numerator and denominator so
 *     "48.2%" means "48.2% of graded picks matching the filter hit",
 *     not "48.2% of ALL picks the engine shortlisted".
 *   · Below the minimum sample threshold (MIN_SAMPLES = 10) the hit
 *     rate is suppressed and the UI shows the empty state — anything
 *     thinner than 10 picks is just noise.
 *   · Fail-soft: a query error logs + returns the zeroed shape so the
 *     page never 500s on a bad filter.
 *
 * READ-ONLY. Never writes to slate_snapshots.
 */
final class FilterCalibrationService
{
    /** Below this count the computed rate is unreliable. */
    public const int MIN_SAMPLES = 10;

    /** Cache TTL for a calibration result so chip clicks feel instant. */
    private const int CACHE_SECONDS = 300;

    /**
     * Typical anytime-market book prices for the "beats market"
     * heuristic. These are approximations drawn from the public market
     * — we don't have a per-pick odds feed, so the comparison is
     * labeled "assumes avg book price for market" in the UI.
     */
    private const AVG_MARKET_AMERICAN = [
        'mlb' => 400,   // Anytime HR ≈ +400
        'nfl' => 250,   // Anytime TD ≈ +250
        'nhl' => 240,   // Anytime goal ≈ +240
        'nba' => 400,   // First basket ≈ +400
    ];

    /**
     * Compute the hit rate on the filter + its breakdowns.
     *
     * @param array{
     *   tier?: string,
     *   min_score?: int,
     *   rank?: string,
     *   min_team_implied?: float,
     *   medal?: string,
     *   position?: ?string,
     * } $filters
     *
     * @return array{
     *   samples: int,
     *   hits: int,
     *   hit_rate: ?float,
     *   implied_fair_odds: ?string,
     *   avg_book_odds: ?string,
     *   beats_market: ?bool,
     *   breakdown_by_tier: array<string, array{samples:int, hits:int, hit_rate:?float}>,
     *   breakdown_by_sport: array<string, array{samples:int, hits:int, hit_rate:?float}>,
     *   breakdown_by_rank: array<string, array{samples:int, hits:int, hit_rate:?float}>,
     *   breakdown_by_team_implied: array<string, array{samples:int, hits:int, hit_rate:?float}>,
     *   trend_inner: ?array{samples:int, hits:int, hit_rate:?float},
     * }
     */
    public function calibrate(array $filters, int $days, ?string $sport = null): array
    {
        $cacheKey = $this->cacheKey($filters, $days, $sport);

        try {
            return Cache::remember(
                $cacheKey,
                now()->addSeconds(self::CACHE_SECONDS),
                fn () => $this->compute($filters, $days, $sport),
            );
        } catch (Throwable $e) {
            Log::warning('FilterCalibrationService::calibrate fail-soft', [
                'ex'  => $e::class,
                'msg' => $e->getMessage(),
            ]);
            return $this->emptyResult();
        }
    }

    /**
     * The real worker. Pulls the matching rows, applies the filter in
     * PHP (so JSON fields + null-tolerant comparisons are simple), then
     * folds the booleans into counts and breakdowns.
     */
    private function compute(array $filters, int $days, ?string $sport): array
    {
        $rows = $this->fetchRows($days, $sport);
        $rows = $this->applyFilters($rows, $filters, $sport !== null);

        $samples = $rows->count();
        if ($samples === 0) {
            return $this->emptyResult();
        }

        $hits = $rows->where('hit', true)->count();
        $rate = $samples >= self::MIN_SAMPLES ? $hits / $samples : null;

        $fairOdds = $rate !== null ? MoneylineMath::probabilityToAmericanOdds($rate) : null;
        [$avgBook, $beatsMarket] = $this->marketComparison($rate, $sport);

        // Inner trend window — the 30-day window inside a 60+-day filter
        // so the breakdown table can show a direction arrow.
        $trendInner = null;
        if ($days >= 60 && $rate !== null) {
            $innerRows = $this->applyFilters(
                $this->fetchRows(30, $sport),
                $filters,
                $sport !== null,
            );
            $innerN = $innerRows->count();
            if ($innerN > 0) {
                $innerHits = $innerRows->where('hit', true)->count();
                $trendInner = [
                    'samples'  => $innerN,
                    'hits'     => $innerHits,
                    'hit_rate' => $innerN >= self::MIN_SAMPLES ? $innerHits / $innerN : null,
                ];
            }
        }

        return [
            'samples'                 => $samples,
            'hits'                    => $hits,
            'hit_rate'                => $rate,
            'implied_fair_odds'       => $fairOdds,
            'avg_book_odds'           => $avgBook,
            'beats_market'            => $beatsMarket,
            'breakdown_by_tier'       => $this->breakdownBy($rows, fn ($r) => strtolower((string) ($r->tier ?? 'unknown')),
                                                            ['elite','target','watch','avoid']),
            'breakdown_by_sport'      => $this->breakdownBy($rows, fn ($r) => strtolower((string) $r->sport),
                                                            ['mlb','nfl','nhl','nba']),
            'breakdown_by_rank'       => $this->breakdownBy($rows, fn ($r) => $this->rankBucket((int) $r->rank),
                                                            ['#1','#2-3','#4-8']),
            'breakdown_by_team_implied' => $this->breakdownBy($rows,
                                                              fn ($r) => $this->impliedBucket($r->team_implied, strtolower((string) $r->sport)),
                                                              ['hot','warm','cool','unknown']),
            'trend_inner' => $trendInner,
        ];
    }

    /**
     * @return Collection<int, SlateSnapshot>
     */
    private function fetchRows(int $days, ?string $sport): Collection
    {
        $from = CarbonImmutable::now(config('app.timezone'))
            ->subDays($days)
            ->toDateString();

        $q = SlateSnapshot::query()
            ->whereNotNull('hit')
            ->where('date', '>=', $from);

        if ($sport !== null) {
            $q->where('sport', strtolower($sport));
        }

        return $q->get(['sport', 'rank', 'score', 'tier', 'medal', 'team_implied', 'position', 'hit', 'extra_json']);
    }

    /**
     * Apply the filter chip state in PHP. Doing it in-memory keeps the
     * null-tolerant logic + the JSON-column fallback trivial — the
     * dataset is small (max ≈ 180 days × 4 sports × 8 picks = 5,760
     * rows) so a WHERE push-down would barely move the needle.
     *
     * @param Collection<int, SlateSnapshot> $rows
     * @return Collection<int, SlateSnapshot>
     */
    private function applyFilters(Collection $rows, array $filters, bool $singleSport): Collection
    {
        $tier = (string) ($filters['tier'] ?? 'all');
        $minScore = (int) ($filters['min_score'] ?? 0);
        $rank = (string) ($filters['rank'] ?? 'top8');
        $minImplied = (float) ($filters['min_team_implied'] ?? 0.0);
        $medal = (string) ($filters['medal'] ?? 'any');
        $position = $singleSport ? ($filters['position'] ?? null) : null;
        if ($position === '' || $position === 'all') {
            $position = null;
        }

        return $rows->filter(function (SlateSnapshot $r) use ($tier, $minScore, $rank, $minImplied, $medal, $position): bool {
            // Tier
            $t = strtolower((string) ($r->tier ?? ''));
            if ($tier === 'elite' && $t !== 'elite') {
                return false;
            }
            if ($tier === 'elite_target' && ! in_array($t, ['elite', 'target'], true)) {
                return false;
            }
            if ($tier === 'watch_plus' && ! in_array($t, ['elite', 'target', 'watch'], true)) {
                return false;
            }

            // Min score — null scores drop out when the chip is above 0.
            if ($minScore > 0) {
                if ($r->score === null || (int) $r->score < $minScore) {
                    return false;
                }
            }

            // Rank slot
            $rk = (int) $r->rank;
            if ($rank === 'top1' && $rk !== 1) {
                return false;
            }
            if ($rank === 'top3' && $rk > 3) {
                return false;
            }
            // 'top8' = any rank 1..8 — nothing to do.

            // Team-implied floor — null-tolerant: a row with no implied
            // only survives when the floor is 0.
            if ($minImplied > 0) {
                $imp = $r->team_implied;
                if ($imp === null || (float) $imp < $minImplied) {
                    return false;
                }
            }

            // Medal
            $m = strtolower((string) ($r->medal ?? ''));
            if ($medal === 'gold' && $m !== 'gold') {
                return false;
            }
            if ($medal === 'any_medal' && $m === '') {
                return false;
            }

            // Position — only applied when a single sport is selected.
            if ($position !== null) {
                $pos = (string) ($r->position ?? '');
                if ($pos === '') {
                    // Fall back to extra_json position when the column is empty.
                    $extra = $r->extra_json;
                    if (is_object($extra)) {
                        /** @phpstan-ignore-next-line - AsArrayObject toArray helper */
                        $extraArr = method_exists($extra, 'getArrayCopy') ? $extra->getArrayCopy() : [];
                        $pos = (string) ($extraArr['position'] ?? '');
                    } elseif (is_array($extra)) {
                        $pos = (string) ($extra['position'] ?? '');
                    }
                }
                if (strcasecmp($pos, (string) $position) !== 0) {
                    return false;
                }
            }

            return true;
        })->values();
    }

    /**
     * @param Collection<int, SlateSnapshot> $rows
     * @param callable(SlateSnapshot): string $keyFn
     * @param array<int, string> $order Bucket order (missing buckets emit zero rows).
     * @return array<string, array{samples:int, hits:int, hit_rate:?float}>
     */
    private function breakdownBy(Collection $rows, callable $keyFn, array $order): array
    {
        $buckets = [];
        foreach ($order as $k) {
            $buckets[$k] = ['samples' => 0, 'hits' => 0, 'hit_rate' => null];
        }
        foreach ($rows as $r) {
            $k = $keyFn($r);
            if (! isset($buckets[$k])) {
                $buckets[$k] = ['samples' => 0, 'hits' => 0, 'hit_rate' => null];
            }
            $buckets[$k]['samples']++;
            if ((bool) $r->hit) {
                $buckets[$k]['hits']++;
            }
        }
        foreach ($buckets as $k => $b) {
            if ($b['samples'] > 0) {
                $buckets[$k]['hit_rate'] = $b['hits'] / $b['samples'];
            }
        }
        return $buckets;
    }

    private function rankBucket(int $rank): string
    {
        if ($rank === 1) {
            return '#1';
        }
        if ($rank <= 3) {
            return '#2-3';
        }
        return '#4-8';
    }

    /**
     * Mirrors EngineCalibrationService::byVegasHeat so the drill-down
     * reads the same way as the /stats calibration table.
     */
    private function impliedBucket(?float $imp, string $sport): string
    {
        if ($imp === null) {
            return 'unknown';
        }
        $hot  = $sport === 'nfl' ? 27.5 : 5.5;
        $warm = $sport === 'nfl' ? 22.0 : 4.5;
        if ($imp >= $hot) {
            return 'hot';
        }
        if ($imp >= $warm) {
            return 'warm';
        }
        return 'cool';
    }

    /**
     * Compare the empirical hit rate to a plausible average book price
     * for the market. Returns the formatted avg book line and a boolean
     * "beats market" when the model's implied line is longer than the
     * book's (i.e. the model estimate yields positive EV at the typical
     * book price).
     *
     * HONESTY NOTE: we do not have per-pick book odds — these averages
     * are rough market-level anchors. The UI labels this clearly as an
     * approximation.
     *
     * @return array{0: ?string, 1: ?bool}
     */
    private function marketComparison(?float $rate, ?string $sport): array
    {
        if ($rate === null) {
            return [null, null];
        }

        if ($sport !== null && isset(self::AVG_MARKET_AMERICAN[strtolower($sport)])) {
            $american = self::AVG_MARKET_AMERICAN[strtolower($sport)];
        } else {
            // Cross-sport: a rough blended average of the four markets.
            $american = (int) round(array_sum(self::AVG_MARKET_AMERICAN) / count(self::AVG_MARKET_AMERICAN));
        }

        $bookImpl = MoneylineMath::impliedFromAmericanOdds($american);
        if ($bookImpl === null) {
            return [null, null];
        }

        $sign = $american > 0 ? '+' : '';
        return [$sign.$american, $rate > $bookImpl];
    }

    /**
     * @return array{
     *   samples:int, hits:int, hit_rate:?float, implied_fair_odds:?string,
     *   avg_book_odds:?string, beats_market:?bool,
     *   breakdown_by_tier:array<string, array{samples:int, hits:int, hit_rate:?float}>,
     *   breakdown_by_sport:array<string, array{samples:int, hits:int, hit_rate:?float}>,
     *   breakdown_by_rank:array<string, array{samples:int, hits:int, hit_rate:?float}>,
     *   breakdown_by_team_implied:array<string, array{samples:int, hits:int, hit_rate:?float}>,
     *   trend_inner:null,
     * }
     */
    private function emptyResult(): array
    {
        $tiers = ['elite' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                  'target' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                  'watch'  => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                  'avoid'  => ['samples' => 0, 'hits' => 0, 'hit_rate' => null]];
        $sports = ['mlb' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                   'nfl' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                   'nhl' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                   'nba' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null]];
        $ranks = ['#1' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                  '#2-3' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                  '#4-8' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null]];
        $imp = ['hot' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                'warm' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                'cool' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null],
                'unknown' => ['samples' => 0, 'hits' => 0, 'hit_rate' => null]];

        return [
            'samples'                   => 0,
            'hits'                      => 0,
            'hit_rate'                  => null,
            'implied_fair_odds'         => null,
            'avg_book_odds'             => null,
            'beats_market'              => null,
            'breakdown_by_tier'         => $tiers,
            'breakdown_by_sport'        => $sports,
            'breakdown_by_rank'         => $ranks,
            'breakdown_by_team_implied' => $imp,
            'trend_inner'               => null,
        ];
    }

    private function cacheKey(array $filters, int $days, ?string $sport): string
    {
        ksort($filters);
        return 'v1:backtest.calibrate.'.md5(json_encode([
            'filters' => $filters,
            'days'    => $days,
            'sport'   => $sport,
        ]));
    }
}
