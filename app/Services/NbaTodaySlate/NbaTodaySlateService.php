<?php

declare(strict_types=1);

namespace App\Services\NbaTodaySlate;

use App\Dtos\NbaPlayerProfile;
use App\Services\Reads\CareerBaselineService;
use App\Services\Reads\ReadGeneratorService;
use App\Services\Nba\NbaInjuryService;
use App\Services\Nba\NbaLineupService;
use App\Services\Scoring\NbaScoreService;
use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NbaTodaySlateService — assembles tonight's NBA slate for the owner-
 * facing /today page. Mirrors NhlTodaySlateService in shape so the
 * Livewire layer renders four sports with the same card structure.
 *
 * Market
 * ------
 *   First Basket is the primary pick type. 20+ points is a secondary
 *   attribute surfaced on each pick card. Rationale: first-basket is a
 *   differentiated, less-efficient market where the public pool
 *   mis-prices starters.
 *
 * Data source
 * -----------
 *   NBA has no "statsapi.nba.com" equivalent; we use ESPN's hidden API,
 *   the same reliability tier as NflTodaySlateService:
 *     · Schedule   : site.api.espn.com/apis/site/v2/sports/basketball/nba/scoreboard?dates=YYYYMMDD
 *     · Roster     : site.api.espn.com/apis/site/v2/sports/basketball/nba/teams/{teamId}/roster
 *     · Overview   : site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes/{id}/overview
 *   Free, no auth, same cache-first discipline.
 *
 * Cache
 * -----
 *   2h for the overall slate per date; 6h per-player profile. All DTOs
 *   round-trip through Wireable so Livewire snapshot caching is safe.
 *
 * Fail-soft
 * ---------
 *   Every HTTP boundary is wrapped. A dead ESPN endpoint collapses the
 *   affected game or player to an empty slot — slateFor() never throws
 *   upward. Today::rawSlate() has its own fail-soft outer layer on top.
 */
class NbaTodaySlateService
{
    private const SCHEDULE_URL = 'https://site.api.espn.com/apis/site/v2/sports/basketball/nba/scoreboard';
    private const TEAM_URL     = 'https://site.api.espn.com/apis/site/v2/sports/basketball/nba/teams';
    private const OVERVIEW_URL = 'https://site.web.api.espn.com/apis/common/v3/sports/basketball/nba/athletes';

    private const TIMEOUT    = 8;
    private const CACHE_TTL  = 7200;   // 2h
    private const PLAYER_TTL = 21600;  // 6h
    private const ROSTER_TTL = 86400;  // 24h

    /** Pool chunk size — ESPN handles 12 concurrent cleanly. */
    private const POOL_CHUNK = 12;

    /** Top-N rotation players surfaced per game. */
    private const PLAYERS_PER_GAME = 8;

    public function __construct(
        private readonly NbaScoreService $scoreService,
        private readonly CareerBaselineService $careerBaseline,
        private readonly ReadGeneratorService $readGenerator,
        private readonly NbaInjuryService $injuries,
        private readonly NbaLineupService $lineups,
    ) {}

    /**
     * Return the slate for the target date (defaults to today). Cached
     * 2h per date so repeated /today loads don't re-fetch.
     *
     * @return array<int, array<string, mixed>>
     */
    public function slateFor(?CarbonImmutable $now = null): array
    {
        $tz = config('app.timezone');
        $target = $now ?? CarbonImmutable::now($tz);
        $dateStr = $target->toDateString();

        $cacheKey = CacheSchema::key('nba.today_slate', $dateStr);
        $sigKey = CacheSchema::key('nba.today_slate.lineups', $dateStr);

        // Rebuild when NBA.com publishes or confirms a lineup the cached
        // slate was not built with. Rosters and player profiles stay
        // cached, so a rebuild only rescores.
        $isToday = $dateStr === CarbonImmutable::now($tz)->toDateString();
        $sig = $isToday ? $this->lineups->signature($target) : '';
        if ($sig !== '' && Cache::has($cacheKey) && Cache::get($sigKey) !== $sig) {
            Cache::forget($cacheKey);
        }

        $slate = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($target) {
            try {
                return $this->buildSlate($target);
            } catch (Throwable $e) {
                Log::warning('NbaTodaySlateService: buildSlate failed', [
                    'date'  => $target->toDateString(),
                    'error' => $e->getMessage(),
                ]);
                return [];
            }
        });
        if ($sig !== '' && Cache::get($sigKey) !== $sig) {
            Cache::put($sigKey, $sig, self::CACHE_TTL);
        }

