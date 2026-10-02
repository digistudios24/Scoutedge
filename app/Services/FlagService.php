<?php

namespace App\Services;

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Enums\Verdict;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * FlagService — the write + read layer for the SSoT `flags` table.
 *
 * Design principles (binding):
 *   - ADR-003 / BR-002: NO cached stats. Every read here recomputes from
 *     `flags`. No memoization across calls. Slow queries are fixed with
 *     indexes (already in place per DB-DESIGN.md §5), never with stored
 *     aggregates.
 *   - Every method takes `User $user` first — per-request tenancy scoping,
 *     Phase-2-safe.
 *   - Queries mirror docs/database/QUERY-PATTERNS.md so the composite
 *     (user_id, verdict, …) indexes are hit.
 *   - Denominator for hit-rate is (hits + misses); expired flags never
 *     enter the ratio (SSOT §BR-002; QUERY-PATTERNS.md §5).
 *   - Every ratio method returns NULL rather than 0.0 when the denominator
 *     is zero — the UI shows "—", never a misleading fake 0% (SSOT §7).
 */
class FlagService
{
    // -----------------------------------------------------------------
    // Write layer
    // -----------------------------------------------------------------

    /**
     * Create a new flag for the given user.
     *
     * Validates the closed sets defensively (BR-003/004/007/009) — the DB
     * enforces the same via ENUM + CHECK, but a clear PHP-side exception
     * beats a raw SQL error at the boundary.
     *
     * @param  array<string, mixed>  $data
     */
    public function createFlag(User $user, array $data): Flag
    {
        $data = $this->normalizeWriteData($data);

        // Verdict fields never flow in through create — set via
        // recordVerdict() / markExpired() only. Strip defensively.
        unset($data['verdict'], $data['verdict_date'], $data['user_id']);

        return $user->flags()->create($data);
    }

