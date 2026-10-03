<?php

use App\Enums\Sport;
use App\Models\Flag;
use App\Models\User;
use App\Services\Patterns\PatternMiningService;
use Illuminate\Support\Carbon;

/**
 * PatternMiningService — the moat feature's correctness pins.
 *
 * The strategic claim depends on these numbers being right. Mis-mining
 * the user's own log and promoting a false "hot" combo would corrode
 * trust faster than any other number on /stats; mis-labelling a true
 * fade as hot would literally cost the user money.
 *
 * Timezone pinned to America/New_York so verdict_date cutoffs line up
 * between SQLite CI and MySQL in production (same discipline as
 * BankrollTrendServiceTest).
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
    Carbon::setTestNow(Carbon::create(2026, 10, 2, 12, 0, 0, 'America/New_York'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function patternSvc(): PatternMiningService
{
    return app(PatternMiningService::class);
}

/**
 * Build a decided flag with a specific sport_data factor map and a
 * verdict_date within the window. Everything else gets whatever the
 * factory supplies — we only pin what the mining algorithm reads.
 *
 * @param  array<string, bool>  $factors
 */
function flagWith(
    User $u,
    string $sport,
    array $factors,
    string $verdict,
    int $daysAgo = 1,
): Flag {
    $decidedOn = Carbon::now()->subDays($daysAgo)->toDateString();

    return Flag::factory()
        ->for($u)
        ->forSport($sport)
        ->state([
            'sport_data'   => $factors,
            'verdict'      => $verdict,
            'verdict_date' => $decidedOn,
        ])
        ->create();
}

// -----------------------------------------------------------------------------
// Empty history
// -----------------------------------------------------------------------------

it('returns empty hot and cold when the user has zero flags', function () {
    $u = User::factory()->create();

    expect(patternSvc()->mine($u, 60))->toBe(['hot' => [], 'cold' => []]);
});

it('returns empty when flags exist but none can form a 2-factor combo', function () {
    $u = User::factory()->create();

    // Six flags each with a SINGLE true factor — no 2-combo possible.
    for ($i = 0; $i < 6; $i++) {
        flagWith($u, 'MLB', ['platoon_advantage' => true], 'hit', daysAgo: $i + 1);
    }

    expect(patternSvc()->mine($u, 60))->toBe(['hot' => [], 'cold' => []]);
});

// -----------------------------------------------------------------------------
// Expired exclusion
// -----------------------------------------------------------------------------

it('excludes expired flags from the denominator', function () {
    $u = User::factory()->create();

    $factors = ['platoon_advantage' => true, 'wind_out' => true];

    // 5 expired flags with the combo — should be invisible to mining.
    for ($i = 0; $i < 5; $i++) {
        Flag::factory()->for($u)->forSport('MLB')->expired()
            ->state(['sport_data' => $factors])
            ->create();
    }

    expect(patternSvc()->mine($u, 60))->toBe(['hot' => [], 'cold' => []]);
});

// -----------------------------------------------------------------------------
// Window
// -----------------------------------------------------------------------------

it('excludes flags whose verdict_date is older than the window', function () {
    $u = User::factory()->create();
    $factors = ['platoon_advantage' => true, 'wind_out' => true];

    // 5 hits, but all 120d ago → outside a 60d window.
    for ($i = 0; $i < 5; $i++) {
        flagWith($u, 'MLB', $factors, 'hit', daysAgo: 120 + $i);
    }

    expect(patternSvc()->mine($u, 60))->toBe(['hot' => [], 'cold' => []]);
});

// -----------------------------------------------------------------------------
// Sport isolation
// -----------------------------------------------------------------------------

