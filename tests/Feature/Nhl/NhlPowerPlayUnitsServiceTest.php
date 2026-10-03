<?php

/**
 * NhlPowerPlayUnitsServiceTest — pins the PP1/PP2 assembly, proxy xG/60
 * tag thresholds, and pool pre-warm behavior for the slate card's
 * Power-Play Units strip.
 *
 * The concrete service DEGRADES to a per-game xG mean of each unit's
 * skaters (see service docblock). Fixtures here fake the two endpoints
 * the service touches:
 *
 *   · /v1/roster/{team}/current       — forwards + defensemen list
 *   · /v1/player/{id}/landing         — season ppTime + xG per skater
 *
 * Covered:
 *   · Happy path: 12 forwards + 6 D, PP1/PP2 split correctly by ppTime DESC
 *   · HOT / NEUTRAL / COLD tag thresholds
 *   · Unknown team code → null without HTTP
 *   · Wireable round-trip
 *   · fetchMany pre-warms the per-team cache (subsequent fetchFor = hit)
 *   · Missing xG tolerated — unit still forms, tag collapses to COLD
 */

use App\Dtos\NhlPowerPlayUnits;
use App\Services\Nhl\NhlPowerPlayUnitsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Build a /roster response body for a team with the given skaters.
 * Each skater is ['id' => int, 'pos' => C/L/R/D, 'last' => string].
 *
 * @param  array<int, array{id:int, pos:string, last:string}>  $skaters
 */
function nhlPpUnitsRosterResponse(array $skaters): array
{
    $forwards = [];
    $defensemen = [];
    foreach ($skaters as $s) {
        $row = [
            'id'           => $s['id'],
            'positionCode' => $s['pos'],
            'firstName'    => ['default' => 'F'],
            'lastName'     => ['default' => $s['last']],
        ];
        if ($s['pos'] === 'D') {
            $defensemen[] = $row;
        } else {
            $forwards[] = $row;
        }
    }
    return [
        'forwards'   => $forwards,
        'defensemen' => $defensemen,
        'goalies'    => [],
    ];
}

/**
 * Build a /landing response for a skater — season xG + ppTime (mm:ss)
 * on featuredStats.regularSeason.subSeason.
 */
function nhlPpUnitsLandingResponse(float $xGoals, int $gp, string $ppTotalMmSs): \Illuminate\Http\Client\Response|\Illuminate\Http\Client\PendingRequest
{
    return Http::response([
        'featuredStats' => [
            'regularSeason' => [
                'subSeason' => [
                    'gamesPlayed'        => $gp,
                    'goals'              => 0,
                    'shots'              => 0,
                    'xGoals'             => $xGoals,
                    'powerPlayTimeOnIce' => $ppTotalMmSs,
                ],
            ],
        ],
    ]);
}

/**
 * Fake every endpoint for a team roster + each skater's landing.
 *
 * $skaters[].xg is the INTENDED xg_per_game for the test — the fake
 * multiplies by gp so the service's `xGoals / gp` yields exactly that
 * value when the fixture scales line up.
 *
 * @param  array<int, array{id:int, pos:string, last:string, xg:float, pp:string, gp?:int}>  $skaters
 */
function fakeNhlPpUnitsEndpoints(string $team, array $skaters): void
{
    $fakes = [
        "api-web.nhle.com/v1/roster/{$team}/current" => Http::response(
            nhlPpUnitsRosterResponse(array_map(
                fn ($s) => ['id' => $s['id'], 'pos' => $s['pos'], 'last' => $s['last']],
                $skaters,
            )),
        ),
    ];
    foreach ($skaters as $s) {
        $gp = $s['gp'] ?? 20;
        $fakes["api-web.nhle.com/v1/player/{$s['id']}/landing"] = nhlPpUnitsLandingResponse(
            $s['xg'] * $gp,
            $gp,
            $s['pp'],
        );
    }
    Http::fake($fakes);
}

/**
 * Build a 12-forward + 6-D roster with controlled ppTime ordering so
 * the PP1/PP2 split is deterministic. PP TOI DESCENDS by index — index
 * 0 is the PP1 LW, index 1 is PP1 C, ..., index 11 is the 4th-line
 * extra forward; same for defensemen 0..5.
 *
 * @return array<int, array{id:int, pos:string, last:string, xg:float, pp:string}>
 */
