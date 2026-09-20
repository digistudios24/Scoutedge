<?php

namespace App\Services;

use App\Dtos\PitcherArsenal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PitcherArsenalService — the propalytics-style pitch mix panel data
 * source for a single starting pitcher.
 *
 * Wraps the free MLB StatsAPI `pitchArsenal` endpoint:
 *   https://statsapi.mlb.com/api/v1/people/{id}/stats?stats=pitchArsenal
 *
 * The free tier returns usage % per pitch type but NOT HR/9 or opponent
 * SLG per pitch — those come from Statcast (paid / internal). The service
 * leaves those fields as null in the returned DTO and the drawer renders
 * "—" for them. This keeps the shape stable and lets a later upgrade to
 * a paid data source populate the same fields without a schema change.
 *
 * Design notes:
 *   · Cache: `mlb.arsenal.{pitcherId}.{year}` — 6h TTL (a starter's pitch
 *     mix doesn't shift meaningfully day-to-day; a cache miss during a
 *     drawer open is worse than a 6h stale mix).
 *   · Fringe pitches (< 3% usage) are dropped so the panel doesn't show
 *     a 1% "eephus" row that clutters the view.
 *   · Top 5 pitches by usage are returned, sorted usage DESC.
 *   · On any failure — timeout, non-2xx, malformed JSON, or no arsenal for
 *     the pitcher — returns null. NEVER throws; the drawer must render
 *     without the arsenal section when this returns null.
 *
 * Pitch-type normalisation mirrors MlbMatchupService::PITCH_BUCKETS so the
 * founder sees the same names across the flag form's matchup panel and the
 * /today drawer.
 */
class PitcherArsenalService
{
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    private const TIMEOUT_SECONDS = 8;

    /** 6 hours. */
    private const CACHE_TTL_SECONDS = 21_600;

    /** Drop pitches used less than this share of the time. */
    private const FRINGE_USAGE_MIN = 3.0;

    /** Return no more than N pitches. */
    private const MAX_PITCHES = 5;

    /**
     * Normalised human labels for common pitch types. Same set as the
     * matchup panel's buckets but expanded — the drawer shows the pitch
     * NAME (Four-Seam Fastball, Slider, ...) rather than the compressed
     * family buckets, so a "Sweeper" is not collapsed into "Slider".
     *
     * @var array<string, string>
     */
    private const PITCH_LABELS = [
        'ff'  => 'Four-Seam Fastball',
        'fa'  => 'Fastball',
        'ft'  => 'Two-Seam Fastball',
        'fc'  => 'Cutter',
        'si'  => 'Sinker',
        'sf'  => 'Split-Finger',
        'sl'  => 'Slider',
        'st'  => 'Sweeper',
        'sv'  => 'Slurve',
        'ch'  => 'Changeup',
        'fs'  => 'Split-Finger',
        'cu'  => 'Curveball',
        'kc'  => 'Knuckle Curve',
        'cs'  => 'Slow Curve',
        'eph' => 'Eephus',
        'kn'  => 'Knuckleball',
        'sc'  => 'Screwball',
    ];

