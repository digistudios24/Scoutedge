<?php

declare(strict_types=1);

namespace App\Services\Reads;

use App\Dtos\CareerBaseline;
use App\Support\CacheSchema;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * CareerBaselineService — pre-warms + reads the per-player career / season
 * baseline the Daily Reads strip compares current-season volume against.
 *
 * Contract
 * --------
 *   · `warmMany($sport, $ids)` — pool-fetches career data for every id that
 *     isn't already in the 7-day cache. Chunks of 12 so no single upstream
 *     gets flooded. Fail-soft per id: a bad response collapses that one
 *     entry to null in cache (prevents repeat fetches during the TTL).
 *   · `getCached($sport, $id)` — strict cache read. Returns null when the
 *     entry is missing or was cached as null. Never issues HTTP. The hot
 *     slate render path uses this exclusively.
 *
 * Why pool-ware: the slate services already pool their per-player profiles.
 * Adding a parallel career-baseline pool keeps the pattern uniform and
 * keeps the hot path free of serial HTTP — once per 7 days a cold warm
 * costs ~1 batched round-trip per 12 players, after that it is free.
 *
 * Sport-specific endpoints
 *   · nhl — `api-web.nhle.com/v1/player/{id}/landing` carries
 *          `careerTotals.regularSeason` with games/shots/goals.
 *   · nfl — ESPN gamelog is season-scoped, so we treat current-season
 *          target rate as the baseline (honest proxy — see docblock on
 *          fetchNflBaseline). Null when gamelog unavailable.
 *   · mlb — `statsapi.mlb.com/api/v1/people/{id}/stats?stats=career&group=hitting`
 *          gives career HR + games.
 *   · nba — `site.web.api.espn.com/.../athletes/{id}/overview` carries a
 *          career line we parse for FGA/g.
 */
final class CareerBaselineService
{
    private const TIMEOUT    = 8;
    private const CACHE_TTL  = 604800; // 7 days
    private const POOL_CHUNK = 12;

    private const NHL_URL = 'https://api-web.nhle.com/v1/player';
    private const MLB_URL = 'https://statsapi.mlb.com/api/v1';
    private const NFL_URL = 'https://site.web.api.espn.com/apis/common/v3/sports/football/nfl/athletes';
    private const NBA_URL = 'https://site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes';

    /**
     * Pre-warm the cache for every id in `$ids`. Any id already cached
     * (even as null) is skipped. Fail-soft: a pool-level throw caches
     * nulls for every member of the failing chunk so the hot path still
     * reads cleanly.
     *
     * The optional `$positions` map (keyed by player id) lets NFL
     * distinguish RB (carries) from WR/TE (targets) so the volume
     * label matches what the pick card renders.
     *
     * @param  array<int, int>              $ids
     * @param  array<int, string>|null      $positions  id → position (NFL only)
     */
    public function warmMany(string $sport, array $ids, ?array $positions = null): void
    {
        $ids = array_values(array_unique(array_map(static fn ($i) => (int) $i, $ids)));
        $needFetch = [];
        foreach ($ids as $id) {
            if ($id <= 0) {
                continue;
            }
            if (! Cache::has(CacheSchema::key("read.career.{$sport}", $id))) {
                $needFetch[] = $id;
            }
        }
        if ($needFetch === []) {
            return;
        }

        foreach (array_chunk($needFetch, self::POOL_CHUNK) as $chunk) {
            $this->warmChunk($sport, $chunk, $positions ?? []);
        }
    }

    /**
     * Return the cached CareerBaseline for one id, or null when the entry
     * was never warmed, was warmed as null, or the upstream was unparseable.
     * NEVER issues HTTP.
     */
    public function getCached(string $sport, int $id): ?CareerBaseline
    {
        if ($id <= 0) {
            return null;
        }
        $key = CacheSchema::key("read.career.{$sport}", $id);
        $hit = Cache::get($key);
        return $hit instanceof CareerBaseline ? $hit : null;
    }

    // -------------------------------------------------------------------
    // Chunk warmers — one Http::pool per chunk, per sport.
    // -------------------------------------------------------------------

