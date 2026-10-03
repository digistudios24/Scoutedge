<?php

namespace App\Livewire;

use App\Dtos\ProbabilityResult;
use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Models\Flag;
use App\Services\FlagService;
use App\Services\Probability\ProbabilityEngine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * ActiveFlags — the command-center dashboard (Screen 2).
 *
 * Renders the owner's live flags in two bands:
 *   - "Today's Attention" — active flags whose window closes today.
 *   - "In Window" — active flags with time still on the clock, filterable
 *     by sport (MLB/NBA) or confidence (high).
 *
 * SSOT bindings:
 *   BR-005  A flag whose verdict is set never returns to the active board.
 *           `Flag::active()` = `whereNull('verdict')`, so once
 *           recordVerdict() lands, the flag disappears from every computed
 *           collection here on the next unset()/re-render.
 *   BR-006  window_closes_at = flagged_date + conversion_window_days.
 *           "Today" here is Carbon::today(APP_TIMEZONE), matching the
 *           model's `expiringToday` scope and DB-DESIGN.md §2.
 *
 * Query bindings (docs/database/QUERY-PATTERNS.md):
 *   §1 Today's Attention  — hits flags_user_verdict_close_idx.
 *   §2 In-Window list     — same index, opposite range.
 *   §3/§4 filter chips    — hits sport / confidence composites.
 *
 * Route (`/flags`) is already gated by `auth` + `owner`; the mount()
 * assertion is defense-in-depth per the FlagLog precedent.
 */
#[Layout('layouts.owner-desktop')]
#[Title('Active flags · ScoutEdge')]
class ActiveFlags extends Component
{
    /**
     * The filter chip currently selected. Must be one of the closed set
     * below — anything else falls back to 'all' at render time.
     *
     * Kept in the URL so a chip selection survives a soft nav.
     */
    #[Url(as: 'f', except: 'all')]
    public string $filter = 'all';

    /** Allowed filter values. Guarded in setFilter() and at read time. */
    private const FILTERS = ['all', 'MLB', 'NBA', 'NFL', 'NHL', 'high'];

    public function mount(): void
    {
        // Defense-in-depth. Route is already gated by `owner` middleware.
        abort_unless(auth()->user()?->role === 'owner', 403);

        if (! in_array($this->filter, self::FILTERS, true)) {
            $this->filter = 'all';
        }
    }

    // -----------------------------------------------------------------
    // Actions
    // -----------------------------------------------------------------

    /**
     * Mark a flag as Hit. Verifies ownership before the service call so a
     * crafted flagId from a different owner can never mutate rows.
     * BR-005 — the service refuses to overwrite an already-decided flag.
     */
    public function markHit(int $flagId, FlagService $flags): void
    {
        $flag = $this->ownedFlag($flagId);

        if ($flag === null || $flag->verdict !== null) {
            return; // Silently no-op; the flag will simply drop off the board.
        }

        $flags->recordVerdict($flag, 'hit');

        $this->dispatch('flag-decided', flagId: $flagId, verdict: 'hit');
        $this->refreshLists();
    }

    /**
     * Mark a flag as Miss. Same guardrails as markHit().
     */
    public function markMiss(int $flagId, FlagService $flags): void
    {
        $flag = $this->ownedFlag($flagId);

        if ($flag === null || $flag->verdict !== null) {
            return;
        }

        $flags->recordVerdict($flag, 'miss');

        $this->dispatch('flag-decided', flagId: $flagId, verdict: 'miss');
        $this->refreshLists();
    }

    /**
     * Filter chip click handler. Silently clamps to 'all' on unknown input.
     */
    public function setFilter(string $f): void
    {
        $this->filter = in_array($f, self::FILTERS, true) ? $f : 'all';
        $this->refreshLists();
    }

    /**
     * Ownership-scoped flag lookup — refuses cross-owner mutation attempts.
     */
    private function ownedFlag(int $flagId): ?Flag
    {
        return Flag::query()
            ->forUser((int) auth()->id())
            ->whereKey($flagId)
            ->first();
    }

    /**
     * Invalidate every computed collection so the next render re-hits the
     * DB. Cheap — the queries are indexed and bounded per owner.
     */
    private function refreshLists(): void
    {
        unset(
            $this->todayFlags,
            $this->inWindowFlags,
            $this->openCount,
            $this->verdictDueCount,
            $this->filterCounts,
            $this->probabilitiesFor,
        );
    }

    // -----------------------------------------------------------------
    // Computed reads (each re-hits DB; live per ADR-003 no-cached-stats)
    // -----------------------------------------------------------------

    /**
     * Base scope for every read: this owner's active flags. Consumers
     * layer whereDate / sport / confidence filters on top.
     */
    private function baseActive(): \Illuminate\Database\Eloquent\Builder
    {
        return Flag::query()
            ->forUser((int) auth()->id())
            ->active();
    }

    private function today(): string
    {
        return CarbonImmutable::today(config('app.timezone'))->toDateString();
    }

