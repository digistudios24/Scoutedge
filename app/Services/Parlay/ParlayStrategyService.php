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
     *     edge_pct: float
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
     *     edge_pct: float
     * }
     */
    private function assembleParlay(string $sport, string $mode, array $legs): array
    {
        $combinedDecimal = 1.0;
        $modelProb       = 1.0;
        $normalized      = [];

        foreach ($legs as $leg) {
            $norm = $this->normalizeLeg($sport, $leg);
            $combinedDecimal *= $norm['decimal_odds'];
            $modelProb       *= $norm['model_prob'];
            $normalized[]    = $norm;
        }

        $impliedProb = $combinedDecimal > 0.0 ? 1.0 / $combinedDecimal : 0.0;
        $edge        = ($modelProb * $combinedDecimal) - 1.0;

        return [
            'sport'             => $sport,
            'mode'              => $mode,
            'legs'              => $normalized,
            'combined_decimal'  => round($combinedDecimal, 2),
            'combined_american' => MoneylineMath::probabilityToAmericanOdds(max(0.001, min(0.999, $impliedProb))),
            'model_prob'        => round($modelProb, 4),
            'implied_prob'      => round($impliedProb, 4),
            'edge_pct'          => round($edge * 100.0, 1),
        ];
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
