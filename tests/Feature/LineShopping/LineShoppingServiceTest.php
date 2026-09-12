<?php

/**
 * LineShoppingService — quick-links helper spec.
 *
 * Covers the promises the FlagLog view relies on:
 *   · shape of each entry (book, url, label)
 *   · non-empty result for valid sport + player
 *   · sport-specific slugs for MLB / NBA / NFL
 *   · aggregator URL carries the URL-encoded player name
 *   · empty player degrades gracefully to sport landing pages
 */

use App\Services\LineShoppingService;

function lsSvc(): LineShoppingService
{
    return app(LineShoppingService::class);
}

it('returns a non-empty ordered list of quick links for a valid MLB player', function () {
    $links = lsSvc()->linksFor('MLB', 'Aaron Judge', 'NYY');

    expect($links)
        ->toBeArray()
        ->not->toBeEmpty()
        ->and(count($links))->toBeGreaterThanOrEqual(4);
});

it('gives every entry the required book, url and label keys', function () {
    $links = lsSvc()->linksFor('MLB', 'Aaron Judge', 'NYY');

    foreach ($links as $link) {
        expect($link)
            ->toHaveKeys(['book', 'url', 'label'])
            ->and($link['book'])->toBeString()->not->toBe('')
            ->and($link['label'])->toBeString()->not->toBe('')
            ->and($link['url'])->toStartWith('https://');
    }
});

it('URL-encodes the player name in the aggregator search link', function () {
    $links = lsSvc()->linksFor('MLB', "D'Andre O Neal Jr.", 'HOU');

    // Find the aggregator entry — it's the one whose URL carries ?q=…
    $searchable = array_values(array_filter(
        $links,
        fn (array $l) => str_contains($l['url'], '?q=')
    ));

    expect($searchable)->not->toBeEmpty('expected at least one search-based link');

    $url = $searchable[0]['url'];

    // rawurlencode() encodes apostrophe as %27, space as %20, period as .
    expect($url)
        ->toContain('D%27Andre%20O%20Neal%20Jr.')
        ->and($url)->not->toContain(' ')   // no raw spaces
        ->and($url)->not->toContain("'");  // no raw apostrophe
});

it('emits sport-specific URLs for MLB, NBA and NFL', function () {
    $mlb = lsSvc()->linksFor('MLB', 'Aaron Judge', 'NYY');
    $nba = lsSvc()->linksFor('NBA', 'Nikola Jokic', 'DEN');
    $nfl = lsSvc()->linksFor('NFL', 'Patrick Mahomes', 'KC');

    // DraftKings entry (index 0) — verify the sport slug is right.
    expect($mlb[0]['url'])->toContain('baseball/mlb');
    expect($nba[0]['url'])->toContain('basketball/nba');
    expect($nfl[0]['url'])->toContain('football/nfl');

    // FanDuel entry (index 1) — sport slug appears in path.
    expect($mlb[1]['url'])->toContain('/mlb');
    expect($nba[1]['url'])->toContain('/nba');
    expect($nfl[1]['url'])->toContain('/nfl');

    // BetMGM entry (index 2) — sport-id slug.
    expect($mlb[2]['url'])->toContain('baseball');
    expect($nba[2]['url'])->toContain('basketball');
    expect($nfl[2]['url'])->toContain('football');
});

it('is case-insensitive on the sport input', function () {
    $lower = lsSvc()->linksFor('nba', 'Nikola Jokic', 'DEN');
    $upper = lsSvc()->linksFor('NBA', 'Nikola Jokic', 'DEN');

    expect($lower)->toEqual($upper);
});

it('falls back to sport landing pages when the player name is empty', function () {
    $links = lsSvc()->linksFor('MLB', '', '');

    expect($links)->not->toBeEmpty();

    // No entry should carry a search query when we have no player to search.
    foreach ($links as $link) {
        expect($link['url'])->not->toContain('?q=');
    }

    // The aggregator degrades to its sport props landing.
    $last = end($links);
    expect($last['url'])->toContain('/mlb/');
});

it('treats a whitespace-only player name as empty', function () {
    $links = lsSvc()->linksFor('MLB', "   \t  ", 'NYY');

    foreach ($links as $link) {
        expect($link['url'])->not->toContain('?q=');
    }
});

it('generates the expected shape for the Aaron Judge / NYY / MLB example', function () {
    $links = lsSvc()->linksFor('MLB', 'Aaron Judge', 'NYY');

    // Ordering is a contract with the view (pill row reads left→right).
    expect(array_column($links, 'label'))->toEqual(['DK', 'FD', 'BetMGM', 'VI']);

    // The one entry that supports player search must carry the encoded name.
    $vi = $links[3];
    expect($vi['book'])->toBe('VegasInsider');
    expect($vi['url'])->toContain('Aaron%20Judge');
});
