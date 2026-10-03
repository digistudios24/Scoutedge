<?php

/**
 * NhlLineChemistryServiceTest — pins the linemate-resolution + proxy
 * xG/60 chemistry tag powering the pick-analysis drawer's Line
 * Chemistry section.
 *
 * The concrete service DEGRADES to a per-game xG mean of the three
 * skaters derived from the most-recent boxscore (see service
 * docblock). Fixtures here fake the three NHL endpoints:
 *
 *   · /v1/club-schedule-now/{team}        — find last completed game
 *   · /v1/gamecenter/{gameId}/boxscore    — resolve linemates by `line`
 *   · /v1/player/{id}/landing             — pull each skater's xG
 *
 * Covered:
 *   · ELITE / STRONG / NEUTRAL / COLD tag thresholds
 *   · No linemates on same line → null, section hides
 *   · Unknown team (empty string) → null without HTTP
 *   · Wireable round-trip
 *   · Pool pre-warm (fetchMany) populates per-id cache
 */

use App\Dtos\NhlLineChemistry;
use App\Services\Nhl\NhlLineChemistryService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Fake every endpoint the service hits for one happy-path probe.
 * The skater lives on home line 1 with two linemates; every landing
 * ships a season xG and gamesPlayed so the service can derive per-game.
 *
 * @param  array{home_id:int, mate1_id:int, mate2_id:int, home_xg:float, mate1_xg:float, mate2_xg:float, gp:int}  $cfg
 */
function fakeNhlChemistryEndpoints(string $team, int $gameId, array $cfg): void
{
    $landing = fn (float $xg, int $gp) => Http::response([
        'featuredStats' => [
            'regularSeason' => [
                'subSeason' => [
                    'xGoals'      => $xg,
                    'gamesPlayed' => $gp,
                ],
            ],
        ],
    ]);

    Http::fake([
        "api-web.nhle.com/v1/club-schedule-now/{$team}/now" => Http::response([
            'games' => [
                [
                    'id'           => $gameId,
                    'gameState'    => 'OFF',
                    'startTimeUTC' => '2026-10-01T23:00:00Z',
                ],
            ],
        ]),
        "api-web.nhle.com/v1/gamecenter/{$gameId}/boxscore" => Http::response([
            'playerByGameStats' => [
                'homeTeam' => [
                    'forwards' => [
                        ['playerId' => $cfg['home_id'],  'line' => 1, 'lastName' => ['default' => 'McDavid']],
                        ['playerId' => $cfg['mate1_id'], 'line' => 1, 'lastName' => ['default' => 'Draisaitl']],
                        ['playerId' => $cfg['mate2_id'], 'line' => 1, 'lastName' => ['default' => 'Hyman']],
                        // A 2nd-line forward who should be ignored.
                        ['playerId' => 999,              'line' => 2, 'lastName' => ['default' => 'Nugent-Hopkins']],
                    ],
                ],
                'awayTeam' => ['forwards' => []],
            ],
        ]),
        "api-web.nhle.com/v1/player/{$cfg['home_id']}/landing"  => $landing($cfg['home_xg'],  $cfg['gp']),
        "api-web.nhle.com/v1/player/{$cfg['mate1_id']}/landing" => $landing($cfg['mate1_xg'], $cfg['gp']),
        "api-web.nhle.com/v1/player/{$cfg['mate2_id']}/landing" => $landing($cfg['mate2_xg'], $cfg['gp']),
    ]);
}

// -----------------------------------------------------------------------------
// tag thresholds
// -----------------------------------------------------------------------------