        // The slate is cached for hours but injury news lands all day:
        // drop anyone ruled out since the build on every read.
        foreach ($slate as $gi => $game) {
            $slate[$gi]['players'] = array_values(array_filter(
                (array) ($game['players'] ?? []),
                fn ($p) => ($p['lineup'] ?? null) === 'Confirmed'
                    || (! $this->injuries->isOut((int) ($p['nba_id'] ?? 0))
                        && ! $this->lineupInactive((string) ($p['team'] ?? ''), (string) ($p['name'] ?? ''), $target)),
            ));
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

        $assembled = [];
        foreach ($games as $game) {
            $built = $this->buildGame($game, $target);
            if ($built !== null) {
                $assembled[] = $built;
            }
        }

        $this->attachReads($assembled);
        $this->assignMedals($assembled);
        // Historical hit-rate badge — see PickHistoricalRateService.
        app(\App\Services\Backtest\PickHistoricalRateService::class)
            ->attachToSlate($assembled, 'nba');
        return $assembled;
    }

    /**
     * Attach a two-line Daily Read to the top-5 picks across the slate
     * (ranked by nbaScore.score DESC). Synthesizes a team-implied point
     * total from the game's vegas_total + vegas_spread so the generator's
     * context-line heuristic reads the same across sports — NBA pick
     * payloads don't carry `team_implied` on the player row.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function attachReads(array &$slate): void
    {
        $ranked = [];
        $impliedList = [];
        foreach ($slate as $gi => $game) {
            // Synthesize per-side implied totals from Vegas total + spread.
            // Convention: `vegas_spread` is home spread (negative = home
            // favored). home_implied = total/2 - spread/2 ; away = + spread/2.
            $homeImp = null; $awayImp = null;
            if (is_numeric($game['vegas_total'] ?? null) && is_numeric($game['vegas_spread'] ?? null)) {
                $total  = (float) $game['vegas_total'];
                $spread = (float) $game['vegas_spread'];
                $homeImp = round($total / 2 - $spread / 2, 1);
                $awayImp = round($total / 2 + $spread / 2, 1);
            }
            foreach ($game['players'] as $pi => $p) {
                $s = $p['nbaScore']['score'] ?? null;
                if (is_numeric($s)) {
                    $ranked[] = [
                        'gi'       => $gi,
                        'pi'       => $pi,
                        'score'    => (int) $s,
                        'implied'  => ($p['is_home'] ?? false) ? $homeImp : $awayImp,
                    ];
                }
            }
            if ($homeImp !== null) { $impliedList[] = $homeImp; }
            if ($awayImp !== null) { $impliedList[] = $awayImp; }
        }
        if ($ranked === []) {
            return;
        }
        usort($ranked, static fn ($a, $b) => $b['score'] <=> $a['score']);
        $top5 = array_slice($ranked, 0, 5);

        $ids = [];
        foreach ($top5 as $r) {
            $id = $slate[$r['gi']]['players'][$r['pi']]['nba_id'] ?? null;
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        try {
            $this->careerBaseline->warmMany('nba', $ids);
        } catch (Throwable $e) {
            Log::info('NbaTodaySlate: career-baseline warm failed', ['error' => $e->getMessage()]);
        }

        foreach ($top5 as $r) {
            $gi = $r['gi']; $pi = $r['pi'];
            $player = $slate[$gi]['players'][$pi];
            $player['team_implied'] = $r['implied']; // local copy only
            $game   = $slate[$gi];
            $id     = (int) ($player['nba_id'] ?? 0);
            $career = $id > 0 ? $this->careerBaseline->getCached('nba', $id) : null;
            $spotTier = $this->readGenerator->slateSpotTier(
                is_numeric($r['implied']) ? (float) $r['implied'] : null,
                $impliedList,
            );
            try {
                $read = $this->readGenerator->generateFor($player, $game, 'nba', $career, $spotTier);
            } catch (Throwable $e) {
                $read = null;
            }
            if ($read !== null) {
                $slate[$gi]['players'][$pi]['read'] = $read;
            }
        }
    }

    /**
     * Hit ESPN's scoreboard for the target date. Returns the normalized
     * game list; empty when the schedule has no games or the fetch fails.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchSchedule(CarbonImmutable $target): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->get(self::SCHEDULE_URL, ['dates' => $target->format('Ymd')]);
        } catch (Throwable $e) {
            Log::info('NbaTodaySlateService: schedule HTTP failed', [
                'date'  => $target->toDateString(),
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

        $tz = config('app.timezone');
        $out = [];
        foreach ($body['events'] ?? [] as $event) {
            $comp = $event['competitions'][0] ?? null;
            if (! is_array($comp)) {
                continue;
            }

            $home = null;
            $away = null;
            foreach ($comp['competitors'] ?? [] as $c) {
                $side = $c['homeAway'] ?? '';
                if ($side === 'home') {
                    $home = $c;
                } elseif ($side === 'away') {
                    $away = $c;
                }
            }
            if ($home === null || $away === null) {
                continue;
            }

            $homeCode = strtoupper((string) ($home['team']['abbreviation'] ?? ''));
            $awayCode = strtoupper((string) ($away['team']['abbreviation'] ?? ''));
            $homeId   = (int) ($home['team']['id'] ?? 0);
            $awayId   = (int) ($away['team']['id'] ?? 0);
            if ($homeCode === '' || $awayCode === '' || $homeId <= 0 || $awayId <= 0) {
                continue;
            }

            // Vegas total — ESPN exposes it on comp.odds[0].overUnder when
            // the feed carries pre-game odds. Null-safe.
            $total = null;
            $spread = null;
            $odds = $comp['odds'][0] ?? null;
            if (is_array($odds)) {
                $total  = isset($odds['overUnder']) && is_numeric($odds['overUnder']) ? (float) $odds['overUnder'] : null;
                $spread = isset($odds['spread'])    && is_numeric($odds['spread'])    ? (float) $odds['spread']    : null;
            }

            // Kickoff time → ET.
            $gameTime = '';
            $gameDate = $target->toDateString();
            $dateIso  = (string) ($event['date'] ?? '');
            if ($dateIso !== '') {
                try {
                    $tip = CarbonImmutable::parse($dateIso)->setTimezone($tz);
                    $gameTime = $tip->format('H:i');
                    $gameDate = $tip->toDateString();
                } catch (Throwable) {
                    // keep defaults
                }
            }

            $out[] = [
                'game_id'          => (int) ($event['id'] ?? 0),
                'game_time'        => $gameTime,
                'game_date'        => $gameDate,
                'venue'            => (string) ($comp['venue']['fullName'] ?? ''),
                'home_team'        => $homeCode,
                'away_team'        => $awayCode,
                'home_team_espn_id'=> $homeId,
                'away_team_espn_id'=> $awayId,
                'vegas_total'      => $total,
                'vegas_spread'     => $spread,
            ];
        }

        return $out;
    }

    /**
     * Build a single game — scores every rotation player on both teams
     * and returns the top-N combined. Null when neither roster loads.
     *
     * @return array<string, mixed>|null
     */
    private function buildGame(array $game, CarbonImmutable $target): ?array
    {
        $homeCode = (string) $game['home_team'];
        $awayCode = (string) $game['away_team'];
        $homeId   = (int) $game['home_team_espn_id'];
        $awayId   = (int) $game['away_team_espn_id'];

        $homeRoster = $this->fetchRoster($homeId, $homeCode);
        $awayRoster = $this->fetchRoster($awayId, $awayCode);
        if ($homeRoster === [] && $awayRoster === []) {
            return null;
        }

        // Pre-warm every needed profile in one pooled pass.
        $allIds = [];
        foreach ($homeRoster as $p) { $allIds[] = (int) $p['nba_id']; }
        foreach ($awayRoster as $p) { $allIds[] = (int) $p['nba_id']; }
        $profiles = $this->fetchPlayerProfilesBatch($allIds, $homeRoster, $awayRoster);

        // Opportunity first: drop players ruled out, then pick starters
        // from who is left (next man up), and hand the shots the absent
        // rotation players leave behind to the remaining rotation.
        $homeLineup = $this->lineups->forTeam($homeCode, $target);
        $awayLineup = $this->lineups->forTeam($awayCode, $target);
        $homeCtx = $this->opportunity($homeRoster, $profiles, $homeLineup);
        $awayCtx = $this->opportunity($awayRoster, $profiles, $awayLineup);
        $homeRoster = $homeCtx['roster'];
        $awayRoster = $awayCtx['roster'];

        // Starters: NBA.com's lineup when published, else the top 5 by
        // minutes per game among who is left.
        $homeCtx['lineup_starters'] = $this->flagStarters($profiles, $homeRoster, $homeLineup);
        $awayCtx['lineup_starters'] = $this->flagStarters($profiles, $awayRoster, $awayLineup);
        $homeCtx['lineup_status'] = $homeLineup['status'] ?? null;
        $awayCtx['lineup_status'] = $awayLineup['status'] ?? null;

        // Team-implied pace proxy from Vegas total.
        //   NBA baseline total ~228, pace ~100. Each 10 points above/
        //   below shifts the pace proxy by ~2 possessions. A 240-total
        //   game projects ~102 pace; a 220-total projects ~98. This is
        //   deliberately a shallow signal — we don't model minutes or
        //   turnover rate here, we just feed the scorer a directional
        //   hint. Null when ESPN didn't ship a total.
        $pace = null;
        if (is_numeric($game['vegas_total'] ?? null)) {
            $pace = round(100.0 + ((float) $game['vegas_total'] - 228.0) * 0.2, 1);
        }

        $scored = [];
        foreach ($homeRoster as $p) {
            $row = $this->scoreOne($p, $profiles, true, $awayCode, $pace, $homeCtx);
            if ($row !== null) { $scored[] = $row; }
        }
        foreach ($awayRoster as $p) {
            $row = $this->scoreOne($p, $profiles, false, $homeCode, $pace, $awayCtx);
            if ($row !== null) { $scored[] = $row; }
        }

        // Sort by composite DESC, take top-N combined across both teams.
        usort($scored, fn ($a, $b) => (int) ($b['nbaScore']['score'] ?? 0) <=> (int) ($a['nbaScore']['score'] ?? 0));
        $players = array_slice($scored, 0, self::PLAYERS_PER_GAME);

        return [
            'game_id'            => (int) $game['game_id'],
            'game_time'          => (string) $game['game_time'],
            'game_date'          => (string) $game['game_date'],
            'venue'              => (string) $game['venue'],
            'home_team'          => $homeCode,
            'away_team'          => $awayCode,
            'home_team_espn_id'  => $homeId,
            'away_team_espn_id'  => $awayId,
            'vegas_total'        => $game['vegas_total'] ?? null,
            'vegas_spread'       => $game['vegas_spread'] ?? null,
            'implied_pace'       => $pace,
            'players'            => $players,
        ];
    }

