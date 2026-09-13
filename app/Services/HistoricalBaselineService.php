<?php

namespace App\Services;

use App\Dtos\BaselineResult;
use App\Enums\Verdict;
use App\Models\Flag;
use App\Models\User;

/**
 * HistoricalBaselineService — user-scoped, factor-conditioned hit-rate lookup.
 *
 * Given a user, a sport, and a set of factor toggles the user is about to
 * apply on a new flag, return that user's OWN historical hit rate on
 * DECIDED (Hit/Miss) flags where sport_data had ALL those keys set to true.
 *
 * Design principles (binding):
 *   - ADR-003 / BR-002 — NO cached aggregates. Recomputes on every call.
 *     No memoisation across requests. Cache::remember is intentionally
 *     skipped here; the shape of the query is a narrow indexed range with
 *     a small PHP-side filter and stays under 50 ms at Phase-1 volumes.
 *   - Every read is scoped to the caller's user_id — cross-tenant leak
 *     would be product death (docs/security/THREAT-MODEL.md).
 *   - Expired flags never enter the sample (SSOT BR-002; QUERY-PATTERNS
 *     §5). Denominator is strictly hits + misses.
 *   - Returns null below $minSample so the UI shows "insufficient sample"
 *     rather than a misleading rate off two flags.
 */
class HistoricalBaselineService
{
    /**
     * @param  array<string, bool>  $factorSet  Factor toggles the caller is
     *   about to apply. Only keys whose value is strictly === true are used
     *   in the match; false / null / missing are ignored.
     */
    public function forFactors(
        User $user,
        string $sport,
        array $factorSet,
        int $minSample = 10,
    ): ?BaselineResult {
        // Reduce the input to the true-valued factor keys only. Empty set
        // means the caller has no factors — a baseline conditioned on
        // nothing is meaningless, so bail with null (matches spec:
        // "Empty factor set → returns null").
        $required = [];
        foreach ($factorSet as $key => $value) {
            if ($value === true) {
                $required[] = $key;
            }
        }

        if ($required === []) {
            return null;
        }

        // Narrow to the user's decided flags in this sport. This is a
        // single indexed range on (user_id, verdict, sport). We fetch
        // only the two columns we need — sport_data for the factor match
        // and verdict for the hit/miss tally.
        $query = Flag::query()
            ->select(['verdict', 'sport_data'])
            ->where('user_id', $user->id)
            ->where('sport', $sport)
            ->whereIn('verdict', Verdict::decided());

        // Push as much of the factor-match down to SQL as we can. SQLite
        // (dev/test) and MySQL both understand LIKE against the JSON text
        // column; the pattern "%"key":true%" is a cheap prefilter that
        // eliminates the vast majority of non-matching rows before PHP
        // has to parse anything.
        //
        // NOTE: we do NOT escape LIKE metacharacters (`%`, `_`) in the key
        // name. Cross-database ESCAPE handling is inconsistent (SQLite
        // needs an explicit ESCAPE clause; MySQL's default is `\`), and
        // our factor keys legitimately contain `_` (e.g. `wind_out`).
        // Treating `_` as a single-char wildcard here just widens the
        // prefilter — the PHP-side check below is authoritative and
        // filters out any false positive that slips through.
        foreach ($required as $key) {
            $needle = '%"' . $key . '":true%';
            $query->where('sport_data', 'like', $needle);
        }

        $rows = $query->get();

        $hits = 0;
        $misses = 0;

        foreach ($rows as $row) {
            $data = $row->sport_data;
            if (! is_array($data)) {
                continue;
            }

            // Authoritative factor match: every required key must be
            // present AND strictly === true. Partial matches don't count.
            $ok = true;
            foreach ($required as $key) {
                if (($data[$key] ?? null) !== true) {
                    $ok = false;
                    break;
                }
            }
            if (! $ok) {
                continue;
            }

            $verdict = $row->verdict instanceof Verdict
                ? $row->verdict->value
                : (string) $row->verdict;

            if ($verdict === Verdict::Hit->value) {
                $hits++;
            } elseif ($verdict === Verdict::Miss->value) {
                $misses++;
            }
        }

        $sample = $hits + $misses;

        if ($sample < $minSample) {
            return null;
        }

        return new BaselineResult(
            rate: round($hits / $sample, 4),
            sample_size: $sample,
            hit_count: $hits,
            miss_count: $misses,
        );
    }
}
