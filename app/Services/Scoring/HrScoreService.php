<?php

namespace App\Services\Scoring;

use App\Services\Learning\LearnedWeights;
use App\Dtos\BatterSplits;
use App\Dtos\HrScore;
use App\Dtos\ProbabilityResult;
use App\Dtos\RecentForm;
use App\Dtos\UmpireProfile;

/**
 * HrScoreService — assemble the propalytics-style composite HR score for
 * a single hitter from the game-level probability, recent form, platoon
 * splits, and the opposing pitcher's HR/9.
 *
 * Not a projection or a model — pure arithmetic. The base score comes
 * from ProbabilityEngine (scaled 0..1 → 0..100); recent form and platoon
 * OPS layer signed integer lifts on top with hard caps at 0 and 100.
 * Every tunable — thresholds, deltas, tier cuts — lives here in one file
 * so a founder can adjust the whole knob panel without chasing plumbing.
 *
 * Medals are RANKING artefacts, not scores — this service always returns
 * `medal: null`. TodaySlateService flattens the whole slate, sorts by
 * score DESC, and stamps 'gold' / 'silver' / 'bronze' on the top three via
 * HrScore::withMedal() so the badges stay scarce and unambiguous.
 */
class HrScoreService
{
    // --- score modifiers -----------------------------------------------------

    /** Recent-form lift (HR count over last-10 games → score delta). */
    private const RECENT_FORM_LIFTS = [
        3 => 5,
        2 => 3,
        1 => 1,
    ];

    /** Split lift when the batter's OPS vs the opposing hand is HOT. */
    private const SPLIT_OPS_HOT     = 0.900;

    /** Split lift when the batter's OPS vs the opposing hand is GOOD. */
    private const SPLIT_OPS_GOOD    = 0.800;

    /** Split PENALTY when the batter's OPS vs the opposing hand is BAD. */
    private const SPLIT_OPS_BAD     = 0.600;

    // --- tier cuts (final score → tier bucket) ------------------------------

    private const TIER_ELITE_MIN  = 85;

    private const TIER_TARGET_MIN = 70;

    private const TIER_WATCH_MIN  = 50;

    // --- pitcher tag cuts ---------------------------------------------------

    private const PITCHER_ATTACK_HR9 = 1.50;

    private const PITCHER_TARGET_HR9 = 1.00;

    private const PITCHER_AVOID_HR9  = 0.75;

    /**
     * Compose an HrScore for one hitter.
     *
     * The returned HrScore always has `medal: null` — the caller assigns
     * gold/silver/bronze after ranking the full slate. Score is clamped to
     * [0, 100]; tier is derived from the final clamped score.
     *
     * @param  ProbabilityResult  $probability   game-level engine output (0..1)
     * @param  ?RecentForm        $recentForm    null if the game log is unknown
     * @param  ?BatterSplits      $splits        null if the split fetch missed
     * @param  ?float             $pitcherHrPer9 opposing pitcher's HR/9, null if unknown
     * @param  string             $pitcherHand   'L' | 'R' | 'U' (unknown)
     * @param  string             $batterHand    'L' | 'R' | 'S' (switch)
     * @param  ?UmpireProfile     $umpire        home-plate umpire tendency,
     *                                           null if the flag is off or
     *                                           the DTO is unavailable
     */
    public function compute(
        ProbabilityResult $probability,
        ?RecentForm $recentForm,
        ?BatterSplits $splits,
        ?float $pitcherHrPer9,
        string $pitcherHand,
        string $batterHand,
        ?UmpireProfile $umpire = null,
    ): HrScore {
        // 1. Base — scale the engine's 0..1 output to 0..100. A null score
        //    (unsupported sport) is treated as 0 so the DTO invariant holds.
        $base = (int) round(((float) ($probability->score ?? 0.0)) * 100);

        /** @var array<int, array{label: string, delta: float}> $breakdown */
        $breakdown = [
            ['key' => 'base', 'kind' => 'base', 'label' => 'Base probability', 'delta' => (float) $base],
        ];

        $score = $base;

        // 2. Recent-form modifier.
        $recentHr = $recentForm?->hrCount;
        $formDelta = $this->recentFormDelta($recentHr);
        if ($formDelta !== 0) {
            $score += $formDelta;
            $breakdown[] = [
                'key'   => 'form',
                'kind'  => 'form',
                'label' => "Recent form ({$recentHr} HR L10)",
                'delta' => (float) $formDelta,
            ];
        }

        // 3. Split modifier — only fires when we have BOTH the batter's
        //    OPS vs the opposing hand AND that hand is known ('L'/'R').
        $splitOps = null;
        if ($splits !== null && ($pitcherHand === 'L' || $pitcherHand === 'R')) {
            $splitOps = $splits->relevantOps($pitcherHand);
        }

        $splitDelta = $this->splitDelta($splitOps);
        if ($splitDelta !== 0) {
            $formatted = number_format((float) $splitOps, 3, '.', '');
            $breakdown[] = [
                'key'   => 'split',
                'kind'  => 'matchup',
                'label' => "Split OPS vs {$pitcherHand}HP ({$formatted})",
                'delta' => (float) $splitDelta,
            ];
            $score += $splitDelta;
        }

        // 4. Umpire tendency nudge — ±2 pre-clamp so the breakdown rows
        //    still sum to the final displayed score. HITTER_FRIENDLY umps
        //    tighten the zone and give walks + loud contact more room;
        //    PITCHER_FRIENDLY umps punch out hitters on the margins and
        //    suppress the barrel. NEUTRAL / null → no-op (no row either),
        //    matching the Recent-form convention above.
        $umpireDelta = $this->umpireDelta($umpire);
        if ($umpireDelta !== 0 && $umpire !== null) {
            $score += $umpireDelta;
            $breakdown[] = [
                'key'   => 'umpire',
                'kind'  => 'context',
                'label' => "Umpire tendency ({$umpire->tendencyTag})",
                'delta' => (float) $umpireDelta,
            ];
        }

        // Learned per-signal multipliers (identity until enough graded
        // games exist); each row keeps its unweighted value in `raw`.
        $breakdown = LearnedWeights::apply($breakdown, 'mlb');
        if (LearnedWeights::model('mlb') !== null) {
            $score = (int) round(array_sum(array_column($breakdown, 'delta')));
        }

        // 5. Clamp.
        $score = max(0, min(100, $score));

        // 6. Tier from final score.
        $tier = $this->tierFor($score);

        // 7. Pitcher tag from HR/9.
        $pitcherTag = $this->pitcherTagFor($pitcherHrPer9);

        return new HrScore(
            score:      $score,
            tier:       $tier,
            medal:      null,
            recentHr:   $recentHr,
            splitOps:   $splitOps,
            pitcherTag: $pitcherTag,
            breakdown:  $breakdown,
        );
    }

