<?php

declare(strict_types=1);

namespace App\Services\Scoring;

use App\Services\Learning\LearnedWeights;
use App\Dtos\GoalieContext;
use App\Dtos\GoalScore;
use App\Dtos\NhlAdvancedContext;
use App\Dtos\NhlLineChemistry;
use App\Dtos\SkaterProfile;

/**
 * Compute an anytime-goal composite score (0-100) for a skater on
 * tonight's slate. Mirrors HrScoreService + TdScoreService in shape.
 *
 * Signals, in breakdown order:
 *   base, shot volume, high-danger chances, individual xG, goal rate,
 *   PP role, PP matchup, zone deployment, opposing goalie (GSAx + zone
 *   save% when MoneyPuck has him, season SV% tag otherwise), goalie
 *   fatigue, opponent shot suppression, game pace, Vegas team total,
 *   home ice, recent form, finishing luck, line chemistry, skater fatigue.
 *
 * Every breakdown row carries `key` (stable id) and `kind`
 * (base | role | matchup | form | context) so PickInsightService can
 * phrase a verdict and tell volume-driven picks from matchup-driven ones.
 *
 * Tier cuts: elite ≥ 60, target ≥ 48, watch ≥ 36, avoid < 36.
 */
final class GoalScoreService
{
    private const BASE_FORWARD = 32;
    private const BASE_DEFENSE = 14;

    private const ELITE  = 60;
    private const TARGET = 48;
    private const WATCH  = 36;

    // Power-play TOI/game thresholds in seconds.
    private const PP1_SECONDS = 180.0;
    private const PP2_SECONDS = 60.0;

    // Forward medians from MoneyPuck 2026-27 (skaters with 10+ GP).
    private const FWD_HD_MEDIAN  = 0.16;
    private const FWD_IXG_MEDIAN = 0.20;
    private const DEF_HD_MEDIAN  = 0.03;
    private const DEF_IXG_MEDIAN = 0.06;

