<?php

declare(strict_types=1);

namespace App\Services\Nfl;

use App\Dtos\NflUsageTrend;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NflUsageTrendService — fetch a player's rolling snap-share and target-share
 * for the pick-analysis drawer's "Usage Trend" section.
 *
 * Snap share is the strongest single predictor of fantasy / prop opportunity:
 * a WR who plays 90% of the snaps is on the field for every passing down,
 * including the money ones (two-minute, red-zone). Target share layers how
 * much of the passing pie that snap-time converts into: a 90%-snap WR with
 * 25% target share is a volume monster; a 90%-snap possession WR might only
 * see 10%.
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * ESPN's free public feeds do NOT reliably expose per-player SNAP COUNTS on
 * the aggregated gamelog — the `offensiveSnaps` column only ships inside
 * individual box-score events, which would require a per-week fan-out we
 * aren't willing to pay for on a slate build. The /athletes/{id}/overview
 * and /athletes/{id}/stats endpoints also don't carry a snap column.
 *
 * As authorised by the feature spec, this service therefore DEGRADES to a
 * position-weighted proxy computed from the SAME gamelog endpoint
 * NflRecentFormService and NflRedZoneService hit:
 *
 *   · QB:        passing attempts / g normalised against 35 (elite workload)
 *   · RB:        (carries + receptions) / g normalised against 22
 *   · WR:        receiving targets / g normalised against 10
 *   · TE:        receiving targets / g normalised against 8
 *
 * All proxies clamp to [0, 1]. Target share is approximated as receiving
 * targets per game divided by 32 (league-avg team pass volume), clamped
 * to [0, 1], and nulled out for QBs (not a receiver prop driver) or any
 * player whose receiving usage column doesn't resolve.
 *
 * The proxy is noisy but directionally right — a WR averaging 9 targets
 * is clearly a full-time starter; a WR averaging 1 target clearly is not.
 * Normalisation knobs live in POSITION_SNAP_CEILING so a future TD-rate
 * calibration pass can tune them without a shape change.
 * =============================================================================
 *
 * Failure envelope: non-positive id, HTTP error, non-2xx, malformed JSON,
 * zero-event gamelog → null. Never throws.
 */
class NflUsageTrendService
{
    /**
     * Reuse the ESPN common/v3 athlete gamelog endpoint — same URL family
     * NflRecentFormService + NflRedZoneService already hit, so a shared
     * Http::fake() setup covers all three in tests.
     */
    private const GAMELOG_API_BASE = 'https://site.web.api.espn.com/apis/common/v3/sports/football/nfl/athletes';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** 6 hours — usage shifts weekly, not hourly. */
    private const CACHE_TTL_SECONDS = 21_600;

    /** Rolling window used for the "L3" headline. */
    private const L3_WINDOW = 3;

    /**
     * Elite per-game workload per position — proxy denominators used to
     * normalise raw touches/attempts into a 0..1 "snap share."
     *
     *   · 35 pass attempts = a volume-passer QB who's on the field for
     *                       every offensive snap.
     *   · 22 touches       = a true workhorse RB (18 carries + 4 catches).
     *   · 10 targets       = a WR1 operating as the clear top option.
     *   · 8 targets        = a TE1 who's a genuine passing-game focal
     *                       point (George Kittle / Travis Kelce tier).
     *
     * A player meeting the ceiling renders a full bar; everyone else
     * renders proportionally. The ceilings are intentionally generous
     * so even true starters leave headroom on the bar.
     */
    private const POSITION_SNAP_CEILING = [
        'QB' => 35.0,
        'RB' => 22.0,
        'WR' => 10.0,
        'TE' => 8.0,
    ];

    /** League-avg team pass attempts per game — denominator for target share. */
    private const TEAM_PASS_VOLUME = 32.0;

