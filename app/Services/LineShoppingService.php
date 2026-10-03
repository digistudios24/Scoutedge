<?php

namespace App\Services;

use App\Enums\Sport;
use App\Services\Odds\BestPriceResolver;

/**
 * LineShoppingService — quick-links helper for cross-book odds comparison.
 *
 * Design notes (bounded scope):
 *   - We do NOT hit any paid odds API. The value is 80% delivered by giving
 *     the user one click to the four books/aggregators that matter most.
 *   - Deep-link search URLs are used ONLY for aggregators that support them
 *     via a stable query param (VegasInsider). The three US sportsbooks
 *     land the user on their sport lobby — none of them expose a reliable
 *     public player-search deep-link.
 *   - Book pick (4 of 7): DraftKings + FanDuel dominate US handle; BetMGM
 *     rounds out the "big three" so the user gets three real sportsbook
 *     lines to compare; VegasInsider adds an aggregator + player search so
 *     the pill row does something even when the sportsbooks don't.
 *   - This service returns pure data. Rendering (new-tab attrs, styling)
 *     lives in the Blade view. Consumers are expected to `target="_blank"
 *     rel="noopener noreferrer"` per the FlagLog view spec.
 */
class LineShoppingService
{
    public function __construct(private readonly ?BestPriceResolver $resolver = null)
    {
    }

    /**
     * Sport-slug map per book. Keys are Sport enum values (MLB/NBA/NFL).
     *
     * BetMGM slug includes the sport-id suffix its lobby URLs use in the
     * en-US locale. If MGM restructures its URLs the user still lands on
     * the sport landing thanks to their catch-all rewrite.
     */
    private const SLUGS = [
        'draftkings' => [
            'MLB' => 'baseball/mlb',
            'NBA' => 'basketball/nba',
            'NFL' => 'football/nfl',
        ],
        'fanduel' => [
            'MLB' => 'mlb',
            'NBA' => 'nba',
            'NFL' => 'nfl',
        ],
        'betmgm' => [
            'MLB' => 'baseball-23',
            'NBA' => 'basketball-7',
            'NFL' => 'football-11',
        ],
        'vegasinsider' => [
            'MLB' => 'mlb',
            'NBA' => 'nba',
            'NFL' => 'nfl',
        ],
    ];

    /**
     * Return the ordered list of quick-link entries for a given sport/player.
     *
     * @param  string  $sport       MLB | NBA | NFL (case-insensitive; unknown
     *                              values fall back to MLB slugs to keep the
     *                              row functional rather than empty).
     * @param  string  $playerName  Optional. When blank, aggregators drop back
     *                              to their sport landing page.
     * @param  string  $team        Currently unused for URL construction —
     *                              accepted so the signature is future-proof
     *                              for books that add team-scoped search.
     * @return array<int, array{book: string, url: string, label: string}>
     */
    public function linksFor(string $sport, string $playerName, string $team): array
    {
        $sportKey = $this->normalizeSport($sport);
        $player   = trim($playerName);
        $hasPlayer = $player !== '';

        return [
            [
                'book'  => 'DraftKings',
                'label' => 'DK',
                'url'   => sprintf(
                    'https://sportsbook.draftkings.com/leagues/%s',
                    self::SLUGS['draftkings'][$sportKey]
                ),
            ],
            [
                'book'  => 'FanDuel',
                'label' => 'FD',
                'url'   => sprintf(
                    'https://sportsbook.fanduel.com/navigation/%s',
                    self::SLUGS['fanduel'][$sportKey]
                ),
            ],
            [
                'book'  => 'BetMGM',
                'label' => 'BetMGM',
                'url'   => sprintf(
                    'https://sports.betmgm.com/en/sports/%s',
                    self::SLUGS['betmgm'][$sportKey]
                ),
            ],
            [
                'book'  => 'VegasInsider',
                'label' => 'VI',
                'url'   => $hasPlayer
                    ? sprintf(
                        'https://www.vegasinsider.com/search/?q=%s',
                        rawurlencode($player)
                    )
                    : sprintf(
                        'https://www.vegasinsider.com/%s/odds/props/',
                        self::SLUGS['vegasinsider'][$sportKey]
                    ),
            ],
        ];
    }

    /**
     * Best current book price for one player's market, or null when no
     * live-odds feed is wired up.
     *
     * This method is the single hook EdgeComputationService / /edges query
     * for a price. Today it returns null for every call — we don't carry a
     * paid odds API and the four quick-link endpoints linksFor() returns
     * are deep-links, not price feeds. When an odds integration lands,
     * this method is where the lookup goes; nothing in EdgeComputationService
     * or EdgeBoard has to change.
     *
     * Contract on success:
     *   [
     *     'book'          => 'DraftKings' | 'FanDuel' | 'BetMGM' | …,
     *     'american_odds' => int (positive for underdogs, negative for favs),
     *   ]
     *
     * @param  string  $sport      MLB | NBA | NFL | NHL (case-insensitive).
     * @param  string  $market     Human market label, e.g. "Anytime HR".
     * @param  string  $playerName Player's display name.
     * @param  string  $team       Team code, used by sources that scope by team.
     * @return array{book: string, american_odds: int}|null
     */
    public function bestPriceFor(string $sport, string $market, string $playerName, string $team): ?array
    {
        unset($team); // forward-compat; current provider doesn't scope by team.

        $resolver = $this->resolver;
        if ($resolver === null || ! $resolver->isConfigured()) {
            // Missing key / tripped circuit breaker / feature off → "no line"
            // path (same visible behaviour as before the integration landed).
            return null;
        }

        $sportKey = strtoupper(trim($sport));
        $name = trim($playerName);
        if ($name === '') {
            return null;
        }

        return $resolver->resolve($sportKey, $name, $market);
    }

    private function normalizeSport(string $sport): string
    {
        $upper = strtoupper(trim($sport));

        return in_array($upper, Sport::values(), true) ? $upper : 'MLB';
    }
}
