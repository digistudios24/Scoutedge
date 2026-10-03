<?php

declare(strict_types=1);

namespace App\Services\Nhl;

use App\Dtos\NhlPowerPlayUnits;
use App\Dtos\SkaterProfile;
use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NhlPowerPlayUnitsService — resolve the two most-likely PP units a team
 * will deploy tonight (PP1 = top 3 forwards + top D by season PP TOI;
 * PP2 = next 3 forwards + next D), and tag each unit HOT / NEUTRAL /
 * COLD by a mean-based xG/60 proxy.
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * The NHL public api-web surface does NOT ship real PP on-ice xG for
 * units. We DEGRADE to:
 *
 *     unitXgPer60 ≈ sum(xg_per_game of the unit's players) * 3.0
 *
 * This is the same proxy pattern NhlLineChemistryService uses for 5v5
 * trios, and the DTO's sourceLabel starts with "proxy" so the strip
 * eyebrow suffix reads " · proxy" (consistent with the line-chemistry
 * drawer and NFL honesty labels).
 * =============================================================================
 *
 * Flow (per team):
 *   1. Hit /v1/roster/{team}/current → forwards + defensemen list.
 *      (24h cache under the same shared key NhlTodaySlateService uses,
 *      so when the slate pre-warms this call is a cache hit.)
 *   2. Pool-fetch /v1/player/{id}/landing per skater → SkaterProfile
 *      (ppTime seconds-per-game + xg_per_game). Same shared cache keys
 *      and TTL as the slate service, so the pool is empty after the
 *      slate has already warmed the per-player landings.
 *   3. Sort forwards by ppTime DESC; the first 3 are PP1 forwards and
 *      the next 3 are PP2 forwards. Defensemen the same, top 1 → PP1,
 *      next 1 → PP2.
 *   4. For each unit: xg_per_60 = sum(xg_per_game) * 3.0. Missing xG
 *      counts as 0.0 (an elite PP1 shouldn't be hidden just because a
 *      single rookie point man has no sample yet).
 *   5. Tag HOT / NEUTRAL / COLD per unit.
 *
 * Pool chunk 12 (Hostinger PHP-FPM worker budget) matches
 * NhlLineChemistryService + NflUsageTrendService.
 *
 * Failure envelope: any HTTP error, malformed JSON, or team with zero
 * resolved ppTime data → null. The slate card then silently hides the
 * strip for that team.
 */
class NhlPowerPlayUnitsService
{
    private const ROSTER_URL = 'https://api-web.nhle.com/v1/roster';
    private const PLAYER_URL = 'https://api-web.nhle.com/v1/player';

    private const TIMEOUT = 8;

    /** Shared roster cache — matches NhlTodaySlateService's key + TTL so
     *  the two services share the same roster read-through. */
    private const ROSTER_TTL = 86400;

    /** Shared SkaterProfile cache — same key + TTL as the slate. */
    private const PLAYER_TTL = 86400;

    /** PP-unit DTO cache — 12h per team per season. Units shift slowly
     *  between games; a longer TTL is wrong but anything much shorter
     *  defeats the pre-warm. */
    private const CACHE_TTL = 43_200;

    /** Pool chunk size — Hostinger PHP-FPM worker budget. */
    private const POOL_CHUNK = 12;

    /** Per-game xG → per-60 factor — same scaling the 5v5 chemistry
     *  proxy uses so the two numbers read on the same xG/60 scale. */
    private const TOI_FACTOR = 3.0;

    /** xG/60 band thresholds (HOT / NEUTRAL / COLD). */
    private const TAG_HOT     = 7.5;
    private const TAG_NEUTRAL = 5.5;

    /** The honest proxy label the strip reads via str_starts_with. */
    private const PROXY_LABEL = 'proxy · unit xG per 60 (mean-based)';

    private const FORWARD_POSITIONS = ['C', 'L', 'R'];

    /**
     * Resolve the PP1 / PP2 units for one team. Returns null when the
     * roster can't be loaded or no skater has any resolvable PP TOI —
     * the strip hides on that side.
     */
    public function fetchForTeam(string $teamCode): ?NhlPowerPlayUnits
    {
        $team = strtoupper(trim($teamCode));
        if ($team === '') {
            return null;
        }

        $key = CacheSchema::key('nhl.pp.units', $team, $this->currentYear());

        $cached = Cache::get($key);
        if ($cached instanceof NhlPowerPlayUnits) {
            return $cached;
        }
        if ($cached === null && Cache::has($key)) {
            // Known-null cached — don't re-fetch.
            return null;
        }

        try {
            $result = $this->resolveUnits($team);
        } catch (Throwable $e) {
            Log::warning('NhlPowerPlayUnitsService: resolve failed', [
                'team'  => $team,
                'error' => $e->getMessage(),
            ]);
            $result = null;
        }

        Cache::put($key, $result, self::CACHE_TTL);
        return $result;
    }

    /**
     * Pre-warm the DTO cache for a slate's worth of teams. Chunk by 12
     * so a huge slate day doesn't blow the Guzzle connection ceiling.
     *
     * @param  array<int, string>  $teamCodes
     * @return array<string, ?NhlPowerPlayUnits>  keyed by uppercase team
     */
    public function fetchMany(array $teamCodes): array
    {
        $out = [];
        $teams = [];
        foreach ($teamCodes as $t) {
            $team = strtoupper(trim((string) $t));
            if ($team === '' || isset($teams[$team])) {
                continue;
            }
            $teams[$team] = true;
        }

        foreach (array_chunk(array_keys($teams), self::POOL_CHUNK) as $chunk) {
            foreach ($chunk as $team) {
                $out[$team] = $this->fetchForTeam($team);
            }
        }

        return $out;
    }

    /**
     * Walk roster → pooled landing fetch → sort → unit assembly. Every
     * fail-soft branch collapses to null so the strip silently hides.
     */
    private function resolveUnits(string $team): ?NhlPowerPlayUnits
    {
        $roster = $this->fetchRoster($team);
        if (empty($roster['skaters'])) {
            return null;
        }

        $allIds = [];
        foreach ($roster['skaters'] as $s) {
            $id = (int) ($s['nhl_id'] ?? 0);
            if ($id > 0) {
                $allIds[] = $id;
            }
        }

        $profiles = $this->fetchSkaterProfilesBatch($allIds);

        // Build the roster rows with ppTime + xg attached. Skaters with
        // no ppTime data at all are dropped BEFORE the sort so a bench
        // call-up with ppTime null doesn't jostle a PP1 regular off the
        // unit; this matches how NHL coaches read usage.
        $forwards = [];
        $defense  = [];
        foreach ($roster['skaters'] as $s) {
            $id = (int) ($s['nhl_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $pos = (string) ($s['position'] ?? '');
            $profile = $profiles[$id] ?? null;
            if (! $profile instanceof SkaterProfile) {
                continue;
            }
            // ppTime is seconds per game. A null → player has no PP
            // sample this season → drop from unit consideration.
            if ($profile->ppTime === null || $profile->ppTime <= 0.0) {
                continue;
            }

            $row = [
                'nhl_id'         => $id,
                'name'           => (string) $s['name'],
                'position'       => $pos,
                'pp_toi_seconds' => (float) $profile->ppTime,
                'xg_per_game'    => $profile->xgPerGame !== null ? (float) $profile->xgPerGame : null,
            ];
            if ($pos === 'D') {
                $defense[] = $row;
            } elseif (in_array($pos, self::FORWARD_POSITIONS, true)) {
                $forwards[] = $row;
            }
        }

        if ($forwards === [] && $defense === []) {
            return null;
        }

        // DESC sort by ppTime; stable fallback on nhl_id so a tied pair
        // doesn't flip between slate rebuilds and look like a line change.
        $byPpTimeDesc = static function (array $a, array $b): int {
            $cmp = (float) $b['pp_toi_seconds'] <=> (float) $a['pp_toi_seconds'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return (int) $a['nhl_id'] <=> (int) $b['nhl_id'];
        };
        usort($forwards, $byPpTimeDesc);
        usort($defense, $byPpTimeDesc);

        $pp1Forwards = array_slice($forwards, 0, 3);
        $pp2Forwards = array_slice($forwards, 3, 3);
        $pp1D        = array_slice($defense, 0, 1);
        $pp2D        = array_slice($defense, 1, 1);

        $pp1 = array_merge($pp1Forwards, $pp1D);
        $pp2 = array_merge($pp2Forwards, $pp2D);

        if ($pp1 === [] && $pp2 === []) {
            return null;
        }

        $pp1Xg60 = $this->unitXgPer60($pp1);
        $pp2Xg60 = $this->unitXgPer60($pp2);

        return new NhlPowerPlayUnits(
            pp1:         $pp1,
            pp2:         $pp2,
            pp1XgPer60:  $pp1Xg60,
            pp2XgPer60:  $pp2Xg60,
            pp1Tag:      $this->tagFor($pp1Xg60),
            pp2Tag:      $this->tagFor($pp2Xg60),
            sourceLabel: self::PROXY_LABEL,
        );
    }

    /**
     * Fetch the team's roster. Matches NhlTodaySlateService's cache key
     * + shape ('skaters' => [...], 'goalies' => [...]) so the two
     * services share a single roster read-through.
     *
     * @return array{skaters: array<int, array<string, mixed>>, goalies: array<int, array<string, mixed>>}|array{}
     */
    private function fetchRoster(string $team): array
    {
        $key = CacheSchema::key('nhl.roster', $team);
        return Cache::remember($key, self::ROSTER_TTL, function () use ($team) {
            try {
                $resp = Http::timeout(self::TIMEOUT)
                    ->acceptJson()
                    ->get(self::ROSTER_URL.'/'.$team.'/current');
            } catch (Throwable $e) {
                Log::info('NhlPowerPlayUnitsService: roster HTTP failed', [
                    'team'  => $team,
                    'error' => $e->getMessage(),
                ]);
                return [];
            }
            if (! $resp->successful()) {
                return [];
            }
            $body = $resp->json();
            if (! is_array($body)) {
                return [];
            }

            $skaters = [];
            foreach (['forwards', 'defensemen'] as $group) {
                foreach ($body[$group] ?? [] as $p) {
                    $pos = (string) ($p['positionCode'] ?? '');
                    if (! in_array($pos, ['C', 'L', 'R', 'D'], true)) {
                        continue;
                    }
                    $id = (int) ($p['id'] ?? 0);
                    if ($id <= 0) {
                        continue;
                    }
                    $first = (string) ($p['firstName']['default'] ?? '');
                    $last  = (string) ($p['lastName']['default']  ?? '');
                    $skaters[] = [
                        'nhl_id'   => $id,
                        'name'     => trim($first.' '.$last),
                        'position' => $pos,
                        'team'     => $team,
                    ];
                }
            }
            // Goalies kept so the shape matches the slate's roster cache
            // exactly — any future consumer of the shared read-through
            // gets the same payload.
            $goalies = [];
            foreach ($body['goalies'] ?? [] as $g) {
                $id = (int) ($g['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $goalies[] = [
                    'nhl_id' => $id,
                    'name'   => trim(
                        (string) ($g['firstName']['default'] ?? '').' '.
                        (string) ($g['lastName']['default']  ?? '')
                    ),
                ];
            }
            return ['skaters' => $skaters, 'goalies' => $goalies];
        });
    }

    /**
     * Build the SkaterProfile for each id. Matches the slate service's
     * `nhl.skater.profile.{id}` cache key + TTL so the two services share
     * one landing read-through — when the slate has already pre-warmed
     * (buildGame runs fetchSkaterProfilesBatch before the PP pre-warm),
     * this pool is empty.
     *
     * @param  array<int, int>  $ids
     * @return array<int, ?SkaterProfile>
     */
    private function fetchSkaterProfilesBatch(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $result = [];
        $needFetch = [];

        foreach ($ids as $id) {
            $key = CacheSchema::key('nhl.skater.profile', $id);
            if (Cache::has($key)) {
                $cached = Cache::get($key);
                $result[$id] = $cached instanceof SkaterProfile ? $cached : null;
                continue;
            }
            $needFetch[] = $id;
        }

        if ($needFetch === []) {
            return $result;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($needFetch) {
                $reqs = [];
                foreach ($needFetch as $id) {
                    $reqs[] = $pool->as("p:{$id}")
                        ->timeout(self::TIMEOUT)
                        ->acceptJson()
                        ->get(self::PLAYER_URL.'/'.$id.'/landing');
                }
                return $reqs;
            });
        } catch (Throwable $e) {
            Log::warning('NhlPowerPlayUnitsService: landing pool failed', [
                'count' => count($needFetch),
                'error' => $e->getMessage(),
            ]);
            foreach ($needFetch as $id) {
                $result[$id] = null;
            }
            return $result;
        }

        foreach ($needFetch as $id) {
            $resp = $responses["p:{$id}"] ?? null;
            $profile = $this->assembleSkaterProfile($id, $resp);
            Cache::put(
                CacheSchema::key('nhl.skater.profile', $id),
                $profile,
                self::PLAYER_TTL,
            );
            $result[$id] = $profile;
        }
        return $result;
    }

    /**
     * Decode a /landing response into a SkaterProfile. Deliberately
     * duplicates the slate service's assembler so this service can run
     * standalone (tests, future workers); both paths read the same
     * `nhl.skater.profile.{id}` cache so prod only pays the fetch once.
     */
    private function assembleSkaterProfile(int $id, mixed $resp): ?SkaterProfile
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return null;
        }
        $body = $resp->json();
        if (! is_array($body)) {
            return null;
        }

        $feat    = $body['featuredStats']['regularSeason']['subSeason'] ?? [];
        $gp      = isset($feat['gamesPlayed']) ? (int) $feat['gamesPlayed'] : 0;
        $goals   = isset($feat['goals']) ? (int) $feat['goals'] : 0;
        $shots   = isset($feat['shots']) ? (int) $feat['shots'] : 0;
        $ppTotal = isset($feat['powerPlayTimeOnIce']) ? (string) $feat['powerPlayTimeOnIce'] : '';

        $xgTotal  = null;
        $xgSample = null;
        foreach (['xGoals', 'expectedGoals', 'xG'] as $k) {
            if (isset($feat[$k]) && is_numeric($feat[$k])) {
                $xgTotal  = (float) $feat[$k];
                $xgSample = $gp;
                break;
            }
        }
        if ($xgTotal === null) {
            $sum = 0.0; $cnt = 0;
            foreach ($body['last5Games'] ?? [] as $g) {
                foreach (['xGoals', 'expectedGoals', 'xG'] as $k) {
                    if (isset($g[$k]) && is_numeric($g[$k])) {
                        $sum += (float) $g[$k];
                        $cnt++;
                        break;
                    }
                }
            }
            if ($cnt > 0) {
                $xgTotal  = $sum;
                $xgSample = $cnt;
            }
        }

        $name = trim(
            (string) ($body['firstName']['default'] ?? '').' '.
            (string) ($body['lastName']['default']  ?? '')
        );
        $team     = (string) ($body['currentTeamAbbrev'] ?? '');
        $position = (string) ($body['position'] ?? '');
        $headshot = is_string($body['headshot'] ?? null) && $body['headshot'] !== ''
            ? (string) $body['headshot']
            : 'https://assets.nhle.com/mugs/nhl/latest/'.$id.'.png';

        if ($gp <= 0) {
            return new SkaterProfile(
                nhlId: $id, name: $name, team: $team, position: $position,
                goalsPerGame: null, shotsPerGame: null, ppTime: null,
                gamesPlayed: 0, headshot: $headshot,
                xgPerGame: null, xgPerShot: null, xgSampleGames: null,
            );
        }

        $xgPerGame = null;
        $xgPerShot = null;
        if ($xgTotal !== null && $xgSample !== null && $xgSample > 0) {
            $xgPerGame = round($xgTotal / $xgSample, 3);
            if ($shots > 0) {
                $xgPerShot = round($xgTotal / $shots, 4);
            }
        }

        return new SkaterProfile(
            nhlId: $id, name: $name, team: $team, position: $position,
            goalsPerGame: round($goals / $gp, 3),
            shotsPerGame: round($shots / $gp, 2),
            ppTime:       $this->parseMmSsToSecondsPerGame($ppTotal, $gp),
            gamesPlayed:  $gp,
            headshot:     $headshot,
            xgPerGame:     $xgPerGame,
            xgPerShot:     $xgPerShot,
            xgSampleGames: $xgSample,
        );
    }

    private function parseMmSsToSecondsPerGame(string $totalMmSs, int $gp): ?float
    {
        if ($totalMmSs === '' || $gp <= 0) {
            return null;
        }
        $parts = explode(':', $totalMmSs);
        if (count($parts) !== 2) {
            return null;
        }
        $seconds = (int) $parts[0] * 60 + (int) $parts[1];
        return round($seconds / $gp, 1);
    }

    /**
     * Sum the unit members' per-game xG (treating missing as 0.0) and
     * scale by the TOI factor. Returns 0.0 for an empty unit.
     *
     * @param  array<int, array<string, mixed>>  $unit
     */
    private function unitXgPer60(array $unit): float
    {
        if ($unit === []) {
            return 0.0;
        }
        $sum = 0.0;
        foreach ($unit as $p) {
            $xg = $p['xg_per_game'] ?? null;
            if (is_numeric($xg)) {
                $sum += (float) $xg;
            }
        }
        return round($sum * self::TOI_FACTOR, 2);
    }

    private function tagFor(float $xgPer60): string
    {
        if ($xgPer60 >= self::TAG_HOT) {
            return 'HOT';
        }
        if ($xgPer60 >= self::TAG_NEUTRAL) {
            return 'NEUTRAL';
        }
        return 'COLD';
    }

    /** Current season year — reads the test clock so fakes can freeze it. */
    private function currentYear(): int
    {
        return (int) CarbonImmutable::now()->format('Y');
    }
}
