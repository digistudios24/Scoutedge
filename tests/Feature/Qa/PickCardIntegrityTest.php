<?php

/**
 * PickCardIntegrityTest — paywall + presentation checks for the enhanced
 * Daily Pick Card (score + odds + factor chips).
 *
 * Non-negotiable: the subscriber-facing /pick page MUST NOT leak any of
 * the owner-side reasoning fields. This file guards that boundary end-to-
 * end (route → Livewire → Blade), and separately unit-tests the DTO to
 * pin down the label ordering + odds display rules.
 */

use App\Dtos\PickCardDto;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
});

function pciMakeOwner(): User
{
    return User::factory()->create([
        'role' => 'owner',
        'subscription_status' => 'none',
    ]);
}

function pciMakeSubscriber(): User
{
    return User::factory()->create([
        'role' => 'subscriber',
        'subscription_status' => 'active',
    ]);
}

function pciSeedTodayFlag(User $owner, array $overrides = []): Flag
{
    $today = Carbon::today('America/New_York')->toDateString();

    return Flag::factory()->create(array_merge([
        'user_id' => $owner->id,
        'player_name' => 'Aaron Judge',
        'team' => 'NYY',
        'sport' => 'MLB',
        'confidence_tier' => 'high',
        // First sentence is intentionally the safe teaser; the SECRET_
        // marker sits after the period and MUST be redacted away.
        'observation_note' => 'Strong platoon spot tonight. SECRET_REASONING_marker_never_show_to_subscriber_ever',
        'conversion_window_days' => 2,
        'flagged_date' => $today,
        'window_closes_at' => Carbon::today('America/New_York')->addDays(2)->toDateString(),
        'verdict' => null,
        'odds_at_flag' => 250,
        'factors_aligned' => 4,
        'factors_total' => 5,
        'sport_data' => [
            'platoon_advantage'         => true,
            'pitcher_fb_rate_favorable' => true,
            'pitcher_hr9_favorable'     => false,
            'park_hr_factor_favorable'  => true,
            'wind_out'                  => true,
            'temperature_favorable'     => true,
            'matchup_notes_favorable'   => true,
        ],
    ], $overrides));
}

// =================================================================
// Route + rendered HTML integrity
// =================================================================

it('subscriber sees the pick card page with 200', function () {
    $owner = pciMakeOwner();
    pciSeedTodayFlag($owner);

    $sub = pciMakeSubscriber();
    $res = $this->actingAs($sub)->get('/pick');
    $res->assertOk();
    expect($res->getContent())->toContain('Aaron Judge');
});

it('subscriber HTML never leaks owner-only reasoning strings', function () {
    $owner = pciMakeOwner();
    pciSeedTodayFlag($owner);

    $sub = pciMakeSubscriber();
    $res = $this->actingAs($sub)->get('/pick');
    $res->assertOk();

    $body = $res->getContent();

    // The post-teaser tail of the observation must not appear verbatim.
    expect(str_contains($body, 'SECRET_REASONING_marker_never_show_to_subscriber_ever'))
        ->toBeFalse('Raw observation_note tail leaked to subscriber');

    // Owner-only field names must not appear in the rendered HTML either.
    foreach ([
        'observation_note',
        'sport_data',
        'confidence_tier',
        'window_closes_at',
        'conversion_window_days',
    ] as $forbidden) {
        expect(str_contains($body, $forbidden))
            ->toBeFalse("Rendered HTML contains forbidden key: {$forbidden}");
    }

    // And the raw sport_data key names must not slip through as chip text
    // (only the whitelisted human labels should be rendered).
    foreach ([
        'platoon_advantage',
        'pitcher_fb_rate_favorable',
        'park_hr_factor_favorable',
        'wind_out',
        'temperature_favorable',
        'matchup_notes_favorable',
    ] as $forbidden) {
        expect(str_contains($body, $forbidden))
            ->toBeFalse("Rendered HTML contains raw sport_data key: {$forbidden}");
    }
});