    /**
     * Fetch the top-N pitch arsenal for a pitcher.
     *
     * @param  int  $pitcherMlbId  MLB person id. <= 0 returns null.
     */
    public function getArsenal(int $pitcherMlbId): ?PitcherArsenal
    {
        if ($pitcherMlbId <= 0) {
            return null;
        }

        $season = (int) date('Y');
        $cacheKey = \App\Support\CacheSchema::key('mlb.arsenal', $pitcherMlbId, $season);

        // Cache::remember doesn't distinguish "not fetched" from "fetched
        // null" — that's fine here: a repeat hit within 6h on a pitcher
        // whose arsenal isn't published should keep returning null without
        // banging on the endpoint.
        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($pitcherMlbId, $season) {
            return $this->fetch($pitcherMlbId, $season);
        });
    }

    /**
     * Perform the HTTP fetch + parse. Called from the cache closure.
     */
    private function fetch(int $pitcherMlbId, int $season): ?PitcherArsenal
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::MLB_BASE."/people/{$pitcherMlbId}/stats", [
                    'stats'  => 'pitchArsenal',
                    'season' => $season,
                    'group'  => 'pitching',
                ]);
        } catch (Throwable $e) {
            Log::warning('PitcherArsenalService: HTTP failed', [
                'pitcher_id' => $pitcherMlbId,
                'season'     => $season,
                'error'      => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        $splits = data_get($response->json(), 'stats.0.splits', []);
        if (! is_array($splits) || $splits === []) {
            return null;
        }

        /** @var array<int, array{name: string, usage: float, hrPer9: ?float, opponentSlg: ?float}> $rows */
        $rows = [];

        foreach ($splits as $s) {
            $stat = $s['stat'] ?? [];
            if (! is_array($stat)) {
                continue;
            }

            $usage = $this->parsePercentage($stat['percentage'] ?? null);
            if ($usage === null || $usage < self::FRINGE_USAGE_MIN) {
                continue;
            }

            $name = $this->pitchLabel($stat);
            if ($name === null) {
                continue;
            }

            $rows[] = [
                'name'        => $name,
                'usage'       => round($usage, 1),
                // pitchArsenal in the free tier does not expose HR/9 per
                // pitch type. Statcast has it; the endpoint we have here
                // does not. Leave these null so the drawer can render "—"
                // rather than a misleading 0.
                'hrPer9'      => null,
                'opponentSlg' => $this->parseRate($stat['slg'] ?? null),
            ];
        }

        if ($rows === []) {
            return null;
        }

        // Sort usage DESC and trim to top N.
        usort($rows, fn ($a, $b) => $b['usage'] <=> $a['usage']);
        $rows = array_slice($rows, 0, self::MAX_PITCHES);

        return new PitcherArsenal(
            pitches:   $rows,
            updatedAt: CarbonImmutable::now()->toIso8601String(),
        );
    }

    /**
     * Resolve the human pitch name from the stat row. StatsAPI can carry
     * it in several shapes; try each in turn and fall back to the raw
     * description when we don't have a mapping.
     *
     * @param  array<string, mixed>  $stat
     */
    private function pitchLabel(array $stat): ?string
    {
        $codeCandidates = [];
        $descCandidates = [];

        $type = $stat['type'] ?? null;
        if (is_array($type)) {
            if (isset($type['code']) && is_string($type['code'])) {
                $codeCandidates[] = $type['code'];
            }
            if (isset($type['description']) && is_string($type['description'])) {
                $descCandidates[] = $type['description'];
            }
        }

        foreach (['pitchTypeCode', 'pitchTypeShortName'] as $k) {
            if (isset($stat[$k]) && is_string($stat[$k])) {
                $codeCandidates[] = $stat[$k];
            }
        }

        foreach (['pitchTypeName', 'pitchType'] as $k) {
            $v = $stat[$k] ?? null;
            if (is_string($v)) {
                $descCandidates[] = $v;
            } elseif (is_array($v) && isset($v['description']) && is_string($v['description'])) {
                $descCandidates[] = $v['description'];
            }
        }

        foreach ($codeCandidates as $code) {
            $key = strtolower(trim($code));
            if ($key !== '' && isset(self::PITCH_LABELS[$key])) {
                return self::PITCH_LABELS[$key];
            }
        }

        // Fall back to the first non-empty description — better to render
        // "Forkball" verbatim than to hide the row.
        foreach ($descCandidates as $desc) {
            $desc = trim($desc);
            if ($desc !== '') {
                return $desc;
            }
        }

        return null;
    }

    /**
     * Parse the arsenal usage percentage. StatsAPI historically returns
     * either a decimal ('0.462') or a string percent ('46.2%'); normalise
     * to a 0..100 float. Mirrors MlbMatchupService::parsePercentage.
     */
    private function parsePercentage(mixed $raw): ?float
    {
        if ($raw === null) {
            return null;
        }

        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '' || $raw === '-.--') {
                return null;
            }
            if (str_ends_with($raw, '%')) {
                $raw = rtrim($raw, '%');
            }
        }

        if (! is_numeric($raw)) {
            return null;
        }

        $v = (float) $raw;

        return $v <= 1.0 ? $v * 100.0 : $v;
    }

    /**
     * Parse a baseball-style rate stat ('.287') as a float. Null on
     * unparseable inputs so downstream calls can tell "missing" from 0.
     */
    private function parseRate(mixed $raw): ?float
    {
        if ($raw === null || $raw === '' || $raw === '-.--' || $raw === '.---') {
            return null;
        }
        if (! is_numeric($raw)) {
            return null;
        }
        return (float) $raw;
    }
}
