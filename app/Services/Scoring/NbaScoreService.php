<?php

declare(strict_types=1);

namespace App\Services\Scoring;

use App\Services\Learning\LearnedWeights;
use App\Dtos\NbaPlayerProfile;
use App\Dtos\NbaScore;

/**
 * Compute an NBA First-Basket composite score (0-100) for a rotation
 * player on tonight's slate. Mirrors HrScoreService / TdScoreService /
 * GoalScoreService in shape so the Today Livewire layer treats every
 * sport the same way.
 *
 * Market intent
 * -------------
 *   First Basket is a long-shot high-payout market every major book
 *   posts. The public pool mis-prices starters because it under-weights
 *   team pace, tip-off winner probabilities, and bench-vs-starter early
 *   possession share. We don't model the tip itself — we model who
 *   OWNS the early possessions. Alphas with high usage on pace-up teams
 *   collect those possessions and shoot first.
 *
 *   The 20+ points probability is a secondary surface on the pick card.
 *   It shares the same signal set (minutes × usage × PPG rate) so one
 *   scoring pass fills both numbers without a second service.
 *
 * Formula
 * -------
 *     BASE          = 32 starter, 10 bench
 *   + usage lift    = max 0, (usage - 26) × 2    (capped at +10)
 *   + volume lift   = max 0, (fga - 15) × 2      (capped at +10)
 *   + home +2
 *   + pace boost    = teamImpliedPace > 110 → up to +6 linear
 *   + recent L5 FB  = recent first-basket count × 2 (capped at +6)
 *
 * Tier cuts match the NHL ladder for cross-sport readability:
 *     elite  ≥ 60
 *     target ≥ 48
 *     watch  ≥ 36
 *     avoid  < 36
 *
 * Score-cap breakdown row reconciles the breakdown deltas with the
 * clamped display score — same honesty line pattern as GoalScoreService.
 *
 * Opponent defensive-rating (DRtg) integration is a v2 follow-up — ESPN
 * doesn't ship it clean on the public endpoint and we'd rather render a
 * neutral default than a wrong one.
 */
final class NbaScoreService
{
    private const BASE_STARTER = 32;
    private const BASE_BENCH   = 10;

    private const ELITE  = 60;
    private const TARGET = 48;
    private const WATCH  = 36;

    private const LEAGUE_AVG_USAGE = 26.0; // percentage points
    private const LEAGUE_AVG_FGA   = 15.0; // per game
    private const LEAGUE_AVG_PPG   = 14.0; // rotation-player points per game
    private const PACE_BASELINE    = 110.0;