function nhlPpUnitsFullRoster(float $pp1Fxg = 1.0, float $pp1Dxg = 0.4): array
{
    // Pattern: PP1 forwards (0-2) carry the heaviest ppTime; PP2 (3-5)
    // the next tier; non-PP forwards (6-11) carry near-zero ppTime so
    // they stay off BOTH units.
    $forwards = [];
    $forwardsSpec = [
        ['id' => 100, 'last' => 'McDavid',    'xg' => $pp1Fxg,          'pp' => '60:00'],
        ['id' => 101, 'last' => 'Draisaitl',  'xg' => $pp1Fxg * 0.9,    'pp' => '58:00'],
        ['id' => 102, 'last' => 'Hyman',      'xg' => $pp1Fxg * 0.6,    'pp' => '55:00'],
        ['id' => 103, 'last' => 'Nugent',     'xg' => 0.5,              'pp' => '40:00'],
        ['id' => 104, 'last' => 'Kane',       'xg' => 0.4,              'pp' => '38:00'],
        ['id' => 105, 'last' => 'Perry',      'xg' => 0.3,              'pp' => '35:00'],
        ['id' => 106, 'last' => 'Henrique',   'xg' => 0.2,              'pp' => '01:00'],
        ['id' => 107, 'last' => 'Kostin',     'xg' => 0.15,             'pp' => '00:30'],
        ['id' => 108, 'last' => 'Foegele',    'xg' => 0.15,             'pp' => '00:20'],
        ['id' => 109, 'last' => 'Janmark',    'xg' => 0.1,              'pp' => '00:15'],
        ['id' => 110, 'last' => 'Ryan',       'xg' => 0.1,              'pp' => '00:10'],
        ['id' => 111, 'last' => 'Holloway',   'xg' => 0.08,             'pp' => '00:05'],
    ];
    foreach ($forwardsSpec as $i => $f) {
        // Alternate position labels so the roster carries a plausible C/L/R mix.
        $pos = ['C', 'L', 'R'][$i % 3];
        $forwards[] = $f + ['pos' => $pos];
    }

    $defSpec = [
        ['id' => 200, 'last' => 'Nurse',      'xg' => $pp1Dxg,       'pp' => '50:00'],
        ['id' => 201, 'last' => 'Ekholm',     'xg' => 0.2,           'pp' => '30:00'],
        ['id' => 202, 'last' => 'Bouchard',   'xg' => 0.15,          'pp' => '02:00'],
        ['id' => 203, 'last' => 'Ceci',       'xg' => 0.1,           'pp' => '01:00'],
        ['id' => 204, 'last' => 'Kulak',      'xg' => 0.08,          'pp' => '00:30'],
        ['id' => 205, 'last' => 'Desharnais', 'xg' => 0.05,          'pp' => '00:10'],
    ];
    $def = [];
    foreach ($defSpec as $d) {
        $def[] = $d + ['pos' => 'D'];
    }

    return array_merge($forwards, $def);
}

// -----------------------------------------------------------------------------
// happy path — PP1/PP2 split by ppTime DESC
// -----------------------------------------------------------------------------

it('splits PP1 and PP2 by ppTime DESC with 3 forwards + 1 D each', function () {
    $skaters = nhlPpUnitsFullRoster(pp1Fxg: 1.0, pp1Dxg: 0.4);
    fakeNhlPpUnitsEndpoints('EDM', $skaters);

    $dto = app(NhlPowerPlayUnitsService::class)->fetchForTeam('EDM');

    expect($dto)->toBeInstanceOf(NhlPowerPlayUnits::class);

    // PP1: top-3 forwards by ppTime + top-1 D.
    expect(count($dto->pp1))->toBe(4);
    expect(array_column($dto->pp1, 'name'))->toBe(['F McDavid', 'F Draisaitl', 'F Hyman', 'F Nurse']);
    expect(array_column($dto->pp1, 'position'))->toBe(['C', 'L', 'R', 'D']);

    // PP2: next 3 forwards + next 1 D.
    expect(count($dto->pp2))->toBe(4);
    expect(array_column($dto->pp2, 'name'))->toBe(['F Nugent', 'F Kane', 'F Perry', 'F Ekholm']);

    // Source label marks the honesty proxy.
    expect($dto->sourceLabel)->toStartWith('proxy');
});

