<?php

namespace App\Services\TodaySlate;

use App\Data\MlbStadiums;
use App\Dtos\BatterProfile;
use App\Dtos\HrScore;
use App\Dtos\MlbLineup;
use App\Dtos\VegasImplied;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\BatterSplitsService;
use App\Services\Betting\VegasImpliedService;
use App\Services\FlagService;
use App\Services\Matchup\MlbMatchupService;
use App\Services\Mlb\UmpireProfileService;
use App\Services\MlbActiveRosterService;
use App\Services\MlbLineupService;
use App\Services\PitcherArsenalService;
use App\Services\PlayerStatsService;
use App\Services\Probability\ProbabilityEngine;
use App\Services\Reads\CareerBaselineService;
use App\Services\Reads\ReadGeneratorService;
use App\Services\RecentFormService;
use App\Services\Scoring\HrScoreService;
use App\Services\WeatherService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * TodaySlateService — assemble the "today's slate" the owner sees on /today.
 *
 * Not a projection service. Every number this class hands back is a call into
 * an existing service (ProbabilityEngine, WeatherService, MlbStadiums,
 * MlbMatchupService); TodaySlate only stitches them together for one day.
 *
 * Data flow:
 *   1. MLB StatsAPI schedule → today's games with probable pitchers.
 *   2. For each game, load home team's roster from public/players/mlb.json,
 *      filter to hitters (position ∉ {P, SP, RP}).
 *   3. Fetch every team hitter's BatterProfile in one Http::pool round-trip
 *      and rank the roster DESC by ISO (isolated power); take the top 5.
 *      Star power — not alphabetical order — decides which 5 players you see.
 *   4. Build a draft Flag per surviving hitter, auto-populating sport_data
 *      from park index, WeatherService reading, and MlbMatchupService for
 *      the pitcher HR/9 + FB% signals.
 *   5. Run ProbabilityEngine::computeForWithBatter() on each draft (reusing
 *      the profile from step 3, never re-fetched).
 *   6. Sort players by score desc within each game.
 *
 * The entire slate is cached 30 minutes per date so repeated /today loads
 * don't re-scan the roster or hit the schedule endpoint.
 *
 * All external calls are best-effort. On any failure → empty array (or the
 * partial slate assembled so far). The page must render gracefully with no
 * games.
 */
class TodaySlateService
{
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    private const SPORT_ID_MLB = 1;

    private const TIMEOUT_SECONDS = 8;

    /** 30 minutes per date. */
    private const CACHE_TTL_SECONDS = 1800;

    /**
     * Cache-key schema version. BUMP THIS whenever the slate payload shape
     * changes OR any DTO the slate carries (BatterProfile, HrScore, etc.)
     * gains / renames / removes a property. Old caches auto-invalidate
     * because their keys no longer match, so we never hit the "incomplete
     * class object" unserialize crash again.
     *
     * History:
     *   v3 — 2026-09-20 · rank-rail hex colors, both-teams slate, HrScore.
     *   v2 — 2026-09-19 · added HrScore / TdScore DTOs.
     *   v1 — original.
     */
    private const CACHE_SCHEMA_VERSION = 'v3';

    /** Non-hitter position codes filtered out of the roster. */
    private const NON_HITTER_POS = ['P', 'SP', 'RP'];

    /** How many hitters per game to score. */
    private const PLAYERS_PER_GAME = 5;

    /**
     * Pitcher season HR/9 threshold above which the "pitcher_hr9_favorable"
     * factor flips true (league avg ~1.2; ≥ 1.30 = HR-prone tail).
     */
    private const PITCHER_HR9_FAVORABLE_MIN = 1.30;

    /**
     * Fastball-share threshold (in %) above which the "pitcher_fb_rate_favorable"
     * factor flips true. Panel pitch_mix rows sum to ≤ 100.
     */
    private const PITCHER_FB_FAVORABLE_MIN = 55.0;

    public function __construct(
        private readonly ProbabilityEngine $probability,
        private readonly WeatherService $weather,
        private readonly MlbMatchupService $matchup,
        private readonly PlayerStatsService $playerStats,
        private readonly RecentFormService $recentForm,
        private readonly BatterSplitsService $batterSplits,
        private readonly HrScoreService $hrScoreService,
        private readonly PitcherArsenalService $pitcherArsenal,
        private readonly MlbActiveRosterService $activeRoster,
        private readonly MlbLineupService $lineupService,
        private readonly VegasImpliedService $vegas,
        private readonly UmpireProfileService $umpire,
        private readonly CareerBaselineService $careerBaseline,
        private readonly ReadGeneratorService $readGenerator,
    ) {
    }

