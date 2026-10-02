<?php

declare(strict_types=1);

namespace App\Services\Betting;

use App\Dtos\VegasImplied;
use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches Vegas totals + spreads from ESPN's public scoreboard feed and
 * turns them into per-team implied run/point totals.
 *
 * Why not one of the paid odds APIs: ESPN's scoreboard is free, public,
 * uncapped for reasonable-volume use, and — critically — includes the
 * consensus line (average across books) that pros anchor on for prop
 * EV. A paid single-book feed would give a specific book's number but
 * for prop hunting the consensus is the right anchor.
 *
 * Cache: 15 minutes. Lines DO move throughout the day (sharp action,
 * weather scratches, late lineup news), but a 15-minute cache keeps
 * the /today rebuild cheap without lagging real movement enough to
 * matter for the podium sort.
 *
 * Fail-soft everywhere: an ESPN 500, a network timeout, a missing odds
 * block on one game, a garbled numeric string — every one of those
 * paths returns null for that game (or the whole date), never throws.
 * The card just hides the implied chip when the value is null.
 */
final class VegasImpliedService
{
    private const string MLB_URL = 'https://site.api.espn.com/apis/site/v2/sports/baseball/mlb/scoreboard';
    private const string NFL_URL = 'https://site.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard';
    private const string NHL_URL = 'https://site.api.espn.com/apis/site/v2/sports/hockey/nhl/scoreboard';
    private const int    TIMEOUT_SECONDS = 6;
    private const int    CACHE_TTL_SECONDS = 900; // 15 minutes

    /**
     * MLB implied totals for every game on the given date.
     *
     * @return array<string, VegasImplied> map keyed 'AWAY@HOME'
     *                                     (e.g. 'NYY@KC')
     */
    public function forMlbDate(CarbonImmutable $date): array
    {
        return $this->forDate('mlb', self::MLB_URL, $date);
    }

    /**
     * NFL implied totals for every game on the given date. Same
     * contract as forMlbDate() — key is 'AWAY@HOME'.
     *
     * @return array<string, VegasImplied>
     */
    public function forNflDate(CarbonImmutable $date): array
    {
        return $this->forDate('nfl', self::NFL_URL, $date);
    }

    /**
     * NHL implied totals for every game on the given date.
     *
     * @return array<string, VegasImplied>
     */
    public function forNhlDate(CarbonImmutable $date): array
    {
        return $this->forDate('nhl', self::NHL_URL, $date);
    }

    /**
     * @return array<string, VegasImplied>
     */
    private function forDate(string $sport, string $url, CarbonImmutable $date): array
    {
        $dateStr = $date->format('Ymd');
        $key = CacheSchema::key("vegas.implied.{$sport}", $dateStr);

        return Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($sport, $url, $dateStr) {
            try {
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get($url, ['dates' => $dateStr]);
            } catch (Throwable $e) {
                Log::warning('VegasImpliedService: HTTP failed', [
                    'sport' => $sport,
                    'date'  => $dateStr,
                    'error' => $e->getMessage(),
                ]);
                return [];
            }

            if (! $response->successful()) {
                return [];
            }

            $events = $response->json('events');
            if (! is_array($events)) {
                return [];
            }

            $out = [];
            foreach ($events as $event) {
                $parsed = $this->parseEvent($event);
                if ($parsed === null) {
                    continue;
                }
                [$key, $implied] = $parsed;
                $out[$key] = $implied;
            }
            return $out;
        });
    }

    /**
     * Turn one ESPN event into a keyed VegasImplied row. Returns null
     * when the event is missing team codes or has no readable odds
     * block (the game exists but the book hasn't posted a line — we
     * still show the game, we just skip the implied chip).
     *
     * @return array{0: string, 1: VegasImplied}|null
     */
    private function parseEvent(mixed $event): ?array
    {
        if (! is_array($event)) {
            return null;
        }

        $competitions = $event['competitions'] ?? null;
        if (! is_array($competitions) || $competitions === []) {
            return null;
        }
        $comp = $competitions[0];
        if (! is_array($comp)) {
            return null;
        }

        [$homeCode, $awayCode] = $this->extractTeamCodes($comp);
        if ($homeCode === null || $awayCode === null) {
            return null;
        }

        $total = null;
        $spreadHome = null;

        $odds = $comp['odds'] ?? null;
        if (is_array($odds) && $odds !== []) {
            $line = $odds[0];
            if (is_array($line)) {
                if (isset($line['overUnder']) && is_numeric($line['overUnder'])) {
                    $total = (float) $line['overUnder'];
                }
                // ESPN publishes `spread` as the HOME team's number when
                // the home team is favored (negative), positive when the
                // away team is favored. That matches our formula's sign
                // convention (home_implied = total/2 - spread_home/2).
                if (isset($line['spread']) && is_numeric($line['spread'])) {
                    $spreadHome = (float) $line['spread'];
                }
            }
        }

        $homeImplied = null;
        $awayImplied = null;
        if ($total !== null && $spreadHome !== null) {
            $homeImplied = round(($total / 2.0) - ($spreadHome / 2.0), 2);
            $awayImplied = round(($total / 2.0) + ($spreadHome / 2.0), 2);
        }

        $key = strtoupper($awayCode).'@'.strtoupper($homeCode);
        return [$key, new VegasImplied(
            total:       $total,
            spread_home: $spreadHome,
            home_implied: $homeImplied,
            away_implied: $awayImplied,
        )];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function extractTeamCodes(array $comp): array
    {
        $home = null;
        $away = null;
        $competitors = $comp['competitors'] ?? null;
        if (! is_array($competitors)) {
            return [null, null];
        }
        foreach ($competitors as $c) {
            if (! is_array($c)) {
                continue;
            }
            $code = $c['team']['abbreviation'] ?? null;
            if (! is_string($code) || $code === '') {
                continue;
            }
            if (($c['homeAway'] ?? null) === 'home') {
                $home = $code;
            } elseif (($c['homeAway'] ?? null) === 'away') {
                $away = $code;
            }
        }
        return [$home, $away];
    }
}
