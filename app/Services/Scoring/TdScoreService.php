<?php

namespace App\Services\Scoring;

use App\Services\Learning\LearnedWeights;
use App\Dtos\NflAdvancedContext;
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
        ?NflAdvancedContext $advanced = null,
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
            ['key' => 'base', 'kind' => 'base', 'label' => "Base rate ({$pos})", 'detail' => $pos.' baseline', 'delta' => (float) $base],
        ];

        // 2. Opponent defense modifier — signed lift from the position rank.
        $rank = $opponentDef?->positionRank;
        $defDelta = $this->defenseDelta($rank);
        if ($defDelta !== 0) {
            $breakdown[] = [
                'key'    => 'def_rank',
                'kind'   => 'matchup',
                'label'  => "Opponent defense (rank #{$rank})",
                'detail' => "#{$rank} vs {$pos}",
                'delta'  => (float) $defDelta,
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
                'key'    => 'form',
                'kind'   => 'form',
                'label'  => "Recent form ({$recentTd} TD L3)",
                'detail' => "{$recentTd} TD in L3",
                'delta'  => (float) $formDelta,
            ];
            $score += $formDelta;
        }

        // 4. Home advantage.
        if ($isHome) {
            $breakdown[] = [
                'key'    => 'home',
                'kind'   => 'context',
                'label'  => 'Home advantage',
                'detail' => 'Home game',
                'delta'  => (float) self::HOME_ADVANTAGE_DELTA,
            ];
            $score += self::HOME_ADVANTAGE_DELTA;
        }

        // 5. Game-script fit. The binary home-favorite proxy only runs when
        //    there is no Vegas line; with a line, applyAdvanced() grades the
        //    team total and spread instead.
        if ($gameScriptFits && $advanced?->teamImpliedPoints === null) {
            $breakdown[] = [
                'key'    => 'script',
                'kind'   => 'context',
                'label'  => 'Game script fit',
                'detail' => 'Favorable script',
                'delta'  => (float) self::GAME_SCRIPT_DELTA,
            ];
            $score += self::GAME_SCRIPT_DELTA;
        }

        // 6. Red-zone usage — season-long touches per game (targets +
        //    carries). Elite red-zone role (>=4/g) is the single biggest
        //    anytime-TD lift we have; a player with no measurable RZ role
        //    contributes nothing here. Null profile → no signal, no row.
        if ($redZone !== null && $redZone->isPlayByPlay()) {
            foreach ($this->redZoneRows($pos, $redZone) as $row) {
                $breakdown[] = $row;
                $score += (int) $row['delta'];
            }
        } elseif ($redZone !== null) {
            // Box-score proxy (play-by-play unavailable): TDs per game x 4.
            $touches = $redZone->totalRzTouches;
            $rzDelta = match (true) {
                $touches >= 4.0 => 8, // elite red-zone role
                $touches >= 2.5 => 5, // strong role
                $touches >= 1.0 => 2, // regular usage
                default          => 0,
            };
            if ($rzDelta !== 0) {
                $breakdown[] = [
                    'key'    => 'redzone',
                    'kind'   => 'role',
                    'label'  => 'Red-zone role ('.number_format($touches, 1).'/g)',
                    'detail' => number_format($touches, 1).' RZ touches/g',
                    'delta'  => (float) $rzDelta,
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
                    'key'    => 'epa',
                    'kind'   => 'matchup',
                    'label'  => 'Opponent EPA',
                    'detail' => $defenseEpa->difficultyTag,
                    'delta'  => (float) $epaDelta,
                ];
                $score += $epaDelta;
            }
        }

        if ($advanced instanceof NflAdvancedContext) {
            foreach ($this->advancedRows($pos, $advanced) as $row) {
                $breakdown[] = $row;
                $score += (int) $row['delta'];
            }
        }

        // Learned per-signal multipliers (identity until enough graded
        // games exist); each row keeps its unweighted value in `raw`.
        $breakdown = LearnedWeights::apply($breakdown, 'nfl');
        if (LearnedWeights::model('nfl') !== null) {
            $score = (int) round(array_sum(array_column($breakdown, 'delta')));
        }

        // 8. Clamp, recording the clamp so the rows reconcile with the score.
        $raw = $score;
        $score = max(0, min(100, $score));
        if ($score !== $raw) {
            $breakdown[] = [
                'key'    => 'cap',
                'kind'   => 'base',
                'label'  => 'Score cap',
                'detail' => $score > $raw ? 'Floored at 0' : 'Capped at 100',
                'delta'  => (float) ($score - $raw),
            ];
        }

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
     * Red-zone expected TDs per game a player's role implies, blending the
     * season with his last four games. Null without a sample.
     */
    public static function redZoneXtd(NflRedZoneProfile $rz): ?float
    {
        if ($rz->xtdPerGame === null || $rz->gamesPlayed < 3) {
            return null;
        }
        $recent = $rz->xtdPerGameRecent;

        return $recent !== null && $rz->gamesPlayed >= 6
            ? 0.6 * $rz->xtdPerGame + 0.4 * $recent
            : $rz->xtdPerGame;
    }

    /**
     * Red-zone strength band by position: 'elite' (about the top 10% at
     * the position), 'strong' (top quarter), or null.
     */
    public static function redZoneBand(string $pos, NflRedZoneProfile $rz): ?string
    {
        $x = self::redZoneXtd($rz);
        if ($x === null) {
            return null;
        }
        [$elite, $strong] = match (strtoupper($pos)) {
            'RB', 'FB' => [0.85, 0.55],
            'QB'       => [0.40, 0.25],
            default    => [0.26, 0.19],
        };

        return $x >= $elite ? 'elite' : ($x >= $strong ? 'strong' : null);
    }

    /**
     * Red-zone role from play-by-play: every target and carry inside the
     * 20, weighted by how often a look from that spot scores. Thresholds
     * are the 2026 season distribution (players with 6+ games): RB median
     * about 0.33 xTD/g and top 10% 0.85+, WR/TE median about 0.12 and top
     * 10% 0.26+. A player with real snaps and no red-zone role loses a
     * little.
     *
     * @return array<int, array{key:string, kind:string, label:string, detail:string, delta:float}>
     */
    private function redZoneRows(string $pos, NflRedZoneProfile $rz): array
    {
        $x = self::redZoneXtd($rz);
        if ($x === null) {
            return [];
        }
        $delta = match ($pos) {
            'RB', 'FB' => $x >= 0.85 ? 9 : ($x >= 0.55 ? 6 : ($x >= 0.33 ? 3 : ($x < 0.12 && $rz->gamesPlayed >= 4 ? -3 : 0))),
            'QB'       => $x >= 0.40 ? 6 : ($x >= 0.25 ? 3 : 0),
            default    => $x >= 0.26 ? 7 : ($x >= 0.19 ? 4 : ($x >= 0.11 ? 2 : ($x < 0.04 && $rz->gamesPlayed >= 4 ? -2 : 0))),
        };
        if ($delta === 0) {
            return [];
        }

        $parts = [number_format($x, 2).' RZ xTD/g'];
        if ($rz->xtdShare !== null && $rz->xtdShare > 0) {
            $parts[] = (int) round($rz->xtdShare * 100).'% of team RZ looks';
        }
        if ($rz->glPerGame !== null && $rz->glPerGame >= 0.3) {
            $parts[] = number_format($rz->glPerGame, 1).' inside-10/g';
        }

        return [[
            'key'    => 'redzone',
            'kind'   => 'role',
            'label'  => $delta > 0 ? 'Red-zone role' : 'No red-zone role',
            'detail' => implode(' · ', $parts),
            'delta'  => (float) $delta,
        ]];
    }

    /**
     * Role, environment and matchup rows from nflverse usage, Vegas,
     * kickoff weather and the opponent injury report. Thresholds come
     * from the 2026 season distribution (players with 6+ games).
     *
     * @return array<int, array{key:string, kind:string, label:string, detail:string, delta:float}>
     */
    private function advancedRows(string $pos, NflAdvancedContext $a): array
    {
        $rows = [];
        $add = static function (string $key, string $kind, string $label, string $detail, int $delta) use (&$rows): void {
            if ($delta !== 0) {
                $rows[] = ['key' => $key, 'kind' => $kind, 'label' => $label, 'detail' => $detail, 'delta' => (float) $delta];
            }
        };
        $league = $a->league;
        $isPassCatcher = in_array($pos, ['WR', 'TE'], true);
        $sample = ($a->gamesPlayed ?? 0) >= 3;

        // Role: the share of the offense that runs through this player.
        if ($sample && $pos === 'WR' && $a->wopr !== null) {
            $delta = $a->wopr >= 0.60 ? 6 : ($a->wopr >= 0.45 ? 3 : ($a->wopr <= 0.15 ? -4 : 0));
            $add('role', 'role', 'Target role (WOPR)', number_format($a->wopr, 2).' WOPR', $delta);
        } elseif ($sample && $pos === 'TE' && $a->wopr !== null) {
            $delta = $a->wopr >= 0.40 ? 5 : ($a->wopr >= 0.28 ? 2 : ($a->wopr <= 0.08 ? -3 : 0));
            $add('role', 'role', 'Target role (WOPR)', number_format($a->wopr, 2).' WOPR', $delta);
        } elseif ($sample && $pos === 'RB' && $a->carryShare !== null) {
            $delta = $a->carryShare >= 0.55 ? 6 : ($a->carryShare >= 0.40 ? 3 : ($a->carryShare <= 0.15 ? -4 : 0));
            $add('role', 'role', 'Backfield share', (int) round($a->carryShare * 100).'% of team carries', $delta);
            if (($a->targetShare ?? 0) >= 0.12) {
                $add('rb_targets', 'role', 'Receiving back', (int) round($a->targetShare * 100).'% target share', 2);
            }
        }

        // Depth of target: deep and end-zone targets convert to TDs more
        // often than checkdowns. Only meaningful with real volume.
        if ($pos === 'WR' && $a->adot !== null && ($a->targetsPerGame ?? 0) >= 5) {
            $delta = $a->adot >= 13.5 ? 2 : ($a->adot <= 8.0 ? -2 : 0);
            $add('adot', 'role', 'Target depth', number_format($a->adot, 1).' aDOT', $delta);
        }

        // Role trend: last 3 games against the season.
        if (($a->gamesPlayed ?? 0) >= 5) {
            if ($pos === 'RB' && $a->oppShareL3 !== null && $a->oppShare !== null) {
                $diff = $a->oppShareL3 - $a->oppShare;
                $delta = $diff >= 0.06 ? 3 : ($diff <= -0.06 ? -3 : 0);
                $add('trend', 'role', $delta > 0 ? 'Role rising' : 'Role shrinking', sprintf('%+d pts opportunity share L3', (int) round($diff * 100)), $delta);
            } elseif ($isPassCatcher && $a->targetShareL3 !== null && $a->targetShare !== null) {
                $diff = $a->targetShareL3 - $a->targetShare;
                $delta = $diff >= 0.05 ? 3 : ($diff <= -0.05 ? -3 : 0);
                $add('trend', 'role', $delta > 0 ? 'Role rising' : 'Role shrinking', sprintf('%+d pts target share L3', (int) round($diff * 100)), $delta);
            }
        }

        // Volume of the whole game: more snaps, more scoring chances.
        if ($a->teamPlaysPerGame !== null && isset($league['plays_per_game'])) {
            $pace = $a->oppPlaysPerGame !== null ? ($a->teamPlaysPerGame + $a->oppPlaysPerGame) / 2 : $a->teamPlaysPerGame;
            $delta = max(-3, min(3, (int) round(($pace - $league['plays_per_game']) / 2)));
            $add('pace', 'context', 'Game pace', number_format($pace, 1).' plays/g', $delta);
        }

        // Ground game matchup for runners: this team's rushing efficiency
        // plus what the defense gives up, both against league average.
        if (in_array($pos, ['RB', 'QB'], true) && $a->teamRushEpa !== null && $a->oppRushEpaAllowed !== null
            && isset($league['rush_epa'], $league['rush_epa_allowed'])) {
            $edge = ($a->teamRushEpa - $league['rush_epa']) + ($a->oppRushEpaAllowed - $league['rush_epa_allowed']);
            $delta = $edge >= 0.08 ? 4 : ($edge >= 0.04 ? 2 : ($edge <= -0.08 ? -4 : ($edge <= -0.04 ? -2 : 0)));
            $add('rush_matchup', 'matchup', 'Run-game matchup', sprintf('%+.2f EPA/carry edge', $edge), $delta);
        }

        // Vegas: team total is the market's own TD expectation.
        if ($a->teamImpliedPoints !== null) {
            $p = $a->teamImpliedPoints;
            $delta = $p >= 27.5 ? 6 : ($p >= 24.0 ? 3 : ($p <= 17.0 ? -5 : ($p <= 20.0 ? -2 : 0)));
            $add('implied', 'context', 'Team implied points', number_format($p, 1).' pts', $delta);
        }
        if ($a->teamSpread !== null) {
            $s = $a->teamSpread;
            $delta = 0;
            if ($pos === 'RB') {
                $delta = $s <= -6.5 ? 3 : ($s >= 6.5 ? -2 : 0);
            } elseif ($isPassCatcher) {
                $delta = $s >= 6.5 ? 2 : 0;
            }
            $add('spread', 'context', $s < 0 ? 'Favored script' : 'Catch-up script', sprintf('%+.1f spread', $s), $delta);
        }

        // Weather at kickoff (outdoor only; null indoors).
        if ($a->windMph !== null && $a->windMph >= 15) {
            $delta = in_array($pos, ['WR', 'TE', 'QB'], true)
                ? ($a->windMph >= 20 ? -6 : -3)
                : 1;
            $add('wind', 'context', 'Wind', (int) round($a->windMph).' mph at kickoff', $delta);
        }
        if ($a->precipMm !== null && $a->precipMm >= 1.0 && in_array($pos, ['WR', 'TE', 'QB'], true)) {
            $add('precip', 'context', 'Precipitation', number_format($a->precipMm, 1).' mm/h at kickoff', -2);
        }

        // Vacated opportunity: a teammate who was part of the recent usage
        // is out, and this player inherits a share of his targets/carries.
        // Opportunity drives TDs more than any efficiency stat.
        $gain = $pos === 'RB' ? $a->vacatedCarryShare + 0.5 * $a->vacatedTargetShare : $a->vacatedTargetShare;
        if ($gain > 0) {
            $delta = $pos === 'RB'
                ? ($gain >= 0.20 ? 6 : ($gain >= 0.10 ? 3 : ($gain >= 0.05 ? 1 : 0)))
                : ($gain >= 0.08 ? 5 : ($gain >= 0.04 ? 2 : ($gain >= 0.02 ? 1 : 0)));
            $what = $pos === 'RB' && $a->vacatedCarryShare >= $a->vacatedTargetShare
                ? sprintf('+%d%% of carries', (int) round($a->vacatedCarryShare * 100))
                : sprintf('+%d%% of targets', (int) round($a->vacatedTargetShare * 100));
            $add('vacated', 'role', 'Opportunity up', $what.($a->vacatedFrom !== '' ? ' with '.$a->vacatedFrom.' out' : ''), $delta);
        }

        if ($isPassCatcher && $a->oppKeyDbsOut > 0) {
            $add('secondary', 'matchup', 'Secondary banged up', $a->oppKeyDbsOut.' regular DB'.($a->oppKeyDbsOut > 1 ? 's' : '').' out', $a->oppKeyDbsOut >= 2 ? 3 : 1);
        }

        return $rows;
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
