<?php

namespace App\Services;

use App\Data\MlbStadiums;
use App\Dtos\WeatherReading;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WeatherService — pulls current conditions from Open-Meteo and derives
 * ballpark-relevant booleans used by the MLB flag form.
 *
 * Design notes:
 *   · Open-Meteo is a free, keyless forecast API. We ask for temperature in
 *     °F and wind speed in mph so the DTO carries the units the form uses.
 *   · Open-Meteo reports `wind_direction_10m` as the direction the wind is
 *     coming FROM (meteorological convention). "Blowing toward" is
 *     (from + 180) mod 360 — the DTO stores the toward-value so downstream
 *     code (and the compass label) reads naturally.
 *   · Results are cached per (team, YYYY-MM-DD-HH) for 60 minutes; hourly
 *     granularity is plenty for "is the wind blowing out right now".
 *   · Any failure — network error, non-200, malformed body, missing
 *     stadium — returns null. The form MUST still work without weather.
 */
class WeatherService
{
    /** Open-Meteo current-conditions endpoint. */
    private const ENDPOINT = 'https://api.open-meteo.com/v1/forecast';

    /** HTTP timeout for the upstream call, seconds. */
    private const TIMEOUT_SECONDS = 5;

    /** Cache TTL, seconds. */
    private const CACHE_TTL_SECONDS = 3600;

    /**
     * ± tolerance (degrees) around the outfield bearing that still counts
     * as "wind blowing out". 60° matches the requirement.
     */
    private const OUTFIELD_TOLERANCE_DEG = 60;

    /** Temperature threshold for the "temperature_favorable" MLB factor. */
    private const FAVORABLE_TEMP_F = 70.0;

    /**
     * Fetch current conditions for the given team's home ballpark.
     *
     * @param  string  $teamCode  e.g. "NYY", case-insensitive
     * @param  CarbonImmutable|null  $when  used only for cache-key granularity
     * @return WeatherReading|null  null on any failure (never throws)
     */
    public function forStadium(string $teamCode, ?CarbonImmutable $when = null): ?WeatherReading
    {
        $stadium = MlbStadiums::findByTeamCode($teamCode);

        if ($stadium === null) {
            return null;
        }

        $when ??= CarbonImmutable::now();
        $cacheKey = sprintf(
            'weather:mlb:%s:%s',
            $stadium['team_code'],
            $when->format('Y-m-d-H'),
        );

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($stadium) {
            return $this->fetch($stadium);
        });
    }

    /**
     * Wind direction (degrees) → is it blowing toward the outfield of the
     * given team's ballpark, within ± OUTFIELD_TOLERANCE_DEG?
     *
     * Returns false when the team code is unknown — a friendlier default
     * than throwing for callers that only have a team string.
     */
    public function blowingOutForTeam(int $windDirDeg, string $teamCode): bool
    {
        $stadium = MlbStadiums::findByTeamCode($teamCode);

        if ($stadium === null) {
            return false;
        }

        return $this->isBlowingOut($windDirDeg, $stadium['outfield_direction_deg']);
    }

    /**
     * Is the temperature at/above the "hot night" threshold used by the
     * MLB temperature_favorable factor?
     */
    public function isFavorableTemperature(float $tempF): bool
    {
        return $tempF >= self::FAVORABLE_TEMP_F;
    }

    // ---- internals -------------------------------------------------------

    /**
     * @param  array{
     *     team_code: string, name: string, city: string,
     *     latitude: float, longitude: float, outfield_direction_deg: int
     * }  $stadium
     */
    private function fetch(array $stadium): ?WeatherReading
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::ENDPOINT, [
                    'latitude'         => $stadium['latitude'],
                    'longitude'        => $stadium['longitude'],
                    'current'          => 'temperature_2m,wind_speed_10m,wind_direction_10m',
                    'temperature_unit' => 'fahrenheit',
                    'wind_speed_unit'  => 'mph',
                ]);
        } catch (Throwable $e) {
            Log::warning('WeatherService: HTTP request failed', [
                'team'  => $stadium['team_code'],
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response->successful()) {
            Log::warning('WeatherService: non-2xx response', [
                'team'   => $stadium['team_code'],
                'status' => $response->status(),
            ]);
            return null;
        }

        $body = $response->json();
        $current = is_array($body) ? ($body['current'] ?? null) : null;

        if (! is_array($current)) {
            return null;
        }

        // Missing values would poison the DTO — bail rather than fake zeros.
        if (! isset($current['temperature_2m'], $current['wind_speed_10m'], $current['wind_direction_10m'])) {
            return null;
        }

        $tempF   = (float) $current['temperature_2m'];
        $windMph = (float) $current['wind_speed_10m'];

        // Open-Meteo reports the direction wind comes FROM; convert to
        // the direction it's blowing TOWARD so downstream code reads
        // naturally ("wind blowing toward center field").
        $fromDeg   = (int) round((float) $current['wind_direction_10m']);
        $towardDeg = (($fromDeg + 180) % 360 + 360) % 360;

        $blowingOut = $this->isBlowingOut($towardDeg, $stadium['outfield_direction_deg']);

        return new WeatherReading(
            temperature_f:      $tempF,
            wind_speed_mph:     $windMph,
            wind_direction_deg: $towardDeg,
            blowing_out:        $blowingOut,
        );
    }

    /**
     * Shortest angular distance between two compass bearings ≤ tolerance?
     * Works with any int inputs, including negative or >360 values.
     */
    private function isBlowingOut(int $windTowardDeg, int $outfieldDeg): bool
    {
        $a = (($windTowardDeg % 360) + 360) % 360;
        $b = (($outfieldDeg   % 360) + 360) % 360;
        $diff = abs($a - $b);
        $delta = min($diff, 360 - $diff);

        return $delta <= self::OUTFIELD_TOLERANCE_DEG;
    }
}
