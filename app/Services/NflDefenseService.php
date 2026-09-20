<?php

namespace App\Services;

use App\Dtos\NflDefenseProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NflDefenseService — how permissive an NFL defense has been to a given
 * position group, so the TdScore can layer a signed lift on top of the base
 * rate.
 *
 * IMPORTANT — position-agnostic fallback:
 *   ESPN's public "byteam" statistics endpoint does not carry per-position
 *   TD-allowed columns at a stable URL — the free feed is not documented
 *   for defense-vs-position (WR/TE/RB/QB) at that granularity. We therefore
 *   fall back to a broader "total offensive TDs allowed per game" ranking:
 *     · Sum the opponent's passingTouchdowns + rushingTouchdowns allowed
 *       across the season (the "Opponent Passing" / "Opponent Rushing"
 *       blocks on the byteam payload).
 *     · Rank all 32 teams DESC on total TDs allowed / games played →
 *       positionRank 1 = most TDs allowed (worst defense, best matchup),
 *       32 = fewest TDs allowed (best defense).
 *
 *   The `$position` argument is accepted so callers (and the future
 *   Agent 2 slate) get a stable signature even if per-position data lands
 *   later — for now it is used only in the cache key so a future per-
 *   position endpoint doesn't collide with the current fallback.
 *
 *   Agent 3's UI can still render this as "vs Defense (rank #N)" — the
 *   rank is a real, defensible number, just position-agnostic today.
 *
 * Behaviour parallels the other ESPN services:
 *   · Cached per (teamCode, position, currentWeek) for 24 hours.
 *   · Wrapped in try/catch. Any timeout, non-2xx, or malformed JSON
 *     collapses to null so the /today slate never breaks because one
 *     defense fetch failed.
 */
class NflDefenseService
{
    /**
     * League-wide team-stats "byteam" endpoint — carries defense-allowed
     * stats for all 32 teams in one payload. Ranks are derivable locally.
     */
    private const BYTEAM_API = 'https://site.web.api.espn.com/apis/common/v3/sports/football/nfl/statistics/byteam';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** 24 hours — team-season defense numbers move slowly week to week. */
    private const CACHE_TTL_SECONDS = 86_400;

    /**
     * NFL team abbreviation → ESPN numeric team id. Same mapping as
     * NflMatchupService; duplicated here to keep this service self-contained.
     */
    private const TEAM_IDS = [
        'ARI' => 22, 'ATL' => 1,  'BAL' => 33, 'BUF' => 2,
        'CAR' => 29, 'CHI' => 3,  'CIN' => 4,  'CLE' => 5,
        'DAL' => 6,  'DEN' => 7,  'DET' => 8,  'GB'  => 9,
        'HOU' => 34, 'IND' => 11, 'JAX' => 30, 'KC'  => 12,
        'LAC' => 24, 'LAR' => 14, 'LV'  => 13, 'MIA' => 15,
        'MIN' => 16, 'NE'  => 17, 'NO'  => 18, 'NYG' => 19,
        'NYJ' => 20, 'PHI' => 21, 'PIT' => 23, 'SEA' => 26,
        'SF'  => 25, 'TB'  => 27, 'TEN' => 10, 'WSH' => 28,
    ];

