<?php

namespace App\Services;

use App\Dtos\NflRecentForm;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NflRecentFormService — pulls a player's last-N-games TD total from ESPN's
 * public NFL athlete gamelog endpoint.
 *
 * Feeds the TdScore's "recent form" modifier: a player with 2+ TDs in the
 * last 3 games gets a bigger score bump than one with none. NFL samples are
 * small (17-game season), so we default to N=3 instead of MLB's 10-game
 * window.
 *
 * Behaviour parallels RecentFormService — the public feed is keyless but
 * not always fast, so every call is:
 *   · Cached per (espnPlayerId, currentWeek) for 1 hour. Fresh enough for
 *     Sunday-morning slates, cheap enough to re-fetch on cache warm-up.
 *   · Wrapped in try/catch. Any timeout, non-2xx, or malformed JSON
 *     collapses to null so the /today slate never breaks because one
 *     player's gamelog failed.
 *
 * TD counting rules (position-agnostic in this service — the caller
 * controls what to feed into the score):
 *   · Skill positions (WR/RB/TE): sum receivingTouchdowns + rushingTouchdowns
 *   · QB: sum rushingTouchdowns only (passing TDs go to the receiver, not
 *     the QB, in anytime-TD betting logic)
 *
 * Because the caller doesn't pass a position here — Agent 3's UI just wants
 * "TDs in the last N" — we sum receiving + rushing offensive TDs (skipping
 * passingTouchdowns) so the metric works for both skill players and QBs
 * (whose rushing TDs are captured, and whose passing TDs are correctly
 * excluded from their own anytime-TD tally).
 */
class NflRecentFormService
{
    /**
     * ESPN's athlete gamelog is on the common/v3 API family — the legacy
     * site.api /athletes/{id}/gamelog route returns 404 for this shape.
     */
    private const GAMELOG_API_BASE = 'https://site.web.api.espn.com/apis/common/v3/sports/football/nfl/athletes';

    /** Per-call HTTP timeout, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** 1 hour — daily picks don't need sub-hour freshness. */
    private const CACHE_TTL_SECONDS = 3600;

