<?php

/**
 * BatterProfile DTO — pure data-envelope tests.
 *
 * These tests pin:
 *   · constructor accepts every field with its documented type
 *   · powerTierFor() classifies each ISO band exactly per the SSOT
 *   · toLivewire() / fromLivewire() round-trips every field, including
 *     nullable ones and defaults
 *   · Wireable interface implementation is complete (both hooks exist and
 *     work under the interface method signatures)
 *
 * No HTTP, no cache, no service — the DTO must be constructable from
 * hand-authored data (that's what makes it useful in tests for the
 * probability formula agents own next door).
 */

use App\Dtos\BatterProfile;
use Livewire\Wireable;

// -----------------------------------------------------------------------------
// construction
// -----------------------------------------------------------------------------

it('accepts every field with the documented type', function () {
    $p = new BatterProfile(
        mlbId:      660271,
        name:       'Shohei Ohtani',
        bats:       'L',
        slg:        0.646,
        iso:        0.336,
        lineupSpot: 2,
        powerTier:  'elite',
    );

    expect($p->mlbId)->toBe(660271)
        ->and($p->name)->toBe('Shohei Ohtani')
        ->and($p->bats)->toBe('L')
        ->and($p->slg)->toBe(0.646)
        ->and($p->iso)->toBe(0.336)
        ->and($p->lineupSpot)->toBe(2)
        ->and($p->powerTier)->toBe('elite');
});

it('applies documented defaults for the optional fields', function () {
    $p = new BatterProfile(
        mlbId: 1,
        name:  'Rookie Callup',
        bats:  'R',
    );

    expect($p->slg)->toBeNull()
        ->and($p->iso)->toBeNull()
        ->and($p->lineupSpot)->toBeNull()
        ->and($p->powerTier)->toBe('unknown');
});

it('accepts a switch hitter', function () {
    $p = new BatterProfile(mlbId: 2, name: 'Switch Guy', bats: 'S');

    expect($p->bats)->toBe('S');
});

// -----------------------------------------------------------------------------
// powerTierFor() classification — the SSOT thresholds
// -----------------------------------------------------------------------------

it('classifies ISO into the documented power tier buckets', function (?float $iso, string $tier) {
    expect(BatterProfile::powerTierFor($iso))->toBe($tier);
})->with([
    // elite: iso >= .250
    'elite lower bound'    => [0.250, 'elite'],
    'elite well above'     => [0.400, 'elite'],

    // plus: [.200, .250)
    'plus lower bound'     => [0.200, 'plus'],
    'plus just below elite'=> [0.249, 'plus'],

    // average: [.150, .200)
    'average lower bound'  => [0.150, 'average'],
    'average just below plus' => [0.199, 'average'],

    // below: [0, .150)
    'below at zero'        => [0.000, 'below'],
    'below just under avg' => [0.149, 'below'],

    // unknown: null
    'unknown when null'    => [null, 'unknown'],
]);

// -----------------------------------------------------------------------------
// Livewire (de)hydration
// -----------------------------------------------------------------------------

it('implements Livewire\\Wireable', function () {
    $p = new BatterProfile(mlbId: 1, name: 'x', bats: 'R');

    expect($p)->toBeInstanceOf(Wireable::class);
});

it('toLivewire returns every field as an array', function () {
    $p = new BatterProfile(
        mlbId:      592450,
        name:       'Aaron Judge',
        bats:       'R',
        slg:        0.606,
        iso:        0.284,
        lineupSpot: 3,
        powerTier:  'elite',
    );

    expect($p->toLivewire())->toBe([
        'mlbId'      => 592450,
        'name'       => 'Aaron Judge',
        'bats'       => 'R',
        'slg'        => 0.606,
        'iso'        => 0.284,
        'lineupSpot' => 3,
        'powerTier'  => 'elite',
    ]);
});

it('round-trips every field through toLivewire / fromLivewire', function () {
    $orig = new BatterProfile(
        mlbId:      545361,
        name:       'Mike Trout',
        bats:       'R',
        slg:        0.522,
        iso:        0.239,
        lineupSpot: 2,
        powerTier:  'plus',
    );

    $rehydrated = BatterProfile::fromLivewire($orig->toLivewire());

    expect($rehydrated)->toBeInstanceOf(BatterProfile::class)
        ->and($rehydrated->mlbId)->toBe($orig->mlbId)
        ->and($rehydrated->name)->toBe($orig->name)
        ->and($rehydrated->bats)->toBe($orig->bats)
        ->and($rehydrated->slg)->toBe($orig->slg)
        ->and($rehydrated->iso)->toBe($orig->iso)
        ->and($rehydrated->lineupSpot)->toBe($orig->lineupSpot)
        ->and($rehydrated->powerTier)->toBe($orig->powerTier);
});

it('round-trips null slg / iso / lineupSpot through the wire', function () {
    $orig = new BatterProfile(
        mlbId: 999,
        name:  'Late Callup',
        bats:  'S',
    );

    $rehydrated = BatterProfile::fromLivewire($orig->toLivewire());

    expect($rehydrated->slg)->toBeNull()
        ->and($rehydrated->iso)->toBeNull()
        ->and($rehydrated->lineupSpot)->toBeNull()
        ->and($rehydrated->powerTier)->toBe('unknown');
});

it('round-trips each powerTier string through the wire', function (string $tier) {
    $orig = new BatterProfile(
        mlbId:     1,
        name:      'x',
        bats:      'R',
        powerTier: $tier,
    );

    expect(BatterProfile::fromLivewire($orig->toLivewire())->powerTier)
        ->toBe($tier);
})->with(['elite', 'plus', 'average', 'below', 'unknown']);

it('rebuilds safely from a truncated snapshot', function () {
    // Simulate a partial payload — every optional key missing.
    $rehydrated = BatterProfile::fromLivewire([]);

    expect($rehydrated)->toBeInstanceOf(BatterProfile::class)
        ->and($rehydrated->mlbId)->toBe(0)
        ->and($rehydrated->name)->toBe('')
        ->and($rehydrated->bats)->toBe('')
        ->and($rehydrated->slg)->toBeNull()
        ->and($rehydrated->iso)->toBeNull()
        ->and($rehydrated->lineupSpot)->toBeNull()
        ->and($rehydrated->powerTier)->toBe('unknown');
});

it('rebuilds safely from a non-array payload', function () {
    $rehydrated = BatterProfile::fromLivewire('garbage');

    expect($rehydrated)->toBeInstanceOf(BatterProfile::class)
        ->and($rehydrated->mlbId)->toBe(0);
});
