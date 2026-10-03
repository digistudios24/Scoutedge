<?php

declare(strict_types=1);

namespace App\Services\Odds;

use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * OddsApiClient — low-level wrapper around The Odds API free-tier endpoints.
 *
 * =============================================================================
 * BUDGET DISCIPLINE
 * =============================================================================
 * The free tier gives us 500 credits per month. After that, every call returns
 * 429. CORRECTED CREDIT MATH (as of 2026-10-03, after a full-budget burn):
 *
 *   · /v4/sports                                        1 credit (one-off)
 *   · /v4/sports/<key>/events                           1 credit per sport refresh
 *   · /v4/sports/<key>/events/<id>/odds (game markets)  1 credit per market × event
 *   · /v4/sports/<key>/events/<id>/odds (player props)  10 credits per market × event
 *
 * Our target markets (`player_anytime_td`, `player_goal_scorer_anytime`,
 * `batter_home_runs`, `player_first_basket_scorer`, `player_points`) are ALL
 * player props = 10 credits/fetch. A single full-slate warm across 4 sports
 * with ~50 events total costs ~500 credits — the entire monthly budget in
 * one run.
 *
 * Scheduler runs WEEKLY (not daily) on Saturdays. Budget plan: ~200
 * credits/month of scheduled warms, ~300 credits/month headroom for manual
 * owner refreshes. The hard circuit breaker in `isConfigured()` still trips
 * when `creditsRemaining()` drops below `odds_api.min_credits_warn` — but
 * one bad batch can still race the breaker (headers only arrive AFTER the
 * response), so the real safety net is the weekly cadence.
 *
 * =============================================================================
 * CACHING
 * =============================================================================
 *   Events (1h): slate shifts a couple of times a day; 1h is fine, and because
 *                every /odds call carries event_id, a stale event list only
 *                hurts us at the margins (we miss a late-added game).
 *   Odds  (6h): books move but the slow-moving prop markets we care about
 *                (anytime HR / anytime TD / anytime goal / first basket) don't
 *                shift minute-to-minute for most players. 6h × 4 sports × ~5
 *                events = ~80 cache slots at peak, well under driver limits.
 *
 * =============================================================================
 * FAIL-SOFT CONTRACT
 * =============================================================================
 *   · Missing API key                 → every method returns null/[]
 *   · HTTP error / timeout            → logged, returns null/[]
 *   · 429 (hit the free-tier wall)    → credits cached at 0, isConfigured false
 *   · 404 (market not on free tier)   → one warning per request, returns []
 *   · Malformed JSON                  → logged, returns []
 *
 * Never throws. Never logs the raw API key.
 */
class OddsApiClient
{
    /** HTTP timeout per API call, seconds. The free tier is slow sometimes. */
    private const TIMEOUT_SECONDS = 10;

    /** Events TTL — 1 hour. The slate for a given date doesn't move much. */
    private const EVENTS_TTL_SECONDS = 3600;

    /** Odds TTL — 6 hours. Covers morning warm → evening slate render. */
    private const ODDS_TTL_SECONDS = 21_600;

    /**
     * Credits-remaining cache TTL. Short so a day-long outage doesn't lock us
     * out forever if headers go missing; long enough that per-call reads of
     * the circuit-breaker value don't thrash.
     */
    private const CREDITS_TTL_SECONDS = 7200;

    /**
     * Hard circuit breaker. Once the API tells us we're under this many
     * credits remaining, every subsequent `isConfigured()` returns false
     * (and so the resolver stops making calls) — well before 429 at 0.
     * See spec §Credit budget.
     */
    private const CIRCUIT_BREAKER_CREDITS = 20;

    /**
     * Per-request warnings, so the "unavailable market" log line fires exactly
     * once per market even when a slate walks 10 events. Reset implicitly: new
     * HTTP request = new container = new instance.
     *
     * @var array<string, bool>
     */
    private array $warnedMarkets = [];

    /**
     * True when the service can safely issue a billable call.
     *
     * Guards:
     *   1. config flag (`scoutedge.odds_api.enabled`) must be true
     *   2. API key must be present (never logged)
     *   3. credits remaining (if known) must be >= CIRCUIT_BREAKER_CREDITS
     *
     * A missing credits-remaining cache (first boot, cache cleared) is treated
     * as "assume we have budget" — the next real response will populate it,
     * and if the real number is low the breaker trips on the following call.
     */
    public function isConfigured(): bool
    {
        if (! (bool) config('scoutedge.odds_api.enabled', true)) {
            return false;
        }
        if ($this->apiKey() === null) {
            return false;
        }
        $remaining = $this->creditsRemaining();
        if ($remaining !== null && $remaining < self::CIRCUIT_BREAKER_CREDITS) {
            return false;
        }
        return true;
    }

