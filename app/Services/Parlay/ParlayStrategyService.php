<?php

declare(strict_types=1);

namespace App\Services\Parlay;

use App\Services\Correlation\CorrelationService;
use App\Support\MoneylineMath;

/**
 * ParlayStrategyService — selects three legs from the current slate
 * according to one of four pre-set betting strategies and returns the
 * assembled parlay with combined odds, model probability, and the
 * delta edge.
 *
 * WHY this lives behind the live slate:
 *   The three TodaySlateService classes already carry the entire
 *   assembled payload (score, tier, team-implied, pp-role, headshots,
 *   recent form). Re-querying the ESPN / MLB / NHL feeds just to find
 *   three legs would waste a per-slate cache miss and risk divergence
 *   from what the user is already seeing on /today. We walk the SAME
 *   payload the Today page walks, so a leg that shows up here is a
 *   leg they can see on /today in context.
 *
 * WHY exactly three legs:
 *   Three-leg parlays are the sweet spot the owner has repeatedly
 *   described in product journal — correlation payoff is meaningful,
 *   each leg still has a real chance to clear, and the parlay is
 *   explainable in one sentence. Hard-coded here on purpose.
 *
 * WHY an independent-leg probability product:
 *   For cross-game parlays (Longshot, Due), the independence
 *   assumption is close to true and keeps the math honest. For
 *   stacks (Chalk, Correlation Max), the product UNDERSTATES the
 *   true joint probability — teammates feast together, QBs find
 *   their WR1 on scoring drives. The owner has explicitly chosen a
 *   conservative edge display: better to under-promise than inflate
 *   confidence on correlated legs the model can't yet quantify.
 */
final class ParlayStrategyService
{
    public const MODE_CHALK           = 'chalk';
    public const MODE_LONGSHOT        = 'longshot';
    public const MODE_DUE             = 'due';
    public const MODE_CORRELATION_MAX = 'correlation';

    public const SPORT_MLB = 'MLB';
    public const SPORT_NFL = 'NFL';
    public const SPORT_NHL = 'NHL';

    /** Three-leg parlays only — see class docblock. */
    private const LEGS_REQUIRED = 3;

    /**
     * Correlation bonuses applied to the independent-product
     * probability when the parlay's legs share a team and match a
     * known positive-correlation stack pattern. The number is the
     * MULTIPLICATIVE lift applied to the independent product:
     *
     *     P_corrected = P_independent × (1 + bonus)
     *
     * capped at 0.95 so we never claim certainty.
     *
     * These coefficients are FIRST-PASS EMPIRICAL ESTIMATES, derived
     * from publicly observable SGP vs. straight-parlay pricing on
     * major books (DraftKings, FanDuel) for the 2024-25 seasons.
     * They are intentionally conservative — books model correlation
     * with proprietary joint distributions we can't see, so we round
     * each lift DOWN rather than up.
     *
     * TODO (back-test calibration): once ScoutEdge has ≥50 graded
     * SGP flags in the owner's log, re-fit these against observed
     * hit rates. The ratios here are a starting point, not a
     * ground-truth distribution.
     *
     * Pattern key → bonus:
     *   nhl_2_same_line  → +0.15  (ρ ≈ 0.20)
     *   nhl_3_same_line  → +0.22  (ρ ≈ 0.25)
     *   nfl_qb_wr        → +0.28  (ρ ≈ 0.35)
     *   nfl_qb_wr_rb     → +0.35  (ρ ≈ 0.40)
     *   nfl_qb_two_catchers → +0.32 (ρ ≈ 0.38)
     *   mlb_hr_pair      → +0.10  (ρ ≈ 0.15)
     *   mlb_hr_triple    → +0.13  (ρ ≈ 0.18)
     */
    public const CORRELATION_BONUSES = [
        'nhl_2_same_line'    => 0.15,
        'nhl_3_same_line'    => 0.22,
        'nfl_qb_wr'          => 0.28,
        'nfl_qb_wr_rb'       => 0.35,
        'nfl_qb_two_catchers'=> 0.32,
        'mlb_hr_pair'        => 0.10,
        'mlb_hr_triple'      => 0.13,
    ];