    /**
     * @param  array<int, int>          $ids
     * @param  array<int, string>       $positions  id → position (used by NFL)
     */
    private function warmChunk(string $sport, array $ids, array $positions): void
    {
        $urlFor = match ($sport) {
            'nhl' => fn (int $id) => self::NHL_URL.'/'.$id.'/landing',
            'nfl' => fn (int $id) => self::NFL_URL.'/'.$id.'/overview',
            'mlb' => fn (int $id) => self::MLB_URL.'/people/'.$id.'/stats?stats=career&group=hitting',
            'nba' => fn (int $id) => self::NBA_URL.'/'.$id.'/overview',
            default => null,
        };
        if ($urlFor === null) {
            return;
        }

        try {
            /** @var array<string, Response|Throwable> $responses */
            $responses = Http::pool(function (Pool $pool) use ($ids, $urlFor) {
                $out = [];
                foreach ($ids as $id) {
                    $out[] = $pool->as("p:{$id}")
                        ->timeout(self::TIMEOUT)
                        ->acceptJson()
                        ->get($urlFor($id));
                }
                return $out;
            });
        } catch (Throwable $e) {
            Log::warning('CareerBaselineService: pool failed', [
                'sport' => $sport,
                'count' => count($ids),
                'error' => $e->getMessage(),
            ]);
            foreach ($ids as $id) {
                Cache::put(CacheSchema::key("read.career.{$sport}", $id), null, self::CACHE_TTL);
            }
            return;
        }

        foreach ($ids as $id) {
            $resp     = $responses["p:{$id}"] ?? null;
            $baseline = $this->parseOne($sport, $resp, $positions[$id] ?? null);
            Cache::put(
                CacheSchema::key("read.career.{$sport}", $id),
                $baseline,
                self::CACHE_TTL,
            );
        }
    }