    /**
     * Fetch a player's last-N-games offensive-TD count.
     *
     * Returns null on any upstream failure. An empty gamelog (rookie yet to
     * play, injured all season) yields NflRecentForm(0, 0) — a valid
     * "played zero games, scored zero TDs" answer distinct from null. Never
     * throws.
     */
    public function getRecentTds(int $espnPlayerId, int $lastNGames = 3): ?NflRecentForm
    {
        if ($espnPlayerId <= 0 || $lastNGames <= 0) {
            return null;
        }

        $week = $this->currentWeekKey();
        $key  = \App\Support\CacheSchema::key('nfl.recent_form', $espnPlayerId, "week{$week}", "n{$lastNGames}");

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($espnPlayerId, $lastNGames) {
            return $this->fetchRecentTds($espnPlayerId, $lastNGames);
        });
    }

    /**
     * "Current NFL week" as a simple ISO year-week string. Not a real NFL
     * week number (that requires querying ESPN's schedule for the season
     * start), but it changes on the same 7-day cadence so it works as a
     * cache-key rotator — a Sunday slate is naturally on a different week
     * key than the following Sunday's.
     */
    private function currentWeekKey(): string
    {
        return CarbonImmutable::now()->format('o-W');
    }

    /**
     * Hit the gamelog endpoint and aggregate the last N game rows. Returns
     * null on any upstream failure. An empty events list is still a valid
     * answer (NflRecentForm(0, 0)) — we only nullify when the network layer
     * or the JSON shape itself breaks.
     */
    private function fetchRecentTds(int $espnPlayerId, int $lastNGames): ?NflRecentForm
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::GAMELOG_API_BASE."/{$espnPlayerId}/gamelog");
        } catch (Throwable $e) {
            Log::warning('NflRecentFormService: HTTP failed', [
                'espn_id' => $espnPlayerId,
                'n'       => $lastNGames,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            return null;
        }

        $body = $response->json();
        if (! is_array($body)) {
            return null;
        }

        try {
            return $this->parseGamelog($body, $lastNGames);
        } catch (Throwable $e) {
            // ESPN's gamelog shape drifts occasionally (labels vs. names,
            // grouped vs. flat categories). A parse-time surprise nulls the
            // signal rather than crashing the slate.
            Log::warning('NflRecentFormService: parse failed', [
                'espn_id' => $espnPlayerId,
                'n'       => $lastNGames,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Parse ESPN's decoded gamelog JSON into an NflRecentForm.
     *
     * Column layout: the top-level `labels` and `names` arrays describe the
     * per-event `stats` columns. We locate the column indices for both
     * `receivingTouchdowns` and `rushingTouchdowns` and sum them across the
     * most-recent N events. `passingTouchdowns` is intentionally ignored —
     * a QB's own anytime-TD prop is only credited by his rushing scores,
     * and skill positions have no passing-TD column to add anyway.
     *
     * A category / event list missing entirely still yields a valid
     * NflRecentForm(0, 0) — the player exists in ESPN but hasn't played
     * this season yet.
     *
     * @param  array<mixed>  $body
     */
    private function parseGamelog(array $body, int $lastNGames): NflRecentForm
    {
        // Column headers may live at the top level (typical) or shadowed
        // inside seasonTypes[0].categories[0].
        $labels = array_map(
            fn ($n) => strtoupper((string) $n),
            (array) data_get($body, 'labels', []),
        );
        $names = array_map(
            fn ($n) => strtoupper((string) $n),
            (array) data_get($body, 'names', []),
        );
        if ($labels === [] && $names === []) {
            $labels = array_map(
                fn ($n) => strtoupper((string) $n),
                (array) data_get($body, 'seasonTypes.0.categories.0.labels', []),
            );
            $names = array_map(
                fn ($n) => strtoupper((string) $n),
                (array) data_get($body, 'seasonTypes.0.categories.0.names', []),
            );
        }

        // ESPN publishes both a compact `labels` header (short codes like
        // REC-TD, RUSH-TD) and a longform `names` header (camelCase field
        // names like receivingTouchdowns). Accept either universe.
        $recIndex  = $this->findColumnIndex(
            ['REC-TD', 'RECTD', 'RTD'],
            ['RECEIVINGTOUCHDOWNS'],
            $labels,
            $names,
        );
        $rushIndex = $this->findColumnIndex(
            ['RUSH-TD', 'RUSHTD'],
            ['RUSHINGTOUCHDOWNS'],
            $labels,
            $names,
        );

        // Games are grouped by seasonTypes → categories → events. Flatten
        // in encounter order — chronological within each category — and
        // take the last N rows.
        $rows = [];
        foreach ((array) data_get($body, 'seasonTypes', []) as $st) {
            foreach ((array) data_get($st, 'categories', []) as $cat) {
                foreach ((array) data_get($cat, 'events', []) as $ev) {
                    $stats = data_get($ev, 'stats');
                    if (! is_array($stats)) {
                        continue;
                    }
                    $rows[] = $stats;
                }
            }
        }

        // Fallback: some payloads flatten straight to `events`.
        if ($rows === []) {
            foreach ((array) data_get($body, 'events', []) as $ev) {
                $stats = data_get($ev, 'stats');
                if (is_array($stats)) {
                    $rows[] = $stats;
                }
            }
        }

        $tail = array_slice($rows, -$lastNGames);
        $tdTotal = 0;

        foreach ($tail as $stats) {
            if ($recIndex !== null && isset($stats[$recIndex]) && is_numeric($stats[$recIndex])) {
                $tdTotal += (int) round((float) $stats[$recIndex]);
            }
            if ($rushIndex !== null && isset($stats[$rushIndex]) && is_numeric($stats[$rushIndex])) {
                $tdTotal += (int) round((float) $stats[$rushIndex]);
            }
        }

        return new NflRecentForm(
            tdCount:      $tdTotal,
            gamesCounted: count($tail),
        );
    }

    /**
     * Locate a column index by trying short-code aliases against `labels`
     * first (typical production ESPN), then longform aliases against
     * `names`. Returns null when neither header carries the column.
     *
     * @param  array<int, string>  $shortAliases  short-code candidates for `labels`
     * @param  array<int, string>  $longAliases   longform candidates for `names`
     * @param  array<int, string>  $labels
     * @param  array<int, string>  $names
     */
    private function findColumnIndex(array $shortAliases, array $longAliases, array $labels, array $names): ?int
    {
        foreach ($shortAliases as $alias) {
            $hit = array_search(strtoupper($alias), $labels, true);
            if ($hit !== false) {
                return (int) $hit;
            }
            $hit = array_search(strtoupper($alias), $names, true);
            if ($hit !== false) {
                return (int) $hit;
            }
        }
        foreach ($longAliases as $alias) {
            $hit = array_search(strtoupper($alias), $names, true);
            if ($hit !== false) {
                return (int) $hit;
            }
            $hit = array_search(strtoupper($alias), $labels, true);
            if ($hit !== false) {
                return (int) $hit;
            }
        }
        return null;
    }
}
