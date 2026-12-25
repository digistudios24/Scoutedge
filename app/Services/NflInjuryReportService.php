<?php

declare(strict_types=1);

namespace App\Services;

use App\Dtos\NflInjuryStatus;
use App\Support\CacheSchema;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NflInjuryReportService — fetch the weekly ESPN injury designation for
 * every NFL player on a given team.
 *
 * ESPN endpoint (one call = every injury on the team):
 *   https://site.web.api.espn.com/apis/site/v2/sports/football/nfl/teams/{team}/injuries
 *
 * Returned payload shape varies slightly across ESPN feeds. What we've seen
 * in the wild:
 *
 *   [
 *     'injuries' => [
 *       [
 *         'athlete' => ['id' => 123, ...],
 *         'status'  => 'Questionable' | ['name' => 'Questionable', ...],
 *         'type'    => ['description' => 'Questionable' | 'IR' | ...],
 *         'shortComment' => 'Limited practice Wed/Thu',
 *         'longComment'  => '...',
 *       ],
 *       ...
 *     ]
 *   ]
 *
 * Some payloads instead nest injuries under `athletes[].injuries[]` — we
 * handle both defensively.
 *
 * Caching: one HTTP call per team, cached 6 hours (Wed/Thu/Fri practice
 * updates + Sunday-morning inactives). Cache key is versioned via
 * CacheSchema. Callers use getStatusForPlayer() for a single lookup or
 * getStatusesForTeam() when they need the whole team map in one shot (the
 * slate service does the latter to avoid 22 lookups per game).
 *
 * Failure modes: any HTTP failure or malformed payload → an EMPTY map is
 * cached briefly, and getStatusForPlayer() defaults to
 * NflInjuryStatus::unknown(). The slate filter treats UNKNOWN as "keep, no
 * adjustment" — better a noisy slate with a few questionable guys than a
 * blank slate when ESPN blips.
 */
class NflInjuryReportService
{
    private const LEAGUE_ENDPOINT = 'https://site.web.api.espn.com/apis/site/v2/sports/football/nfl/injuries';

    private const INJURY_ENDPOINT = 'https://site.web.api.espn.com/apis/site/v2/sports/football/nfl/teams';

    private const TIMEOUT_SECONDS = 8;

    /** 6 hours — matches ESPN's Wed/Thu/Fri + Sunday-morning update cycle. */
    private const CACHE_TTL_SECONDS = 1_800;

    /**
     * Return the current injury status for one ESPN athlete id, given the
     * team code that owns them. When we don't have data (fetch failure,
     * player simply not on the injury list, team unknown), returns
     * NflInjuryStatus::unknown($espnId) so callers can default-safe.
     */
    public function getStatusForPlayer(int $espnId, string $teamCode): NflInjuryStatus
    {
        if ($espnId <= 0 || $teamCode === '') {
            return NflInjuryStatus::unknown($espnId);
        }

        $map = $this->getStatusesForTeam($teamCode);

        return $map[$espnId] ?? NflInjuryStatus::unknown($espnId);
    }