    /**
     * Remove players ruled out tonight and measure the opportunity they
     * leave: their combined points per game (rotation players only, 15+
     * mpg) goes to the remaining rotation in proportion to each player's
     * own scoring (ESPN's public feed has no FGA or usage).
     * Season averages already include games with the absent player, so
     * the inherited volume is measured against them.
     *
     * @param  array<int, array<string, mixed>>  $roster
     * @param  array<int, ?NbaPlayerProfile>     $profiles
     * @return array{roster: array<int, array<string, mixed>>, gains: array<int, float>, out: string, usual_starters: array<int, int>}
     */
    private function opportunity(array $roster, array $profiles, ?array $lineup = null): array
    {
        $byMpg = [];
        foreach ($roster as $p) {
            $prof = $profiles[(int) $p['nba_id']] ?? null;
            if ($prof instanceof NbaPlayerProfile && $prof->minutesPerGame !== null) {
                $byMpg[(int) $p['nba_id']] = $prof->minutesPerGame;
            }
        }
        arsort($byMpg);
        $usualStarters = array_slice(array_keys($byMpg), 0, 5);

        // Team games so far ≈ the most games any rostered player has logged.
        $teamGp = 0;
        foreach ($roster as $p) {
            $prof = $profiles[(int) $p['nba_id']] ?? null;
            $teamGp = max($teamGp, (int) ($prof?->gamesPlayed ?? 0));
        }

        $keep = [];
        $vacFga = 0.0;
        $out = [];
        foreach ($roster as $p) {
            $id = (int) $p['nba_id'];
            $norm = NbaLineupService::normalize((string) ($p['name'] ?? ''));
            // Only a confirmed lineup overrides the injury report; an
            // afternoon projection can still be wrong.
            $starting = ($lineup['status'] ?? null) === 'Confirmed' && isset($lineup['starters'][$norm]);
            $inactive = $lineup !== null && isset($lineup['inactive'][$norm]);
            if ($starting || (! $inactive && ! $this->injuries->isOut($id))) {
                $keep[] = $p;
                continue;
            }
            $prof = $profiles[$id] ?? null;
            if ($prof instanceof NbaPlayerProfile && ($prof->minutesPerGame ?? 0) >= 15.0 && ($prof->ppg ?? 0) > 0) {
                // Weight by the share of team games he played: teammates'
                // season averages already reflect the games he missed.
                // 60% of it reaches the rotation; the rest goes to the end
                // of the bench and to lost efficiency.
                $share = $teamGp > 0 && $prof->gamesPlayed !== null ? min(1.0, $prof->gamesPlayed / $teamGp) : 1.0;
                $contrib = 0.6 * $share * (float) $prof->ppg;
                $vacFga += $contrib;
                $out[$prof->name] = $contrib;
            }
        }

        $gains = [];
        if ($vacFga > 0) {
            $weights = [];
            foreach ($keep as $p) {
                $prof = $profiles[(int) $p['nba_id']] ?? null;
                if ($prof instanceof NbaPlayerProfile && ($prof->minutesPerGame ?? 0) >= 15.0) {
                    $weights[(int) $p['nba_id']] = max(1.0, (float) ($prof->ppg ?? 0));
                }
            }
            $sum = array_sum($weights);
            foreach ($weights as $id => $w) {
                $gains[$id] = round($vacFga * $w / $sum, 2);
            }
        }

        arsort($out);
        $names = array_keys($out);
        $label = implode(', ', array_slice($names, 0, 2)).(count($names) > 2 ? ' and '.(count($names) - 2).' more' : '');

        return ['roster' => $keep, 'gains' => $gains, 'out' => $label, 'usual_starters' => $usualStarters];
    }

