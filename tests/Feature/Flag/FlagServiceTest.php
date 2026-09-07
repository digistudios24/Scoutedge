<?php

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Enums\Verdict;
use App\Models\Flag;
use App\Models\User;
use App\Services\FlagService;
use Illuminate\Support\Carbon;

/**
 * FlagService — write-path (createFlag, recordVerdict, markExpired, sweepExpiredFor).
 *
 * These tests are Omar's contract. They pin down the SSoT invariants (BR-001,
 * BR-004, BR-005, BR-006) so the implementation cannot silently drift.
 *
 * NOTE: sweep tests set config('app.timezone') = 'America/New_York' explicitly.
 * The founder decision FOUNDER-DECISIONS-LOG.md #P1 makes this the fixed app TZ.
 */
beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
});

function svc(): FlagService
{
    return app(FlagService::class);
}

// -----------------------------------------------------------------------------
// createFlag — persistence + derivation
// -----------------------------------------------------------------------------

it('createFlag persists every field and derives window_closes_at = flagged_date + window', function () {
    $user = User::factory()->create();
    $filed = Carbon::create(2026, 9, 5, 0, 0, 0, 'America/New_York');

    $flag = svc()->createFlag($user, [
        'player_name' => 'Aaron Judge',
        'sport' => Sport::MLB->value,
        'team' => 'NYY',
        'position' => 'RF',
        'observation_note' => 'Launch angle looked reset late in BP; barrel back on inside pitches.',
        'confidence_tier' => ConfidenceTier::High->value,
        'conversion_window_days' => 2,
        'flagged_date' => $filed->toDateString(),
    ]);

    expect($flag)->toBeInstanceOf(Flag::class)
        ->and($flag->exists)->toBeTrue()
        ->and($flag->user_id)->toBe($user->id)
        ->and($flag->player_name)->toBe('Aaron Judge')
        ->and($flag->sport->value)->toBe('MLB')
        ->and($flag->team)->toBe('NYY')
        ->and($flag->position)->toBe('RF')
        ->and($flag->confidence_tier->value)->toBe('high')
        ->and($flag->conversion_window_days)->toBe(2)
        ->and($flag->flagged_date->toDateString())->toBe('2026-09-05')
        ->and($flag->window_closes_at->toDateString())->toBe('2026-09-07')
        ->and($flag->verdict)->toBeNull()
        ->and($flag->verdict_date)->toBeNull();
});

it('createFlag defaults flagged_date to today when the caller omits it', function () {
    $user = User::factory()->create();
    Carbon::setTestNow(Carbon::create(2026, 9, 7, 14, 0, 0, 'America/New_York'));

    $flag = svc()->createFlag($user, [
        'player_name' => 'Player X',
        'sport' => 'MLB',
        'team' => 'HOU',
        'observation_note' => 'ok',
        'confidence_tier' => 'medium',
        'conversion_window_days' => 1,
    ]);

    expect($flag->flagged_date->toDateString())->toBe('2026-09-07')
        ->and($flag->window_closes_at->toDateString())->toBe('2026-09-08');

    Carbon::setTestNow();
});

it('createFlag rejects an observation_note longer than 200 chars (BR-007)', function () {
    $user = User::factory()->create();

    svc()->createFlag($user, [
        'player_name' => 'Player X',
        'sport' => 'MLB',
        'team' => 'HOU',
        'observation_note' => str_repeat('a', 201),
        'confidence_tier' => 'high',
        'conversion_window_days' => 2,
    ]);
})->throws(InvalidArgumentException::class);

it('createFlag rejects a sport outside the enum (BR-009)', function () {
    $user = User::factory()->create();

    svc()->createFlag($user, [
        'player_name' => 'Player X',
        'sport' => 'NHL',
        'team' => 'BOS',
        'observation_note' => 'ok',
        'confidence_tier' => 'high',
        'conversion_window_days' => 2,
    ]);
})->throws(InvalidArgumentException::class);

it('createFlag rejects a confidence tier outside the enum (BR-003)', function () {
    $user = User::factory()->create();

    svc()->createFlag($user, [
        'player_name' => 'Player X',
        'sport' => 'MLB',
        'team' => 'HOU',
        'observation_note' => 'ok',
        'confidence_tier' => 'super-high',
        'conversion_window_days' => 2,
    ]);
})->throws(InvalidArgumentException::class);

