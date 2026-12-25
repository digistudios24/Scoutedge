<?php

declare(strict_types=1);

namespace App\Services\NhlTodaySlate;

use App\Dtos\GoalieContext;
use App\Dtos\NhlAdvancedContext;
use App\Dtos\NhlLineChemistry;
use App\Dtos\NhlPowerPlayUnits;
use App\Dtos\SkaterProfile;
use App\Dtos\VegasImplied;
use App\Services\Betting\VegasImpliedService;
use App\Services\Nhl\MoneyPuckService;
use App\Services\Nhl\NhlInjuryService;
use App\Services\Nhl\NhlRecentChancesService;
use App\Services\Nhl\NhlUsageService;
use App\Services\Nhl\NhlLineChemistryService;
use App\Services\Nhl\NhlPowerPlayUnitsService;
use App\Services\NhlRecentFormService;
use App\Services\Picks\PickInsightService;
use App\Services\Reads\CareerBaselineService;
use App\Services\Reads\ReadGeneratorService;
use App\Services\Scoring\GoalScoreService;
use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NhlTodaySlateService — assemble the "today's NHL slate" the owner
 * sees on /today for Anytime-Goal picks. Parallels the MLB and NFL
 * services in shape so the Livewire Today component can render the
 * three sports with the same card structure.
 *
 * Data flow:
 *   1. Hit NHL's public api-web.nhle.com schedule for the target date
 *      (today, or the next game day when today has no games — mirrors
 *      NFL's weekday roll-forward since NHL plays most nights but not
 *      every one).
 *   2. For each game, Http::pool both teams' current rosters in one
 *      round-trip. Filter to skaters (position != G). Pluck playerId
 *      + name + position.
 *   3. For each skater, pull season stats via player landing endpoint
 *      — goals, shots, PP time — in a batched pool. 24h cache per
 *      player; those season numbers barely move within a day.
 *   4. Determine opposing goalie starter per side. NHL starters are
 *      posted ~2-3h before puck drop; absence falls back to the
 *      previous game's starter.
 *   5. Score every surviving skater via GoalScoreService. Sort home +
 *      away combined DESC, take top-N per game.
 *   6. Stamp Vegas-implied team goals + heat tier onto each player
 *      so the pick card can render the same chip MLB + NFL carry.
 *
 * Cache: 2 hours per date. NHL lineups move less than MLB (no
 * 60-min-before-first-pitch surprises) so a longer TTL is safe.
 *
 * All external calls are best-effort. Any failure → the affected
 * game is skipped or data field goes null. slateFor() never throws
 * upward.
 */
class NhlTodaySlateService
{
    private const SCHEDULE_URL  = 'https://api-web.nhle.com/v1/schedule';
    private const ROSTER_URL    = 'https://api-web.nhle.com/v1/roster';
    private const PLAYER_URL    = 'https://api-web.nhle.com/v1/player';
    private const TIMEOUT       = 8;

    /** 2 hours per date. */
    private const CACHE_TTL     = 7200;
    private const ROSTER_TTL    = 86400;
    private const PLAYER_TTL    = 86400;

    /** Skater positions scored for anytime-goal props. Goalies filtered. */
    private const SKATER_POS    = ['C', 'L', 'R', 'D'];

    /** Top-N skaters surfaced per game. */
    private const PLAYERS_PER_GAME = 6;

    public function __construct(
        private readonly GoalScoreService $goalScore,
        private readonly VegasImpliedService $vegas,
        private readonly NhlRecentFormService $recentForm,
        private readonly NhlLineChemistryService $lineChemistry,
        private readonly NhlPowerPlayUnitsService $powerPlayUnits,
        private readonly CareerBaselineService $careerBaseline,
        private readonly ReadGeneratorService $readGenerator,
        private readonly MoneyPuckService $moneyPuck,
        private readonly PickInsightService $insights,
        private readonly NhlInjuryService $injuries,
        private readonly NhlUsageService $usage,
        private readonly NhlRecentChancesService $chanceForm,
    ) {}

    /**
     * Return the slate for the target date (defaults to today). Cached
     * 2 hours per date so repeated /today loads don't re-fetch.
     *
     * @return array<int, array<string, mixed>>
     */
    public function slateFor(?CarbonImmutable $now = null): array
    {
        $tz = config('app.timezone');
        $target = $now ?? CarbonImmutable::now($tz);
        $dateStr = $target->toDateString();

        $cacheKey = CacheSchema::key('nhl.today_slate', $dateStr);

        $slate = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($target, $dateStr) {
            try {
                $built = $this->buildSlate($target);
                if ($built !== []) {
                    // Last good slate for the day, read by peek() so the
                    // subscriber page never waits on a rebuild.
                    Cache::put(CacheSchema::key('nhl.today_slate.last', $dateStr), $built, 86400);
                }
                return $built;
            } catch (Throwable $e) {
                Log::warning('NhlTodaySlateService: buildSlate failed', [
                    'date'  => $target->toDateString(),
                    'error' => $e->getMessage(),
                ]);
                return [];
            }
        });

