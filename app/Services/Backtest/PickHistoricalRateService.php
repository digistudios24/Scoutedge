<?php

declare(strict_types=1);

namespace App\Services\Backtest;

use App\Models\SlateSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PickHistoricalRateService — "pick this one apart against its own
 * history".
 *
 * For a single pick on today's slate, bucket it by (sport, tier,
 * rank-slot) and surface the empirical hit rate for every historical
 * SlateSnapshot that matched the same profile in the last N days.
 * Reused by every pick card on /today so Daniel sees "picks like this
 * went 48% over the last 60 days" without leaving the slate for
 * Backtest.
 *
 * READ-ONLY. Never writes to slate_snapshots.
 *
 * Guardrails:
 *   · Only graded rows count — `hit IS NOT NULL`. Pending or expired
 *     picks are excluded from both numerator and denominator.
 *   · Below MIN_SAMPLES = 10 the service returns null (silent omission
 *     on the card). A three-sample filter is noise, not signal.
 *   · Picks outside the top-8 pool (rank > 8) can't match a snapshot —
 *     slate_snapshots only ever stores the top 8 per sport per day —
 *     so they return null.
 *   · Each (sport, tier, rank-bucket, days) combination is memoized for
 *     5 minutes so an eight-pick slate pays at most ~24 cache lookups
 *     once warm (4 sports × 4 tiers × 3 rank buckets, bounded).
 *   · Fail-soft: a query error logs + returns null so a bad lookup
 *     never breaks the card render.
 */
final class PickHistoricalRateService
{
    /** Below this count the computed rate is unreliable. */
    public const int MIN_SAMPLES = 10;

    /** Cache TTL so repeat lookups across a slate render are free. */
    private const int CACHE_SECONDS = 300;

    /** Sports that have snapshot history to compare against. */
    private const SPORTS = ['mlb', 'nfl', 'nhl', 'nba'];

