<?php

namespace App\Livewire;

use App\Dtos\BaselineResult;
use App\Dtos\PlayerStats;
use App\Dtos\ProbabilityResult;
use App\Dtos\WeatherReading;
use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\BetslipOcrService;
use App\Services\FlagService;
use App\Services\HistoricalBaselineService;
use App\Services\PlayerStatsService;
use App\Services\Probability\ProbabilityEngine;
use App\Services\WeatherService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * FlagLog — the 30-second flag entry form.
 *
 * SSOT bindings (amended 2026-09-11):
 *   BR-004  conversion_window_days ∈ {1, 2}      — 3-day option dropped
 *   BR-007  observation_note hard cap 200 chars
 *   BR-008  observation_note REQUIRED
 *   BR-016  odds_at_flag REQUIRED, odds_at_close optional (added later)
 *   BR-017  sport_data snapshot: per-sport factor booleans
 *   BR-018  confidence_tier derived MECHANICALLY from factors_aligned:
 *             watch  → ≤ 2 factors align
 *             medium → 3–4 factors align, OR any count between 3 and
 *                       (factors_total − 1) inclusive
 *             high   → ALL factors align (== factors_total)
 *
 * Serves two modes:
 *   CREATE  — GET /flags/new       (no route param)
 *   EDIT    — GET /flags/{flag}/edit (route-model-bound Flag)
 *
 * Edit is refused (403) when the flag isn't the auth user's, or when the
 * flag is already decided (verdict ≠ null) — BR-005 says decided flags are
 * locked. Route middleware `owner` gates the role; the mount() abort_unless
 * covers ownership + verdict.
 */
#[Layout('layouts.owner-desktop')]
#[Title('New flag · ScoutEdge')]
class FlagLog extends Component
{
    use WithFileUploads;

    // ---- mode ---------------------------------------------------------

    /** Edit-mode flag id (null in create mode). */
    public ?int $flagId = null;

    // ---- form state ---------------------------------------------------

    public Sport $sport = Sport::MLB;

    public string $player_name = '';

    public string $team = '';

    public ?string $position = null;

    public string $observation_note = '';

    /** Mechanically derived from $sport_data — kept as a prop for save(). */
    public ConfidenceTier $confidence_tier = ConfidenceTier::Watch;

    public int $conversion_window_days = 1;

    /** YYYY-MM-DD in APP_TIMEZONE. */
    public string $flagged_date;

    /**
     * American odds at flag time, e.g. -110, +250. REQUIRED.
     *
     * Typed as `?string` on the Livewire boundary so the input can accept
     * a leading "+" or a blank value without Livewire's strict-int cast
     * throwing. Normalised on blur by updatedOddsAtFlag() and cast to
     * integer in save() right before hitting FlagService.
     */
    public ?string $odds_at_flag = null;

    /** American odds at game start; optional at create time. */
    public ?string $odds_at_close = null;

    /**
     * Units staked on this flag. Defaults to 1.0 so the "log a flag →
     * see units result" loop works with zero extra typing. Optional
     * numeric input; blank means no bankroll tracking for this flag.
     */
    public ?float $units_staked = 1.0;

    /**
     * Sport-specific factor snapshot. Keys are per-sport (see factorKeys()).
     * Values are booleans.
     *
     * @var array<string, bool>
     */
    public array $sport_data = [];

    // ---- weather auto-fill (MLB only) --------------------------------

    /** True once the weather service has populated the wind/temp factors. */
    public bool $weatherAutoFilled = false;

    /**
     * Latest weather reading for the current team, kept as a plain array
     * so Livewire can round-trip it. Null when unavailable.
     *
     * @var array{
     *     temperature_f: float,
     *     wind_speed_mph: float,
     *     wind_direction_deg: int,
     *     blowing_out: bool,
     *     compass: string
     * }|null
     */
    public ?array $weather = null;

    /**
     * Factor keys the user has toggled by hand — protected from later
     * weather auto-fill overwrites (BR-017: user intent wins).
     *
     * @var array<int, string>
     */
    public array $factorsTouchedByUser = [];

    // ---- player stats (MLB only, best-effort) -----------------------

    /**
     * MLB StatsAPI person id for the currently selected player. The Alpine
     * autocomplete sets this via $wire.set('mlbId', p.mlb_id) as soon as a
     * roster row is picked; typing / pasting a free-form name leaves it
     * null and the stats card stays hidden.
     */
    public ?int $mlbId = null;

    /**
     * Compact stat card for the current player (season line, last-15,
     * splits). Null when the lookup fails, the player is unknown, or the
     * sport isn't MLB.
     */
    public ?PlayerStats $playerStats = null;

    // ---- betslip OCR -------------------------------------------------

    /**
     * Livewire WithFileUploads binding. The user drops a sportsbook
     * screenshot here; updatedBetslipImage() hands it to BetslipOcrService
     * and then deletes the temp file. Never persisted — only lives for the
     * ~1s it takes Claude's vision API to reply.
     */
    public $betslipImage = null;

    /**
     * One-line status chip rendered under the drop zone after a parse.
     * e.g. "Parsed from FanDuel · HR · high confidence". Null when no
     * attempt has been made yet.
     */
    public ?string $betslipStatus = null;