    /**
     * Return the assembled slate for the given date (today by default).
     *
     * @return array<int, array{
     *     home_team: string,
     *     away_team: string,
     *     starter_home: ?string,
     *     starter_home_hand: ?string,
     *     starter_home_mlb_id: ?int,
     *     starter_away: ?string,
     *     starter_away_hand: ?string,
     *     starter_away_mlb_id: ?int,
     *     starter_away_hr9: ?float,
     *     starter_away_arsenal: ?array<string, mixed>,
     *     lineup_confirmed: bool,
     *     players: array<int, array{
     *         name: string,
     *         mlb_id: ?int,
     *         team: string,
     *         position: ?string,
     *         position_hand: ?string,
     *         probability_score: ?float,
     *         top_modifiers: array<int, string>,
     *         batter: ?array{
     *             powerTier: string,
     *             bats: string,
     *             lineupSpot: ?int,
     *             handedness_edge: ?string,
     *         },
     *         lineup_spot: ?int,
     *     }>,
     * }>
     */
    public function slateFor(?CarbonImmutable $date = null): array
    {
        $when = $date ?? CarbonImmutable::now(config('app.timezone'));
        $dateStr = $when->toDateString();

        $cacheKey = \App\Support\CacheSchema::key('today_slate.mlb', $dateStr);

        return Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($dateStr) {
            return $this->buildSlate($dateStr);
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildSlate(string $dateStr): array
    {
        $games = $this->fetchSchedule($dateStr);
        if ($games === []) {
            return [];
        }

        $roster = $this->loadRoster();
        if ($roster === []) {
            return [];
        }

        // ONE ESPN scoreboard call for the whole date — populates a
        // map keyed 'AWAY@HOME' so each game payload can read its own
        // total + implied runs without another network hop. Fail-soft
        // to an empty map, in which case implied chips just don't
        // render and everything else keeps working.
        $vegasMap = [];
        try {
            $vegasMap = $this->vegas->forMlbDate(CarbonImmutable::parse($dateStr));
        } catch (Throwable $e) {
            Log::warning('TodaySlateService: vegas fetch failed', [
                'date'  => $dateStr,
                'error' => $e->getMessage(),
            ]);
        }

        $slate = [];

        foreach ($games as $game) {
            $homeAbbr = $game['home_abbr'];
            $awayAbbr = $game['away_abbr'];
            $vegasKey = strtoupper($awayAbbr).'@'.strtoupper($homeAbbr);
            $vegas    = $vegasMap[$vegasKey] ?? null;

            // Star-power sort per team: fetch every hitter's BatterProfile in
            // one Http::pool round-trip and rank by ISO desc so real HR threats
            // surface above alphabet-early bench bats.
            $homeHitters = $this->hittersForTeam($roster, $homeAbbr);
            $awayHitters = $this->hittersForTeam($roster, $awayAbbr);

            // Prefer CONFIRMED lineup when the clubhouse has posted it (60-
            // 120 min before first pitch). This drops rest-day hitters and
            // late scratches the 26-man filter cannot see. Applied per side
            // so a game with one lineup posted still filters that side
            // while the other falls back to the 26-man.
            $lineup       = $this->fetchLineup($game['game_pk'] ?? null);
            $homeSpots    = [];
            $awaySpots    = [];
            $lineupPosted = $lineup !== null && $lineup->hasConfirmedLineup();

            if ($lineup !== null && $lineup->homePlayers !== []) {
                $homeSpots   = $lineup->lineupSpotMap('home');
                $homeHitters = $this->filterToLineup($homeHitters, $homeSpots);
            } else {
                // Fall back to 26-man active roster. mlb.json is the full
                // 40-man; empty result from the service = "no filter" (a
                // StatsAPI hiccup) — we prefer to show every hitter over
                // blanking the game.
                $homeHitters = $this->filterToActive($homeHitters, $homeAbbr);
            }

            if ($lineup !== null && $lineup->awayPlayers !== []) {
                $awaySpots   = $lineup->lineupSpotMap('away');
                $awayHitters = $this->filterToLineup($awayHitters, $awaySpots);
            } else {
                $awayHitters = $this->filterToActive($awayHitters, $awayAbbr);
            }

            if ($homeHitters === [] && $awayHitters === []) {
                continue;
            }

            $homeProfiles = $this->fetchBatterProfilesFor($homeHitters);
            $awayProfiles = $this->fetchBatterProfilesFor($awayHitters);

            // Layer the confirmed lineup spot onto every profile so the
            // formula's lineup-spot modifier (top-of-order +2pp, bottom
            // -2pp) actually fires. Before this feature we never knew the
            // spot; BatterProfile.lineupSpot was always null.
            $homeProfiles = $this->enrichProfilesWithLineupSpot($homeProfiles, $homeSpots);
            $awayProfiles = $this->enrichProfilesWithLineupSpot($awayProfiles, $awaySpots);

            $homePlayers  = $this->rankByStarPower($homeHitters, $homeProfiles, self::PLAYERS_PER_GAME);
            $awayPlayers  = $this->rankByStarPower($awayHitters, $awayProfiles, self::PLAYERS_PER_GAME);

            // Park + weather are shared by BOTH sides — they're playing in
            // the home team's stadium.
            $parkFavorable = MlbStadiums::parkHrIndex($homeAbbr) >= 105;
            $weather = null;
            try {
                $weather = $this->weather->forStadium($homeAbbr);
            } catch (Throwable $e) {
                $weather = null;
            }
            $windOut = $weather?->blowing_out === true;
            $tempFav = $weather !== null && $weather->temperature_f >= 70.0;

            // Fetch BOTH pitcher matchup contexts. Home hitters face the AWAY
            // starter; away hitters face the HOME starter — need both.
            $awayPitcherCtx = $this->fetchMatchupContext($homeAbbr, $dateStr); // pitcher facing home = away starter
            $homePitcherCtx = $this->fetchMatchupContext($awayAbbr, $dateStr); // pitcher facing away = home starter

            // Home-plate umpire tendency — dark-shippable behind
            // `features.mlb_umpire_panel`. Flag off → service short-circuits
            // to null with no HTTP calls, so this costs nothing until the
            // opening-day env flip. Null-safe downstream: both the drawer
            // section and the HrScore nudge gate on a non-null DTO.
            $umpireProfile = null;
            try {
                $gamePk = $game['game_pk'] ?? null;
                if (is_numeric($gamePk)) {
                    $umpireProfile = $this->umpire->forGame((int) $gamePk);
                }
            } catch (Throwable $e) {
                $umpireProfile = null;
            }

            // Score home hitters vs AWAY starter, then away hitters vs HOME
            // starter — same helper, different pitcher context per side.
            $homeScored = $this->scoreHittersVsPitcher(
                players:       $homePlayers,
                profiles:      $homeProfiles,
                pitcherCtx:    $awayPitcherCtx,
                pitcherHand:   $game['starter_away_hand'],
                parkFavorable: $parkFavorable,
                windOut:       $windOut,
                tempFav:       $tempFav,
                lineupSpots:   $homeSpots,
                umpire:        $umpireProfile,
            );
            $awayScored = $this->scoreHittersVsPitcher(
                players:       $awayPlayers,
                profiles:      $awayProfiles,
                pitcherCtx:    $homePitcherCtx,
                pitcherHand:   $game['starter_home_hand'],
                parkFavorable: $parkFavorable,
                windOut:       $windOut,
                tempFav:       $tempFav,
                lineupSpots:   $awaySpots,
                umpire:        $umpireProfile,
            );

            // Stamp per-player team_implied so the pick card can render
            // the Vegas heat chip without a second lookup. Home-side
            // players get the home implied; away-side get the away
            // implied. Null when the book hasn't posted a line yet.
            $homeImplied = $vegas?->impliedFor($homeAbbr, $homeAbbr, $awayAbbr);
            $awayImplied = $vegas?->impliedFor($awayAbbr, $homeAbbr, $awayAbbr);
            foreach ($homeScored as &$hs) {
                $hs['team_implied'] = $homeImplied;
                $hs['team_implied_tier'] = VegasImplied::heatTier($homeImplied, 'mlb');
            }
            unset($hs);
            foreach ($awayScored as &$as) {
                $as['team_implied'] = $awayImplied;
                $as['team_implied_tier'] = VegasImplied::heatTier($awayImplied, 'mlb');
            }
            unset($as);

            $scored = array_merge($homeScored, $awayScored);

            // Sort combined desc by score (null last).
            usort($scored, function ($a, $b) {
                $as = $a['probability_score'];
                $bs = $b['probability_score'];
                if ($as === $bs) {
                    return 0;
                }
                if ($as === null) {
                    return 1;
                }
                if ($bs === null) {
                    return -1;
                }
                return $bs <=> $as;
            });

            // Prefetch BOTH starters' arsenals so the /today analysis drawer
            // renders instantly without a second HTTP hop, whether the tapped
            // hitter is HOME (facing the away starter) or AWAY (facing the
            // home starter). PitcherArsenalService is cached 6h so repeat
            // builds are a no-op. Null / failure → drawer omits the section.
            $awayArsenalPayload = $this->fetchArsenalPayload($game['starter_away_mlb_id'] ?? null);
            $homeArsenalPayload = $this->fetchArsenalPayload($game['starter_home_mlb_id'] ?? null);

            $slate[] = [
                'home_team'             => $homeAbbr,
                'away_team'             => $awayAbbr,
                'starter_home'          => $game['starter_home'],
                'starter_home_hand'     => $game['starter_home_hand'],
                'starter_home_mlb_id'   => $game['starter_home_mlb_id'] ?? null,
                'starter_home_hr9'      => $homePitcherCtx?->season_hr9,
                'starter_home_arsenal'  => $homeArsenalPayload,
                'starter_away'          => $game['starter_away'],
                'starter_away_hand'     => $game['starter_away_hand'],
                'starter_away_mlb_id'   => $game['starter_away_mlb_id'] ?? null,
                'starter_away_hr9'      => $awayPitcherCtx?->season_hr9,
                'starter_away_arsenal'  => $awayArsenalPayload,
                'lineup_confirmed'      => $lineupPosted,
                'vegas_total'           => $vegas?->total,
                'vegas_spread_home'     => $vegas?->spread_home,
                'vegas_home_implied'    => $vegas?->home_implied,
                'vegas_away_implied'    => $vegas?->away_implied,
                // Flag-gated inside the service — null here when
                // `features.mlb_umpire_panel` is off, so the drawer's
                // guard skips rendering the section with no further flag
                // check needed at the view layer.
                'umpire'                => $umpireProfile?->toLivewire(),
                'players'               => $scored,
            ];
        }

        $this->attachReads($slate);
        $this->assignMedals($slate);
        // Historical hit-rate badge — "picks like this went N% last
        // 60 days". Fail-soft inside the service; a lookup error
        // simply omits the badge.
        app(\App\Services\Backtest\PickHistoricalRateService::class)
            ->attachToSlate($slate, 'mlb');

        return $slate;
    }

    /**
     * Attach the two-line Daily Read strip to the top-5 picks across the
     * slate (ranked by hrScore.score DESC). For MLB the volume line
     * compares recent HRs (last 10 games via hrScore.recentHr) against
     * SEASON HR totals pulled by CareerBaselineService — matches the
     * hand-written "N HR last 10, M season" shape Daniel uses.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function attachReads(array &$slate): void
    {
        $ranked = [];
        $impliedList = [];
        foreach ($slate as $gi => $game) {
            foreach ($game['players'] as $pi => $p) {
                $hr = $p['hrScore']['score'] ?? null;
                if (is_numeric($hr)) {
                    $ranked[] = ['gi' => $gi, 'pi' => $pi, 'score' => (int) $hr];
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
        foreach ($top5 as $r) {
            $id = $slate[$r['gi']]['players'][$r['pi']]['mlb_id'] ?? null;
            if (is_numeric($id)) {
                $ids[] = (int) $id;
            }
        }
        try {
            $this->careerBaseline->warmMany('mlb', $ids);
        } catch (Throwable $e) {
            Log::info('TodaySlate: career-baseline warm failed', ['error' => $e->getMessage()]);
        }

        foreach ($top5 as $r) {
            $gi = $r['gi']; $pi = $r['pi'];
            $player = $slate[$gi]['players'][$pi];
            $game   = $slate[$gi];
            $id     = (int) ($player['mlb_id'] ?? 0);
            $career = $id > 0 ? $this->careerBaseline->getCached('mlb', $id) : null;

            // MLB-specific: layer the recent-10 HR count onto the baseline
            // as `volumeCurrent` so the generator's line 1 reads
            // "N HR last 10 games, M season".
            if ($career !== null) {
                $recentHr = $player['hrScore']['recentHr'] ?? null;
                if (is_numeric($recentHr)) {
                    $career = new \App\Dtos\CareerBaseline(
                        sport:         $career->sport,
                        volumeCurrent: (float) $recentHr,
                        volumeCareer:  $career->volumeCareer,
                        volumeLabel:   $career->volumeLabel,
                        gamesSample:   $career->gamesSample,
                    );
                }
            }
            $spotTier = $this->readGenerator->slateSpotTier(
                is_numeric($player['team_implied'] ?? null) ? (float) $player['team_implied'] : null,
                $impliedList,
            );
            try {
                $read = $this->readGenerator->generateFor($player, $game, 'mlb', $career, $spotTier);
            } catch (Throwable $e) {
                $read = null;
            }
            if ($read !== null) {
                $slate[$gi]['players'][$pi]['read'] = $read;
            }
        }
    }

    /**
     * Rank every scored hitter across the entire slate by hrScore.score DESC
     * and stamp 'gold' / 'silver' / 'bronze' on the top three. Medals are
     * scarce by construction — exactly three per slate — so the blade can
     * treat them as a signal, not a suggestion.
     *
     * Mutates $slate in place (medals are added to the players list under
     * each game). Hitters without a computed hrScore are ineligible for a
     * medal and are skipped during ranking.
     *
     * @param  array<int, array<string, mixed>>  $slate
     */
    private function assignMedals(array &$slate): void
    {
        // Collect index pairs (gameIdx, playerIdx) with a numeric score so
        // the sort has O(N) memory instead of copying full payloads.
        $ranked = [];
        foreach ($slate as $gi => $game) {
            foreach ($game['players'] as $pi => $p) {
                $hr = $p['hrScore'] ?? null;
                if (! is_array($hr) || ! isset($hr['score'])) {
                    continue;
                }
                $ranked[] = [
                    'gi'    => $gi,
                    'pi'    => $pi,
                    'score' => (int) $hr['score'],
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
            $existing = $slate[$row['gi']]['players'][$row['pi']]['hrScore'] ?? null;
            if (! is_array($existing)) {
                continue;
            }
            $existing['medal'] = $medal;
            $slate[$row['gi']]['players'][$row['pi']]['hrScore'] = $existing;
        }
    }

    /**
     * Serialise an HrScore into the plain-array shape the blade consumes.
     * Null when there is no computed score (game-level probability failed
     * upstream), so the view can suppress the whole HR-score block.
     *
     * @return array{score:int, tier:string, medal:?string, recentHr:?int, splitOps:?float, pitcherTag:string, breakdown:array<int, array{label:string, delta:float}>}|null
     */
    private function hrScorePayload(?HrScore $hrScore): ?array
    {
        if ($hrScore === null) {
            return null;
        }

        return [
            'score'      => $hrScore->score,
            'tier'       => $hrScore->tier,
            'medal'      => $hrScore->medal,
            'recentHr'   => $hrScore->recentHr,
            'splitOps'   => $hrScore->splitOps,
            'pitcherTag' => $hrScore->pitcherTag,
            'breakdown'  => $hrScore->breakdown,
        ];
    }

    /**
     * Hit MLB StatsAPI schedule for the date.
     *
     * @return array<int, array{
     *     home_abbr: string,
     *     away_abbr: string,
     *     starter_home: ?string,
     *     starter_home_hand: ?string,
     *     starter_away: ?string,
     *     starter_away_hand: ?string,
     * }>
     */
    private function fetchSchedule(string $date): array
    {
        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::MLB_BASE.'/schedule', [
                    'sportId' => self::SPORT_ID_MLB,
                    'date'    => $date,
                    'hydrate' => 'probablePitcher(note),team',
                ]);
        } catch (Throwable $e) {
            Log::warning('TodaySlateService: schedule HTTP failed', [
                'date'  => $date,
                'error' => $e->getMessage(),
            ]);
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $dates = data_get($response->json(), 'dates', []);
        if (! is_array($dates)) {
            return [];
        }

        $out = [];

        foreach ($dates as $day) {
            $games = data_get($day, 'games', []);
            if (! is_array($games)) {
                continue;
            }
            foreach ($games as $game) {
                $awayAbbr = strtoupper((string) data_get($game, 'teams.away.team.abbreviation', ''));
                $homeAbbr = strtoupper((string) data_get($game, 'teams.home.team.abbreviation', ''));
                if ($awayAbbr === '' || $homeAbbr === '') {
                    continue;
                }

                $starterHome = data_get($game, 'teams.home.probablePitcher.fullName');
                $starterAway = data_get($game, 'teams.away.probablePitcher.fullName');
                $handHome = data_get($game, 'teams.home.probablePitcher.pitchHand.code');
                $handAway = data_get($game, 'teams.away.probablePitcher.pitchHand.code');
                $idHome = data_get($game, 'teams.home.probablePitcher.id');
                $idAway = data_get($game, 'teams.away.probablePitcher.id');
                $gamePk = data_get($game, 'gamePk');

                $out[] = [
                    'home_abbr'           => $homeAbbr,
                    'away_abbr'           => $awayAbbr,
                    'game_pk'             => is_numeric($gamePk) ? (int) $gamePk : null,
                    'starter_home'        => is_string($starterHome) && $starterHome !== '' ? $starterHome : null,
                    'starter_home_hand'   => in_array($handHome, ['L', 'R'], true) ? $handHome : null,
                    'starter_home_mlb_id' => is_numeric($idHome) ? (int) $idHome : null,
                    'starter_away'        => is_string($starterAway) && $starterAway !== '' ? $starterAway : null,
                    'starter_away_hand'   => in_array($handAway, ['L', 'R'], true) ? $handAway : null,
                    'starter_away_mlb_id' => is_numeric($idAway) ? (int) $idAway : null,
                ];
            }
        }

        return $out;
    }

    /**
     * Load and cache the MLB roster JSON. Returns the raw players array or [].
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadRoster(): array
    {
        $path = public_path('players/mlb.json');
        if (! is_readable($path)) {
            return [];
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return [];
        }

        $json = json_decode($raw, true);
        $players = is_array($json) ? ($json['players'] ?? []) : [];

        return is_array($players) ? $players : [];
    }

    /**
     * Filter roster to the given team's hitters, sorted alphabetically as
     * a stable base order. Returns the FULL team roster — the top-N slice
     * happens later in rankByStarPower() after we have ISO data.
     *
     * @param  array<int, array<string, mixed>>  $roster
     * @return array<int, array<string, mixed>>
     */
    private function hittersForTeam(array $roster, string $team): array
    {
        $needle = strtoupper($team);
        $hitters = [];

        foreach ($roster as $p) {
            if (! is_array($p)) {
                continue;
            }
            $rowTeam = strtoupper((string) ($p['team'] ?? ''));
            if ($rowTeam !== $needle) {
                continue;
            }
            $pos = (string) ($p['pos'] ?? '');
            if (in_array($pos, self::NON_HITTER_POS, true)) {
                continue;
            }
            $hitters[] = $p;
        }

        usort($hitters, function ($a, $b) {
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return $hitters;
    }

    /**
     * Fetch every hitter's BatterProfile in a single Http::pool round-trip
     * (via PlayerStatsService::getBatterProfilesBatch) so the /today slate
     * assembles in one network burst per team instead of one call per
     * player. Returns an mlbId → ?BatterProfile map covering EVERY input
     * hitter — missing ids and upstream misses both map to null so the
     * caller can index into the result without re-checking.
     *
     * Never throws: a full-batch failure is swallowed and every hitter
     * simply comes back with null. That mirrors the previous
     * per-invocation try/catch around getBatterProfile().
     *
     * @param  array<int, array<string, mixed>>  $hitters
     * @return array<int, ?BatterProfile>
     */
    private function fetchBatterProfilesFor(array $hitters): array
    {
        $ids = [];
        foreach ($hitters as $h) {
            $mlbId = isset($h['mlb_id']) ? (int) $h['mlb_id'] : 0;
            if ($mlbId > 0) {
                $ids[] = $mlbId;
            }
        }

        if ($ids === []) {
            return [];
        }

        try {
            return $this->playerStats->getBatterProfilesBatch($ids);
        } catch (Throwable $e) {
            Log::warning('TodaySlateService: batch batter profile fetch failed', [
                'count' => count($ids),
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Rank the full team hitter list by star power (BatterProfile ISO desc)
     * and take the top N. Hitters with no profile — or a profile with null
     * ISO — sort to the bottom of the list but are NOT dropped from the
     * pool: a single missing StatsAPI response should never remove a real
     * player from the slate. Ties break alphabetically so the ordering is
     * deterministic across runs (the input list is already alpha-sorted).
     *
     * @param  array<int, array<string, mixed>>  $hitters
     * @param  array<int, ?BatterProfile>        $profiles
     * @return array<int, array<string, mixed>>
     */
    private function rankByStarPower(array $hitters, array $profiles, int $take): array
    {
        // Zip each hitter with its own ISO so the sort comparator stays
        // O(1) per comparison — no repeated map lookups during usort().
        $indexed = [];
        foreach ($hitters as $i => $h) {
            $mlbId = isset($h['mlb_id']) ? (int) $h['mlb_id'] : 0;
            $profile = $mlbId > 0 ? ($profiles[$mlbId] ?? null) : null;
            $indexed[] = [
                'row'   => $h,
                'iso'   => $profile?->iso, // null = unranked; sorts last
                'order' => $i,             // stable alphabetical tiebreak
            ];
        }

        usort($indexed, function ($a, $b) {
            $ai = $a['iso'];
            $bi = $b['iso'];

            // Both null → keep alphabetical order.
            if ($ai === null && $bi === null) {
                return $a['order'] <=> $b['order'];
            }
            // A single null sorts last.
            if ($ai === null) {
                return 1;
            }
            if ($bi === null) {
                return -1;
            }
            // Both present: DESC by ISO, alpha on ties.
            $cmp = $bi <=> $ai;
            return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
        });

        return array_map(
            fn ($e) => $e['row'],
            array_slice($indexed, 0, $take),
        );
    }

    /**
     * Fetch the confirmed lineup for a game, or null when the lineup is
     * not posted yet or when the schedule row is missing a gamePk (fixture
     * / test scenarios). Never throws — an upstream failure downgrades
     * this game to the 26-man fallback path.
     */
    private function fetchLineup(?int $gamePk): ?MlbLineup
    {
        if ($gamePk === null || $gamePk <= 0) {
            return null;
        }
        try {
            return $this->lineupService->getLineupForGame($gamePk);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Keep only the hitters whose mlb_id appears in the confirmed lineup
     * spot map. When the map is empty we return the input unchanged so a
     * partial-lineup fallback still works.
     *
     * @param  array<int, array<string, mixed>>  $hitters
     * @param  array<int, int>                   $lineupSpots  mlbId → 1-9
     * @return array<int, array<string, mixed>>
     */
    private function filterToLineup(array $hitters, array $lineupSpots): array
    {
        if ($lineupSpots === []) {
            return $hitters;
        }

        return array_values(array_filter($hitters, static function ($h) use ($lineupSpots) {
            $id = $h['mlb_id'] ?? null;
            return is_numeric($id) && isset($lineupSpots[(int) $id]);
        }));
    }

    /**
     * Rebuild each BatterProfile so its `lineupSpot` reflects the confirmed
     * lineup (when known). BatterProfile is readonly, so a mismatched spot
     * requires cloning the DTO. Profiles whose id is not in the map are
     * left as-is (lineupSpot stays null → formula skips the modifier).
     *
     * @param  array<int, ?BatterProfile>  $profiles
     * @param  array<int, int>             $lineupSpots
     * @return array<int, ?BatterProfile>
     */
    private function enrichProfilesWithLineupSpot(array $profiles, array $lineupSpots): array
    {
        if ($lineupSpots === []) {
            return $profiles;
        }

        foreach ($profiles as $mlbId => $profile) {
            if (! $profile instanceof BatterProfile) {
                continue;
            }
            $spot = $lineupSpots[$mlbId] ?? null;
            if ($spot === null || $spot === $profile->lineupSpot) {
                continue;
            }
            $profiles[$mlbId] = new BatterProfile(
                mlbId:      $profile->mlbId,
                name:       $profile->name,
                bats:       $profile->bats,
                slg:        $profile->slg,
                iso:        $profile->iso,
                lineupSpot: $spot,
                powerTier:  $profile->powerTier,
            );
        }

        return $profiles;
    }

    /**
     * Intersect a roster-JSON hitter list with the team's live 26-man active
     * roster so injured / optioned players never surface on the slate. When
     * the active-roster service returns [] (transient StatsAPI failure or an
     * unknown team code), we pass through the input unchanged — better to
     * show a possibly-injured hitter than blank the entire team card.
     *
     * @param  array<int, array<string, mixed>>  $hitters
     * @return array<int, array<string, mixed>>
     */
    private function filterToActive(array $hitters, string $teamCode): array
    {
        $activeIds = $this->activeRoster->getActiveMlbIds($teamCode);
        if ($activeIds === []) {
            return $hitters;
        }
        $activeSet = array_flip($activeIds); // O(1) membership

        return array_values(array_filter($hitters, static function ($h) use ($activeSet) {
            $mlbId = $h['mlb_id'] ?? null;
            return is_numeric($mlbId) && isset($activeSet[(int) $mlbId]);
        }));
    }

    /**
     * Fetch a pitcher's arsenal as a Livewire-ready payload. Wraps
     * PitcherArsenalService with the null-guard + try/catch every caller in
     * this file needs. Cached inside the service (6h TTL) so repeat calls
     * within the day are free.
     *
     * @return array<string, mixed>|null
     */
    private function fetchArsenalPayload(?int $pitcherMlbId): ?array
    {
        if (! is_int($pitcherMlbId) || $pitcherMlbId <= 0) {
            return null;
        }
        try {
            $arsenal = $this->pitcherArsenal->getArsenal($pitcherMlbId);
            return $arsenal?->toLivewire();
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Fetch the MlbMatchupContext for a team's own STARTER — i.e. the pitcher
     * who is opposing hitters from the OTHER side. Cached inside MatchupService
     * (3h TTL) so calling it once per team per game is cheap. Returns null on
     * any failure so a bad ESPN response doesn't kill the whole slate.
     */
    private function fetchMatchupContext(string $teamForContext, string $dateStr): ?\App\Dtos\MlbMatchupContext
    {
        try {
            $probe = new Flag();
            $probe->sport = Sport::MLB;
            $probe->team = $teamForContext;
            $probe->player_name = 'probe';
            $probe->flagged_date = $dateStr;
            return $this->matchup->forFlag($probe);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Score every hitter in `$players` against a specific pitcher's matchup
     * context. Extracted from buildSlate() so it can be called once for the
     * home lineup (facing the away starter) and once for the away lineup
     * (facing the home starter). Each pitcher has its own HR/9, pitch mix,
     * and hand.
     *
     * @param  array<int, array<string, mixed>>  $players
     * @param  array<int, ?\App\Dtos\BatterProfile>  $profiles  keyed by mlb_id
     * @return array<int, array<string, mixed>>  scored slate items ready for merge
     */
    /**
     * @param  array<int, int>  $lineupSpots  mlbId → 1-9, empty when lineup unavailable
     * @param  ?\App\Dtos\UmpireProfile  $umpire  shared umpire profile for the game, null when the flag is off or lookup missed
     */
    private function scoreHittersVsPitcher(
        array $players,
        array $profiles,
        ?\App\Dtos\MlbMatchupContext $pitcherCtx,
        ?string $pitcherHand,
        bool $parkFavorable,
        bool $windOut,
        bool $tempFav,
        array $lineupSpots = [],
        ?\App\Dtos\UmpireProfile $umpire = null,
    ): array {
        $pitcherHr9Fav = false;
        $pitcherFbFav  = false;
        $pitcherHrPer9 = $pitcherCtx?->season_hr9;
        if ($pitcherCtx !== null) {
            if ($pitcherCtx->season_hr9 !== null
                && $pitcherCtx->season_hr9 >= self::PITCHER_HR9_FAVORABLE_MIN) {
                $pitcherHr9Fav = true;
            }
            foreach ($pitcherCtx->pitch_mix as $row) {
                if (($row['pitch'] ?? null) === 'Fastball'
                    && ((float) ($row['usage_pct'] ?? 0)) >= self::PITCHER_FB_FAVORABLE_MIN) {
                    $pitcherFbFav = true;
                    break;
                }
            }
        }

        $scored = [];
        foreach ($players as $p) {
            $mlbId = isset($p['mlb_id']) ? (int) $p['mlb_id'] : 0;
            $batterProfile = $profiles[$mlbId] ?? null;

            $draft = $this->draftFlagFor(
                $p,
                $parkFavorable,
                $windOut,
                $tempFav,
                $pitcherHr9Fav,
                $pitcherFbFav,
                $pitcherHand,
            );

            $result = null;
            try {
                $result = $this->probability->computeForWithBatter($draft, $batterProfile);
                $score = $result->score;
                $topMods = $this->topModifierLabels($result->modifiers, 3);
            } catch (Throwable $e) {
                $score = null;
                $topMods = [];
            }

            $hrScore = null;
            if ($result !== null) {
                $recent = null;
                $splits = null;
                if ($mlbId > 0) {
                    try {
                        $recent = $this->recentForm->getRecentForm($mlbId);
                    } catch (Throwable $e) {
                        $recent = null;
                    }
                    try {
                        $splits = $this->batterSplits->getSplits($mlbId);
                    } catch (Throwable $e) {
                        $splits = null;
                    }
                }
                try {
                    $hrScore = $this->hrScoreService->compute(
                        $result,
                        $recent,
                        $splits,
                        $pitcherHrPer9,
                        in_array($pitcherHand, ['L', 'R'], true) ? $pitcherHand : 'U',
                        $batterProfile?->bats ?? 'R',
                        $umpire,
                    );
                } catch (Throwable $e) {
                    $hrScore = null;
                }
            }

            $scored[] = [
                'name'              => (string) $p['name'],
                'mlb_id'            => isset($p['mlb_id']) ? (int) $p['mlb_id'] : null,
                'team'              => (string) $p['team'],
                'position'          => isset($p['pos']) ? (string) $p['pos'] : null,
                'position_hand'     => $batterProfile?->bats,
                'probability_score' => $score,
                'top_modifiers'     => $topMods,
                'batter'            => $this->batterPayload($batterProfile, $pitcherHand),
                'hrScore'           => $this->hrScorePayload($hrScore),
                // 1-9 when the confirmed lineup is posted; null otherwise.
                // The blade uses this to render the LOCKED badge on the card.
                'lineup_spot'       => $lineupSpots[$mlbId] ?? null,
            ];
        }

        return $scored;
    }

    /**
     * Build an in-memory Flag for the probability engine. Never persisted.
     *
     * @param  array<string, mixed>  $player
     */
    private function draftFlagFor(
        array $player,
        bool $parkFav,
        bool $windOut,
        bool $tempFav,
        bool $pitcherHr9Fav,
        bool $pitcherFbFav,
        ?string $pitcherHand = null,
    ): Flag {
        $flag = new Flag();
        $flag->user_id = (int) (auth()->id() ?? 0);
        $flag->sport = Sport::MLB;
        $flag->player_name = (string) ($player['name'] ?? '');
        $flag->team = (string) ($player['team'] ?? '');
        $flag->position = isset($player['pos']) ? (string) $player['pos'] : null;

        $sportData = [
            // Game-level `platoon_advantage` stays OFF — the BatterProfile
            // handedness modifier is now the source of truth for the platoon
            // lift, and toggling this on would double-count it.
            'platoon_advantage'         => false,
            'pitcher_fb_rate_favorable' => $pitcherFbFav,
            'pitcher_hr9_favorable'     => $pitcherHr9Fav,
            'bullpen_favorable'         => false,
            'park_hr_factor_favorable'  => $parkFav,
            'wind_out'                  => $windOut,
            'temperature_favorable'     => $tempFav,
            'matchup_notes_favorable'   => false,
            // Consumed by MlbFormula::pitcherHandFor() when a BatterProfile
            // is passed to computeForWithBatter(). 'L'/'R' only; anything
            // else degrades gracefully to "no handedness modifier".
            'pitcher_hand'              => in_array($pitcherHand, ['L', 'R'], true) ? $pitcherHand : null,
        ];

        $flag->sport_data = $sportData;

        $aligned = 0;
        foreach ($sportData as $v) {
            if ($v === true) {
                $aligned++;
            }
        }
        $flag->factors_aligned = $aligned;
        $flag->factors_total = FlagService::factorsTotalForSport(Sport::MLB);

        return $flag;
    }

    /**
     * Flatten a BatterProfile into the compact sub-array the /today blade
     * consumes for its per-card badges. Returns null when there is no
     * profile at all (StatsAPI miss / rookie / call-up) so the view can
     * skip the batter block entirely.
     *
     * `handedness_edge` is pre-computed here — the view should never have
     * to know the matchup rules; it just renders the string when present.
     * Values are the same "L vs R" / "R vs L" / "S vs R" / "S vs L" tokens
     * a founder would say out loud. Same-handed matchups return null so no
     * pill is rendered.
     *
     * @return array{powerTier: string, bats: string, lineupSpot: ?int, handedness_edge: ?string}|null
     */
    private function batterPayload(?BatterProfile $profile, ?string $pitcherHand): ?array
    {
        if ($profile === null) {
            return null;
        }

        $bats = strtoupper($profile->bats);
        $hand = in_array($pitcherHand, ['L', 'R'], true) ? $pitcherHand : null;

        $edge = null;
        if ($hand !== null) {
            if ($bats === 'S') {
                $edge = "S vs {$hand}";
            } elseif ($bats === 'L' && $hand === 'R') {
                $edge = 'L vs R';
            } elseif ($bats === 'R' && $hand === 'L') {
                $edge = 'R vs L';
            }
        }

        return [
            'powerTier'       => $profile->powerTier,
            'bats'            => $bats,
            'lineupSpot'      => $profile->lineupSpot,
            'handedness_edge' => $edge,
        ];
    }

    /**
     * Pluck the top-N modifier labels from a ProbabilityResult's modifier list.
     *
     * @param  array<int, array{label: string, delta: float, rationale: string}>  $modifiers
     * @return array<int, string>
     */
    private function topModifierLabels(array $modifiers, int $n): array
    {
        // Modifiers are already applied lifts — sort by delta desc, take N.
        usort($modifiers, fn ($a, $b) => ($b['delta'] ?? 0) <=> ($a['delta'] ?? 0));
        return array_slice(
            array_map(fn ($m) => (string) ($m['label'] ?? ''), $modifiers),
            0,
            $n,
        );
    }
}
