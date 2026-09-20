<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\CacheSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * NflInactivesService — pulls the pre-game "inactives" list per NFL team.
 *
 * NFL teams designate up to 7 players inactive for each game (including
 * emergency QBs) ~90 minutes before kickoff. That list is a strict superset
 * of the injury report's OUT designation — it also catches healthy scratches
 * (coach's decision), late-week aggravations, and IR-designated-to-return
 * activations that didn't happen.
 *
 * ScoutEdge already drops OUT / DOUBTFUL / IR / PUP / Suspended players via
 * NflInjuryReportService. This service catches the last-mile: players who
 * looked healthy Friday but showed up on Sunday's inactives list. The MLB
 * analogue is `MlbLineupService` — same intent, different mechanism.
 *
 * When inactives haven't been posted yet (>90 min pre-kickoff, or bye week,
 * or ESPN outage) the service returns an empty array. Callers must treat
 * that as "unknown, don't filter" rather than "everyone active" so a
 * Wednesday preview isn't blank because Sunday's list doesn't exist yet.
 */
class NflInactivesService
{
    /**
     * ESPN event-summary endpoint. When inactives are published they land
     * under competitions[0].competitors[].leaders / notes / inactivePlayers
     * depending on the specific game — the parser tries all common shapes.
     */
    private const ESPN_SUMMARY = 'https://site.api.espn.com/apis/site/v2/sports/football/nfl/summary';

    private const TIMEOUT_SECONDS = 8;

    /** 30 min — inactives are stable once posted, but we want fresh data close to kickoff. */
    private const CACHE_TTL_SECONDS = 1800;

    /**
     * Return the set of ESPN athlete IDs marked inactive for the given
     * ESPN event, keyed by team code. Empty array when inactives haven't
     * been posted yet — callers treat that as "no filter available."
     *
     * @return array<string, array<int>>  ['KC' => [4361307, ...], 'BAL' => [...]]
     */
    public function getInactivesForEvent(int $eventId): array
    {
        if ($eventId <= 0) {
            return [];
        }

        return Cache::remember(
            CacheSchema::key('nfl.inactives.event', $eventId),
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->fetch($eventId)
        );
    }

    /**
     * @return array<string, array<int>>
     */
    private function fetch(int $eventId): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::ESPN_SUMMARY, [
                    'event' => $eventId,
                ]);

            if (! $response->successful()) {
                return [];
            }

            $json = $response->json();
            if (! is_array($json)) {
                return [];
            }

            return $this->parseInactives($json);
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * ESPN's inactives shape varies by season / week / endpoint variant.
     * Try every documented + observed path, keyed by team abbreviation.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, array<int>>
     */
    private function parseInactives(array $json): array
    {
        $out = [];

        // Path 1: gameInfo.inactives → [ { team: { abbreviation: 'KC' }, athletes: [...] }, ... ]
        $groups = data_get($json, 'gameInfo.inactives', []);
        if (is_array($groups)) {
            foreach ($groups as $group) {
                if (! is_array($group)) {
                    continue;
                }
                $code = strtoupper((string) (data_get($group, 'team.abbreviation') ?? ''));
                $athletes = data_get($group, 'athletes', []);
                if ($code === '' || ! is_array($athletes)) {
                    continue;
                }
                foreach ($athletes as $a) {
                    $id = data_get($a, 'athlete.id') ?? data_get($a, 'id');
                    if (is_numeric($id) && (int) $id > 0) {
                        $out[$code][] = (int) $id;
                    }
                }
            }
        }

        // Path 2: header.competitions[0].competitors[].inactivePlayers[].athlete.id
        $competitors = data_get($json, 'header.competitions.0.competitors', []);
        if (is_array($competitors)) {
            foreach ($competitors as $comp) {
                if (! is_array($comp)) {
                    continue;
                }
                $code = strtoupper((string) (data_get($comp, 'team.abbreviation') ?? ''));
                $inactive = data_get($comp, 'inactivePlayers', []);
                if ($code === '' || ! is_array($inactive)) {
                    continue;
                }
                foreach ($inactive as $entry) {
                    $id = data_get($entry, 'athlete.id') ?? data_get($entry, 'id');
                    if (is_numeric($id) && (int) $id > 0) {
                        $out[$code][] = (int) $id;
                    }
                }
            }
        }

        // De-dup each team's list.
        foreach ($out as $code => $ids) {
            $out[$code] = array_values(array_unique($ids));
        }

        return $out;
    }
}
