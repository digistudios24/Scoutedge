<?php

namespace App\Services;

use App\Dtos\PlayerStats;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PlayerStatsService — pulls a compact scouting block for a single player
 * from the MLB StatsAPI (season line + last-15 aggregate + LHP/RHP splits)
 * and returns a presentation-ready PlayerStats DTO.
 *
 * Design notes:
 *   · The upstream is a public, keyless API (statsapi.mlb.com). The three
 *     endpoints we need (season, gameLog, statSplits) are independent, so
 *     we fire them in parallel via Http::pool — cuts p95 latency roughly
 *     in half versus sequential calls.
 *   · Anything that goes wrong (timeout, non-2xx, malformed JSON, missing
 *     splits) yields null. The form MUST render without stats — a rookie,
 *     spring-training call-up, or NBA/NFL player will always miss.
 *   · Results are cached per (mlb_id, season) for 6 hours. Stats don't
 *     change intra-day often enough to justify sub-hour cache churn, and
 *     the form is opened many times per session while filling in factors.
 *   · The card is MLB-only for now; forNbaPlayer / forNflPlayer are
 *     documented stubs so the wiring works even before those data sources
 *     land.
 */
class PlayerStatsService
{
    /** MLB StatsAPI base URL. */
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** Cache TTL, seconds (6 hours). */
    private const CACHE_TTL_SECONDS = 21_600;

    /**
     * "Hot streak" threshold: last-15 SLG must exceed season SLG by at
     * least this many points (.100 = 100 points of SLG). Picked so one
     * good game can't trip it — the player needs a *stretch* of extra-
     * base hits above their baseline.
     */
    private const HOT_STREAK_SLG_DELTA = 0.100;

    /**
     * How many most-recent games count as the "last 15" aggregate. Named
     * for the display string; the value stays configurable in one place.
     */
    private const LAST_N_GAMES = 15;

