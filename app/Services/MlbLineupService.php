<?php

declare(strict_types=1);

namespace App\Services;

use App\Dtos\MlbLineup;
use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * MlbLineupService — pulls the CONFIRMED starting lineup for a specific game
 * from MLB StatsAPI's schedule endpoint (hydrated with `lineups`).
 *
 * The clubhouse posts the lineup 1-2 hours before first pitch. Until then
 * the `homePlayers` / `awayPlayers` arrays are missing or empty — in that
 * window this service returns null and TodaySlateService falls back to the
 * 26-man active roster filter.
 *
 * Cache TTL is 15 minutes: lineups can be scratched last-minute (a hitter
 * feels tightness in warmups, gets pulled) and we do not want to serve a
 * stale card for the whole hour. The upstream schedule call is already
 * cheap (a single HTTP round-trip) and the /today slate itself caches for
 * 30 minutes, so this short TTL never causes a stampede.
 *
 * Failure contract:
 *   · 4xx / 5xx → null
 *   · missing/empty lineups block → null
 *   · malformed JSON / any parse error → null
 * The service never throws. A transient StatsAPI hiccup at 6pm must not
 * blank the /today slate.
 */
class MlbLineupService
{
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    private const SPORT_ID_MLB = 1;

    private const HTTP_TIMEOUT_SECONDS = 8;

    /** 15 minutes — short enough to catch late scratches without hammering the endpoint. */
    private const CACHE_TTL_SECONDS = 900;

    /**
     * Return the confirmed lineup for a single MLB game, or null when the
     * lineup has not been posted yet (or on any upstream failure).
     */
    public function getLineupForGame(int $gamePk): ?MlbLineup
    {
        if ($gamePk <= 0) {
            return null;
        }

        $dateStr = CarbonImmutable::now(config('app.timezone'))->toDateString();
        $key = CacheSchema::key('mlb.lineup', $gamePk, str_replace('-', '', $dateStr));

        return Cache::remember(
            $key,
            self::CACHE_TTL_SECONDS,
            fn (): ?MlbLineup => $this->fetch($gamePk, $dateStr),
        );
    }

    // ------------------------------------------------------------------
    // internals
    // ------------------------------------------------------------------

    /**
     * Hit the schedule endpoint hydrated with `lineups`, find the game
     * whose gamePk matches, and pluck home/away lineup arrays.
     */
    private function fetch(int $gamePk, string $dateStr): ?MlbLineup
    {
        try {
            $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::MLB_BASE.'/schedule', [
                    'sportId' => self::SPORT_ID_MLB,
                    'date'    => $dateStr,
                    'hydrate' => 'lineups,probablePitcher',
                ]);
        } catch (Throwable $e) {
            Log::info('MlbLineupService: HTTP failed', [
                'game_pk' => $gamePk,
                'date'    => $dateStr,
                'error'   => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        try {
            $body = $response->json();
        } catch (Throwable $e) {
            Log::warning('MlbLineupService: JSON decode failed', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if (! is_array($body)) {
            return null;
        }

        $game = $this->findGame($body, $gamePk);
        if ($game === null) {
            return null;
        }

        $homeRaw = data_get($game, 'lineups.homePlayers');
        $awayRaw = data_get($game, 'lineups.awayPlayers');

        $homePlayers = $this->parseLineupSide($homeRaw);
        $awayPlayers = $this->parseLineupSide($awayRaw);

        // Both sides missing/empty → treat as "not posted yet". Otherwise
        // return the DTO and let the caller apply the per-side filter.
        if ($homePlayers === [] && $awayPlayers === []) {
            return null;
        }

        return new MlbLineup(
            gamePk:      $gamePk,
            homePlayers: $homePlayers,
            awayPlayers: $awayPlayers,
        );
    }

    /**
     * Walk `dates[].games[]` looking for the entry whose `gamePk` matches.
     * Returns null when no game matches (bad gamePk, wrong date, etc.).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    private function findGame(array $body, int $gamePk): ?array
    {
        $dates = $body['dates'] ?? [];
        if (! is_array($dates)) {
            return null;
        }

        foreach ($dates as $day) {
            $games = $day['games'] ?? [];
            if (! is_array($games)) {
                continue;
            }
            foreach ($games as $game) {
                if (! is_array($game)) {
                    continue;
                }
                $pk = $game['gamePk'] ?? null;
                if (is_numeric($pk) && (int) $pk === $gamePk) {
                    return $game;
                }
            }
        }

        return null;
    }

    /**
     * Turn StatsAPI's raw homePlayers / awayPlayers array into the compact
     * shape MlbLineup carries. Skips rows without a numeric `id` or a
     * valid batting order (1-9). Sorts by lineup spot ascending.
     *
     * StatsAPI encodes battingOrder as either the plain string `"1"`,
     * `"2"`, ... `"9"` OR as the padded form `"100"`, `"200"`, ... `"900"`
     * (leading digit = spot, trailing "00" reserved for substitution
     * modelling). Both are normalised to a 1-9 int here.
     *
     * @param  mixed  $raw
     * @return array<int, array{mlb_id:int, name:string, position:?string, lineup_spot:int}>
     */
    private function parseLineupSide(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $rows = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $id = $entry['id'] ?? null;
            if (! is_numeric($id) || (int) $id <= 0) {
                continue;
            }

            $spot = $this->normaliseBattingOrder($entry['battingOrder'] ?? null);
            if ($spot === null) {
                continue;
            }

            $name = (string) ($entry['fullName'] ?? '');
            $position = data_get($entry, 'position.abbreviation');
            $position = is_string($position) && $position !== '' ? $position : null;

            $rows[] = [
                'mlb_id'      => (int) $id,
                'name'        => $name,
                'position'    => $position,
                'lineup_spot' => $spot,
            ];
        }

        usort($rows, static fn ($a, $b) => $a['lineup_spot'] <=> $b['lineup_spot']);

        return $rows;
    }

    /**
     * Coerce StatsAPI's battingOrder string into a 1-9 int, or null when
     * the value is missing / out of range.
     */
    private function normaliseBattingOrder(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_numeric($raw)) {
            return null;
        }

        $n = (int) $raw;

        // Padded form: 100, 200, ..., 900 → 1..9.
        if ($n >= 100 && $n % 100 === 0) {
            $n = intdiv($n, 100);
        }

        if ($n < 1 || $n > 9) {
            return null;
        }

        return $n;
    }
}