// -----------------------------------------------------------------------------
// tag thresholds
// -----------------------------------------------------------------------------

it('tags an elite PP1 as HOT (xG/60 >= 7.5)', function () {
    // PP1 = 1.0 + 0.9 + 0.6 + 0.4 = 2.9 → × 3.0 = 8.7 xG/60 → HOT.
    fakeNhlPpUnitsEndpoints('EDM', nhlPpUnitsFullRoster(pp1Fxg: 1.0, pp1Dxg: 0.4));

    $dto = app(NhlPowerPlayUnitsService::class)->fetchForTeam('EDM');

    expect($dto->pp1Tag)->toBe('HOT')
        ->and($dto->pp1XgPer60)->toEqualWithDelta(8.7, 0.01);
});

it('tags a mid PP1 as NEUTRAL (5.5 <= xG/60 < 7.5)', function () {
    // PP1 = 0.7 + 0.63 + 0.42 + 0.25 = 2.0 → × 3.0 = 6.0 xG/60 → NEUTRAL.
    fakeNhlPpUnitsEndpoints('TOR', nhlPpUnitsFullRoster(pp1Fxg: 0.7, pp1Dxg: 0.25));

    $dto = app(NhlPowerPlayUnitsService::class)->fetchForTeam('TOR');

    expect($dto->pp1Tag)->toBe('NEUTRAL')
        ->and($dto->pp1XgPer60)->toBeGreaterThanOrEqual(5.5)
        ->and($dto->pp1XgPer60)->toBeLessThan(7.5);
});

it('tags a bottom-5 PP1 as COLD (xG/60 < 5.5)', function () {
    // PP1 = 0.3 + 0.27 + 0.18 + 0.1 = 0.85 → × 3.0 = 2.55 → COLD.
    fakeNhlPpUnitsEndpoints('CHI', nhlPpUnitsFullRoster(pp1Fxg: 0.3, pp1Dxg: 0.1));

    $dto = app(NhlPowerPlayUnitsService::class)->fetchForTeam('CHI');

    expect($dto->pp1Tag)->toBe('COLD')
        ->and($dto->pp1XgPer60)->toBeLessThan(5.5);
});

// -----------------------------------------------------------------------------
// null guards
// -----------------------------------------------------------------------------

it('returns null for an empty team code without hitting HTTP', function () {
    // No Http::fake — preventStrayRequests would throw on a stray call.
    expect(app(NhlPowerPlayUnitsService::class)->fetchForTeam(''))->toBeNull()
        ->and(app(NhlPowerPlayUnitsService::class)->fetchForTeam('   '))->toBeNull();
});

it('returns null when no skater on the roster has resolvable PP TOI', function () {
    // Every landing ships powerPlayTimeOnIce as "00:00" (0 seconds) — no
    // skater has PP sample this season. The service must return null so
    // the strip hides on that side.
    $skaters = [
        ['id' => 300, 'pos' => 'C', 'last' => 'A', 'xg' => 1.0, 'pp' => '00:00'],
        ['id' => 301, 'pos' => 'L', 'last' => 'B', 'xg' => 1.0, 'pp' => '00:00'],
        ['id' => 302, 'pos' => 'D', 'last' => 'C', 'xg' => 1.0, 'pp' => '00:00'],
    ];
    fakeNhlPpUnitsEndpoints('ARI', $skaters);

    expect(app(NhlPowerPlayUnitsService::class)->fetchForTeam('ARI'))->toBeNull();
});

// -----------------------------------------------------------------------------
// missing xG tolerated
// -----------------------------------------------------------------------------

