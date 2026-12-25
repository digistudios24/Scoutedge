<?php

namespace App\Services;

use App\Dtos\NflRedZoneProfile;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NflRedZoneService — season-long red-zone usage profile for a single NFL
 * player, feeding TdScoreService's red-zone modifier.
 *
 * Red-zone touches are the single most predictive stat for anytime-TD
 * props — a WR with 3 red-zone targets per game outscores a WR with 12
 * total targets and 0 red-zone targets by a wide margin.
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * ESPN's free public feeds do NOT reliably expose per-player red-zone
 * TARGET / CARRY splits (the "athletes/{id}/statistics/splits?category=
 * redZone" shape either 404s or returns aggregated season totals with no
 * red-zone bucket). Attempting to filter game-log plays to red-zone-only
 * would require play-by-play data ESPN doesn't publish for free either.
 *
 * As authorised by the feature spec, this service therefore DEGRADES to a
 * proxy computed from the same gamelog endpoint NflRecentFormService uses:
 *
 *   1. Sum receivingTouchdowns across all events → recTd
 *   2. Sum rushingTouchdowns across all events → rushTd
 *   3. Divide each by games played → recTdPerGame, rushTdPerGame
 *   4. Multiply each by RZ_TOUCH_TD_SCALE (≈ inverse of the league-wide
 *      red-zone touch → TD conversion rate) so the resulting numbers
 *      land in the same range a real red-zone feed would.
 *
 * The proxy is noisy but directionally right. An RB scoring 1 TD/g is
 * getting real red-zone volume; a WR with 0 TDs over 4 games isn't. The
 * scaling factor is a rough calibration knob — adjust it if downstream
 * TD score bands drift too high or too low.
 *
 * Callers should treat totalRzTouches as an approximation, not a raw
 * count. See NflRedZoneProfile for field semantics.
 * =============================================================================
 *
 * Failure envelope: HTTP error, empty payload, insufficient sample
 * (< 2 games), unparseable body → null. Never throws.
 */
class NflRedZoneService
{
    /** @var array<int, array<string, float|int>>|null play-by-play red-zone map, loaded once per instance */
    private ?array $pbp = null;

    /**
     * Reuse the ESPN common/v3 athlete gamelog endpoint — same URL family
     * NflRecentFormService already hits, so the tests / route can share
     * fixtures.
     */
    private const GAMELOG_API_BASE = 'https://site.web.api.espn.com/apis/common/v3/sports/football/nfl/athletes';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** 24 hours — season-long red-zone usage changes slowly. */
    private const CACHE_TTL_SECONDS = 86400;

    /**
     * Minimum games played to trust the sample. A player with 0 or 1 game
     * on the season carries too little signal — return null so the score
     * modifier stays off rather than firing on one lucky opener.
     */
    private const MIN_GAMES_FOR_SIGNAL = 2;

    /**
     * TD-to-RZ-touch scaling factor. League-wide, roughly 1 in 4 red-zone
     * touches (targets + carries) turns into a TD, so scaling TDs/g by 4
     * lands the proxy in the same numeric range a real red-zone feed would
     * report. Adjust upward if the score modifier fires too rarely,
     * downward if it fires on garbage volume.
     */
    private const RZ_TOUCH_TD_SCALE = 4.0;