it('does not bleed combos across sports', function () {
    $u = User::factory()->create();

    // MLB combo (platoon + wind) 5× hit
    $mlbFactors = ['platoon_advantage' => true, 'wind_out' => true];
    for ($i = 0; $i < 5; $i++) {
        flagWith($u, 'MLB', $mlbFactors, 'hit', daysAgo: $i + 1);
    }

    // NFL combo (opponent_def + snap_trend) 5× miss. Totally different
    // factor keys — they can't collide — but even if they did, the sport
    // partition should keep them in separate buckets.
    $nflFactors = ['opponent_def_favorable' => true, 'snap_trend_favorable' => true];
    for ($i = 0; $i < 5; $i++) {
        flagWith($u, 'NFL', $nflFactors, 'miss', daysAgo: $i + 1);
    }

    $out = patternSvc()->mine($u, 60);

    // The MLB combo (platoon+wind, 5/5) must appear and must be tagged MLB.
    $mlbCombo = null;
    foreach ($out['hot'] as $row) {
        $keys = array_map(fn ($c) => $c['factor'], $row['combo']);
        sort($keys);
        if ($keys === ['platoon_advantage', 'wind_out']) {
            $mlbCombo = $row;
            break;
        }
    }
    expect($mlbCombo)->not->toBeNull()
        ->and($mlbCombo['sport'])->toBe('MLB')
        ->and($mlbCombo['rate'])->toBe(1.0);

    // The NFL combo (0/5) must appear on cold and be tagged NFL.
    $nflCombo = null;
    foreach ($out['cold'] as $row) {
        $keys = array_map(fn ($c) => $c['factor'], $row['combo']);
        sort($keys);
        if ($keys === ['opponent_def_favorable', 'snap_trend_favorable']) {
            $nflCombo = $row;
            break;
        }
    }
    expect($nflCombo)->not->toBeNull()
        ->and($nflCombo['sport'])->toBe('NFL')
        ->and($nflCombo['rate'])->toBe(0.0);

    // CRITICAL: no row's sport should be a lie about where the combo came
    // from. Every row's factor keys must belong to that sport's eligible
    // set — a crossed-sport bucket would have mixed-origin factors.
    $mlbKeys = ['platoon_advantage','pitcher_fb_rate_favorable','pitcher_hr9_favorable','bullpen_favorable','park_hr_factor_favorable','wind_out','temperature_favorable','matchup_notes_favorable'];
    $nflKeys = ['opponent_def_favorable','snap_trend_favorable','game_script_favorable','share_trend_favorable'];
    foreach (array_merge($out['hot'], $out['cold']) as $row) {
        $expected = $row['sport'] === 'MLB' ? $mlbKeys : $nflKeys;
        foreach ($row['combo'] as $entry) {
            expect(in_array($entry['factor'], $expected, true))->toBeTrue();
        }
    }
});

// -----------------------------------------------------------------------------
// Minimum sample enforcement
// -----------------------------------------------------------------------------

it('excludes combos with fewer than MIN_SAMPLE decided flags', function () {
    $u = User::factory()->create();

    // 4 decided flags of the combo — below the 5-flag floor.
    $factors = ['platoon_advantage' => true, 'wind_out' => true];
    for ($i = 0; $i < 4; $i++) {
        flagWith($u, 'MLB', $factors, 'hit', daysAgo: $i + 1);
    }

    expect(patternSvc()->mine($u, 60))->toBe(['hot' => [], 'cold' => []]);
});

it('includes a combo exactly at MIN_SAMPLE', function () {
    $u = User::factory()->create();

    $factors = ['platoon_advantage' => true, 'wind_out' => true];
    for ($i = 0; $i < PatternMiningService::MIN_SAMPLE; $i++) {
        flagWith($u, 'MLB', $factors, 'hit', daysAgo: $i + 1);
    }

    $out = patternSvc()->mine($u, 60);
    expect($out['hot'])->not->toBeEmpty()
        ->and($out['hot'][0]['decided'])->toBe(PatternMiningService::MIN_SAMPLE)
        ->and($out['hot'][0]['rate'])->toBe(1.0);
});

// -----------------------------------------------------------------------------
// Hot / cold ranking
// -----------------------------------------------------------------------------

