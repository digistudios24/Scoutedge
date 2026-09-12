<?php

/**
 * DecidedFlags Livewire component — the /flags/history review page.
 *
 * Owner sees only their own decided (hit/miss/expired) flags; active
 * flags never appear here. Filters (verdict / sport / tier / search)
 * narrow the list; a non-owner can't reach the page at all; the empty
 * state renders when no rows match.
 */

use App\Livewire\DecidedFlags;
use App\Models\Flag;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    config(['app.timezone' => 'America/New_York']);
    date_default_timezone_set('America/New_York');
});

function dfMakeOwner(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => 'owner',
        'subscription_status' => 'none',
    ], $overrides));
}

function dfMakeSubscriber(): User
{
    return User::factory()->create([
        'role' => 'subscriber',
        'subscription_status' => 'active',
    ]);
}

// =====================================================================
// Access control
// =====================================================================

it('non-owner hitting /flags/history gets 403', function () {
    $subscriber = dfMakeSubscriber();
    $this->actingAs($subscriber);

    // Route middleware `owner` is what actually turns the request away;
    // the component mount() is defence-in-depth on the same 403 shape.
    $this->get('/flags/history')->assertStatus(403);
});

it('guest is bounced to login', function () {
    $this->get('/flags/history')->assertRedirect('/login');
});

// =====================================================================
// Scope — decided vs active, per-owner isolation
// =====================================================================

it('owner sees only decided flags, not active', function () {
    $owner = dfMakeOwner();
    $this->actingAs($owner);

    $active = Flag::factory()->for($owner)->create([
        'player_name' => 'Active Andy',
        'sport' => 'MLB',
        'verdict' => null,
    ]);
    $hit = Flag::factory()->for($owner)->hit()->create([
        'player_name' => 'Hit Harry',
        'sport' => 'MLB',
    ]);
    $miss = Flag::factory()->for($owner)->miss()->create([
        'player_name' => 'Miss Molly',
        'sport' => 'MLB',
    ]);
    $expired = Flag::factory()->for($owner)->expired()->create([
        'player_name' => 'Expired Ed',
        'sport' => 'NBA',
    ]);

    $view = Livewire::test(DecidedFlags::class);

    $flags = $view->instance()->flags;
    expect($flags->pluck('player_name')->all())
        ->toContain('Hit Harry')
        ->toContain('Miss Molly')
        ->toContain('Expired Ed')
        ->not->toContain('Active Andy');
    expect($view->instance()->counts)->toMatchArray([
        'all' => 3,
        'hit' => 1,
        'miss' => 1,
        'expired' => 1,
    ]);
});

it('owner does NOT see another users decided flags (cross-tenant isolation)', function () {
    $owner = dfMakeOwner();
    $other = dfMakeOwner();

    Flag::factory()->for($owner)->hit()->create(['player_name' => 'Mine A']);
    Flag::factory()->for($owner)->miss()->create(['player_name' => 'Mine B']);
    Flag::factory()->for($other)->hit()->create(['player_name' => 'Theirs A']);
    Flag::factory()->for($other)->expired()->create(['player_name' => 'Theirs B']);

    $this->actingAs($owner);

    $view = Livewire::test(DecidedFlags::class);
    $names = $view->instance()->flags->pluck('player_name')->all();

    expect($names)
        ->toContain('Mine A')
        ->toContain('Mine B')
        ->not->toContain('Theirs A')
        ->not->toContain('Theirs B');
    expect($view->instance()->counts['all'])->toBe(2);
});

// =====================================================================
// Filters
// =====================================================================

