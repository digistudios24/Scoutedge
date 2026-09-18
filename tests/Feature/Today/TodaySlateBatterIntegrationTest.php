<?php

/**
 * TodaySlateBatterIntegrationTest — the critical integration test.
 *
 * Proves the bug the founder reported is fixed: two hitters on the same
 * team, facing the same pitcher and identical game context, must now
 * differentiate on batter-level signal (power tier + handedness).
 *
 * The delta is the sum of the two modifier lifts documented in the MLB
 * formula: 0.08 (elite power) + 0.03 (L-vs-R platoon) = 0.11. The
 * comparison hitter (below power, R vs R) picks up neither and lands on
 * the same game-level total as before this feature existed.
 *
 * Also verifies graceful degradation — when getBatterProfile returns null
 * for a hitter, the slate never crashes and their score exactly matches
 * the legacy computeFor() path.
 */

use App\Dtos\BatterProfile;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\PlayerStatsService;
use App\Services\Probability\ProbabilityEngine;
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
 * Schedule + weather + pitcher endpoint fakes for a single NYY vs BOS
 * game. The BOS starter has hand 'R' so the L-batter platoon lift fires
 * for Aaron Judge.
 */
function fakeBatterSlateHttp(): void
{
    Http::fake([
        'statsapi.mlb.com/api/v1/schedule*' => Http::response([
            'dates' => [[
                'games' => [[
                    'teams' => [
                        'away' => [
                            'team' => ['abbreviation' => 'BOS', 'id' => 111],
                            'probablePitcher' => [
                                'id' => 100, 'fullName' => 'BOS Righty',
                                'pitchHand' => ['code' => 'R'],
                            ],
                        ],
                        'home' => [
                            'team' => ['abbreviation' => 'NYY', 'id' => 147],
                            'probablePitcher' => [
                                'id' => 101, 'fullName' => 'NYY Ace',
                                'pitchHand' => ['code' => 'L'],
                            ],
                        ],
                    ],
                ]],
            ]],
        ]),

        // All pitcher endpoints — empty splits so the matchup service
        // still returns a valid (mostly-null) context.
        'statsapi.mlb.com/api/v1/people/*' => Http::response([
            'stats' => [['splits' => []]],
        ]),

        'api.open-meteo.com/*' => Http::response([
            'current' => [
                'temperature_2m'     => 60.0,   // < 70 → tempFav false
                'wind_speed_10m'     => 2.0,    // negligible → wind_out false
                'wind_direction_10m' => 200,
            ],
        ]),
    ]);
}

/**
 * Bind a PlayerStatsService stub whose getBatterProfile returns a
 * per-mlbId map. IDs not in the map get null (graceful-degradation path).
 *
 * @param  array<int, BatterProfile|null>  $profiles
 */
function bindBatterProfiles(array $profiles): void
{
    app()->instance(PlayerStatsService::class, new class ($profiles) extends PlayerStatsService {
        public function __construct(private array $profiles) {}

        public function getBatterProfile(int $mlbId, ?int $lineupSpot = null): ?BatterProfile
        {
            $p = $this->profiles[$mlbId] ?? null;
            if ($p === null) {
                return null;
            }
            // Layer the caller-supplied lineupSpot the same way the real
            // service does — the fixture profile carries lineupSpot=null.
            if ($lineupSpot !== $p->lineupSpot) {
                return new BatterProfile(
                    mlbId:      $p->mlbId,
                    name:       $p->name,
                    bats:       $p->bats,
                    slg:        $p->slg,
                    iso:        $p->iso,
                    lineupSpot: $lineupSpot,
                    powerTier:  $p->powerTier,
                );
            }
            return $p;
        }

        /**
         * Mirror getBatterProfile() for the batch path TodaySlateService now
         * uses. Bypasses HTTP entirely — returns the fixture map directly so
         * the slate stays fully deterministic across the star-power sort.
         */
        public function getBatterProfilesBatch(array $mlbIds): array
        {
            $out = [];
            foreach ($mlbIds as $id) {
                $id = (int) $id;
                $out[$id] = $this->getBatterProfile($id, null);
            }
            return $out;
        }
    });
}

/** IDs of the top-5 alphabetical NYY hitters in public/players/mlb.json. */
const NYY_JUDGE   = 592450; // Aaron Judge  (RF)  → elite / L
const NYY_SANCHEZ = 645305; // Ali Sánchez  (C)   → below / R  (comparison)
const NYY_ROSARIO = 642708; // Amed Rosario (3B)
const NYY_VOLPE   = 683011; // Anthony Volpe (SS)
const NYY_WELLS   = 669224; // Austin Wells  (C)

// -----------------------------------------------------------------------------
// THE integration test — proves batter differentiation.
// -----------------------------------------------------------------------------

