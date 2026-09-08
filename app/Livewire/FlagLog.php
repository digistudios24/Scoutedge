<?php

namespace App\Livewire;

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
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
 * SSOT bindings:
 *   BR-004  window_days ∈ {1,2,3}
 *   BR-007  observation_note hard cap 200 chars
 *   BR-008  required: sport, player_name, team, confidence_tier, window
 *   BR-013  flagged_date defaults to today in APP_TIMEZONE
 *
 * Route is already gated by `auth` + `owner` middleware. The mount()
 * assertion here is defense-in-depth for the case someone re-routes.
 */
#[Layout('layouts.app')]
#[Title('New flag · ScoutEdge')]
class FlagLog extends Component
{
    // ---- form state ---------------------------------------------------

    /**
     * The Sport enum-backed value. Livewire 3 hydrates enum-typed props
     * from their string value, so `wire:click="$set('sport', 'MLB')"` from
     * the segmented control lands correctly.
     */
    public Sport $sport = Sport::MLB;

    public string $player_name = '';

    public string $team = '';

    public ?string $position = null;

    public string $observation_note = '';

    public ConfidenceTier $confidence_tier = ConfidenceTier::High;

    public int $conversion_window_days = 2;

    /** YYYY-MM-DD in APP_TIMEZONE. */
    public string $flagged_date;

    // ---- lifecycle ----------------------------------------------------

    public function mount(): void
    {
        // Defense-in-depth. The `owner` middleware already 403s a
        // non-owner before mount, but rerouting mistakes shouldn't
        // silently leak the form.
        abort_unless(auth()->user()?->role === 'owner', 403);

        // Explicit resets. Class-property defaults only apply on first
        // instantiation; Livewire's snapshot cache can restore stale state
        // from a previous session's form, so we re-baseline every mount.
        $this->sport = Sport::MLB;
        $this->player_name = '';
        $this->team = '';
        $this->position = null;
        $this->observation_note = '';
        $this->confidence_tier = ConfidenceTier::High;
        $this->conversion_window_days = 2;

        $this->flagged_date = CarbonImmutable::now(config('app.timezone'))
            ->toDateString();
    }

    // ---- validation ---------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            // Enum props are validated with Rule::enum(), NOT Rule::in() —
            // the latter tries to cast the enum instance to string and dies.
            'sport' => ['required', Rule::enum(Sport::class)],
            'player_name' => ['required', 'string', 'max:120'],
            'team' => ['required', 'string', 'max:8'],
            'position' => ['nullable', 'string', 'max:6'],
            // BR-007 hard cap of 200 chars.
            'observation_note' => ['nullable', 'string', 'max:200'],
            'confidence_tier' => ['required', Rule::enum(ConfidenceTier::class)],
            // BR-004 — closed set {1, 2, 3}.
            'conversion_window_days' => ['required', 'integer', Rule::in([1, 2, 3])],
            'flagged_date' => ['required', 'date'],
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
            'observation_note.max' => 'Keep it under 200 characters.',
            'conversion_window_days.in' => 'Window must be 1, 2, or 3 days.',
        ];
    }

    // ---- computed -----------------------------------------------------

    /**
     * File Flag CTA is disabled until required fields are set.
     * (Sport / confidence / window all have defaults so this hinges on
     * player_name + team in practice — matches the "player + sport +
     * confidence + window" spec once player is filled in.)
     */
    #[Computed]
    public function canSubmit(): bool
    {
        return $this->sport instanceof Sport
            && trim($this->player_name) !== ''
            && trim($this->team) !== ''
            && $this->confidence_tier instanceof ConfidenceTier
            && in_array($this->conversion_window_days, [1, 2, 3], true);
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
        // Format matches design/design_handoff_scoutedge Screen 1.
        return CarbonImmutable::now(config('app.timezone'))
            ->translatedFormat('D · M j · g:i A');
    }

    // ---- actions ------------------------------------------------------

    /**
     * $set-friendly setters for the segmented controls. `wire:click`s use
     * `$set('sport', 'MLB')` and Livewire's enum-prop hydrator does the
     * rest — no explicit action needed. Kept as documentation.
     */

    /**
     * Persist the flag through FlagService, flash success, and route to
     * the Active Flags dashboard.
     */
    public function save(FlagService $flags): void
    {
        $data = $this->validate();

        // FlagService::createFlag defensively strips verdict/user_id and
        // enforces the same BR-003/004/007/009 rules.
        $flag = $flags->createFlag(auth()->user(), [
            'sport' => $data['sport'] instanceof Sport
                ? $data['sport']->value
                : $data['sport'],
            'player_name' => $data['player_name'],
            'team' => $data['team'],
            'position' => $data['position'] ?: null,
            'observation_note' => $data['observation_note'] ?? '',
            'confidence_tier' => $data['confidence_tier'] instanceof ConfidenceTier
                ? $data['confidence_tier']->value
                : $data['confidence_tier'],
            'conversion_window_days' => (int) $data['conversion_window_days'],
            'flagged_date' => $data['flagged_date'],
        ]);

        session()->flash('flag_created', [
            'id' => $flag->id,
            'player' => $flag->player_name,
        ]);

        $this->redirectRoute('flags.index', navigate: true);
    }

    // ---- render -------------------------------------------------------

    public function render()
    {
        return view('livewire.flag-log');
    }
}