    /**
     * Fetch the opponent's TDs-allowed profile for the given position.
     *
     * Returns null when:
     *   · the team code is unknown to ESPN
     *   · the byteam endpoint fails (HTTP error, non-2xx, malformed JSON)
     *   · the payload doesn't carry enough teams' data to derive a rank
     *
     * Never throws.
     */
    public function getDefenseForPosition(string $teamCode, string $position): ?NflDefenseProfile
    {
        $code = strtoupper(trim($teamCode));
        $pos  = strtoupper(trim($position));

        if ($code === '' || $pos === '' || ! isset(self::TEAM_IDS[$code])) {
            return null;
        }

        $week = $this->currentWeekKey();
        $key  = \App\Support\CacheSchema::key('nfl.defense', $code, $pos, "week{$week}");

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($code) {
            // Position is accepted on the public surface for forward-compat
            // (see class doc — the fallback ranking is position-agnostic
            // today) but not used to shape the fetch itself.
            return $this->fetchDefense($code);
        });
    }

    /**
     * "Current NFL week" as a simple ISO year-week string. See
     * NflRecentFormService::currentWeekKey — same idea, cache-key rotator.
     */
    private function currentWeekKey(): string
    {
        return CarbonImmutable::now()->format('o-W');
    }

    /**
     * Fetch the league-wide byteam payload and derive a rank for the target
     * team. Any HTTP or shape failure returns null.
     */
    private function fetchDefense(string $teamCode): ?NflDefenseProfile
    {
        $teamId = self::TEAM_IDS[$teamCode] ?? null;
        if ($teamId === null) {
            return null;
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::BYTEAM_API, ['category' => 'defense']);
        } catch (Throwable $e) {
            Log::warning('NflDefenseService: HTTP failed', [
                'team'  => $teamCode,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        $body = $response->json();
        if (! is_array($body)) {
            return null;
        }

        try {
            return $this->deriveProfile($body, $teamId);
        } catch (Throwable $e) {
            Log::warning('NflDefenseService: parse failed', [
                'team'  => $teamCode,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Walk the byteam payload, sum each team's per-game passing + rushing
     * TDs allowed, and derive the target team's rank (1 = most permissive,
     * 32 = stingiest).
     *
     * Returns null when the payload's shape doesn't let us compute the
     * target team's number (glossary columns missing, team block missing,
     * etc.). A partial payload where SOME teams are missing is still valid
     * — we rank across whatever the endpoint reported.
     *
     * @param  array<mixed>  $body
     */
    private function deriveProfile(array $body, int $targetTeamId): ?NflDefenseProfile
    {
        $teams = data_get($body, 'teams', []);
        if (! is_array($teams) || $teams === []) {
            return null;
        }

        $passIdx = $this->columnIndex(
            $body,
            'passing',
            ['passingTouchdowns', 'passingTouchdownsPerGame', 'TD'],
        );
        $rushIdx = $this->columnIndex(
            $body,
            'rushing',
            ['rushingTouchdowns', 'rushingTouchdownsPerGame', 'TD'],
        );

        // Neither column resolvable → nothing to compute.
        if ($passIdx === null && $rushIdx === null) {
            return null;
        }

        // team_id → total TDs allowed per game (pass + rush). We divide by
        // games played only when the payload gives us a per-game column;
        // if we're on the raw season-total column, "per game" is derived
        // by dividing by a games-played field when available.
        $perGame = [];

        foreach ($teams as $team) {
            $tid = data_get($team, 'team.id');
            if (! is_numeric($tid)) {
                continue;
            }
            $tid = (int) $tid;

            $passBlock = $this->opponentBlock($team, 'passing');
            $rushBlock = $this->opponentBlock($team, 'rushing');

            $passVal = null;
            if ($passIdx !== null && $passBlock !== null) {
                $raw = data_get($passBlock, 'values.'.$passIdx);
                if (is_numeric($raw)) {
                    $passVal = (float) $raw;
                }
            }

            $rushVal = null;
            if ($rushIdx !== null && $rushBlock !== null) {
                $raw = data_get($rushBlock, 'values.'.$rushIdx);
                if (is_numeric($raw)) {
                    $rushVal = (float) $raw;
                }
            }

            if ($passVal === null && $rushVal === null) {
                continue;
            }

            // If the columns look like season totals (any value > 20 is
            // implausibly high for a per-game number this early), scale by
            // games played. Otherwise treat them as per-game numbers.
            $total = (float) (($passVal ?? 0.0) + ($rushVal ?? 0.0));
            $gp    = $this->gamesPlayed($team);
            if ($total > 20.0 && $gp !== null && $gp > 0) {
                $total = $total / $gp;
            }

            $perGame[$tid] = $total;
        }

        if ($perGame === []) {
            return null;
        }

        $targetValue = $perGame[$targetTeamId] ?? null;
        if ($targetValue === null) {
            return null;
        }

        // Rank DESC — most TDs allowed → rank 1 (worst defense, best
        // matchup for the offense). Ties resolve in encounter order; the
        // signal is robust to a few 1-slot swaps.
        arsort($perGame);
        $rank = null;
        $i = 0;
        foreach (array_keys($perGame) as $tid) {
            $i++;
            if ($tid === $targetTeamId) {
                $rank = $i;
                break;
            }
        }

        return new NflDefenseProfile(
            positionRank:      $rank,
            tdsAllowedPerGame: $targetValue,
        );
    }

    /**
     * Look up the column index for one of the candidate stat names inside
     * the top-level `categories[]` glossary for a given category. Returns
     * null when none of the aliases resolve.
     *
     * @param  array<mixed>       $body
     * @param  array<int, string> $aliases
     */
    private function columnIndex(array $body, string $wantedCategory, array $aliases): ?int
    {
        foreach ((array) data_get($body, 'categories', []) as $cat) {
            if (strtolower((string) data_get($cat, 'name', '')) !== strtolower($wantedCategory)) {
                continue;
            }
            $names = array_map('strval', (array) data_get($cat, 'names', []));
            foreach ($aliases as $alias) {
                foreach ($names as $i => $n) {
                    if (strtolower($n) === strtolower($alias)) {
                        return (int) $i;
                    }
                }
            }
        }
        return null;
    }

    /**
     * Locate a team's "Opponent {Category}" block on the byteam payload —
     * i.e. the defense-allowed numbers for that category. Mirrors the
     * matching helper in NflMatchupService.
     *
     * @return array<mixed>|null
     */
    private function opponentBlock(mixed $team, string $wantedCategory): ?array
    {
        foreach ((array) data_get($team, 'categories', []) as $cat) {
            if (strtolower((string) data_get($cat, 'name', '')) !== strtolower($wantedCategory)) {
                continue;
            }
            $display   = strtolower((string) data_get($cat, 'displayName', ''));
            $isDefense = str_starts_with($display, 'opponent')
                || strtolower((string) data_get($cat, 'type', '')) === 'opponent';
            if ($isDefense) {
                return is_array($cat) ? $cat : null;
            }
        }
        return null;
    }

    /**
     * Games-played for the team, pulled from the general/team stats block
     * on the byteam payload. Returns null when the field isn't published
     * — the caller then treats the sum as per-game already.
     */
    private function gamesPlayed(mixed $team): ?int
    {
        foreach ((array) data_get($team, 'categories', []) as $cat) {
            $names = array_map('strval', (array) data_get($cat, 'names', []));
            foreach ($names as $i => $n) {
                if (strtolower($n) === 'gamesplayed') {
                    $val = data_get($cat, 'values.'.$i);
                    if (is_numeric($val) && (int) $val > 0) {
                        return (int) $val;
                    }
                }
            }
        }
        return null;
    }
}
