<?php

declare(strict_types=1);

/**
 * WatchlistPage — /watchlist owner surface.
 *
 * Pins:
 *   · Non-owner → 403 at mount (defense-in-depth with the route middleware).
 *   · Empty state renders when the user has no entries today.
 *   · Entries render, grouped by sport in a stable order (MLB → NFL → NHL → NBA).
 *   · Flag action redirects to /flags/new with the entry's prefills.
 *   · Dismiss removes the entry and the list re-renders without it.
 */

use App\Livewire\WatchlistPage;
use App\Models\User;
use App\Models\WatchlistEntry;
use App\Services\Watchlist\WatchlistService;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
});

function makeWatchlistOwner(): User
{
    return User::factory()->create([
        'role'                => 'owner',
        'subscription_status' => 'none',
    ]);
}

function makeNonOwner(): User
{
    return User::factory()->create([
        'role'                => 'subscriber',
        'subscription_status' => 'active',
    ]);
}

it('403s a non-owner at mount', function () {
    $this->actingAs(makeNonOwner());

    Livewire::test(WatchlistPage::class)
        ->assertStatus(403);
});

it('renders the empty state for an owner with no entries', function () {
    $this->actingAs(makeWatchlistOwner());

    Livewire::test(WatchlistPage::class)
        ->assertSee('Nothing on your watch yet');
});

it('renders entries grouped by sport', function () {
    $user = makeWatchlistOwner();
    $svc  = app(WatchlistService::class);

    $svc->toggle($user, ['name' => 'MLB Guy', 'team' => 'NYY', 'mlb_id' => 1], 'MLB');
    $svc->toggle($user, ['name' => 'NHL Guy', 'team' => 'TOR', 'nhl_id' => 2], 'NHL');
    $svc->toggle($user, ['name' => 'NFL Guy', 'team' => 'KC',  'espn_id' => 3], 'NFL');

    $this->actingAs($user);

    $t = Livewire::test(WatchlistPage::class)
        ->assertSee('MLB Guy')
        ->assertSee('NFL Guy')
        ->assertSee('NHL Guy');

    // Groups keyed by sport in the stable MLB → NFL → NHL → NBA order.
    $groups = $t->get('entriesBySport');
    expect(array_keys($groups))->toBe(['MLB', 'NFL', 'NHL']);
});

it('Flag action redirects to /flags/new with the entry prefills', function () {
    $user = makeWatchlistOwner();
    $svc  = app(WatchlistService::class);

    $svc->toggle($user, [
        'name'     => 'Travis Kelce',
        'team'     => 'KC',
        'position' => 'TE',
        'espn_id'  => 15847,
    ], 'NFL');

    $entry = WatchlistEntry::query()->where('user_id', $user->id)->first();

    $this->actingAs($user);

    Livewire::test(WatchlistPage::class)
        ->call('flagEntry', $entry->id)
        ->assertRedirect(route('flags.new', [
            'player'   => 'Travis Kelce',
            'team'     => 'KC',
            'sport'    => 'NFL',
            'position' => 'TE',
            'espn_id'  => 15847,
        ]));
});

it('Dismiss removes the entry and re-renders without it', function () {
    $user = makeWatchlistOwner();
    $svc  = app(WatchlistService::class);

    $svc->toggle($user, ['name' => 'Pick A', 'team' => 'NYY', 'mlb_id' => 1], 'MLB');
    $svc->toggle($user, ['name' => 'Pick B', 'team' => 'BOS', 'mlb_id' => 2], 'MLB');

    $toDismiss = WatchlistEntry::query()
        ->where('user_id', $user->id)
        ->where('player_name', 'Pick A')
        ->first();

    $this->actingAs($user);

    $t = Livewire::test(WatchlistPage::class)
        ->assertSee('Pick A')
        ->assertSee('Pick B');

    $t->call('dismiss', $toDismiss->id)
        ->assertDontSee('Pick A')
        ->assertSee('Pick B');

    expect(WatchlistEntry::query()->count())->toBe(1);
});
