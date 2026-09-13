<?php

namespace App\Services\Matchup;

use App\Dtos\NbaMatchupContext;
use App\Enums\Sport;
use App\Models\Flag;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NbaMatchupService — builds a compact opponent-context readout for the
 * NBA flag form using ESPN's free public feeds.
 *
 * Design notes:
 *   · Three endpoints, all keyless:
 *       - team schedule    → find the flag-day opponent + back-to-back
 *       - team statistics  → opponent pace + points-allowed (DvP proxy)
 *       - athlete gamelog  → optional off-injury heuristic (only when the
 *                            caller has a resolved ESPN athlete id)
 *   · Any HTTP failure is caught and downgraded to null on that field.
 *     A totally failed schedule fetch (500, timeout) short-circuits to
 *     null; a schedule fetched successfully but empty (preseason, off
 *     day, brand-new team) still yields a partial NbaMatchupContext so
 *     the panel can render its empty-state without disappearing.
 *   · Cached per (team, YYYY-MM-DD) for 6 hours — opponent context does
 *     not change intra-day, and the form is re-opened many times as the
 *     factor checklist is filled in.
 *   · ESPN's free feed does NOT expose a true DvP-by-position number.
 *     We use opp PPG as a defensible proxy so the panel always carries
 *     a signal; the view labels it accordingly.
 */
class NbaMatchupService
{
    private const SCHEDULE_ENDPOINT   = 'https://site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/%s/schedule';
    private const STATISTICS_ENDPOINT = 'https://site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/%s/statistics';
    private const GAMELOG_ENDPOINT    = 'https://site.api.espn.com/apis/site/v2/sports/basketball/nba/athletes/%s/gamelog';

    /** HTTP timeout per upstream call, seconds. */
    private const TIMEOUT_SECONDS = 8;

    /** Cache TTL, seconds (6 hours). */
    private const CACHE_TTL_SECONDS = 21_600;

    /**
     * Timezone the flag_date comparisons use. Matches DB-DESIGN §2 and the
     * FlagFactory convention (America/New_York) so "today" here lines up
     * with the "today" Flag records were stamped with.
     */
    private function tz(): string
    {
        return config('app.timezone') ?? 'America/New_York';
    }