it('createFlag rejects conversion_window_days = 0 (BR-004)', function () {
    $user = User::factory()->create();

    svc()->createFlag($user, [
        'player_name' => 'Player X',
        'sport' => 'MLB',
        'team' => 'HOU',
        'observation_note' => 'ok',
        'confidence_tier' => 'high',
        'conversion_window_days' => 0,
    ]);
})->throws(InvalidArgumentException::class);

it('createFlag rejects conversion_window_days = 4 (BR-004)', function () {
    $user = User::factory()->create();

    svc()->createFlag($user, [
        'player_name' => 'Player X',
        'sport' => 'MLB',
        'team' => 'HOU',
        'observation_note' => 'ok',
        'confidence_tier' => 'high',
        'conversion_window_days' => 4,
    ]);
})->throws(InvalidArgumentException::class);

it('createFlag accepts each valid conversion window (1, 2, 3)', function (int $window) {
    $user = User::factory()->create();

    $flag = svc()->createFlag($user, [
        'player_name' => 'Player X',
        'sport' => 'MLB',
        'team' => 'HOU',
        'observation_note' => 'ok',
        'confidence_tier' => 'high',
        'conversion_window_days' => $window,
    ]);

    expect($flag->conversion_window_days)->toBe($window);
})->with([1, 2, 3]);

// -----------------------------------------------------------------------------
// recordVerdict
// -----------------------------------------------------------------------------

it("recordVerdict('hit') sets verdict + verdict_date = today", function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 8, 0, 0, 'America/New_York'));
    $flag = Flag::factory()->active()->daysAgo(1)->create();

    $updated = svc()->recordVerdict($flag, 'hit');

    expect($updated->verdict->value)->toBe('hit')
        ->and($updated->verdict_date->toDateString())->toBe('2026-09-10');

    Carbon::setTestNow();
});

it("recordVerdict('miss') sets verdict + verdict_date = today", function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 8, 0, 0, 'America/New_York'));
    $flag = Flag::factory()->active()->daysAgo(1)->create();

    $updated = svc()->recordVerdict($flag, 'miss');

    expect($updated->verdict->value)->toBe('miss')
        ->and($updated->verdict_date->toDateString())->toBe('2026-09-10');

    Carbon::setTestNow();
});

it("recordVerdict('expired') is refused — expired is only via markExpired", function () {
    $flag = Flag::factory()->active()->create();
    svc()->recordVerdict($flag, 'expired');
})->throws(InvalidArgumentException::class);

it('recordVerdict on an already-decided flag is refused (BR-005: never returns to active)', function () {
    $flag = Flag::factory()->hit()->create();
    svc()->recordVerdict($flag, 'miss');
})->throws(InvalidArgumentException::class);

it('recordVerdict rejects an unknown verdict string', function () {
    $flag = Flag::factory()->active()->create();
    svc()->recordVerdict($flag, 'draw');
})->throws(InvalidArgumentException::class);

// -----------------------------------------------------------------------------
// markExpired
// -----------------------------------------------------------------------------

it("markExpired sets verdict='expired' and verdict_date=window_closes_at (BR-006)", function () {
    $filed = Carbon::create(2026, 9, 3, 0, 0, 0, 'America/New_York');
    $flag = Flag::factory()->active()->filedOn($filed)->withWindow(2)->create();
    // window_closes_at = 2026-09-05

    $updated = svc()->markExpired($flag);

    expect($updated->verdict->value)->toBe('expired')
        ->and($updated->verdict_date->toDateString())->toBe('2026-09-05');
});

it('markExpired on an already-decided flag is refused (BR-005)', function () {
    $flag = Flag::factory()->hit()->create();
    svc()->markExpired($flag);
})->throws(InvalidArgumentException::class);

// -----------------------------------------------------------------------------
// sweepExpiredFor
// -----------------------------------------------------------------------------