    /**
     * Update an active flag (verdict IS NULL). Per SSOT BR-005 a decided
     * flag is locked — corrections go through a separate ADR'd path.
     * Recomputes window_closes_at when flagged_date or window changes.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateFlag(Flag $flag, array $data): Flag
    {
        if ($flag->verdict !== null) {
            throw new InvalidArgumentException(
                "Flag {$flag->id} is decided (verdict={$flag->verdict->value}); edits are locked."
            );
        }

        $data = $this->normalizeWriteData($data, forUpdate: true);

        // Never allow verdict or ownership to flow through edit.
        unset($data['verdict'], $data['verdict_date'], $data['user_id']);

        // Recompute window_closes_at when the inputs change.
        $flaggedDate = $data['flagged_date'] ?? $flag->flagged_date;
        $window = $data['conversion_window_days'] ?? $flag->conversion_window_days;
        if (isset($data['flagged_date']) || isset($data['conversion_window_days'])) {
            $base = $flaggedDate instanceof \DateTimeInterface
                ? Carbon::parse($flaggedDate)
                : Carbon::parse((string) $flaggedDate);
            $data['window_closes_at'] = $base->addDays((int) $window)->toDateString();
        }

        $flag->fill($data)->save();

        return $flag->refresh();
    }

    /**
     * Shared write-path normaliser: validates the closed sets (BR-003/004/
     * 007/008/009) and coerces the sport_data / factor counts / odds fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeWriteData(array $data, bool $forUpdate = false): array
    {
        $sport = $data['sport'] ?? null;
        $tier = $data['confidence_tier'] ?? null;
        $window = isset($data['conversion_window_days'])
            ? (int) $data['conversion_window_days']
            : null;
        $note = $data['observation_note'] ?? null;

        // On create every closed-set field must be present. On update, only
        // validate the ones the caller actually included.
        if ($sport !== null && ! in_array($sport, Sport::values(), true)) {
            throw new InvalidArgumentException("Invalid sport: {$sport}");
        } elseif (! $forUpdate && $sport === null) {
            throw new InvalidArgumentException('sport is required.');
        }

        if ($tier !== null && ! in_array($tier, ConfidenceTier::values(), true)) {
            throw new InvalidArgumentException("Invalid confidence tier: {$tier}");
        } elseif (! $forUpdate && $tier === null) {
            throw new InvalidArgumentException('confidence_tier is required.');
        }

        // BR-004 amended — window is {1, 2} only. 3-day rejected outright.
        if ($window !== null && ! in_array($window, [1, 2], true)) {
            throw new InvalidArgumentException('conversion_window_days must be 1 or 2 (BR-004 as amended 2026-09-11).');
        } elseif (! $forUpdate && $window === null) {
            throw new InvalidArgumentException('conversion_window_days is required.');
        }

        // BR-008 amended — observation_note is now required (empty = misuse).
        if ($note !== null && mb_strlen((string) $note) > 200) {
            throw new InvalidArgumentException('observation_note exceeds 200 characters.');
        }
        if (! $forUpdate && (! is_string($note) || trim($note) === '')) {
            throw new InvalidArgumentException('observation_note is required (BR-008 as amended 2026-09-11).');
        }

        // Odds — American odds integer, e.g. -110, +250. Reject 0 and unrealistically large.
        foreach (['odds_at_flag', 'odds_at_close'] as $col) {
            if (array_key_exists($col, $data) && $data[$col] !== null) {
                $v = (int) $data[$col];
                if ($v === 0 || abs($v) > 30000) {
                    throw new InvalidArgumentException("Invalid {$col}: must be a nonzero American-odds integer within ±30000.");
                }
                $data[$col] = $v;
            }
        }

        // Sport-specific factor snapshot — accept any shape here; the form
        // layer validates per-sport keys. Just refuse strings/objects.
        if (array_key_exists('sport_data', $data) && $data['sport_data'] !== null && ! is_array($data['sport_data'])) {
            throw new InvalidArgumentException('sport_data must be an associative array.');
        }

        // Factor counts — bounded 0..factors_total.
        if (isset($data['factors_aligned'])) {
            $data['factors_aligned'] = max(0, min(20, (int) $data['factors_aligned']));
        }
        if (isset($data['factors_total'])) {
            $data['factors_total'] = max(0, min(20, (int) $data['factors_total']));
        }

        if (! $forUpdate && empty($data['flagged_date'])) {
            $data['flagged_date'] = Carbon::today(config('app.timezone'));
        }

        return $data;
    }

    /**
     * Total canonical factor slots for a sport — used by the UI to compute
     * `factors_total` and by the pick card to render "5/5". Adjust when
     * the sport's schema changes.
     */
    public static function factorsTotalForSport(string|Sport $sport): int
    {
        $key = $sport instanceof Sport ? $sport->value : $sport;
        return match ($key) {
            'MLB' => 8,   // pitcher hand, batter hand, FB%, HR/9, bullpen, park, wind, temp
            'NBA' => 5,   // DvP, pace, rest, minutes context, starter
            'NFL' => 4,   // def rank, snap trend, blowout risk, share trend
            default => 0,
        };
    }

    /**
     * Record an owner-decided verdict (Hit or Miss).
     *
     * Refuses to overwrite an already-decided flag — verdict corrections
     * are allowed by BR-005 but must go through a dedicated correction
     * path (Phase-1 UI hasn't specced it yet; policy will gate re-writes).
     */
    public function recordVerdict(Flag $flag, string $verdict): Flag
    {
        if (! in_array($verdict, [Verdict::Hit->value, Verdict::Miss->value], true)) {
            throw new InvalidArgumentException(
                "recordVerdict accepts only 'hit' or 'miss'; got: {$verdict}"
            );
        }

        if ($flag->verdict !== null) {
            throw new InvalidArgumentException(
                "Flag {$flag->id} already has verdict '{$flag->verdict->value}'; use a correction path."
            );
        }

        // Bankroll math — compute units_result from staked amount +
        // odds at flag. Fires only when both are present so historical
        // flags without stakes don't get garbage numbers.
        $unitsResult = null;
        $staked = $flag->units_staked !== null ? (float) $flag->units_staked : null;
        if ($staked !== null && $staked > 0) {
            if ($verdict === 'hit' && $flag->odds_at_flag !== null) {
                $multiplier = \App\Support\MoneylineMath::americanOddsToMultiplier((int) $flag->odds_at_flag);
                if ($multiplier !== null) {
                    $unitsResult = round($staked * $multiplier, 2);
                }
            } elseif ($verdict === 'miss') {
                $unitsResult = -1 * round($staked, 2);
            }
        }

        $flag->forceFill([
            'verdict' => $verdict,
            'verdict_date' => Carbon::today(config('app.timezone')),
            'units_result' => $unitsResult,
        ])->save();

        return $flag->refresh();
    }

