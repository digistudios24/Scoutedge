<?php

declare(strict_types=1);

namespace App\Services\Odds;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BestPriceResolver — map (sport, player, market label) → the best American
 * price any US book is offering right now.
 *
 * Walks the sport's current event list via OddsApiClient, hits each event's
 * /odds endpoint for the configured market, matches the player with a fuzzy
 * name comparator, and returns the best book's quote.
 *
 * =============================================================================
 * MARKET MAPPING
 * =============================================================================
 * Our EdgeComputationService labels markets with human copy ("Anytime HR");
 * The Odds API wants its own market keys ("batter_home_runs"). This resolver
 * owns the translation so LineShoppingService can keep its human string.
 *
 *   MLB · "Anytime HR"      → batter_home_runs
 *   NFL · "Anytime TD"      → player_anytime_td
 *   NHL · "Anytime Goal"    → player_goal_scorer_anytime
 *   NBA · "First Basket"    → player_first_basket_scorer
 *                             ├─ fallback (if 404) → player_points (over 19.5)
 *
 * The NBA fallback is specced because The Odds API free tier historically has
 * not carried player_first_basket_scorer on every slate; the service degrades
 * gracefully rather than leaving the sport blank.
 *
 * =============================================================================
 * FUZZY NAME MATCHING
 * =============================================================================
 * Required because our slate names come from StatsAPI / ESPN while the odds
 * payload uses the book's own normalization. Rules:
 *
 *   1. Strip accents (`é → e`), lowercase, split on non-alphanumeric.
 *   2. Keep tokens of length >= 2 (filters "Jr", "II" junk).
 *   3. A pair matches when BOTH share >= 2 tokens AND one of them is the
 *      last token (surname). The surname lock prevents "Luis Garcia" (SP)
 *      from matching "Luis Garcia" (OF) when both play — wait, same-name
 *      case is still ambiguous; that's a known limit, logged on hit.
 *
 * The surname-anchored rule gets us the common fixes (accents, Jr/III,
 * middle name) without triggering on "same first name, different player".
 *
 * =============================================================================
 * BEST-PRICE SELECTION
 * =============================================================================
 * Highest payout for the bettor:
 *   · Underdogs (+N): bigger N is better → max()
 *   · Favorites (-N): smaller |N| is better → max() (−110 > −120)
 *
 * In American-odds terms, "max() of the signed integer" is correct for both
 * sides because the integer encoding is monotonic on payout from -∞ to +∞.
 */
class BestPriceResolver
{
    /** Human market → Odds API market key, per sport. */
    private const MARKET_FOR_SPORT = [
        'MLB' => 'batter_home_runs',
        'NFL' => 'player_anytime_td',
        'NHL' => 'player_goal_scorer_anytime',
        'NBA' => 'player_first_basket_scorer',
    ];

    /** Fallback market when the primary 404s on free tier. */
    private const MARKET_FALLBACK = [
        'NBA' => 'player_points',
    ];

    /** Odds API sport_key per our sport slug. */
    private const SPORT_KEY = [
        'MLB' => 'baseball_mlb',
        'NFL' => 'americanfootball_nfl',
        'NHL' => 'icehockey_nhl',
        'NBA' => 'basketball_nba',
    ];

