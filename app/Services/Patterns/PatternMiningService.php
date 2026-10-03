<?php

namespace App\Services\Patterns;

use App\Enums\Sport;
use App\Enums\Verdict;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * PatternMiningService — mines the user's own decided flag log for
 * predictive factor COMBINATIONS, not just single-factor splits.
 *
 * The strategic point:
 *   Rudebets (and every projection-based competitor) can tell a user
 *   what a projection says. Nobody but ScoutEdge can tell a user WHICH
 *   COMBINATIONS of factors they personally win on — because nobody
 *   else has their longitudinal flag log. This service is the first
 *   feature that compounds in value the longer the user logs. Every
 *   decided flag sharpens the signal.
 *
 * Design pins (binding):
 *   - BR-002 / ADR-003 — stats live, never cached. Mine on each render.
 *   - Expired flags excluded from the denominator (same rule as every
 *     other hit-rate surface).
 *   - Combos never cross sports — a Yankees flag and a Chiefs flag
 *     cannot share a combo bucket. The sport is part of the key.
 *   - Combo arity ∈ {2, 3}. k=1 is already covered by the per-factor
 *     breakdowns elsewhere on /stats; k≥4 shatters sample size.
 *   - Minimum sample = 5. Looser than 3 (used elsewhere) because combos
 *     split the log far more aggressively.
 *   - Dedup — the same two factors in different enumeration order are
 *     the same combo. Keys are sorted lexicographically before hashing.
 *   - Fail-soft — a DB read failure returns empty hot/cold rather than
 *     crashing the /stats page.
 */
class PatternMiningService
{
    /** Minimum decided flags per combo before it's eligible to appear. */
    public const MIN_SAMPLE = 5;

    /** Top-N returned on each side. */
    public const TOP_N = 5;

    /**
     * Readable labels for raw sport_data factor keys. Everything shown to
     * the user flows through self::labelFor(); add a mapping here when
     * the sport_data schema grows a new key so the UI stays readable.
     *
     * Verbs/nouns kept short so a 3-factor chip stack ("hitter's park +
     * wind out + warm weather") still reads at a glance.
     */
    private const FACTOR_LABELS = [
        // MLB
        'platoon_advantage'          => 'platoon edge',
        'pitcher_fb_rate_favorable'  => 'fly-ball pitcher',
        'pitcher_hr9_favorable'      => 'HR-prone pitcher',
        'bullpen_favorable'          => 'weak bullpen',
        'park_hr_factor_favorable'   => "hitter's park",
        'wind_out'                   => 'wind out',
        'temperature_favorable'      => 'warm weather',
        'matchup_notes_favorable'    => 'eye-test edge',
        // NFL
        'opponent_def_favorable'     => 'weak defense',
        'snap_trend_favorable'       => 'snaps rising',
        'game_script_favorable'      => 'script fits',
        'share_trend_favorable'      => 'bigger role',
        // NHL
        'opp_goalie_weak'            => 'weak goalie',
        'pp_role_favorable'          => 'PP role',
        'line_promotion'             => 'line promoted',
        'shots_trend_favorable'      => 'shots rising',
        'home_ice_favorable'         => 'home ice',
    ];

    /**
     * Eligible factor set per sport. Mirrors FlagLog::factorKeys() —
     * these are the keys actually written into sport_data for each
     * sport's flags. Keep in sync when a sport grows a new factor.
     *
     * @var array<string, array<int, string>>
     */
    private const SPORT_FACTORS = [
        'MLB' => [
            'platoon_advantage',
            'pitcher_fb_rate_favorable',
            'pitcher_hr9_favorable',
            'bullpen_favorable',
            'park_hr_factor_favorable',
            'wind_out',
            'temperature_favorable',
            'matchup_notes_favorable',
        ],
        'NFL' => [
            'opponent_def_favorable',
            'snap_trend_favorable',
            'game_script_favorable',
            'share_trend_favorable',
        ],
        'NHL' => [
            'opp_goalie_weak',
            'pp_role_favorable',
            'line_promotion',
            'shots_trend_favorable',
            'home_ice_favorable',
        ],
    ];