    public function compute(
        NbaPlayerProfile $player,
        bool $isHome,
        ?float $teamImpliedPace = null,
        ?int $recentFirstBaskets = null,
        float $vacatedFga = 0.0,
        string $vacatedFrom = '',
        bool $promotedStarter = false,
        ?string $injuryStatus = null,
        ?string $lineupStatus = null,
    ): NbaScore {
        $breakdown = [];

        // ---- base from rotation role ----
        $score = $player->isStarter ? self::BASE_STARTER : self::BASE_BENCH;
        $breakdown[] = [
            'key'    => 'base',
            'kind'   => 'base',
            'label'  => 'Rotation role',
            'detail' => $player->isStarter
                ? match (true) {
                    $promotedStarter && $vacatedFrom !== '' => 'Starting with '.$vacatedFrom.' out',
                    $lineupStatus === 'Confirmed'           => 'Confirmed starter (NBA.com)',
                    $lineupStatus === 'Expected'            => 'Expected starter (NBA.com)',
                    default                                 => 'Starter baseline',
                }
                : 'Bench baseline',
            'delta'  => $score,
        ];

        // ---- usage lift ----
        // Alphas own early possessions; every usage point above league
        // average = +2, capped at +10 so a 36%-usage ball-dominant guard
        // doesn't swamp the composite.
        if ($player->usageRate !== null) {
            $usageDelta = max(0, min(10, (int) round(($player->usageRate - self::LEAGUE_AVG_USAGE) * 2.0)));
            if ($usageDelta !== 0) {
                $score += $usageDelta;
                $breakdown[] = [
                    'key'    => 'usage',
                    'kind'   => 'role',
                    'label'  => 'Usage rate',
                    'detail' => number_format((float) $player->usageRate, 1).'% usage',
                    'delta'  => $usageDelta,
                ];
            }
        }

        // ---- shot volume lift ----
        // 15 FGA/g = league starter average. 18+ is a shot creator.
        // Scoring volume. ESPN's public overview ships no FGA or usage, so
        // points per game is the volume signal unless FGA is present.
        if ($player->fgaPerGame !== null) {
            $fgaDelta = max(0, min(10, (int) round(($player->fgaPerGame - self::LEAGUE_AVG_FGA) * 2.0)));
            $volumeDetail = number_format((float) $player->fgaPerGame, 1).' FGA/g';
        } elseif ($player->ppg !== null) {
            $fgaDelta = max(0, min(10, (int) round(($player->ppg - self::LEAGUE_AVG_PPG) * 0.6)));
            $volumeDetail = number_format((float) $player->ppg, 1).' PPG';
        } else {
            $fgaDelta = 0;
            $volumeDetail = '';
        }
        if ($fgaDelta !== 0) {
            $score += $fgaDelta;
            $breakdown[] = [
                'key'    => 'volume',
                'kind'   => 'role',
                'label'  => 'Scoring volume',
                'detail' => $volumeDetail,
                'delta'  => $fgaDelta,
            ];
        }

        // Opportunity first: scoring left behind by teammates ruled out,
        // in points per game inherited.
        if ($vacatedFga > 0) {
            $vacDelta = match (true) {
                $vacatedFga >= 8.0 => 6,
                $vacatedFga >= 5.0 => 4,
                $vacatedFga >= 2.5 => 2,
                $vacatedFga >= 1.2 => 1,
                default            => 0,
            };
            if ($vacDelta !== 0) {
                $score += $vacDelta;
                $breakdown[] = [
                    'key'    => 'vacated',
                    'kind'   => 'role',
                    'label'  => 'Usage up',
                    'detail' => '+'.number_format($vacatedFga, 1).' PPG with '.$vacatedFrom.' out',
                    'delta'  => $vacDelta,
                ];
            }
        }

        if ($injuryStatus === 'Day-To-Day') {
            $score -= 3;
            $breakdown[] = [
                'key'    => 'injury_dtd',
                'kind'   => 'context',
                'label'  => 'Day-to-day',
                'detail' => 'Listed day-to-day; may sit or be limited',
                'delta'  => -3,
            ];
        }

        if ($isHome) {
            $score += 2;
            $breakdown[] = ['key' => 'home', 'kind' => 'context', 'label' => 'Home court', 'detail' => 'Home game', 'delta' => 2];
        }

        // ---- pace boost ----
        // teamImpliedPace is possessions per 48 — Vegas-adjusted via the
        // total. Anything above 110 is pace-up. Linear up to +6 at 118.
        if ($teamImpliedPace !== null && $teamImpliedPace > self::PACE_BASELINE) {
            $paceDelta = max(0, min(6, (int) round(($teamImpliedPace - self::PACE_BASELINE) * 0.75)));
            if ($paceDelta !== 0) {
                $score += $paceDelta;
                $breakdown[] = [
                    'key'    => 'pace',
                    'kind'   => 'context',
                    'label'  => 'Team pace',
                    'detail' => number_format((float) $teamImpliedPace, 1).' pos/48',
                    'delta'  => $paceDelta,
                ];
            }
        }

        // ---- recent first-basket form ----
        if ($recentFirstBaskets !== null && $recentFirstBaskets > 0) {
            $recentDelta = min(6, $recentFirstBaskets * 2);
            $score += $recentDelta;
            $breakdown[] = [
                'key'    => 'recent_fb',
                'kind'   => 'form',
                'label'  => 'Recent first baskets',
                'detail' => $recentFirstBaskets.' in L5',
                'delta'  => $recentDelta,
            ];
        }

        // ---- clamp + score-cap reconciliation row ----
        // Learned per-signal multipliers (identity until enough graded
        // games exist); each row keeps its unweighted value in `raw`.
        $breakdown = LearnedWeights::apply($breakdown, 'nba');
        if (LearnedWeights::model('nba') !== null) {
            $score = (int) round(array_sum(array_column($breakdown, 'delta')));
        }

        $rawScore = $score;
        $score = max(0, min(100, $score));
        $clampDelta = $score - $rawScore;
        if ($clampDelta !== 0) {
            $breakdown[] = [
                'key'    => 'cap',
                'kind'   => 'base',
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

        // ---- probability estimates ----
        // First-basket probability is a usage-weighted proxy, not a
        // modeled tip-off outcome. We derive it from the composite score
        // directly so the number reads honestly as "the engine's view"
        // rather than pretending we have market data. Base ~8% at
        // score 30 scaling to ~22% at elite — a starter alpha in a hot
        // spot. Capped at 25% so we never pretend first-basket is near
        // a coin flip.
        $fbProb = null;
        if ($player->isStarter) {
            $p = 0.08 + max(0.0, ($score - 30) / 70.0) * 0.17;
            $fbProb = round(max(0.05, min(0.25, $p)) * 100.0, 1);
        }

        // 20+ points probability. Volume + minutes drive this hard.
        // A 20+ ppg scorer in 32+ mpg clears 50% of the time; a 12 ppg
        // bench scorer sits near 15%. Capped at 70%.
        $twentyProb = null;
        if ($player->ppg !== null && $player->minutesPerGame !== null && $player->minutesPerGame > 0) {
            $baseline = $player->ppg / 20.0; // 1.0 at 20 ppg
            $minutesMultiplier = min(1.1, max(0.5, $player->minutesPerGame / 32.0));
            $p = $baseline * $minutesMultiplier * 0.55;
            $twentyProb = round(max(0.02, min(0.70, $p)) * 100.0, 1);
        }

        return new NbaScore(
            score:                  $score,
            tier:                   $tier,
            medal:                  null,
            firstBasketProbPercent: $fbProb,
            twentyPointProb:        $twentyProb,
            startingLineup:         $player->isStarter,
            breakdown:              $breakdown,
        );
    }
}
