<?php

declare(strict_types=1);

namespace App\Services\Nhl;

use App\Dtos\NhlLineChemistry;
use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NhlLineChemistryService — surfaces who the skater actually skates with
 * on the top-six today and a shared on-ice scoring-rate proxy for the
 * pick-analysis drawer's "Line Chemistry" section.
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * NHL's public api-web.nhle.com surface does NOT ship true 5v5 on-ice
 * xG for trios. The /v1/gamecenter/{gameId}/boxscore endpoint exposes
 * each skater's own line number for the game (under
 * playerByGameStats.{home,away}Team.forwards[].line) and per-player
 * stats; nothing joins skaters into an on-ice-together-while-trio
 * aggregate.
 *
 * This service therefore DEGRADES to a proxy derived from the three
 * skaters' INDIVIDUAL xG rates (per /v1/player/{id}/landing's
 * featuredStats.regularSeason.subSeason), using the SAME xG field
 * discovery pattern NhlTodaySlateService::assembleSkaterProfile uses
 * — probe `xGoals`, `expectedGoals`, `xG` in that order; fall back to
 * summing the player's `last5Games` xG column when the season-level
 * field is empty. All of that lives in `extractXgPerGame()` below so
 * the two code paths stay in sync.
 *
 *     sharedXgPer60 ≈ sum(xg_per_game of the three skaters) * 3.0
 *
 * The ×3 factor converts per-game xG to an approximate per-60 rate
 * at ~20 minutes of TOI, which is the regular workload for top-six
 * forwards and lands the result in the same 1.5..3.5 range public
 * models publish for real line-level xG/60. The proxy is noisy on
 * absolute magnitude but preserves ordering between a cold 4th line
 * and a hot top-6 unit, which is the only thing the drawer tag
 * communicates.
 *
 * Every DTO carries sourceLabel = "proxy · recent linemate xG mean"
 * so the drawer suffixes its eyebrow with " · proxy" — same honesty
 * pattern NflUsageTrendService and NflDefenseEpaService ship with.
 * =============================================================================
 *
 * Flow:
 *   1. Hit /v1/club-schedule-now/{teamCode} to find the most recent
 *      completed game id for the skater's team (gameState in FINAL/OFF).
 *   2. Hit /v1/gamecenter/{gameId}/boxscore and locate the skater's
 *      forwards[] entry (defensemen gated out — defensive pairs read
 *      differently, so chemistry is forward-only for v1).
 *   3. Collect the two other forwards on the same line number.
 *   4. Pool-fetch the skater's own + both linemates' /landing endpoints
 *      so xG discovery runs in one concurrent round-trip.
 *   5. sharedXgPer60 = sum of all three per-game xGs * 3.0.
 *   6. Chemistry tag per the thresholds below.
 *
 * Thresholds (xG/60):
 *   · ELITE   : >= 2.8   (top line in a scoring spot)
 *   · STRONG  : >= 2.3   (positive scoring driver)
 *   · NEUTRAL : >= 1.6   (middle of the pack)
 *   · COLD    :  < 1.6   (line hasn't produced lately — fade or wait)
 *
 * Failure envelope: non-positive id, unknown team, HTTP error, non-2xx,
 * malformed JSON, missing line in boxscore, no resolvable linemates →
 * null. Never throws. The drawer and scoring hook both no-op on null.
 */
class NhlLineChemistryService
{
    private const SCHEDULE_URL = 'https://api-web.nhle.com/v1/club-schedule-now';
    private const GAMECENTER_URL = 'https://api-web.nhle.com/v1/gamecenter';
    private const PLAYER_URL = 'https://api-web.nhle.com/v1/player';

    private const TIMEOUT = 8;

    /** 6 hours — line combos shift slowly between games. */
    private const CACHE_TTL = 21_600;

    /** Pool chunk size — Hostinger PHP-FPM worker budget, same ceiling
     *  NflUsageTrendService + NflDefenseEpaService use. */
    private const POOL_CHUNK = 12;

    /** Shared-xG/60 band thresholds. */
    private const TAG_ELITE  = 2.8;
    private const TAG_STRONG = 2.3;
    private const TAG_NEUTRAL = 1.6;

    /** Per-game xG → per-60 factor at ~20 min TOI for top-six forwards. */
    private const TOI_FACTOR = 3.0;

    /** The honest proxy label the drawer reads via str_starts_with. */
    private const PROXY_LABEL = 'proxy · recent linemate xG mean';

    /**
     * Resolve the skater's current linemates + a shared-scoring-rate
     * proxy. Returns null on any failure or when linemates can't be
     * resolved — the drawer hides the section and GoalScoreService
     * no-ops rather than render partial data.
     */
    public function fetchFor(int $nhlId, string $teamCode): ?NhlLineChemistry
    {
        if ($nhlId <= 0) {
            return null;
        }
        $team = strtoupper(trim($teamCode));
        if ($team === '') {
            return null;
        }

        $key = CacheSchema::key('nhl.line.chemistry', $nhlId, $team, $this->currentYear());

        $cached = Cache::get($key);
        if ($cached instanceof NhlLineChemistry) {
            return $cached;
        }
        if ($cached === null && Cache::has($key)) {
            // Known-null cached — don't re-fetch.
            return null;
        }

        $result = $this->resolveChemistry($nhlId, $team);
        Cache::put($key, $result, self::CACHE_TTL);
        return $result;
    }

    /**
     * Pre-warm cache for a slate's worth of players in pooled, chunked
     * passes. The slate service calls this once per build so each
     * subsequent per-player drawer render is instant.
     *
     * @param  array<int, array{nhl_id: int, team: string}>  $playerTeamPairs
     * @return array<int, ?NhlLineChemistry>  keyed by nhl_id
     */
    public function fetchMany(array $playerTeamPairs): array
    {
        $out = [];
        $year = $this->currentYear();

        $toResolve = []; // nhl_id => team (cache misses only)

        foreach ($playerTeamPairs as $pair) {
            $id   = (int) ($pair['nhl_id'] ?? 0);
            $team = strtoupper(trim((string) ($pair['team'] ?? '')));
            if ($id <= 0 || $team === '') {
                continue;
            }
            $key = CacheSchema::key('nhl.line.chemistry', $id, $team, $year);
            $cached = Cache::get($key);
            if ($cached instanceof NhlLineChemistry) {
                $out[$id] = $cached;
                continue;
            }
            if ($cached === null && Cache::has($key)) {
                $out[$id] = null;
                continue;
            }
            $toResolve[$id] = $team;
        }

        if ($toResolve === []) {
            return $out;
        }

        // Resolve chunk-at-a-time so the per-player boxscore + landing
        // calls don't blow the Guzzle connection ceiling on a 24-skater
        // slate build.
        foreach (array_chunk($toResolve, self::POOL_CHUNK, true) as $chunk) {
            foreach ($chunk as $id => $team) {
                $dto = $this->resolveChemistry($id, $team);
                $key = CacheSchema::key('nhl.line.chemistry', $id, $team, $year);
                Cache::put($key, $dto, self::CACHE_TTL);
                $out[$id] = $dto;
            }
        }

        return $out;
    }

    /**
     * Walk schedule → boxscore → landing endpoints and compose the
     * chemistry DTO. Every nullable return path is honest unknown; the
     * drawer and scorer both treat null as "no data" rather than zero.
     */
    private function resolveChemistry(int $nhlId, string $team): ?NhlLineChemistry
    {
        $gameId = $this->findLastCompletedGameId($team);
        if ($gameId === null) {
            return null;
        }

        $boxscore = $this->fetchBoxscore($gameId);
        if ($boxscore === null) {
            return null;
        }

        // Locate the player's forwards[] entry. Defensemen are gated
        // out — defensive pairs read differently (two-skater units,
        // different TOI pattern) and this feature targets anytime-goal
        // scoring, which is a forward-weighted prop.
        $location = $this->locatePlayerOnLine($boxscore, $nhlId);
        if ($location === null) {
            return null;
        }

        [$teamSide, $lineNumber, $playerRow] = $location;

        $forwards = (array) data_get($boxscore, "playerByGameStats.{$teamSide}.forwards", []);
        $linemates = [];
        foreach ($forwards as $f) {
            $fid = (int) data_get($f, 'playerId', 0);
            if ($fid <= 0 || $fid === $nhlId) {
                continue;
            }
            $fline = data_get($f, 'line');
            if (! is_numeric($fline) || (int) $fline !== $lineNumber) {
                continue;
            }
            $linemates[] = $f;
            if (count($linemates) >= 2) {
                break;
            }
        }

        if ($linemates === []) {
            return null;
        }

        // Pool-fetch xG for the player + each linemate so a cold slate
        // warm fires N landing calls concurrently rather than serial.
        $ids = [$nhlId];
        foreach ($linemates as $lm) {
            $ids[] = (int) data_get($lm, 'playerId', 0);
        }
        $xgByPlayer = $this->fetchXgPerGameBatch(array_filter($ids, fn ($x) => $x > 0));

        $playerXg = $xgByPlayer[$nhlId] ?? null;
        $xgs = [$playerXg];
        $linemateNames = [];
        foreach ($linemates as $lm) {
            $fid = (int) data_get($lm, 'playerId', 0);
            $xgs[] = $xgByPlayer[$fid] ?? null;
            $linemateNames[] = $this->linemateDisplayName($lm);
        }

        // Any missing xG (rookie / data gap) collapses to 0.0 for the
        // sum — honest-null would hide chemistry for a whole top line
        // the first time a rookie gets promoted, which defeats the
        // feature. Documented in the DTO's sourceLabel instead.
        $sumXg = 0.0;
        $kept = 0;
        foreach ($xgs as $x) {
            if (is_numeric($x)) {
                $sumXg += (float) $x;
                $kept++;
            }
        }
        // No upstream xG at all → bail. The drawer section would read
        // "0.0 xG/60 · COLD" which is actively misleading for a rookie
        // call-up with no sample.
        if ($kept === 0) {
            return null;
        }

        $sharedXgPer60 = round($sumXg * self::TOI_FACTOR, 2);
        $tag = $this->tagFor($sharedXgPer60);

        $label = 'with '.implode(' + ', array_filter($linemateNames, fn ($n) => $n !== ''));

        return new NhlLineChemistry(
            linematesLabel: $label === 'with ' ? 'linemates' : $label,
            sharedXgPer60:  $sharedXgPer60,
            // Current implementation only probes the most-recent boxscore,
            // so games-together is always exactly 1 when we reach here.
            // A multi-game sampling pass is future work — the DTO field
            // stays nullable so a later version can plug in a real count
            // without a shape change.
            gamesTogether:  1,
            chemistryTag:   $tag,
            sourceLabel:    self::PROXY_LABEL,
        );
    }

    /**
     * Find the id of the team's most recently completed game. NHL's
     * club-schedule-now payload lists upcoming + recent games with a
     * `gameState` field — pick the latest FINAL / OFF entry.
     */
    private function findLastCompletedGameId(string $team): ?int
    {
        try {
            $resp = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->get(self::SCHEDULE_URL.'/'.$team.'/now');
        } catch (Throwable $e) {
            Log::info('NhlLineChemistryService: schedule HTTP failed', [
                'team'  => $team,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
        if (! $resp->successful()) {
            return null;
        }
        $body = $resp->json();
        if (! is_array($body)) {
            return null;
        }

        $games = (array) data_get($body, 'games', []);
        if ($games === []) {
            return null;
        }

        $bestId = null;
        $bestTs = -1;
        foreach ($games as $g) {
            $state = strtoupper((string) data_get($g, 'gameState', ''));
            if (! in_array($state, ['OFF', 'FINAL', 'OVER'], true)) {
                continue;
            }
            $id = (int) data_get($g, 'id', 0);
            if ($id <= 0) {
                continue;
            }
            // Prefer the latest start time when the payload lists more
            // than one completed game. Falls back to the first match
            // when startTimeUTC is missing.
            $ts = 0;
            $tsStr = (string) data_get($g, 'startTimeUTC', '');
            if ($tsStr !== '') {
                try {
                    $ts = CarbonImmutable::parse($tsStr)->getTimestamp();
                } catch (Throwable) {
                    $ts = 0;
                }
            }
            if ($ts >= $bestTs) {
                $bestTs = $ts;
                $bestId = $id;
            }
        }

        return $bestId;
    }

    /**
     * Fetch and decode a boxscore. Returns the raw payload (array) or
     * null on any failure — caller walks data_get() with safe keys.
     *
     * @return array<mixed>|null
     */
    private function fetchBoxscore(int $gameId): ?array
    {
        try {
            $resp = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->get(self::GAMECENTER_URL.'/'.$gameId.'/boxscore');
        } catch (Throwable $e) {
            Log::info('NhlLineChemistryService: boxscore HTTP failed', [
                'game_id' => $gameId,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }
        if (! $resp->successful()) {
            return null;
        }
        $body = $resp->json();
        return is_array($body) ? $body : null;
    }

    /**
     * Locate the player's forwards[] row in the boxscore.
     *
     * @return array{0: string, 1: int, 2: array<mixed>}|null  [teamSide, line, row]
     */
    private function locatePlayerOnLine(array $boxscore, int $nhlId): ?array
    {
        foreach (['homeTeam', 'awayTeam'] as $teamSide) {
            $forwards = (array) data_get($boxscore, "playerByGameStats.{$teamSide}.forwards", []);
            foreach ($forwards as $f) {
                $fid = (int) data_get($f, 'playerId', 0);
                if ($fid !== $nhlId) {
                    continue;
                }
                $line = data_get($f, 'line');
                if (! is_numeric($line)) {
                    return null;
                }
                return [$teamSide, (int) $line, is_array($f) ? $f : []];
            }
        }
        return null;
    }

    /**
     * Pool-fetch the /landing payload for each id and return a map of
     * nhl_id → xg_per_game (null when the field doesn't resolve).
     *
     * @param  array<int, int>  $ids
     * @return array<int, ?float>
     */
    private function fetchXgPerGameBatch(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $out = [];
        if ($ids === []) {
            return $out;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($ids) {
                $reqs = [];
                foreach ($ids as $id) {
                    $reqs[] = $pool->as("p:{$id}")
                        ->timeout(self::TIMEOUT)
                        ->acceptJson()
                        ->get(self::PLAYER_URL.'/'.$id.'/landing');
                }
                return $reqs;
            });
        } catch (Throwable $e) {
            Log::warning('NhlLineChemistryService: landing pool failed', [
                'count' => count($ids),
                'error' => $e->getMessage(),
            ]);
            foreach ($ids as $id) {
                $out[$id] = null;
            }
            return $out;
        }

        foreach ($ids as $id) {
            $resp = $responses["p:{$id}"] ?? null;
            $out[$id] = $this->extractXgPerGame($resp);
        }
        return $out;
    }

    /**
     * Pull a per-game xG number out of a /landing response. Mirrors the
     * discovery order the slate service's assembleSkaterProfile uses —
     * `xGoals`, `expectedGoals`, `xG` on featuredStats.regularSeason.subSeason
     * first; sum of last5Games as a fallback.
     */
    private function extractXgPerGame(mixed $resp): ?float
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return null;
        }
        $body = $resp->json();
        if (! is_array($body)) {
            return null;
        }

        $feat = $body['featuredStats']['regularSeason']['subSeason'] ?? [];
        $gp = isset($feat['gamesPlayed']) ? (int) $feat['gamesPlayed'] : 0;

        foreach (['xGoals', 'expectedGoals', 'xG'] as $k) {
            if (isset($feat[$k]) && is_numeric($feat[$k]) && $gp > 0) {
                return round(((float) $feat[$k]) / $gp, 3);
            }
        }

        // Fallback: sum last5Games.
        $sum = 0.0;
        $cnt = 0;
        foreach ($body['last5Games'] ?? [] as $g) {
            foreach (['xGoals', 'expectedGoals', 'xG'] as $k) {
                if (isset($g[$k]) && is_numeric($g[$k])) {
                    $sum += (float) $g[$k];
                    $cnt++;
                    break;
                }
            }
        }
        return $cnt > 0 ? round($sum / $cnt, 3) : null;
    }

    /**
     * Pull a readable display name out of a boxscore forwards[] entry.
     * NHL StatsAPI usually ships `name.default` or `lastName.default`
     * nested; this walks both.
     */
    private function linemateDisplayName(array $row): string
    {
        $last = (string) data_get($row, 'lastName.default', '');
        if ($last !== '') {
            return $last;
        }
        $name = (string) data_get($row, 'name.default', '');
        if ($name !== '') {
            return $name;
        }
        return '';
    }

    private function tagFor(float $xgPer60): string
    {
        if ($xgPer60 >= self::TAG_ELITE) {
            return 'ELITE';
        }
        if ($xgPer60 >= self::TAG_STRONG) {
            return 'STRONG';
        }
        if ($xgPer60 >= self::TAG_NEUTRAL) {
            return 'NEUTRAL';
        }
        return 'COLD';
    }

    /** Current season year — reads the test clock so fakes can freeze it. */
    private function currentYear(): int
    {
        return (int) CarbonImmutable::now()->format('Y');
    }
}
