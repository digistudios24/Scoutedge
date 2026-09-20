<?php

namespace App\Services;

use App\Dtos\RecentForm;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * RecentFormService — pulls a batter's last-N game HR total from the MLB
 * StatsAPI gameLog endpoint.
 *
 * Feeds the propalytics-style HR score's "recent form" modifier: a hitter
 * with 3+ HR in the last 10 games gets a bigger score bump than one with
 * none, catching hot streaks the season line washes out.
 *
 * Behaviour parallels PlayerStatsService — the public StatsAPI is keyless
 * but not always fast, so every call is:
 *   · Cached per (mlbId, year, N) for 1 hour. Fresh enough for daily-use
 *     picks, cheap enough to re-fetch when a cache warm-up hits.
 *   · Wrapped in try/catch. Any timeout, non-2xx, or malformed JSON
 *     collapses to null so the /today slate never breaks because one
 *     player's game log failed.
 */
class RecentFormService
{
    /** MLB StatsAPI base URL. */
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** 1 hour — daily picks don't need sub-hour freshness. */
    private const CACHE_TTL_SECONDS = 3600;

    /**
     * Fetch a batter's last-N-games HR count and aggregate SLG.
     *
     * Returns null on any upstream failure OR when the player has no
     * hitting game log for the season (e.g. rookie yet to appear, pitcher
     * with no plate appearances). Never throws.
     */
    public function getRecentForm(int $mlbId, int $lastNGames = 10): ?RecentForm
    {
        if ($mlbId <= 0 || $lastNGames <= 0) {
            return null;
        }

        $year = CarbonImmutable::now()->year;
        $key  = \App\Support\CacheSchema::key('mlb.recent_form', $mlbId, $year, "n{$lastNGames}");

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($mlbId, $year, $lastNGames) {
            return $this->fetchRecentForm($mlbId, $year, $lastNGames);
        });
    }

    /**
     * Hit the gameLog endpoint and aggregate the last N rows. Returns null
     * on any upstream failure. An empty splits list is still a valid answer
     * (RecentForm(0, 0, null)) — we only nullify when the network layer or
     * the JSON shape itself breaks.
     */
    private function fetchRecentForm(int $mlbId, int $year, int $lastNGames): ?RecentForm
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::MLB_BASE."/people/{$mlbId}/stats", [
                    'stats'  => 'gameLog',
                    'group'  => 'hitting',
                    'season' => $year,
                    'limit'  => $lastNGames,
                ]);
        } catch (Throwable $e) {
            Log::warning('RecentFormService: HTTP failed', [
                'mlb_id' => $mlbId,
                'year'   => $year,
                'n'      => $lastNGames,
                'error'  => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        $splits = data_get($response->json(), 'stats.0.splits');
        if (! is_array($splits)) {
            return null;
        }

        // StatsAPI returns splits in chronological order — the LAST N rows
        // are the most recent games.
        $tail = array_slice($splits, -$lastNGames);

        $hr = $ab = $h = $d = $t = 0;

        foreach ($tail as $s) {
            $st = $s['stat'] ?? [];
            if (! is_array($st)) {
                continue;
            }
            $hr += (int) ($st['homeRuns']  ?? 0);
            $ab += (int) ($st['atBats']    ?? 0);
            $h  += (int) ($st['hits']      ?? 0);
            $d  += (int) ($st['doubles']   ?? 0);
            $t  += (int) ($st['triples']   ?? 0);
        }

        // SLG = (1B + 2·2B + 3·3B + 4·HR) / AB. 1B = hits − 2B − 3B − HR.
        $slg = null;
        if ($ab > 0) {
            $singles = max(0, $h - $d - $t - $hr);
            $tb = $singles + 2 * $d + 3 * $t + 4 * $hr;
            $slg = $tb / $ab;
        }

        return new RecentForm(
            hrCount:      $hr,
            gamesCounted: count($tail),
            recentSlg:    $slg,
        );
    }
}