    /**
     * Return every known injury for a team, keyed by ESPN athlete id. An
     * empty map means "no injuries known" — which may mean everyone's
     * healthy OR that the fetch failed. Either way, callers should default
     * missing players to NflInjuryStatus::unknown() (which is what
     * getStatusForPlayer() does above).
     *
     * @return array<int, NflInjuryStatus>
     */
    public function getStatusesForTeam(string $teamCode): array
    {
        $teamCode = strtoupper(trim($teamCode));
        if ($teamCode === '') {
            return [];
        }

        $cacheKey = CacheSchema::key('nfl.injuries', $teamCode);

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($teamCode) {
            return $this->fetchTeam($teamCode);
        });
    }

    /**
     * Perform the actual HTTP call and normalise the response into a
     * per-athlete map.
     *
     * @return array<int, NflInjuryStatus>
     */
    private function fetchTeam(string $teamCode): array
    {
        // ESPN's per-team injuries endpoint now returns an empty body, so
        // read the league-wide report (one request, shared by all teams)
        // and take this team's rows.
        $league = Cache::remember(CacheSchema::key('nfl.injuries.league'), 1800, fn () => $this->fetchLeague());

        return $this->parseInjuryPayload(['injuries' => $league[$teamCode] ?? []]);
    }

    /**
     * League-wide injury rows grouped by team abbreviation, each with the
     * athlete id backfilled (the feed's row id is the injury id; the
     * athlete id lives in the athlete's links).
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function fetchLeague(): array
    {
        try {
            /** @var Response $resp */
            $resp = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'])
                ->acceptJson()
                ->get(self::LEAGUE_ENDPOINT);
        } catch (Throwable $e) {
            Log::warning('NflInjuryReportService: league HTTP failed', ['error' => $e->getMessage()]);
            return [];
        }
        if (! $resp->successful() || ! is_array($resp->json('injuries'))) {
            Log::warning('NflInjuryReportService: league non-2xx response', ['status' => $resp->status()]);
            return [];
        }

        $out = [];
        foreach ($resp->json('injuries') as $team) {
            foreach ((array) ($team['injuries'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $abbr = strtoupper((string) data_get($row, 'athlete.team.abbreviation', ''));
                $id = 0;
                foreach ((array) data_get($row, 'athlete.links', []) as $link) {
                    if (preg_match('#/id/(\d+)#', (string) ($link['href'] ?? ''), $m)) {
                        $id = (int) $m[1];
                        break;
                    }
                }
                if ($id === 0 && preg_match('#/athletes/(\d+)/#', (string) data_get($row, 'athlete.notes.items.0.injury.$ref', ''), $m)) {
                    $id = (int) $m[1];
                }
                if ($abbr === '' || $id <= 0) {
                    continue;
                }
                $row['athlete'] = ['id' => $id];
                $out[$abbr][] = $row;
            }
        }
        return $out;
    }

    /**
     * Normalise ESPN's varying injury payload shapes into a per-athlete
     * map. Accepts both `injuries[]` (flat) and `athletes[].injuries[]`
     * (grouped) — whichever ESPN happens to serve today.
     *
     * @param  array<mixed>  $body
     * @return array<int, NflInjuryStatus>
     */
    private function parseInjuryPayload(array $body): array
    {
        $rows = [];

        // Shape 1: flat top-level `injuries[]`.
        $flat = data_get($body, 'injuries', []);
        if (is_array($flat)) {
            foreach ($flat as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
        }

        // Shape 2: grouped `athletes[].injuries[]`. Some feeds put the
        // athlete envelope one level up; make sure we still resolve the
        // athlete id in that case.
        $athletes = data_get($body, 'athletes', []);
        if (is_array($athletes)) {
            foreach ($athletes as $athlete) {
                if (! is_array($athlete)) {
                    continue;
                }
                $athleteId = $this->extractAthleteId($athlete);
                $nested = data_get($athlete, 'injuries', []);
                if (! is_array($nested)) {
                    continue;
                }
                foreach ($nested as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    // Backfill the id onto the nested row so the flat parser
                    // below can extract it uniformly.
                    if ($athleteId > 0 && ! isset($row['athlete'])) {
                        $row['athlete'] = ['id' => $athleteId];
                    }
                    $rows[] = $row;
                }
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $espnId = $this->extractAthleteId($row);
            if ($espnId <= 0) {
                continue;
            }

            $designation = $this->normaliseDesignation($row);
            $impact = $this->extractImpact($row);

            // Last-write-wins if ESPN somehow ships the same athlete twice
            // (e.g. an old + new report). Prefer non-UNKNOWN over UNKNOWN.
            $existing = $out[$espnId] ?? null;
            if ($existing instanceof NflInjuryStatus
                && $existing->designation !== NflInjuryStatus::UNKNOWN
                && $designation === NflInjuryStatus::UNKNOWN) {
                continue;
            }

            $out[$espnId] = new NflInjuryStatus(
                espnId:      $espnId,
                designation: $designation,
                impact:      $impact,
            );
        }

        return $out;
    }

    /**
     * Pull the ESPN athlete id off a row. Tries `athlete.id` (flat) first,
     * then `id` (when the row itself IS the athlete envelope from the
     * grouped shape).
     */
    private function extractAthleteId(array $row): int
    {
        $id = data_get($row, 'athlete.id')
            ?? data_get($row, 'athlete.uid')
            ?? data_get($row, 'id')
            ?? data_get($row, 'uid');

        if (is_numeric($id)) {
            return (int) $id;
        }
        if (is_string($id) && preg_match('/(\d+)$/', $id, $m)) {
            return (int) $m[1];
        }

        return 0;
    }

    /**
     * Normalise ESPN's raw injury designation into one of the canonical
     * NflInjuryStatus constants. Tries `type.description` first (most
     * reliable across endpoints), then `status.name`, then a bare `status`
     * string. Anything unrecognised → UNKNOWN so the slate is fail-safe.
     */
    private function normaliseDesignation(array $row): string
    {
        $candidates = [
            data_get($row, 'type.description'),
            data_get($row, 'type.name'),
            data_get($row, 'status.name'),
            data_get($row, 'status.type.name'),
            is_string(data_get($row, 'status')) ? data_get($row, 'status') : null,
            data_get($row, 'details.type'),
        ];

        foreach ($candidates as $raw) {
            if (! is_string($raw) || $raw === '') {
                continue;
            }
            $canon = $this->canonicaliseDesignation($raw);
            if ($canon !== NflInjuryStatus::UNKNOWN) {
                return $canon;
            }
        }

        return NflInjuryStatus::UNKNOWN;
    }

    /**
     * Map a free-form ESPN designation string to one of our canonical
     * constants. Case-insensitive; matches on substrings for the
     * multi-word designations ESPN uses ("Injured Reserve", "Physically
     * Unable to Perform", "Non Football Injury").
     */
    private function canonicaliseDesignation(string $raw): string
    {
        $s = strtolower(trim($raw));

        return match (true) {
            $s === 'active' || $s === 'a' || $s === 'healthy' => NflInjuryStatus::ACTIVE,
            $s === 'questionable' || $s === 'q'               => NflInjuryStatus::QUESTIONABLE,
            $s === 'doubtful' || $s === 'd'                   => NflInjuryStatus::DOUBTFUL,
            $s === 'out' || $s === 'o'                        => NflInjuryStatus::OUT,
            str_contains($s, 'injured reserve') || $s === 'ir' => NflInjuryStatus::IR,
            str_contains($s, 'physically unable') || $s === 'pup' => NflInjuryStatus::PUP,
            str_contains($s, 'non football') || $s === 'nfi'  => NflInjuryStatus::IR,
            str_contains($s, 'suspend')                        => NflInjuryStatus::SUSPENDED,
            default => NflInjuryStatus::UNKNOWN,
        };
    }

    /**
     * Extract the short human "practice status" line ESPN sometimes ships,
     * e.g. "Limited practice Wed/Thu". Falls back to `longComment` when the
     * short one is missing; null when neither is present or usable.
     */
    private function extractImpact(array $row): ?string
    {
        $candidates = [
            data_get($row, 'shortComment'),
            data_get($row, 'shortText'),
            data_get($row, 'details.detail'),
            data_get($row, 'details.side'),
            data_get($row, 'longComment'),
        ];

        foreach ($candidates as $raw) {
            if (! is_string($raw)) {
                continue;
            }
            $s = trim($raw);
            if ($s === '') {
                continue;
            }
            // Cap the length so it fits the card. 140 chars is plenty for
            // a headline; anything longer is a full report and belongs in
            // the analysis drawer, not the pill.
            if (mb_strlen($s) > 140) {
                $s = mb_substr($s, 0, 137).'…';
            }

            return $s;
        }

        return null;
    }
}
