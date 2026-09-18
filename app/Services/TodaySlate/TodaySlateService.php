<?php

namespace App\Services\TodaySlate;

use App\Data\MlbStadiums;
use App\Dtos\BatterProfile;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\FlagService;
use App\Services\Matchup\MlbMatchupService;
use App\Services\PlayerStatsService;
use App\Services\Probability\ProbabilityEngine;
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
 *      filter to hitters (position ∉ {P, SP, RP}), take top 5 alphabetical.
 *   3. Build a draft Flag per hitter, auto-populating sport_data from park
 *      index, WeatherService reading, and MlbMatchupService for the pitcher
 *      HR/9 + FB% signals.
 *   4. Run ProbabilityEngine::computeFor() on each draft.
 *   5. Sort players by score desc within each game.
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
     *     starter_away: ?string,
     *     starter_away_hand: ?string,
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
     *     }>,
     * }>
     */
    public function slateFor(?CarbonImmutable $date = null): array
    {
        $when = $date ?? CarbonImmutable::now(config('app.timezone'));
        $dateStr = $when->toDateString();

        $cacheKey = "today_slate:mlb:{$dateStr}";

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

        $slate = [];

        foreach ($games as $game) {
            $homeAbbr = $game['home_abbr'];
            $awayAbbr = $game['away_abbr'];

            $players = $this->hittersForTeam($roster, $homeAbbr);
            if ($players === []) {
                continue;
            }

            // Cache-worthy context once per home team:
            $parkFavorable = MlbStadiums::parkHrIndex($homeAbbr) >= 105;

            $weather = null;
            try {
                $weather = $this->weather->forStadium($homeAbbr);
            } catch (Throwable $e) {
                $weather = null;
            }

            $windOut = $weather?->blowing_out === true;
            $tempFav = $weather !== null
                && $weather->temperature_f >= 70.0;

            // Fetch matchup context ONCE per home team using a probe flag.
            $matchupCtx = null;
            try {
                $probe = new Flag();
                $probe->sport = Sport::MLB;
                $probe->team = $homeAbbr;
                $probe->player_name = 'probe';
                $probe->flagged_date = $dateStr;
                $matchupCtx = $this->matchup->forFlag($probe);
            } catch (Throwable $e) {
                $matchupCtx = null;
            }

            $pitcherHr9Fav = false;
            $pitcherFbFav = false;
            if ($matchupCtx !== null) {
                if ($matchupCtx->season_hr9 !== null
                    && $matchupCtx->season_hr9 >= self::PITCHER_HR9_FAVORABLE_MIN) {
                    $pitcherHr9Fav = true;
                }
                foreach ($matchupCtx->pitch_mix as $row) {
                    if (($row['pitch'] ?? null) === 'Fastball'
                        && ((float) ($row['usage_pct'] ?? 0)) >= self::PITCHER_FB_FAVORABLE_MIN) {
                        $pitcherFbFav = true;
                        break;
                    }
                }
            }

            // The pitcher facing home hitters is the AWAY starter — feed
            // that hand into the pseudo-flag so the batter-level handedness
            // modifier can fire.
            $pitcherHand = $game['starter_away_hand'];

            $scored = [];
            foreach ($players as $p) {
                $mlbId = isset($p['mlb_id']) ? (int) $p['mlb_id'] : 0;

                // mlb.json has no projected lineup index, so we pass null.
                // BatterProfile still fires, powerTier + handedness lift
                // still apply, just no lineup-spot lift.
                $batterProfile = null;
                if ($mlbId > 0) {
                    try {
                        $batterProfile = $this->playerStats->getBatterProfile($mlbId, null);
                    } catch (Throwable $e) {
                        // Never break the slate on a single missing profile.
                        $batterProfile = null;
                    }
                }

                $draft = $this->draftFlagFor(
                    $p,
                    $parkFavorable,
                    $windOut,
                    $tempFav,
                    $pitcherHr9Fav,
                    $pitcherFbFav,
                    $pitcherHand,
                );

                try {
                    $result = $this->probability->computeForWithBatter($draft, $batterProfile);
                    $score = $result->score;
                    $topMods = $this->topModifierLabels($result->modifiers, 3);
                } catch (Throwable $e) {
                    $score = null;
                    $topMods = [];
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
                ];
            }

            // Sort desc by score (null last).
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

            $slate[] = [
                'home_team'         => $homeAbbr,
                'away_team'         => $awayAbbr,
                'starter_home'      => $game['starter_home'],
                'starter_home_hand' => $game['starter_home_hand'],
                'starter_away'      => $game['starter_away'],
                'starter_away_hand' => $game['starter_away_hand'],
                'players'           => $scored,
            ];
        }

        return $slate;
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

                $out[] = [
                    'home_abbr'         => $homeAbbr,
                    'away_abbr'         => $awayAbbr,
                    'starter_home'      => is_string($starterHome) && $starterHome !== '' ? $starterHome : null,
                    'starter_home_hand' => in_array($handHome, ['L', 'R'], true) ? $handHome : null,
                    'starter_away'      => is_string($starterAway) && $starterAway !== '' ? $starterAway : null,
                    'starter_away_hand' => in_array($handAway, ['L', 'R'], true) ? $handAway : null,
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
     * Filter roster to the given team's hitters, sorted alphabetically, top N.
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

        return array_slice($hitters, 0, self::PLAYERS_PER_GAME);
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
