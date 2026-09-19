<?php

use App\Support\MlbAssets;

it('builds a headshot URL for a valid mlb id', function () {
    $url = MlbAssets::headshot(592450); // Aaron Judge
    expect($url)
        ->toBeString()
        ->toContain('/people/592450/headshot')
        ->toStartWith('https://img.mlbstatic.com/');
});

it('returns null for a null or non-positive mlb id', function () {
    expect(MlbAssets::headshot(null))->toBeNull();
    expect(MlbAssets::headshot(0))->toBeNull();
    expect(MlbAssets::headshot(-5))->toBeNull();
});

it('builds a team-logo URL for a known abbreviation', function () {
    $url = MlbAssets::teamLogo('NYY');
    expect($url)
        ->toBeString()
        ->toContain('/team-logos/147.svg')
        ->toStartWith('https://www.mlbstatic.com/');
});

it('is case-insensitive on team codes', function () {
    expect(MlbAssets::teamLogo('nyy'))->toContain('/team-logos/147.svg');
    expect(MlbAssets::teamLogo('NyY'))->toContain('/team-logos/147.svg');
});

it('returns null for an unknown team code', function () {
    expect(MlbAssets::teamLogo('XYZ'))->toBeNull();
    expect(MlbAssets::teamLogo(''))->toBeNull();
    expect(MlbAssets::teamLogo(null))->toBeNull();
});

it('resolves numeric team ids for known codes', function () {
    expect(MlbAssets::teamId('LAD'))->toBe(119);
    expect(MlbAssets::teamId('NYM'))->toBe(121);
    expect(MlbAssets::teamId('BOS'))->toBe(111);
    expect(MlbAssets::teamId('???'))->toBeNull();
});

it('extracts initials from a full name for the fallback avatar', function () {
    expect(MlbAssets::initials('Aaron Judge'))->toBe('AJ');
    expect(MlbAssets::initials('Shohei Ohtani'))->toBe('SO');
    expect(MlbAssets::initials('Cher'))->toBe('C');
    expect(MlbAssets::initials(null))->toBe('?');
    expect(MlbAssets::initials(''))->toBe('?');
    expect(MlbAssets::initials('   '))->toBe('?');
});