it('differentiates two hitters on the same team facing the same pitcher by exactly 0.11', function () {
    fakeBatterSlateHttp();

    bindBatterProfiles([
        NYY_JUDGE => new BatterProfile(
            mlbId: NYY_JUDGE, name: 'Aaron Judge', bats: 'L',
            slg: 0.60, iso: 0.30,
            lineupSpot: null, powerTier: 'elite',
        ),
        NYY_SANCHEZ => new BatterProfile(
            mlbId: NYY_SANCHEZ, name: 'Ali Sánchez', bats: 'R',
            slg: 0.35, iso: 0.10,
            lineupSpot: null, powerTier: 'below',
        ),
        // Other 3 top-alpha NYY hitters resolve to null so their score
        // equals whatever the game-level baseline evaluates to — they do
        // not participate in the differentiation assertion.
        NYY_ROSARIO => null,
        NYY_VOLPE   => null,
        NYY_WELLS   => null,
    ]);

    $slate = app(TodaySlateService::class)->slateFor();

    expect($slate)->toHaveCount(1);
    $nyy = $slate[0];

    // Locate both hitters in the (score-sorted) player list.
    $byName = fn (string $needle) => collect($nyy['players'])
        ->firstWhere('name', $needle);

    $judge  = $byName('Aaron Judge');
    $sanchez = $byName('Ali Sánchez');

    expect($judge)->not->toBeNull();
    expect($sanchez)->not->toBeNull();

    // Elite (+0.08) + L vs R (+0.03) = +0.11 delta.
    $delta = $judge['probability_score'] - $sanchez['probability_score'];
    expect($delta)->toEqualWithDelta(0.11, 0.0001);

    // Judge picks up BOTH batter lifts — the top_modifiers surface must
    // reflect them (top-3 by delta desc: elite power 0.08, park 0.02,
    // handedness 0.03 → all three fit).
    $judgeMods = $judge['top_modifiers'];
    expect(collect($judgeMods)->contains(fn ($m) => str_contains($m, 'Elite power')))
        ->toBeTrue('Judge should have Elite power modifier');
    expect(collect($judgeMods)->contains(fn ($m) => str_contains($m, 'Handedness edge')))
        ->toBeTrue('Judge should have Handedness edge modifier');

    // Sánchez picks up NEITHER — his top_modifiers should carry only the
    // game-level park lift (or nothing else the fake enables).
    $sanchezMods = $sanchez['top_modifiers'];
    expect(collect($sanchezMods)->contains(fn ($m) => str_contains($m, 'Elite power')))
        ->toBeFalse('Sánchez must NOT have Elite power');
    expect(collect($sanchezMods)->contains(fn ($m) => str_contains($m, 'Handedness edge')))
        ->toBeFalse('Sánchez must NOT have Handedness edge');

    // Batter sub-payload for the blade view is populated correctly.
    expect($judge['batter'])->toMatchArray([
        'powerTier'       => 'elite',
        'bats'            => 'L',
        'handedness_edge' => 'L vs R',
    ]);
    expect($sanchez['batter'])->toMatchArray([
        'powerTier'       => 'below',
        'bats'            => 'R',
        'handedness_edge' => null,
    ]);
});

// -----------------------------------------------------------------------------
// Graceful degradation — null profile must never crash the slate.
// -----------------------------------------------------------------------------

it('falls back to the legacy computeFor() behaviour when getBatterProfile returns null', function () {
    fakeBatterSlateHttp();

    // Every hitter → null profile. Slate must still assemble and no
    // batter-level modifier row can appear anywhere.
    bindBatterProfiles([
        NYY_JUDGE   => null,
        NYY_SANCHEZ => null,
        NYY_ROSARIO => null,
        NYY_VOLPE   => null,
        NYY_WELLS   => null,
    ]);

    $slate = app(TodaySlateService::class)->slateFor();

    expect($slate)->toHaveCount(1);
    $players = $slate[0]['players'];
    expect($players)->not->toBeEmpty();

    // Legacy path is guaranteed at the formula level: batterModifiers()
    // returns [] when $batter is null, so computeForWithBatter($flag, null)
    // returns exactly what computeFor($flag) returned. We prove the wiring
    // preserved that guarantee end-to-end by asserting:
    //   · no player carries a batter payload
    //   · no player's top_modifiers list ever names a batter-level lift
    //   · every score is a valid float in [0, 1] (nothing crashed)
    $batterLabels = [
        'Elite power',
        'Plus power',
        'Average power',
        'Handedness edge',
        'Switch-hitter',
        'Top-of-order',
        'Bottom-of-order',
    ];

    foreach ($players as $p) {
        expect($p['batter'])->toBeNull();

        expect($p['probability_score'])
            ->toBeFloat()
            ->toBeGreaterThanOrEqual(0.0)
            ->toBeLessThanOrEqual(1.0);

        foreach ($p['top_modifiers'] as $label) {
            foreach ($batterLabels as $forbidden) {
                expect(str_contains($label, $forbidden))->toBeFalse(
                    "Player {$p['name']}: batter-level label '{$label}' leaked through null-profile path"
                );
            }
        }
    }

    // Sanity: computeFor / computeForWithBatter parity holds at the engine
    // level. Any Flag + null batter must yield the same score as computeFor.
    $engine = app(ProbabilityEngine::class);
    $flag = new Flag();
    $flag->sport = Sport::MLB;
    $flag->sport_data = ['park_hr_factor_favorable' => true, 'pitcher_hand' => 'R'];

    expect($engine->computeForWithBatter($flag, null)->score)
        ->toBe($engine->computeFor($flag)->score);
});