    /**
     * Fetch a scouting card for the given MLB player id.
     *
     * Returns null on any upstream failure OR when the player has no
     * hitting stats for the season (e.g. a rookie yet to appear, a pitcher
     * with no plate appearances).
     */
    public function forMlbPlayer(int $mlbId, ?int $season = null): ?PlayerStats
    {
        if ($mlbId <= 0) {
            return null;
        }

        $season ??= (int) date('Y');

        $key = sprintf('player-stats:mlb:%d:%d', $mlbId, $season);

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($mlbId, $season) {
            return $this->fetchMlb($mlbId, $season);
        });
    }

    /**
     * NBA support is out of scope for the initial cut; the stub keeps the
     * FlagLog wiring uniform across sports (always call
     * forXxxPlayer($id) and check for null).
     */
    public function forNbaPlayer(int $playerId, ?int $season = null): ?PlayerStats
    {
        return null;
    }

    /**
     * NFL support is out of scope for the initial cut; see forNbaPlayer().
     */
    public function forNflPlayer(int $playerId, ?int $season = null): ?PlayerStats
    {
        return null;
    }

    // ---- internals -------------------------------------------------------

    /**
     * Do the three parallel MLB StatsAPI fetches and stitch them into a
     * DTO. Returns null when either the upstream fails or the response
     * carries no usable season-hitting stat block.
     */
    private function fetchMlb(int $mlbId, int $season): ?PlayerStats
    {
        try {
            /**
             * Http::pool returns a keyed array of Response objects — OR a
             * Throwable in that slot if the individual request fails
             * (timeout, connection error, stray-request in tests). We
             * duck-type each slot in the helpers below, so an exception
             * for one endpoint doesn't nuke the others.
             *
             * @var array<string, Response|Throwable> $responses
             */
            $responses = Http::pool(fn (Pool $pool) => [
                $pool->as('season')
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(self::MLB_BASE."/people/{$mlbId}/stats", [
                        'stats'  => 'season',
                        'season' => $season,
                        'group'  => 'hitting',
                    ]),
                $pool->as('gameLog')
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(self::MLB_BASE."/people/{$mlbId}/stats", [
                        'stats'  => 'gameLog',
                        'season' => $season,
                        'group'  => 'hitting',
                    ]),
                $pool->as('splits')
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(self::MLB_BASE."/people/{$mlbId}/stats", [
                        'stats'    => 'statSplits',
                        'season'   => $season,
                        'group'    => 'hitting',
                        'sitCodes' => 'vl,vr',
                    ]),
            ]);
        } catch (Throwable $e) {
            Log::warning('PlayerStatsService: pool HTTP failed', [
                'mlb_id' => $mlbId,
                'season' => $season,
                'error'  => $e->getMessage(),
            ]);
            return null;
        }

        $season_stat = $this->firstSplitStat($responses['season'] ?? null);
        if ($season_stat === null) {
            // No season line = nothing worth showing. Rookie / non-batter.
            return null;
        }

        $seasonSlg = $this->parseSlg($season_stat['slg'] ?? null);

        $gameLogSplits = $this->splitsArray($responses['gameLog'] ?? null);
        $last15Agg     = $this->aggregateLastN($gameLogSplits, self::LAST_N_GAMES);

        $splitStats = $this->splitsByCode($responses['splits'] ?? null);
        $vlStat     = $splitStats['vl'] ?? null;
        $vrStat     = $splitStats['vr'] ?? null;

        return new PlayerStats(
            season_line: $this->formatSeasonLine($season_stat),
            last_15:     $this->formatLast15($last15Agg),
            vs_lhp:      $this->formatSplit($vlStat),
            vs_rhp:      $this->formatSplit($vrStat),
            hot_streak:  $this->isHotStreak($last15Agg, $seasonSlg),
        );
    }

    /**
     * Pull `stats.0.splits.0.stat` from a StatsAPI hitting response — the
     * canonical shape for season / statSplits endpoints. Returns null if
     * the pool slot holds a Throwable, the response is unsuccessful, or
     * the JSON is shaped unexpectedly.
     *
     * @return array<string, mixed>|null
     */
    private function firstSplitStat(mixed $resp): ?array
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return null;
        }

        $stat = data_get($resp->json(), 'stats.0.splits.0.stat');

        return is_array($stat) ? $stat : null;
    }

    /**
     * Return `stats.0.splits` from a gameLog response. Empty array when
     * the slot holds a Throwable, was non-2xx, or carries no splits.
     *
     * @return array<int, array<string, mixed>>
     */
    private function splitsArray(mixed $resp): array
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return [];
        }

        $splits = data_get($resp->json(), 'stats.0.splits', []);

        return is_array($splits) ? $splits : [];
    }

    /**
     * Index statSplits response by split.code (vl / vr / etc.) → stat.
     *
     * @return array<string, array<string, mixed>>
     */
    private function splitsByCode(mixed $resp): array
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return [];
        }

        $splits = data_get($resp->json(), 'stats.0.splits', []);
        if (! is_array($splits)) {
            return [];
        }

        $out = [];
        foreach ($splits as $s) {
            $code = data_get($s, 'split.code');
            $stat = $s['stat'] ?? null;
            if (is_string($code) && is_array($stat)) {
                $out[strtolower($code)] = $stat;
            }
        }

        return $out;
    }

    /**
     * Aggregate the last N game-log splits into totals we can format /
     * SLG-compute. StatsAPI returns splits in chronological order, so we
     * take the last N. Missing numeric fields count as zero — safer than
     * bailing on a single malformed row.
     *
     * @param  array<int, array<string, mixed>>  $splits
     * @return array{games:int, ab:int, hits:int, doubles:int, triples:int, hr:int, bb:int, avg:?float, slg:?float}
     */
    private function aggregateLastN(array $splits, int $n): array
    {
        $tail = array_slice($splits, -$n);

        $ab = $h = $d = $t = $hr = $bb = 0;

        foreach ($tail as $s) {
            $st = $s['stat'] ?? [];
            if (! is_array($st)) {
                continue;
            }
            $ab += (int) ($st['atBats']    ?? 0);
            $h  += (int) ($st['hits']      ?? 0);
            $d  += (int) ($st['doubles']   ?? 0);
            $t  += (int) ($st['triples']   ?? 0);
            $hr += (int) ($st['homeRuns']  ?? 0);
            $bb += (int) ($st['baseOnBalls'] ?? 0);
        }

        $avg = $ab > 0 ? $h / $ab : null;

        // SLG = (1B + 2·2B + 3·3B + 4·HR) / AB. 1B = hits − 2B − 3B − HR.
        $slg = null;
        if ($ab > 0) {
            $singles = max(0, $h - $d - $t - $hr);
            $tb = $singles + 2 * $d + 3 * $t + 4 * $hr;
            $slg = $tb / $ab;
        }

        return [
            'games'   => count($tail),
            'ab'      => $ab,
            'hits'    => $h,
            'doubles' => $d,
            'triples' => $t,
            'hr'      => $hr,
            'bb'      => $bb,
            'avg'     => $avg,
            'slg'     => $slg,
        ];
    }

    /**
     * Parse a StatsAPI SLG value (string like ".487" or float 0.487) into
     * a float. Returns null when the input is missing / unparseable.
     */
    private function parseSlg(mixed $slg): ?float
    {
        if ($slg === null || $slg === '' || $slg === '-.--') {
            return null;
        }
        if (is_numeric($slg)) {
            return (float) $slg;
        }
        return null;
    }

    /**
     * "AVG · HR HR · RBI RBI" — the top line of the card.
     *
     * @param  array<string, mixed>  $stat
     */
    private function formatSeasonLine(array $stat): string
    {
        $parts = [];

        $avg = $stat['avg'] ?? null;
        if (is_string($avg) && $avg !== '') {
            $parts[] = $avg;
        } elseif (is_numeric($avg)) {
            $parts[] = $this->formatRate((float) $avg);
        }

        if (isset($stat['homeRuns']) && is_numeric($stat['homeRuns'])) {
            $parts[] = ((int) $stat['homeRuns']) . ' HR';
        }
        if (isset($stat['rbi']) && is_numeric($stat['rbi'])) {
            $parts[] = ((int) $stat['rbi']) . ' RBI';
        }

        return implode(' · ', $parts);
    }

    /**
     * "L15: 4-2B, 3-HR, 8-BB, .312" — trailing AVG is over the aggregate,
     * not the season, so the trend is visible at a glance.
     *
     * @param  array{games:int, ab:int, hits:int, doubles:int, triples:int, hr:int, bb:int, avg:?float, slg:?float}  $agg
     */
    private function formatLast15(array $agg): string
    {
        if ($agg['games'] === 0) {
            return '';
        }

        $chunks = [
            $agg['doubles'] . '-2B',
            $agg['hr']      . '-HR',
            $agg['bb']      . '-BB',
        ];

        $tail = $agg['avg'] !== null ? $this->formatRate($agg['avg']) : '';
        if ($tail !== '') {
            $chunks[] = $tail;
        }

        return 'L15: ' . implode(', ', $chunks);
    }

    /**
     * "AVG · OPS OPS" — used for both vs LHP and vs RHP rows.
     *
     * @param  array<string, mixed>|null  $stat
     */
    private function formatSplit(?array $stat): string
    {
        if ($stat === null) {
            return '';
        }

        $parts = [];

        $avg = $stat['avg'] ?? null;
        if (is_string($avg) && $avg !== '') {
            $parts[] = $avg;
        } elseif (is_numeric($avg)) {
            $parts[] = $this->formatRate((float) $avg);
        }

        $ops = $stat['ops'] ?? null;
        if (is_string($ops) && $ops !== '') {
            $parts[] = $ops . ' OPS';
        } elseif (is_numeric($ops)) {
            $parts[] = $this->formatRate((float) $ops) . ' OPS';
        }

        return implode(' · ', $parts);
    }

    /**
     * Baseball-style rate: ".287", ".922". No leading zero, three digits.
     */
    private function formatRate(float $v): string
    {
        $rounded = round($v, 3);
        $s = number_format($rounded, 3, '.', '');

        // Drop the leading "0" for values < 1 (traditional baseball display).
        if ($s !== '' && $s[0] === '0') {
            $s = substr($s, 1);
        }

        return $s;
    }

    /**
     * True when the aggregate last-N SLG exceeds season SLG by at least
     * HOT_STREAK_SLG_DELTA. Requires both values to be present — a player
     * with no season baseline can't be "hot" against nothing.
     *
     * @param  array{slg:?float}  $agg
     */
    private function isHotStreak(array $agg, ?float $seasonSlg): bool
    {
        $l15Slg = $agg['slg'] ?? null;

        if ($l15Slg === null || $seasonSlg === null) {
            return false;
        }

        return ($l15Slg - $seasonSlg) >= self::HOT_STREAK_SLG_DELTA;
    }
}