    /**
     * Build the matchup context for an NBA flag.
     *
     * Returns null when the flag is not NBA, has no team code, or the
     * upstream schedule call fails outright. On a successful-but-empty
     * schedule (preseason / off day) it returns a partial context — some
     * fields may be null but the object itself is not.
     */
    public function forFlag(Flag $flag): ?NbaMatchupContext
    {
        $sport = $flag->sport instanceof \BackedEnum
            ? $flag->sport->value
            : (string) $flag->sport;

        if ($sport !== Sport::NBA->value) {
            return null;
        }

        $team = strtolower(trim((string) ($flag->team ?? '')));
        if ($team === '') {
            return null;
        }

        $position = strtoupper(substr((string) ($flag->position ?? ''), 0, 1));

        $flagDate = $flag->flagged_date instanceof \DateTimeInterface
            ? CarbonImmutable::instance($flag->flagged_date)->setTimezone($this->tz())
            : CarbonImmutable::now($this->tz());

        $athleteId = null;
        if (is_array($flag->sport_data) && isset($flag->sport_data['espn_athlete_id'])) {
            $raw = $flag->sport_data['espn_athlete_id'];
            if (is_numeric($raw) && (int) $raw > 0) {
                $athleteId = (int) $raw;
            }
        }

        $cacheKey = sprintf(
            'matchup:nba:%s:%s:%s:%s',
            $team,
            $position ?: '-',
            $flagDate->format('Y-m-d'),
            $athleteId ?? '-',
        );

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($team, $position, $flagDate, $athleteId) {
            return $this->build($team, $position, $flagDate, $athleteId);
        });
    }

    // ---- internals -------------------------------------------------------

    private function build(string $team, string $position, CarbonImmutable $flagDate, ?int $athleteId): ?NbaMatchupContext
    {
        $schedule = $this->fetchSchedule($team);

        // Hard fail on the schedule call → nothing to render. Anything softer
        // (empty events list, missing opponent) still yields a partial DTO.
        if ($schedule === null) {
            return null;
        }

        $events = $this->extractEvents($schedule);

        [$opponentAbbr, $opponentTeamRef] = $this->findOpponent($events, $team, $flagDate);

        $backToBack = $this->detectBackToBack($events, $flagDate);
        $restDays   = $this->computeRestDays($events, $flagDate);

        $opponentPace = null;
        $opponentDvp  = null;
        if ($opponentTeamRef !== null) {
            $stats = $this->fetchTeamStatistics($opponentTeamRef);
            if ($stats !== null) {
                $opponentPace = $this->extractStat($stats, ['pace', 'avgPossessions', 'possessionsPerGame']);
                $opponentDvp  = $this->extractStat($stats, ['avgPointsAgainst', 'avgPointsAllowed', 'pointsAllowedPerGame', 'opponentPointsPerGame']);
            }
        }

        $leagueAvgPace = $this->fetchLeagueAveragePace();

        $offInjury = null;
        if ($athleteId !== null) {
            $offInjury = $this->detectOffInjury($athleteId);
        }

        return new NbaMatchupContext(
            opponent_team_abbr:  $opponentAbbr,
            opponent_dvp_at_pos: $opponentDvp,
            opponent_pace:       $opponentPace,
            league_avg_pace:     $leagueAvgPace,
            rest_days:           $restDays,
            back_to_back:        $backToBack,
            off_injury:          $offInjury,
        );
    }

    /**
     * @return array<string, mixed>|null  raw decoded body, or null on failure
     */
    private function fetchSchedule(string $team): ?array
    {
        $url = sprintf(self::SCHEDULE_ENDPOINT, rawurlencode($team));

        return $this->getJson($url, 'schedule', ['team' => $team]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchTeamStatistics(string $teamRef): ?array
    {
        $url = sprintf(self::STATISTICS_ENDPOINT, rawurlencode($teamRef));

        return $this->getJson($url, 'statistics', ['team' => $teamRef]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchAthleteGamelog(int $athleteId): ?array
    {
        $url = sprintf(self::GAMELOG_ENDPOINT, (string) $athleteId);

        return $this->getJson($url, 'gamelog', ['athlete_id' => $athleteId]);
    }

    /**
     * Shared HTTP helper: try/catch, non-2xx → null, malformed JSON → null.
     * Logs a warning on failure so we can see why the panel came back empty.
     *
     * @param  array<string, mixed>  $logContext
     * @return array<string, mixed>|null
     */
    private function getJson(string $url, string $kind, array $logContext): ?array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get($url);
        } catch (Throwable $e) {
            Log::warning("NbaMatchupService: {$kind} HTTP request failed", $logContext + [
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        if (! $response instanceof Response || ! $response->successful()) {
            Log::warning("NbaMatchupService: {$kind} non-2xx response", $logContext + [
                'status' => $response instanceof Response ? $response->status() : 'n/a',
            ]);
            return null;
        }

        $body = $response->json();

        return is_array($body) ? $body : null;
    }

    /**
     * Flatten ESPN's schedule payload to the events array. ESPN returns
     * either `events` at the top level or under `team.events` depending
     * on which of the two schedule shapes the endpoint served. We tolerate
     * both so a shape shift doesn't blank the whole panel.
     *
     * @param  array<string, mixed>  $body
     * @return array<int, array<string, mixed>>
     */
    private function extractEvents(array $body): array
    {
        $candidates = [
            data_get($body, 'events'),
            data_get($body, 'team.events'),
        ];

        foreach ($candidates as $c) {
            if (is_array($c) && $c !== []) {
                return array_values(array_filter($c, 'is_array'));
            }
        }

        return [];
    }

    /**
     * Find the opponent for the game on $flagDate. Returns [abbr, teamRef]
     * so the caller can hit the team statistics endpoint by whichever
     * identifier ESPN produced (id preferred, abbr as fallback).
     *
     * @param  array<int, array<string, mixed>>  $events
     * @return array{0: ?string, 1: ?string}
     */
    private function findOpponent(array $events, string $ownTeamLower, CarbonImmutable $flagDate): array
    {
        $flagYmd = $flagDate->format('Y-m-d');

        foreach ($events as $event) {
            $when = $this->eventDate($event);
            if ($when === null || $when->format('Y-m-d') !== $flagYmd) {
                continue;
            }

            $competitors = $this->competitors($event);
            foreach ($competitors as $c) {
                $abbr = strtolower((string) data_get($c, 'team.abbreviation', ''));
                if ($abbr === '' || $abbr === $ownTeamLower) {
                    continue;
                }

                $upperAbbr = strtoupper($abbr);
                $teamId    = data_get($c, 'team.id') ?? data_get($c, 'id');
                $ref       = is_numeric($teamId) ? (string) $teamId : $abbr;

                return [$upperAbbr, $ref];
            }
        }

        return [null, null];
    }

    /**
     * True when the team plays on $flagDate AND on the previous calendar
     * day. Missing / empty schedule → false, not null (there is genuinely
     * no back-to-back to speak of).
     *
     * @param  array<int, array<string, mixed>>  $events
     */
    private function detectBackToBack(array $events, CarbonImmutable $flagDate): ?bool
    {
        $todayYmd     = $flagDate->format('Y-m-d');
        $yesterdayYmd = $flagDate->subDay()->format('Y-m-d');

        $playedToday = false;
        $playedYesterday = false;

        foreach ($events as $event) {
            $when = $this->eventDate($event);
            if ($when === null) {
                continue;
            }
            $ymd = $when->format('Y-m-d');
            if ($ymd === $todayYmd)     { $playedToday = true; }
            if ($ymd === $yesterdayYmd) { $playedYesterday = true; }
        }

        if (! $playedToday) {
            // No game today → the back-to-back question is moot.
            return null;
        }

        return $playedToday && $playedYesterday;
    }

    /**
     * Days between $flagDate and the team's most recent PRIOR scheduled
     * game. Null when there's no prior game on the schedule.
     *
     * @param  array<int, array<string, mixed>>  $events
     */
    private function computeRestDays(array $events, CarbonImmutable $flagDate): ?int
    {
        $flagStart = $flagDate->startOfDay();
        $mostRecentPrior = null;

        foreach ($events as $event) {
            $when = $this->eventDate($event);
            if ($when === null) {
                continue;
            }
            $whenStart = $when->startOfDay();
            if ($whenStart->greaterThanOrEqualTo($flagStart)) {
                continue;
            }
            if ($mostRecentPrior === null || $whenStart->greaterThan($mostRecentPrior)) {
                $mostRecentPrior = $whenStart;
            }
        }

        if ($mostRecentPrior === null) {
            return null;
        }

        return (int) $mostRecentPrior->diffInDays($flagStart);
    }

    /**
     * Off-injury heuristic — true when the athlete's most recent gamelog
     * row is a DNP OR minutes played < 15. Null when we can't tell (no
     * gamelog, upstream failure, empty response).
     */
    private function detectOffInjury(int $athleteId): ?bool
    {
        $body = $this->fetchAthleteGamelog($athleteId);
        if ($body === null) {
            return null;
        }

        // ESPN returns games either directly under `events` (keyed by id) or
        // under `seasonTypes.*.categories.*.events`. We take the most recent
        // by explicit gameDate.
        $events = [];
        $top = data_get($body, 'events');
        if (is_array($top)) {
            foreach ($top as $ev) {
                if (is_array($ev)) { $events[] = $ev; }
            }
        }
        $seasonTypes = data_get($body, 'seasonTypes');
        if (is_array($seasonTypes)) {
            foreach ($seasonTypes as $st) {
                $cats = data_get($st, 'categories', []);
                if (! is_array($cats)) { continue; }
                foreach ($cats as $cat) {
                    $catEvents = data_get($cat, 'events', []);
                    if (! is_array($catEvents)) { continue; }
                    foreach ($catEvents as $ev) {
                        if (is_array($ev)) { $events[] = $ev; }
                    }
                }
            }
        }

        if ($events === []) {
            return null;
        }

        usort($events, function ($a, $b) {
            $da = data_get($a, 'gameDate') ?? data_get($a, 'date');
            $db = data_get($b, 'gameDate') ?? data_get($b, 'date');
            return strcmp((string) $db, (string) $da);
        });

        $latest = $events[0];

        // DNP flag — either an explicit boolean or a status label.
        $dnp = data_get($latest, 'dnp');
        if ($dnp === true) {
            return true;
        }
        $status = strtolower((string) (data_get($latest, 'status') ?? data_get($latest, 'note') ?? ''));
        if ($status !== '' && str_contains($status, 'dnp')) {
            return true;
        }

        // Minutes played — accept either a top-level `minutes` field or a
        // stats array indexed by our expected order.
        $minutes = data_get($latest, 'minutes');
        if (! is_numeric($minutes)) {
            $stats = data_get($latest, 'stats');
            if (is_array($stats) && isset($stats[0]) && is_numeric($stats[0])) {
                $minutes = $stats[0];
            }
        }

        if (is_numeric($minutes)) {
            return ((float) $minutes) < 15.0;
        }

        return null;
    }

    /**
     * League-average pace. ESPN's team-stats feed does not expose a
     * single league-avg field on the team endpoint, and computing one by
     * fanning out to all 30 teams every request is not worth the burn.
     * Returning null lets the view degrade to "show pace value only"
     * during preseason; a real league average is set by callers that
     * want to override (subclass or feature flag).
     */
    protected function fetchLeagueAveragePace(): ?float
    {
        return null;
    }

    /**
     * Depth-first search through an ESPN "categories → stats" tree for
     * the first entry whose `name` matches any of $names. Returns the
     * stat's numeric value (float) or null.
     *
     * @param  array<string, mixed>  $body
     * @param  array<int, string>    $names  in preference order
     */
    private function extractStat(array $body, array $names): ?float
    {
        $categories = data_get($body, 'results.stats.categories')
            ?? data_get($body, 'stats.categories')
            ?? data_get($body, 'categories')
            ?? [];

        if (! is_array($categories)) {
            return null;
        }

        $lower = array_map('strtolower', $names);

        foreach ($categories as $cat) {
            $stats = data_get($cat, 'stats', []);
            if (! is_array($stats)) {
                continue;
            }
            foreach ($stats as $s) {
                $n = strtolower((string) data_get($s, 'name', ''));
                if ($n === '' || ! in_array($n, $lower, true)) {
                    continue;
                }
                $v = data_get($s, 'value');
                if (is_numeric($v)) {
                    return (float) $v;
                }
                $display = data_get($s, 'displayValue');
                if (is_numeric($display)) {
                    return (float) $display;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function eventDate(array $event): ?CarbonImmutable
    {
        $raw = data_get($event, 'date')
            ?? data_get($event, 'gameDate')
            ?? data_get($event, 'competitions.0.date');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw)->setTimezone($this->tz());
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<int, array<string, mixed>>
     */
    private function competitors(array $event): array
    {
        $c = data_get($event, 'competitions.0.competitors', []);
        if (! is_array($c)) {
            return [];
        }
        return array_values(array_filter($c, 'is_array'));
    }
}
