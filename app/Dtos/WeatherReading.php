<?php

namespace App\Dtos;

/**
 * WeatherReading — a single point-in-time weather sample for a stadium.
 *
 * Immutable snapshot. The producer (WeatherService) computes `blowing_out`
 * from the stadium's outfield orientation and wind direction so downstream
 * consumers never need to reason about compass math.
 *
 * Fields:
 *   - temperature_f      : ambient temperature in °F
 *   - wind_speed_mph     : sustained wind speed in mph
 *   - wind_direction_deg : compass degrees the wind is blowing TOWARD
 *                          (0 = N, 90 = E, 180 = S, 270 = W). Open-Meteo
 *                          reports the direction wind comes FROM; the
 *                          service converts before constructing this DTO.
 *   - blowing_out        : true if wind blows toward the outfield ± tol
 */
final readonly class WeatherReading
{
    public function __construct(
        public float $temperature_f,
        public float $wind_speed_mph,
        public int $wind_direction_deg,
        public bool $blowing_out,
    ) {
    }

    /**
     * Short compass label for the direction the wind is blowing TOWARD
     * (e.g. "SW", "NNE"). Used by the small readout card in the form.
     */
    public function compassLabel(): string
    {
        $names = ['N','NNE','NE','ENE','E','ESE','SE','SSE','S','SSW','SW','WSW','W','WNW','NW','NNW'];
        $idx = (int) floor((($this->wind_direction_deg % 360) + 360) % 360 / 22.5 + 0.5) % 16;

        return $names[$idx];
    }
}
