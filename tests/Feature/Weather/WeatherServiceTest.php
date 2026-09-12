<?php

/**
 * WeatherService — Open-Meteo integration for the MLB flag form.
 *
 * The service is best-effort: any upstream failure returns null so the
 * form can render without weather. These tests pin:
 *   · payload parsing (temperature + wind)
 *   · wind-direction → "blowing out" derivation for a known stadium
 *   · 60-minute per-(team, hour) cache
 *   · null return on HTTP failure
 */

use App\Dtos\WeatherReading;
use App\Services\WeatherService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

it('parses temperature and wind from the Open-Meteo response', function () {
    // Yankee Stadium — outfield_direction_deg = 30 (roughly NNE). Wind
    // reported by Open-Meteo is the "from" bearing. A wind coming FROM
    // ~210° (SSW) blows TOWARD ~30° — dead into center field — so
    // blowing_out should be true.
    Http::fake([
        'api.open-meteo.com/*' => Http::response([
            'current' => [
                'temperature_2m'     => 78.4,
                'wind_speed_10m'     => 12.0,
                'wind_direction_10m' => 210,
            ],
        ]),
    ]);

    $reading = app(WeatherService::class)->forStadium('NYY');

    expect($reading)->toBeInstanceOf(WeatherReading::class)
        ->and($reading->temperature_f)->toEqualWithDelta(78.4, 0.01)
        ->and($reading->wind_speed_mph)->toEqualWithDelta(12.0, 0.01)
        ->and($reading->wind_direction_deg)->toBe(30) // 210 + 180 mod 360
        ->and($reading->blowing_out)->toBeTrue();
});

it('blowingOutForTeam flips based on wind direction relative to outfield', function () {
    $svc = app(WeatherService::class);

    // Fenway outfield ≈ 45° (NE). Wind blowing toward 30° → within ±60°.
    expect($svc->blowingOutForTeam(30, 'BOS'))->toBeTrue()
        // Wind blowing straight south (180°) → clearly not toward the outfield.
        ->and($svc->blowingOutForTeam(180, 'BOS'))->toBeFalse()
        // Unknown team code → safe false (never throws).
        ->and($svc->blowingOutForTeam(45, 'ZZZ'))->toBeFalse();
});

it('isFavorableTemperature returns true only when >= 70°F', function () {
    $svc = app(WeatherService::class);

    expect($svc->isFavorableTemperature(69.9))->toBeFalse()
        ->and($svc->isFavorableTemperature(70.0))->toBeTrue()
        ->and($svc->isFavorableTemperature(88.0))->toBeTrue();
});

it('caches results per (team, hour) — a second call within the hour skips the HTTP layer', function () {
    Http::fake([
        'api.open-meteo.com/*' => Http::response([
            'current' => [
                'temperature_2m'     => 72.0,
                'wind_speed_10m'     => 5.0,
                'wind_direction_10m' => 0,
            ],
        ]),
    ]);

    $svc = app(WeatherService::class);

    $svc->forStadium('HOU');
    $svc->forStadium('HOU');
    $svc->forStadium('HOU');

    Http::assertSentCount(1);
});

it('returns null when the upstream call fails (5xx)', function () {
    Http::fake([
        'api.open-meteo.com/*' => Http::response('boom', 503),
    ]);

    expect(app(WeatherService::class)->forStadium('LAD'))->toBeNull();
});

it('returns null when the response is malformed', function () {
    Http::fake([
        'api.open-meteo.com/*' => Http::response(['nope' => true]),
    ]);

    expect(app(WeatherService::class)->forStadium('SF'))->toBeNull();
});

it('returns null for an unknown team code without making an HTTP call', function () {
    Http::fake();

    expect(app(WeatherService::class)->forStadium('ZZZ'))->toBeNull();

    Http::assertNothingSent();
});
