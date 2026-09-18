<?php

/**
 * TodaySlateStarSortTest — proves /today shows STARS, not the alphabet.
 *
 * The bug: TodaySlateService used to take the first 5 non-pitchers per team
 * in alphabetical order. On NYM that surfaced Andy Ibáñez / Brett Baty /
 * Carson Benge while Juan Soto, Francisco Lindor and Pete Alonso were
 * buried below the alpha cutoff. The fix ranks the full team roster by
 * BatterProfile ISO and keeps only the top 5 — so real HR threats surface.
 *
 * These tests pin that behaviour end-to-end:
 *   · A hitter with high ISO must appear ABOVE a same-team hitter with low
 *     ISO in the slate.
 *   · A hitter whose profile fetch returned null (no ISO) must not crash
 *     the sort — they stay in the roster pool but sink to the bottom.
 *   · A high-ISO hitter that would previously have been alpha-cut must now
 *     make the top-5 slate.
 */

use App\Dtos\BatterProfile;
use App\Services\PlayerStatsService;
use App\Services\TodaySlate\TodaySlateService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');

    Cache::flush();
    Http::preventStrayRequests();
});

/**
 * Schedule + weather + pitcher fakes for one NYM home game. Any /people
 * call the real service would emit is caught by the /people/* wildcard so
 * the star-sort path stays deterministic even when a test does not stub
 * every NYM hitter.
 */
function fakeStarSortHttp(): void
{
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'teams' => [
                        'away' => [
                            'team' => ['abbreviation' => 'PHI', 'id' => 143],
                            'probablePitcher' => [
                                'id' => 300, 'fullName' => 'PHI Righty',
                                'pitchHand' => ['code' => 'R'],
                            ],
                        ],
                        'home' => [
                            'team' => ['abbreviation' => 'NYM', 'id' => 121],
                            'probablePitcher' => [
                                'id' => 301, 'fullName' => 'NYM Ace',
                                'pitchHand' => ['code' => 'R'],
                            ],
                        ],
                    ],
                ]],
            ]],
        ]),

        // Any pitcher/person endpoint — empty splits so matchup context is
        // benign and unstubbed hitters resolve to null profiles.
        'statsapi.mlb.com/api/v1/people/*' => Http::response([
            'stats' => [['splits' => []]],
        ]),

        'api.open-meteo.com/*' => Http::response([
            'current' => [
                'temperature_2m'     => 60.0,
                'wind_speed_10m'     => 2.0,
                'wind_direction_10m' => 200,
            ],
        ]),
    ]);
}

/**
 * Bind a PlayerStatsService whose batch fetch consults a fixture map:
 * `[mlbId => BatterProfile|null]`. Ids not in the map come back null,
 * exercising the "no ISO → sort last but keep in pool" branch.
 *
 * @param  array<int, BatterProfile|null>  $profiles
 */
function bindStarSortProfiles(array $profiles): void
{
    app()->instance(PlayerStatsService::class, new class ($profiles) extends PlayerStatsService {
        public function __construct(private array $profiles) {}

        public function getBatterProfile(int $mlbId, ?int $lineupSpot = null): ?BatterProfile
        {
            return $this->profiles[$mlbId] ?? null;
        }

        public function getBatterProfilesBatch(array $mlbIds): array
        {
            $out = [];
            foreach ($mlbIds as $id) {
                $id = (int) $id;
                $out[$id] = $this->profiles[$id] ?? null;
            }
            return $out;
        }
    });
}

// NYM hitter mlb ids from public/players/mlb.json — the real production
// roster the service loads. These four span the star-vs-alphabet contrast.
const NYM_SOTO    = 665742; // Juan Soto      → alpha-cut before fix
const NYM_LINDOR  = 596019; // Francisco Lindor
const NYM_BATY    = 683146; // Brett Baty
const NYM_IBANEZ  = 628451; // Andy Ibáñez    → alpha-first before fix

// -----------------------------------------------------------------------------
// The bug regression — Soto must beat Ibáñez.
// -----------------------------------------------------------------------------