    private function parseOne(string $sport, mixed $resp, ?string $position): ?CareerBaseline
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return null;
        }
        $body = $resp->json();
        if (! is_array($body)) {
            return null;
        }

        return match ($sport) {
            'nhl' => $this->parseNhl($body),
            'nfl' => $this->parseNfl($body, $position),
            'mlb' => $this->parseMlb($body),
            'nba' => $this->parseNba($body),
            default => null,
        };
    }

    /**
     * NHL — `careerTotals.regularSeason` carries total games, shots, goals.
     * Current season rate comes from `featuredStats.regularSeason.subSeason`.
     */
    private function parseNhl(array $body): ?CareerBaseline
    {
        $career = $body['careerTotals']['regularSeason'] ?? null;
        if (! is_array($career)) {
            return null;
        }
        $careerGp    = isset($career['gamesPlayed']) ? (int) $career['gamesPlayed'] : 0;
        $careerShots = isset($career['shots'])       ? (int) $career['shots']       : 0;
        if ($careerGp <= 0 || $careerShots <= 0) {
            return null;
        }
        $careerShotsPg = round($careerShots / $careerGp, 2);

        $feat = $body['featuredStats']['regularSeason']['subSeason'] ?? [];
        $gp   = isset($feat['gamesPlayed']) ? (int) $feat['gamesPlayed'] : 0;
        $sh   = isset($feat['shots'])       ? (int) $feat['shots']       : 0;
        $currentShotsPg = ($gp > 0 && $sh > 0) ? round($sh / $gp, 2) : null;

        return new CareerBaseline(
            sport:         'nhl',
            volumeCurrent: $currentShotsPg,
            volumeCareer:  $careerShotsPg,
            volumeLabel:   'shots',
            gamesSample:   $careerGp,
        );
    }

    /**
     * NFL — ESPN gamelog + overview don't ship a free, reliable multi-year
     * aggregate for the TARGET / CARRY stats we need. The overview endpoint
     * does carry a career line in `statistics.splits`, but with inconsistent
     * labels across player types. We walk the labels array and pick either
     * TGT (targets) for WR/TE or RUSH (carries) for RB; null when neither
     * resolves. Current-season rate uses the same block's first split.
     *
     * Honest limitation: for anyone whose overview doesn't carry a career
     * line (rookies, trades) the baseline is null and the read strip just
     * doesn't render on that card. That's deliberate.
     */
    private function parseNfl(array $body, ?string $position): ?CareerBaseline
    {
        $labels = array_map(
            static fn ($n) => strtoupper((string) $n),
            (array) ($body['statistics']['labels'] ?? []),
        );
        $splits = $body['statistics']['splits'] ?? [];
        if (! is_array($splits) || $labels === [] || $splits === []) {
            return null;
        }

        $pos      = strtoupper((string) ($position ?? ''));
        $isRush   = $pos === 'RB';
        [$col, $label] = $isRush ? ['RUSH', 'carries'] : ['TGTS', 'targets'];

        // Column index — try multiple aliases ESPN ships.
        $idx = null;
        $aliases = $isRush ? ['RUSH', 'CAR', 'CARRIES'] : ['TGTS', 'TGT', 'TARGETS', 'REC'];
        foreach ($aliases as $a) {
            $hit = array_search($a, $labels, true);
            if ($hit !== false) {
                $idx = (int) $hit;
                break;
            }
        }
        if ($idx === null) {
            return null;
        }

        // Season split (first row) + career/total row (usually labelled
        // "Career" in the displayValue field, otherwise last row).
        $seasonRow = $splits[0]['stats'] ?? null;
        $careerRow = null;
        $careerGp  = null;
        foreach ($splits as $sp) {
            $kind = strtolower((string) ($sp['displayName'] ?? $sp['name'] ?? ''));
            if (str_contains($kind, 'career') || str_contains($kind, 'total')) {
                $careerRow = $sp['stats'] ?? null;
                $careerGp  = isset($sp['gamesPlayed']) ? (int) $sp['gamesPlayed'] : null;
                break;
            }
        }
        if ($careerRow === null) {
            $careerRow = end($splits)['stats'] ?? null;
        }

        $gpIdx = array_search('GP', $labels, true);
        $sumPerGame = function ($row) use ($idx, $gpIdx): ?float {
            if (! is_array($row) || ! isset($row[$idx])) {
                return null;
            }
            $raw = $row[$idx];
            if (! is_numeric($raw)) {
                return null;
            }
            $v = (float) $raw;
            // Some rows ship totals, others per-game. If a GP column exists
            // and the number is clearly a total (large), divide; otherwise
            // treat as per-game.
            if ($gpIdx !== false && isset($row[$gpIdx]) && is_numeric($row[$gpIdx])) {
                $gp = (float) $row[$gpIdx];
                if ($gp > 1 && $v > $gp) {
                    return round($v / $gp, 2);
                }
            }
            return round($v, 2);
        };

        $currentPg = $sumPerGame($seasonRow);
        $careerPg  = $sumPerGame($careerRow);
        if ($careerPg === null || $careerPg <= 0.0) {
            return null;
        }

        return new CareerBaseline(
            sport:         'nfl',
            volumeCurrent: $currentPg,
            volumeCareer:  $careerPg,
            volumeLabel:   $label,
            gamesSample:   $careerGp,
        );
    }

    /**
     * MLB — `stats.0.splits.0.stat` for the career HR + games.
     * Current-season proxy is the slate's recent-HR window; the generator
     * already compares last-10 vs season rather than per-game, so we return
     * `volumeCurrent = recentHr`-equivalent (from the slate payload path).
     * This service only ships `volumeCareer` = season HR counted; the slate
     * writes `volumeCurrent` as "HR last 10" when it attaches the read.
     *
     * Here we populate `volumeCareer` with SEASON HR (not career) because
     * the hot/cold hitter signal reads as recent-vs-season — matching
     * Daniel's hand-written MLB reads.
     */
    private function parseMlb(array $body): ?CareerBaseline
    {
        $splits = $body['stats'][0]['splits'] ?? [];
        if (! is_array($splits) || $splits === []) {
            return null;
        }
        $stat = $splits[0]['stat'] ?? null;
        if (! is_array($stat)) {
            return null;
        }
        $hr   = isset($stat['homeRuns'])   ? (int) $stat['homeRuns']   : 0;
        $gp   = isset($stat['gamesPlayed'])? (int) $stat['gamesPlayed']: 0;
        if ($gp <= 0) {
            return null;
        }

        return new CareerBaseline(
            sport:         'mlb',
            volumeCurrent: null, // written by slate (recent-10 HRs)
            volumeCareer:  (float) $hr,
            volumeLabel:   'HR',
            gamesSample:   $gp,
        );
    }

    /**
     * NBA — ESPN overview `statistics.splits` ships a career total + a
     * current-season row. We locate the FGA column (same way the slate
     * does) and read per-game.
     */
    private function parseNba(array $body): ?CareerBaseline
    {
        $labels = array_map(
            static fn ($n) => strtoupper((string) $n),
            (array) ($body['statistics']['labels'] ?? []),
        );
        $splits = $body['statistics']['splits'] ?? [];
        if (! is_array($splits) || $labels === [] || $splits === []) {
            return null;
        }

        $fgaIdx = array_search('FGA', $labels, true);
        if ($fgaIdx === false) {
            return null;
        }

        $currentPg = isset($splits[0]['stats'][$fgaIdx]) && is_numeric($splits[0]['stats'][$fgaIdx])
            ? round((float) $splits[0]['stats'][$fgaIdx], 2)
            : null;

        // Career line — walk splits for "career".
        $careerPg = null;
        $careerGp = null;
        foreach ($splits as $sp) {
            $kind = strtolower((string) ($sp['displayName'] ?? $sp['name'] ?? ''));
            if (str_contains($kind, 'career') || str_contains($kind, 'total')) {
                if (isset($sp['stats'][$fgaIdx]) && is_numeric($sp['stats'][$fgaIdx])) {
                    $careerPg = round((float) $sp['stats'][$fgaIdx], 2);
                }
                $careerGp = isset($sp['gamesPlayed']) ? (int) $sp['gamesPlayed'] : null;
                break;
            }
        }
        if ($careerPg === null || $careerPg <= 0.0) {
            return null;
        }

        return new CareerBaseline(
            sport:         'nba',
            volumeCurrent: $currentPg,
            volumeCareer:  $careerPg,
            volumeLabel:   'FGA',
            gamesSample:   $careerGp,
        );
    }
}