    /**
     * Mark a single flag as expired. verdict_date = window_closes_at
     * (per DB CHECK: verdict_date >= flagged_date; window_closes_at ≥ that).
     */
    public function markExpired(Flag $flag): Flag
    {
        if ($flag->verdict !== null) {
            throw new InvalidArgumentException(
                "Flag {$flag->id} is not active (verdict={$flag->verdict->value})."
            );
        }

        $flag->forceFill([
            'verdict' => Verdict::Expired->value,
            'verdict_date' => $flag->window_closes_at,
        ])->save();

        return $flag->refresh();
    }

    /**
     * Bulk-sweep all overdue active flags for one user. Called by the
     * nightly `flags:expire` command. Returns rows affected.
     *
     * Uses a single UPDATE statement so we hit
     * `flags_verdict_close_sweep_idx` (or `flags_user_verdict_close_idx`)
     * and avoid instantiating hundreds of models. Matches QUERY-PATTERNS.md
     * §11 shape.
     */
    public function sweepExpiredFor(User $user): int
    {
        $today = Carbon::today(config('app.timezone'))->toDateString();

        return Flag::query()
            ->where('user_id', $user->id)
            ->whereNull('verdict')
            ->whereDate('window_closes_at', '<', $today)
            ->update([
                'verdict' => Verdict::Expired->value,
                // Per DB CHECK verdict_date >= flagged_date; using the
                // flag's own window_closes_at would need a correlated
                // update. Today's date is always >= flagged_date for any
                // flag whose window has closed, so it satisfies the CHECK.
                'verdict_date' => $today,
                'updated_at' => Carbon::now(),
            ]);
    }

    // -----------------------------------------------------------------
    // Read / stats layer (ADR-003 — always live, never cached)
    // -----------------------------------------------------------------

    /**
     * Range boundary for the "$days" window: flagged_date >= today - $days.
     */
    private function windowStart(int $days): string
    {
        return Carbon::today(config('app.timezone'))
            ->subDays($days)
            ->toDateString();
    }

    /**
     * @return array{logged:int, decided:int, pending:int, expired:int}
     */
    public function totals(User $user, int $days = 60): array
    {
        $row = Flag::query()
            ->selectRaw("COUNT(*) AS logged")
            ->selectRaw("SUM(CASE WHEN verdict IN ('hit','miss') THEN 1 ELSE 0 END) AS decided")
            ->selectRaw("SUM(CASE WHEN verdict IS NULL THEN 1 ELSE 0 END) AS pending")
            ->selectRaw("SUM(CASE WHEN verdict = 'expired' THEN 1 ELSE 0 END) AS expired")
            ->where('user_id', $user->id)
            ->where('flagged_date', '>=', $this->windowStart($days))
            ->first();

        return [
            'logged' => (int) ($row->logged ?? 0),
            'decided' => (int) ($row->decided ?? 0),
            'pending' => (int) ($row->pending ?? 0),
            'expired' => (int) ($row->expired ?? 0),
        ];
    }

    /**
     * Hits / (hits + misses). Expired excluded from the denominator
     * (SSOT BR-002; QUERY-PATTERNS.md §5). Returns NULL if no decided
     * flags in range — never 0/0.
     */
    public function overallHitRate(User $user, int $days = 60): ?float
    {
        $row = Flag::query()
            ->selectRaw("SUM(CASE WHEN verdict = 'hit' THEN 1 ELSE 0 END) AS hits")
            ->selectRaw("SUM(CASE WHEN verdict = 'miss' THEN 1 ELSE 0 END) AS misses")
            ->where('user_id', $user->id)
            ->whereIn('verdict', Verdict::decided())
            ->where('verdict_date', '>=', $this->windowStart($days))
            ->first();

        $hits = (int) ($row->hits ?? 0);
        $misses = (int) ($row->misses ?? 0);
        $denom = $hits + $misses;

        return $denom === 0 ? null : round($hits / $denom, 4);
    }

