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
        $sport = $data['sport'] ?? null;
        $tier = $data['confidence_tier'] ?? null;
        $window = isset($data['conversion_window_days'])
            ? (int) $data['conversion_window_days']
            : null;
        $note = $data['observation_note'] ?? '';

        if (! in_array($sport, Sport::values(), true)) {
            throw new InvalidArgumentException("Invalid sport: {$sport}");
        }
        if (! in_array($tier, ConfidenceTier::values(), true)) {
            throw new InvalidArgumentException("Invalid confidence tier: {$tier}");
        }
        if (! in_array($window, [1, 2, 3], true)) {
            throw new InvalidArgumentException("conversion_window_days must be 1, 2, or 3.");
        }
        if (mb_strlen((string) $note) > 200) {
            throw new InvalidArgumentException('observation_note exceeds 200 characters.');
        }

        // flagged_date defaults to today in app TZ; window_closes_at is
        // computed by the model's `creating` hook if omitted.
        if (empty($data['flagged_date'])) {
            $data['flagged_date'] = Carbon::today(config('app.timezone'));
        }

        // Verdict fields never flow in through create — set via
        // recordVerdict() / markExpired() only. Strip defensively.
        unset($data['verdict'], $data['verdict_date'], $data['user_id']);

        return $user->flags()->create($data);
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

        $flag->forceFill([
            'verdict' => $verdict,
            'verdict_date' => Carbon::today(config('app.timezone')),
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
     * @return array<int, float|null> — keys 1, 2, 3.
     */
    public function hitRateByWindow(User $user, int $days = 60): array
    {
        $out = $this->groupedRate(
            $user,
            $days,
            'conversion_window_days',
            ['1', '2', '3'],
        );

        // Rekey to integer keys for consumer clarity.
        return [
            1 => $out['1'] ?? null,
            2 => $out['2'] ?? null,
            3 => $out['3'] ?? null,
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