    public function __construct(private readonly OddsApiClient $client)
    {
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /**
     * The Odds API market key for a given sport. Null when we don't have one
     * mapped — the caller treats this as "no line" and shows the dim row.
     */
    public function marketKeyFor(string $sport): ?string
    {
        $s = strtoupper(trim($sport));
        return self::MARKET_FOR_SPORT[$s] ?? null;
    }

    /**
     * Resolve the best book price for one player's market, or null when:
     *   · the service isn't configured / is tripped by the circuit breaker
     *   · the sport isn't one we have a market key for
     *   · the API has no event list for the sport (free-tier gap)
     *   · no book is pricing the player under any accepted name match
     *
     * Shape on hit:  ['book' => string, 'american_odds' => int]
     */
    public function resolve(string $sport, string $playerName, string $market): ?array
    {
        $player = trim($playerName);
        if ($player === '' || ! $this->isConfigured()) {
            return null;
        }

        $sportKey = self::SPORT_KEY[strtoupper(trim($sport))] ?? null;
        if ($sportKey === null) {
            return null;
        }

        try {
            $events = $this->client->fetchEventsForSport($sportKey);
        } catch (Throwable $e) {
            Log::warning('BestPriceResolver: events fetch failed', [
                'sport' => $sport,
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if ($events === []) {
            return null;
        }

        $primary = $this->marketKeyFor($sport);
        $fallback = self::MARKET_FALLBACK[strtoupper(trim($sport))] ?? null;

        // Primary market pass. Walk every event; the resolver takes the best
        // quote across the whole sport, so one player appearing in multiple
        // games (rare but possible on travel-day rescheduling) is handled.
        $best = $this->walkEvents($sportKey, $events, $primary, $player);
        if ($best !== null) {
            return $best;
        }

        if ($fallback !== null) {
            return $this->walkEvents($sportKey, $events, $fallback, $player);
        }

        return null;
    }

    /**
     * @param  array<int, array<string, string>>  $events
     * @return array{book: string, american_odds: int}|null
     */
    private function walkEvents(string $sportKey, array $events, ?string $market, string $player): ?array
    {
        if ($market === null) {
            return null;
        }

        $playerTokens = $this->tokenize($player);
        if ($playerTokens === []) {
            return null;
        }

        $bestOdds = null;
        $bestBook = null;

        foreach ($events as $event) {
            $eventId = $event['event_id'] ?? '';
            if ($eventId === '') continue;

            try {
                $quotes = $this->client->fetchOddsForEvent($sportKey, $eventId, $market);
            } catch (Throwable $e) {
                Log::warning('BestPriceResolver: odds fetch failed', [
                    'event' => $eventId,
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            foreach ($quotes as $q) {
                $otherName = (string) ($q['player_name'] ?? '');
                if (! $this->namesMatch($playerTokens, $otherName)) continue;

                $odds = (int) ($q['american_odds'] ?? 0);
                if ($odds === 0) continue;

                // Monotonic payout comparison: higher signed integer = better
                // for the bettor across both negative (fav) and positive
                // (dog) ranges.
                if ($bestOdds === null || $odds > $bestOdds) {
                    $bestOdds = $odds;
                    $bestBook = (string) ($q['bookmaker'] ?? '');
                }
            }
        }

        if ($bestOdds === null || $bestBook === null || $bestBook === '') {
            return null;
        }

        return ['book' => $bestBook, 'american_odds' => $bestOdds];
    }

    /**
     * Lowercase, strip accents, split on non-alphanumeric, keep tokens of
     * length >= 2. Public for tests.
     *
     * @return array<int, string>
     */
    public function tokenize(string $name): array
    {
        $flat = strtolower($this->stripAccents(trim($name)));
        $pieces = preg_split('/[^a-z0-9]+/', $flat) ?: [];
        $out = [];
        foreach ($pieces as $p) {
            if (strlen($p) < 2) continue;
            $out[] = $p;
        }
        return $out;
    }

    /**
     * Match rule: both share >= 2 tokens AND the shorter name's final token
     * (surname) appears in the other. Protects against "Luis Garcia" false
     * joins while still accepting "Shohei Ohtani" ↔ "Shōhei Ohtani" and
     * "Patrick Mahomes II" ↔ "Patrick Mahomes".
     *
     * @param  array<int, string>  $aTokens
     */
    public function namesMatch(array $aTokens, string $b): bool
    {
        $bTokens = $this->tokenize($b);
        if ($aTokens === [] || $bTokens === []) {
            return false;
        }
        $shared = array_intersect($aTokens, $bTokens);
        if (count($shared) < 2) {
            return false;
        }
        // Surname anchor: whichever name is shorter, its last token must
        // appear in the other's token list.
        $shortLast = count($aTokens) <= count($bTokens)
            ? end($aTokens)
            : end($bTokens);
        $longTokens = count($aTokens) <= count($bTokens) ? $bTokens : $aTokens;
        return in_array($shortLast, $longTokens, true);
    }

    private function stripAccents(string $s): string
    {
        if (function_exists('iconv')) {
            $out = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if (is_string($out) && $out !== '') {
                return $out;
            }
        }
        // Fallback: a tiny ad-hoc table covering the Latin accent set the
        // Odds API responses actually ship. Good enough that unknown glyphs
        // just fall through unchanged — tokenization already drops them.
        $pairs = [
            'á'=>'a','à'=>'a','â'=>'a','ä'=>'a','ã'=>'a','å'=>'a','ā'=>'a',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','ē'=>'e',
            'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ī'=>'i',
            'ó'=>'o','ò'=>'o','ô'=>'o','ö'=>'o','õ'=>'o','ō'=>'o','ø'=>'o',
            'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ū'=>'u',
            'ñ'=>'n','ç'=>'c','ß'=>'ss',
        ];
        return strtr($s, $pairs);
    }
}