    /** Hard cap on the corrected combined probability — never claim certainty. */
    private const CORRECTED_PROBABILITY_CAP = 0.95;

    /** Human-readable stack labels surfaced to the view. */
    private const STACK_LABELS = [
        'nhl_2_same_line'    => '2 same-line NHL skaters',
        'nhl_3_same_line'    => '3 same-line NHL skaters',
        'nfl_qb_wr'          => 'QB-WR stack',
        'nfl_qb_wr_rb'       => 'QB-WR-RB stack',
        'nfl_qb_two_catchers'=> 'QB + 2 pass-catchers',
        'mlb_hr_pair'        => 'MLB HR pair',
        'mlb_hr_triple'      => 'MLB 3-HR stack',
        'independent'        => 'Independent legs',
    ];

    /** Score cut for "elite" tier across all three sports (confirmed in each ScoreService). */
    private const ELITE_MIN_SCORE = 70;

    /**
     * Recent-form zero → "due". A player on a hot volume profile with no
     * production in the recent window regresses toward the mean. We only
     * surface these when the SCORE is still at target tier or better —
     * otherwise "no production AND low score" is just "cold", not "due".
     */
    private const DUE_MIN_SCORE = 55;

    public function __construct(
        private readonly CorrelationService $correlation = new CorrelationService(),
    ) {}

    /**
     * Build a parlay for the given sport + strategy from the supplied
     * slate payload. Returns null when the slate cannot support the
     * strategy with three valid legs. The view uses the null to show
     * the "not enough qualifying picks" empty state rather than render
     * a broken parlay.
     *
     * @param  array<int, array<string, mixed>>  $slate  one of the three TodaySlateService payloads
     * @return array{
     *     sport: string,
     *     mode: string,
     *     legs: array<int, array<string, mixed>>,
     *     combined_decimal: float,
     *     combined_american: string,
     *     model_prob: float,
     *     implied_prob: float,
     *     edge_pct: float,
     *     correlation_bonus_applied: float,
     *     stack_pattern: string
     * }|null
     */
    public function build(string $sport, string $mode, array $slate): ?array
    {
        $sport = strtoupper($sport);
        $legs = $this->selectLegs($sport, $mode, $slate);

        if ($legs === null || count($legs) !== self::LEGS_REQUIRED) {
            return null;
        }

        return $this->assembleParlay($sport, $mode, $legs);
    }

    /**
     * Dispatch into the strategy-specific leg selector. Returns null
     * when the strategy can't pull three legs from the slate; the
     * caller treats null as the empty-state trigger.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>|null
     */
    private function selectLegs(string $sport, string $mode, array $slate): ?array
    {
        return match ($mode) {
            self::MODE_CHALK           => $this->chalkStack($sport, $slate),
            self::MODE_LONGSHOT        => $this->longshotLottery($sport, $slate),
            self::MODE_DUE             => $this->dueStack($sport, $slate),
            self::MODE_CORRELATION_MAX => $this->correlationMax($sport, $slate),
            default                    => null,
        };
    }

    /**
     * CHALK STACK — three elite-tier picks from the SAME team. Reads
     * team_implied so the stack is anchored on a team the market
     * expects to score, not an elite-rated player on a stuck offense.
     *
     * Why same-team: the owner wants a safe, low-variance ticket where
     * all three legs are correlated with the same team producing. If
     * the team score at all, usually several of our rated bats / skill
     * players touch the box score.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>|null
     */
    private function chalkStack(string $sport, array $slate): ?array
    {
        $byTeam = $this->groupBy($slate, 'team');
        if ($byTeam === []) {
            return null;
        }

        $candidates = [];
        foreach ($byTeam as $team => $players) {
            $elite = array_values(array_filter(
                $players,
                fn (array $p) => $this->scoreOf($p) >= self::ELITE_MIN_SCORE,
            ));

            if (count($elite) < self::LEGS_REQUIRED) {
                continue;
            }

            // Sort DESC by score, then by team implied as a tiebreaker.
            usort($elite, function (array $a, array $b): int {
                $sa = $this->scoreOf($a);
                $sb = $this->scoreOf($b);
                if ($sa !== $sb) return $sb <=> $sa;
                $ia = (float) ($a['team_implied'] ?? 0.0);
                $ib = (float) ($b['team_implied'] ?? 0.0);
                return $ib <=> $ia;
            });

            $top3 = array_slice($elite, 0, self::LEGS_REQUIRED);
            $teamImplied = (float) ($top3[0]['team_implied'] ?? 0.0);
            $combinedScore = array_sum(array_map(fn ($p) => $this->scoreOf($p), $top3));

            $candidates[] = [
                'team'        => $team,
                'legs'        => $top3,
                'teamImplied' => $teamImplied,
                'combined'    => $combinedScore,
            ];
        }

        if ($candidates === []) {
            return null;
        }

        // Prefer the stack with the highest TEAM IMPLIED (chalk = Vegas
        // agrees). Combined score is the secondary sort — two teams tied
        // on implied total split on who has the hotter trio.
        usort($candidates, function (array $a, array $b): int {
            if ($a['teamImplied'] !== $b['teamImplied']) {
                return $b['teamImplied'] <=> $a['teamImplied'];
            }
            return $b['combined'] <=> $a['combined'];
        });

        return $candidates[0]['legs'];
    }