it('tags an elite top line (sum × 3 >= 2.8 xG/60)', function () {
    // home 0.5 + m1 0.4 + m2 0.3 = 1.2 xG/game → 3.6 xG/60 → ELITE
    fakeNhlChemistryEndpoints('EDM', 2026010101, [
        'home_id' => 100, 'mate1_id' => 101, 'mate2_id' => 102,
        'home_xg' => 10.0, 'mate1_xg' => 8.0, 'mate2_xg' => 6.0,
        'gp' => 20,
    ]);

    $dto = app(NhlLineChemistryService::class)->fetchFor(100, 'EDM');

    expect($dto)->toBeInstanceOf(NhlLineChemistry::class)
        ->and($dto->chemistryTag)->toBe('ELITE')
        ->and($dto->sharedXgPer60)->toEqualWithDelta(3.6, 0.01)
        ->and($dto->linematesLabel)->toBe('with Draisaitl + Hyman')
        ->and($dto->sourceLabel)->toStartWith('proxy')
        ->and($dto->gamesTogether)->toBe(1);
});

it('tags a strong line (xG/60 in [2.3, 2.8))', function () {
    // 0.3 + 0.3 + 0.25 = 0.85 → 2.55 xG/60 → STRONG
    fakeNhlChemistryEndpoints('TOR', 2026010102, [
        'home_id' => 200, 'mate1_id' => 201, 'mate2_id' => 202,
        'home_xg' => 6.0, 'mate1_xg' => 6.0, 'mate2_xg' => 5.0,
        'gp' => 20,
    ]);

    $dto = app(NhlLineChemistryService::class)->fetchFor(200, 'TOR');

    expect($dto)->toBeInstanceOf(NhlLineChemistry::class)
        ->and($dto->chemistryTag)->toBe('STRONG');
});

it('tags a neutral line (xG/60 in [1.6, 2.3))', function () {
    // 0.25 + 0.2 + 0.2 = 0.65 → 1.95 xG/60 → NEUTRAL
    fakeNhlChemistryEndpoints('BOS', 2026010103, [
        'home_id' => 300, 'mate1_id' => 301, 'mate2_id' => 302,
        'home_xg' => 5.0, 'mate1_xg' => 4.0, 'mate2_xg' => 4.0,
        'gp' => 20,
    ]);

    $dto = app(NhlLineChemistryService::class)->fetchFor(300, 'BOS');

    expect($dto)->toBeInstanceOf(NhlLineChemistry::class)
        ->and($dto->chemistryTag)->toBe('NEUTRAL');
});

it('tags a cold line (xG/60 < 1.6)', function () {
    // 0.1 + 0.1 + 0.1 = 0.3 → 0.9 xG/60 → COLD
    fakeNhlChemistryEndpoints('CHI', 2026010104, [
        'home_id' => 400, 'mate1_id' => 401, 'mate2_id' => 402,
        'home_xg' => 2.0, 'mate1_xg' => 2.0, 'mate2_xg' => 2.0,
        'gp' => 20,
    ]);

    $dto = app(NhlLineChemistryService::class)->fetchFor(400, 'CHI');

    expect($dto)->toBeInstanceOf(NhlLineChemistry::class)
        ->and($dto->chemistryTag)->toBe('COLD');
});

// -----------------------------------------------------------------------------
// null guards
// -----------------------------------------------------------------------------

it('returns null when the skater has no linemates on the same line', function () {
    // Player is the only forward on line 1 — a rare mid-game shuffle;
    // service should bail rather than render a 1-skater "chemistry."
    Http::fake([
        'api-web.nhle.com/v1/club-schedule-now/VGK/now' => Http::response([
            'games' => [['id' => 2026050001, 'gameState' => 'OFF', 'startTimeUTC' => '2026-10-01T23:00:00Z']],
        ]),
        'api-web.nhle.com/v1/gamecenter/2026050001/boxscore' => Http::response([
            'playerByGameStats' => [
                'homeTeam' => [
                    'forwards' => [
                        ['playerId' => 500, 'line' => 1, 'lastName' => ['default' => 'Eichel']],
                        ['playerId' => 501, 'line' => 2, 'lastName' => ['default' => 'Marchessault']],
                    ],
                ],
                'awayTeam' => ['forwards' => []],
            ],
        ]),
    ]);

    expect(app(NhlLineChemistryService::class)->fetchFor(500, 'VGK'))->toBeNull();
});