it('subscriber HTML surfaces the score, odds, and human factor labels', function () {
    $owner = pciMakeOwner();
    pciSeedTodayFlag($owner);

    $sub = pciMakeSubscriber();
    $body = $this->actingAs($sub)->get('/pick')->assertOk()->getContent();

    // Score badge "4/5" and odds "+250".
    expect($body)->toContain('4/5');
    expect($body)->toContain('+250');

    // Top-3 labels in mapping order for the seeded booleans:
    // platoon_advantage, pitcher_fb_rate_favorable, park_hr_factor_favorable.
    expect($body)->toContain('Strong platoon');
    expect($body)->toContain('Fly-ball pitcher');
    expect($body)->toContain("Hitter&#039;s park");

    // Later labels in the mapping must NOT be surfaced (max 3).
    expect(str_contains($body, 'Wind out'))->toBeFalse();
    expect(str_contains($body, 'Hot night'))->toBeFalse();
    expect(str_contains($body, 'Eye-test aligned'))->toBeFalse();
});

// =================================================================
// DTO unit-level guarantees
// =================================================================

it('DTO picks top-3 factor labels in the declared mapping order', function () {
    $owner = pciMakeOwner();
    $flag = pciSeedTodayFlag($owner);
    $flag->refresh();

    $dto = PickCardDto::fromFlag($flag);

    expect($dto->factorLabels)->toBe([
        'Strong platoon',
        'Fly-ball pitcher',
        "Hitter's park",
    ]);
    expect(count($dto->factorLabels))->toBeLessThanOrEqual(3);
});

it('DTO carries score + odds fields off the Flag', function () {
    $owner = pciMakeOwner();
    $flag = pciSeedTodayFlag($owner);
    $flag->refresh();

    $dto = PickCardDto::fromFlag($flag);
    expect($dto->factorsAligned)->toBe(4);
    expect($dto->factorsTotal)->toBe(5);
    expect($dto->oddsAtFlag)->toBe(250);
});

it('null / non-integer odds surface as em-dash in the rendered HTML', function () {
    $owner = pciMakeOwner();
    pciSeedTodayFlag($owner, ['odds_at_flag' => null]);

    $sub = pciMakeSubscriber();
    $body = $this->actingAs($sub)->get('/pick')->assertOk()->getContent();

    expect($body)->toContain('—');
    expect(str_contains($body, '+0'))->toBeFalse();
});

it('positive odds render with a leading plus, negative without', function () {
    $owner = pciMakeOwner();

    // Positive
    $dto = PickCardDto::fromFlag(pciSeedTodayFlag($owner, ['odds_at_flag' => 250])->refresh());
    expect($dto->oddsAtFlag)->toBe(250);

    // Negative
    Flag::query()->delete();
    $neg = pciSeedTodayFlag($owner, ['odds_at_flag' => -110])->refresh();
    $dtoNeg = PickCardDto::fromFlag($neg);
    expect($dtoNeg->oddsAtFlag)->toBe(-110);

    // Rendered path — negative should appear without a plus.
    $sub = pciMakeSubscriber();
    $body = $this->actingAs($sub)->get('/pick')->assertOk()->getContent();
    expect($body)->toContain('-110');
    expect(str_contains($body, '+-110'))->toBeFalse();
});

it('DTO returns empty labels when sport_data is missing or unknown sport', function () {
    $owner = pciMakeOwner();
    $flag = pciSeedTodayFlag($owner, [
        'sport_data' => null,
        'factors_aligned' => 0,
        'factors_total' => 0,
    ])->refresh();

    $dto = PickCardDto::fromFlag($flag);
    expect($dto->factorLabels)->toBe([]);
    expect($dto->factorsAligned)->toBe(0);
    expect($dto->factorsTotal)->toBe(0);
});