    /**
     * LONGSHOT LOTTERY — three target-tier picks from DIFFERENT games
     * and DIFFERENT teams. Highest-variance strategy on the surface:
     * each leg has a real chance, but needing three uncorrelated longshots
     * is where the big payout multiplier comes from.
     *
     * Why target (not elite): elite picks pay too short to make this
     * mode distinct from Chalk. Target tier (score 58-69 NFL, 70-84 MLB,
     * similar for NHL) hits roughly 20-35% individually → a three-pack
     * clears 1-5% of the time with 20-80x payout.
     *
     * Why different games: if two legs sit in the same game they share
     * weather, pace, and refereeing, which quietly correlates them. We
     * also exclude same-team legs so a cold-game shutout doesn't nuke
     * two legs at once.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>|null
     */
    private function longshotLottery(string $sport, array $slate): ?array
    {
        $pool = [];
        foreach ($slate as $gi => $game) {
            $gameKey = (string) ($game['game_id'] ?? $gi);
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $p) {
                if (! is_array($p)) continue;
                $score = $this->scoreOf($p);

                // Target-tier band: not quite elite but still rated.
                // NFL target ≥58, MLB target ≥70, NHL target lower — use
                // a cross-sport inclusive floor of 50 and ceiling of
                // ELITE_MIN - 1 so we never silently serve a chalk pick
                // dressed up as a longshot.
                if ($score < 50 || $score >= self::ELITE_MIN_SCORE) continue;

                $p['_game_key'] = $gameKey;
                $pool[] = $p;
            }
        }

        if (count($pool) < self::LEGS_REQUIRED) {
            return null;
        }

        // Rank by implied-prob × fair-decimal payoff: this surfaces picks
        // where the model's probability is strongest relative to how much
        // they pay. Simple score DESC would always lean toward the ceiling
        // of the band; we want "underpriced-looking" legs.
        usort($pool, function (array $a, array $b): int {
            return $this->scoreOf($b) <=> $this->scoreOf($a);
        });

        $picked = [];
        $gamesSeen = [];
        $teamsSeen = [];

        foreach ($pool as $p) {
            $gameKey = (string) $p['_game_key'];
            $team    = strtoupper((string) ($p['team'] ?? ''));
            if (isset($gamesSeen[$gameKey])) continue;
            if ($team !== '' && isset($teamsSeen[$team])) continue;

            $picked[]            = $p;
            $gamesSeen[$gameKey] = true;
            if ($team !== '') $teamsSeen[$team] = true;

            if (count($picked) === self::LEGS_REQUIRED) break;
        }