    /**
     * @return array<string, float|null> — every Sport enum case as a key.
     *   NULL value means "no decided flags in that sport within range".
     */
    public function hitRateBySport(User $user, int $days = 60): array
    {
        return $this->groupedRate(
            $user,
            $days,
            'sport',
            Sport::values(),
        );
    }

    /**
     * @return array<string, float|null> — keys 'high', 'medium', 'watch'.
     */
    public function hitRateByConfidence(User $user, int $days = 60): array
    {
        return $this->groupedRate(
            $user,
            $days,
            'confidence_tier',
            ConfidenceTier::values(),
        );
    }

    /**
     * @return array<int, float|null> — keys 1, 2 (BR-004 restricted to
     *                                  1 and 2-day windows on 2026-09-11).
     */
    public function hitRateByWindow(User $user, int $days = 60): array
    {
        $out = $this->groupedRate(
            $user,
            $days,
            'conversion_window_days',
            ['1', '2'],
        );

        // Rekey to integer keys for consumer clarity.
        return [
            1 => $out['1'] ?? null,
            2 => $out['2'] ?? null,
        ];
    }

    /**
     * Shared groupby-hit-rate helper. Never returns 0.0 for an empty
     * bucket — returns NULL so the UI shows "—".
     *
     * @param  array<int, string>  $bucketKeys  every key that must appear
     * @return array<string, float|null>
     */
    private function groupedRate(User $user, int $days, string $column, array $bucketKeys): array
    {
        $rows = Flag::query()
            ->selectRaw("{$column} AS bucket")
            ->selectRaw("SUM(CASE WHEN verdict = 'hit' THEN 1 ELSE 0 END) AS hits")
            ->selectRaw("SUM(CASE WHEN verdict = 'miss' THEN 1 ELSE 0 END) AS misses")
            ->where('user_id', $user->id)
            ->whereIn('verdict', Verdict::decided())
            ->where('verdict_date', '>=', $this->windowStart($days))
            ->groupBy($column)
            ->get();

        $out = array_fill_keys($bucketKeys, null);

        foreach ($rows as $r) {
            $key = (string) $r->bucket;
            $hits = (int) $r->hits;
            $misses = (int) $r->misses;
            $denom = $hits + $misses;
            $out[$key] = $denom === 0 ? null : round($hits / $denom, 4);
        }

        return $out;
    }

    /**
     * Trend series — one point per day, each point is the rolling
     * $windowDays-day hit rate ending on that day.
     *
     * Implementation: pull per-day hit/miss counts once (single indexed
     * range scan, matches QUERY-PATTERNS.md §10), then window over them in
     * PHP — cheap at Phase-1 scale (≤ a few hundred rows).
     *
     * @return array<int, array{date: string, rate: float|null}>
     */
    public function trendSeries(User $user, int $days = 60, int $windowDays = 7): array
    {
        $tz = config('app.timezone');
        $today = Carbon::today($tz);
        $rangeStart = $today->copy()->subDays($days + $windowDays);

        // per-day counts across an extended window so the earliest points
        // in the returned series have $windowDays of look-back.
        $rows = Flag::query()
            ->selectRaw("verdict_date AS d")
            ->selectRaw("SUM(CASE WHEN verdict = 'hit' THEN 1 ELSE 0 END) AS hits")
            ->selectRaw("SUM(CASE WHEN verdict = 'miss' THEN 1 ELSE 0 END) AS misses")
            ->where('user_id', $user->id)
            ->whereIn('verdict', Verdict::decided())
            ->where('verdict_date', '>=', $rangeStart->toDateString())
            ->groupBy('verdict_date')
            ->get();

        // Index by YYYY-MM-DD.
        $byDay = [];
        foreach ($rows as $r) {
            $key = Carbon::parse($r->d)->toDateString();
            $byDay[$key] = ['hits' => (int) $r->hits, 'misses' => (int) $r->misses];
        }

        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $end = $today->copy()->subDays($i);
            $hits = 0;
            $misses = 0;

            for ($j = 0; $j < $windowDays; $j++) {
                $d = $end->copy()->subDays($j)->toDateString();
                if (isset($byDay[$d])) {
                    $hits += $byDay[$d]['hits'];
                    $misses += $byDay[$d]['misses'];
                }
            }

            $denom = $hits + $misses;
            $series[] = [
                'date' => $end->toDateString(),
                'rate' => $denom === 0 ? null : round($hits / $denom, 4),
            ];
        }

