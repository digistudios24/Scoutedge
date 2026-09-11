<?php

namespace App\Livewire;

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\FlagService;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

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
#[Layout('layouts.app')]
#[Title('New flag · ScoutEdge')]
class FlagLog extends Component
{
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

    /** American odds at flag time, e.g. -110, +250. REQUIRED. */
    public ?int $odds_at_flag = null;

    /** American odds at game start; optional at create time. */
    public ?int $odds_at_close = null;

    /**
     * Sport-specific factor snapshot. Keys are per-sport (see factorKeys()).
     * Values are booleans.
     *
     * @var array<string, bool>
     */
    public array $sport_data = [];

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

        $this->flagged_date = CarbonImmutable::now(config('app.timezone'))
            ->toDateString();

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
                ? (int) $flag->odds_at_flag
                : null;
            $this->odds_at_close = $flag->odds_at_close !== null
                ? (int) $flag->odds_at_close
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
                ['key' => 'platoon_advantage',           'label' => 'Platoon advantage'],
                ['key' => 'pitcher_fb_rate_favorable',   'label' => 'Pitcher FB% up'],
                ['key' => 'pitcher_hr9_favorable',       'label' => 'Pitcher HR/9 up'],
                ['key' => 'bullpen_favorable',           'label' => 'Bullpen favorable'],
                ['key' => 'park_hr_factor_favorable',    'label' => 'Park (HR) favorable'],
                ['key' => 'wind_out',                    'label' => 'Wind blowing out'],
                ['key' => 'temperature_favorable',       'label' => 'Temp favorable'],
                ['key' => 'matchup_notes_favorable',     'label' => 'Observation edge'],
            ],
            Sport::NBA => [
                ['key' => 'opponent_dvp_favorable',      'label' => 'Opponent DvP'],
                ['key' => 'pace_favorable',              'label' => 'Pace favorable'],
                ['key' => 'rest_favorable',              'label' => 'Rest favorable'],
                ['key' => 'minutes_context_favorable',   'label' => 'Minutes trending up'],
                ['key' => 'matchup_notes_favorable',     'label' => 'Observation edge'],
            ],
            Sport::NFL => [
                ['key' => 'opponent_def_favorable',      'label' => 'Opponent D favorable'],
                ['key' => 'snap_trend_favorable',        'label' => 'Snap share trending up'],
                ['key' => 'game_script_favorable',       'label' => 'Game script favorable'],
                ['key' => 'share_trend_favorable',       'label' => 'Target/carry share up'],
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
    }

    /**
     * Normalize American-odds inputs on blur. Accepts +250, 250, -110.
     */
    public function updatedOddsAtFlag($value): void
    {
        $this->odds_at_flag = $this->normalizeAmericanOdds($value);
    }

    public function updatedOddsAtClose($value): void
    {
        $this->odds_at_close = $this->normalizeAmericanOdds($value);
    }

    private function normalizeAmericanOdds($value): ?int
    {
        if ($value === null || $value === '' || $value === '+' || $value === '-') {
            return null;
        }
        // Strip everything but sign + digits.
        $s = preg_replace('/[^\d\-+]/', '', (string) $value);
        if ($s === '' || $s === '-' || $s === '+') {
            return null;
        }
        $n = (int) $s;
        // FlagService rejects 0 and ±>30000; we clip nothing but zero
        // here so validation fires cleanly on obvious garbage.
        return $n === 0 ? null : $n;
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
            // BR-016 — American odds ints, non-zero, within ±30000.
            'odds_at_flag' => ['required', 'integer', 'not_in:0', 'between:-30000,30000'],
            'odds_at_close' => ['nullable', 'integer', 'not_in:0', 'between:-30000,30000'],
            // sport_data is a shape we control; the FlagService also validates.
            'sport_data' => ['array'],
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
            'odds_at_flag' => $this->odds_at_flag,
            'odds_at_close' => $this->odds_at_close,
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