    /**
     * Confidence returned by the last OCR attempt — one of {high, medium,
     * low}. Null when no attempt has been made yet. The view tints the
     * chip amber when this is "low" so the user re-reads before saving.
     */
    public ?string $betslipConfidence = null;

    // ---- analytics (probability / matchup / baseline) ---------------

    /**
     * Rule-based probability score for the current form state. Null while
     * the form is not yet complete enough to score, or when the sport has
     * no engine. Refreshed by recomputeAnalytics() on the same lifecycle
     * hooks that would change the tier: sport / team / factor toggles /
     * odds change.
     */
    public ?ProbabilityResult $probability = null;

    /**
     * Sport-appropriate matchup context (Mlb/Nba/Nfl ...Context DTO). Type
     * varies by sport so the prop is a plain `?object` and the view
     * dispatches by sport via `<x-dynamic-component ...>`. Null when the
     * matchup service has no data for the current player/team/date.
     */
    public ?object $matchupContext = null;

    /**
     * User-scoped historical hit-rate for the currently-toggled factor set.
     * Null below the service's minimum sample size or when no factors are
     * toggled on.
     */
    public ?BaselineResult $historicalBaseline = null;

    // ---- lifecycle ----------------------------------------------------

    /**
     * Route-model-bound: /flags/{flag}/edit hydrates $flag. /flags/new
     * passes no arg — Laravel's implicit binding leaves it null.
     */
    public function mount(?Flag $flag = null): void
    {
        // Defense-in-depth. The `owner` middleware already 403s a
        // non-owner before mount, but rerouting mistakes shouldn't
        // silently leak the form.
        abort_unless(auth()->user()?->role === 'owner', 403);

        // Fresh baseline. Livewire's snapshot cache can restore stale
        // state from a previous session; every mount re-seeds defaults.
        $this->flagId = null;
        $this->sport = Sport::MLB;
        $this->player_name = '';
        $this->team = '';
        $this->position = null;
        $this->observation_note = '';
        $this->confidence_tier = ConfidenceTier::Watch;
        $this->conversion_window_days = 1;
        $this->odds_at_flag = null;
        $this->odds_at_close = null;
        $this->sport_data = $this->emptyFactorMap(Sport::MLB);
        $this->mlbId = null;
        $this->playerStats = null;
        $this->probability = null;
        $this->matchupContext = null;
        $this->historicalBaseline = null;

        $this->flagged_date = CarbonImmutable::now(config('app.timezone'))
            ->toDateString();

        // Create-mode query-string prefill. The Today slate links here with
        // ?player=Aaron+Judge&team=NYY&mlb_id=592450 (MLB) or
        // ?player=Patrick+Mahomes&team=KC&sport=NFL&position=QB&espn_id=3139477
        // (NFL); pre-fill the props and kick the side-effect fetches so the
        // form lands ready-to-scan rather than empty.
        if (($flag === null || ! $flag->exists) && request()->isMethod('GET')) {
            $qPlayer   = request()->query('player');
            $qTeam     = request()->query('team');
            $qMlbId    = request()->query('mlb_id');
            $qSport    = request()->query('sport');
            $qPosition = request()->query('position');

            // Sport MUST be resolved BEFORE any side-effect that branches
            // on sport (fetchWeatherFor, fetchPlayerStats) so an NFL link
            // isn't handled through the MLB code path.
            if (is_string($qSport) && trim($qSport) !== '') {
                $candidate = strtoupper(trim($qSport));
                if (in_array($candidate, Sport::values(), true)) {
                    $this->sport = Sport::from($candidate);
                    // Reset the factor template for the new sport so
                    // MLB defaults don't linger on an NFL form.
                    $this->sport_data = $this->emptyFactorMap($this->sport);
                }
            }

            if (is_string($qPlayer) && trim($qPlayer) !== '') {
                $this->player_name = trim($qPlayer);
            }
            if (is_string($qTeam) && trim($qTeam) !== '') {
                $this->team = strtoupper(trim($qTeam));
            }
            if (is_string($qPosition) && trim($qPosition) !== '') {
                $this->position = strtoupper(trim($qPosition));
            }
            if (is_numeric($qMlbId) && (int) $qMlbId > 0) {
                $this->mlbId = (int) $qMlbId;
                // Fire the same side-effect fetches the Livewire hooks would
                // fire on a manual set. Best-effort — a failure just means the
                // stats card stays hidden. Report so upstream telemetry
                // still sees the miss instead of the failure disappearing.
                try {
                    $this->fetchPlayerStats();
                } catch (\Throwable $e) {
                    report($e);
                }
            }
            if ($this->team !== '') {
                try {
                    $this->updatedTeam($this->team);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        // Edit mode — hydrate from the bound Flag.
        if ($flag !== null && $flag->exists) {
            // Ownership (defense-in-depth on top of `owner` role gate).
            abort_unless($flag->user_id === auth()->id(), 403);

            // Locked once decided (BR-005). FlagService will refuse to
            // save it too; we 403 up-front so no form ever renders.
            abort_unless($flag->verdict === null, 403);

            $this->flagId = $flag->id;
            $this->sport = $flag->sport instanceof Sport
                ? $flag->sport
                : Sport::from((string) $flag->sport);
            $this->player_name = (string) $flag->player_name;
            $this->team = (string) $flag->team;
            $this->position = $flag->position;
            $this->observation_note = (string) $flag->observation_note;
            $this->conversion_window_days = (int) $flag->conversion_window_days;
            $this->flagged_date = $flag->flagged_date instanceof \DateTimeInterface
                ? $flag->flagged_date->format('Y-m-d')
                : (string) $flag->flagged_date;
            $this->odds_at_flag = $flag->odds_at_flag !== null
                ? (string) (int) $flag->odds_at_flag
                : null;
            $this->odds_at_close = $flag->odds_at_close !== null
                ? (string) (int) $flag->odds_at_close
                : null;
            $this->units_staked = $flag->units_staked !== null
                ? (float) $flag->units_staked
                : null;

            // Merge stored sport_data over the empty template so any key
            // the form expects but the persisted row omits stays a false
            // rather than a missing key.
            $stored = is_array($flag->sport_data) ? $flag->sport_data : [];
            $template = $this->emptyFactorMap($this->sport);
            foreach ($stored as $k => $v) {
                if (array_key_exists($k, $template)) {
                    $template[$k] = (bool) $v;
                }
            }
            $this->sport_data = $template;

            // Tier follows factors_aligned; recompute so the display
            // matches even if the stored row is stale.
            $this->confidence_tier = $this->deriveTier();
        }
    }

    // ---- factor definitions ------------------------------------------

    /**
     * The canonical factor key list per sport. Order = render order.
     *
     * @return array<int, array{key: string, label: string}>
     */
    public function factorKeys(?Sport $sport = null): array
    {
        $s = $sport ?? $this->sport;

        return match ($s) {
            Sport::MLB => [
                ['key' => 'platoon_advantage',           'label' => 'Platoon advantage',   'hint' => "Batter's hand beats pitcher's (L-vs-R, R-vs-L, or switch)"],
                ['key' => 'pitcher_fb_rate_favorable',   'label' => 'Fly-ball pitcher',    'hint' => 'Pitcher gives up mostly fly balls (40%+ FB rate)'],
                ['key' => 'pitcher_hr9_favorable',       'label' => 'HR-prone pitcher',    'hint' => 'Allows 1.3+ home runs per 9 innings'],
                ['key' => 'bullpen_favorable',           'label' => 'Weak bullpen',        'hint' => 'Relievers likely to enter are hittable (ERA 4.5+)'],
                ['key' => 'park_hr_factor_favorable',    'label' => "Hitter's park",       'hint' => 'Ballpark helps HRs (park factor 105+)'],
                ['key' => 'wind_out',                    'label' => 'Wind blowing out',    'hint' => '8+ mph wind toward the outfield fence'],
                ['key' => 'temperature_favorable',       'label' => 'Warm weather',        'hint' => '70°F+ at first pitch — the ball carries farther'],
                ['key' => 'matchup_notes_favorable',     'label' => 'You saw something',   'hint' => 'Bat speed, timing, or mechanics you like from tape'],
            ],
            Sport::NBA => [
                ['key' => 'opponent_dvp_favorable',      'label' => 'Weak defense',        'hint' => 'Opponent ranks bottom-10 vs this position (DvP)'],
                ['key' => 'pace_favorable',              'label' => 'Fast-pace game',      'hint' => 'Opponent plays high-possession — more shots for everyone'],
                ['key' => 'rest_favorable',              'label' => 'Well-rested',         'hint' => '2+ days off, not on a back-to-back'],
                ['key' => 'minutes_context_favorable',   'label' => 'More playing time',   'hint' => 'Minutes trending up over last 5 games'],
                ['key' => 'matchup_notes_favorable',     'label' => 'You saw something',   'hint' => 'Rhythm, shot form, or energy you noticed on tape'],
            ],
            Sport::NFL => [
                ['key' => 'opponent_def_favorable',      'label' => 'Weak defense',        'hint' => 'Defense ranks bottom-half vs this position'],
                ['key' => 'snap_trend_favorable',        'label' => 'More snaps',          'hint' => "Player's snap % rising last 3 weeks"],
                ['key' => 'game_script_favorable',       'label' => 'Game script fits',    'hint' => 'Expected pass-heavy or run-heavy matches your player'],
                ['key' => 'share_trend_favorable',       'label' => 'Bigger role',         'hint' => 'Target share (WR) or carries (RB) trending up'],
            ],
            Sport::NHL => [
                ['key' => 'opp_goalie_weak',             'label' => 'Weak goalie',         'hint' => "Opposing starter's sv% ≤ .905"],
                ['key' => 'pp_role_favorable',           'label' => 'Power-play role',     'hint' => 'PP1 or PP2 unit — more scoring chances'],
                ['key' => 'line_promotion',              'label' => 'Line promotion',      'hint' => 'Moved up a line / bigger minutes recently'],
                ['key' => 'shots_trend_favorable',       'label' => 'Shots trending up',   'hint' => 'Shots/game rising last 5 games'],
                ['key' => 'home_ice_favorable',          'label' => 'Home ice',            'hint' => 'Last change, familiar sightlines'],
            ],
        };
    }

    /**
     * @return array<string, bool>
     */
    private function emptyFactorMap(Sport $sport): array
    {
        $out = [];
        foreach ($this->factorKeys($sport) as $f) {
            $out[$f['key']] = false;
        }

        return $out;
    }

    // ---- livewire hooks ---------------------------------------------

    /**
     * When the sport toggle changes, reset the factor map to that sport's
     * template — different sports have different keys, and stale keys
     * would corrupt sport_data / factors_aligned.
     */
    public function updatedSport(): void
    {
        $sport = $this->sport instanceof Sport
            ? $this->sport
            : Sport::from((string) $this->sport);
        $this->sport = $sport;
        $this->sport_data = $this->emptyFactorMap($sport);
        $this->confidence_tier = $this->deriveTier();

        // Different sport → the current weather reading is meaningless.
        $this->weather = null;
        $this->weatherAutoFilled = false;
        $this->factorsTouchedByUser = [];

        // Player stats are sport-specific too — clear the card so the
        // panel doesn't hold a stale MLB line after switching to NBA.
        $this->mlbId = null;
        $this->playerStats = null;

        // Analytics that depend on sport (matchup service dispatch,
        // historical baseline scoped by sport) must be cleared before
        // recompute so a stale MLB matchup DTO can never render under
        // an NBA form.
        $this->matchupContext = null;
        $this->historicalBaseline = null;

        $this->recomputeAnalytics();
    }

    /**
     * Normalize American-odds inputs on blur. Accepts +250, 250, -110.
     */
    public function updatedOddsAtFlag($value): void
    {
        $this->odds_at_flag = $this->normalizeAmericanOdds($value);
        $this->recomputeAnalytics();
    }

    public function updatedOddsAtClose($value): void
    {
        $this->odds_at_close = $this->normalizeAmericanOdds($value);
    }

    /**
     * Return the odds as a canonical numeric string ("-110", "450") so the
     * ?string prop can hold it safely. Empty / non-numeric → null. int cast
     * happens in save() right before FlagService.
     */
    private function normalizeAmericanOdds($value): ?string
    {
        if ($value === null || $value === '' || $value === '+' || $value === '-') {
            return null;
        }
        $s = preg_replace('/[^\d\-+]/', '', (string) $value);
        if ($s === '' || $s === '-' || $s === '+') {
            return null;
        }
        $n = (int) $s;
        return $n === 0 ? null : (string) $n;
    }

    // ---- actions ------------------------------------------------------

    /**
     * Toggle a single factor by key. No-op if the key isn't in the
     * sport's canonical list (defense against a stale wire:click after
     * a sport change).
     */
    public function toggleFactor(string $key): void
    {
        $template = $this->emptyFactorMap($this->sport);
        if (! array_key_exists($key, $template)) {
            return;
        }
        $current = (bool) ($this->sport_data[$key] ?? false);
        $this->sport_data[$key] = ! $current;
        $this->confidence_tier = $this->deriveTier();

        // Mark the factor as user-touched so a later weather fetch can't
        // silently overwrite the human's judgment.
        if (! in_array($key, $this->factorsTouchedByUser, true)) {
            $this->factorsTouchedByUser[] = $key;
        }

        $this->recomputeAnalytics();
    }

    /**
     * Livewire lifecycle: fires when the `team` property changes (both
     * from the player autocomplete's $wire.set('team', …) and manual
     * typing on blur). MLB only — other sports have no weather hook.
     */
    public function updatedTeam($value): void
    {
        $sport = $this->sport instanceof Sport
            ? $this->sport
            : Sport::from((string) $this->sport);

        if ($sport !== Sport::MLB) {
            return;
        }

        $code = strtoupper(trim((string) $value));
        if ($code === '') {
            return;
        }

        $this->fetchWeatherFor($code);
        $this->recomputeAnalytics();
    }

    /**
     * Livewire hook: whenever the Alpine autocomplete sets a new mlb_id
     * (or the user clears it), refresh the compact stats card.
     */
    public function updatedMlbId($value): void
    {
        $id = is_numeric($value) ? (int) $value : 0;

        if ($id <= 0) {
            $this->playerStats = null;
            return;
        }

        $this->fetchPlayerStats();
    }

    /**
     * Livewire hook: when the user pastes / types a player name and blurs
     * out (bypassing the autocomplete pick), try a last-resort lookup —
     * name+team match against the roster JSON so we still get an mlb_id.
     * Silent on failure; the stats card just stays hidden.
     */
    public function updatedPlayerName($value): void
    {
        $name = trim((string) $value);
        if ($name === '') {
            $this->mlbId = null;
            $this->playerStats = null;
            return;
        }

        // If the autocomplete already set mlb_id, don't second-guess it.
        if ($this->mlbId !== null && $this->mlbId > 0) {
            return;
        }

        $sport = $this->sport instanceof Sport
            ? $this->sport
            : Sport::from((string) $this->sport);

        if ($sport !== Sport::MLB) {
            return;
        }

        $mlbId = $this->resolveMlbIdFromRoster($name, $this->team);
        if ($mlbId !== null) {
            $this->mlbId = $mlbId;
            $this->fetchPlayerStats();
        }
    }

    /**
     * Fetch the compact stat card for the current mlb_id + season and hand
     * it to the view. Runs synchronously; the service caches so subsequent
     * mounts within the 6-hour TTL don't re-hit the network.
     */
    public function fetchPlayerStats(?PlayerStatsService $stats = null): void
    {
        $sport = $this->sport instanceof Sport
            ? $this->sport
            : Sport::from((string) $this->sport);

        if ($sport !== Sport::MLB || $this->mlbId === null || $this->mlbId <= 0) {
            $this->playerStats = null;
            return;
        }

        $stats ??= app(PlayerStatsService::class);

        $this->playerStats = $stats->forMlbPlayer($this->mlbId);
    }

    /**
     * Roster fallback: scan the sport's cached JSON for a matching
     * (name, team) pair and return its mlb_id. Returns null on any miss —
     * a free-form name that doesn't map to a rostered player is fine, the
     * card just stays hidden.
     */
    private function resolveMlbIdFromRoster(string $name, string $team): ?int
    {
        $path = public_path('players/mlb.json');
        if (! is_readable($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        $json = json_decode($raw, true);
        $players = is_array($json) ? ($json['players'] ?? []) : [];
        if (! is_array($players)) {
            return null;
        }

        $needle = mb_strtolower(trim($name));
        $teamNeedle = strtoupper(trim($team));

        foreach ($players as $p) {
            if (! is_array($p)) {
                continue;
            }
            $rowName = mb_strtolower(trim((string) ($p['name'] ?? '')));
            $rowTeam = strtoupper(trim((string) ($p['team'] ?? '')));
            if ($rowName !== $needle) {
                continue;
            }
            // Team is a tiebreaker when present; a bare-name match is fine
            // if the user hasn't filled team yet.
            if ($teamNeedle !== '' && $rowTeam !== '' && $rowTeam !== $teamNeedle) {
                continue;
            }
            $id = $p['mlb_id'] ?? null;
            if (is_numeric($id) && (int) $id > 0) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * Pull current conditions for the given team's home park and, if the
     * user hasn't already touched them, set the wind_out and
     * temperature_favorable factors from the reading.
     */
    public function fetchWeatherFor(string $teamCode): void
    {
        $sport = $this->sport instanceof Sport
            ? $this->sport
            : Sport::from((string) $this->sport);

        if ($sport !== Sport::MLB) {
            return;
        }

        $service = app(WeatherService::class);
        $reading = $service->forStadium($teamCode);

        if ($reading === null) {
            // Weather is best-effort — leave state untouched on failure so
            // the form stays exactly as the user left it.
            return;
        }

        $this->weather = [
            'temperature_f'      => $reading->temperature_f,
            'wind_speed_mph'     => $reading->wind_speed_mph,
            'wind_direction_deg' => $reading->wind_direction_deg,
            'blowing_out'        => $reading->blowing_out,
            'compass'            => $reading->compassLabel(),
        ];

        $filled = false;

        if (! in_array('wind_out', $this->factorsTouchedByUser, true)
            && array_key_exists('wind_out', $this->sport_data)
        ) {
            $this->sport_data['wind_out'] = $reading->blowing_out;
            $filled = true;
        }

        if (! in_array('temperature_favorable', $this->factorsTouchedByUser, true)
            && array_key_exists('temperature_favorable', $this->sport_data)
        ) {
            $this->sport_data['temperature_favorable'] =
                $service->isFavorableTemperature($reading->temperature_f);
            $filled = true;
        }

        if ($filled) {
            $this->weatherAutoFilled = true;
            $this->confidence_tier = $this->deriveTier();
        }

        // Announce for any UI hook that wants to react (toast, log, etc).
        $this->dispatch('weather-loaded', reading: $this->weather);
    }

    // ---- betslip OCR hook --------------------------------------------

    /**
     * Livewire fires this the moment the user drops a file into the
     * drop-zone. We rate-limit, validate size/mime, stash the file to a
     * private temp path, hand it to BetslipOcrService, apply any extracted
     * fields to the form state, and delete the temp file no matter what.
     *
     * Fail-soft everywhere: the user can always type manually.
     */
    public function updatedBetslipImage(?BetslipOcrService $ocr = null): void
    {
        // Reset any prior chip up-front — a fresh drop should never show
        // last attempt's status.
        $this->betslipStatus = null;
        $this->betslipConfidence = null;

        if ($this->betslipImage === null) {
            return;
        }

        // Validate size + mime through Livewire's own validator so a 20MB
        // image or a .pdf masquerading as .png bounces before we spend an
        // API call on it.
        try {
            $this->validateOnly('betslipImage');
        } catch (\Throwable $e) {
            // Validator throws; the Livewire error bag already carries the
            // message. Clear the file and bail — the UI will show it.
            $this->betslipImage = null;
            $this->betslipStatus = 'Could not read that image. Please drop a PNG, JPG, or WEBP under 5 MB.';
            $this->betslipConfidence = 'low';
            return;
        }

        // Per-user rate limit: 1 call per 5 seconds. Guards against the
        // double-upload fat-finger and the "paste then nudge" pattern that
        // would double our API spend.
        $userId = (int) (auth()->id() ?? 0);
        $limiterKey = 'betslip-ocr:' . ($userId > 0 ? $userId : request()->ip() ?? 'anon');
        if (RateLimiter::tooManyAttempts($limiterKey, 1)) {
            $this->betslipImage = null;
            $this->betslipStatus = 'Slow down a touch — try that again in a few seconds.';
            $this->betslipConfidence = 'low';
            return;
        }
        RateLimiter::hit($limiterKey, 5);

        $ocr ??= app(BetslipOcrService::class);

        $tempPath = null;
        try {
            // Livewire's TemporaryUploadedFile::store() takes a disk-relative
            // path. We write under `betslips/` on the private disk; this
            // lands at storage/app/private/betslips/{random}.{ext} because
            // Laravel 12's "local" disk is private by default.
            $disk = 'local';
            $storedRelative = $this->betslipImage->store('betslips', $disk);
            if (! is_string($storedRelative) || $storedRelative === '') {
                $this->betslipStatus = 'Could not save that image for parsing.';
                $this->betslipConfidence = 'low';
                return;
            }
            $tempPath = \Illuminate\Support\Facades\Storage::disk($disk)->path($storedRelative);
            $mime = (string) ($this->betslipImage->getMimeType() ?? 'image/png');

            $extraction = $ocr->parse($tempPath, $mime);
            if ($extraction === null) {
                $this->betslipStatus = (string) (config('services.anthropic.api_key') ?? '') === ''
                    ? 'Betslip OCR not configured yet, type manually.'
                    : 'Could not read that slip. Type manually.';
                $this->betslipConfidence = 'low';
                return;
            }

            $this->applyExtraction($extraction);
        } finally {
            // Guardrail: delete the temp file ALWAYS — happy path, failure,
            // thrown exception. Nothing of the user's image sits around.
            if ($tempPath !== null && is_file($tempPath)) {
                @unlink($tempPath);
            }
            // Null the Livewire binding so a stale TemporaryUploadedFile
            // reference can't be reused.
            $this->betslipImage = null;
        }
    }

    /**
     * Apply a BetslipExtraction to the form's state. Each field only lands
     * if (a) the extractor returned something and (b) the user hasn't
     * already typed over that field — we never trample explicit input.
     */
    private function applyExtraction(\App\Dtos\BetslipExtraction $x): void
    {
        // Sport first — switching sport resets the factor map, so any
        // factor-dependent fields have to come after.
        if ($x->sport !== null && in_array($x->sport, Sport::values(), true)) {
            $incoming = Sport::from($x->sport);
            if ($incoming !== $this->sport) {
                $this->sport = $incoming;
                $this->sport_data = $this->emptyFactorMap($incoming);
                $this->factorsTouchedByUser = [];
            }
        }

        if ($x->player_name !== null && trim($this->player_name) === '') {
            $this->player_name = $x->player_name;
        }
        if ($x->team !== null && trim($this->team) === '') {
            $this->team = $x->team;
            // Fire the same side-effect fetch the manual input hook does
            // — weather for MLB, probability refresh for everything.
            try {
                $this->updatedTeam($this->team);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($x->position !== null && ($this->position === null || trim($this->position) === '')) {
            $this->position = strtoupper($x->position);
        }
        if ($x->odds_american !== null && $this->odds_at_flag === null) {
            $this->odds_at_flag = (string) $x->odds_american;
        }

        // Prime the observation note with the market when the user hasn't
        // written anything yet — gives them a running start.
        if ($x->market !== null && trim($this->observation_note) === '') {
            $marketNote = 'Market: ' . $x->market;
            $this->observation_note = mb_substr($marketNote, 0, 200);
        }

        $this->betslipConfidence = $x->confidence;
        $this->betslipStatus = $this->buildStatusChip($x);

        $this->recomputeAnalytics();
    }

    /**
     * One-liner for the status chip under the drop zone.
     */
    private function buildStatusChip(\App\Dtos\BetslipExtraction $x): string
    {
        if ($x->notes !== null && str_contains(strtolower($x->notes), 'not a betslip')) {
            return 'That did not look like a betslip. Type manually.';
        }

        $book = $x->sportsbook ?? 'screenshot';
        $pieces = [];
        if ($x->player_name !== null) {
            $pieces[] = $x->player_name;
        }
        if ($x->market !== null) {
            $pieces[] = $x->market;
        }
        if ($x->odds_american !== null) {
            $pieces[] = ($x->odds_american > 0 ? '+' : '') . $x->odds_american;
        }
        $summary = empty($pieces) ? 'details' : implode(' · ', $pieces);

        return "Parsed from {$book} · {$summary} · {$x->confidence} confidence";
    }

    /**
     * Dismiss the betslip status chip (× button in the UI).
     */
    public function dismissBetslipStatus(): void
    {
        $this->betslipStatus = null;
        $this->betslipConfidence = null;
    }

    // ---- analytics ---------------------------------------------------

    /**
     * Refresh probability / matchup / historical-baseline props from the
     * current form state. Wired into the lifecycle hooks that would change
     * any of the inputs: sport, team, factor toggles, odds.
     *
     * Each downstream service is best-effort — a missing / stale / raising
     * dependency leaves that panel null so the analytics section can
     * gracefully collapse (see the view: null cards don't render).
     */
    public function recomputeAnalytics(): void
    {
        $sport = $this->sport instanceof Sport
            ? $this->sport
            : Sport::from((string) $this->sport);

        // -- Probability ----------------------------------------------
        // The engine is a pure computation over a Flag DTO. We hand it
        // an unpersisted draft flag built from the current form values
        // — never the DB — so the score always reflects what the user
        // sees on-screen, not the last saved snapshot.
        try {
            $this->probability = app(ProbabilityEngine::class)
                ->computeFor($this->toDraftFlag());
        } catch (\Throwable $e) {
            $this->probability = null;
        }

        // -- Matchup ---------------------------------------------------
        // Sport-dispatched. Each service is only instantiated when the
        // sport asks for it, so a sibling agent's not-yet-landed class
        // only surfaces when the user actually flips to that sport.
        // NHL arm returns null — no matchup service exists yet; the
        // probability engine already runs above, and the drawer/panel
        // falls back gracefully when the service isn't bound.
        $matchupClass = match ($sport) {
            Sport::MLB => \App\Services\Matchup\MlbMatchupService::class,
            Sport::NBA => \App\Services\Matchup\NbaMatchupService::class,
            Sport::NFL => \App\Services\Matchup\NflMatchupService::class,
            Sport::NHL => null,
        };

        if ($matchupClass === null) {
            $this->matchupContext = null;
            return;
        }

        if (class_exists($matchupClass)) {
            try {
                $this->matchupContext = app($matchupClass)
                    ->forFlag($this->toDraftFlag());
            } catch (\Throwable $e) {
                $this->matchupContext = null;
            }
        } else {
            $this->matchupContext = null;
        }

        // -- Historical baseline --------------------------------------
        // Scoped to the auth user; the service returns null below its
        // internal minimum sample size, which the view treats as "hide".
        try {
            $user = auth()->user();
            $this->historicalBaseline = $user !== null
                ? app(HistoricalBaselineService::class)
                    ->forFactors($user, $sport->value, $this->trueFactorSubset())
                : null;
        } catch (\Throwable $e) {
            $this->historicalBaseline = null;
        }
    }

    /**
     * Build an unpersisted Flag from the current form values — a data
     * carrier the analytics services can score without touching the DB.
     *
     * BR-018: confidence_tier is mechanical from sport_data; recompute
     * here so a draft flag's tier matches what the form will actually
     * save. `user_id` is the auth user so user-scoped services see the
     * right owner.
     */
    public function toDraftFlag(): Flag
    {
        $sport = $this->sport instanceof Sport
            ? $this->sport
            : Sport::from((string) $this->sport);

        $flag = new Flag();
        $flag->user_id = (int) (auth()->id() ?? 0);
        $flag->sport = $sport;
        $flag->player_name = (string) $this->player_name;
        $flag->team = (string) $this->team;
        $flag->position = $this->position;
        $flag->observation_note = (string) $this->observation_note;
        $flag->confidence_tier = $this->deriveTier();
        $flag->conversion_window_days = (int) $this->conversion_window_days;
        $flag->flagged_date = $this->flagged_date;
        $flag->odds_at_flag = $this->odds_at_flag !== null ? (int) $this->odds_at_flag : null;
        $flag->odds_at_close = $this->odds_at_close !== null ? (int) $this->odds_at_close : null;
        $flag->units_staked = $this->units_staked !== null && $this->units_staked > 0
            ? round((float) $this->units_staked, 2)
            : null;
        $flag->sport_data = $this->sport_data;
        $flag->factors_aligned = $this->factorsAligned;
        $flag->factors_total = FlagService::factorsTotalForSport($sport);

        return $flag;
    }

    /**
     * @return array<string, bool>  Only the toggled-on factor keys, all
     * mapped to true. Historical-baseline expects this shape.
     */
    public function trueFactorSubset(): array
    {
        $out = [];
        foreach ($this->sport_data as $k => $v) {
            if ($v === true) {
                $out[(string) $k] = true;
            }
        }
        return $out;
    }

    // ---- validation ---------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'sport' => ['required', Rule::enum(Sport::class)],
            'player_name' => ['required', 'string', 'max:120'],
            'team' => ['required', 'string', 'max:8'],
            'position' => ['nullable', 'string', 'max:6'],
            // BR-008 amended — observation_note REQUIRED.
            'observation_note' => ['required', 'string', 'max:200'],
            'confidence_tier' => ['required', Rule::enum(ConfidenceTier::class)],
            // BR-004 amended — closed set {1, 2}.
            'conversion_window_days' => ['required', 'integer', Rule::in([1, 2])],
            'flagged_date' => ['required', 'date'],
            // BR-016 — American odds. Boundary prop is ?string ("450" / "-110")
            // and cast to int in save(); validation accepts either shape.
            'odds_at_flag' => ['required', 'numeric', 'not_in:0', 'between:-30000,30000'],
            'odds_at_close' => ['nullable', 'numeric', 'not_in:0', 'between:-30000,30000'],
            // Bankroll — optional. If present must be positive and ≤ 100
            // units (guardrail against fat-finger stakes).
            'units_staked' => ['nullable', 'numeric', 'gt:0', 'lte:100'],
            // sport_data is a shape we control; the FlagService also validates.
            'sport_data' => ['array'],
            // Betslip screenshot upload — never persisted. Nullable because
            // it's an optional convenience; the real validation happens in
            // updatedBetslipImage() where we fail-soft on anything invalid.
            'betslipImage' => ['nullable', 'image', 'max:5120', 'mimes:png,jpg,jpeg,webp'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            'player_name.required' => 'Add the player you flagged.',
            'team.required' => 'Team code (e.g. HOU).',
            'observation_note.required' => 'Say what you saw — one line is enough.',
            'observation_note.max' => 'Keep it under 200 characters.',
            'conversion_window_days.in' => 'Window must be 1 or 2 days.',
            'odds_at_flag.required' => 'Log the odds at flag time (e.g. -110, +250).',
            'odds_at_flag.not_in' => 'Odds cannot be zero.',
        ];
    }

    // ---- computed -----------------------------------------------------

    /**
     * Number of aligned factors — i.e. sport_data values that are true.
     * matchup_notes_favorable counts too, but its user-facing toggle is
     * still a manual "did the observation add an edge?" chip.
     */
    #[Computed]
    public function factorsAligned(): int
    {
        $c = 0;
        foreach ($this->sport_data as $v) {
            if ($v === true) {
                $c++;
            }
        }
        return $c;
    }

    /**
     * Total canonical factor slots for the current sport — delegated to
     * FlagService so the number stays consistent across the app.
     */
    #[Computed]
    public function factorsTotal(): int
    {
        return FlagService::factorsTotalForSport($this->sport);
    }

    /**
     * Mechanical tier per BR-018.
     */
    private function deriveTier(): ConfidenceTier
    {
        $aligned = 0;
        foreach ($this->sport_data as $v) {
            if ($v === true) {
                $aligned++;
            }
        }
        $total = FlagService::factorsTotalForSport($this->sport);

        return match (true) {
            $total > 0 && $aligned === $total => ConfidenceTier::High,
            $aligned >= 3                     => ConfidenceTier::Medium,
            default                           => ConfidenceTier::Watch,
        };
    }

    /**
     * File Flag CTA is disabled until every required field is set.
     */
    #[Computed]
    public function canSubmit(): bool
    {
        return $this->sport instanceof Sport
            && trim($this->player_name) !== ''
            && trim($this->team) !== ''
            && trim($this->observation_note) !== ''
            && in_array($this->conversion_window_days, [1, 2], true)
            && $this->odds_at_flag !== null
            && $this->odds_at_flag !== 0;
    }

    /**
     * Live-updating character count for the observation counter chip.
     */
    #[Computed]
    public function noteCharCount(): int
    {
        return mb_strlen($this->observation_note);
    }

    /**
     * Human timestamp — "MON · SEP 6 · 9:41 PM" — recomputed per render
     * so it stays fresh while the modal is open.
     */
    #[Computed]
    public function nowLabel(): string
    {
        return CarbonImmutable::now(config('app.timezone'))
            ->translatedFormat('D · M j · g:i A');
    }

    #[Computed]
    public function isEditMode(): bool
    {
        return $this->flagId !== null;
    }

    // ---- persistence --------------------------------------------------

    /**
     * Create a new flag, or update the bound one, then redirect.
     */
    public function save(FlagService $flags): void
    {
        // Confidence tier is mechanical — recompute right before save so
        // the persisted row can never drift from the factor snapshot.
        $this->confidence_tier = $this->deriveTier();

        $data = $this->validate();

        $aligned = 0;
        foreach ($this->sport_data as $v) {
            if ($v === true) {
                $aligned++;
            }
        }
        $total = FlagService::factorsTotalForSport($this->sport);

        $payload = [
            'sport' => $data['sport'] instanceof Sport
                ? $data['sport']->value
                : $data['sport'],
            'player_name' => $data['player_name'],
            'team' => $data['team'],
            'position' => $data['position'] ?: null,
            'observation_note' => $data['observation_note'],
            'confidence_tier' => $this->confidence_tier->value,
            'conversion_window_days' => (int) $data['conversion_window_days'],
            'flagged_date' => $data['flagged_date'],
            // Cast the ?string boundary props back to int for FlagService.
            'odds_at_flag' => $this->odds_at_flag !== null ? (int) $this->odds_at_flag : null,
            'odds_at_close' => $this->odds_at_close !== null ? (int) $this->odds_at_close : null,
            'sport_data' => $this->sport_data,
            'factors_aligned' => $aligned,
            'factors_total' => $total,
        ];

        if ($this->flagId !== null) {
            $flag = Flag::query()->findOrFail($this->flagId);
            // Belt AND suspenders — the mount() already gates ownership +
            // verdict, but a hostile client could set $flagId directly.
            abort_unless($flag->user_id === auth()->id(), 403);
            abort_unless($flag->verdict === null, 403);

            $flags->updateFlag($flag, $payload);

            session()->flash('flag_updated', [
                'id' => $flag->id,
                'player' => $flag->player_name,
            ]);
        } else {
            $flag = $flags->createFlag(auth()->user(), $payload);

            session()->flash('flag_created', [
                'id' => $flag->id,
                'player' => $flag->player_name,
            ]);
        }

        $this->redirectRoute('flags.index', navigate: true);
    }

    // ---- render -------------------------------------------------------

    public function render()
    {
        return view('livewire.flag-log');
    }
}