    /**
     * Fetch a player's season-long red-zone usage profile.
     *
     * Returns null on:
     *   - non-positive espn id
     *   - HTTP failure / non-2xx
     *   - malformed / empty body
     *   - fewer than MIN_GAMES_FOR_SIGNAL games in the sample
     *
     * Never throws.
     */
    public function getProfileFor(int $espnId): ?NflRedZoneProfile
    {
        if ($espnId <= 0) {
            return null;
        }

        // Real red-zone usage from nflverse play-by-play first. When that
        // dataset loaded, a player missing from it has no red-zone sample.
        $this->pbp ??= app(\App\Services\Nfl\NflRedZoneUsageService::class)->dataset();
        if ($this->pbp !== []) {
            $u = $this->pbp[$espnId] ?? null;
            if ($u === null) {
                return null;
            }

            return new NflRedZoneProfile(
                espnId:           $espnId,
                rzTargetsPerGame: (float) $u['rz_tgt_pg'],
                rzCarriesPerGame: (float) $u['rz_car_pg'],
                totalRzTouches:   (float) $u['rz_per_game'],
                xtdPerGame:       (float) $u['xtd_per_game'],
                xtdShare:         (float) $u['xtd_share'],
                glPerGame:        (float) $u['gl_per_game'],
                glShare:          (float) $u['gl_share'],
                xtdPerGameRecent: (float) $u['xtd_pg_recent'],
                xtdShareRecent:   (float) $u['xtd_share_recent'],
                gamesPlayed:      (int) $u['gp'],
                goalLineCarries:  (int) $u['g5_carries'],
                source:           'pbp',
            );
        }

        $year = $this->currentYear();
        $key  = \App\Support\CacheSchema::key('nfl.redzone', $espnId, $year);

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($espnId) {
            return $this->fetchProfile($espnId);
        });
    }

    /**
     * Current season year for the cache key. Uses the harness clock so
     * tests can freeze CarbonImmutable::setTestNow() and get deterministic
     * keys.
     */
    private function currentYear(): int
    {
        return (int) CarbonImmutable::now()->format('Y');
    }

    /**
     * Hit the gamelog endpoint and derive a red-zone profile from all
     * events. Returns null on any upstream failure or insufficient sample.
     */
    private function fetchProfile(int $espnId): ?NflRedZoneProfile
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::GAMELOG_API_BASE."/{$espnId}/gamelog");
        } catch (Throwable $e) {
            Log::warning('NflRedZoneService: HTTP failed', [
                'espn_id' => $espnId,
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
            return $this->parseGamelog($body, $espnId);
        } catch (Throwable $e) {
            // Any parse-time surprise (ESPN shape drift) nulls the signal
            // rather than crashing the slate.
            Log::warning('NflRedZoneService: parse failed', [
                'espn_id' => $espnId,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Parse ESPN's decoded gamelog JSON into an NflRedZoneProfile.
     *
     * Same layout convention as NflRecentFormService: top-level `labels`
     * and `names` describe per-event `stats` columns; events live under
     * seasonTypes[].categories[].events[]. We aggregate ALL events on the
     * season (this is a season-long profile, not a rolling window).
     *
     * A sample below MIN_GAMES_FOR_SIGNAL games returns null — one 3-TD
     * outburst on opening night shouldn't lift a player into the elite
     * red-zone band.
     *
     * @param  array<mixed>  $body
     */
    private function parseGamelog(array $body, int $espnId): ?NflRedZoneProfile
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

        $recIndex = $this->findColumnIndex(
            ['REC-TD', 'RECTD', 'RTD'],
            ['RECEIVINGTOUCHDOWNS'],
            $labels,
            $names,
        );
        $rushIndex = $this->findColumnIndex(
            ['RUSH-TD', 'RUSHTD'],
            ['RUSHINGTOUCHDOWNS'],
            $labels,
            $names,
        );

        // Flatten every event across seasonTypes → categories → events.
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
        if ($games < self::MIN_GAMES_FOR_SIGNAL) {
            return null;
        }

        $recTdTotal  = 0;
        $rushTdTotal = 0;
        foreach ($rows as $stats) {
            if ($recIndex !== null && isset($stats[$recIndex]) && is_numeric($stats[$recIndex])) {
                $recTdTotal += (int) round((float) $stats[$recIndex]);
            }
            if ($rushIndex !== null && isset($stats[$rushIndex]) && is_numeric($stats[$rushIndex])) {
                $rushTdTotal += (int) round((float) $stats[$rushIndex]);
            }
        }

        // If neither column resolved, we have no signal — nulling out
        // keeps a defensive-only player (parsed as a skill-position row
        // but really irrelevant) from ever triggering the modifier.
        if ($recIndex === null && $rushIndex === null) {
            return null;
        }

        // Convert TDs/g → approximate RZ touches/g via a fixed scale.
        // See RZ_TOUCH_TD_SCALE docblock for the calibration rationale.
        $recTdPerGame  = $recIndex !== null  ? $recTdTotal  / max(1, $games) : null;
        $rushTdPerGame = $rushIndex !== null ? $rushTdTotal / max(1, $games) : null;

        $rzTargetsPerGame = $recTdPerGame  === null ? null : $recTdPerGame  * self::RZ_TOUCH_TD_SCALE;
        $rzCarriesPerGame = $rushTdPerGame === null ? null : $rushTdPerGame * self::RZ_TOUCH_TD_SCALE;

        $totalRzTouches = ($rzTargetsPerGame ?? 0.0) + ($rzCarriesPerGame ?? 0.0);

        return new NflRedZoneProfile(
            espnId:           $espnId,
            rzTargetsPerGame: $rzTargetsPerGame,
            rzCarriesPerGame: $rzCarriesPerGame,
            totalRzTouches:   $totalRzTouches,
        );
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
}