    /**
     * Mark this team's starters in the shared profile map: the five on
     * NBA.com's lineup when it is published and matches the roster,
     * otherwise the top 5 by minutes per game among available players.
     *
     * @param  array<int, ?NbaPlayerProfile>  $profiles
     * @param  array<int, array<string, mixed>> $roster
     * @return array<int, int>  ESPN ids taken from the published lineup (empty when guessed)
     */
    private function flagStarters(array &$profiles, array $roster, ?array $lineup = null): array
    {
        $fromLineup = [];
        if ($lineup !== null && count($lineup['starters'] ?? []) >= 5) {
            foreach ($roster as $p) {
                if (isset($lineup['starters'][NbaLineupService::normalize((string) ($p['name'] ?? ''))])) {
                    $fromLineup[] = (int) $p['nba_id'];
                }
            }
        }

        if (count($fromLineup) >= 4) {
            $top = $fromLineup;
        } else {
            $fromLineup = [];
            $withMpg = [];
            foreach ($roster as $p) {
                $id = (int) $p['nba_id'];
                $prof = $profiles[$id] ?? null;
                if ($prof instanceof NbaPlayerProfile && $prof->minutesPerGame !== null) {
                    $withMpg[$id] = $prof->minutesPerGame;
                }
            }
            arsort($withMpg);
            $top = array_slice(array_keys($withMpg), 0, 5);
        }

        foreach ($top as $id) {
            $existing = $profiles[$id] ?? null;
            if (! $existing instanceof NbaPlayerProfile) {
                continue;
            }
            $profiles[$id] = new NbaPlayerProfile(
                nbaId:          $existing->nbaId,
                name:           $existing->name,
                team:           $existing->team,
                position:       $existing->position,
                ppg:            $existing->ppg,
                fgaPerGame:     $existing->fgaPerGame,
                minutesPerGame: $existing->minutesPerGame,
                usageRate:      $existing->usageRate,
                isStarter:      true,
                headshot:       $existing->headshot,
                gamesPlayed:    $existing->gamesPlayed,
            );
        }

        return $fromLineup;
    }

