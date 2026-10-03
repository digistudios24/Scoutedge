<?php

namespace App\Services\Scoring;

use App\Dtos\NflDefenseEpa;
use App\Dtos\NflDefenseProfile;
use App\Dtos\NflRecentForm;
use App\Dtos\NflRedZoneProfile;
use App\Dtos\TdScore;

/**
 * TdScoreService — assemble the NFL Anytime-TD composite score for a single
 * player from a position base rate, opponent defense strength, recent-form
 * TD count, home advantage, and game-script fit.
 *
 * Not a projection or a model — pure arithmetic. The base rate depends on
 * position (RB > WR > TE > QB), then signed integer lifts layer on top with
 * hard caps at 0 and 100. Every tunable — base rates, thresholds, deltas,
 * tier cuts — lives here in one file so a founder can adjust the whole knob
 * panel without chasing plumbing.
 *
 * Medals are RANKING artefacts, not scores — this service always returns
 * `medal: null`. The slate service ranks the whole board and stamps
 * 'gold' / 'silver' / 'bronze' on the top three via TdScore::withMedal() so
 * the badges stay scarce and unambiguous.
 */
class TdScoreService
{
    /**
     * Position → base anytime-TD probability starting point.
     *
     * Bumped in v2 from RB40 / WR32 / TE24 / QB18. The originals plus the
     * ceiling of +31 in modifiers produced a maximum RB score of 71 — which
     * meant every RB alive was permanently locked below the 85-elite band.
     * These bases + the recalibrated tier cuts below let real anytime-TD
     * candidates land in target / elite when the matchup justifies it.
     */
    private const POSITION_BASE_RATE = [
        'RB' => 52,
        'WR' => 44,
        'TE' => 34,
        'QB' => 26, // rushing TDs only
    ];

    // --- tier cuts (final score → tier bucket) ------------------------------
    //
    // Tuned to the actual NFL score range. Modifier ceiling is ~+31 and
    // floor is ~-13, so an RB spans roughly 39-83, a WR 31-75, etc. The
    // MLB engine tops at ~85 because HR is fundamentally lower-probability
    // per game than anytime-TD, so shared tier bands don't work across
    // sports. See per-sport calibration note in the class docblock.

    private const TIER_ELITE_MIN  = 72;

    private const TIER_TARGET_MIN = 58;

    private const TIER_WATCH_MIN  = 42;

    // --- recent-form thresholds ---------------------------------------------

    /** TDs in last-3 games at which the "hot" lift kicks in. */
    private const RECENT_TD_HOT = 2;

    /** TDs in last-3 games at which the "warm" lift kicks in. */
    private const RECENT_TD_WARM = 1;

    /** Minimum gamesCounted required before we penalise a 0-TD run. */
    private const RECENT_TD_COLD_MIN_GAMES = 3;

    // --- static modifiers ---------------------------------------------------

    private const HOME_ADVANTAGE_DELTA = 3;

    private const GAME_SCRIPT_DELTA    = 5;