    /**
     * Hit rate on all graded SlateSnapshots whose (sport, tier,
     * rank-bucket) match this pick's profile over the last `$days`.
     *
     * @return array{rate: float, hits: int, samples: int}|null
     *         null when samples < MIN_SAMPLES, when the bucket is
     *         undefined (rank > 8), or when the lookup fails.
     */
    public function rateFor(string $sport, string $tier, int $rank, int $days = 60): ?array
    {
        $sport = strtolower($sport);
        $tier  = strtolower($tier);

        if (! in_array($sport, self::SPORTS, true)) {
            return null;
        }
        if ($tier === '') {
            return null;
        }

        $bucket = $this->rankBucket($rank);
        if ($bucket === null) {
            return null;
        }

        $cacheKey = $this->cacheKey($sport, $tier, $bucket, $days);

        try {
            return Cache::remember(
                $cacheKey,
                now()->addSeconds(self::CACHE_SECONDS),
                fn () => $this->compute($sport, $tier, $bucket, $days),
            );
        } catch (Throwable $e) {
            Log::warning('PickHistoricalRateService::rateFor fail-soft', [
                'ex'  => $e::class,
                'msg' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * @return array{rate: float, hits: int, samples: int}|null
     */
    private function compute(string $sport, string $tier, string $bucket, int $days): ?array
    {
        [$minRank, $maxRank] = $this->bucketBounds($bucket);

        $from = CarbonImmutable::now(config('app.timezone'))
            ->subDays($days)
            ->toDateString();

        $rows = SlateSnapshot::query()
            ->whereNotNull('hit')
            ->where('date', '>=', $from)
            ->where('sport', $sport)
            ->whereBetween('rank', [$minRank, $maxRank])
            // Case-insensitive tier compare — the snapshot writer passes
            // the lowercase enum through unchanged, but filtering in SQL
            // keeps us honest against any future casing drift.
            ->whereRaw('LOWER(COALESCE(tier, \'\')) = ?', [$tier])
            ->get(['hit']);

        $samples = $rows->count();
        if ($samples < self::MIN_SAMPLES) {
            return null;
        }

        $hits = $rows->where('hit', true)->count();

        return [
            'rate'    => $hits / $samples,
            'hits'    => $hits,
            'samples' => $samples,
        ];
    }

    /**
     * Walk `$slate` once, rank every scored pick by score DESC (same
     * rule the nightly snapshot command uses), dedupe by player id,
     * and stamp `historical_rate` onto the first 8 ranked picks whose
     * tier + rank-bucket produce ≥ MIN_SAMPLES in the last 60 days.
     *
     * Picks beyond rank 8, or picks whose profile is below the sample
     * floor, silently skip — the pick card's @if guard just omits the
     * badge.
     *
     * Fail-soft wrapper around all per-pick lookups so a database
     * hiccup never breaks the slate render.
     *
     * @param  array<int, array<string, mixed>>  $slate  mutated in place
     * @param  'mlb'|'nfl'|'nhl'|'nba'           $sport
     */
    public function attachToSlate(array &$slate, string $sport): void
    {
        try {
            $sport = strtolower($sport);
            if (! in_array($sport, self::SPORTS, true)) {
                return;
            }

            $scoreKey = match ($sport) {
                'nfl'   => 'tdScore',
                'nhl'   => 'goalScore',
                'nba'   => 'nbaScore',
                default => 'hrScore',
            };

            // Flatten every scored pick (gi, pi, score). Picks without a
            // numeric score can't be ranked and get no badge.
            $flat = [];
            foreach ($slate as $gi => $game) {
                $players = is_array($game['players'] ?? null) ? $game['players'] : [];
                foreach ($players as $pi => $p) {
                    if (! is_array($p)) {
                        continue;
                    }
                    $s = $p[$scoreKey]['score'] ?? null;
                    if (! is_numeric($s)) {
                        continue;
                    }
                    $flat[] = [
                        'gi'    => $gi,
                        'pi'    => $pi,
                        'score' => (int) $s,
                        'row'   => $p,
                    ];
                }
            }
            if ($flat === []) {
                return;
            }

            // Sort DESC by score. Ties fall through in input order — the
            // slate-wide rank is a signal, not a tiebreaker.
            usort($flat, fn ($a, $b) => $b['score'] <=> $a['score']);

            // Dedupe by player id — a doubleheader (MLB) or an
            // ESPN-feed duplicate would otherwise land one hitter on two
            // separate rank slots. Mirrors SnapshotSlateCommand so the
            // rank we show today matches the rank written tomorrow.
            $idKeys = ['mlb_id', 'espn_id', 'nhl_id', 'nba_id'];
            $seen = [];
            $ranked = [];
            foreach ($flat as $r) {
                $id = 0;
                foreach ($idKeys as $k) {
                    if (isset($r['row'][$k]) && is_numeric($r['row'][$k])) {
                        $id = (int) $r['row'][$k];
                        break;
                    }
                }
                if ($id > 0) {
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                }
                $ranked[] = $r;
            }

            foreach ($ranked as $i => $r) {
                $rank = $i + 1;
                if ($rank > 8) {
                    break; // Outside the snapshot pool — no comparison exists.
                }
                $tier = $slate[$r['gi']]['players'][$r['pi']][$scoreKey]['tier'] ?? null;
                if (! is_string($tier) || $tier === '') {
                    continue;
                }
                $rate = $this->rateFor($sport, $tier, $rank);
                if ($rate !== null) {
                    $slate[$r['gi']]['players'][$r['pi']]['historical_rate'] = $rate;
                }
            }
        } catch (Throwable $e) {
            Log::warning('PickHistoricalRateService::attachToSlate fail-soft', [
                'ex'    => $e::class,
                'sport' => $sport,
                'msg'   => $e->getMessage(),
            ]);
        }
    }

    private function rankBucket(int $rank): ?string
    {
        if ($rank === 1) {
            return '#1';
        }
        if ($rank === 2 || $rank === 3) {
            return '#2-3';
        }
        if ($rank >= 4 && $rank <= 8) {
            return '#4-8';
        }
        return null;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function bucketBounds(string $bucket): array
    {
        return match ($bucket) {
            '#1'    => [1, 1],
            '#2-3'  => [2, 3],
            '#4-8'  => [4, 8],
            default => [0, 0],
        };
    }

    private function cacheKey(string $sport, string $tier, string $bucket, int $days): string
    {
        return 'v1:backtest.pick_hist.'
            .$sport.'.'.$tier.'.'
            // Replace the "#" so cache stores never need to escape it.
            .ltrim($bucket, '#').'.'.$days;
    }
}