    /**
     * List upcoming events for a sport. Returned shape per entry:
     *
     *   ['event_id' => string, 'home_team' => string, 'away_team' => string,
     *    'commence_time' => string]
     *
     * Returns [] on upstream failure or an unknown sport key. Cached 1h.
     */
    public function fetchEventsForSport(string $sportKey): array
    {
        $sport = strtolower(trim($sportKey));
        if ($sport === '' || ! $this->isConfigured()) {
            return [];
        }

        $cacheKey = CacheSchema::key('odds.events', $sport, $this->todayKey());
        /** @var array<int, array<string, string>>|null $cached */
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $url = $this->baseUrl().'/sports/'.$sport.'/events';
        $response = $this->get($url, [
            'apiKey'  => $this->apiKey(),
            'regions' => $this->regions(),
        ]);

        if ($response === null) {
            return [];
        }

        if ($response->status() === 404) {
            $this->warnOnce('events.'.$sport, "OddsApi: sport {$sport} not available on current plan");
            Cache::put($cacheKey, [], self::EVENTS_TTL_SECONDS);
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return [];
        }

        $events = [];
        foreach ($payload as $row) {
            if (! is_array($row)) continue;
            $id = $row['id'] ?? null;
            if (! is_string($id) || $id === '') continue;
            $events[] = [
                'event_id'      => $id,
                'home_team'     => (string) ($row['home_team'] ?? ''),
                'away_team'     => (string) ($row['away_team'] ?? ''),
                'commence_time' => (string) ($row['commence_time'] ?? ''),
            ];
        }

        Cache::put($cacheKey, $events, self::EVENTS_TTL_SECONDS);
        return $events;
    }

    /**
     * Fetch all book prices for one market on one event. Returned shape:
     *
     *   ['bookmaker' => string, 'player_name' => string, 'american_odds' => int]
     *
     * Returns [] when the market isn't carried for that event, the sport isn't
     * on the free tier, or the upstream errors. Cached 6h per (sport, event,
     * market) tuple.
     */
    public function fetchOddsForEvent(string $sportKey, string $eventId, string $market): array
    {
        $sport  = strtolower(trim($sportKey));
        $event  = trim($eventId);
        $mkt    = trim($market);

        if ($sport === '' || $event === '' || $mkt === '' || ! $this->isConfigured()) {
            return [];
        }

        $cacheKey = CacheSchema::key('odds.odds', $sport, $event, $mkt);
        /** @var array<int, array<string, mixed>>|null $cached */
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $url = $this->baseUrl().'/sports/'.$sport.'/events/'.$event.'/odds';
        $response = $this->get($url, [
            'apiKey'     => $this->apiKey(),
            'regions'    => $this->regions(),
            'markets'    => $mkt,
            'oddsFormat' => 'american',
        ]);

        if ($response === null) {
            return [];
        }

        if ($response->status() === 404) {
            $this->warnOnce('market.'.$sport.'.'.$mkt, "OddsApi: market {$mkt} not on free tier for {$sport}");
            Cache::put($cacheKey, [], self::ODDS_TTL_SECONDS);
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            return [];
        }

        $books = is_array($payload['bookmakers'] ?? null) ? $payload['bookmakers'] : [];

        if ($books === []) {
            // Market key accepted but no US book is pricing it — same signal
            // as a 404 to the resolver.
            $this->warnOnce('empty.'.$sport.'.'.$mkt, "OddsApi: no US books carry {$mkt} for sport {$sport} right now");
            Cache::put($cacheKey, [], self::ODDS_TTL_SECONDS);
            return [];
        }

        $rows = $this->flattenBookmakerMarket($books, $mkt);
        Cache::put($cacheKey, $rows, self::ODDS_TTL_SECONDS);
        return $rows;
    }

