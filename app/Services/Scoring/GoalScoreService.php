<?php

declare(strict_types=1);

namespace App\Services\Scoring;

use App\Dtos\GoalieContext;
use App\Dtos\GoalScore;
use App\Dtos\NhlLineChemistry;
use App\Dtos\SkaterProfile;

/**
 * Compute an anytime-goal composite score (0-100) for a skater on
 * tonight's slate. Mirrors HrScoreService + TdScoreService in shape.
 *
 * Formula:
 *   base             (per position)
 * + volume modifier  (shots/game vs. league avg)
 * + role modifier    (power-play usage)
 * + goals rate       (season goals/game relative to position tier)
 * + goalie modifier  (opposing goalie save %)
 * + context modifier (team-implied goals from Vegas, home-ice edge)
 * + recent form      (goals in L5)
 *
 * Position bases (goals/game runs forward > defense ~5x):
 *   C/L/R  : 32
 *   D      : 14
 *
 * Tier cuts:
 *   elite   ≥ 60
 *   target  ≥ 48
 *   watch   ≥ 36
 *   avoid   < 36
 */
final class GoalScoreService
{
    private const BASE_FORWARD = 32;
    private const BASE_DEFENSE = 14;

    private const ELITE  = 60;
    private const TARGET = 48;
    private const WATCH  = 36;

    // Power-play role thresholds (seconds of PP TOI/game).
    //   PP1 ≥ 180 (3:00/g = clearly top unit)
    //   PP2 ≥ 60  (1:00/g = second unit)
    //   none< 60
    private const PP1_SECONDS = 180.0;
    private const PP2_SECONDS = 60.0;