        return $series;
    }

    /**
     * Hit rate broken down by observation type (BR-018 amended).
     *   'eye_test_only' — observation_note filled, sport_data absent/empty
     *   'data_backed'   — sport_data present, observation_note empty (rare)
     *   'both'          — both filled (the default target for tier 3)
     *
     * NULL bucket means no decided flags of that type in range.
     *
     * @return array{eye_test_only:?float, data_backed:?float, both:?float}
     */
    public function hitRateByObservationType(User $user, int $days = 60): array
    {
        $flags = Flag::query()
            ->select(['verdict', 'observation_note', 'sport_data'])
            ->where('user_id', $user->id)
            ->whereIn('verdict', Verdict::decided())
            ->where('verdict_date', '>=', $this->windowStart($days))
            ->get();

        $buckets = [
            'eye_test_only' => ['hits' => 0, 'misses' => 0],
            'data_backed'   => ['hits' => 0, 'misses' => 0],
            'both'          => ['hits' => 0, 'misses' => 0],
        ];

        foreach ($flags as $f) {
            $hasNote = is_string($f->observation_note) && trim($f->observation_note) !== '';
            $hasData = is_array($f->sport_data) && ! empty($f->sport_data);
            $bucket = match (true) {
                $hasNote && $hasData => 'both',
                $hasNote             => 'eye_test_only',
                $hasData             => 'data_backed',
                default              => null,
            };
            if ($bucket === null) {
                continue;
            }
            $verdictVal = $f->verdict instanceof Verdict ? $f->verdict->value : $f->verdict;
            if ($verdictVal === 'hit') {
                $buckets[$bucket]['hits']++;
            } elseif ($verdictVal === 'miss') {
                $buckets[$bucket]['misses']++;
            }
        }

        return array_map(function ($b) {
            $denom = $b['hits'] + $b['misses'];
            return $denom === 0 ? null : round($b['hits'] / $denom, 4);
        }, $buckets);
    }

    /**
     * Hit rate broken down by day-lag = verdict_date − flagged_date.
     * Buckets: '0d' (same day), '1d' (next day), '2d+' (2 or more days).
     *
     * @return array{'0d':?float, '1d':?float, '2d+':?float}
     */
    public function hitRateByDayLag(User $user, int $days = 60): array
    {
        $rows = Flag::query()
            ->select(['verdict', 'flagged_date', 'verdict_date'])
            ->where('user_id', $user->id)
            ->whereIn('verdict', Verdict::decided())
            ->where('verdict_date', '>=', $this->windowStart($days))
            ->get();

        $buckets = [
            '0d'  => ['hits' => 0, 'misses' => 0],
            '1d'  => ['hits' => 0, 'misses' => 0],
            '2d+' => ['hits' => 0, 'misses' => 0],
        ];

        foreach ($rows as $r) {
            // Carbon 3's diffInDays returns a float; cast so the bucket
            // matcher below doesn't silently drop 1-day-lag rows.
            $diff = (int) Carbon::parse($r->flagged_date)->diffInDays(Carbon::parse($r->verdict_date));
            $bucket = match (true) {
                $diff <= 0 => '0d',
                $diff === 1 => '1d',
                default => '2d+',
            };
            $v = $r->verdict instanceof Verdict ? $r->verdict->value : $r->verdict;
            if ($v === 'hit') {
                $buckets[$bucket]['hits']++;
            } elseif ($v === 'miss') {
                $buckets[$bucket]['misses']++;
            }
        }

        return array_map(function ($b) {
            $d = $b['hits'] + $b['misses'];
            return $d === 0 ? null : round($b['hits'] / $d, 4);
        }, $buckets);
    }

    /**
     * Average closing-line-value delta across decided flags with BOTH
     * odds_at_flag AND odds_at_close set. Positive value = your flag beat
     * the closing line, which is the strongest evidence your read was
     * ahead of the market. Returns NULL if no qualifying flags.
     *
     * CLV = odds_at_flag - odds_at_close (in American-odds points, positive
     * means you got a better price than the closing line).
     */
    /**
     * Hit rate per player over the window. Returns an array of
     * {name, hits, decided, rate} sorted by rate DESC with a tiebreak
     * on sample size.
     *
     * Players with fewer than $minSample decided flags are excluded —
     * one-off outliers are more noise than signal. Default 3.
     *
     * Powers the /stats "players you read well" + "players you fade"
     * sections: track where YOUR edge actually is instead of averaging
     * every flag you've ever filed. Someone hitting 7-of-10 on Bijan
     * Robinson but 2-of-8 on Judge should know that.
     *
     * @return array<int, array{name: string, hits: int, decided: int, rate: float}>
     */
    public function hitRateByPlayer(User $user, int $days = 60, int $minSample = 3): array
    {
        $rows = Flag::query()
            ->select(['player_name', 'verdict'])
            ->where('user_id', $user->id)
            ->whereIn('verdict', Verdict::decided())
            ->where('verdict_date', '>=', $this->windowStart($days))
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $grouped = [];
        foreach ($rows as $r) {
            $name = trim((string) $r->player_name);
            if ($name === '') {
                continue;
            }
            $grouped[$name] ??= ['hits' => 0, 'decided' => 0];
            $grouped[$name]['decided']++;
            if ($r->verdict?->value === 'hit') {
                $grouped[$name]['hits']++;
            }
        }

        $out = [];
        foreach ($grouped as $name => $bucket) {
            if ($bucket['decided'] < $minSample) {
                continue;
            }
            $out[] = [
                'name'    => $name,
                'hits'    => $bucket['hits'],
                'decided' => $bucket['decided'],
                'rate'    => round($bucket['hits'] / $bucket['decided'], 4),
            ];
        }

        usort($out, function ($a, $b) {
            $cmp = $b['rate'] <=> $a['rate'];
            return $cmp !== 0 ? $cmp : $b['decided'] <=> $a['decided'];
        });

        return $out;
    }

    public function averageCLV(User $user, int $days = 60): ?float
    {
        $rows = Flag::query()
            ->select(['odds_at_flag', 'odds_at_close'])
            ->where('user_id', $user->id)
            ->whereIn('verdict', Verdict::decided())
            ->whereNotNull('odds_at_flag')
            ->whereNotNull('odds_at_close')
            ->where('verdict_date', '>=', $this->windowStart($days))
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $sum = 0;
        foreach ($rows as $r) {
            $sum += ((int) $r->odds_at_flag) - ((int) $r->odds_at_close);
        }

        return round($sum / $rows->count(), 2);
    }

    /**
     * Current streak — consecutive hits or misses at the head of the
     * decided-flag list.
     *
     * Walks decided flags DESC by verdict_date (QUERY-PATTERNS.md §9,
     * hitting `flags_user_verdict_date_idx`). Expired flags aren't in
     * the resolved set, so they're naturally skipped (matches SSOT
     * definition of a streak).
     *
     * The `sport` field is set only when the entire streak is a single
     * sport; NULL when the streak spans multiple sports.
     *
     * @return array{type: string|null, count: int, sport: string|null}
     */
    public function currentStreak(User $user): array
    {
        $rows = Flag::query()
            ->select(['verdict', 'sport', 'verdict_date', 'id'])
            ->where('user_id', $user->id)
            ->whereIn('verdict', Verdict::decided())
            ->orderBy('verdict_date', 'desc')
            ->orderBy('id', 'desc')
            ->limit(50)
            ->get();

        if ($rows->isEmpty()) {
            return ['type' => null, 'count' => 0, 'sport' => null];
        }

        $head = $rows->first();
        $type = $head->verdict->value;
        $count = 0;
        $sports = [];

        foreach ($rows as $r) {
            if ($r->verdict->value !== $type) {
                break;
            }
            $count++;
            $sports[$r->sport->value] = true;
        }

        return [
            'type' => $type,
            'count' => $count,
            'sport' => count($sports) === 1 ? array_key_first($sports) : null,
        ];
    }
}