    /**
     * Compose a TdScore for one player.
     *
     * The returned TdScore always has `medal: null` — the caller assigns
     * gold/silver/bronze after ranking the full slate. Score is clamped to
     * [0, 100]; tier is derived from the final clamped score.
     *
     * @param  string             $position         'WR' | 'RB' | 'TE' | 'QB'
     * @param  ?NflRecentForm     $recentForm       null if the gamelog fetch missed
     * @param  ?NflDefenseProfile $opponentDef      null if the defense fetch missed
     * @param  bool               $isHome           whether the player's team is home
     * @param  bool               $gameScriptFits   trailing team + WR/TE, or leading team + RB
     * @param  ?NflRedZoneProfile $redZone          season red-zone usage (nullable — no signal → no modifier)
     * @param  ?NflDefenseEpa     $defenseEpa       opponent EPA/play vs position (nullable). Layers a signed
     *                                              nudge on top of the rank-based defense delta — the two
     *                                              signals are correlated but not redundant: rank captures
     *                                              TDs allowed, EPA captures how many expected points the
     *                                              defense is leaking per play. Both are kept pre-clamp so
     *                                              the final score reconciliation still clamps to [0, 100].
     */
    public function compute(
        string $position,
        ?NflRecentForm $recentForm,
        ?NflDefenseProfile $opponentDef,
        bool $isHome,
        bool $gameScriptFits,
        ?NflRedZoneProfile $redZone = null,
        ?NflDefenseEpa $defenseEpa = null,
    ): TdScore {
        $pos = strtoupper(trim($position));

        // 1. Position base rate. Unknown position → 0 base (still safe: score
        //    clamps at 0). Break out the "unknown" branch explicitly so the
        //    breakdown row labels the base as such rather than lying about
        //    the position.
        $base = self::POSITION_BASE_RATE[$pos] ?? 0;
        $score = $base;

        /** @var array<int, array{label: string, delta: float}> $breakdown */
        $breakdown = [
            ['label' => "Base rate ({$pos})", 'delta' => (float) $base],
        ];

        // 2. Opponent defense modifier — signed lift from the position rank.
        $rank = $opponentDef?->positionRank;
        $defDelta = $this->defenseDelta($rank);
        if ($defDelta !== 0) {
            $breakdown[] = [
                'label' => "Opponent defense (rank #{$rank})",
                'delta' => (float) $defDelta,
            ];
            $score += $defDelta;
        }

        // 3. Recent form — TDs in the last 3 games. Null gamelog is null
        //    signal (no modifier). A cold run only penalises when we have at
        //    least gamesCounted >= 3 rows to trust the zero — a Week-1 player
        //    with 0 TD over 0 games shouldn't be punished.
        $recentTd = $recentForm?->tdCount;
        $formDelta = $this->recentFormDelta($recentForm);
        if ($formDelta !== 0) {
            $breakdown[] = [
                'label' => "Recent form ({$recentTd} TD L3)",
                'delta' => (float) $formDelta,
            ];
            $score += $formDelta;
        }

        // 4. Home advantage.
        if ($isHome) {
            $breakdown[] = [
                'label' => 'Home advantage',
                'delta' => (float) self::HOME_ADVANTAGE_DELTA,
            ];
            $score += self::HOME_ADVANTAGE_DELTA;
        }

        // 5. Game-script fit.
        if ($gameScriptFits) {
            $breakdown[] = [
                'label' => 'Game script fit',
                'delta' => (float) self::GAME_SCRIPT_DELTA,
            ];
            $score += self::GAME_SCRIPT_DELTA;
        }

        // 6. Red-zone usage — season-long touches per game (targets +
        //    carries). Elite red-zone role (>=4/g) is the single biggest
        //    anytime-TD lift we have; a player with no measurable RZ role
        //    contributes nothing here. Null profile → no signal, no row.
        if ($redZone !== null) {
            $touches = $redZone->totalRzTouches;
            $rzDelta = match (true) {
                $touches >= 4.0 => 8, // elite red-zone role
                $touches >= 2.5 => 5, // strong role
                $touches >= 1.0 => 2, // regular usage
                default          => 0,
            };
            if ($rzDelta !== 0) {
                $breakdown[] = [
                    'label' => 'Red-zone role ('.number_format($touches, 1).'/g)',
                    'delta' => (float) $rzDelta,
                ];
                $score += $rzDelta;
            }
        }

        // 7. Opponent defensive EPA/play vs position — layered on top of the
        //    rank-based defense delta above. Rank captures TDs allowed;
        //    EPA captures how much offensive EP a defense suppresses on a
        //    per-play basis. A top-5 EPA defense punishes volume props even
        //    when the TDs-allowed rank is middling (and vice versa). Stays
        //    inside the pre-clamp block so the final clamp to [0, 100]
        //    still binds the composite score.
        if ($defenseEpa instanceof NflDefenseEpa) {
            $epaDelta = match ($defenseEpa->difficultyTag) {
                'EASY'   => 4,
                'TOUGH'  => -3,
                'BRUTAL' => -6,
                default  => 0, // NEUTRAL — no modifier.
            };
            if ($epaDelta !== 0) {
                $breakdown[] = [
                    'label'  => 'Opponent EPA',
                    'detail' => $defenseEpa->difficultyTag,
                    'delta'  => (float) $epaDelta,
                ];
                $score += $epaDelta;
            }
        }

        // 8. Clamp.
        $score = max(0, min(100, $score));

        // 9. Tier from final score.
        $tier = $this->tierFor($score);

        // 10. defenseTag from rank.
        $defenseTag = $this->defenseTagFor($rank);

        return new TdScore(
            score:           $score,
            tier:            $tier,
            medal:           null,
            recentTd:        $recentTd,
            opponentDefRank: $rank,
            defenseTag:      $defenseTag,
            breakdown:       $breakdown,
        );
    }

    /**
     * Opponent-defense score delta from the 1-32 position rank (1 = worst
     * defense, i.e. best matchup for the offense). Null → 0.
     */
    private function defenseDelta(?int $rank): int
    {
        if ($rank === null) {
            return 0;
        }
        if ($rank <= 6) {
            return 15;
        }
        if ($rank <= 10) {
            return 10;
        }
        if ($rank <= 15) {
            return 5;
        }
        if ($rank <= 21) {
            return 0;
        }
        if ($rank <= 27) {
            return -5;
        }
        return -10;
    }

    /**
     * Recent-form score delta from the last-3-game TD count. A null form
     * (gamelog fetch missed) is null signal — no modifier is applied. A cold
     * 0-TD run only penalises when we have enough games to trust the zero.
     */
    private function recentFormDelta(?NflRecentForm $recentForm): int
    {
        if ($recentForm === null) {
            return 0;
        }
        $count = $recentForm->tdCount;
        if ($count >= self::RECENT_TD_HOT) {
            return 8;
        }
        if ($count >= self::RECENT_TD_WARM) {
            return 4;
        }
        // count === 0 (or negative, defensively). Only penalise when we've
        // seen at least 3 games — a fresh call-up hasn't earned a -3.
        if ($count === 0 && $recentForm->gamesCounted >= self::RECENT_TD_COLD_MIN_GAMES) {
            return -3;
        }
        return 0;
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
     * Map the 1-32 position rank to the /today action-word tag the blade
     * renders as a coloured badge. Null → NEUTRAL so the view always has a
     * string.
     */
    private function defenseTagFor(?int $rank): string
    {
        if ($rank === null) {
            return 'NEUTRAL';
        }
        if ($rank <= 10) {
            return 'ATTACK';
        }
        if ($rank <= 15) {
            return 'TARGET';
        }
        if ($rank <= 21) {
            return 'NEUTRAL';
        }
        return 'AVOID';
    }
}