it('verdict filter narrows the list', function () {
    $owner = dfMakeOwner();
    $this->actingAs($owner);

    Flag::factory()->for($owner)->hit()->create(['player_name' => 'H1']);
    Flag::factory()->for($owner)->hit()->create(['player_name' => 'H2']);
    Flag::factory()->for($owner)->miss()->create(['player_name' => 'M1']);
    Flag::factory()->for($owner)->expired()->create(['player_name' => 'E1']);

    $view = Livewire::test(DecidedFlags::class)
        ->call('setVerdictFilter', 'hit');

    $names = $view->instance()->flags->pluck('player_name')->all();
    expect($names)->toContain('H1')->toContain('H2')
        ->not->toContain('M1')->not->toContain('E1');

    $view->call('setVerdictFilter', 'miss');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['M1']);

    $view->call('setVerdictFilter', 'expired');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['E1']);

    // Unknown value silently clamps to 'all'.
    $view->call('setVerdictFilter', 'garbage');
    expect($view->get('verdictFilter'))->toBe('all');
    expect($view->instance()->flags)->toHaveCount(4);
});

it('sport filter narrows the list', function () {
    $owner = dfMakeOwner();
    $this->actingAs($owner);

    Flag::factory()->for($owner)->forSport('MLB')->hit()->create(['player_name' => 'Baseball Guy']);
    Flag::factory()->for($owner)->forSport('NBA')->hit()->create(['player_name' => 'Hoops Guy']);
    Flag::factory()->for($owner)->forSport('NFL')->miss()->create(['player_name' => 'Football Guy']);

    $view = Livewire::test(DecidedFlags::class)
        ->call('setSportFilter', 'NBA');

    $names = $view->instance()->flags->pluck('player_name')->all();
    expect($names)->toBe(['Hoops Guy']);

    $view->call('setSportFilter', 'MLB');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['Baseball Guy']);

    $view->call('setSportFilter', 'NFL');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['Football Guy']);
});

it('tier filter narrows the list', function () {
    $owner = dfMakeOwner();
    $this->actingAs($owner);

    Flag::factory()->for($owner)->highConfidence()->hit()->create(['player_name' => 'High Read']);
    Flag::factory()->for($owner)->mediumConfidence()->hit()->create(['player_name' => 'Medium Read']);
    Flag::factory()->for($owner)->watch()->miss()->create(['player_name' => 'Watch Read']);

    $view = Livewire::test(DecidedFlags::class)
        ->call('setTierFilter', 'high');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['High Read']);

    $view->call('setTierFilter', 'medium');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['Medium Read']);

    $view->call('setTierFilter', 'watch');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['Watch Read']);
});

it('search matches partial player names case-insensitively', function () {
    $owner = dfMakeOwner();
    $this->actingAs($owner);

    Flag::factory()->for($owner)->hit()->create(['player_name' => 'Aaron Judge']);
    Flag::factory()->for($owner)->hit()->create(['player_name' => 'Bryce Harper']);
    Flag::factory()->for($owner)->miss()->create(['player_name' => 'Jose Altuve']);

    // Lowercase substring of a mixed-case name.
    $view = Livewire::test(DecidedFlags::class)
        ->set('search', 'judge');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['Aaron Judge']);

    // Substring in the middle of a name, mixed case.
    $view->set('search', 'HARPer');
    expect($view->instance()->flags->pluck('player_name')->all())->toBe(['Bryce Harper']);

    // Substring hitting multiple rows (all three contain the letter 'e').
    $view->set('search', 'e');
    $names = $view->instance()->flags->pluck('player_name')->all();
    expect($names)->toContain('Aaron Judge')->toContain('Bryce Harper')->toContain('Jose Altuve');

    // No match → empty list.
    $view->set('search', 'zzzz');
    expect($view->instance()->flags)->toHaveCount(0);
});

// =====================================================================
// Empty state
// =====================================================================

it('renders the empty-state copy when no rows match', function () {
    $owner = dfMakeOwner();
    $this->actingAs($owner);

    // No decided flags at all.
    Livewire::test(DecidedFlags::class)
        ->assertSee('No decided flags yet')
        ->assertSee('File a few, mark some verdicts, come back');

    // Now add rows but filter to something with zero matches — the
    // empty-state stands in.
    Flag::factory()->for($owner)->hit()->create(['player_name' => 'Only Hit']);

    Livewire::test(DecidedFlags::class)
        ->set('search', 'nomatch-xyz')
        ->assertSee('No decided flags yet');
});