    /**
     * Read the x-requests-remaining count the last successful response wrote
     * into cache. Null when we've never seen a response (fresh boot, no calls
     * yet) — isConfigured treats that as "assume budget" to avoid locking the
     * service out before we've even heard from the API.
     */
    public function creditsRemaining(): ?int
    {
        $v = Cache::get($this->creditsCacheKey());
        return is_int($v) ? $v : null;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * One HTTP call. Caches the credit headers for the circuit breaker on
     * every response (even failures), logs the budget line, swallows throws.
     *
     * @param  array<string, mixed>  $query
     */
    private function get(string $url, array $query): ?Response
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get($url, $query);
        } catch (Throwable $e) {
            Log::warning('OddsApiClient: HTTP exception', [
                'url'   => $this->redact($url),
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        $this->rememberCredits($response);

        if ($response->status() === 429) {
            // We've hit the ceiling. Force the circuit breaker closed by
            // caching 0 so isConfigured() returns false next call.
            Cache::put($this->creditsCacheKey(), 0, self::CREDITS_TTL_SECONDS);
            Log::warning('OddsApiClient: 429 — monthly budget exhausted; service disabled until next cycle');
        }

        return $response;
    }

    /**
     * Persist the x-requests-remaining header and emit an info log so Daniel
     * can grep `storage/logs/laravel.log` for "OddsApi credits" and see the
     * burn in real time. Also fires a warning when the number drops under
     * the min-credits-warn threshold (default 50).
     */
    private function rememberCredits(Response $response): void
    {
        $remainingHeader = $response->header('x-requests-remaining');
        $lastHeader      = $response->header('x-requests-last');

        if (! is_numeric($remainingHeader)) {
            return;
        }
        $remaining = (int) $remainingHeader;
        $last      = is_numeric($lastHeader) ? (int) $lastHeader : 0;

        Cache::put($this->creditsCacheKey(), $remaining, self::CREDITS_TTL_SECONDS);

        Log::info('OddsApi credits', [
            'remaining'  => $remaining,
            'last_call'  => $last,
        ]);

        $warnAt = (int) config('scoutedge.odds_api.min_credits_warn', 50);
        if ($remaining < $warnAt) {
            Log::warning('OddsApi credits low — approaching free-tier cap', [
                'remaining' => $remaining,
                'threshold' => $warnAt,
            ]);
        }
    }

    /**
     * Reduce the bookmakers blob into one flat list of
     * {bookmaker, player_name, american_odds} rows.
     *
     * The Odds API payload shape:
     *   bookmakers: [
     *     { key, title, markets: [
     *         { key, outcomes: [{ name|description, price, point? }, ...] }
     *     ]}
     *   ]
     *
     * We take `description` first (prop markets put the player there, with
     * `name` being "Yes"/"No" or "Over"/"Under"); fall back to `name` for
     * player-named markets like first-basket-scorer where the outcome name
     * itself IS the player's name.
     *
     * @param  array<int, array<string, mixed>>  $books
     * @return array<int, array{bookmaker: string, player_name: string, american_odds: int}>
     */
    private function flattenBookmakerMarket(array $books, string $market): array
    {
        $out = [];
        foreach ($books as $book) {
            if (! is_array($book)) continue;
            $title = (string) ($book['title'] ?? $book['key'] ?? '');
            if ($title === '') continue;

            $markets = is_array($book['markets'] ?? null) ? $book['markets'] : [];
            foreach ($markets as $m) {
                if (! is_array($m)) continue;
                if ((string) ($m['key'] ?? '') !== $market) continue;

                $outcomes = is_array($m['outcomes'] ?? null) ? $m['outcomes'] : [];
                foreach ($outcomes as $o) {
                    if (! is_array($o)) continue;

                    $player = (string) ($o['description'] ?? '');
                    $yesNo  = (string) ($o['name'] ?? '');
                    // First-basket / goal-scorer-anytime: player sits on `name`.
                    if ($player === '' && $yesNo !== '' && ! in_array(strtolower($yesNo), ['yes','no','over','under'], true)) {
                        $player = $yesNo;
                    }
                    if ($player === '') continue;

                    // Over/Under markets (points proxy): only keep the Over
                    // side — that's what carries edge over the model line.
                    if (strtolower($yesNo) === 'under') continue;

                    $price = $o['price'] ?? null;
                    if (! is_numeric($price)) continue;
                    $odds = (int) $price;
                    if ($odds === 0) continue;

                    $out[] = [
                        'bookmaker'     => $title,
                        'player_name'   => $player,
                        'american_odds' => $odds,
                    ];
                }
            }
        }
        return $out;
    }

    private function warnOnce(string $tag, string $message): void
    {
        if (isset($this->warnedMarkets[$tag])) {
            return;
        }
        $this->warnedMarkets[$tag] = true;
        Log::warning($message);
    }

    private function creditsCacheKey(): string
    {
        return CacheSchema::key('odds.credits.remaining');
    }

    private function apiKey(): ?string
    {
        $k = config('scoutedge.odds_api.api_key');
        return is_string($k) && $k !== '' ? $k : null;
    }

    private function baseUrl(): string
    {
        $u = (string) config('scoutedge.odds_api.base_url', 'https://api.the-odds-api.com/v4');
        return rtrim($u, '/');
    }

    private function regions(): string
    {
        $r = (string) config('scoutedge.odds_api.regions', 'us');
        return $r !== '' ? $r : 'us';
    }

    private function todayKey(): string
    {
        return CarbonImmutable::now((string) config('scoutedge.timezone', 'America/New_York'))
            ->toDateString();
    }

    /**
     * Scrub the apiKey= query param out of any URL before it hits the log.
     * The method stays private so there's exactly one choke point for
     * "never log the raw API key".
     */
    private function redact(string $url): string
    {
        return (string) preg_replace('/(apiKey=)[^&]*/i', '$1REDACTED', $url);
    }
}
