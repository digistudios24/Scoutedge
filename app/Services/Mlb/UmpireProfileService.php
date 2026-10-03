<?php

declare(strict_types=1);

namespace App\Services\Mlb;

use App\Dtos\UmpireProfile;
use App\Support\CacheSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UmpireProfileService — season-level home-plate umpire tendencies for an
 * MLB game, surfaced in the pick-analysis drawer's "Home Plate Umpire"
 * section and the HR score ±2 nudge.
 *
 * Flow:
 *   1. Flag gate (`features.mlb_umpire_panel` config key, env
 *      `FEATURE_MLB_UMPIRE`). OFF → every call short-circuits to null
 *      with ZERO HTTP calls; prod ships this feature dark between seasons.
 *   2. Resolve the home-plate umpire for the given gamePk via the public
 *      MLB StatsAPI schedule endpoint with `hydrate=officials`. The HP
 *      umpire is the officials[] row whose officialType === "Home Plate".
 *   3. Hydrate that umpire's season K% / BB% / BABIP from live stats where
 *      possible, else fall back to the bundled seed fixture (see data
 *      honesty note below). Result cached 12h per (umpire_id, season).
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * StatsAPI exposes officials on the schedule endpoint (verified public API
 * surface), but a per-umpire season-stats endpoint is NOT officially
 * documented. The URL `/api/v1/people/{umpire_id}/stats?stats=season&
 * group=umpire` has been observed to return either 404 or an empty splits
 * array in the wild — StatsAPI treats officials as `people` for identity
 * only, not for stat-group aggregation.
 *
 * This service therefore DEGRADES to a bundled JSON fixture seeded at
 * `database/data/mlb/umpire_stats_2026.json`. The fixture ships with
 * illustrative 2026 numbers (the seed file carries the "illustrative pending
 * real data" disclaimer at its `_note` key) and a nightly artisan command
 * is expected to refresh it once the 2027 season generates sample size.
 *
 * The DTO's `sourceLabel` is set to "StatsAPI live" when the live endpoint
 * returns usable data and "fixture · <season>" otherwise, so the UI can
 * caption the provenance without the service lying about it. Same pattern
 * as NflDefenseEpaService's proxy honesty.
 * =============================================================================
 *
 * Failure envelope: feature flag OFF, no gamePk, no HP umpire assigned,
 * HTTP timeout / non-2xx / malformed JSON, or a lookup miss on BOTH live
 * and fixture → null. Never throws. The /today slate must render whether
 * or not the umpire resolves.
 */
class UmpireProfileService
{
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 6;

    /** 12 hours — HP umpire assignments & season stats don't drift intra-day. */
    private const CACHE_TTL_SECONDS = 43_200;

    /** Tendency thresholds, as decimal K%. */
    private const K_PITCHER_FRIENDLY = 0.245;

    private const K_HITTER_FRIENDLY  = 0.205;

    public function __construct(
        private readonly ?string $fixturePath = null,
    ) {
    }

    /**
     * Feature-flag gate. Reads `scoutedge.features.mlb_umpire_panel`.
     * Honoured by every call that could touch the network OR hydrate a
     * fixture — one branch to flip, one branch to test.
     */
    public function isEnabled(): bool
    {
        return (bool) Config::get('scoutedge.features.mlb_umpire_panel', false);
    }

    /**
     * Fetch the HP umpire profile for one MLB game. Null on any failure
     * (including flag off). Never throws.
     */
    public function forGame(int $mlbGameId): ?UmpireProfile
    {
        if (! $this->isEnabled()) {
            return null;
        }
        if ($mlbGameId <= 0) {
            return null;
        }

        $official = $this->resolveHomePlateOfficial($mlbGameId);
        if ($official === null) {
            return null;
        }

        $season = (int) date('Y');

        return Cache::remember(
            CacheSchema::key('mlb.umpire', $official['id'], $season),
            self::CACHE_TTL_SECONDS,
            function () use ($official, $season): ?UmpireProfile {
                return $this->buildProfile($official['id'], $official['name'], $season);
            },
        );
    }

    // ---- internals ---------------------------------------------------------

    /**
     * Resolve the home-plate umpire's StatsAPI id + name for a gamePk via
     * the schedule endpoint with `hydrate=officials`. Returns null on any
     * failure — the DTO is null-safe downstream.
     *
     * @return array{id: int, name: string}|null
     */
    private function resolveHomePlateOfficial(int $gamePk): ?array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::MLB_BASE.'/schedule', [
                    'sportId' => 1,
                    'gamePk'  => $gamePk,
                    'hydrate' => 'officials',
                ]);
        } catch (Throwable $e) {
            Log::warning('UmpireProfileService: schedule HTTP failed', [
                'game_pk' => $gamePk,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $dates = data_get($response->json(), 'dates', []);
        if (! is_array($dates)) {
            return null;
        }

        foreach ($dates as $day) {
            $games = data_get($day, 'games', []);
            if (! is_array($games)) {
                continue;
            }
            foreach ($games as $game) {
                $pk = data_get($game, 'gamePk');
                if (! is_numeric($pk) || (int) $pk !== $gamePk) {
                    continue;
                }
                $officials = data_get($game, 'officials', []);
                if (! is_array($officials)) {
                    return null;
                }
                foreach ($officials as $o) {
                    $type = (string) data_get($o, 'officialType', '');
                    if (strcasecmp($type, 'Home Plate') !== 0) {
                        continue;
                    }
                    $id = data_get($o, 'official.id');
                    $name = data_get($o, 'official.fullName');
                    if (! is_numeric($id) || ! is_string($name) || $name === '') {
                        return null;
                    }
                    return ['id' => (int) $id, 'name' => $name];
                }
            }
        }

        return null;
    }

    /**
     * Build an UmpireProfile from either the live StatsAPI people-stats
     * endpoint (if it responds with a usable season row) or the bundled
     * fixture. Null when neither resolves.
     */
    private function buildProfile(int $umpireId, string $name, int $season): ?UmpireProfile
    {
        $live = $this->fetchLiveSeasonStats($umpireId, $season);
        if ($live !== null) {
            return $this->makeProfile(
                umpireId:     $umpireId,
                name:         $name,
                kRate:        $live['k_rate'],
                bbRate:       $live['bb_rate'],
                babip:        $live['babip'],
                gamesSample:  $live['games'],
                sourceLabel:  'StatsAPI live',
            );
        }

        $seed = $this->fetchFixtureStats($umpireId);
        if ($seed === null) {
            return null;
        }

        return $this->makeProfile(
            umpireId:    $umpireId,
            name:        $seed['name'] ?: $name,
            kRate:       $seed['k_rate'],
            bbRate:      $seed['bb_rate'],
            babip:       $seed['babip'],
            gamesSample: $seed['games'],
            sourceLabel: 'fixture · '.($seed['season'] ?? ($season - 1)).' season',
        );
    }

    /**
     * Attempt the undocumented StatsAPI umpire-group season endpoint. Treats
     * every failure mode (404, non-2xx, malformed JSON, empty splits,
     * missing fields) as "not available" and returns null so the fixture
     * branch can take over.
     *
     * @return array{k_rate: float, bb_rate: float, babip: float, games: int}|null
     */
    private function fetchLiveSeasonStats(int $umpireId, int $season): ?array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::MLB_BASE."/people/{$umpireId}/stats", [
                    'stats'  => 'season',
                    'season' => $season,
                    'group'  => 'umpire',
                ]);
        } catch (Throwable $e) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $stat = data_get($response->json(), 'stats.0.splits.0.stat');
        if (! is_array($stat) || $stat === []) {
            return null;
        }

        $k    = $this->readRate($stat, ['kRate', 'strikeOutRate', 'strikeouts_per_pa']);
        $bb   = $this->readRate($stat, ['bbRate', 'walkRate', 'walks_per_pa']);
        $babi = $this->readRate($stat, ['babip', 'babipAllowed']);
        $games = $this->readInt($stat, ['gamesWorked', 'games', 'gamesPlayed']);

        if ($k === null || $bb === null || $babi === null) {
            return null;
        }

        return [
            'k_rate'  => $k,
            'bb_rate' => $bb,
            'babip'   => $babi,
            'games'   => $games ?? 0,
        ];
    }

    /**
     * Look the umpire up in the bundled seed fixture. Returns null when the
     * fixture is unreadable, malformed, or carries no row for this id.
     *
     * @return array{name: string, k_rate: float, bb_rate: float, babip: float, games: int, season: int}|null
     */
    private function fetchFixtureStats(int $umpireId): ?array
    {
        $path = $this->fixturePath ?? database_path('data/mlb/umpire_stats_2026.json');
        if (! is_readable($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        $json = json_decode($raw, true);
        if (! is_array($json)) {
            return null;
        }

        $rows = $json['umpires'] ?? null;
        if (! is_array($rows)) {
            return null;
        }

        $row = $rows[(string) $umpireId] ?? null;
        if (! is_array($row)) {
            return null;
        }

        $name  = (string) ($row['name']    ?? '');
        $k     = $row['k_rate']  ?? null;
        $bb    = $row['bb_rate'] ?? null;
        $babip = $row['babip']   ?? null;
        $games = $row['games']   ?? 0;

        if (! is_numeric($k) || ! is_numeric($bb) || ! is_numeric($babip)) {
            return null;
        }

        // The fixture file is named for its season; parse once so the
        // sourceLabel can caption e.g. "fixture · 2026 season" instead of
        // guessing against the current calendar year.
        $season = 2026;
        if (preg_match('/umpire_stats_(\d{4})\.json$/', $path, $m)) {
            $season = (int) $m[1];
        }

        return [
            'name'    => $name,
            'k_rate'  => (float) $k,
            'bb_rate' => (float) $bb,
            'babip'   => (float) $babip,
            'games'   => (int) $games,
            'season'  => $season,
        ];
    }

    /**
     * Assemble the DTO + classify tendency from K%.
     */
    private function makeProfile(
        int $umpireId,
        string $name,
        float $kRate,
        float $bbRate,
        float $babip,
        int $gamesSample,
        string $sourceLabel,
    ): UmpireProfile {
        return new UmpireProfile(
            name:         $name,
            mlbId:        $umpireId,
            kRate:        $kRate,
            bbRate:       $bbRate,
            babipAllowed: $babip,
            gamesSample:  $gamesSample,
            tendencyTag:  $this->tendencyFor($kRate),
            sourceLabel:  $sourceLabel,
        );
    }

    /**
     * Classify a K% (0..1) into one of three tendency buckets. Edges are
     * closed so a value exactly ON the boundary lands with the pitcher/
     * hitter side (never NEUTRAL) — spec says "≥" / "≤" bounds.
     */
    public function tendencyFor(float $kRate): string
    {
        if ($kRate >= self::K_PITCHER_FRIENDLY) {
            return UmpireProfile::TAG_PITCHER_FRIENDLY;
        }
        if ($kRate <= self::K_HITTER_FRIENDLY) {
            return UmpireProfile::TAG_HITTER_FRIENDLY;
        }
        return UmpireProfile::TAG_NEUTRAL;
    }

    /**
     * Read a decimal rate from a stat row that might carry the value as a
     * numeric or a stringly-typed "0.246" / "24.6%". Returns null when no
     * key resolves or the value doesn't parse.
     *
     * @param  array<string, mixed>  $stat
     * @param  array<int, string>    $keys
     */
    private function readRate(array $stat, array $keys): ?float
    {
        foreach ($keys as $k) {
            $v = $stat[$k] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            if (is_string($v)) {
                $v = trim($v);
                if (str_ends_with($v, '%')) {
                    $v = (float) rtrim($v, '%') / 100.0;
                }
            }
            if (! is_numeric($v)) {
                continue;
            }
            $f = (float) $v;
            // Values > 1 are percent-shaped (e.g. 24.6); normalise.
            return $f > 1.0 ? $f / 100.0 : $f;
        }
        return null;
    }

    /**
     * @param  array<string, mixed>  $stat
     * @param  array<int, string>    $keys
     */
    private function readInt(array $stat, array $keys): ?int
    {
        foreach ($keys as $k) {
            $v = $stat[$k] ?? null;
            if (is_numeric($v)) {
                return (int) $v;
            }
        }
        return null;
    }
}