it('ranks Juan Soto above Andy Ibáñez when Soto has higher ISO', function () {
    fakeStarSortHttp();

    bindStarSortProfiles([
        NYM_SOTO   => new BatterProfile(
            mlbId: NYM_SOTO, name: 'Juan Soto', bats: 'L',
            slg: 0.55, iso: 0.310,
            lineupSpot: null, powerTier: BatterProfile::powerTierFor(0.310),
        ),
        NYM_LINDOR => new BatterProfile(
            mlbId: NYM_LINDOR, name: 'Francisco Lindor', bats: 'S',
            slg: 0.48, iso: 0.220,
            lineupSpot: null, powerTier: BatterProfile::powerTierFor(0.220),
        ),
        NYM_BATY   => new BatterProfile(
            mlbId: NYM_BATY, name: 'Brett Baty', bats: 'L',
            slg: 0.40, iso: 0.140,
            lineupSpot: null, powerTier: BatterProfile::powerTierFor(0.140),
        ),
        NYM_IBANEZ => new BatterProfile(
            mlbId: NYM_IBANEZ, name: 'Andy Ibáñez', bats: 'R',
            slg: 0.36, iso: 0.110,
            lineupSpot: null, powerTier: BatterProfile::powerTierFor(0.110),
        ),
    ]);

    $slate = app(TodaySlateService::class)->slateFor();

    expect($slate)->toHaveCount(1);
    $players = $slate[0]['players'];

    // Only the top 5 hitters per team make the slate — the four stubbed
    // stars must all be in it, ordered Soto → Lindor → Baty → Ibáñez by
    // score (which tracks ISO for same-team, same-context hitters).
    $names = array_map(fn ($p) => $p['name'], $players);

    // Assert star-power ordering: Soto before Ibáñez, no matter what.
    $sotoIdx   = array_search('Juan Soto', $names, true);
    $ibanezIdx = array_search('Andy Ibáñez', $names, true);
    expect($sotoIdx)->not->toBeFalse('Juan Soto must appear in the NYM slate');
    expect($ibanezIdx)->not->toBeFalse('Andy Ibáñez must appear in the NYM slate');
    expect($sotoIdx)->toBeLessThan($ibanezIdx);

    // Full expected star order among the four stubbed hitters. Every
    // stubbed hitter is L or S vs an R pitcher, so the platoon lift lands
    // uniformly and score order tracks ISO order.
    $lindorIdx = array_search('Francisco Lindor', $names, true);
    $batyIdx   = array_search('Brett Baty', $names, true);

    expect($sotoIdx)->toBeLessThan($lindorIdx);
    expect($lindorIdx)->toBeLessThan($batyIdx);
    expect($batyIdx)->toBeLessThan($ibanezIdx);
});

// -----------------------------------------------------------------------------
// Null-ISO hitters — kept in the pool, but never above a rated star.
// -----------------------------------------------------------------------------

it('sorts hitters with null ISO to the bottom but never drops them from the slate', function () {
    fakeStarSortHttp();

    // Soto has a real ISO; every other NYM hitter resolves to null.
    // The batch stub returns null for absent ids, so all 20 other NYM
    // hitters land in the null bucket.
    bindStarSortProfiles([
        NYM_SOTO => new BatterProfile(
            mlbId: NYM_SOTO, name: 'Juan Soto', bats: 'L',
            slg: 0.55, iso: 0.310,
            lineupSpot: null, powerTier: BatterProfile::powerTierFor(0.310),
        ),
    ]);

    $slate = app(TodaySlateService::class)->slateFor();

    expect($slate)->toHaveCount(1);
    $players = $slate[0]['players'];

    // Slate must still assemble — nothing crashed on the null-ISO branch.
    expect($players)->not->toBeEmpty();

    // Soto (the only hitter with a real ISO) must be first.
    expect($players[0]['name'])->toBe('Juan Soto');

    // Every other player carries null score/profile is fine, but their
    // scores must all be numeric (nothing crashed) and no null-ISO hitter
    // can outrank Soto.
    $sotoScore = $players[0]['probability_score'];
    expect($sotoScore)->toBeFloat();

    foreach (array_slice($players, 1) as $p) {
        expect($p['probability_score'])
            ->toBeFloat()
            ->toBeLessThanOrEqual($sotoScore);
    }

    // Top-5 cap is preserved even when 20+ null-ISO hitters share the
    // remainder of the pool.
    expect(count($players))->toBeLessThanOrEqual(5);
});

// -----------------------------------------------------------------------------
// The alpha-cut regression — a star below the old cutoff must now appear.
// -----------------------------------------------------------------------------

it('surfaces a high-ISO hitter that alphabetical ordering would have cut', function () {
    fakeStarSortHttp();

    // Soto's alphabetical position ("Juan Soto") is well past the top-5
    // NYM cutoff ("Aaron..." through "Austin..."), so before this fix he
    // never made the slate. With ISO ranking he must now be present.
    bindStarSortProfiles([
        NYM_SOTO => new BatterProfile(
            mlbId: NYM_SOTO, name: 'Juan Soto', bats: 'L',
            slg: 0.55, iso: 0.310,
            lineupSpot: null, powerTier: 'elite',
        ),
    ]);

    $slate = app(TodaySlateService::class)->slateFor();
    $names = array_map(fn ($p) => $p['name'], $slate[0]['players']);

    expect($names)->toContain('Juan Soto');
});