    /**
     * The owner's active flags whose window closes TODAY or has ALREADY
     * CLOSED (overdue-but-not-yet-swept). Ordered by confidence (high
     * first) then created_at DESC so the most-confident, most-recent
     * read leads.
     *
     * WHY overdue is included: the nightly `flags:expire` command sweeps
     * overdue flags at 00:05 ET and flips them to `expired`. Between
     * "window closed" and "sweep runs" (up to ~24h if scheduler misses
     * a night) the flag stays `active` with a past window_closes_at.
     * Previously this band was `whereDate = today` (strict equality)
     * and inWindowFlags was `> today`, so overdue flags landed nowhere
     * — the filter chip counted them but the list never rendered them.
     * The user then saw "1 flag" in the chip but "Nothing open" as the
     * empty state.
     *
     * Aligns this band with the header VERDICT DUE count which already
     * used `<= today` semantics.
     *
     * @return Collection<int, Flag>
     */
    #[Computed]
    public function todayFlags(): Collection
    {
        return $this->baseActive()
            ->whereDate('window_closes_at', '<=', $this->today())
            ->orderByRaw("CASE confidence_tier WHEN 'high' THEN 1 WHEN 'medium' THEN 2 WHEN 'watch' THEN 3 ELSE 4 END")
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * QUERY-PATTERNS.md §2 — active flags with time on the clock, filtered
     * by the currently-selected chip. Ordered soonest-closing first, then
     * confidence-tier so a High-tier read outranks a Watch-tier one
     * closing on the same day.
     *
     * @return Collection<int, Flag>
     */
    #[Computed]
    public function inWindowFlags(): Collection
    {
        $q = $this->baseActive()
            ->whereDate('window_closes_at', '>', $this->today());

        match ($this->filter) {
            'MLB' => $q->bySport(Sport::MLB->value),
            'NBA' => $q->bySport(Sport::NBA->value),
            'NFL' => $q->bySport(Sport::NFL->value),
            'NHL' => $q->bySport(Sport::NHL->value),
            'high' => $q->byConfidence(ConfidenceTier::High->value),
            default => null,
        };

        return $q
            ->orderBy('window_closes_at')
            ->orderByRaw("CASE confidence_tier WHEN 'high' THEN 1 WHEN 'medium' THEN 2 WHEN 'watch' THEN 3 ELSE 4 END")
            ->get();
    }

    /**
     * Total active flags for the header title ("N flags open."). Not
     * affected by the filter — the header counts everything unresolved.
     */
    #[Computed]
    public function openCount(): int
    {
        return $this->baseActive()->count();
    }

    /**
     * Header amber "VERDICT DUE" counter — active flags that need a call
     * today or should already have been called. Includes closed-tonight
     * and overdue-but-not-yet-swept flags.
     */
    #[Computed]
    public function verdictDueCount(): int
    {
        return $this->baseActive()
            ->whereDate('window_closes_at', '<=', $this->today())
            ->count();
    }

    /**
     * Per-chip counts for the filter row labels ("MLB · 8"). One indexed
     * aggregate per chip; still fast at Phase-1 volumes and cheaper than
     * loading all rows into PHP to bucket.
     *
     * @return array{all:int, MLB:int, NFL:int, high:int}
     */
    #[Computed]
    public function filterCounts(): array
    {
        return [
            'all' => $this->baseActive()->count(),
            'MLB' => $this->baseActive()->bySport(Sport::MLB->value)->count(),
            'NBA' => $this->baseActive()->bySport(Sport::NBA->value)->count(),
            'NFL' => $this->baseActive()->bySport(Sport::NFL->value)->count(),
            'NHL' => $this->baseActive()->bySport(Sport::NHL->value)->count(),
            'high' => $this->baseActive()->byConfidence(ConfidenceTier::High->value)->count(),
        ];
    }

    /**
     * Rule-based probability score for every visible active flag, keyed by
     * flag id. Loops both bands so a single indexed lookup per row is
     * enough for the "Model N% · Market M% · Edge ±K%" strip below each
     * card. A per-flag failure yields null — the strip just hides that
     * row's model column rather than raising.
     *
     * @return array<int, ?ProbabilityResult>
     */
    #[Computed]
    public function probabilitiesFor(): array
    {
        $engine = app(ProbabilityEngine::class);
        $out = [];

        foreach ([$this->todayFlags, $this->inWindowFlags] as $band) {
            foreach ($band as $flag) {
                if (! $flag instanceof Flag || isset($out[$flag->id])) {
                    continue;
                }
                try {
                    $out[$flag->id] = $engine->computeFor($flag);
                } catch (\Throwable $e) {
                    \Log::warning('ActiveFlags: ProbabilityEngine failed for flag', [
                        'flag_id' => $flag->id,
                        'error'   => $e->getMessage(),
                    ]);
                    $out[$flag->id] = null;
                }
            }
        }

        return $out;
    }

    // -----------------------------------------------------------------
    // Render
    // -----------------------------------------------------------------

    public function render()
    {
        return view('livewire.active-flags');
    }
}