    private function lineupInactive(string $team, string $name, CarbonImmutable $date): bool
    {
        $lineup = $this->lineups->forTeam($team, $date);

        return $lineup !== null && isset($lineup['inactive'][NbaLineupService::normalize($name)]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scoreOne(
        array $row,
        array $profiles,
        bool $isHome,
        string $opponentCode,
        ?float $pace,
        array $ctx = [],
    ): ?array {
        $id = (int) $row['nba_id'];
        $profile = $profiles[$id] ?? null;
        if (! $profile instanceof NbaPlayerProfile) {
            return null;
        }

        // Rotation gate — anyone averaging under 15 mpg almost never
        // scores the opening basket. Skip rather than render a card
        // the user has to mentally cut themselves.
        $lineupStarter = in_array($id, $ctx['lineup_starters'] ?? [], true);
        $lineupStatus = $lineupStarter ? ($ctx['lineup_status'] ?? null) : null;
        if (! $lineupStarter && $profile->minutesPerGame !== null && $profile->minutesPerGame < 15.0) {
            return null;
        }
        // A confirmed starter is playing, whatever the injury report says.
        $status = $lineupStatus === 'Confirmed' ? null : $this->injuries->statusFor($id);

        $score = $this->scoreService->compute(
            player:             $profile,
            isHome:             $isHome,
            teamImpliedPace:    $pace,
            recentFirstBaskets: null, // v2 — needs per-game first-basket mining
            vacatedFga:         (float) ($ctx['gains'][$id] ?? 0.0),
            vacatedFrom:        (string) ($ctx['out'] ?? ''),
            promotedStarter:    $profile->isStarter && ! in_array($id, $ctx['usual_starters'] ?? [], true),
            injuryStatus:       $status,
            lineupStatus:       $lineupStatus,
        );

        return [
            'name'       => $profile->name,
            'nba_id'     => $id,
            'team'       => $profile->team,
            'position'   => $profile->position,
            'is_home'    => $isHome,
            'opponent'   => $opponentCode,
            'headshot'   => $profile->headshot,
            'ppg'        => $profile->ppg,
            'fga_per_game' => $profile->fgaPerGame,
            'minutes_per_game' => $profile->minutesPerGame,
            'usage_rate' => $profile->usageRate,
            'is_starter' => $profile->isStarter,
            'lineup'     => $lineupStatus,
            'injury'     => $status !== null ? ['status' => $status] : null,
            'nbaScore'   => [
                'score'                  => $score->score,
                'tier'                   => $score->tier,
                'medal'                  => $score->medal,
                'firstBasketProbPercent' => $score->firstBasketProbPercent,
                'twentyPointProb'        => $score->twentyPointProb,
                'startingLineup'         => $score->startingLineup,
                'breakdown'              => $score->breakdown,
            ],
        ];
    }

    /**
     * Fetch a team's current roster via ESPN. 24h cache — the roster
     * endpoint moves on trades + two-way call-ups, not daily.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchRoster(int $teamEspnId, string $teamCode): array
    {
        $key = CacheSchema::key('nba.roster', $teamEspnId);
        return Cache::remember($key, self::ROSTER_TTL, function () use ($teamEspnId, $teamCode) {
            try {
                $response = Http::timeout(self::TIMEOUT)
                    ->acceptJson()
                    ->get(self::TEAM_URL.'/'.$teamEspnId.'/roster');
            } catch (Throwable $e) {
                Log::info('NbaTodaySlateService: roster HTTP failed', [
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

            $out = [];
            foreach ($body['athletes'] ?? [] as $athlete) {
                $id = (int) ($athlete['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $pos = (string) ($athlete['position']['abbreviation'] ?? '');
                $out[] = [
                    'nba_id'   => $id,
                    'name'     => (string) ($athlete['displayName'] ?? ''),
                    'position' => $pos !== '' ? strtoupper($pos) : '',
                    'team'     => strtoupper($teamCode),
                ];
            }
            return $out;
        });
    }

    /**
     * Build the NbaPlayerProfile for each id in a pooled request.
     * Chunks of 12 so ESPN handles us cleanly. 6h cache per profile —
     * season averages barely move inside a day.
     *
     * @param  array<int, int>  $ids
     * @param  array<int, array<string, mixed>>  $homeRoster
     * @param  array<int, array<string, mixed>>  $awayRoster
     * @return array<int, ?NbaPlayerProfile>
     */
    private function fetchPlayerProfilesBatch(array $ids, array $homeRoster, array $awayRoster): array
    {
        $ids = array_values(array_unique($ids));
        $result = [];
        $needFetch = [];

        foreach ($ids as $id) {
            $key = CacheSchema::key('nba.player.profile', $id);
            if (Cache::has($key)) {
                $result[$id] = Cache::get($key);
                continue;
            }
            $needFetch[] = $id;
        }

        // Index roster rows by id so each fetched athlete lands with the
        // right team + name + position without a second scan.
        $rosterIndex = [];
        foreach ([$homeRoster, $awayRoster] as $roster) {
            foreach ($roster as $r) {
                $rosterIndex[(int) $r['nba_id']] = $r;
            }
        }

        foreach (array_chunk($needFetch, self::POOL_CHUNK) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk) {
                    $reqs = [];
                    foreach ($chunk as $id) {
                        $reqs[] = $pool->as("p:{$id}")
                            ->timeout(self::TIMEOUT)
                            ->acceptJson()
                            ->get(self::OVERVIEW_URL.'/'.$id.'/overview');
                    }
                    return $reqs;
                });
            } catch (Throwable $e) {
                Log::warning('NbaTodaySlateService: profile pool failed', [
                    'count' => count($chunk),
                    'error' => $e->getMessage(),
                ]);
                foreach ($chunk as $id) {
                    $result[$id] = null;
                }
                continue;
            }

            foreach ($chunk as $id) {
                $resp = $responses["p:{$id}"] ?? null;
                $meta = $rosterIndex[$id] ?? null;
                $profile = $this->assembleProfile($id, $resp, is_array($meta) ? $meta : []);
                Cache::put(
                    CacheSchema::key('nba.player.profile', $id),
                    $profile,
                    self::PLAYER_TTL,
                );
                $result[$id] = $profile;
            }
        }