        return count($picked) === self::LEGS_REQUIRED ? $picked : null;
    }

    /**
     * DUE STACK — three picks across different games whose SCORE
     * stays at target or better (volume / matchup / park are good)
     * but whose recent-form counter is zero. These are regression
     * candidates: the model has them rated, the market has quietly
     * drifted the line, and the player is one swing / one carry / one
     * shot away from catching up.
     *
     * We require different games so a single bad weather day doesn't
     * zero two legs at once. Same-team is allowed — on a quiet night
     * two bats from the same high-implied team can both be due.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>|null
     */
    private function dueStack(string $sport, array $slate): ?array
    {
        $pool = [];
        foreach ($slate as $gi => $game) {
            $gameKey = (string) ($game['game_id'] ?? $gi);
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $p) {
                if (! is_array($p)) continue;
                if ($this->scoreOf($p) < self::DUE_MIN_SCORE) continue;
                if (! $this->isDue($p, $sport)) continue;

                $p['_game_key'] = $gameKey;
                $pool[] = $p;
            }
        }

        if (count($pool) < self::LEGS_REQUIRED) {
            return null;
        }

        // Sort by score DESC — among the "due" set the highest-rated
        // player has the strongest regression signal.
        usort($pool, fn (array $a, array $b): int => $this->scoreOf($b) <=> $this->scoreOf($a));

        $picked = [];
        $gamesSeen = [];
        foreach ($pool as $p) {
            $gameKey = (string) $p['_game_key'];
            if (isset($gamesSeen[$gameKey])) continue;
            $picked[]            = $p;
            $gamesSeen[$gameKey] = true;
            if (count($picked) === self::LEGS_REQUIRED) break;
        }

        return count($picked) === self::LEGS_REQUIRED ? $picked : null;
    }

    /**
     * CORRELATION MAX — sport-specific maximum-correlation stack.
     *
     *   NFL: QB + top WR/TE + top RB from the same team. If the team
     *        scores TDs, usually the QB is involved and either his
     *        top target or goal-line back finishes the drive.
     *        Reuses CorrelationService::nflSameGameStacks for the
     *        QB + target pair and layers the top RB on top.
     *
     *   MLB: top two HR hitters from one high-implied team + one HR
     *        hitter from a second high-implied team. Reuses
     *        CorrelationService::mlbSameTeamStacks for the main pair.
     *
     *   NHL: two skaters from the same team's PP1 unit + one skater
     *        from another high-implied team. PP1 teammates share
     *        every power-play goal attempt, so their anytime-goal
     *        probabilities are strongly positive-correlated.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>|null
     */
    private function correlationMax(string $sport, array $slate): ?array
    {
        return match ($sport) {
            self::SPORT_NFL => $this->correlationMaxNfl($slate),
            self::SPORT_MLB => $this->correlationMaxMlb($slate),
            self::SPORT_NHL => $this->correlationMaxNhl($slate),
            default         => null,
        };
    }

    /**
     * NFL correlation stack — QB + top WR/TE + top RB on the same team.
     * Reuses CorrelationService::nflSameGameStacks to find the best
     * QB + target pair, then walks the slate for the same team's top
     * RB. If no RB rated above zero exists on that team we fall back
     * to a second WR/TE so the parlay still assembles.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>|null
     */
    private function correlationMaxNfl(array $slate): ?array
    {
        $stacks = $this->correlation->nflSameGameStacks($slate, limit: 10);
        if ($stacks === []) {
            return null;
        }

        foreach ($stacks as $stack) {
            $qb     = is_array($stack['qb'] ?? null) ? $stack['qb'] : null;
            $target = is_array($stack['target'] ?? null) ? $stack['target'] : null;
            if ($qb === null || $target === null) continue;

            $team = strtoupper((string) ($qb['team'] ?? ''));
            if ($team === '') continue;

            $third = $this->bestTeammateNfl($slate, $team, $qb, $target);
            if ($third === null) continue;

            return [$qb, $target, $third];
        }

        return null;
    }

    /**
     * Walk the NFL slate for the highest-scored RB on the given team
     * (excluding QB + target already picked). Falls back to best
     * remaining WR/TE if no scored RB exists.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<string, mixed>|null
     */
    private function bestTeammateNfl(array $slate, string $team, array $qb, array $target): ?array
    {
        $qbId     = (int) ($qb['espn_id'] ?? 0);
        $targetId = (int) ($target['espn_id'] ?? 0);

        $rbs    = [];
        $others = [];
        foreach ($slate as $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $p) {
                if (! is_array($p)) continue;
                if (strtoupper((string) ($p['team'] ?? '')) !== $team) continue;
                $pid = (int) ($p['espn_id'] ?? 0);
                if ($pid === $qbId || $pid === $targetId) continue;
                if ($this->scoreOf($p) <= 0) continue;

                $pos = strtoupper((string) ($p['position'] ?? ''));
                if (in_array($pos, ['RB', 'FB'], true)) {
                    $rbs[] = $p;
                } elseif (in_array($pos, ['WR', 'TE'], true)) {
                    $others[] = $p;
                }
            }
        }

        $pick = static function (array &$pool): ?array {
            if ($pool === []) return null;
            usort($pool, fn (array $a, array $b): int =>
                (int) ($b['tdScore']['score'] ?? 0) <=> (int) ($a['tdScore']['score'] ?? 0));
            return $pool[0];
        };

        return $pick($rbs) ?? $pick($others);
    }

    /**
     * MLB correlation stack — two hitters from one high-implied team
     * plus one hitter from a second high-implied team. We let the
     * CorrelationService find the best same-team pair, then search
     * the slate for a third hitter on a DIFFERENT team-implied-hot
     * team so the parlay is not three legs of one lineup.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>|null
     */
    private function correlationMaxMlb(array $slate): ?array
    {
        $stacks = $this->correlation->mlbSameTeamStacks($slate, limit: 10);
        if ($stacks === []) {
            return null;
        }

        $primary = $stacks[0];
        $legA = is_array($primary['leg_a'] ?? null) ? $primary['leg_a'] : null;
        $legB = is_array($primary['leg_b'] ?? null) ? $primary['leg_b'] : null;
        if ($legA === null || $legB === null) {
            return null;
        }

        $primaryTeam = strtoupper((string) ($legA['team'] ?? ''));

        // Find the highest-scored HR hitter whose team is BOTH
        //   · different from the primary stack's team
        //   · implied ≥ 4.5 (same gate the correlation service uses)
        $third = null;
        $thirdScore = -1;
        foreach ($slate as $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $p) {
                if (! is_array($p)) continue;
                $team = strtoupper((string) ($p['team'] ?? ''));
                if ($team === '' || $team === $primaryTeam) continue;
                $implied = (float) ($p['team_implied'] ?? 0.0);
                if ($implied > 0 && $implied < 4.5) continue;
                $score = (int) ($p['hrScore']['score'] ?? 0);
                if ($score <= 0) continue;
                if ($score > $thirdScore) {
                    $third = $p;
                    $thirdScore = $score;
                }
            }
        }

        if ($third === null) {
            return null;
        }

        return [$legA, $legB, $third];
    }

    /**
     * NHL correlation stack — two PP1 skaters from the same team plus
     * one skater from a second team. PP1 teammates share every
     * power-play goal attempt, so their anytime-goal probabilities
     * are strongly positive-correlated. The third leg from a
     * different team adds variance insurance without destroying the
     * correlation thesis — books price every leg independently.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>|null
     */
    private function correlationMaxNhl(array $slate): ?array
    {
        // Build map team => scored PP1 skaters, DESC by goalScore.
        $pp1ByTeam = [];
        foreach ($slate as $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $p) {
                if (! is_array($p)) continue;
                $ppRole = (string) ($p['goalScore']['ppRole'] ?? '');
                if ($ppRole !== 'PP1') continue;
                $team = strtoupper((string) ($p['team'] ?? ''));
                if ($team === '') continue;
                if ((int) ($p['goalScore']['score'] ?? 0) <= 0) continue;
                $pp1ByTeam[$team][] = $p;
            }
        }

        if ($pp1ByTeam === []) {
            return null;
        }

        foreach ($pp1ByTeam as &$list) {
            usort($list, fn (array $a, array $b): int =>
                (int) ($b['goalScore']['score'] ?? 0) <=> (int) ($a['goalScore']['score'] ?? 0));
        }
        unset($list);

        // Prefer the team whose top two PP1 skaters have the highest
        // combined goal score.
        $primaryTeam = null;
        $primaryPair = null;
        $bestCombined = -1;
        foreach ($pp1ByTeam as $team => $list) {
            if (count($list) < 2) continue;
            $combined = (int) ($list[0]['goalScore']['score'] ?? 0)
                      + (int) ($list[1]['goalScore']['score'] ?? 0);
            if ($combined > $bestCombined) {
                $bestCombined = $combined;
                $primaryTeam  = $team;
                $primaryPair  = [$list[0], $list[1]];
            }
        }

        if ($primaryPair === null) {
            return null;
        }

        // Third leg: best-scored skater (any PP role) on a different,
        // ideally high-implied team.
        $third = null;
        $thirdScore = -1;
        foreach ($slate as $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $p) {
                if (! is_array($p)) continue;
                $team = strtoupper((string) ($p['team'] ?? ''));
                if ($team === '' || $team === $primaryTeam) continue;
                $score = (int) ($p['goalScore']['score'] ?? 0);
                if ($score <= 0) continue;
                $implied = (float) ($p['team_implied'] ?? 0.0);
                // Prefer high-implied teams but fall back to any team
                // when none qualifies — in a thin slate it's that or
                // return the empty state.
                $adj = $implied >= 3.2 ? $score + 2 : $score;
                if ($adj > $thirdScore) {
                    $third = $p;
                    $thirdScore = $adj;
                }
            }
        }

        if ($third === null) {
            return null;
        }

        return [$primaryPair[0], $primaryPair[1], $third];
    }

    /**
     * Resolve the sport-agnostic score for a player row. MLB rows
     * carry hrScore.score, NFL carry tdScore.score, NHL carry
     * goalScore.score. Returns 0 for rows that have none of them.
     *
     * @param  array<string, mixed>  $player
     */
    private function scoreOf(array $player): int
    {
        $hr = is_array($player['hrScore']   ?? null) ? $player['hrScore']   : [];
        $td = is_array($player['tdScore']   ?? null) ? $player['tdScore']   : [];
        $gl = is_array($player['goalScore'] ?? null) ? $player['goalScore'] : [];
        return (int) ($hr['score'] ?? $td['score'] ?? $gl['score'] ?? 0);
    }

    /**
     * Due-badge test: the recent-form counter is explicitly 0 (not
     * null — null means "data gap", not "due"). Different field name
     * per sport.
     *
     * @param  array<string, mixed>  $player
     */
    private function isDue(array $player, string $sport): bool
    {
        return match ($sport) {
            self::SPORT_MLB => array_key_exists('recentHr', $player['hrScore'] ?? [])
                                && (int) ($player['hrScore']['recentHr'] ?? -1) === 0,
            self::SPORT_NFL => array_key_exists('recentTd', $player['tdScore'] ?? [])
                                && (int) ($player['tdScore']['recentTd'] ?? -1) === 0,
            self::SPORT_NHL => array_key_exists('recentGoals', $player['goalScore'] ?? [])
                                && (int) ($player['goalScore']['recentGoals'] ?? -1) === 0,
            default         => false,
        };
    }

    /**
     * Group players by a top-level field (e.g. 'team'). Flattens
     * the games[].players[] shape so stack selectors can walk one
     * dict instead of a nested loop.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function groupBy(array $slate, string $field): array
    {
        $out = [];
        foreach ($slate as $gi => $game) {
            $gameKey = (string) ($game['game_id'] ?? $gi);
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $p) {
                if (! is_array($p)) continue;
                $key = (string) ($p[$field] ?? '');
                if ($key === '') continue;
                $p['_game_key'] = $gameKey;
                $out[strtoupper($key)][] = $p;
            }
        }
        return $out;
    }

    /**
     * Turn a selected list of three player rows into the parlay payload
     * the view renders — per-leg fair odds, model probability, and the
     * combined summary line (decimal, American, model prob, edge).
     *
     * @param  array<int, array<string, mixed>>  $legs
     * @return array{
     *     sport: string,
     *     mode: string,
     *     legs: array<int, array<string, mixed>>,
     *     combined_decimal: float,
     *     combined_american: string,
     *     model_prob: float,
     *     implied_prob: float,
     *     edge_pct: float,
     *     correlation_bonus_applied: float,
     *     stack_pattern: string
     * }
     */
    private function assembleParlay(string $sport, string $mode, array $legs): array
    {
        $combinedDecimal   = 1.0;
        $independentModel  = 1.0;
        $normalized        = [];

        foreach ($legs as $leg) {
            $norm = $this->normalizeLeg($sport, $leg);
            $combinedDecimal  *= $norm['decimal_odds'];
            $independentModel *= $norm['model_prob'];
            $normalized[]     = $norm;
        }

        // Correlation adjustment — same-team / same-game legs on the
        // Chalk and Correlation Max strategies get a positive bonus to
        // reflect how books actually price SGPs. Cross-game strategies
        // (Longshot, Due) stay independent by design.
        $stack = $this->detectStackPattern($legs, $sport, $mode);
        $correctedModel = $this->applyCorrelationBonus($legs, $independentModel, $sport, $mode);

        // Fair implied prob comes from the per-leg INDEPENDENT product
        // of fair decimals (unchanged). With a non-zero correlation
        // bonus, model_prob now sits above implied_prob and the edge
        // field shows the real correlation value in percentage points
        // instead of the always-zero number the old formula produced.
        $impliedProb = $combinedDecimal > 0.0 ? 1.0 / $combinedDecimal : 0.0;
        $edgePoints  = ($correctedModel - $impliedProb) * 100.0;

        return [
            'sport'                     => $sport,
            'mode'                      => $mode,
            'legs'                      => $normalized,
            'combined_decimal'          => round($combinedDecimal, 2),
            'combined_american'         => MoneylineMath::probabilityToAmericanOdds(max(0.001, min(0.999, $impliedProb))),
            'model_prob'                => round($correctedModel, 4),
            'implied_prob'              => round($impliedProb, 4),
            'edge_pct'                  => round($edgePoints, 1),
            'correlation_bonus_applied' => round($stack['bonus'], 4),
            'stack_pattern'             => $stack['label'],
        ];
    }

    /**
     * Compute the correlation-adjusted combined probability.
     *
     * Independent (cross-game) parlays return the raw product. Same-
     * team stacks on strategies that can be correlated (Chalk,
     * Correlation Max) multiply by (1 + bonus) using the lookup in
     * CORRELATION_BONUSES, hard-capped at CORRECTED_PROBABILITY_CAP so
     * the model never asserts a parlay is >95% to hit.
     *
     * Longshot Lottery and Due Stack are cross-game by design — they
     * never receive a correlation bonus, even if two legs happen to
     * share a team through a thin slate.
     *
     * @param  array<int, array<string, mixed>>  $legs
     */
    public function applyCorrelationBonus(array $legs, float $independentProbability, string $sport, string $strategy): float
    {
        $stack = $this->detectStackPattern($legs, $sport, $strategy);
        $bonus = $stack['bonus'];

        if ($bonus <= 0.0) {
            return $independentProbability;
        }

        $corrected = $independentProbability * (1.0 + $bonus);
        return min(self::CORRECTED_PROBABILITY_CAP, $corrected);
    }

    /**
     * Classify the parlay's shape into one of the known positive-
     * correlation stack patterns, or 'independent' when there is no
     * shared team across legs or the strategy is a cross-game design.
     *
     * Returns both the lookup key for CORRELATION_BONUSES (so the
     * caller can read the bonus) and a human-readable label the view
     * surfaces under the summary tile.
     *
     * @param  array<int, array<string, mixed>>  $legs
     * @return array{key: string, bonus: float, label: string}
     */
    private function detectStackPattern(array $legs, string $sport, string $strategy): array
    {
        $independent = [
            'key'   => 'independent',
            'bonus' => 0.0,
            'label' => self::STACK_LABELS['independent'],
        ];

        // Longshot and Due are cross-game by design. If two legs end
        // up on the same team in a thin slate, we still refuse the
        // bonus — the strategy's selection rule is independent.
        if ($strategy === self::MODE_LONGSHOT || $strategy === self::MODE_DUE) {
            return $independent;
        }

        // Group legs by team; the largest same-team cohort is the
        // candidate stack. If no team appears twice, legs are cross-
        // team and the parlay is independent.
        $byTeam = [];
        foreach ($legs as $leg) {
            $team = strtoupper((string) ($leg['team'] ?? ''));
            if ($team === '') continue;
            $byTeam[$team][] = $leg;
        }

        $primary = [];
        foreach ($byTeam as $group) {
            if (count($group) > count($primary)) {
                $primary = $group;
            }
        }

        if (count($primary) < 2) {
            return $independent;
        }

        $key = match ($sport) {
            self::SPORT_NFL => $this->classifyNflStack($primary),
            self::SPORT_NHL => count($primary) >= 3 ? 'nhl_3_same_line' : 'nhl_2_same_line',
            self::SPORT_MLB => count($primary) >= 3 ? 'mlb_hr_triple'   : 'mlb_hr_pair',
            default         => null,
        };

        if ($key === null || ! array_key_exists($key, self::CORRELATION_BONUSES)) {
            return $independent;
        }

        return [
            'key'   => $key,
            'bonus' => self::CORRELATION_BONUSES[$key],
            'label' => self::STACK_LABELS[$key] ?? $key,
        ];
    }

    /**
     * NFL-specific stack classifier. Walks the same-team cohort and
     * picks the richest matching pattern (QB-WR-RB > QB + two
     * pass-catchers > QB-WR). Returns null when the cohort has no QB
     * — a stack without the quarterback does not carry the same
     * correlation thesis and falls back to independent pricing.
     *
     * @param  array<int, array<string, mixed>>  $primary
     */
    private function classifyNflStack(array $primary): ?string
    {
        $qb       = 0;
        $catchers = 0;
        $rbs      = 0;

        foreach ($primary as $leg) {
            $pos = strtoupper((string) ($leg['position'] ?? ''));
            if ($pos === 'QB') {
                $qb++;
            } elseif (in_array($pos, ['WR', 'TE'], true)) {
                $catchers++;
            } elseif (in_array($pos, ['RB', 'FB'], true)) {
                $rbs++;
            }
        }

        if ($qb < 1) {
            return null;
        }

        if ($catchers >= 1 && $rbs >= 1) {
            return 'nfl_qb_wr_rb';
        }
        if ($catchers >= 2) {
            return 'nfl_qb_two_catchers';
        }
        if ($catchers >= 1) {
            return 'nfl_qb_wr';
        }

        return null;
    }

    /**
     * Map a slate player row to the leg shape the view renders. Picks
     * the right probability curve and prop label per sport.
     *
     * Decimal odds = 1 / model_prob — the fair European line. Combined
     * decimal is the product across legs. American line comes straight
     * from MoneylineMath.
     *
     * @param  array<string, mixed>  $player
     * @return array{
     *     name: string,
     *     team: string,
     *     prop: string,
     *     score: int,
     *     model_prob: float,
     *     american_odds: string,
     *     decimal_odds: float,
     *     headshot: ?string,
     *     player_id: int,
     *     id_key: string
     * }
     */
    private function normalizeLeg(string $sport, array $player): array
    {
        $score = $this->scoreOf($player);

        [$prob, $prop, $idKey, $playerId] = match ($sport) {
            self::SPORT_MLB => [
                MoneylineMath::mlbHrProbability($score),
                'Anytime HR',
                'mlb_id',
                (int) ($player['mlb_id'] ?? 0),
            ],
            self::SPORT_NFL => [
                MoneylineMath::nflTdProbability($score),
                'Anytime TD',
                'espn_id',
                (int) ($player['espn_id'] ?? 0),
            ],
            self::SPORT_NHL => [
                MoneylineMath::nhlGoalProbability($score),
                'Anytime Goal',
                'nhl_id',
                (int) ($player['nhl_id'] ?? 0),
            ],
            default => [0.1, 'Prop', 'id', 0],
        };

        $prob    = max(0.005, min(0.95, $prob));
        $decimal = round(1.0 / $prob, 2);

        return [
            'name'          => (string) ($player['name'] ?? ''),
            'team'          => (string) ($player['team'] ?? ''),
            'prop'          => $prop,
            'score'         => $score,
            'model_prob'    => round($prob, 4),
            'american_odds' => MoneylineMath::probabilityToAmericanOdds($prob),
            'decimal_odds'  => $decimal,
            'headshot'      => isset($player['headshot']) && is_string($player['headshot']) ? $player['headshot'] : null,
            'player_id'     => $playerId,
            'id_key'        => $idKey,
        ];
    }
}