it('ranks hot by hit rate DESC with sample DESC as the tiebreaker', function () {
    $u = User::factory()->create();

    // Combo A — 5/5 = 100% (platoon + wind)
    for ($i = 0; $i < 5; $i++) {
        flagWith($u, 'MLB', ['platoon_advantage' => true, 'wind_out' => true], 'hit', daysAgo: $i + 1);
    }

    // Combo B — 6/10 = 60% (platoon + warm)
    for ($i = 0; $i < 6; $i++) {
        flagWith($u, 'MLB', ['platoon_advantage' => true, 'temperature_favorable' => true], 'hit', daysAgo: $i + 20);
    }
    for ($i = 0; $i < 4; $i++) {
        flagWith($u, 'MLB', ['platoon_advantage' => true, 'temperature_favorable' => true], 'miss', daysAgo: $i + 30);
    }

    // Combo C — 3/10 = 30% (bullpen + park)
    for ($i = 0; $i < 3; $i++) {
        flagWith($u, 'MLB', ['bullpen_favorable' => true, 'park_hr_factor_favorable' => true], 'hit', daysAgo: $i + 40);
    }
    for ($i = 0; $i < 7; $i++) {
        flagWith($u, 'MLB', ['bullpen_favorable' => true, 'park_hr_factor_favorable' => true], 'miss', daysAgo: $i + 45);
    }

    $out = patternSvc()->mine($u, 90);

    // Hot: first entry should be the 100% combo.
    expect($out['hot'][0]['rate'])->toBe(1.0);

    // Cold: first entry should be the 30% combo.
    expect($out['cold'][0]['rate'])->toBe(0.3);
});

it('breaks a hit-rate tie on the hot side by larger sample', function () {
    $u = User::factory()->create();

    // Combo A — 5/5 = 100%
    for ($i = 0; $i < 5; $i++) {
        flagWith($u, 'MLB', ['platoon_advantage' => true, 'wind_out' => true], 'hit', daysAgo: $i + 1);
    }

    // Combo B — 6/6 = 100% (same rate, bigger sample → should rank first)
    for ($i = 0; $i < 6; $i++) {
        flagWith($u, 'MLB', ['platoon_advantage' => true, 'temperature_favorable' => true], 'hit', daysAgo: $i + 20);
    }

    $out = patternSvc()->mine($u, 60);

    // Both 100%, so the top row must be the one with decided=6.
    $top = null;
    foreach ($out['hot'] as $row) {
        if ($row['rate'] === 1.0 && count($row['combo']) === 2) {
            $top = $row;
            break;
        }
    }
    expect($top)->not->toBeNull()
        ->and($top['decided'])->toBe(6);
});

// -----------------------------------------------------------------------------
// Combo dedup
// -----------------------------------------------------------------------------

it('treats the same 2 factors as one combo regardless of enumeration order', function () {
    $u = User::factory()->create();

    // Even if the sport_data array lists keys in different orders across
    // flags, the combo bucket should be the same — we care about the set,
    // not the order the user ticked them.
    flagWith($u, 'MLB', ['platoon_advantage' => true, 'wind_out' => true], 'hit', daysAgo: 1);
    flagWith($u, 'MLB', ['wind_out' => true, 'platoon_advantage' => true], 'hit', daysAgo: 2);
    flagWith($u, 'MLB', ['platoon_advantage' => true, 'wind_out' => true], 'hit', daysAgo: 3);
    flagWith($u, 'MLB', ['wind_out' => true, 'platoon_advantage' => true], 'miss', daysAgo: 4);
    flagWith($u, 'MLB', ['platoon_advantage' => true, 'wind_out' => true], 'hit', daysAgo: 5);

    $out = patternSvc()->mine($u, 60);

    // One combo, 5 decided, 4 hits → rate 0.8.
    $target = null;
    foreach ($out['hot'] as $row) {
        $keys = array_map(fn ($c) => $c['factor'], $row['combo']);
        sort($keys);
        if ($keys === ['platoon_advantage', 'wind_out']) {
            $target = $row;
            break;
        }
    }

    expect($target)->not->toBeNull()
        ->and($target['decided'])->toBe(5)
        ->and($target['hits'])->toBe(4)
        ->and($target['rate'])->toBe(0.8);
});
