<?php

namespace App\Services;

use App\Dtos\BatterSplits;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BatterSplitsService — pulls a batter's L/R platoon OPS + ISO from the
 * MLB StatsAPI statSplits endpoint (sitCodes=vl,vr).
 *
 * Feeds the propalytics-style HR score's "split modifier": a batter with
 * .950 OPS vs LHP facing a LHP is a much better target than his season
 * line implies. The modifier only fires for the split matching the
 * opposing pitcher's hand — see BatterSplits::relevantOps().
 *
 * Behaviour parallels PlayerStatsService — the public StatsAPI is keyless
 * but not always fast, so every call is:
 *   · Cached per (mlbId, year) for 24 hours. Season splits update at most
 *     once a day; anything shorter is wasted requests.
 *   · Wrapped in try/catch. Any timeout, non-2xx, or malformed JSON
 *     collapses to null so the /today slate never breaks because one
 *     player's split fetch failed.
 */
class BatterSplitsService
{
    /** MLB StatsAPI base URL. */
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** 24 hours — splits update daily at most. */
    private const CACHE_TTL_SECONDS = 86_400;

    /**
     * Fetch a batter's vs-LHP / vs-RHP OPS and ISO for the current season.
     *
     * Returns null on any upstream failure OR when the batter has no
     * split data at all (rookie without enough PAs to break out by hand).
     * A partial answer — e.g. OPS vs LHP present, vs RHP missing — comes
     * back as a BatterSplits with only the known fields populated.
     * Never throws.
     */
    public function getSplits(int $mlbId): ?BatterSplits
    {
        if ($mlbId <= 0) {
            return null;
        }

        $year = CarbonImmutable::now()->year;
        $key  = \App\Support\CacheSchema::key('mlb.splits', $mlbId, $year);

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($mlbId, $year) {
            return $this->fetchSplits($mlbId, $year);
        });
    }

    /**
     * Hit the statSplits endpoint and parse both sitCodes. Returns null on
     * any upstream failure or when the response carries no split rows at
     * all — an empty splits array is a "no data yet" signal upstream so
     * we bubble null and let the HR score treat this batter as unsplit.
     */
    private function fetchSplits(int $mlbId, int $year): ?BatterSplits
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::MLB_BASE."/people/{$mlbId}/stats", [
                    'stats'    => 'statSplits',
                    'group'    => 'hitting',
                    'season'   => $year,
                    'sitCodes' => 'vl,vr',
                ]);
        } catch (Throwable $e) {
            Log::warning('BatterSplitsService: HTTP failed', [
                'mlb_id' => $mlbId,
                'year'   => $year,
                'error'  => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        $splits = data_get($response->json(), 'stats.0.splits');
        if (! is_array($splits) || $splits === []) {
            return null;
        }

        $vl = null;
        $vr = null;

        foreach ($splits as $s) {
            $code = data_get($s, 'split.code');
            $stat = $s['stat'] ?? null;
            if (! is_array($stat)) {
                continue;
            }
            if ($code === 'vl') {
                $vl = $stat;
            } elseif ($code === 'vr') {
                $vr = $stat;
            }
        }

        if ($vl === null && $vr === null) {
            return null;
        }

        return new BatterSplits(
            opsVsLhp: $this->parseNumeric($vl['ops'] ?? null),
            opsVsRhp: $this->parseNumeric($vr['ops'] ?? null),
            isoVsLhp: $this->deriveIso($vl),
            isoVsRhp: $this->deriveIso($vr),
        );
    }

    /**
     * ISO = SLG − AVG. Returns null when either input is missing or
     * unparseable — silent zeroing would poison the HR score modifier.
     *
     * @param  array<string, mixed>|null  $stat
     */
    private function deriveIso(?array $stat): ?float
    {
        if ($stat === null) {
            return null;
        }
        $slg = $this->parseNumeric($stat['slg'] ?? null);
        $avg = $this->parseNumeric($stat['avg'] ?? null);
        if ($slg === null || $avg === null) {
            return null;
        }
        return max(0.0, $slg - $avg);
    }

    /**
     * Parse a StatsAPI rate value ("0.487" / ".487" / 0.487) into a float.
     * Returns null on missing / sentinel / unparseable input.
     */
    private function parseNumeric(mixed $v): ?float
    {
        if ($v === null || $v === '' || $v === '-.--' || $v === '.---') {
            return null;
        }
        if (is_numeric($v)) {
            return (float) $v;
        }
        return null;
    }
}
