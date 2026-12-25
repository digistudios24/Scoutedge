<?php

namespace App\Services\NflTodaySlate;

use App\Dtos\NflAdvancedContext;
use App\Dtos\NflDefenseEpa;
use App\Dtos\NflDefenseProfile;
use App\Dtos\NflRecentForm;
use App\Dtos\NflRedZoneProfile;
use App\Dtos\TdScore;
use App\Dtos\VegasImplied;
use App\Services\Betting\VegasImpliedService;
use App\Services\NflDefenseService;
use App\Services\NflInactivesService;
use App\Services\NflInjuryReportService;
use App\Services\Nfl\NflDefenseEpaService;
use App\Services\Nfl\NflUsageTrendService;
use App\Services\Nfl\NflverseStatsService;
use App\Services\NflRecentFormService;
use App\Services\NflRedZoneService;
use App\Services\Picks\PickInsightService;
use App\Services\Reads\CareerBaselineService;
use App\Services\Reads\ReadGeneratorService;
use App\Services\Scoring\TdScoreService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NflTodaySlateService — assemble the "today's NFL slate" the owner sees on
 * /today for Anytime-TD picks. Mirrors the shape of MLB TodaySlateService so
 * the /today Livewire component (Agent 3) can render both surfaces with the
 * same card structure.
 *
 * Data flow:
 *   1. Day-of-week routing picks the target ESPN kickoff date (Thu / Sun /
 *      Mon, or the next relevant game when the owner previews mid-week).
 *   2. Hit ESPN's public scoreboard endpoint for that date, extract each
 *      event's kickoff time, venue, teams, and (best-effort) favorite hint.
 *   3. For each game: load home + away rosters via Http::pool so both teams
 *      arrive in one round-trip. Filter to skill positions (WR/RB/TE/QB) and
 *      pluck each player's ESPN athlete id.
 *   4. Score every player via TdScoreService::compute() using
 *      NflRecentFormService + NflDefenseService (Agent 1's fetchers). Sort
 *      home + away combined DESC by tdScore.score and keep the top 10 per
 *      game.
 *   5. Flatten every scored player across the full slate and stamp
 *      gold/silver/bronze on the top three. Medals are scarce (three per
 *      slate) so the blade can treat them as a signal.
 *   6. Optional weather summary for outdoor stadiums via Open-Meteo. Domes
 *      / retractables always yield null. Any HTTP failure → null so the card
 *      renders without a weather row.
 *
 * The entire slate is cached 30 minutes per date under an NFL-specific key
 * so repeated /today loads don't re-scan the roster or hit ESPN.
 *
 * All external calls are best-effort. Any failure → the affected game is
 * skipped or its data field goes null. slateFor() NEVER throws upward.
 */
class NflTodaySlateService
{
    private const ESPN_SCOREBOARD = 'https://site.web.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard';

    private const ESPN_ROSTER_BASE = 'https://site.web.api.espn.com/apis/site/v2/sports/football/nfl/teams';

    private const OPEN_METEO_ENDPOINT = 'https://api.open-meteo.com/v1/forecast';

    private const TIMEOUT_SECONDS = 8;

    /** 30 minutes per date. */
    private const CACHE_TTL_SECONDS = 1800;

    /** 24h per team's roster — call-ups / trades are already picked up by players:sync. */
    private const ROSTER_CACHE_TTL_SECONDS = 86400;

    /**
     * Cache-key schema version. BUMP when the slate payload shape changes
     * OR when TdScore / NflDefenseProfile / NflRecentForm gain / rename /
     * remove a property. See MLB TodaySlateService for the pattern.
     */
    private const CACHE_SCHEMA_VERSION = 'v3';

    /** Skill positions considered for anytime-TD scoring. */
    private const SKILL_POSITIONS = ['WR', 'RB', 'TE', 'QB'];

    /**
     * How many players per game to surface (across BOTH teams).
     *
     * Raised from 10 → 24 on 2026-10-04 after Zay Flowers (BAL WR1) and
     * the rest of BAL's receiving corps got pushed below the cutoff by
     * TEN's healthier gamelog data. ESPN's gamelog sometimes returns
     * zero events for an entire team's receivers (data lag / ID weirdness),
     * zeroing their recent-form scores → bottom of the game's sort → cut
     * by the top-10 cap even though they're real starters.
     *
     * 24 covers the max roster footprint allowed by the position caps:
     * 12 per team × 2 teams = 24. In practice most games will show 14-18
     * since each team rarely stacks the full cap. User can prop-search any
     * player on either side without the slate hiding them silently.
     */
    private const PLAYERS_PER_GAME = 24;

    /**
     * Teams whose home stadium is domed / retractable — weather fetch is
     * skipped so we never render a bogus reading for an indoor game.
     * Sourced from the strict contract; keep in sync with any venue moves.
     */
    private const DOME_TEAMS = ['DET', 'MIN', 'LV', 'NO', 'HOU', 'ATL', 'ARI', 'IND', 'LAR'];

    /**
     * Outdoor stadium coordinates for Open-Meteo. Teams not in this list get
     * weather_summary = null (fetch skipped as "coords unknown", which the
     * contract folds under "fetch failed"). Domes are excluded by design.
     *
     * @var array<string, array{lat: float, lon: float}>
     */
    private const OUTDOOR_COORDS = [
        'BAL' => ['lat' => 39.278, 'lon' => -76.622],
        'BUF' => ['lat' => 42.774, 'lon' => -78.787],
        'CAR' => ['lat' => 35.226, 'lon' => -80.853],
        'CHI' => ['lat' => 41.862, 'lon' => -87.617],
        'CIN' => ['lat' => 39.095, 'lon' => -84.516],
        'CLE' => ['lat' => 41.506, 'lon' => -81.699],
        'DAL' => ['lat' => 32.748, 'lon' => -97.093],
        'DEN' => ['lat' => 39.744, 'lon' => -105.020],
        'GB'  => ['lat' => 44.501, 'lon' => -88.062],
        'JAX' => ['lat' => 30.324, 'lon' => -81.638],
        'KC'  => ['lat' => 39.049, 'lon' => -94.484],
        'LAC' => ['lat' => 33.953, 'lon' => -118.339],
        'MIA' => ['lat' => 25.958, 'lon' => -80.239],
        'NE'  => ['lat' => 42.091, 'lon' => -71.264],
        'NYG' => ['lat' => 40.813, 'lon' => -74.074],
        'NYJ' => ['lat' => 40.813, 'lon' => -74.074],
        'PHI' => ['lat' => 39.901, 'lon' => -75.168],
        'PIT' => ['lat' => 40.447, 'lon' => -80.016],
        'SEA' => ['lat' => 47.595, 'lon' => -122.331],
        'SF'  => ['lat' => 37.403, 'lon' => -121.970],
        'TB'  => ['lat' => 27.976, 'lon' => -82.503],
        'TEN' => ['lat' => 36.166, 'lon' => -86.771],
        'WSH' => ['lat' => 38.908, 'lon' => -76.864],
    ];

    public function __construct(
        private readonly NflRecentFormService $recentForm,
        private readonly NflDefenseService $defense,
        private readonly TdScoreService $tdScore,
        private readonly NflRedZoneService $redZone,
        private readonly NflInjuryReportService $injuries,
        private readonly NflInactivesService $inactives,
        private readonly VegasImpliedService $vegas,
        private readonly NflUsageTrendService $usageTrend,
        private readonly NflDefenseEpaService $defenseEpa,
        private readonly CareerBaselineService $careerBaseline,
        private readonly ReadGeneratorService $readGenerator,
        private readonly NflverseStatsService $nflverse,
        private readonly PickInsightService $insights,
    ) {
    }

    /**
     * Return the assembled slate for the day the injected clock points at.
     * Whole slate is memoized 30 minutes so repeated visits skip the ESPN
     * scoreboard + roster round-trips.
     *
     * @return array<int, array<string, mixed>>
     */
    public function slateFor(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(config('app.timezone'));
        $target = $this->targetDateFor($now);

        $cacheKey = \App\Support\CacheSchema::key('nfl.slate', $target->format('Ymd'));

        // Only a NON-EMPTY slate is cached. Cache::remember() used to store
        // `[]` for 30 minutes whenever ESPN hiccupped (timeout, 5xx, a
        // roster blip), so one transient failure showed "No games on the
        // NFL slate" for half an hour even on game day.
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        try {
            $slate = $this->buildSlateWithFallback($target, $now);
        } catch (Throwable $e) {
            Log::warning('NflTodaySlateService: slate build failed', [
                'date'  => $target->toDateString(),
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if ($slate !== []) {
            Cache::put($cacheKey, $slate, self::CACHE_TTL_SECONDS);
            Cache::put(\App\Support\CacheSchema::key('nfl.slate.last', $target->format('Ymd')), $slate, 86400 * 2);
        }

        return $slate;
    }

    /**
     * Cache-only read for subscriber surfaces: the current slate if warm
     * (or the last good build for that slate date), never a rebuild.
     *
     * @return array<int, array<string, mixed>>
     */
    public function peek(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now(config('app.timezone'));
        $ymd = $this->targetDateFor($now)->format('Ymd');
        $slate = Cache::get(\App\Support\CacheSchema::key('nfl.slate', $ymd))
            ?? Cache::get(\App\Support\CacheSchema::key('nfl.slate.last', $ymd));

        return is_array($slate) ? $slate : [];
    }

    /**
     * Build the slate for $target; when that day yields no games (bye-week
     * Thursday, off-day routing, ESPN returned nothing for that date) walk
     * forward up to 6 more days and use the first day that has a slate.
     * On a Saturday, today's games are tried first when any kickoff is
     * still ahead (late-season Saturday doubleheaders).
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildSlateWithFallback(CarbonImmutable $target, CarbonImmutable $now): array
    {
        $candidates = [];
        if ((int) $now->dayOfWeek === 6) {
            $candidates[] = $now->startOfDay();
        }
        for ($i = 0; $i <= 6; $i++) {
            $candidates[] = $target->startOfDay()->addDays($i);
        }

        foreach ($candidates as $day) {
            $slate = $this->buildSlate($day, $now);
            if ($slate !== []) {
                return $slate;
            }
        }

        return [];
    }

    /**
     * Return a shallow schedule (teams + kickoff + venue + game-script hint,
     * no roster / scoring / weather fetches) for every NFL game whose kickoff
     * date falls inside the inclusive [$start, $end] window. Reuses the exact
     * ESPN scoreboard parser `slateFor()` uses so a card on /matchups shows
     * the same AWAY @ HOME + kickoff triple as the matching /today card.
     *
     * Fail-soft: a day whose scoreboard HTTP call blows up contributes zero
     * games — never throws upward. Per-date responses ride the normal
     * fetchScheduleFor path, and the aggregated result is memoized under
     * nfl.schedule.v1 for 30 minutes so repeated /matchups loads inside the
     * same half-hour avoid re-hitting ESPN.
     *
     * @return array<int, array<string, mixed>>  one entry per game, in call order
     */
    public function scheduleFor(CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($end->lt($start)) {
            return [];
        }

        $startDay = $start->startOfDay();
        $endDay   = $end->startOfDay();

        $cacheKey = \App\Support\CacheSchema::key(
            'nfl.schedule.v1',
            $startDay->format('Ymd'),
            $endDay->format('Ymd'),
        );

        $cachedSchedule = Cache::get($cacheKey);
        if (is_array($cachedSchedule) && $cachedSchedule !== []) {
            return $cachedSchedule;
        }

        $build = function () use ($startDay, $endDay) {
            $out = [];
            // Walk the window day-by-day. ESPN's scoreboard endpoint is per
            // date; a 7-day window is at most 7 HTTP calls, which the shared
            // 30-minute cache amortizes across every /matchups visit.
            for ($day = $startDay; $day->lte($endDay); $day = $day->addDay()) {
                try {
                    foreach ($this->fetchScheduleFor($day) as $game) {
                        $out[] = $game;
                    }
                } catch (Throwable $e) {
                    Log::warning('NflTodaySlateService::scheduleFor: per-date fetch threw', [
                        'date'  => $day->toDateString(),
                        'error' => $e->getMessage(),
                    ]);
                }
            }
            return $out;
        };

        // Don't cache an empty schedule — a transient ESPN failure would
        // otherwise hide the week's games for 30 minutes.
        $result = $build();
        if ($result !== []) {
            Cache::put($cacheKey, $result, self::CACHE_TTL_SECONDS);
        }

        return $result;
    }

    /**
     * Day-of-week routing.
     *
     *   Any day with games other than Sun / Mon / Thu → today
     *   Thu           → TNF only (today)
     *   Fri / Sat     → next Sunday (preview)
     *   Sun           → Sunday games
     *   Mon           → MNF (today)
     *   Tue / Wed     → upcoming Thursday if any, else next Sunday
     */
    private function targetDateFor(CarbonImmutable $now): CarbonImmutable
    {
        $dow = (int) $now->dayOfWeek; // 0 = Sun, 1 = Mon, ..., 6 = Sat

        // Off-pattern game days (Christmas, Black Friday, late-season
        // Saturdays, international Fridays) are today's slate.
        if (in_array($dow, [2, 3, 5, 6], true) && $this->hasGamesOn($now)) {
            return $now;
        }

        return match ($dow) {
            0 => $now,                                // Sunday
            1 => $now,                                // Monday
            2, 3 => $now->next(CarbonImmutable::THURSDAY),
            4 => $now,                                // Thursday
            5, 6 => $now->next(CarbonImmutable::SUNDAY),
            default => $now,
        };
    }

    /**
     * Whether ESPN lists any NFL game on a date. Cached 6 hours (an empty
     * answer 1 hour) so routing costs one scoreboard call per day.
     */
    private function hasGamesOn(CarbonImmutable $day): bool
    {
        $key = \App\Support\CacheSchema::key('nfl.has_games', $day->format('Ymd'));
        $cached = Cache::get($key);
        if (is_bool($cached)) {
            return $cached;
        }
        $has = $this->fetchScheduleFor($day->startOfDay()) !== [];
        Cache::put($key, $has, $has ? 21600 : 3600);

        return $has;
    }

    /**
     * Fetch the ESPN scoreboard for a specific date and assemble the slate.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildSlate(CarbonImmutable $target, ?CarbonImmutable $now = null): array
    {
        $games = $this->fetchScheduleFor($target);
        if ($games === []) {
            return [];
        }

        // When previewing ahead (Saturday visit), skip a day whose games
        // have all kicked off already so we roll forward to Sunday.
        if ($now !== null && $target->isSameDay($now) && (int) $now->dayOfWeek === 6) {
            $upcoming = array_filter($games, static function ($g) use ($now) {
                $t = ($g['game_date'] ?? '') !== '' && ($g['game_time'] ?? '') !== ''
                    ? CarbonImmutable::parse($g['game_date'].' '.$g['game_time'], config('app.timezone'))
                    : null;
                return $t === null || $t->gt($now);
            });
            if ($upcoming === []) {
                return [];
            }
        }

        // One-shot Vegas map for the whole day. Fail-soft to empty.
        $vegasMap = [];
        try {
            $vegasMap = $this->vegas->forNflDate($target);
        } catch (Throwable $e) {
            Log::warning('NflTodaySlateService: vegas fetch failed', [
                'date'  => $target->toDateString(),
                'error' => $e->getMessage(),
            ]);
        }

        $assembled = [];

        foreach ($games as $game) {
            $built = $this->buildGame($game, $vegasMap);
            if ($built !== null) {
                $assembled[] = $built;
            }
        }

        $this->attachReads($assembled);
        $this->assignMedals($assembled);
        // Historical hit-rate badge — see PickHistoricalRateService
        // docblock. Picks beyond the top-8 pool silently skip.
        app(\App\Services\Backtest\PickHistoricalRateService::class)
            ->attachToSlate($assembled, 'nfl');
        $this->insights->apply($assembled, 'nfl');

        return $assembled;
    }

    /**
     * Attach the two-line Daily Read to the top-5 picks across the slate
     * (ranked by tdScore.score DESC). Mirrors the NHL/NBA/MLB attach shape
     * so the pick card renders the same strip across sports. Fail-soft:
     * career-baseline failures leave the read null and the card silently
     * omits the strip.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function attachReads(array &$slate): void
    {
        $ranked = [];
        $impliedList = [];
        foreach ($slate as $gi => $game) {
            foreach ($game['players'] as $pi => $p) {
                $td = $p['tdScore']['score'] ?? null;
                if (is_numeric($td)) {
                    $ranked[] = ['gi' => $gi, 'pi' => $pi, 'score' => (int) $td];
                }
                if (is_numeric($p['team_implied'] ?? null)) {
                    $impliedList[] = (float) $p['team_implied'];
                }
            }
        }
        if ($ranked === []) {
            return;
        }
        usort($ranked, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $top5 = array_slice($ranked, 0, 5);

        $ids = [];
        $positions = [];
        foreach ($top5 as $r) {
            $id  = $slate[$r['gi']]['players'][$r['pi']]['espn_id'] ?? null;
            $pos = $slate[$r['gi']]['players'][$r['pi']]['position'] ?? null;
            if (is_numeric($id)) {
                $ids[] = (int) $id;
                if (is_string($pos) && $pos !== '') {
                    $positions[(int) $id] = $pos;
                }
            }
        }
        try {
            $this->careerBaseline->warmMany('nfl', $ids, $positions);
        } catch (Throwable $e) {
            Log::info('NflTodaySlate: career-baseline warm failed', ['error' => $e->getMessage()]);
        }

        foreach ($top5 as $r) {
            $gi = $r['gi']; $pi = $r['pi'];
            $player = $slate[$gi]['players'][$pi];
            $game   = $slate[$gi];
            $id     = (int) ($player['espn_id'] ?? 0);
            $career = $id > 0 ? $this->careerBaseline->getCached('nfl', $id) : null;
            $spotTier = $this->readGenerator->slateSpotTier(
                is_numeric($player['team_implied'] ?? null) ? (float) $player['team_implied'] : null,
                $impliedList,
            );
            try {
                $read = $this->readGenerator->generateFor($player, $game, 'nfl', $career, $spotTier);
            } catch (Throwable $e) {
                $read = null;
            }
            if ($read !== null) {
                $slate[$gi]['players'][$pi]['read'] = $read;
            }
        }
    }

    /**
     * Hit ESPN's public scoreboard for the target kickoff date.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchScheduleFor(CarbonImmutable $target): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36')
                ->acceptJson()
                ->get(self::ESPN_SCOREBOARD, [
                    'dates' => $target->format('Ymd'),
                ]);
        } catch (Throwable $e) {
            Log::warning('NflTodaySlateService: scoreboard HTTP failed', [
                'date'  => $target->toDateString(),
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $events = data_get($response->json(), 'events', []);
        if (! is_array($events) || $events === []) {
            return [];
        }

        $out = [];

        foreach ($events as $event) {
            $eventId = data_get($event, 'id');
            $eventId = is_numeric($eventId) ? (int) $eventId : 0;
            if ($eventId <= 0) {
                continue;
            }

            $competition = data_get($event, 'competitions.0');
            if (! is_array($competition)) {
                continue;
            }

            $competitors = data_get($competition, 'competitors', []);
            if (! is_array($competitors) || count($competitors) < 2) {
                continue;
            }

            $home = null;
            $away = null;
            foreach ($competitors as $c) {
                $side = (string) data_get($c, 'homeAway', '');
                if ($side === 'home') {
                    $home = $c;
                } elseif ($side === 'away') {
                    $away = $c;
                }
            }
            if (! is_array($home) || ! is_array($away)) {
                continue;
            }

            $homeCode = strtoupper((string) data_get($home, 'team.abbreviation', ''));
            $awayCode = strtoupper((string) data_get($away, 'team.abbreviation', ''));
            if ($homeCode === '' || $awayCode === '') {
                continue;
            }

            $homeEspnId = data_get($home, 'team.id');
            $awayEspnId = data_get($away, 'team.id');

            // Kickoff — ESPN returns UTC ISO. Convert to ET 24h HH:MM for
            // the display field, and ALSO carry the full ET date (YYYY-
            // MM-DD) so downstream (Today::slateDate) can tell a Friday
            // visit "which day's slate is this really?" instead of
            // assuming today.
            $kickoffIso = (string) data_get($event, 'date', '');
            $gameTime = '';
            $gameDate = '';
            if ($kickoffIso !== '') {
                try {
                    $kickoffEt = CarbonImmutable::parse($kickoffIso)
                        ->setTimezone(config('app.timezone'));
                    $gameTime = $kickoffEt->format('H:i');
                    $gameDate = $kickoffEt->toDateString();
                } catch (Throwable $e) {
                    $gameTime = '';
                    $gameDate = '';
                }
            }

            $venue = (string) data_get($competition, 'venue.fullName', '');

            // Game-script hint — derive from favorite abbreviation when odds
            // are exposed. ESPN carries an `odds` array on the competition;
            // `details` looks like "KC -3.5" so we match the favorite by
            // team code. Absent / unparseable → 'Neutral'.
            $scriptHint = $this->gameScriptHint($competition, $homeCode, $awayCode);

            $out[] = [
                'game_id'            => $eventId,
                'game_time'          => $gameTime,
                'game_date'          => $gameDate,
                'venue'              => $venue,
                'home_team'          => $homeCode,
                'away_team'          => $awayCode,
                'home_team_espn_id'  => is_numeric($homeEspnId) ? (int) $homeEspnId : null,
                'away_team_espn_id'  => is_numeric($awayEspnId) ? (int) $awayEspnId : null,
                'game_script_hint'   => $scriptHint,
            ];
        }

        return $out;
    }

    /**
     * Assemble one game entry, or null when neither roster loads.
     *
     * @param  array<string, mixed>  $game
     * @return array<string, mixed>|null
     */
    /**
     * @param  array<string, VegasImplied>  $vegasMap
     */
    private function buildGame(array $game, array $vegasMap = []): ?array
    {
        $homeCode = (string) $game['home_team'];
        $awayCode = (string) $game['away_team'];
        $vegasKey = strtoupper($awayCode).'@'.strtoupper($homeCode);
        $vegas    = $vegasMap[$vegasKey] ?? null;
        $homeImplied = $vegas?->impliedFor($homeCode, $homeCode, $awayCode);
        $awayImplied = $vegas?->impliedFor($awayCode, $homeCode, $awayCode);

        // Both rosters in one round-trip so a 32-team Sunday still assembles
        // in one HTTP burst per game instead of two.
        $rosters = $this->fetchRostersFor([$homeCode, $awayCode]);
        $homeRoster = $rosters[$homeCode] ?? [];
        $awayRoster = $rosters[$awayCode] ?? [];

        if ($homeRoster === [] && $awayRoster === []) {
            // Silent skip — the whole game can't load a single skill player.
            return null;
        }

        $isIndoor = in_array($homeCode, self::DOME_TEAMS, true);
        $weather = $isIndoor ? null : $this->weatherFor($homeCode, $game);
        $weatherSummary = $weather['summary'] ?? null;

        $scriptHint = (string) ($game['game_script_hint'] ?? 'Neutral');

        // Depth-chart filter: only players who ACTUALLY played recently plus
        // a per-position cap. Filters out 5th-string WRs, backup TEs, third-
        // string RBs — everyone whose weekly snap count is effectively zero.
        $homePool = $this->depthFilterFor($homeRoster);
        $awayPool = $this->depthFilterFor($awayRoster);

        // Pre-warm the usage-trend cache in one pooled round-trip for every
        // skater on this game. Without this, the per-player serial fetch
        // inside scorePlayerFull would fire ~10 serial ESPN gamelog calls per
        // game, stalling a cold NFL slate past the HTTP timeout. The pool
        // mutates the cache; the subsequent single-fetch inside scorePlayerFull
        // then hits the warm value instantly.
        $usagePositionMap = [];
        foreach (array_merge($homePool, $awayPool) as $p) {
            $id  = (int) ($p['espn_id'] ?? 0);
            $pos = strtoupper((string) ($p['position'] ?? ''));
            if ($id > 0 && $pos !== '') {
                $usagePositionMap[$id] = $pos;
            }
        }
        if ($usagePositionMap !== []) {
            try {
                $this->usageTrend->fetchMany($usagePositionMap);
            } catch (Throwable $e) {
                Log::warning('NflTodaySlate: usage-trend pool failed, falling back to serial', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Pre-warm the opponent EPA/play cache for every (opp_team, position)
        // pair on this game in one pass (byteam carries all 32 teams per
        // phase, so this is at most 2 HTTP calls per slate build). The
        // subsequent per-player fetch inside scorePlayerFull then hits the
        // warm value instantly. Mirrors the usage-trend pool pattern.
        $epaPairs = [];
        foreach ($homePool as $p) {
            $pos = strtoupper((string) ($p['position'] ?? ''));
            if ($pos !== '') {
                $epaPairs[] = ['team' => $awayCode, 'position' => $pos];
            }
        }
        foreach ($awayPool as $p) {
            $pos = strtoupper((string) ($p['position'] ?? ''));
            if ($pos !== '') {
                $epaPairs[] = ['team' => $homeCode, 'position' => $pos];
            }
        }
        if ($epaPairs !== []) {
            try {
                $this->defenseEpa->fetchMany($epaPairs);
            } catch (Throwable $e) {
                Log::warning('NflTodaySlate: defense-epa pool failed, falling back to serial', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Pre-fetch this game's per-team status data so we can filter + tag
        // in one pass instead of hitting each service N-times inline. Every
        // call is wrap-safe — a single service failure can't blank the slate.
        $homeInjuries  = $this->safeInjuriesFor($homeCode);
        $awayInjuries  = $this->safeInjuriesFor($awayCode);
        $eventId       = (int) ($game['game_id'] ?? 0);
        $inactivesMap  = [];
        if ($eventId > 0) {
            try {
                $inactivesMap = $this->inactives->getInactivesForEvent($eventId);
            } catch (Throwable $e) {
                Log::info('NflTodaySlate: inactives fetch failed, treating all players as active', [
                    'event' => $eventId,
                    'error' => $e->getMessage(),
                ]);
                $inactivesMap = [];
            }
        }
        $homeInactives = array_flip($inactivesMap[$homeCode] ?? []);
        $awayInactives = array_flip($inactivesMap[$awayCode] ?? []);
        $inactivesConfirmed = $inactivesMap !== [];

        $homeSpread = $vegas?->spread_home;
        $envFor = fn (string $team, string $opp, bool $home, ?float $implied, array $oppInjuries, array $oppInactives, array $ownInjuries, array $ownInactives) => [
            'vacated'   => $this->vacatedFor($team, $ownInjuries, $ownInactives),
            'implied'   => $implied,
            'spread'    => $homeSpread === null ? null : ($home ? $homeSpread : -$homeSpread),
            'wind'      => $weather['wind'] ?? null,
            'precip'    => $weather['precip'] ?? null,
            'dbs_out'   => $this->keyDbsOut($opp, $oppInjuries, $oppInactives),
        ];
        $homeEnv = $envFor($homeCode, $awayCode, true, $homeImplied, $awayInjuries, $awayInactives, $homeInjuries, $homeInactives);
        $awayEnv = $envFor($awayCode, $homeCode, false, $awayImplied, $homeInjuries, $homeInactives, $awayInjuries, $awayInactives);

        // Score every surviving skill player on both teams; keep top-N combined.
        $scored = [];
        foreach ($homePool as $p) {
            $row = $this->scorePlayerFull(
                $p, $homeCode, $awayCode, true, $scriptHint,
                $homeInjuries, $homeInactives, $inactivesConfirmed, $homeEnv,
            );
            if ($row !== null) {
                $scored[] = $row;
            }
        }
        foreach ($awayPool as $p) {
            $row = $this->scorePlayerFull(
                $p, $awayCode, $homeCode, false, $scriptHint,
                $awayInjuries, $awayInactives, $inactivesConfirmed, $awayEnv,
            );
            if ($row !== null) {
                $scored[] = $row;
            }
        }

        // Sort combined DESC by tdScore.score, then take top-N.
        usort($scored, function ($a, $b) {
            $as = (int) ($a['tdScore']['score'] ?? 0);
            $bs = (int) ($b['tdScore']['score'] ?? 0);

            return $bs <=> $as;
        });

        $players = array_slice($scored, 0, self::PLAYERS_PER_GAME);

        // Stamp per-player team_implied from vegas map (same mechanic as MLB).
        foreach ($players as &$p) {
            $team = strtoupper((string) ($p['team'] ?? ''));
            $implied = $team === strtoupper($homeCode) ? $homeImplied
                      : ($team === strtoupper($awayCode) ? $awayImplied : null);
            $p['team_implied'] = $implied;
            $p['team_implied_tier'] = VegasImplied::heatTier($implied, 'nfl');
        }
        unset($p);

        return [
            'game_id'            => (int) $game['game_id'],
            'game_time'          => (string) $game['game_time'],
            'game_date'          => (string) ($game['game_date'] ?? ''),
            'venue'              => (string) $game['venue'],
            'home_team'          => $homeCode,
            'away_team'          => $awayCode,
            'home_team_espn_id'  => $game['home_team_espn_id'] ?? null,
            'away_team_espn_id'  => $game['away_team_espn_id'] ?? null,
            'is_indoor'          => $isIndoor,
            'weather_summary'    => $weatherSummary,
            'weather'            => $weather,
            'game_script_hint'   => $scriptHint,
            'vegas_total'        => $vegas?->total,
            'vegas_spread_home'  => $vegas?->spread_home,
            'vegas_home_implied' => $homeImplied,
            'vegas_away_implied' => $awayImplied,
            'players'            => $players,
        ];
    }

    /**
     * scorePlayerFull wraps scorePlayer with injury + inactives handling —
     * drops inactives / OUT / DOUBTFUL / IR / PUP / Suspended, applies the
     * Questionable 0.75x score haircut, and stamps `injury.designation`
     * plus `active_confirmed` onto the payload.
     *
     * @param  array<string, mixed>  $player
     * @param  array<int, \App\Dtos\NflInjuryStatus>  $teamInjuries  keyed by espnId
     * @param  array<int, int>  $inactiveEspnIds  array_flip'd for O(1) lookup
     * @return array<string, mixed>|null
     */
    private function scorePlayerFull(
        array $player,
        string $team,
        string $opponent,
        bool $isHome,
        string $scriptHint,
        array $teamInjuries,
        array $inactiveEspnIds,
        bool $inactivesConfirmed,
        array $env = [],
    ): ?array {
        $espnId = (int) ($player['espn_id'] ?? 0);

        // Sunday inactives — hard drop.
        if ($espnId > 0 && isset($inactiveEspnIds[$espnId])) {
            return null;
        }

        // Injury designation. Empty status object when unknown so downstream
        // logic doesn't have to null-check.
        $status = $teamInjuries[$espnId] ?? null;
        $designation = $status?->designation;
        if (in_array($designation, ['Out', 'Doubtful', 'IR', 'PUP', 'Suspended'], true)) {
            return null;
        }

        $row = $this->scorePlayer($player, $team, $opponent, $isHome, $scriptHint, $env);
        if ($row === null) {
            return null;
        }

        // Q — apply 0.75x haircut. Play probability ~75% per sportsbook pricing.
        if ($designation === 'Questionable' && isset($row['tdScore']['score'])) {
            $before = (int) $row['tdScore']['score'];
            $row['tdScore']['score'] = (int) round($before * 0.75);
            $row['tdScore']['breakdown'][] = [
                'key'    => 'injury_q',
                'kind'   => 'context',
                'label'  => 'Questionable',
                'detail' => 'Injury designation, 0.75x',
                'delta'  => (float) ($row['tdScore']['score'] - $before),
            ];
        }

        // Payload extensions
        $row['injury'] = [
            'designation' => $designation,
            'impact'      => $status?->impact,
        ];
        $row['active_confirmed'] = $inactivesConfirmed && ! isset($inactiveEspnIds[$espnId]);

        return $row;
    }

    /**
     * Fetch a team's injury map with fail-soft: any HTTP or parse error
     * returns an empty array (every player treated as UNKNOWN → no filter,
     * no haircut). Better a noisy slate than a blank one.
     *
     * @return array<int, \App\Dtos\NflInjuryStatus>  keyed by espnId
     */
    private function safeInjuriesFor(string $teamCode): array
    {
        try {
            return $this->injuries->getStatusesForTeam($teamCode);
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Score a single player. Returns the plain-array row the blade consumes,
     * or null when the row can't be built (missing name / position).
     *
     * @param  array<string, mixed>  $player
     * @return array<string, mixed>|null
     */
    private function scorePlayer(
        array $player,
        string $team,
        string $opponent,
        bool $isHome,
        string $scriptHint,
        array $env = [],
    ): ?array {
        $name = (string) ($player['name'] ?? '');
        $position = strtoupper((string) ($player['position'] ?? ''));
        $espnId = isset($player['espn_id']) && is_numeric($player['espn_id'])
            ? (int) $player['espn_id']
            : 0;

        if ($name === '' || ! in_array($position, self::SKILL_POSITIONS, true)) {
            return null;
        }

        // Recent form — Agent 1's fetcher caches per athlete under the hood.
        $recent = null;
        if ($espnId > 0) {
            try {
                $recent = $this->recentForm->getRecentTds($espnId);
            } catch (Throwable $e) {
                $recent = null;
            }
        }

        // Opponent defense at this position — Agent 1's fetcher caches
        // per (team, position) under the hood.
        $opponentDef = null;
        try {
            $opponentDef = $this->defense->getDefenseForPosition($opponent, $position);
        } catch (Throwable $e) {
            $opponentDef = null;
        }

        // Opponent EPA/play vs position — pre-warmed in buildGame() via the
        // defenseEpa pool so this is a cache hit. Fails soft on any issue;
        // the drawer silently drops the "Opponent Defense · EPA" section
        // and the TdScore nudge no-ops.
        $defenseEpaDto = null;
        try {
            $defenseEpaDto = $this->defenseEpa->fetch($opponent, $position);
        } catch (Throwable $e) {
            $defenseEpaDto = null;
        }

        // Season-long red-zone usage from nflverse play-by-play (box-score
        // proxy if that download failed). Null without a sample; the
        // score modifier silently no-ops on null so the row still renders.
        $redZoneProfile = null;
        if ($espnId > 0) {
            try {
                $redZoneProfile = $this->redZone->getProfileFor($espnId);
            } catch (Throwable $e) {
                $redZoneProfile = null;
            }
        }

        $gameScriptFits = $this->gameScriptFits($position, $isHome, $scriptHint);

        $tdScore = null;
        try {
            $tdScore = $this->tdScore->compute(
                position: $position,
                recentForm: $recent instanceof NflRecentForm ? $recent : null,
                opponentDef: $opponentDef instanceof NflDefenseProfile ? $opponentDef : null,
                isHome: $isHome,
                gameScriptFits: $gameScriptFits,
                redZone: $redZoneProfile instanceof NflRedZoneProfile ? $redZoneProfile : null,
                defenseEpa: $defenseEpaDto instanceof NflDefenseEpa ? $defenseEpaDto : null,
                advanced: $this->advancedContext($espnId, $team, $opponent, $env),
            );
        } catch (Throwable $e) {
            $tdScore = null;
        }

        if (! $tdScore instanceof TdScore) {
            return null;
        }

        // Red-zone payload — nullable per-field so the drawer can render
        // partial data. When the whole profile is null (data gap, small
        // sample) each field goes null and the drawer skips the section.
        $redZonePayload = [
            'touches_per_game' => $redZoneProfile?->totalRzTouches,
            'target_share'     => $redZoneProfile?->rzTargetsPerGame,
            'carry_share'      => $redZoneProfile?->rzCarriesPerGame,
            'source'           => $redZoneProfile?->source,
            'xtd_per_game'     => $redZoneProfile instanceof NflRedZoneProfile ? \App\Services\Scoring\TdScoreService::redZoneXtd($redZoneProfile) : null,
            'xtd_share'        => $redZoneProfile?->xtdShare,
            'inside10_per_game'=> $redZoneProfile?->glPerGame,
            'band'             => $redZoneProfile instanceof NflRedZoneProfile ? \App\Services\Scoring\TdScoreService::redZoneBand($position, $redZoneProfile) : null,
        ];

        // Season / rolling snap + target share — cached per (player, pos,
        // year) 6h. The service fails soft to null on any upstream issue
        // so the drawer silently drops the Usage Trend section when the
        // feed is misbehaving.
        $usageTrendDto = null;
        if ($espnId > 0) {
            try {
                $usageTrendDto = $this->usageTrend->fetch($espnId, $position);
            } catch (Throwable $e) {
                $usageTrendDto = null;
            }
        }
        $usageTrendPayload = $usageTrendDto === null ? null : [
            'snap_share_l3'       => $usageTrendDto->snapShareL3,
            'snap_share_season'   => $usageTrendDto->snapShareSeason,
            'target_share_l3'     => $usageTrendDto->targetShareL3,
            'target_share_season' => $usageTrendDto->targetShareSeason,
            'games_sample'        => $usageTrendDto->gamesSample,
        ];

        // Opponent defense EPA — null drops the drawer section. Shape mirrors
        // other NFL payload blocks: scalar fields the blade can read without
        // instanceof checks. The source_label starts with "proxy" today
        // (see NflDefenseEpaService docblock) so the drawer suffixes the
        // eyebrow with " · proxy".
        $defenseEpaPayload = $defenseEpaDto instanceof NflDefenseEpa ? [
            'epa_per_play_vs_position' => $defenseEpaDto->epaPerPlayVsPosition,
            'epa_per_play_league_avg'  => $defenseEpaDto->epaPerPlayLeagueAvg,
            'league_rank'              => $defenseEpaDto->leagueRank,
            'difficulty_tag'           => $defenseEpaDto->difficultyTag,
            'position'                 => $defenseEpaDto->position,
            'source_label'             => $defenseEpaDto->sourceLabel,
        ] : null;

        return [
            'name'         => $name,
            'espn_id'      => $espnId > 0 ? $espnId : null,
            'team'         => $team,
            'position'     => $position,
            'opponent'     => $opponent,
            'is_home'      => $isHome,
            'tdScore'      => $this->tdScorePayload($tdScore),
            'redzone'      => $redZonePayload,
            'usage_trend'  => $usageTrendPayload,
            'defense_epa'  => $defenseEpaPayload,
        ];
    }

    /**
     * @param  array{implied?:?float, spread?:?float, wind?:?float, precip?:?float, dbs_out?:int}  $env
     */
    private function advancedContext(int $espnId, string $team, string $opponent, array $env): NflAdvancedContext
    {
        $p = $espnId > 0 ? $this->nflverse->player($espnId) : null;
        $t = $this->nflverse->team($team);
        $o = $this->nflverse->team($opponent);

        return new NflAdvancedContext(
            gamesPlayed:       $p['gp'] ?? null,
            wopr:              $p['wopr'] ?? null,
            targetShare:       $p['tgt_share'] ?? null,
            targetShareL3:     $p['tgt_share_l3'] ?? null,
            carryShare:        $p['carry_share'] ?? null,
            carryShareL3:      $p['carry_share_l3'] ?? null,
            oppShare:          $p['opp_share'] ?? null,
            oppShareL3:        $p['opp_share_l3'] ?? null,
            adot:              $p['adot'] ?? null,
            targetsPerGame:    $p['targets_per_game'] ?? null,
            teamPlaysPerGame:  $t['plays_per_game'] ?? null,
            oppPlaysPerGame:   $o['plays_per_game'] ?? null,
            teamRushEpa:       $t['rush_epa'] ?? null,
            oppRushEpaAllowed: $o['rush_epa_allowed'] ?? null,
            teamImpliedPoints: $env['implied'] ?? null,
            teamSpread:        $env['spread'] ?? null,
            windMph:           $env['wind'] ?? null,
            precipMm:          $env['precip'] ?? null,
            oppKeyDbsOut:      (int) ($env['dbs_out'] ?? 0),
            league:            $this->nflverse->league(),
            vacatedTargetShare: (float) ($env['vacated']['gains'][$espnId]['targets'] ?? 0.0),
            vacatedCarryShare:  (float) ($env['vacated']['gains'][$espnId]['carries'] ?? 0.0),
            vacatedFrom:        implode(', ', array_filter($env['vacated']['out'] ?? [])),
        );
    }

    /**
     * Work this team's absent skill players leave behind and who inherits
     * it (see NflverseStatsService::vacatedOpportunity). Out = game-day
     * inactive or listed Out / Doubtful / IR / PUP / Suspended.
     *
     * @param  array<int, \App\Dtos\NflInjuryStatus>  $injuries
     * @param  array<int, int>  $inactives  array_flip'd espn ids
     * @return array{gains: array<int, array{targets: float, carries: float}>, out: array<int, string>}
     */
    private function vacatedFor(string $team, array $injuries, array $inactives): array
    {
        try {
            return $this->nflverse->vacatedOpportunity($team, static fn (int $id): bool => isset($inactives[$id])
                || in_array($injuries[$id]->designation ?? null, ['Out', 'Doubtful', 'IR', 'PUP', 'Suspended'], true));
        } catch (Throwable $e) {
            Log::info('NflTodaySlate: vacated opportunity failed', ['team' => $team, 'error' => $e->getMessage()]);
            return ['gains' => [], 'out' => []];
        }
    }

    /**
     * Regular defensive backs on `$team` who are out (injury report or
     * game-day inactive).
     *
     * @param  array<int, \App\Dtos\NflInjuryStatus>  $injuries
     * @param  array<int, int>  $inactives  array_flip'd espn ids
     */
    private function keyDbsOut(string $team, array $injuries, array $inactives): int
    {
        $out = 0;
        foreach ($this->nflverse->keyDefensiveBacks($team) as $id) {
            $designation = $injuries[$id]->designation ?? null;
            if (isset($inactives[$id]) || in_array($designation, ['Out', 'Doubtful', 'IR', 'PUP', 'Suspended'], true)) {
                $out++;
            }
        }
        return $out;
    }

    /**
     * Rough game-script proxy — WR/TE benefit when their team is a home
     * underdog (playing from behind = more pass volume); RB benefits when
     * their team is a home favorite (grinding out clock = more goal-line
     * touches). Everyone else gets false. Populates true only when the
     * script hint is meaningful — a plain 'Neutral' game keeps everyone
     * false.
     */
    private function gameScriptFits(string $position, bool $isHome, string $scriptHint): bool
    {
        if (! $isHome) {
            return false;
        }

        if (in_array($position, ['WR', 'TE'], true)) {
            return $scriptHint === 'Away favored';
        }
        if ($position === 'RB') {
            return $scriptHint === 'Home favored';
        }

        return false;
    }

    /**
     * Fetch both rosters in a single Http::pool round-trip. Each team is
     * cached 24h to keep the ESPN roster surface off the hot path.
     *
     * @param  array<int, string>  $teamCodes
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function fetchRostersFor(array $teamCodes): array
    {
        $result = [];
        $need = [];

        foreach ($teamCodes as $code) {
            $code = strtoupper((string) $code);
            $cacheKey = \App\Support\CacheSchema::key('nfl.roster', $code);
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && $cached !== []) {
                $result[$code] = $cached;
                continue;
            }
            $need[] = $code;
        }

        if ($need === []) {
            return $result;
        }

        try {
            /** @var array<string, Response|Throwable> $responses */
            $responses = Http::pool(function (Pool $pool) use ($need) {
                $requests = [];
                foreach ($need as $code) {
                    $requests[] = $pool->as('roster:'.$code)
                        ->withUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36')
                        ->timeout(self::TIMEOUT_SECONDS)
                        ->acceptJson()
                        ->get(self::ESPN_ROSTER_BASE.'/'.strtolower($code).'/roster');
                }

                return $requests;
            });
        } catch (Throwable $e) {
            Log::warning('NflTodaySlateService: roster pool HTTP failed', [
                'teams' => $need,
                'error' => $e->getMessage(),
            ]);

            foreach ($need as $code) {
                $result[$code] = [];
            }

            return $result;
        }

        foreach ($need as $code) {
            $resp = $responses['roster:'.$code] ?? null;
            $players = [];
            if ($resp instanceof Response && $resp->successful()) {
                $players = $this->parseRoster($resp->json(), $code);
            }
            $result[$code] = $players;
            // Never cache an empty roster: a single failed ESPN call used to
            // poison the team for 24h, which skipped every game it was in.
            if ($players !== []) {
                Cache::put(\App\Support\CacheSchema::key('nfl.roster', $code), $players, self::ROSTER_CACHE_TTL_SECONDS);
            }
        }

        return $result;
    }

    /**
     * Parse an ESPN team roster payload into a flat list of skill-position
     * players with ESPN athlete ids. Handles the two common shapes: a top-
     * level `athletes` list, or the grouped shape where `athletes` is a
     * list of position groups each with an `items` array.
     *
     * @param  mixed  $json
     * @return array<int, array<string, mixed>>
     */
    private function parseRoster(mixed $json, string $team): array
    {
        $out = [];

        $athletes = data_get($json, 'athletes', []);
        if (! is_array($athletes)) {
            return $out;
        }

        // Grouped shape: [ { position: 'offense', items: [ ... ] }, ... ]
        $flat = [];
        if (isset($athletes[0]) && is_array($athletes[0]) && isset($athletes[0]['items'])) {
            foreach ($athletes as $group) {
                $items = data_get($group, 'items', []);
                if (is_array($items)) {
                    foreach ($items as $a) {
                        $flat[] = $a;
                    }
                }
            }
        } else {
            $flat = $athletes;
        }

        foreach ($flat as $a) {
            if (! is_array($a)) {
                continue;
            }
            $espnId = data_get($a, 'id');
            $espnId = is_numeric($espnId) ? (int) $espnId : 0;
            $name = (string) (data_get($a, 'displayName') ?? data_get($a, 'fullName') ?? '');
            $pos = strtoupper((string) (data_get($a, 'position.abbreviation') ?? data_get($a, 'position.name') ?? ''));

            if ($name === '' || $espnId <= 0) {
                continue;
            }
            if (! in_array($pos, self::SKILL_POSITIONS, true)) {
                continue;
            }

            // ---- Active-status filter -----------------------------------
            // ESPN's roster payload includes practice-squad, IR, PUP, and
            // suspended players alongside the active 53. We only want the
            // gameday roster. ESPN exposes the state via either an
            // `active` boolean OR a `status.type` string ("Active" |
            // "Injured Reserve" | "Practice Squad" | "Suspended" | ...).
            // Different endpoints ship different shapes — handle both,
            // and default to KEEP the player when neither field exists so
            // a shape change doesn't accidentally blank the slate.
            $activeFlag = data_get($a, 'active');
            if ($activeFlag === false) {
                continue;
            }
            $rawStatus = data_get($a, 'status.type')
                ?? data_get($a, 'status.name')
                ?? data_get($a, 'status')
                ?? '';
            // `status` can be an object with neither key; casting that array
            // to string throws under Laravel's error handler and blanked
            // the whole slate. Treat non-scalars as "unknown" → keep.
            $statusType = is_scalar($rawStatus) ? strtolower((string) $rawStatus) : '';
            if ($statusType !== '' && ! in_array($statusType, ['active', 'a'], true)) {
                // Explicitly non-active (IR / practice squad / suspended /
                // PUP / NFI / etc.) → drop.
                continue;
            }

            $out[] = [
                'name'     => $name,
                'espn_id'  => $espnId,
                'team'     => $team,
                'position' => $pos,
            ];
        }

        return $out;
    }

    /**
     * Return the given roster limited to skill positions (defensive filter
     * — parseRoster already filters, but a hand-crafted stub in tests may
     * include non-skill rows).
     *
     * @param  array<int, array<string, mixed>>  $roster
     * @return array<int, array<string, mixed>>
     */
    private function skillPlayers(array $roster): array
    {
        $out = [];
        foreach ($roster as $p) {
            if (! is_array($p)) {
                continue;
            }
            $pos = strtoupper((string) ($p['position'] ?? ''));
            if (in_array($pos, self::SKILL_POSITIONS, true)) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /**
     * Per-position cap after the depth filter — only these many players
     * per position survive to the scoring pool.
     *
     * Loosened on 2026-10-04 after prop-betting feedback: the previous
     * caps (QB 1 / RB 2 / WR 3 / TE 1) hid WR2s, committee-RB3s, and
     * goal-line QB2s that bettors actually prop. Current caps let in
     * every realistic scoring-prop target per team while still filtering
     * dead weight (3rd-string TEs, undrafted camp bodies).
     *
     * Trade-off: slate grows from ~7 → ~12 players per team. Top-8
     * podium may dilute slightly, but RUSH_YDS and REC_YDS tabs re-sort
     * on volume so secondary players surface where it counts.
     */
    private const DEPTH_CAP_PER_POSITION = [
        'QB' => 2,
        'RB' => 3,
        'WR' => 5,
        'TE' => 2,
    ];

    /**
     * Minimum games played in the last-3-game window to be considered an
     * actual gameday contributor. A rookie WR5 or a healthy scratch has
     * gamesCounted 0 → dropped from the pool. gamesCounted null means we
     * couldn't fetch — keep them in the pool as a fail-safe.
     *
     * CAVEAT (2026-10-04): ESPN's gamelog sometimes returns a successful
     * response with ZERO events for a team's receivers (data lag, API
     * freshness, or an ID collision we haven't tracked down). On BAL
     * specifically, EVERY receiver — Flowers, Bateman, Likely, Andrews —
     * came back with gamesCounted = 0 even mid-season, dropping all BAL
     * pass-catchers from the slate. Lowered the floor from 1 → 0 so a
     * genuine data-lag team isn't wiped out. The capByPosition sort still
     * ranks by gamesCounted DESC, so real starters with populated gamelog
     * data float to the top of their position bucket; teams with full
     * data-lag fall through to roster-order (depth chart), which is
     * better than returning zero receivers.
     */
    private const DEPTH_MIN_GAMES_COUNTED = 0;

    /**
     * Filter a team's skill players to the actual gameday contributors:
     *
     *   1. Filter to skill positions.
     *   2. For each player, fetch recent form (gamesCounted + tdCount).
     *   3. Drop anyone whose gamesCounted is 0 in the last 3 games — they
     *      aren't seeing snaps. Rookies who literally haven't played and
     *      backups sitting on the bench go here.
     *   4. Sort each position by (gamesCounted DESC, tdCount DESC, name).
     *   5. Cap per position from DEPTH_CAP_PER_POSITION. This drops WR4+,
     *      RB3+, TE2+, QB2+ from consideration.
     *
     * Fail-safe: if NflRecentFormService returns null for every player on
     * a team (their whole endpoint is down), we skip the recency filter
     * entirely and let scoring proceed — better a noisy slate than an
     * empty one. Per-position cap still applies.
     *
     * @param  array<int, array<string, mixed>>  $roster
     * @return array<int, array<string, mixed>>
     */
    private function depthFilterFor(array $roster): array
    {
        $skill = $this->skillPlayers($roster);
        if ($skill === []) {
            return [];
        }

        // Enrich each candidate with recent-form data. Cached per-player 1h
        // so the second slate build within an hour costs nothing extra.
        $enriched = [];
        $anyRecentForm = false;
        foreach ($skill as $p) {
            $espnId = (int) ($p['espn_id'] ?? 0);
            $recent = null;
            if ($espnId > 0) {
                try {
                    $recent = $this->recentForm->getRecentTds($espnId);
                } catch (Throwable $e) {
                    $recent = null;
                }
            }
            if ($recent !== null) {
                $anyRecentForm = true;
            }
            $enriched[] = [
                'player'        => $p,
                'gamesCounted'  => $recent?->gamesCounted ?? null,
                'tdCount'       => $recent?->tdCount ?? null,
            ];
        }

        // Fail-safe: if the whole team's recent-form endpoint blanked, don't
        // filter by recency — just cap by position on the roster order.
        if (! $anyRecentForm) {
            return $this->capByPosition($skill);
        }

        // Drop dead weight: anyone with a confirmed 0-games count over the
        // last 3-week window isn't playing. Keep null-recent-form players
        // (data gap) so we don't accidentally hide someone whose fetch
        // silently failed.
        $active = array_values(array_filter($enriched, static fn ($e) =>
            $e['gamesCounted'] === null
            || (int) $e['gamesCounted'] >= self::DEPTH_MIN_GAMES_COUNTED
        ));

        // Bucket by position, rank within each bucket, cap.
        $byPos = [];
        foreach ($active as $e) {
            $pos = strtoupper((string) ($e['player']['position'] ?? ''));
            $byPos[$pos][] = $e;
        }

        $out = [];
        foreach ($byPos as $pos => $bucket) {
            usort($bucket, static function ($a, $b) {
                // Rank by gamesCounted DESC (real starters top), then TDs
                // DESC (breakout rookies survive), then name for stability.
                $ga = (int) ($a['gamesCounted'] ?? 0);
                $gb = (int) ($b['gamesCounted'] ?? 0);
                if ($ga !== $gb) {
                    return $gb <=> $ga;
                }
                $ta = (int) ($a['tdCount'] ?? 0);
                $tb = (int) ($b['tdCount'] ?? 0);
                if ($ta !== $tb) {
                    return $tb <=> $ta;
                }
                return strcasecmp(
                    (string) ($a['player']['name'] ?? ''),
                    (string) ($b['player']['name'] ?? '')
                );
            });
            $cap = self::DEPTH_CAP_PER_POSITION[$pos] ?? 1;
            foreach (array_slice($bucket, 0, $cap) as $e) {
                $out[] = $e['player'];
            }
        }

        return $out;
    }

    /**
     * Cap the roster by position without any recency filtering — used only
     * as a fail-safe when NflRecentFormService can't return data for any
     * player on the team. Order-preserving so ESPN's implicit roster order
     * (usually starters first) is respected.
     *
     * @param  array<int, array<string, mixed>>  $skill
     * @return array<int, array<string, mixed>>
     */
    private function capByPosition(array $skill): array
    {
        $counts = [];
        $out = [];
        foreach ($skill as $p) {
            $pos = strtoupper((string) ($p['position'] ?? ''));
            $cap = self::DEPTH_CAP_PER_POSITION[$pos] ?? 1;
            $counts[$pos] ??= 0;
            if ($counts[$pos] >= $cap) {
                continue;
            }
            $counts[$pos]++;
            $out[] = $p;
        }
        return $out;
    }

    /**
     * Forecast for the home stadium at the kickoff hour (falls back to
     * current conditions when the kickoff is unknown or past the forecast
     * window). Domes short-circuit before we get here. Any failure → null.
     *
     * @param  array<string, mixed>  $game
     * @return array{summary:string, temp:int, wind:float, precip:?float}|null
     */
    private function weatherFor(string $homeCode, array $game): ?array
    {
        $coords = self::OUTDOOR_COORDS[$homeCode] ?? null;
        if ($coords === null) {
            return null;
        }

        $kickoff = null;
        if (($game['game_date'] ?? '') !== '' && ($game['game_time'] ?? '') !== '') {
            try {
                $kickoff = CarbonImmutable::parse($game['game_date'].' '.$game['game_time'], config('app.timezone'))->utc();
            } catch (Throwable) {
                $kickoff = null;
            }
        }

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::OPEN_METEO_ENDPOINT, [
                    'latitude'         => $coords['lat'],
                    'longitude'        => $coords['lon'],
                    'current'          => 'temperature_2m,wind_speed_10m,wind_direction_10m,precipitation',
                    'hourly'           => 'temperature_2m,wind_speed_10m,wind_direction_10m,precipitation',
                    'forecast_days'    => 16,
                    'timezone'         => 'UTC',
                    'temperature_unit' => 'fahrenheit',
                    'wind_speed_unit'  => 'mph',
                ]);
        } catch (Throwable $e) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->json();
        $reading = is_array($body['current'] ?? null) ? $body['current'] : null;

        $times = data_get($body, 'hourly.time');
        if ($kickoff !== null && is_array($times)) {
            $target = $kickoff->startOfHour()->format('Y-m-d\TH:i');
            $idx = array_search($target, $times, true);
            if ($idx !== false) {
                $reading = [
                    'temperature_2m'     => data_get($body, "hourly.temperature_2m.{$idx}"),
                    'wind_speed_10m'     => data_get($body, "hourly.wind_speed_10m.{$idx}"),
                    'wind_direction_10m' => data_get($body, "hourly.wind_direction_10m.{$idx}"),
                    'precipitation'      => data_get($body, "hourly.precipitation.{$idx}"),
                ];
            }
        }

        if (! is_array($reading)) {
            return null;
        }

        $temp = $reading['temperature_2m'] ?? null;
        $wind = $reading['wind_speed_10m'] ?? null;
        $dir  = $reading['wind_direction_10m'] ?? null;
        $rain = $reading['precipitation'] ?? null;

        if (! is_numeric($temp) || ! is_numeric($wind)) {
            return null;
        }

        $tempF = (int) round((float) $temp);
        $windMph = (int) round((float) $wind);

        // Cardinal direction the wind is coming FROM (Open-Meteo convention).
        $compass = is_numeric($dir) ? $this->compassFor((float) $dir) : '';
        $tail = $compass !== '' ? " out {$compass}" : '';
        $rainTail = is_numeric($rain) && (float) $rain >= 0.5 ? ' · rain' : '';

        return [
            'summary' => "{$tempF}°F · wind {$windMph}mph{$tail}{$rainTail}",
            'temp'    => $tempF,
            'wind'    => (float) $wind,
            'precip'  => is_numeric($rain) ? (float) $rain : null,
        ];
    }

    /**
     * Compass label for a bearing in degrees (0 = N, 90 = E, ...).
     */
    private function compassFor(float $deg): string
    {
        $names = ['N','NE','E','SE','S','SW','W','NW'];
        $idx = (int) floor((($deg % 360 + 360) % 360) / 45.0 + 0.5) % 8;

        return $names[$idx];
    }

    /**
     * Derive the game-script hint from the ESPN odds array when carried.
     * Falls back to 'Neutral' whenever the data is missing / unparseable so
     * downstream code always has a string.
     *
     * @param  array<string, mixed>  $competition
     */
    private function gameScriptHint(array $competition, string $homeCode, string $awayCode): string
    {
        $odds = data_get($competition, 'odds.0');
        if (! is_array($odds)) {
            return 'Neutral';
        }

        // `details` is typically "KC -3.5" — team code + signed spread.
        $details = (string) data_get($odds, 'details', '');
        if ($details !== '') {
            $parts = preg_split('/\s+/', trim($details));
            if (is_array($parts) && count($parts) >= 2) {
                $fav = strtoupper((string) $parts[0]);
                if ($fav === $homeCode) {
                    return 'Home favored';
                }
                if ($fav === $awayCode) {
                    return 'Away favored';
                }
            }
        }

        // Some payloads expose `homeTeamOdds.favorite` boolean.
        $homeFav = data_get($odds, 'homeTeamOdds.favorite');
        $awayFav = data_get($odds, 'awayTeamOdds.favorite');
        if ($homeFav === true) {
            return 'Home favored';
        }
        if ($awayFav === true) {
            return 'Away favored';
        }

        return 'Neutral';
    }

    /**
     * Flatten every scored player across the whole slate and stamp
     * gold/silver/bronze on the top three by tdScore.score. Mutates the
     * slate in place — matches the MLB implementation so Agent 3 can
     * reuse the same medal-render helper.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function assignMedals(array &$slate): void
    {
        $ranked = [];
        foreach ($slate as $gi => $game) {
            foreach ($game['players'] as $pi => $p) {
                $td = $p['tdScore'] ?? null;
                if (! is_array($td) || ! isset($td['score'])) {
                    continue;
                }
                $ranked[] = [
                    'gi'    => $gi,
                    'pi'    => $pi,
                    'score' => (int) $td['score'],
                ];
            }
        }

        if ($ranked === []) {
            return;
        }

        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);

        $medals = ['gold', 'silver', 'bronze'];
        foreach (array_slice($ranked, 0, 3) as $i => $row) {
            $medal = $medals[$i];
            $existing = $slate[$row['gi']]['players'][$row['pi']]['tdScore'] ?? null;
            if (! is_array($existing)) {
                continue;
            }
            $existing['medal'] = $medal;
            $slate[$row['gi']]['players'][$row['pi']]['tdScore'] = $existing;
        }
    }

    /**
     * Serialise a TdScore into the plain-array shape the blade consumes.
     * Medal is left null here — assignMedals() stamps top-three later.
     *
     * @return array{score:int, tier:string, medal:?string, recentTd:?int, opponentDefRank:?int, defenseTag:string, breakdown:array<int, array{label:string, delta:float}>}
     */
    private function tdScorePayload(TdScore $td): array
    {
        return [
            'score'           => $td->score,
            'tier'            => $td->tier,
            'medal'           => $td->medal,
            'recentTd'        => $td->recentTd,
            'opponentDefRank' => $td->opponentDefRank,
            'defenseTag'      => $td->defenseTag,
            'breakdown'       => $td->breakdown,
        ];
    }
}