        return $this->dropNewlyOut($slate);
    }

    /**
     * Cache-only read for subscriber surfaces: today's slate if it is warm
     * (or the last good build from earlier today), never a rebuild. Returns
     * [] when nothing has been built yet; the scheduler keeps it warm.
     *
     * @return array<int, array<string, mixed>>
     */
    public function peek(?CarbonImmutable $now = null): array
    {
        $dateStr = ($now ?? CarbonImmutable::now(config('app.timezone')))->toDateString();
        $slate = Cache::get(CacheSchema::key('nhl.today_slate', $dateStr))
            ?? Cache::get(CacheSchema::key('nhl.today_slate.last', $dateStr));

        return is_array($slate) && $slate !== [] ? $this->dropNewlyOut($slate) : [];
    }

    /**
     * The slate is cached for two hours but injuries land all day. Re-check
     * every served slate against the 30-minute injury map and re-rank the
     * insights (Lock, best legs) if anyone was pulled.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<string, mixed>>
     */
    private function dropNewlyOut(array $slate): array
    {
        $dropped = false;
        foreach ($slate as $gi => $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            $kept = array_values(array_filter($players, function ($p) use (&$dropped) {
                $out = is_array($p) && $this->injuries->isOut((string) ($p['team'] ?? ''), (string) ($p['name'] ?? ''));
                $dropped = $dropped || $out;
                return ! $out;
            }));
            $slate[$gi]['players'] = $kept;
        }
        if ($dropped) {
            $this->insights->apply($slate, 'nhl');
        }
        return $slate;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildSlate(CarbonImmutable $target): array
    {
        $games = $this->fetchSchedule($target);
        if ($games === []) {
            return [];
        }

        // Vegas map for implied-goal context on each player card.
        $vegasMap = [];
        try {
            $vegasMap = $this->vegas->forNhlDate($target);
        } catch (Throwable $e) {
            Log::warning('NhlTodaySlateService: vegas fetch failed', [
                'date'  => $target->toDateString(),
                'error' => $e->getMessage(),
            ]);
        }

        // Yesterday's goalie-appearance set — a flat set of NHL player ids
        // that started OR appeared in a game the prior calendar day.
        // Shared across every game in the slate; pulled once per slate
        // build so no extra HTTP cost per team.
        $yesterdayGoalieIds = $this->fetchYesterdayGoalieIds($target->subDay());
        $yesterdayTeams = $this->fetchYesterdayTeams($target->subDay());

        $assembled = [];
        foreach ($games as $game) {
            $built = $this->buildGame($game, $vegasMap, $yesterdayGoalieIds, $yesterdayTeams);
            if ($built !== null) {
                $assembled[] = $built;
            }
        }

        $this->attachReads($assembled);
        $this->assignMedals($assembled);
        // Historical hit-rate badge — see PickHistoricalRateService.
        app(\App\Services\Backtest\PickHistoricalRateService::class)
            ->attachToSlate($assembled, 'nhl');
        $this->insights->apply($assembled, 'nhl');
        return $assembled;
    }

    /**
     * Attach a two-line "The Read" strip to the top-5 picks across the
     * whole slate (ranked by goalScore.score DESC). Pre-warms the career
     * baselines for every surviving player in one pooled pass so the hot
     * read path never issues HTTP. Fails soft — a missing career entry
     * yields a null read and the card silently omits the strip.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function attachReads(array &$slate): void
    {
        // Rank every scored skater across the slate.
        $ranked = [];
        $impliedList = [];
        foreach ($slate as $gi => $game) {
            foreach ($game['players'] as $pi => $p) {
                $s = $p['goalScore']['score'] ?? null;
                if (is_numeric($s)) {
                    $ranked[] = ['gi' => $gi, 'pi' => $pi, 'score' => (int) $s];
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

        // Pre-warm every top-5 player's career baseline in one pool.
        $ids = [];
        foreach ($top5 as $r) {
            $id = $slate[$r['gi']]['players'][$r['pi']]['nhl_id'] ?? null;
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        try {
            $this->careerBaseline->warmMany('nhl', $ids);
        } catch (Throwable $e) {
            Log::info('NhlTodaySlate: career-baseline warm failed', ['error' => $e->getMessage()]);
        }

        foreach ($top5 as $r) {
            $gi = $r['gi']; $pi = $r['pi'];
            $player = $slate[$gi]['players'][$pi];
            $game   = $slate[$gi];
            $id     = (int) ($player['nhl_id'] ?? 0);
            $career = $id > 0 ? $this->careerBaseline->getCached('nhl', $id) : null;
            $spotTier = $this->readGenerator->slateSpotTier(
                is_numeric($player['team_implied'] ?? null) ? (float) $player['team_implied'] : null,
                $impliedList,
            );
            try {
                $read = $this->readGenerator->generateFor($player, $game, 'nhl', $career, $spotTier);
            } catch (Throwable $e) {
                $read = null;
            }
            if ($read !== null) {
                $slate[$gi]['players'][$pi]['read'] = $read;
            }
        }
    }

    /**
     * Pull the set of goalie player-ids that appeared in a game
     * yesterday. Used to flip GoalieContext::isBackToBack on tonight's
     * probable starter.
     *
     * NHL's `/schedule/{date}` surface for completed games includes
     * `winningGoalie` and `losingGoalie` blocks on each game. Both
     * carry a `playerId` field — we union them into a flat set. Any
     * schedule failure degrades to an empty set (b2b flag stays null)
     * rather than throwing.
     *
     * @return array<int, true>  Keyed set for O(1) membership.
     */
    private function fetchYesterdayGoalieIds(CarbonImmutable $date): array
    {
        $key = CacheSchema::key('nhl.yesterday_goalies', $date->toDateString());
        return Cache::remember($key, self::CACHE_TTL, function () use ($date) {
            try {
                $response = Http::timeout(self::TIMEOUT)
                    ->acceptJson()
                    ->get(self::SCHEDULE_URL.'/'.$date->toDateString());
            } catch (Throwable $e) {
                Log::info('NhlTodaySlateService: yesterday schedule HTTP failed', [
                    'date'  => $date->toDateString(),
                    'error' => $e->getMessage(),
                ]);
                return [];
            }

            if (! $response->successful()) {
                return [];
            }

            $body = $response->json();
            if (! is_array($body)) {
                return [];
            }

            $ids = [];
            foreach ($body['gameWeek'] ?? [] as $day) {
                if (($day['date'] ?? null) !== $date->toDateString()) {
                    continue;
                }
                foreach ($day['games'] ?? [] as $game) {
                    foreach (['winningGoalie', 'losingGoalie'] as $slot) {
                        $pid = (int) ($game[$slot]['playerId'] ?? 0);
                        if ($pid > 0) {
                            $ids[$pid] = true;
                        }
                    }
                }
                break;
            }
            return $ids;
        });
    }

    /**
     * Team codes that played on the given date, for skater fatigue.
     * Fail-soft to an empty set (no fatigue rows).
     *
     * @return array<string, true>
     */
    private function fetchYesterdayTeams(CarbonImmutable $date): array
    {
        $key = CacheSchema::key('nhl.yesterday_teams', $date->toDateString());
        return Cache::remember($key, self::CACHE_TTL, function () use ($date) {
            try {
                $response = Http::timeout(self::TIMEOUT)
                    ->acceptJson()
                    ->get(self::SCHEDULE_URL.'/'.$date->toDateString());
            } catch (Throwable) {
                return [];
            }
            if (! $response->successful()) {
                return [];
            }
            $teams = [];
            foreach ($response->json('gameWeek') ?? [] as $day) {
                if (($day['date'] ?? null) !== $date->toDateString()) {
                    continue;
                }
                foreach ($day['games'] ?? [] as $game) {
                    foreach (['homeTeam', 'awayTeam'] as $side) {
                        $code = strtoupper((string) ($game[$side]['abbrev'] ?? ''));
                        if ($code !== '') {
                            $teams[$code] = true;
                        }
                    }
                }
                break;
            }
            return $teams;
        });
    }

    /**
     * Fetch today's NHL schedule from api-web.nhle.com/schedule/{date}.
     * Roll forward through the next 3 days when today is empty — NHL
     * has off-days but every team plays within a 48-72h window.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchSchedule(CarbonImmutable $target): array
    {
        for ($dayOffset = 0; $dayOffset <= 3; $dayOffset++) {
            $tryDate = $target->addDays($dayOffset);
            $out = $this->fetchScheduleFor($tryDate);
            if ($out !== []) {
                return $out;
            }
        }
        return [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchScheduleFor(CarbonImmutable $date): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->get(self::SCHEDULE_URL.'/'.$date->toDateString());
        } catch (Throwable $e) {
            Log::info('NhlTodaySlateService: schedule HTTP failed', [
                'date'  => $date->toDateString(),
                'error' => $e->getMessage(),
            ]);
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $body = $response->json();
        if (! is_array($body)) {
            return [];
        }

        $out = [];
        $gameWeek = $body['gameWeek'] ?? [];
        foreach ($gameWeek as $day) {
            if (($day['date'] ?? null) !== $date->toDateString()) {
                continue;
            }
            foreach ($day['games'] ?? [] as $game) {
                $homeCode = (string) ($game['homeTeam']['abbrev'] ?? '');
                $awayCode = (string) ($game['awayTeam']['abbrev'] ?? '');
                if ($homeCode === '' || $awayCode === '') {
                    continue;
                }
                $tz = config('app.timezone');
                $kickoffUtc = (string) ($game['startTimeUTC'] ?? '');
                $gameTime = '';
                $gameDate = $date->toDateString();
                if ($kickoffUtc !== '') {
                    try {
                        $kickoffEt = CarbonImmutable::parse($kickoffUtc)->setTimezone($tz);
                        $gameTime = $kickoffEt->format('H:i');
                        $gameDate = $kickoffEt->toDateString();
                    } catch (Throwable) {
                        // keep defaults
                    }
                }
                $out[] = [
                    'game_id'    => (int) ($game['id'] ?? 0),
                    'game_time'  => $gameTime,
                    'game_date'  => $gameDate,
                    'home_team'  => $homeCode,
                    'away_team'  => $awayCode,
                    'venue'      => (string) ($game['venue']['default'] ?? ''),
                ];
            }
            break;
        }

        return $out;
    }

    /**
     * Fetch a team's current roster from api-web.nhle.com/roster/{team}/current.
     * 24h cache — call-ups and recalls run on a slower cadence than
     * MLB daily lineup swings.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchRoster(string $teamCode): array
    {
        $key = CacheSchema::key('nhl.roster', strtoupper($teamCode));
        return Cache::remember($key, self::ROSTER_TTL, function () use ($teamCode) {
            try {
                $response = Http::timeout(self::TIMEOUT)
                    ->acceptJson()
                    ->get(self::ROSTER_URL.'/'.strtoupper($teamCode).'/current');
            } catch (Throwable $e) {
                Log::info('NhlTodaySlateService: roster HTTP failed', [
                    'team'  => $teamCode,
                    'error' => $e->getMessage(),
                ]);
                return [];
            }

            if (! $response->successful()) {
                return [];
            }

            $body = $response->json();
            if (! is_array($body)) {
                return [];
            }

            $skaters = [];
            foreach (['forwards', 'defensemen'] as $group) {
                foreach ($body[$group] ?? [] as $p) {
                    $pos = (string) ($p['positionCode'] ?? '');
                    if (! in_array($pos, self::SKATER_POS, true)) {
                        continue;
                    }
                    $id = (int) ($p['id'] ?? 0);
                    if ($id <= 0) {
                        continue;
                    }
                    $first = (string) ($p['firstName']['default'] ?? '');
                    $last  = (string) ($p['lastName']['default'] ?? '');
                    $skaters[] = [
                        'nhl_id'   => $id,
                        'name'     => trim($first.' '.$last),
                        'position' => $pos,
                        'team'     => strtoupper($teamCode),
                    ];
                }
            }

            // Starting goalie — nhle returns goalies in roster.
            $goalies = [];
            foreach ($body['goalies'] ?? [] as $g) {
                $id = (int) ($g['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $goalies[] = [
                    'nhl_id' => $id,
                    'name'   => trim((string) ($g['firstName']['default'] ?? '').' '.(string) ($g['lastName']['default'] ?? '')),
                ];
            }

            return ['skaters' => $skaters, 'goalies' => $goalies];
        });
    }

    /**
     * Build a single game — scores every skater on both teams and
     * returns the top-N combined. Null when neither roster loads.
     *
     * @param  array<string, VegasImplied>  $vegasMap
     * @param  array<int, true>             $yesterdayGoalieIds
     * @param  array<string, true>          $yesterdayTeams
     * @return array<string, mixed>|null
     */
    private function buildGame(array $game, array $vegasMap = [], array $yesterdayGoalieIds = [], array $yesterdayTeams = []): ?array
    {
        $homeCode = (string) $game['home_team'];
        $awayCode = (string) $game['away_team'];

        $homeRoster = $this->fetchRoster($homeCode);
        $awayRoster = $this->fetchRoster($awayCode);
        if (empty($homeRoster['skaters']) && empty($awayRoster['skaters'])) {
            return null;
        }

        // Injured goalies can't start.
        $homeRoster['goalies'] = array_values(array_filter($homeRoster['goalies'] ?? [], fn ($g) => ! $this->injuries->isOut($homeCode, (string) $g['name'])));
        $awayRoster['goalies'] = array_values(array_filter($awayRoster['goalies'] ?? [], fn ($g) => ! $this->injuries->isOut($awayCode, (string) $g['name'])));

        // No starter feed exists, so project one: the roster goalie with
        // the most starts, unless he played last night and the backup has
        // a real workload (coaches almost always split back-to-backs).
        $homeGoalie = $this->goalieContext($this->projectedStarter($homeRoster['goalies'] ?? [], $yesterdayGoalieIds), $yesterdayGoalieIds);
        $awayGoalie = $this->goalieContext($this->projectedStarter($awayRoster['goalies'] ?? [], $yesterdayGoalieIds), $yesterdayGoalieIds);

        $league   = $this->moneyPuck->league();
        $homeTeam = $this->moneyPuck->team($homeCode);
        $awayTeam = $this->moneyPuck->team($awayCode);
        $gamePace = isset($homeTeam['pace'], $awayTeam['pace'])
            ? ((float) $homeTeam['pace'] + (float) $awayTeam['pace']) / 2
            : null;
        $matchup = [
            'home' => ['opp' => $awayTeam, 'goalie' => $awayGoalie, 'b2b' => isset($yesterdayTeams[strtoupper($homeCode)])],
            'away' => ['opp' => $homeTeam, 'goalie' => $homeGoalie, 'b2b' => isset($yesterdayTeams[strtoupper($awayCode)])],
        ];

        // Vegas implied goals for each side (NHL totals run ~6.0 so
        // halves land near 3.0).
        $vegasKey = strtoupper($awayCode).'@'.strtoupper($homeCode);
        $vegas = $vegasMap[$vegasKey] ?? null;
        $homeImplied = $vegas?->impliedFor($homeCode, $homeCode, $awayCode);
        $awayImplied = $vegas?->impliedFor($awayCode, $homeCode, $awayCode);

        // Pre-fetch every needed SkaterProfile in one pool so N skaters
        // = 1 batched round-trip rather than N serial requests.
        $allSkaterIds = [];
        foreach ($homeRoster['skaters'] as $s) { $allSkaterIds[] = (int) $s['nhl_id']; }
        foreach ($awayRoster['skaters'] as $s) { $allSkaterIds[] = (int) $s['nhl_id']; }
        $profiles = $this->fetchSkaterProfilesBatch($allSkaterIds);

        $homeRoster['skaters'] = $this->availableSkaters($homeRoster['skaters'], $homeCode, $profiles);
        $awayRoster['skaters'] = $this->availableSkaters($awayRoster['skaters'], $awayCode, $profiles);

        // Pre-warm the line-chemistry cache for every skater on this
        // game. Each per-player resolve costs 2-3 HTTP calls (schedule
        // → boxscore → pooled landings); without this pool the per-row
        // serial fetch stalls a cold NHL slate past the HTTP timeout.
        // The pool mutates the cache; the subsequent per-row fetch in
        // scoreSkater then hits the warm value instantly. Fails soft —
        // on pool failure, scoreSkater just serial-fetches each skater
        // (same fallback pattern as the NFL usage-trend pool).
        $chemistryPairs = [];
        foreach ($homeRoster['skaters'] as $sk) {
            // Only forwards get a chemistry row; defensive pairs read
            // differently and this feature targets anytime-goal scoring,
            // which is forward-weighted. Defensemen fall through to a
            // null row and the drawer silently hides the section.
            if (($sk['position'] ?? '') !== 'D') {
                $chemistryPairs[] = ['nhl_id' => (int) $sk['nhl_id'], 'team' => $homeCode];
            }
        }
        foreach ($awayRoster['skaters'] as $sk) {
            if (($sk['position'] ?? '') !== 'D') {
                $chemistryPairs[] = ['nhl_id' => (int) $sk['nhl_id'], 'team' => $awayCode];
            }
        }
        if ($chemistryPairs !== []) {
            try {
                $this->lineChemistry->fetchMany($chemistryPairs);
            } catch (Throwable $e) {
                Log::warning('NhlTodaySlate: line-chemistry pool failed, falling back to serial', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Pre-warm the PP-units cache for both sides. The service reads
        // through the same shared roster + skater-profile caches we just
        // populated above, so this is effectively a free cached-DTO
        // assembly — no new HTTP. Fails soft; a null unit side just
        // hides that half of the strip in the view.
        $ppUnitsByTeam = [];
        try {
            $ppUnitsByTeam = $this->powerPlayUnits->fetchMany([$homeCode, $awayCode]);
        } catch (Throwable $e) {
            Log::warning('NhlTodaySlate: pp-units pool failed, falling back to null', [
                'error' => $e->getMessage(),
            ]);
        }

        $scored = [];
        foreach ($homeRoster['skaters'] as $sk) {
            $adv = $this->advancedContext((int) $sk['nhl_id'], $matchup['home'], $gamePace, $league);
            $row = $this->scoreSkater($sk, $profiles, $awayGoalie, $homeImplied, true, $awayCode, $homeCode, $adv);
            if ($row !== null) { $scored[] = $this->withInjuryStatus($row, $homeCode); }
        }
        foreach ($awayRoster['skaters'] as $sk) {
            $adv = $this->advancedContext((int) $sk['nhl_id'], $matchup['away'], $gamePace, $league);
            $row = $this->scoreSkater($sk, $profiles, $homeGoalie, $awayImplied, false, $homeCode, $awayCode, $adv);
            if ($row !== null) { $scored[] = $this->withInjuryStatus($row, $awayCode); }
        }

        // Sort by goal-score DESC, take top-N.
        usort($scored, fn ($a, $b) => (int) ($b['goalScore']['score'] ?? 0) <=> (int) ($a['goalScore']['score'] ?? 0));
        $players = array_slice($scored, 0, self::PLAYERS_PER_GAME);

        // Stamp per-player Vegas chip.
        foreach ($players as &$p) {
            $team = strtoupper((string) ($p['team'] ?? ''));
            $implied = $team === strtoupper($homeCode) ? $homeImplied
                      : ($team === strtoupper($awayCode) ? $awayImplied : null);
            $p['team_implied'] = $implied;
            $p['team_implied_tier'] = VegasImplied::heatTier($implied, 'nhl');
        }
        unset($p);

        return [
            'game_id'            => (int) $game['game_id'],
            'game_time'          => (string) $game['game_time'],
            'game_date'          => (string) $game['game_date'],
            'venue'              => (string) $game['venue'],
            'home_team'          => $homeCode,
            'away_team'          => $awayCode,
            'home_goalie'        => $homeGoalie ? ['name' => $homeGoalie->name, 'savePct' => $homeGoalie->savePct, 'tag' => $homeGoalie->tag, 'isBackToBack' => $homeGoalie->isBackToBack, 'gsaxPerGame' => $this->moneyPuck->goalie((int) $homeGoalie->nhlId)['gsax_per_game'] ?? null] : null,
            'away_goalie'        => $awayGoalie ? ['name' => $awayGoalie->name, 'savePct' => $awayGoalie->savePct, 'tag' => $awayGoalie->tag, 'isBackToBack' => $awayGoalie->isBackToBack, 'gsaxPerGame' => $this->moneyPuck->goalie((int) $awayGoalie->nhlId)['gsax_per_game'] ?? null] : null,
            'vegas_total'        => $vegas?->total,
            'vegas_home_implied' => $homeImplied,
            'vegas_away_implied' => $awayImplied,
            'pp_units'           => [
                'home' => $ppUnitsByTeam[strtoupper($homeCode)] ?? null,
                'away' => $ppUnitsByTeam[strtoupper($awayCode)] ?? null,
            ],
            'players'            => $players,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scoreSkater(
        array $sk,
        array $profiles,
        ?GoalieContext $opposingGoalie,
        ?float $teamImplied,
        bool $isHome,
        string $opponentCode,
        string $teamCode = '',
        ?NhlAdvancedContext $advanced = null,
    ): ?array {
        $id = (int) $sk['nhl_id'];
        $profile = $profiles[$id] ?? null;
        if (! $profile instanceof SkaterProfile) {
            // No stats = either rookie with no sample or data gap. Skip
            // rather than render a card that can't be scored.
            return null;
        }

        // L5 goals — pulled from NHL player landing endpoint. Cached
        // 12h per skater so a cold slate warm doesn't fire N serial
        // requests. Null when the data isn't available; scorer treats
        // null as "no recent-form bump" rather than an error.
        $recentL5 = $this->recentForm->last5Goals($id);

        // Line chemistry — pre-warmed by the pool at the top of
        // buildGame so this is a cache hit for forwards. Null for
        // defensemen (we don't pool them) and for anyone whose linemates
        // couldn't be resolved; the scorer and drawer both no-op on null.
        $chemistryDto = null;
        $teamForChem = $teamCode !== '' ? $teamCode : (string) ($sk['team'] ?? '');
        if ($teamForChem !== '' && ($sk['position'] ?? '') !== 'D') {
            try {
                $chemistryDto = $this->lineChemistry->fetchFor($id, $teamForChem);
            } catch (Throwable $e) {
                $chemistryDto = null;
            }
        }

        $score = $this->goalScore->compute(
            skater:          $profile,
            opposingGoalie:  $opposingGoalie,
            teamImpliedGoals:$teamImplied,
            isHome:          $isHome,
            recentGoalsL5:   $recentL5,
            lineChemistry:   $chemistryDto,
            advanced:        $advanced,
        );

        $chemistryPayload = $chemistryDto instanceof NhlLineChemistry ? [
            'linemates_label'  => $chemistryDto->linematesLabel,
            'shared_xg_per_60' => $chemistryDto->sharedXgPer60,
            'games_together'   => $chemistryDto->gamesTogether,
            'chemistry_tag'    => $chemistryDto->chemistryTag,
            'source_label'     => $chemistryDto->sourceLabel,
        ] : null;

        return [
            'name'       => (string) $sk['name'],
            'nhl_id'     => $id,
            'team'       => (string) $sk['team'],
            'position'   => (string) $sk['position'],
            'is_home'    => $isHome,
            'opponent'   => $opponentCode,
            'headshot'   => $profile->headshot,
            'xg_per_game'     => $profile->xgPerGame,
            'xg_per_shot'     => $profile->xgPerShot,
            'xg_sample_games' => $profile->xgSampleGames,
            'line_chemistry'  => $chemistryPayload,
            'shot_quality'    => $advanced?->ixgPerGame === null ? null : [
                'hd_per_game'    => $advanced->hdShotsPerGame,
                'ixg_per_game'   => $advanced->ixgPerGame,
                'goals_above_x'  => $advanced->goalsAboveExpected,
                'pp_goal_share'  => $advanced->ppGoalShare,
                'ozs_pct'        => $advanced->ozsPct,
            ],
            'goalScore'  => [
                'score'        => $score->score,
                'tier'         => $score->tier,
                'medal'        => $score->medal,
                'recentGoals'  => $score->recentGoals,
                'shotsPerGame' => $score->shotsPerGame,
                'goalieTag'    => $score->goalieTag,
                'ppRole'       => $score->ppRole,
                'breakdown'    => $score->breakdown,
            ],
        ];
    }

    /**
     * Drop skaters who won't play: listed Out / IR / suspended on the
     * injury report, or absent from both of the team's last two games
     * (healthy scratches and injuries the report hasn't caught up to).
     * The team's game dates are the ones at least five roster skaters
     * share, so a recent trade's old-team dates don't count.
     *
     * @param  array<int, array<string, mixed>>  $skaters
     * @param  array<int, ?SkaterProfile>  $profiles
     * @return array<int, array<string, mixed>>
     */
    private function availableSkaters(array $skaters, string $team, array $profiles): array
    {
        $counts = [];
        foreach ($skaters as $s) {
            $p = $profiles[(int) $s['nhl_id']] ?? null;
            if ($p instanceof SkaterProfile) {
                foreach (array_unique($p->recentGameDates) as $d) {
                    $counts[$d] = ($counts[$d] ?? 0) + 1;
                }
            }
        }
        $teamDates = array_keys(array_filter($counts, static fn ($c) => $c >= 5));
        rsort($teamDates);
        $lastTwo = array_slice($teamDates, 0, 2);

        return array_values(array_filter($skaters, function ($s) use ($team, $profiles, $lastTwo) {
            if ($this->injuries->isOut($team, (string) $s['name'])) {
                return false;
            }
            $p = $profiles[(int) $s['nhl_id']] ?? null;
            if (count($lastTwo) === 2 && $p instanceof SkaterProfile
                && array_intersect($lastTwo, $p->recentGameDates) === []) {
                return false;
            }
            return true;
        }));
    }

    /**
     * Day-to-day skaters stay on the board with a 15% haircut, a breakdown
     * row that explains it, and the status on the payload for the card.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withInjuryStatus(array $row, string $team): array
    {
        $status = $this->injuries->statusFor($team, (string) $row['name']);
        if ($status === null) {
            return $row;
        }
        $row['injury'] = $status;
        if ($status['status'] === 'Day-To-Day') {
            $before = (int) $row['goalScore']['score'];
            $after = (int) round($before * 0.85);
            $row['goalScore']['score'] = $after;
            $row['goalScore']['breakdown'][] = [
                'key' => 'injury_dtd', 'kind' => 'context', 'label' => 'Day-to-day',
                'detail' => 'Injury report, 0.85x', 'delta' => $after - $before,
            ];
        }
        return $row;
    }

    /**
     * @param  array<int, array{nhl_id:int, name:string}>  $goalies
     * @param  array<int, true>  $yesterdayGoalieIds
     * @return array{nhl_id:int, name:string, projected_from_b2b?:bool}|null
     */
    private function projectedStarter(array $goalies, array $yesterdayGoalieIds): ?array
    {
        if ($goalies === []) {
            return null;
        }
        $withGp = array_map(fn ($g) => $g + ['gp' => (int) ($this->moneyPuck->goalie((int) $g['nhl_id'])['gp'] ?? 0)], $goalies);
        usort($withGp, static fn ($a, $b) => $b['gp'] <=> $a['gp']);

        $starter = $withGp[0];
        $backup  = $withGp[1] ?? null;
        if ($backup !== null && isset($yesterdayGoalieIds[(int) $starter['nhl_id']]) && $backup['gp'] >= 5) {
            return $backup;
        }
        return $starter;
    }

    /**
     * @param  array{opp: ?array<string, mixed>, goalie: ?GoalieContext, b2b: bool}  $side
     * @param  array<string, float>  $league
     */
    private function advancedContext(int $nhlId, array $side, ?float $gamePace, array $league): ?NhlAdvancedContext
    {
        $sk = $this->moneyPuck->skater($nhlId);
        $today = CarbonImmutable::now(config('app.timezone'));
        $recent = $this->usage->recent($nhlId, $today);
        $recentChances = $this->chanceForm->skater($nhlId, $today);
        $goalieId = (int) ($side['goalie']?->nhlId ?? 0);
        $goalieForm = $goalieId > 0 ? $this->chanceForm->goalie($goalieId, $today) : null;
        $g = $goalieId > 0 ? $this->moneyPuck->goalie($goalieId) : null;
        // A goalie with a handful of starts has a GSAx that is mostly noise.
        if ($g !== null && (int) $g['gp'] < 4) {
            $g = null;
        }
        $opp = $side['opp'];

        if ($sk === null && $g === null && $opp === null) {
            return null;
        }

        return new NhlAdvancedContext(
            gamesPlayed:          $sk['gp'] ?? null,
            hdShotsPerGame:       $sk['hd_per_game'] ?? null,
            ixgPerGame:           $sk['ixg_per_game'] ?? null,
            goalsAboveExpected:   $sk['goals_above_x'] ?? null,
            ppGoalShare:          $sk['pp_goal_share'] ?? null,
            ppToiPerGame:         $sk['pp_toi_per_game'] ?? null,
            seasonToiPerGame:     $sk['toi_per_game'] ?? null,
            recentToiPerGame:     $recent['toi'] ?? null,
            recentPpToiPerGame:   $recent['pp'] ?? null,
            recentGames:          $recent['games'] ?? null,
            recentIxgPerGame:     $recentChances['ixg_per_game'] ?? null,
            recentIxgGames:       $recentChances['games'] ?? null,
            goalieRecentGsaxPerGame: $goalieForm['gsax_per_game'] ?? null,
            goalieRecentStarts:   $goalieForm['starts'] ?? null,
            ozsPct:               $sk['ozs_pct'] ?? null,
            oppXgaPerGame:        $opp['xga_per_game'] ?? null,
            oppPkMinPerGame:      $opp['pk_min_per_game'] ?? null,
            oppPkXgaPer60:        $opp['pk_xga_per_60'] ?? null,
            gamePace:             $gamePace,
            goalieGsaxPerGame:    $g['gsax_per_game'] ?? null,
            goalieHdSv:           $g['hd_sv'] ?? null,
            goalieLdMdSv:         $g['ldmd_sv'] ?? null,
            skaterTeamBackToBack: $side['b2b'],
            league:               $league,
        );
    }

    /**
     * Build the SkaterProfile for each id in one pooled request.
     *
     * @param  array<int, int>  $ids
     * @return array<int, ?SkaterProfile>
     */
    private function fetchSkaterProfilesBatch(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $result = [];
        $needFetch = [];

        foreach ($ids as $id) {
            $key = CacheSchema::key('nhl.skater.profile', $id);
            if (Cache::has($key)) {
                $result[$id] = Cache::get($key);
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
            Log::warning('NhlTodaySlateService: skater pool failed', [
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

    private function assembleSkaterProfile(int $id, mixed $resp): ?SkaterProfile
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return null;
        }
        $body = $resp->json();
        if (! is_array($body)) {
            return null;
        }

        $feat = $body['featuredStats']['regularSeason']['subSeason'] ?? [];
        $goals = isset($feat['goals']) ? (int) $feat['goals'] : 0;
        $gp    = isset($feat['gamesPlayed']) ? (int) $feat['gamesPlayed'] : 0;
        $shots = isset($feat['shots']) ? (int) $feat['shots'] : 0;
        $ppTotal = isset($feat['powerPlayTimeOnIce']) ? (string) $feat['powerPlayTimeOnIce'] : '';

        // Career totals — same payload. Used as the floor during the first
        // few weeks of a season when `subSeason` is a 1-3 game micro-sample
        // and a star's current rate looks like a rookie's. Without this
        // blend, Jack Eichel on opening week (2 GP, 0 goals, trace shots)
        // scores below a literal nobody with gp=0, because the scorer
        // treats null stats as the position baseline but treats real
        // small-sample zeros as zero-rate.
        $career = $body['careerTotals']['regularSeason'] ?? [];
        $careerGp     = isset($career['gamesPlayed']) ? (int) $career['gamesPlayed'] : 0;
        $careerShots  = isset($career['shots'])       ? (int) $career['shots']       : 0;
        $careerGoals  = isset($career['goals'])       ? (int) $career['goals']       : 0;
        $careerPpTotal= isset($career['powerPlayTimeOnIce']) ? (string) $career['powerPlayTimeOnIce'] : '';
        $hasCareer    = $careerGp >= 20 && $careerShots > 0; // ≥20 career GP = established NHLer, not a cup-of-coffee

        // Expected goals — NHL StatsAPI inconsistently exposes `xGoals`
        // / `expectedGoals` on landing's featuredStats depending on
        // season + player. Last5Games objects sometimes carry the
        // per-game xG too; prefer season-level, fall back to summing
        // the last-5 window. All nullable — null here just means the
        // drawer tiles don't render for this skater.
        $xgTotal = null;
        $xgSample = null;
        foreach (['xGoals', 'expectedGoals', 'xG'] as $xgKey) {
            if (isset($feat[$xgKey]) && is_numeric($feat[$xgKey])) {
                $xgTotal = (float) $feat[$xgKey];
                $xgSample = $gp;
                break;
            }
        }
        if ($xgTotal === null) {
            $sum = 0.0;
            $cnt = 0;
            foreach ($body['last5Games'] ?? [] as $g) {
                foreach (['xGoals', 'expectedGoals', 'xG'] as $xgKey) {
                    if (isset($g[$xgKey]) && is_numeric($g[$xgKey])) {
                        $sum += (float) $g[$xgKey];
                        $cnt++;
                        break;
                    }
                }
            }
            if ($cnt > 0) {
                $xgTotal = $sum;
                $xgSample = $cnt;
            }
        }

        $name = trim((string) ($body['firstName']['default'] ?? '').' '.(string) ($body['lastName']['default'] ?? ''));
        $team = (string) ($body['currentTeamAbbrev'] ?? '');
        $position = (string) ($body['position'] ?? '');
        // NHL StatsAPI returns the full canonical headshot URL under
        // `headshot`. Fallback to the public NHL assets CDN pattern so
        // a slightly older response that omits the field still shows
        // a mug.
        $headshot = is_string($body['headshot'] ?? null) && $body['headshot'] !== ''
            ? (string) $body['headshot']
            : 'https://assets.nhle.com/mugs/nhl/latest/'.$id.'.png';

        // --- Early-season blend ---
        // Below this many current-season GP, we weight career totals into
        // the per-game rates so established stars don't collapse to a
        // zero-sample profile in weeks 1-2 of a new season.
        $earlyThreshold = 10;

        $effectiveShotsPerGame = null;
        $effectiveGoalsPerGame = null;
        $effectivePpTime       = null;

        if ($gp <= 0) {
            // No current-season sample. Fall back to career rate for
            // established pros; rookies without a career stay at null
            // (the position-baseline branch in the scorer handles those).
            if ($hasCareer) {
                $effectiveShotsPerGame = round($careerShots / $careerGp, 2);
                $effectiveGoalsPerGame = round($careerGoals / $careerGp, 3);
                $effectivePpTime       = $this->parseMmSsToSecondsPerGame($careerPpTotal, $careerGp);
            }
        } elseif ($gp < $earlyThreshold && $hasCareer) {
            // Linearly blend toward career as sample grows.
            $wCur = $gp / $earlyThreshold;
            $wCar = 1.0 - $wCur;
            $effectiveShotsPerGame = round(($shots / $gp) * $wCur + ($careerShots / $careerGp) * $wCar, 2);
            $effectiveGoalsPerGame = round(($goals / $gp) * $wCur + ($careerGoals / $careerGp) * $wCar, 3);
            // PP TOI blends on the per-game-seconds scale.
            $curPp = $this->parseMmSsToSecondsPerGame($ppTotal, $gp);
            $carPp = $this->parseMmSsToSecondsPerGame($careerPpTotal, $careerGp);
            if ($curPp !== null && $carPp !== null) {
                $effectivePpTime = round($curPp * $wCur + $carPp * $wCar, 1);
            } else {
                $effectivePpTime = $curPp ?? $carPp;
            }
        } else {
            // Full-sample path: current season only (existing behavior).
            $effectiveShotsPerGame = round($shots / $gp, 2);
            $effectiveGoalsPerGame = round($goals / $gp, 3);
            $effectivePpTime       = $this->parseMmSsToSecondsPerGame($ppTotal, $gp);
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
            nhlId:        $id,
            name:         $name,
            team:         $team,
            position:     $position,
            goalsPerGame: $effectiveGoalsPerGame,
            shotsPerGame: $effectiveShotsPerGame,
            ppTime:       $effectivePpTime,
            gamesPlayed:  $gp,
            headshot:     $headshot,
            xgPerGame:     $xgPerGame,
            xgPerShot:     $xgPerShot,
            xgSampleGames: $xgSample,
            recentGameDates: array_values(array_filter(array_map(
                static fn ($g) => is_array($g) ? (string) ($g['gameDate'] ?? '') : '',
                $body['last5Games'] ?? [],
            ))),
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
     * @param  array<int, true>  $yesterdayGoalieIds  Flat set of player
     *     ids that appeared in a game yesterday.
     */
    private function goalieContext(?array $g, array $yesterdayGoalieIds = []): ?GoalieContext
    {
        if ($g === null) {
            return null;
        }
        $id = (int) ($g['nhl_id'] ?? 0);
        $name = (string) ($g['name'] ?? '');

        // Fetch season sv% for the goalie (same landing endpoint, cached).
        $key = CacheSchema::key('nhl.goalie.ctx', $id);
        $svPct = Cache::remember($key, self::PLAYER_TTL, function () use ($id) {
            try {
                $resp = Http::timeout(self::TIMEOUT)
                    ->acceptJson()
                    ->get(self::PLAYER_URL.'/'.$id.'/landing');
            } catch (Throwable) {
                return null;
            }
            if (! $resp->successful()) {
                return null;
            }
            $body = $resp->json();
            $feat = $body['featuredStats']['regularSeason']['subSeason'] ?? [];
            $sv = $feat['savePctg'] ?? $feat['savePercentage'] ?? null;
            return is_numeric($sv) ? (float) $sv : null;
        });

        // B2B lookup: goalie id present in yesterday's winning/losing
        // goalie set? Null when the yesterday schedule fetch missed —
        // honest "unknown" instead of a false negative.
        $b2b = null;
        if ($id > 0 && $yesterdayGoalieIds !== []) {
            $b2b = isset($yesterdayGoalieIds[$id]);
        }

        return new GoalieContext(
            nhlId:        $id > 0 ? $id : null,
            name:         $name !== '' ? $name : null,
            savePct:      $svPct,
            goalsAgainst: null,
            tag:          GoalieContext::tagFor($svPct),
            isBackToBack: $b2b,
        );
    }

    /**
     * Walk the slate once; stamp gold / silver / bronze on the top three
     * goalScore.score cross-game. Mirrors MLB + NFL podium.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function assignMedals(array &$slate): void
    {
        $ranked = [];
        foreach ($slate as $gi => $game) {
            foreach ($game['players'] as $pi => $p) {
                $s = $p['goalScore']['score'] ?? null;
                if (! is_numeric($s)) {
                    continue;
                }
                $ranked[] = ['gi' => $gi, 'pi' => $pi, 'score' => (int) $s];
            }
        }
        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);
        $medals = ['gold', 'silver', 'bronze'];
        foreach ($medals as $k => $medal) {
            if (! isset($ranked[$k])) {
                break;
            }
            $gi = $ranked[$k]['gi'];
            $pi = $ranked[$k]['pi'];
            if (isset($slate[$gi]['players'][$pi])) {
                $slate[$gi]['players'][$pi]['goalScore']['medal'] = $medal;
            }
        }
    }
}
