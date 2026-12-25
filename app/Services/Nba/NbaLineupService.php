<?php

declare(strict_types=1);

namespace App\Services\Nba;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Starting lineups from NBA.com's free daily lineups file (the same JSON
 * the nba.com "Starting Lineups" page reads). Each team lists its five
 * starters with a status of "Expected" (projected, through the afternoon)
 * or "Confirmed" (about 30 minutes before tip), plus every player ruled
 * inactive for the night.
 *
 * NBA.com keys players by its own person id, so rows join to the ESPN
 * roster by team and normalized name. Team codes are translated to the
 * ESPN set (GSW → GS, NYK → NY, ...).
 *
 * Cached 10 minutes. The file is published on game day only; before that,
 * or on any failure, every lookup returns null and the slate keeps its
 * minutes-based starter guess.
 */
final class NbaLineupService
{
    private const URL = 'https://stats.nba.com/js/data/leaders/00_daily_lineups_%s.json';

    private const TTL = 600;

    private const TEAM_MAP = [
        'GSW' => 'GS', 'NOP' => 'NO', 'NYK' => 'NY', 'SAS' => 'SA',
        'UTA' => 'UTAH', 'WAS' => 'WSH',
    ];

    private const BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $memo = [];

    /**
     * A team's lineup for the date, or null when NBA.com has none yet.
     *
     * @return array{status: string, starters: array<string, string>, inactive: array<string, bool>}|null
     */
    public function forTeam(string $espnCode, CarbonImmutable $date): ?array
    {
        return $this->forDate($date)[strtoupper($espnCode)] ?? null;
    }

    /**
     * Fingerprint of the date's lineups, so a cached slate can tell when
     * a projected lineup was confirmed or changed.
     */
    public function signature(CarbonImmutable $date): string
    {
        $all = $this->forDate($date);

        return $all === [] ? '' : md5((string) json_encode($all));
    }

    /**
     * @return array<string, array{status: string, starters: array<string, string>, inactive: array<string, bool>}>
     */
    public function forDate(CarbonImmutable $date): array
    {
        $ymd = $date->format('Ymd');
        if (isset($this->memo[$ymd])) {
            return $this->memo[$ymd];
        }

        $key = \App\Support\CacheSchema::key('nba.lineups', $ymd);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $this->memo[$ymd] = $cached;
        }

        $teams = $this->fetch($ymd);
        Cache::put($key, $teams, self::TTL);

        return $this->memo[$ymd] = $teams;
    }

    public static function normalize(string $name): string
    {
        $n = strtolower(Str::ascii($name));
        $n = (string) preg_replace('/[^a-z ]/', '', str_replace('-', ' ', $n));
        $n = (string) preg_replace('/\b(jr|sr|ii|iii|iv|v)\b/', '', $n);

        return (string) preg_replace('/\s+/', '', $n);
    }

    /**
     * @return array<string, array{status: string, starters: array<string, string>, inactive: array<string, bool>}>
     */
    private function fetch(string $ymd): array
    {
        try {
            $response = Http::timeout(10)
                ->withUserAgent(self::BROWSER_UA)
                ->withHeaders(['Referer' => 'https://www.nba.com/', 'Accept' => 'application/json'])
                ->withOptions(['allow_redirects' => false])
                ->get(sprintf(self::URL, $ymd));
        } catch (Throwable $e) {
            Log::info('NbaLineupService: fetch failed', ['date' => $ymd, 'error' => $e->getMessage()]);
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $out = [];
        foreach ((array) ($response->json('games') ?? []) as $game) {
            foreach (['homeTeam', 'awayTeam'] as $side) {
                $t = $game[$side] ?? null;
                if (! is_array($t)) {
                    continue;
                }
                $code = strtoupper((string) ($t['teamAbbreviation'] ?? ''));
                $code = self::TEAM_MAP[$code] ?? $code;
                if ($code === '') {
                    continue;
                }
                $starters = [];
                $inactive = [];
                $statuses = [];
                foreach ((array) ($t['players'] ?? []) as $p) {
                    $name = self::normalize((string) ($p['playerName'] ?? trim(($p['firstName'] ?? '').' '.($p['lastName'] ?? ''))));
                    if ($name === '') {
                        continue;
                    }
                    if (($p['rosterStatus'] ?? '') === 'Inactive') {
                        $inactive[$name] = true;
                        continue;
                    }
                    if (($p['position'] ?? '') !== '') {
                        $starters[$name] = (string) $p['position'];
                        $statuses[] = (string) ($p['lineupStatus'] ?? '');
                    }
                }
                if ($starters === [] && $inactive === []) {
                    continue;
                }
                $out[$code] = [
                    'status'   => $statuses !== [] && ! in_array('Expected', $statuses, true) ? 'Confirmed' : 'Expected',
                    'starters' => $starters,
                    'inactive' => $inactive,
                ];
            }
        }

        return $out;
    }
}