    /**
     * Mine the user's decided flag log for high-signal factor combos.
     *
     * Returns the Top-N hottest (highest hit rate) and coldest (lowest
     * hit rate) 2- and 3-factor combinations across the user's decided
     * flags inside the window. Expired flags never enter the denominator.
     * Combos below MIN_SAMPLE are excluded as noise.
     *
     * Shape:
     *   [
     *     'hot'  => [ ['sport' => 'MLB', 'combo' => [{factor,value},...],
     *                  'hits' => n, 'decided' => n, 'rate' => 0..1], ... ],
     *     'cold' => [ ... same shape ... ],
     *   ]
     *
     * @return array{
     *   hot:  array<int, array{sport:string, combo:array<int, array{factor:string, value:mixed}>, hits:int, decided:int, rate:float}>,
     *   cold: array<int, array{sport:string, combo:array<int, array{factor:string, value:mixed}>, hits:int, decided:int, rate:float}>
     * }
     */
    public function mine(User $user, int $days): array
    {
        $empty = ['hot' => [], 'cold' => []];

        try {
            $windowStart = Carbon::today(config('app.timezone'))
                ->subDays($days)
                ->toDateString();

            $flags = Flag::query()
                ->select(['sport', 'verdict', 'sport_data'])
                ->where('user_id', $user->id)
                ->whereIn('verdict', [Verdict::Hit->value, Verdict::Miss->value])
                ->where('verdict_date', '>=', $windowStart)
                ->get();
        } catch (\Throwable $e) {
            report($e);
            return $empty;
        }

        if ($flags->isEmpty()) {
            return $empty;
        }

        // Bucket key: "<sport>::<sorted|joined|factor|keys>".
        // Value: ['sport', 'combo' => [{factor,value}], 'hits', 'decided'].
        $buckets = [];

        foreach ($flags as $flag) {
            $sport = $flag->sport instanceof Sport
                ? $flag->sport->value
                : (string) $flag->sport;

            $eligible = self::SPORT_FACTORS[$sport] ?? null;
            if ($eligible === null) {
                // Unknown sport — can't mine it. NBA, future sports, etc.
                continue;
            }

            $data = is_array($flag->sport_data) ? $flag->sport_data : [];

            // Subset of ELIGIBLE factors this flag marked true. We mine
            // only the positive-direction combos (matches the design copy
            // "the combinations you actually win on"); negatives don't
            // get flagged by users intentionally, so a bucket like
            // {platoon=false, wind=false} is noise, not insight.
            $trueFactors = [];
            foreach ($eligible as $factor) {
                if (! empty($data[$factor])) {
                    $trueFactors[] = $factor;
                }
            }

            // Need at least 2 true factors to form any combo.
            if (count($trueFactors) < 2) {
                continue;
            }

            $verdict = $flag->verdict instanceof Verdict
                ? $flag->verdict->value
                : (string) $flag->verdict;
            $isHit = $verdict === 'hit';

            foreach ([2, 3] as $k) {
                if (count($trueFactors) < $k) {
                    continue;
                }
                foreach ($this->combinations($trueFactors, $k) as $subset) {
                    // Dedup: sort so {A,B} and {B,A} collapse to one key.
                    sort($subset);
                    $bucketKey = $sport . '::' . implode('|', $subset);

                    if (! isset($buckets[$bucketKey])) {
                        $combo = [];
                        foreach ($subset as $factor) {
                            $combo[] = ['factor' => $factor, 'value' => true];
                        }
                        $buckets[$bucketKey] = [
                            'sport'   => $sport,
                            'combo'   => $combo,
                            'hits'    => 0,
                            'decided' => 0,
                        ];
                    }
                    $buckets[$bucketKey]['decided']++;
                    if ($isHit) {
                        $buckets[$bucketKey]['hits']++;
                    }
                }
            }
        }

        // Threshold + materialise.
        $rows = [];
        foreach ($buckets as $b) {
            if ($b['decided'] < self::MIN_SAMPLE) {
                continue;
            }
            $rows[] = [
                'sport'   => $b['sport'],
                'combo'   => $b['combo'],
                'hits'    => $b['hits'],
                'decided' => $b['decided'],
                'rate'    => round($b['hits'] / $b['decided'], 4),
            ];
        }

        if ($rows === []) {
            return $empty;
        }

        // Hot: rate DESC, sample DESC tiebreak (bigger sample = more trust
        // when two rates tie).
        $hot = $rows;
        usort($hot, function ($a, $b) {
            $c = $b['rate'] <=> $a['rate'];
            return $c !== 0 ? $c : $b['decided'] <=> $a['decided'];
        });

        // Cold: rate ASC, sample DESC tiebreak.
        $cold = $rows;
        usort($cold, function ($a, $b) {
            $c = $a['rate'] <=> $b['rate'];
            return $c !== 0 ? $c : $b['decided'] <=> $a['decided'];
        });

        return [
            'hot'  => array_slice($hot, 0, self::TOP_N),
            'cold' => array_slice($cold, 0, self::TOP_N),
        ];
    }

    /**
     * Human-readable label for a raw sport_data factor key. Falls back
     * to the raw key when unmapped so a newly-added factor still renders
     * (albeit uglily) instead of blank.
     */
    public static function labelFor(string $factor): string
    {
        return self::FACTOR_LABELS[$factor] ?? $factor;
    }

    /**
     * Enumerate all k-combinations of $items (lexicographic by index).
     * Pure iterator — doesn't allocate the full combinatorial list.
     *
     * @param  array<int, string>  $items
     * @return \Generator<int, array<int, string>>
     */
    private function combinations(array $items, int $k): \Generator
    {
        $n = count($items);
        if ($k < 0 || $k > $n) {
            return;
        }
        if ($k === 0) {
            yield [];
            return;
        }

        $indices = range(0, $k - 1);
        while (true) {
            $out = [];
            foreach ($indices as $i) {
                $out[] = $items[$i];
            }
            yield $out;

            // Advance to the next combination (standard algorithm).
            $i = $k - 1;
            while ($i >= 0 && $indices[$i] === $i + $n - $k) {
                $i--;
            }
            if ($i < 0) {
                return;
            }
            $indices[$i]++;
            for ($j = $i + 1; $j < $k; $j++) {
                $indices[$j] = $indices[$j - 1] + 1;
            }
        }
    }
}