        return $result;
    }

    private function assembleProfile(int $id, mixed $resp, array $rosterMeta): ?NbaPlayerProfile
    {
        if (! $resp instanceof Response || ! $resp->successful()) {
            return null;
        }
        $body = $resp->json();
        if (! is_array($body)) {
            return null;
        }

        // ESPN's overview endpoint ships `statistics.splits[0].stats` as
        // an ordered array keyed by a parallel labels array. We walk
        // `labels` to map name → index then pluck PPG / FGA / MPG.
        $labels = $body['statistics']['labels'] ?? [];
        $stats  = $body['statistics']['splits'][0]['stats'] ?? [];
        if (! is_array($labels) || ! is_array($stats) || $labels === [] || $stats === []) {
            // Fall back to roster-only shell so the row still renders.
            return new NbaPlayerProfile(
                nbaId:          $id,
                name:           (string) ($rosterMeta['name'] ?? ''),
                team:           (string) ($rosterMeta['team'] ?? ''),
                position:       (string) ($rosterMeta['position'] ?? ''),
                ppg:            null,
                fgaPerGame:     null,
                minutesPerGame: null,
                usageRate:      null,
                isStarter:      false,
                headshot:       'https://a.espncdn.com/i/headshots/nba/players/full/'.$id.'.png',
            );
        }

        $pluck = function (string $wanted) use ($labels, $stats): ?float {
            foreach ($labels as $i => $label) {
                if (strcasecmp((string) $label, $wanted) === 0 && isset($stats[$i])) {
                    $v = $stats[$i];
                    return is_numeric($v) ? (float) $v : null;
                }
            }
            return null;
        };

        $ppg = $pluck('PTS');
        $fga = $pluck('FGA');
        $mpg = $pluck('MIN');
        $usage = $pluck('USG%') ?? $pluck('USG');
        $gp = $pluck('GP');

        return new NbaPlayerProfile(
            nbaId:          $id,
            name:           (string) ($rosterMeta['name'] ?? ''),
            team:           (string) ($rosterMeta['team'] ?? ''),
            position:       (string) ($rosterMeta['position'] ?? ''),
            ppg:            $ppg,
            fgaPerGame:     $fga,
            minutesPerGame: $mpg,
            usageRate:      $usage,
            isStarter:      false, // flipped later by flagStarters()
            headshot:       'https://a.espncdn.com/i/headshots/nba/players/full/'.$id.'.png',
            gamesPlayed:    $gp !== null ? (int) $gp : null,
        );
    }

    /**
     * Walk the slate once; stamp gold / silver / bronze on the top three
     * nbaScore.score cross-game. Matches the MLB / NFL / NHL podium
     * contract.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function assignMedals(array &$slate): void
    {
        $ranked = [];
        foreach ($slate as $gi => $game) {
            foreach ($game['players'] as $pi => $p) {
                $s = $p['nbaScore']['score'] ?? null;
                if (! is_numeric($s)) {
                    continue;
                }
                $ranked[] = ['gi' => $gi, 'pi' => $pi, 'score' => (int) $s];
            }
        }
        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);
        foreach (['gold', 'silver', 'bronze'] as $k => $medal) {
            if (! isset($ranked[$k])) {
                break;
            }
            $gi = $ranked[$k]['gi'];
            $pi = $ranked[$k]['pi'];
            if (isset($slate[$gi]['players'][$pi])) {
                $slate[$gi]['players'][$pi]['nbaScore']['medal'] = $medal;
            }
        }
    }
}
