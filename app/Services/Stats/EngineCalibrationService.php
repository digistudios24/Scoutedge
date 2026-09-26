<?php

declare(strict_types=1);

namespace App\Services\Stats;

use App\Models\SlateSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * EngineCalibrationService — measures how well the /today scoring engine
 * predicts real results by grouping graded slate_snapshots and computing
 * hit rate per bucket.
 *
 * Reads only slate_snapshots (independent of the user's own logged
 * Flags). The user's PersonalStats measures the human bettor; this
 * service measures the MACHINE's predictions. Kept separate so a hot
 * betting streak doesn't flatter a broken formula or vice versa.
 *
 * Every method returns rates as fractions in [0.0, 1.0] with `sample`
 * counts alongside, so the UI can hide buckets with sub-N samples
 * (default 5) that would just be noise.
 *
 * Bucket definitions:
 *   · Tier — hrScore/tdScore tier stamped by HrScoreService/TdScoreService.
 *   · Vegas heat — VegasImplied::heatTier() bucket (hot / warm / cool).
 *   · Rank — podium position 1..8. Grouped 1 / 2-3 / 4-8 for display.
 *
 * Every read is a single indexed SELECT filtered by (sport, date range,
 * graded_at not null), so even a 90-day window is one round-trip.
 */
final class EngineCalibrationService
{
    /** Minimum sample size before a bucket's rate is trustworthy. */
    public const int MIN_SAMPLE = 5;

    /**
     * @return Collection<int, SlateSnapshot>
     */
    private function gradedRows(string $sport, int $days): Collection
    {
        $to   = CarbonImmutable::now(config('app.timezone'))->toDateString();
        $from = CarbonImmutable::now(config('app.timezone'))->subDays($days)->toDateString();

        return SlateSnapshot::query()
            ->where('sport', $sport)
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('hit')
            ->get(['rank', 'tier', 'medal', 'team_implied', 'hit']);
    }

    /**
     * Headline strike rate for the whole engine, across all graded picks
     * on the given sport in the window.
     *
     * @return array{rate: ?float, sample: int, hits: int}
     */
    public function overall(string $sport, int $days): array
    {
        $rows = $this->gradedRows($sport, $days);
        $n = $rows->count();
        if ($n === 0) {
            return ['rate' => null, 'sample' => 0, 'hits' => 0];
        }
        $hits = $rows->where('hit', true)->count();
        return ['rate' => $hits / $n, 'sample' => $n, 'hits' => $hits];
    }

    /**
     * Hit rate per tier (elite / target / watch / avoid). Empty tiers
     * show sample = 0 so the UI can render every row with a
     * placeholder instead of hiding the tier — the reader wants to
     * SEE that "avoid" has zero data yet, not just that it's missing.
     *
     * @return array<string, array{rate: ?float, sample: int, hits: int}>
     */
    public function byTier(string $sport, int $days): array
    {
        $rows = $this->gradedRows($sport, $days);
        $groups = ['elite' => [], 'target' => [], 'watch' => [], 'avoid' => []];
        foreach ($rows as $r) {
            $t = strtolower((string) ($r->tier ?? ''));
            if (! isset($groups[$t])) {
                continue;
            }
            $groups[$t][] = $r->hit;
        }
        return $this->summarize($groups);
    }

    /**
     * Hit rate per Vegas heat bucket. We derive the bucket from
     * team_implied at read time using the same thresholds VegasImplied
     * uses on the card, so the calibration table matches what the user
     * saw on /today. Rows with null implied roll into 'unknown'.
     *
     * @return array<string, array{rate: ?float, sample: int, hits: int}>
     */
    public function byVegasHeat(string $sport, int $days): array
    {
        $rows = $this->gradedRows($sport, $days);
        $hot  = $sport === 'nfl' ? 27.5 : 5.5;
        $warm = $sport === 'nfl' ? 22.0 : 4.5;
        $groups = ['hot' => [], 'warm' => [], 'cool' => [], 'unknown' => []];
        foreach ($rows as $r) {
            $imp = $r->team_implied;
            if ($imp === null) {
                $bucket = 'unknown';
            } elseif ($imp >= $hot) {
                $bucket = 'hot';
            } elseif ($imp >= $warm) {
                $bucket = 'warm';
            } else {
                $bucket = 'cool';
            }
            $groups[$bucket][] = $r->hit;
        }
        return $this->summarize($groups);
    }

    /**
     * Hit rate by podium rank, grouped so we get meaningful sample
     * sizes even on a fresh install:
     *   · '1'   — the top pick
     *   · '2-3' — the rest of the medal-eligible zone
     *   · '4-8' — the featured tail
     *
     * @return array<string, array{rate: ?float, sample: int, hits: int}>
     */
    public function byRank(string $sport, int $days): array
    {
        $rows = $this->gradedRows($sport, $days);
        $groups = ['1' => [], '2-3' => [], '4-8' => []];
        foreach ($rows as $r) {
            $rank = (int) $r->rank;
            if ($rank === 1) {
                $groups['1'][] = $r->hit;
            } elseif ($rank >= 2 && $rank <= 3) {
                $groups['2-3'][] = $r->hit;
            } elseif ($rank >= 4 && $rank <= 8) {
                $groups['4-8'][] = $r->hit;
            }
        }
        return $this->summarize($groups);
    }

    /**
     * @param  array<string, array<int, bool>>  $groups
     * @return array<string, array{rate: ?float, sample: int, hits: int}>
     */
    private function summarize(array $groups): array
    {
        $out = [];
        foreach ($groups as $key => $hits) {
            $n = count($hits);
            if ($n === 0) {
                $out[$key] = ['rate' => null, 'sample' => 0, 'hits' => 0];
                continue;
            }
            $h = count(array_filter($hits));
            $out[$key] = ['rate' => $h / $n, 'sample' => $n, 'hits' => $h];
        }
        return $out;
    }
}