it('sweepExpiredFor: window that closed at 00:00 today (window_closes_at = yesterday) is marked expired', function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 0, 5, 0, 'America/New_York'));
    $user = User::factory()->create();

    $flag = Flag::factory()->for($user)->active()
        ->state([
            'flagged_date' => '2026-09-08',
            'conversion_window_days' => 1,
            'window_closes_at' => '2026-09-09', // closed at 00:00 on 2026-09-10
        ])
        ->create();

    $swept = svc()->sweepExpiredFor($user);

    // QUERY-PATTERNS #11 stamps verdict_date = CURDATE(); the load-bearing
    // assertion is that verdict flipped to 'expired' and a date was recorded.
    // (See flag report note: BR-006 says the expiry MOMENT is end-of-window,
    // which is a doc-vs-canonical-query discrepancy for Omar/Ingrid to settle.)
    expect($swept)->toBe(1)
        ->and($flag->refresh()->verdict->value)->toBe('expired')
        ->and($flag->verdict_date)->not->toBeNull();

    Carbon::setTestNow();
});

it('sweepExpiredFor: window that closed yesterday (window_closes_at day-before-yesterday) is marked expired', function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 0, 5, 0, 'America/New_York'));
    $user = User::factory()->create();

    $flag = Flag::factory()->for($user)->active()
        ->state([
            'flagged_date' => '2026-09-06',
            'conversion_window_days' => 2,
            'window_closes_at' => '2026-09-08',
        ])
        ->create();

    $swept = svc()->sweepExpiredFor($user);

    expect($swept)->toBe(1)
        ->and($flag->refresh()->verdict->value)->toBe('expired');

    Carbon::setTestNow();
});

it('sweepExpiredFor: window that closes tomorrow (window_closes_at = today) is NOT marked expired', function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 12, 0, 0, 'America/New_York'));
    $user = User::factory()->create();

    $flag = Flag::factory()->for($user)->active()
        ->state([
            'flagged_date' => '2026-09-09',
            'conversion_window_days' => 1,
            'window_closes_at' => '2026-09-10',
        ])
        ->create();

    $swept = svc()->sweepExpiredFor($user);

    expect($swept)->toBe(0)
        ->and($flag->refresh()->verdict)->toBeNull();

    Carbon::setTestNow();
});

it('sweepExpiredFor: window in the future is NOT marked expired', function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 12, 0, 0, 'America/New_York'));
    $user = User::factory()->create();

    $flag = Flag::factory()->for($user)->active()
        ->state([
            'flagged_date' => '2026-09-10',
            'conversion_window_days' => 3,
            'window_closes_at' => '2026-09-13',
        ])
        ->create();

    $swept = svc()->sweepExpiredFor($user);

    expect($swept)->toBe(0)
        ->and($flag->refresh()->verdict)->toBeNull();

    Carbon::setTestNow();
});

it('sweepExpiredFor: already-decided flags are untouched (idempotent)', function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 12, 0, 0, 'America/New_York'));
    $user = User::factory()->create();

    $hit = Flag::factory()->for($user)->hit()->create();
    $miss = Flag::factory()->for($user)->miss()->create();
    $already = Flag::factory()->for($user)->expired()->create();

    $swept = svc()->sweepExpiredFor($user);

    expect($swept)->toBe(0)
        ->and($hit->refresh()->verdict->value)->toBe('hit')
        ->and($miss->refresh()->verdict->value)->toBe('miss')
        ->and($already->refresh()->verdict->value)->toBe('expired');

    Carbon::setTestNow();
});

it('sweepExpiredFor: with nothing to sweep returns 0', function () {
    $user = User::factory()->create();
    expect(svc()->sweepExpiredFor($user))->toBe(0);
});

it('sweepExpiredFor: sweeps multiple expired flags in one call and returns the count', function () {
    Carbon::setTestNow(Carbon::create(2026, 9, 10, 0, 5, 0, 'America/New_York'));
    $user = User::factory()->create();

    // Three flags whose windows have all closed:
    Flag::factory()->count(3)->for($user)->active()
        ->state([
            'flagged_date' => '2026-09-05',
            'conversion_window_days' => 2,
            'window_closes_at' => '2026-09-07',
        ])
        ->create();

    // One still active in-window:
    Flag::factory()->for($user)->active()
        ->state([
            'flagged_date' => '2026-09-10',
            'conversion_window_days' => 2,
            'window_closes_at' => '2026-09-12',
        ])
        ->create();

    $swept = svc()->sweepExpiredFor($user);

    expect($swept)->toBe(3);

    Carbon::setTestNow();
});