    /**
     * Fetch a player's rolling + season usage trend.
     *
     * Returns null on non-positive id, upstream failure, or an empty
     * gamelog (rookie yet to play, data gap). Position gates the snap
     * proxy denominator; passing an unknown position collapses to null
     * so the drawer silently drops the section instead of rendering a
     * misleading bar scaled against a WR ceiling.
     *
     * Never throws.
     */
    public function fetch(int $espnId, string $position = 'WR'): ?NflUsageTrend
    {
        if ($espnId <= 0) {
            return null;
        }

        $pos = strtoupper(trim($position));
        if (! isset(self::POSITION_SNAP_CEILING[$pos])) {
            return null;
        }

        $year = $this->currentYear();
        $key  = \App\Support\CacheSchema::key('nfl.usage.trend', $espnId, $pos, $year);

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($espnId, $pos) {
            return $this->fetchTrend($espnId, $pos);
        });
    }

    /**
     * Pooled batch fetch — hands the whole slate's player set to Http::pool so
     * a cold NFL slate warms in one concurrent round-trip instead of N serial
     * requests. Cache hits are returned instantly; only the misses hit ESPN.
     *
     * Essential for /today performance: a 15-game NFL slate at ~5 skaters per
     * game = ~75 players; serial fetch at 1-2s each would stall the slate for
     * 2+ minutes on a cold cache.
     *
     * @param  array<int, string>  $positionByEspnId  [espn_id => position]
     * @return array<int, ?NflUsageTrend>              [espn_id => trend|null]
     */
    public function fetchMany(array $positionByEspnId): array
    {
        $out = [];
        $toFetch = []; // [espn_id => position] for cache misses only
        $year = $this->currentYear();

        foreach ($positionByEspnId as $espnId => $position) {
            $espnId = (int) $espnId;
            if ($espnId <= 0) {
                continue;
            }
            $pos = strtoupper(trim((string) $position));
            if (! isset(self::POSITION_SNAP_CEILING[$pos])) {
                $out[$espnId] = null;
                continue;
            }

            $key = \App\Support\CacheSchema::key('nfl.usage.trend', $espnId, $pos, $year);
            $cached = Cache::get($key);
            if ($cached instanceof NflUsageTrend || $cached === null && Cache::has($key)) {
                // Cache::has guards the "cached null" case so a known-null
                // doesn't re-fetch every slate build. $cached is literal null.
                $out[$espnId] = $cached instanceof NflUsageTrend ? $cached : null;
                continue;
            }
            $toFetch[$espnId] = $pos;
        }

        if ($toFetch === []) {
            return $out;
        }

        // Chunk the pool — ESPN rate-limits aggressive bursts, and a 75-wide
        // pool can trip connection ceilings on shared hosting. 12 at a time
        // is well inside Guzzle's default + Hostinger's PHP-FPM worker budget
        // while still giving us ~6x speedup over serial.
        $chunks = array_chunk($toFetch, 12, true);
        foreach ($chunks as $chunk) {
            $ids = array_keys($chunk);
            try {
                $responses = Http::pool(fn ($pool) => array_map(
                    fn ($id) => $pool
                        ->as((string) $id)
                        ->timeout(self::TIMEOUT_SECONDS)
                        ->acceptJson()
                        ->get(self::GAMELOG_API_BASE."/{$id}/gamelog"),
                    $ids,
                ));
            } catch (Throwable $e) {
                Log::warning('NflUsageTrendService: pool failed', [
                    'ids'   => $ids,
                    'error' => $e->getMessage(),
                ]);
                foreach ($ids as $id) {
                    $out[$id] = null;
                }
                continue;
            }

            foreach ($chunk as $espnId => $pos) {
                $response = $responses[(string) $espnId] ?? null;
                $trend = $this->parseResponse($response, $pos, $espnId);
                $out[$espnId] = $trend;

                // Persist to cache under the same key the single fetch uses so
                // a subsequent fetch($id, $pos) hits the warm value without a
                // second request.
                $key = \App\Support\CacheSchema::key('nfl.usage.trend', $espnId, $pos, $year);
                Cache::put($key, $trend, self::CACHE_TTL_SECONDS);
            }
        }

        return $out;
    }

    /**
     * Shared post-fetch parse used by both the serial `fetch` path (via
     * `fetchTrend`) and the pooled `fetchMany` path.
     */
    private function parseResponse(mixed $response, string $position, int $espnId): ?NflUsageTrend
    {
        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }
        $body = $response->json();
        if (! is_array($body)) {
            return null;
        }
        try {
            return $this->parseGamelog($body, $position);
        } catch (Throwable $e) {
            Log::warning('NflUsageTrendService: parse failed', [
                'espn_id' => $espnId,
                'pos'     => $position,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Current season year for the cache key. Reads the harness clock so
     * tests can freeze CarbonImmutable::setTestNow() for deterministic
     * keys.
     */
    private function currentYear(): int
    {
        return (int) CarbonImmutable::now()->format('Y');
    }

    /**
     * Hit the gamelog endpoint and derive a usage trend. Returns null on
     * any upstream failure or an empty gamelog.
     */
    private function fetchTrend(int $espnId, string $position): ?NflUsageTrend
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::GAMELOG_API_BASE."/{$espnId}/gamelog");
        } catch (Throwable $e) {
            Log::warning('NflUsageTrendService: HTTP failed', [
                'espn_id' => $espnId,
                'pos'     => $position,
                'error'   => $e->getMessage(),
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
            return $this->parseGamelog($body, $position);
        } catch (Throwable $e) {
            // Any parse-time surprise (ESPN shape drift) nulls the signal
            // rather than crashing the slate.
            Log::warning('NflUsageTrendService: parse failed', [
                'espn_id' => $espnId,
                'pos'     => $position,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Parse ESPN's decoded gamelog into an NflUsageTrend.
     *
     * Same column layout as NflRecentFormService / NflRedZoneService: top-
     * level `labels` + `names` describe per-event `stats` columns; events
     * live under seasonTypes[].categories[].events[]. We flatten in
     * chronological order (which is how ESPN publishes them), use the
     * tail for the L3 window, and the full list for the season average.
     *
     * @param  array<mixed>  $body
     */
    private function parseGamelog(array $body, string $position): ?NflUsageTrend
    {
        $labels = array_map(
            fn ($n) => strtoupper((string) $n),
            (array) data_get($body, 'labels', []),
        );
        $names = array_map(
            fn ($n) => strtoupper((string) $n),
            (array) data_get($body, 'names', []),
        );
        if ($labels === [] && $names === []) {
            $labels = array_map(
                fn ($n) => strtoupper((string) $n),
                (array) data_get($body, 'seasonTypes.0.categories.0.labels', []),
            );
            $names = array_map(
                fn ($n) => strtoupper((string) $n),
                (array) data_get($body, 'seasonTypes.0.categories.0.names', []),
            );
        }

        $tgtIndex   = $this->findColumnIndex(['TGTS', 'TAR', 'TGT'], ['RECEIVINGTARGETS'], $labels, $names);
        $recIndex   = $this->findColumnIndex(['REC'],                ['RECEPTIONS'],        $labels, $names);
        $carryIndex = $this->findColumnIndex(['CAR', 'ATT'],          ['RUSHINGATTEMPTS'],  $labels, $names);
        $passIndex  = $this->findColumnIndex(['PA', 'ATT'],           ['PASSINGATTEMPTS'],  $labels, $names);

        // Flatten events across seasonTypes → categories → events, with a
        // fallback for payloads that publish `events` at the top level.
        $rows = [];
        foreach ((array) data_get($body, 'seasonTypes', []) as $st) {
            foreach ((array) data_get($st, 'categories', []) as $cat) {
                foreach ((array) data_get($cat, 'events', []) as $ev) {
                    $stats = data_get($ev, 'stats');
                    if (is_array($stats)) {
                        $rows[] = $stats;
                    }
                }
            }
        }
        if ($rows === []) {
            foreach ((array) data_get($body, 'events', []) as $ev) {
                $stats = data_get($ev, 'stats');
                if (is_array($stats)) {
                    $rows[] = $stats;
                }
            }
        }

        $games = count($rows);
        if ($games === 0) {
            return null;
        }

        $tailRows = array_slice($rows, -self::L3_WINDOW);

        // Compute the position's own snap-proxy numerator per event. For
        // RB this means "touches" (carries + receptions); for WR/TE it
        // means targets; for QB passing attempts.
        $snapNumSeason = 0.0;
        $snapNumL3     = 0.0;
        $tgtSeason     = 0.0;
        $tgtL3         = 0.0;
        $tgtAnyHit     = false; // did any event resolve a target column?

        foreach ($rows as $i => $stats) {
            [$snapNum, $targets, $hadTargets] = $this->rowUsage(
                $stats, $position, $tgtIndex, $recIndex, $carryIndex, $passIndex,
            );
            $snapNumSeason += $snapNum;
            $tgtSeason     += $targets;
            if ($hadTargets) {
                $tgtAnyHit = true;
            }
        }
        foreach ($tailRows as $stats) {
            [$snapNum, $targets, ] = $this->rowUsage(
                $stats, $position, $tgtIndex, $recIndex, $carryIndex, $passIndex,
            );
            $snapNumL3 += $snapNum;
            $tgtL3     += $targets;
        }

        $ceil = self::POSITION_SNAP_CEILING[$position];

        $snapSeason = $this->clamp01(($snapNumSeason / max(1, $games)) / $ceil);
        $snapL3     = $this->clamp01(($snapNumL3     / max(1, count($tailRows))) / $ceil);

        // Target share. QBs don't get a receiving-prop headline here, and
        // a position whose target column never resolved (an undrafted RB
        // whose role is pure early-down thump) also drops to null so the
        // drawer renders only the snap bar.
        $wantsTargets = in_array($position, ['WR', 'TE', 'RB'], true);
        if ($wantsTargets && $tgtAnyHit) {
            $targetSeason = $this->clamp01(($tgtSeason / max(1, $games)) / self::TEAM_PASS_VOLUME);
            $targetL3     = $this->clamp01(($tgtL3     / max(1, count($tailRows))) / self::TEAM_PASS_VOLUME);
        } else {
            $targetSeason = null;
            $targetL3     = null;
        }

        return new NflUsageTrend(
            snapShareL3:       $snapL3,
            snapShareSeason:   $snapSeason,
            targetShareL3:     $targetL3,
            targetShareSeason: $targetSeason,
            gamesSample:       $games,
        );
    }

    /**
     * Resolve one event row into (snapNumerator, targets, hadTargets).
     * Position-specific — kept small so the caller can call it twice
     * (season loop + L3 tail) without duplicating index-plucking logic.
     *
     * @param  array<mixed>  $stats
     * @return array{0: float, 1: float, 2: bool}
     */
    private function rowUsage(
        array $stats,
        string $position,
        ?int $tgtIndex,
        ?int $recIndex,
        ?int $carryIndex,
        ?int $passIndex,
    ): array {
        $targets = $tgtIndex !== null && isset($stats[$tgtIndex]) && is_numeric($stats[$tgtIndex])
            ? (float) $stats[$tgtIndex]
            : 0.0;
        $hadTargets = $tgtIndex !== null && isset($stats[$tgtIndex]) && is_numeric($stats[$tgtIndex]);

        $receptions = $recIndex !== null && isset($stats[$recIndex]) && is_numeric($stats[$recIndex])
            ? (float) $stats[$recIndex]
            : 0.0;
        $carries = $carryIndex !== null && isset($stats[$carryIndex]) && is_numeric($stats[$carryIndex])
            ? (float) $stats[$carryIndex]
            : 0.0;
        $passAtt = $passIndex !== null && isset($stats[$passIndex]) && is_numeric($stats[$passIndex])
            ? (float) $stats[$passIndex]
            : 0.0;

        // QB and RB can share the 'ATT' short-code — the carry index may
        // resolve to the same column as the pass index. Position gates
        // which numerator we read.
        $snapNum = match ($position) {
            'QB' => $passAtt,
            'RB' => $carries + $receptions,
            default => $targets, // WR / TE
        };

        return [$snapNum, $targets, $hadTargets];
    }

    /**
     * Locate a column index by trying short-code aliases against `labels`
     * first, then longform aliases against `names`. Returns null when
     * neither header carries the column.
     *
     * @param  array<int, string>  $shortAliases
     * @param  array<int, string>  $longAliases
     * @param  array<int, string>  $labels
     * @param  array<int, string>  $names
     */
    private function findColumnIndex(array $shortAliases, array $longAliases, array $labels, array $names): ?int
    {
        foreach ($shortAliases as $alias) {
            $hit = array_search(strtoupper($alias), $labels, true);
            if ($hit !== false) {
                return (int) $hit;
            }
            $hit = array_search(strtoupper($alias), $names, true);
            if ($hit !== false) {
                return (int) $hit;
            }
        }
        foreach ($longAliases as $alias) {
            $hit = array_search(strtoupper($alias), $names, true);
            if ($hit !== false) {
                return (int) $hit;
            }
            $hit = array_search(strtoupper($alias), $labels, true);
            if ($hit !== false) {
                return (int) $hit;
            }
        }
        return null;
    }

    private function clamp01(float $v): float
    {
        if ($v < 0.0) {
            return 0.0;
        }
        if ($v > 1.0) {
            return 1.0;
        }
        return $v;
    }
}