    public function compute(
        SkaterProfile $skater,
        ?GoalieContext $opposingGoalie,
        ?float $teamImpliedGoals,
        bool $isHome,
        ?int $recentGoalsL5 = null,
        ?NhlLineChemistry $lineChemistry = null,
    ): GoalScore {
        $breakdown = [];

        // --- base from position ---
        $pos = strtoupper(trim($skater->position));
        $isDefense = $pos === 'D';
        $score = $isDefense ? self::BASE_DEFENSE : self::BASE_FORWARD;
        $breakdown[] = [
            'label' => 'Position base',
            'detail' => $pos.' baseline',
            'delta' => $score,
        ];

        // --- shots/game volume modifier ---
        // League avg ~2.3 shots/game across all skaters. Elite shooters
        // 3.5+. Each 1.0 shots/game above baseline = +8 pts, capped.
        if ($skater->shotsPerGame !== null) {
            $shotsDelta = max(-10, min(18, (int) round(($skater->shotsPerGame - 2.3) * 8.0)));
            $score += $shotsDelta;
            $breakdown[] = [
                'label' => 'Shots per game',
                'detail' => number_format((float) $skater->shotsPerGame, 1).' SH/g',
                'delta' => $shotsDelta,
            ];
        }

        // --- goals/game rate ---
        // The raw predictor. 0.4 g/game = +12, 0.2 = +4, 0.1 = 0.
        if ($skater->goalsPerGame !== null) {
            $goalsDelta = max(-8, min(18, (int) round($skater->goalsPerGame * 40.0 - 4.0)));
            $score += $goalsDelta;
            $breakdown[] = [
                'label' => 'Goals per game',
                'detail' => number_format((float) $skater->goalsPerGame, 2).' G/g',
                'delta' => $goalsDelta,
            ];
        }

        // --- power-play role modifier ---
        $ppRole = $this->ppRoleFor($skater->ppTime);
        if ($ppRole === 'PP1') {
            $score += 8;
            $breakdown[] = ['label' => 'Power play role', 'detail' => 'PP1 unit', 'delta' => 8];
        } elseif ($ppRole === 'PP2') {
            $score += 3;
            $breakdown[] = ['label' => 'Power play role', 'detail' => 'PP2 unit', 'delta' => 3];
        }

        // --- opposing goalie modifier ---
        if ($opposingGoalie !== null) {
            $goalieDelta = match ($opposingGoalie->tag) {
                'ATTACK'  => 10,
                'TARGET'  => 5,
                'AVOID'   => -8,
                default   => 0,
            };
            if ($goalieDelta !== 0) {
                $score += $goalieDelta;
                $breakdown[] = [
                    'label' => 'Opposing goalie',
                    'detail' => $opposingGoalie->name
                        ? $opposingGoalie->name.' · '.$opposingGoalie->tag
                        : $opposingGoalie->tag,
                    'delta' => $goalieDelta,
                ];
            }

            // Goalie B2B fatigue — a goalie on their 2nd game in 2 nights
            // historically bleeds ~30pp of save%. Public pools don't
            // price this in, so bump the opposing skater +4.
            if ($opposingGoalie->isBackToBack === true) {
                $score += 4;
                $breakdown[] = [
                    'label' => 'Goalie fatigue',
                    'detail' => 'B2B start',
                    'delta' => 4,
                ];
            }
        }

        // --- xG / game context ---
        // Rudebets markets expected-goals as a core signal; a skater
        // generating >= 0.6 xG/g is a shot-quality monster worth +4,
        // while <= 0.2 is low-danger volume → -3. Null (upstream didn't
        // ship the field) applies no delta.
        if ($skater->xgPerGame !== null) {
            $xgDelta = 0;
            if ($skater->xgPerGame >= 0.6) {
                $xgDelta = 4;
            } elseif ($skater->xgPerGame <= 0.2) {
                $xgDelta = -3;
            }
            if ($xgDelta !== 0) {
                $score += $xgDelta;
                $breakdown[] = [
                    'label'  => 'Expected goals',
                    'detail' => number_format((float) $skater->xgPerGame, 2).' xG/g',
                    'delta'  => $xgDelta,
                ];
            }
        }

        // --- Vegas implied team-goal context ---
        // Baseline team-implied ~3.0 goals. Each full goal above = +4.
        if ($teamImpliedGoals !== null) {
            $impliedDelta = max(-6, min(10, (int) round(($teamImpliedGoals - 3.0) * 4.0)));
            if ($impliedDelta !== 0) {
                $score += $impliedDelta;
                $breakdown[] = [
                    'label' => 'Team implied goals',
                    'detail' => number_format((float) $teamImpliedGoals, 1).' goals',
                    'delta' => $impliedDelta,
                ];
            }
        }

        // --- home ice edge ---
        if ($isHome) {
            $score += 2;
            $breakdown[] = ['label' => 'Home ice', 'detail' => 'Home game', 'delta' => 2];
        }

        // --- recent form bump ---
        if ($recentGoalsL5 !== null && $recentGoalsL5 >= 2) {
            $recentDelta = min(8, $recentGoalsL5 * 2);
            $score += $recentDelta;
            $breakdown[] = [
                'label' => 'Recent form',
                'detail' => $recentGoalsL5.' G in L5',
                'delta' => $recentDelta,
            ];
        }

        // --- Line chemistry nudge ---
        // Rudebets projects each skater independently; a hot top line
        // moves goal probability for every member before the public
        // pool reprices. See NhlLineChemistryService for the proxy
        // provenance. Null (no linemates resolved) is a no-op so a
        // rookie call-up with no shared sample never gets a false
        // signal. Applied pre-clamp so the "Score cap" row at the
        // bottom still reconciles with the final displayed score.
        if ($lineChemistry instanceof NhlLineChemistry) {
            $chemDelta = match ($lineChemistry->chemistryTag) {
                'ELITE'  => 4,
                'STRONG' => 2,
                'COLD'   => -3,
                default  => 0,
            };
            if ($chemDelta !== 0) {
                $score += $chemDelta;
                $breakdown[] = [
                    'label'  => 'Line chemistry',
                    'detail' => $lineChemistry->chemistryTag,
                    'delta'  => $chemDelta,
                ];
            }
        }

        // Clamp 0-100 and derive tier. Record the clamp in the breakdown so
        // the audit lines sum to the final displayed score — otherwise the
        // user sees breakdown deltas totaling e.g. 106 while the score tile
        // reads 100.
        $rawScore = $score;
        $score = max(0, min(100, $score));
        $clampDelta = $score - $rawScore;
        if ($clampDelta !== 0) {
            $breakdown[] = [
                'label'  => 'Score cap',
                'detail' => $clampDelta > 0 ? 'Floored at 0' : 'Capped at 100',
                'delta'  => $clampDelta,
            ];
        }

        $tier = match (true) {
            $score >= self::ELITE   => 'elite',
            $score >= self::TARGET  => 'target',
            $score >= self::WATCH   => 'watch',
            default                 => 'avoid',
        };

        return new GoalScore(
            score:        $score,
            tier:         $tier,
            medal:        null,
            recentGoals:  $recentGoalsL5,
            shotsPerGame: $skater->shotsPerGame,
            goalieTag:    $opposingGoalie?->tag ?? 'NEUTRAL',
            ppRole:       $ppRole,
            breakdown:    $breakdown,
        );
    }

    private function ppRoleFor(?float $ppSeconds): ?string
    {
        if ($ppSeconds === null) {
            return null;
        }
        if ($ppSeconds >= self::PP1_SECONDS) {
            return 'PP1';
        }
        if ($ppSeconds >= self::PP2_SECONDS) {
            return 'PP2';
        }
        return null;
    }
}