    public function compute(
        SkaterProfile $skater,
        ?GoalieContext $opposingGoalie,
        ?float $teamImpliedGoals,
        bool $isHome,
        ?int $recentGoalsL5 = null,
        ?NhlLineChemistry $lineChemistry = null,
        ?NhlAdvancedContext $advanced = null,
    ): GoalScore {
        $rows = [];
        $add = static function (string $key, string $kind, string $label, string $detail, int $delta) use (&$rows): void {
            if ($delta === 0 && $key !== 'base') {
                return;
            }
            $rows[] = ['key' => $key, 'kind' => $kind, 'label' => $label, 'detail' => $detail, 'delta' => $delta];
        };

        $pos = strtoupper(trim($skater->position));
        $isDefense = $pos === 'D';
        $adv = $advanced;
        $league = $adv?->league ?? [];
        $hasShotQuality = $adv?->ixgPerGame !== null && ($adv->gamesPlayed ?? 0) >= 3;

        $add('base', 'base', 'Position base', $pos.' baseline', $isDefense ? self::BASE_DEFENSE : self::BASE_FORWARD);

        // Raw volume. Half weight once shot-quality data exists, because a
        // point shot from 60 feet counts the same as a slot rebound here.
        if ($skater->shotsPerGame !== null) {
            $raw = ($skater->shotsPerGame - 2.3) * 8.0;
            $delta = $hasShotQuality
                ? max(-5, min(9, (int) round($raw / 2)))
                : max(-10, min(18, (int) round($raw)));
            $add('shots', 'role', 'Shots per game', number_format($skater->shotsPerGame, 1).' SH/g', $delta);
        }

        if ($hasShotQuality) {
            if ($adv->hdShotsPerGame !== null) {
                $delta = $isDefense
                    ? max(-1, min(3, (int) round(($adv->hdShotsPerGame - self::DEF_HD_MEDIAN) * 40)))
                    : max(-3, min(9, (int) round(($adv->hdShotsPerGame - self::FWD_HD_MEDIAN) * 30)));
                $add('hd', 'role', 'High-danger chances', number_format($adv->hdShotsPerGame, 2).' HD shots/g', $delta);
            }
            $delta = $isDefense
                ? max(-2, min(5, (int) round(($adv->ixgPerGame - self::DEF_IXG_MEDIAN) * 40)))
                : max(-4, min(10, (int) round(($adv->ixgPerGame - self::FWD_IXG_MEDIAN) * 40)));
            $add('ixg', 'role', 'Expected goals', number_format($adv->ixgPerGame, 2).' ixG/g', $delta);
        } elseif ($skater->xgPerGame !== null) {
            $delta = $skater->xgPerGame >= 0.6 ? 4 : ($skater->xgPerGame <= 0.2 ? -3 : 0);
            $add('ixg', 'role', 'Expected goals', number_format($skater->xgPerGame, 2).' xG/g', $delta);
        }

        // Goal rate. Halved when ixG is present: goals are the noisy
        // outcome, ixG is the repeatable process behind them.
        if ($skater->goalsPerGame !== null) {
            $raw = max(-8, min(18, (int) round($skater->goalsPerGame * 40.0 - 4.0)));
            $add('goals', 'role', 'Goals per game', number_format($skater->goalsPerGame, 2).' G/g', $hasShotQuality ? (int) round($raw / 2) : $raw);
        }

        // The NHL landing feed stopped carrying PP ice time; MoneyPuck's
        // 5-on-4 time fills in. 5-on-4 alone excludes 5-on-3 and 4-on-3, so
        // its PP1 bar is lower (~5 skaters a team clear 150s/g).
        $ppRole = $skater->ppTime !== null
            ? $this->ppRoleFor($skater->ppTime)
            : $this->ppRoleFor($adv?->ppToiPerGame, 150.0);

        // Last-5 PP time (all strengths) overrides the season role when it
        // clearly disagrees: coaches reshuffle units and the season average
        // takes weeks to notice.
        $ppNote = '';
        if ($adv !== null && $adv->recentPpToiPerGame !== null && (int) $adv->recentGames >= 3) {
            $recentPp = $adv->recentPpToiPerGame;
            // Recent time counts 5-on-3s and season time is 5-on-4 only, so a
            // promotion needs a clear jump, not a borderline season figure.
            $seasonPp = $skater->ppTime ?? $adv->ppToiPerGame;
            if ($ppRole !== 'PP1' && $recentPp >= 150 && ($seasonPp === null || $recentPp - $seasonPp >= 60)) {
                $ppRole = 'PP1';
                $ppNote = ', promoted ('.self::mmss($recentPp).' PP last '.$adv->recentGames.')';
            } elseif ($ppRole === 'PP1' && $recentPp < 60) {
                $ppRole = $recentPp >= 25 ? 'PP2' : null;
                $ppNote = ', dropped ('.self::mmss($recentPp).' PP last '.$adv->recentGames.')';
            } elseif ($ppRole === null && $recentPp >= 75) {
                $ppRole = 'PP2';
                $ppNote = ', new to the PP';
            }
        }
        if ($ppRole === 'PP1') {
            $add('pp', 'role', 'Power play role', 'PP1 unit'.$ppNote, 8);
        } elseif ($ppRole === 'PP2') {
            $add('pp', 'role', 'Power play role', 'PP2 unit'.$ppNote, 3);
        } elseif ($ppNote !== '') {
            $add('pp', 'role', 'Power play role', 'Off the PP'.$ppNote, -3);
        }

        // Ice-time trend: last 5 games against his season average. Minutes
        // move before the season numbers do (line promotions, demotions,
        // playing hurt). Needs a real season baseline and 3+ recent games.
        if ($adv !== null && $adv->recentToiPerGame !== null && $adv->seasonToiPerGame !== null
            && (int) $adv->recentGames >= 3 && (int) $adv->gamesPlayed >= 10) {
            $diff = $adv->recentToiPerGame - $adv->seasonToiPerGame;
            $delta = match (true) {
                $diff >= 150  => 5,
                $diff >= 90   => 3,
                $diff <= -150 => -5,
                $diff <= -90  => -3,
                default       => 0,
            };
            if ($isDefense) {
                $delta = (int) round($delta / 2);
            }
            $add('toi_trend', 'role', 'Ice-time trend',
                self::mmss($adv->recentToiPerGame).' last '.$adv->recentGames.' vs '.self::mmss($adv->seasonToiPerGame).' season', $delta);
        }

        // PP matchup only matters for players who actually skate on it.
        if ($ppRole !== null && $adv !== null) {
            if ($adv->oppPkMinPerGame !== null && isset($league['pk_min_per_game'])) {
                $diff = $adv->oppPkMinPerGame - $league['pk_min_per_game'];
                $delta = $diff >= 0.4 ? 2 : ($diff <= -0.4 ? -2 : 0);
                $add('pp_chances', 'matchup', 'Opponent discipline', number_format($adv->oppPkMinPerGame, 1).' PK min/g', $delta);
            }
            if ($adv->oppPkXgaPer60 !== null && isset($league['pk_xga_per_60']) && $league['pk_xga_per_60'] > 0) {
                $ratio = $adv->oppPkXgaPer60 / $league['pk_xga_per_60'];
                $delta = $ratio >= 1.15 ? 3 : ($ratio <= 0.85 ? -2 : 0);
                if ($ppRole === 'PP2') {
                    $delta = (int) round($delta / 2);
                }
                $add('pk_quality', 'matchup', 'Opponent penalty kill', number_format($adv->oppPkXgaPer60, 1).' xGA/60 on PK', $delta);
            }
        }

        if (! $isDefense && $adv?->ozsPct !== null && ($adv->gamesPlayed ?? 0) >= 5) {
            $delta = $adv->ozsPct >= 0.70 ? 2 : ($adv->ozsPct <= 0.35 ? -2 : 0);
            $add('ozs', 'role', 'Zone deployment', (int) round($adv->ozsPct * 100).'% O-zone starts', $delta);
        }

        // Opposing goalie. GSAx (goals saved above expected) separates a
        // goalie who faces easy shots from one who actually stops hard
        // ones, so it replaces the raw SV% tag whenever it's available.
        if ($adv?->goalieGsaxPerGame !== null) {
            $delta = max(-8, min(8, (int) round(-$adv->goalieGsaxPerGame * 12)));
            $add('goalie', 'matchup', 'Opposing goalie', $this->goalieDetail($opposingGoalie, sprintf('%+.2f GSAx/g', $adv->goalieGsaxPerGame)), $delta);

            // Zone weakness: forwards shoot from the slot, defensemen from
            // the point, so each is matched to the goalie's save% there.
            if (! $isDefense && $adv->goalieHdSv !== null && isset($league['hd_sv'])) {
                $delta = max(-3, min(3, (int) round(($league['hd_sv'] - $adv->goalieHdSv) * 30)));
                $add('goalie_zone', 'matchup', 'Goalie in close', number_format($adv->goalieHdSv, 3).' HD SV%', $delta);
            } elseif ($isDefense && $adv->goalieLdMdSv !== null && isset($league['ldmd_sv'])) {
                $delta = max(-2, min(2, (int) round(($league['ldmd_sv'] - $adv->goalieLdMdSv) * 150)));
                $add('goalie_zone', 'matchup', 'Goalie from distance', number_format($adv->goalieLdMdSv, 3).' low/mid SV%', $delta);
            }
        } elseif ($opposingGoalie !== null) {
            $delta = match ($opposingGoalie->tag) {
                'ATTACK' => 10,
                'TARGET' => 5,
                'AVOID'  => -8,
                default  => 0,
            };
            $add('goalie', 'matchup', 'Opposing goalie', $this->goalieDetail($opposingGoalie, $opposingGoalie->tag), $delta);
        }

        if ($opposingGoalie?->isBackToBack === true) {
            $add('goalie_b2b', 'matchup', 'Goalie fatigue', 'B2B start', 4);
        }

        // Goalie form: GSAx per start over his last 8 against his season
        // rate (or league average when he has no season baseline). Shrunk by
        // n / (n + 8): eight starts of GSAx are roughly half signal.
        if ($adv !== null && $adv->goalieRecentGsaxPerGame !== null && (int) $adv->goalieRecentStarts >= 5) {
            $n = (int) $adv->goalieRecentStarts;
            $season = $adv->goalieGsaxPerGame ?? 0.0;
            $diff = ($adv->goalieRecentGsaxPerGame - $season) * $n / ($n + 8);
            $delta = match (true) {
                $diff <= -0.6  => 5,
                $diff <= -0.35 => 3,
                $diff >= 0.6   => -5,
                $diff >= 0.35  => -3,
                default        => 0,
            };
            $add('goalie_form', 'matchup', 'Goalie form',
                $this->goalieDetail($opposingGoalie, sprintf('%+.2f GSAx/g last %d vs %+.2f season', $adv->goalieRecentGsaxPerGame, $n, $season)), $delta);
        }

        if ($adv?->oppXgaPerGame !== null && isset($league['xga_per_game'])) {
            $delta = max(-4, min(4, (int) round(($adv->oppXgaPerGame - $league['xga_per_game']) * 8)));
            $add('opp_def', 'matchup', 'Opponent defense', number_format($adv->oppXgaPerGame, 2).' xGA/g allowed', $delta);
        }

        if ($adv?->gamePace !== null && isset($league['pace'])) {
            $delta = max(-2, min(2, (int) round(($adv->gamePace - $league['pace']) / 3)));
            $add('pace', 'context', 'Game pace', number_format($adv->gamePace, 0).' shot attempts/g', $delta);
        }

        if ($teamImpliedGoals !== null) {
            $delta = max(-6, min(10, (int) round(($teamImpliedGoals - 3.0) * 4.0)));
            $add('implied', 'context', 'Team implied goals', number_format($teamImpliedGoals, 1).' goals', $delta);
        }

        if ($isHome) {
            $add('home', 'context', 'Home ice', 'Home game', 2);
        }

        // Recent chance quality (play-by-play xG, last 10) against his
        // season xG. Shrunk toward zero by sample (n / (n + 5)) because ten
        // games of xG still carry real noise. When this exists it is the
        // better read on form, so the goals-based form row is halved.
        $hasChanceTrend = false;
        if ($adv !== null && $adv->recentIxgPerGame !== null && $adv->ixgPerGame !== null
            && (int) $adv->recentIxgGames >= 6 && (int) $adv->gamesPlayed >= 15 && $adv->ixgPerGame > 0) {
            $hasChanceTrend = true;
            $n = (int) $adv->recentIxgGames;
            $diff = ($adv->recentIxgPerGame - $adv->ixgPerGame) * $n / ($n + 5);
            $ratio = $adv->recentIxgPerGame / $adv->ixgPerGame;
            $delta = match (true) {
                $diff >= 0.08 && $ratio >= 1.35  => 4,
                $diff >= 0.05 && $ratio >= 1.2   => 2,
                $diff <= -0.08 && $ratio <= 0.7  => -4,
                $diff <= -0.05 && $ratio <= 0.8  => -2,
                default                          => 0,
            };
            if ($isDefense) {
                $delta = (int) round($delta / 2);
            }
            $add('chance_trend', 'form', 'Recent chances',
                number_format($adv->recentIxgPerGame, 2).' xG/g last '.$n.' vs '.number_format($adv->ixgPerGame, 2).' season', $delta);
        }

        if ($recentGoalsL5 !== null && $recentGoalsL5 >= 2) {
            $formDelta = min(8, $recentGoalsL5 * 2);
            $add('form', 'form', 'Recent form', $recentGoalsL5.' G in L5', $hasChanceTrend ? (int) round($formDelta / 2) : $formDelta);
        }

        // Finishing luck. A skater scoring far above his chances regresses;
        // one far below them is getting the looks and is due. The 1.6x bar
        // leaves elite finishers alone (McDavid-types beat xG by ~1.4x
        // every season) and catches genuine heaters.
        if ($adv?->goalsAboveExpected !== null && ($adv->gamesPlayed ?? 0) >= 15) {
            $gax = $adv->goalsAboveExpected;
            $ixgTotal = ($adv->ixgPerGame ?? 0) * $adv->gamesPlayed;
            if ($gax >= 5 && $ixgTotal > 0 && ($ixgTotal + $gax) / $ixgTotal >= 1.6) {
                $add('finish_hot', 'form', 'Finishing above expected', sprintf('%+.1f G vs xG', $gax), -3);
            } elseif ($gax <= -3) {
                $add('finish_due', 'form', 'Finishing below expected', sprintf('%+.1f G vs xG', $gax), 3);
            }
        }

        if ($lineChemistry instanceof NhlLineChemistry) {
            $delta = match ($lineChemistry->chemistryTag) {
                'ELITE'  => 4,
                'STRONG' => 2,
                'COLD'   => -3,
                default  => 0,
            };
            $add('chemistry', 'form', 'Line chemistry', $lineChemistry->chemistryTag, $delta);
        }

        if ($adv?->skaterTeamBackToBack === true) {
            $add('skater_b2b', 'context', 'Skater fatigue', 'Team played last night', -2);
        }

        // Learned per-signal multipliers (identity until enough graded
        // games exist); each row keeps its unweighted value in `raw`.
        $rows = LearnedWeights::apply($rows, 'nhl');

        $raw = array_sum(array_column($rows, 'delta'));
        $score = max(0, min(100, $raw));
        if ($score !== $raw) {
            $rows[] = [
                'key' => 'cap', 'kind' => 'base', 'label' => 'Score cap',
                'detail' => $score > $raw ? 'Floored at 0' : 'Capped at 100',
                'delta' => $score - $raw,
            ];
        }

        $tier = match (true) {
            $score >= self::ELITE  => 'elite',
            $score >= self::TARGET => 'target',
            $score >= self::WATCH  => 'watch',
            default                => 'avoid',
        };

        return new GoalScore(
            score:        $score,
            tier:         $tier,
            medal:        null,
            recentGoals:  $recentGoalsL5,
            shotsPerGame: $skater->shotsPerGame,
            goalieTag:    $opposingGoalie?->tag ?? 'NEUTRAL',
            ppRole:       $ppRole,
            breakdown:    $rows,
        );
    }

    private function goalieDetail(?GoalieContext $goalie, string $suffix): string
    {
        return $goalie?->name ? $goalie->name.' · '.$suffix : $suffix;
    }

    private static function mmss(float $seconds): string
    {
        $s = (int) round($seconds);
        return intdiv($s, 60).':'.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT);
    }

    private function ppRoleFor(?float $ppSeconds, float $pp1Seconds = self::PP1_SECONDS): ?string
    {
        if ($ppSeconds === null) {
            return null;
        }
        if ($ppSeconds >= $pp1Seconds) {
            return 'PP1';
        }
        if ($ppSeconds >= self::PP2_SECONDS) {
            return 'PP2';
        }
        return null;
    }
}