it('tolerates missing xG — the unit still forms, missing xG counts as 0', function () {
    // Build a team where every skater has ppTime but ZERO xG in the
    // feed. The unit should still form; xG/60 collapses to 0.0 → COLD.
    $skaters = [];
    $ppTimes = ['60:00', '58:00', '55:00', '40:00', '38:00', '35:00',
                '00:05', '00:04', '00:03', '00:02', '00:01', '00:01'];
    for ($i = 0; $i < 12; $i++) {
        $skaters[] = [
            'id'   => 400 + $i,
            'pos'  => ['C', 'L', 'R'][$i % 3],
            'last' => 'Rookie'.$i,
            'xg'   => 0.0,
            'pp'   => $ppTimes[$i],
        ];
    }
    $dPpTimes = ['50:00', '30:00', '02:00', '01:00', '00:30', '00:10'];
    for ($i = 0; $i < 6; $i++) {
        $skaters[] = [
            'id'   => 500 + $i,
            'pos'  => 'D',
            'last' => 'D'.$i,
            'xg'   => 0.0,
            'pp'   => $dPpTimes[$i],
        ];
    }
    fakeNhlPpUnitsEndpoints('SJS', $skaters);

    $dto = app(NhlPowerPlayUnitsService::class)->fetchForTeam('SJS');

    expect($dto)->toBeInstanceOf(NhlPowerPlayUnits::class)
        ->and(count($dto->pp1))->toBe(4)
        ->and($dto->pp1XgPer60)->toEqualWithDelta(0.0, 0.001)
        ->and($dto->pp1Tag)->toBe('COLD');
});

// -----------------------------------------------------------------------------
// pool pre-warm
// -----------------------------------------------------------------------------

it('warms the per-team cache on fetchMany so subsequent fetchForTeam is a hit', function () {
    fakeNhlPpUnitsEndpoints('EDM', nhlPpUnitsFullRoster());

    $svc = app(NhlPowerPlayUnitsService::class);
    $warmed = $svc->fetchMany(['EDM']);

    expect($warmed['EDM'] ?? null)->toBeInstanceOf(NhlPowerPlayUnits::class);

    $sentBefore = Http::recorded()->count();
    $svc->fetchForTeam('EDM');
    $sentAfter = Http::recorded()->count();

    expect($sentAfter)->toBe($sentBefore);
});

// -----------------------------------------------------------------------------
// Wireable round-trip
// -----------------------------------------------------------------------------

it('is Wireable — toLivewire / fromLivewire round-trips every field', function () {
    $original = new NhlPowerPlayUnits(
        pp1: [
            ['nhl_id' => 100, 'name' => 'McDavid',   'position' => 'C',  'pp_toi_seconds' => 180.0, 'xg_per_game' => 1.0],
            ['nhl_id' => 101, 'name' => 'Draisaitl', 'position' => 'L',  'pp_toi_seconds' => 174.0, 'xg_per_game' => 0.9],
            ['nhl_id' => 102, 'name' => 'Hyman',     'position' => 'R',  'pp_toi_seconds' => 165.0, 'xg_per_game' => 0.6],
            ['nhl_id' => 200, 'name' => 'Nurse',     'position' => 'D',  'pp_toi_seconds' => 150.0, 'xg_per_game' => 0.4],
        ],
        pp2: [
            ['nhl_id' => 103, 'name' => 'Nugent',    'position' => 'C',  'pp_toi_seconds' => 120.0, 'xg_per_game' => 0.5],
            ['nhl_id' => 104, 'name' => 'Kane',      'position' => 'L',  'pp_toi_seconds' => 114.0, 'xg_per_game' => 0.4],
            ['nhl_id' => 105, 'name' => 'Perry',     'position' => 'R',  'pp_toi_seconds' => 105.0, 'xg_per_game' => 0.3],
            ['nhl_id' => 201, 'name' => 'Ekholm',    'position' => 'D',  'pp_toi_seconds' => 90.0,  'xg_per_game' => 0.2],
        ],
        pp1XgPer60: 8.7,
        pp2XgPer60: 4.2,
        pp1Tag: 'HOT',
        pp2Tag: 'COLD',
        sourceLabel: 'proxy · unit xG per 60 (mean-based)',
    );

    $rehyd = NhlPowerPlayUnits::fromLivewire($original->toLivewire());

    expect($rehyd->pp1)->toEqual($original->pp1)
        ->and($rehyd->pp2)->toEqual($original->pp2)
        ->and($rehyd->pp1XgPer60)->toEqualWithDelta(8.7, 0.001)
        ->and($rehyd->pp2XgPer60)->toEqualWithDelta(4.2, 0.001)
        ->and($rehyd->pp1Tag)->toBe('HOT')
        ->and($rehyd->pp2Tag)->toBe('COLD')
        ->and($rehyd->sourceLabel)->toBe('proxy · unit xG per 60 (mean-based)');
});