    /**
     * Recent-form score delta from HR count over the last 10 games. A null
     * count (game log missed) is a null-signal — no modifier is applied.
     */
    private function recentFormDelta(?int $hrCount): int
    {
        if ($hrCount === null) {
            return 0;
        }
        foreach (self::RECENT_FORM_LIFTS as $threshold => $delta) {
            if ($hrCount >= $threshold) {
                return $delta;
            }
        }
        return 0;
    }

    /**
     * Split score delta from OPS vs the opposing pitcher's hand.
     *   >= .900 → +5
     *   >= .800 → +3
     *   <= .600 → -3
     *   null    → 0 (no signal)
     */
    private function splitDelta(?float $ops): int
    {
        if ($ops === null) {
            return 0;
        }
        if ($ops >= self::SPLIT_OPS_HOT) {
            return 5;
        }
        if ($ops >= self::SPLIT_OPS_GOOD) {
            return 3;
        }
        if ($ops <= self::SPLIT_OPS_BAD) {
            return -3;
        }
        return 0;
    }

    /**
     * Umpire tendency score delta. Null DTO (flag off / lookup miss) or
     * NEUTRAL tag → no signal.
     */
    private function umpireDelta(?UmpireProfile $umpire): int
    {
        if ($umpire === null) {
            return 0;
        }
        return match ($umpire->tendencyTag) {
            UmpireProfile::TAG_HITTER_FRIENDLY  => 2,
            UmpireProfile::TAG_PITCHER_FRIENDLY => -2,
            default                             => 0,
        };
    }

    /**
     * Bucket a 0..100 score into the /today tier label.
     */
    private function tierFor(int $score): string
    {
        if ($score >= self::TIER_ELITE_MIN) {
            return 'elite';
        }
        if ($score >= self::TIER_TARGET_MIN) {
            return 'target';
        }
        if ($score >= self::TIER_WATCH_MIN) {
            return 'watch';
        }
        return 'avoid';
    }

    /**
     * Classify the opposing pitcher by HR/9 into the action-word tag the
     * blade renders as a coloured badge. Null → NEUTRAL so the view always
     * has a string.
     */
    private function pitcherTagFor(?float $hrPer9): string
    {
        if ($hrPer9 === null) {
            return 'NEUTRAL';
        }
        if ($hrPer9 >= self::PITCHER_ATTACK_HR9) {
            return 'ATTACK';
        }
        if ($hrPer9 >= self::PITCHER_TARGET_HR9) {
            return 'TARGET';
        }
        if ($hrPer9 < self::PITCHER_AVOID_HR9) {
            return 'AVOID';
        }
        return 'NEUTRAL';
    }
}
