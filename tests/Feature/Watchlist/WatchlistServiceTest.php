<?php

declare(strict_types=1);

/**
 * WatchlistService + watchlist_entries table.
 *
 * Pins:
 *   · toggle() adds then removes — classic two-click idempotency.
 *   · Unique index (user_id, sport, player_name, watched_on) blocks dupes;
 *     a double-click race lands cleanly on "removed" rather than crashing.
 *   · entriesForToday() returns only today's rows for the given user.
 *   · clearOlderThan() drops yesterday + older, keeps today.
 *   · entriesForToday() is empty for a fresh user.
 */

use App\Models\User;
use App\Models\WatchlistEntry;
use App\Services\Watchlist\WatchlistService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
});

function makeWatchOwner(): User
{
    return User::factory()->create([
        'role'                => 'owner',
        'subscription_status' => 'none',
    ]);
}

function samplePick(string $name = 'Aaron Judge'): array
{
    return [
        'name'              => $name,
        'team'              => 'NYY',
        'position'          => 'OF',
        'mlb_id'            => 592450,
        'team_implied'      => 5.8,
        'team_implied_tier' => 'hot',
        'hrScore'           => [
            'score' => 78,
            'tier'  => 'elite',
        ],
    ];
}

it('toggles an entry on, then off', function () {
    $user = makeWatchOwner();
    $svc  = app(WatchlistService::class);

    expect($svc->isWatched($user, 'MLB', 'Aaron Judge'))->toBeFalse();

    $added = $svc->toggle($user, samplePick(), 'MLB');
    expect($added)->toBeTrue();
    expect($svc->isWatched($user, 'MLB', 'Aaron Judge'))->toBeTrue();

    $removed = $svc->toggle($user, samplePick(), 'MLB');
    expect($removed)->toBeFalse();
    expect($svc->isWatched($user, 'MLB', 'Aaron Judge'))->toBeFalse();
});

it('snapshots the pick payload (score, tier, team_implied) on insert', function () {
    $user = makeWatchOwner();
    $svc  = app(WatchlistService::class);

    $svc->toggle($user, samplePick(), 'MLB');

    $row = WatchlistEntry::query()->where('user_id', $user->id)->first();
    expect($row)->not->toBeNull();
    expect($row->sport)->toBe('MLB');
    expect($row->team)->toBe('NYY');
    expect($row->position)->toBe('OF');
    expect($row->market)->toBe('Anytime HR');
    expect($row->external_id)->toBe('592450');
    expect($row->payload['score'])->toBe(78);
    expect($row->payload['tier'])->toBe('elite');
    expect($row->payload['team_implied'])->toEqualWithDelta(5.8, 0.01);
});

it('refuses to insert a duplicate for the same (user, sport, player, day)', function () {
    $user = makeWatchOwner();
    $svc  = app(WatchlistService::class);

    $svc->toggle($user, samplePick(), 'MLB');
    expect(WatchlistEntry::query()->count())->toBe(1);

    // A second toggle removes rather than inserts a duplicate.
    $svc->toggle($user, samplePick(), 'MLB');
    expect(WatchlistEntry::query()->count())->toBe(0);

    // Toggle on again, then force the race path by inserting a dup
    // directly — the unique index should block it.
    $svc->toggle($user, samplePick(), 'MLB');

    $threw = false;
    try {
        $user->watchlistEntries()->create([
            'sport'       => 'MLB',
            'player_name' => 'Aaron Judge',
            'market'      => 'Anytime HR',
            'watched_on'  => CarbonImmutable::now(config('app.timezone'))->toDateString(),
        ]);
    } catch (\Illuminate\Database\QueryException) {
        $threw = true;
    }
    expect($threw)->toBeTrue();
});

it('clearOlderThan removes yesterday + older but keeps today', function () {
    $user = makeWatchOwner();
    $tz   = config('app.timezone');

    // Yesterday
    $user->watchlistEntries()->create([
        'sport'       => 'MLB',
        'player_name' => 'Yesterday Guy',
        'watched_on'  => CarbonImmutable::now($tz)->subDay()->toDateString(),
    ]);
    // Two days ago
    $user->watchlistEntries()->create([
        'sport'       => 'NFL',
        'player_name' => 'Old Guy',
        'watched_on'  => CarbonImmutable::now($tz)->subDays(2)->toDateString(),
    ]);
    // Today — must survive
    $user->watchlistEntries()->create([
        'sport'       => 'NHL',
        'player_name' => 'Today Guy',
        'watched_on'  => CarbonImmutable::now($tz)->toDateString(),
    ]);

    $svc    = app(WatchlistService::class);
    $cutoff = CarbonImmutable::now($tz)->startOfDay();
    $deleted = $svc->clearOlderThan($cutoff);

    expect($deleted)->toBe(2);
    expect(WatchlistEntry::query()->count())->toBe(1);
    expect(WatchlistEntry::query()->first()->player_name)->toBe('Today Guy');
});

it('entriesForToday is empty for a fresh user', function () {
    $user = makeWatchOwner();
    $svc  = app(WatchlistService::class);

    expect($svc->entriesForToday($user))->toHaveCount(0);
});

it('entriesForToday returns only today, and only for this user', function () {
    $tz    = config('app.timezone');
    $me    = makeWatchOwner();
    $other = makeWatchOwner();
    $svc   = app(WatchlistService::class);

    // Mine today
    $svc->toggle($me, samplePick('My Guy'), 'MLB');
    // Mine yesterday — must NOT show
    $me->watchlistEntries()->create([
        'sport'       => 'MLB',
        'player_name' => 'My Yesterday Guy',
        'watched_on'  => CarbonImmutable::now($tz)->subDay()->toDateString(),
    ]);
    // Other user today — must NOT leak
    $svc->toggle($other, samplePick('Their Guy'), 'MLB');

    $mine = $svc->entriesForToday($me);
    expect($mine)->toHaveCount(1);
    expect($mine->first()->player_name)->toBe('My Guy');
});

it('isWatched is sport-aware', function () {
    $user = makeWatchOwner();
    $svc  = app(WatchlistService::class);

    $svc->toggle($user, samplePick('Dual Name'), 'MLB');

    expect($svc->isWatched($user, 'MLB', 'Dual Name'))->toBeTrue();
    expect($svc->isWatched($user, 'NFL', 'Dual Name'))->toBeFalse();
});