it('returns null for an unknown team code without hitting HTTP', function () {
    // No Http::fake — preventStrayRequests would throw on a stray call.
    expect(app(NhlLineChemistryService::class)->fetchFor(100, ''))->toBeNull()
        ->and(app(NhlLineChemistryService::class)->fetchFor(0,   'EDM'))->toBeNull();
});

it('returns null when every landing drops xG (new call-up, no sample)', function () {
    // All three landings return empty featuredStats → extractXgPerGame
    // yields null for each → kept == 0 → service returns null so the
    // drawer silently hides the section.
    Http::fake([
        'api-web.nhle.com/v1/club-schedule-now/COL/now' => Http::response([
            'games' => [['id' => 2026060001, 'gameState' => 'OFF', 'startTimeUTC' => '2026-10-01T23:00:00Z']],
        ]),
        'api-web.nhle.com/v1/gamecenter/2026060001/boxscore' => Http::response([
            'playerByGameStats' => [
                'homeTeam' => [
                    'forwards' => [
                        ['playerId' => 600, 'line' => 1, 'lastName' => ['default' => 'Rookie1']],
                        ['playerId' => 601, 'line' => 1, 'lastName' => ['default' => 'Rookie2']],
                        ['playerId' => 602, 'line' => 1, 'lastName' => ['default' => 'Rookie3']],
                    ],
                ],
                'awayTeam' => ['forwards' => []],
            ],
        ]),
        'api-web.nhle.com/v1/player/*/landing' => Http::response([
            'featuredStats' => ['regularSeason' => ['subSeason' => []]],
        ]),
    ]);

    expect(app(NhlLineChemistryService::class)->fetchFor(600, 'COL'))->toBeNull();
});

// -----------------------------------------------------------------------------
// pool pre-warm
// -----------------------------------------------------------------------------

it('warms the per-id cache on fetchMany so subsequent fetchFor is a hit', function () {
    fakeNhlChemistryEndpoints('EDM', 2026010201, [
        'home_id' => 700, 'mate1_id' => 701, 'mate2_id' => 702,
        'home_xg' => 10.0, 'mate1_xg' => 8.0, 'mate2_xg' => 6.0,
        'gp' => 20,
    ]);

    $svc = app(NhlLineChemistryService::class);
    $warmed = $svc->fetchMany([
        ['nhl_id' => 700, 'team' => 'EDM'],
    ]);

    expect($warmed[700] ?? null)->toBeInstanceOf(NhlLineChemistry::class);

    // Count calls before the subsequent fetchFor to prove it's a cache hit.
    $sentBefore = Http::recorded()->count();
    $svc->fetchFor(700, 'EDM');
    $sentAfter = Http::recorded()->count();

    expect($sentAfter)->toBe($sentBefore);
});

// -----------------------------------------------------------------------------
// Wireable round-trip
// -----------------------------------------------------------------------------

it('is Wireable — toLivewire / fromLivewire round-trips every field', function () {
    $original = new NhlLineChemistry(
        linematesLabel: 'with McDavid + Draisaitl',
        sharedXgPer60:  3.4,
        gamesTogether:  1,
        chemistryTag:   'ELITE',
        sourceLabel:    'proxy · recent linemate xG mean',
    );

    $rehyd = NhlLineChemistry::fromLivewire($original->toLivewire());

    expect($rehyd->linematesLabel)->toBe('with McDavid + Draisaitl')
        ->and($rehyd->sharedXgPer60)->toEqualWithDelta(3.4, 0.001)
        ->and($rehyd->gamesTogether)->toBe(1)
        ->and($rehyd->chemistryTag)->toBe('ELITE')
        ->and($rehyd->sourceLabel)->toBe('proxy · recent linemate xG mean');
});
