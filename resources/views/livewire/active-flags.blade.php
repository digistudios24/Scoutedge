<x-slot name="header">
    {{-- Header row per design/design_handoff_scoutedge README §"Screen 2 — Header":
         left = eyebrow + title; right = urgent counter + "VERDICT DUE" label. --}}
    <div class="flex justify-between items-start gap-4">
        <div>
            <x-eyebrow color="green" class="mb-2">Active Board</x-eyebrow>
            <h1 class="text-title text-text">{{ $this->openCount }} flags open.</h1>
        </div>

        <div class="text-right shrink-0">
            <x-mono-number size="xl" color="amber" class="leading-none">
                {{ str_pad((string) $this->verdictDueCount, 2, '0', STR_PAD_LEFT) }}
            </x-mono-number>
            <div class="text-nano uppercase text-amber mt-1 tracking-widest">Verdict Due</div>
        </div>
    </div>
</x-slot>

@php
    // Cached once per render — the probability lookup by flag id.
    $probs = $this->probabilitiesFor;

    /**
     * Implied probability from American odds:
     *   positive → 100 / (odds + 100)
     *   negative → (-odds) / ((-odds) + 100)
     */
    $impliedFromOdds = function (?int $odds): ?float {
        if ($odds === null || $odds === 0) {
            return null;
        }
        return $odds > 0
            ? 100 / ($odds + 100)
            : (-$odds) / ((-$odds) + 100);
    };
@endphp

{{-- Root wrapper — wire:poll refreshes the board every 60s so a passed
     window_closes_at midnight shows without a manual reload. Also acts as
     graceful-degradation for pull-to-refresh (design §"Screen 2 — Interactions"). --}}
<div wire:poll.60s class="pt-4 pb-6 space-y-6">

    {{-- ================================================================
         Filter chips row · horizontal-scroll, chip labels carry counts.
         `wire:click` calls setFilter() on the parent Livewire component.
         ================================================================ --}}
    <div class="overflow-x-auto -mx-6 px-6">
        <div class="flex items-center gap-2 min-w-max">
            <x-filter-chip :active="$filter === 'all'" wire:click="setFilter('all')">
                All &middot; {{ $this->filterCounts['all'] }}
            </x-filter-chip>
            <x-filter-chip :active="$filter === 'MLB'" wire:click="setFilter('MLB')">
                MLB &middot; {{ $this->filterCounts['MLB'] }}
            </x-filter-chip>
            <x-filter-chip :active="$filter === 'NBA'" wire:click="setFilter('NBA')">
                NBA &middot; {{ $this->filterCounts['NBA'] }}
            </x-filter-chip>
            <x-filter-chip :active="$filter === 'high'" wire:click="setFilter('high')">
                High &middot; {{ $this->filterCounts['high'] }}
            </x-filter-chip>
        </div>
    </div>

    {{-- ================================================================
         Today's Attention — only rendered when there is at least one
         active flag closing today. The first card is the featured
         "urgent" variant; subsequent cards fall back to the compact
         urgent-secondary shell.
         ================================================================ --}}
    @if($this->todayFlags->isNotEmpty())
        <section class="px-6 space-y-3" aria-label="Today's attention">
            <x-section-divider color="amber" :pulse="true">Today's Attention</x-section-divider>

            @foreach($this->todayFlags as $index => $flag)
                @php
                    $prob = $probs[$flag->id] ?? null;
                    $modelPct = ($prob !== null && $prob->score !== null)
                        ? (int) round($prob->score * 100)
                        : null;
                    $marketProb = $impliedFromOdds(
                        $flag->odds_at_flag !== null ? (int) $flag->odds_at_flag : null
                    );
                    $marketPct = $marketProb !== null ? (int) round($marketProb * 100) : null;
                    $showModelStrip = $flag->odds_at_flag !== null && $modelPct !== null;
                    $edgePct = ($showModelStrip && $marketPct !== null)
                        ? $modelPct - $marketPct
                        : null;
                @endphp
                {{-- wire:key survives DOM re-order after a verdict lands. --}}
                <div wire:key="today-{{ $flag->id }}">
                    @if($index === 0)
                        <x-flag-card :flag="$flag" variant="urgent" :show-actions="false" />
                    @else
                        <x-flag-card :flag="$flag" variant="urgent-secondary" />
                    @endif

                    @if($flag->verdict === null)
                        {{-- Action bar (Edit | Hit | Miss) — consistent placement
                             below every active card so the days-counter column
                             stays readable and the outcome can be marked any time. --}}
                        <div class="mt-2 grid grid-cols-[1fr_1fr_1fr] gap-2">
                            <a
                                href="{{ route('flags.edit', $flag) }}"
                                wire:navigate
                                aria-label="Edit read for {{ $flag->player_name }}"
                                class="flex items-center justify-center gap-1.5 py-2 rounded-r10
                                    border border-border-soft bg-slate text-text-mid
                                    text-nano uppercase tracking-widest font-semibold
                                    hover:text-text hover:border-border-soft/80 transition-colors"
                            >
                                <svg width="10" height="10" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                                    <path d="M11.5 2.5l2 2L5 13H3v-2l8.5-8.5z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>
                                </svg>
                                Edit
                            </a>
                            <button
                                type="button"
                                wire:click="markHit({{ $flag->id }})"
                                wire:loading.attr="disabled"
                                wire:target="markHit({{ $flag->id }}),markMiss({{ $flag->id }})"
                                class="flex items-center justify-center gap-1.5 py-2 rounded-r10
                                    border border-green/30 bg-green/10 text-green
                                    text-nano uppercase tracking-widest font-bold
                                    hover:bg-green/15 transition-colors
                                    disabled:opacity-50 disabled:cursor-not-allowed"
                                aria-label="Mark {{ $flag->player_name }} as hit"
                            >
                                <span aria-hidden="true">&check;</span> Hit
                            </button>
                            <button
                                type="button"
                                wire:click="markMiss({{ $flag->id }})"
                                wire:loading.attr="disabled"
                                wire:target="markHit({{ $flag->id }}),markMiss({{ $flag->id }})"
                                class="flex items-center justify-center gap-1.5 py-2 rounded-r10
                                    border border-red/25 bg-red/[0.05] text-red
                                    text-nano uppercase tracking-widest font-bold
                                    hover:bg-red/10 transition-colors
                                    disabled:opacity-50 disabled:cursor-not-allowed"
                                aria-label="Mark {{ $flag->player_name }} as miss"
                            >
                                <span aria-hidden="true">&times;</span> Miss
                            </button>
                        </div>
                    @endif

                    @if ($showModelStrip)
                        @php
                            $edgeTone = $edgePct === null
                                ? 'text-text-mid'
                                : ($edgePct > 0 ? 'text-green'
                                    : ($edgePct < 0 ? 'text-red' : 'text-text-mid'));
                            $edgeSign = ($edgePct !== null && $edgePct > 0) ? '+' : '';
                        @endphp
                        <div
                            class="mt-1.5 flex items-center gap-2 font-mono text-mono-xs text-text-mid tracking-[0.04em] px-1"
                            data-testid="model-strip"
                            data-flag-id="{{ $flag->id }}"
                            aria-label="Model versus market"
                        >
                            <span>Model: <span class="text-text">{{ $modelPct }}%</span></span>
                            @if ($marketPct !== null)
                                <span class="text-slate-edge" aria-hidden="true">&middot;</span>
                                <span>Market: <span class="text-text">{{ $marketPct }}%</span></span>
                            @endif
                            @if ($edgePct !== null)
                                <span class="text-slate-edge" aria-hidden="true">&middot;</span>
                                <span class="{{ $edgeTone }}">Edge {{ $edgeSign }}{{ $edgePct }}%</span>
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </section>
    @endif

    {{-- ================================================================
         In Window — everything else that's still active, filtered by chip.
         Rendered even when empty *unless* both bands are empty — in that
         case the friendly empty state stands in for the whole board.
         ================================================================ --}}
    @if($this->inWindowFlags->isNotEmpty())
        <section class="px-6 space-y-3" aria-label="In window">
            <x-section-divider color="border">In Window</x-section-divider>

            @foreach($this->inWindowFlags as $flag)
                @php
                    $prob = $probs[$flag->id] ?? null;
                    $modelPct = ($prob !== null && $prob->score !== null)
                        ? (int) round($prob->score * 100)
                        : null;
                    $marketProb = $impliedFromOdds(
                        $flag->odds_at_flag !== null ? (int) $flag->odds_at_flag : null
                    );
                    $marketPct = $marketProb !== null ? (int) round($marketProb * 100) : null;
                    $showModelStrip = $flag->odds_at_flag !== null && $modelPct !== null;
                    $edgePct = ($showModelStrip && $marketPct !== null)
                        ? $modelPct - $marketPct
                        : null;
                @endphp
                <div wire:key="in-window-{{ $flag->id }}">
                    <x-flag-card :flag="$flag" variant="in-window" />

                    @if($flag->verdict === null)
                        {{-- Action bar: Edit + Hit + Miss on every in-window card.
                             You can call the outcome any time — no need to wait
                             for the window to close. --}}
                        <div class="mt-2 grid grid-cols-[1fr_1fr_1fr] gap-2">
                            <a
                                href="{{ route('flags.edit', $flag) }}"
                                wire:navigate
                                aria-label="Edit read for {{ $flag->player_name }}"
                                class="flex items-center justify-center gap-1.5 py-2 rounded-r10
                                    border border-border-soft bg-slate text-text-mid
                                    text-nano uppercase tracking-widest font-semibold
                                    hover:text-text hover:border-border-soft/80 transition-colors"
                            >
                                <svg width="10" height="10" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                                    <path d="M11.5 2.5l2 2L5 13H3v-2l8.5-8.5z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>
                                </svg>
                                Edit
                            </a>
                            <button
                                type="button"
                                wire:click="markHit({{ $flag->id }})"
                                wire:loading.attr="disabled"
                                wire:target="markHit({{ $flag->id }}),markMiss({{ $flag->id }})"
                                class="flex items-center justify-center gap-1.5 py-2 rounded-r10
                                    border border-green/30 bg-green/10 text-green
                                    text-nano uppercase tracking-widest font-bold
                                    hover:bg-green/15 transition-colors
                                    disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                <span aria-hidden="true">&check;</span> Hit
                            </button>
                            <button
                                type="button"
                                wire:click="markMiss({{ $flag->id }})"
                                wire:loading.attr="disabled"
                                wire:target="markHit({{ $flag->id }}),markMiss({{ $flag->id }})"
                                class="flex items-center justify-center gap-1.5 py-2 rounded-r10
                                    border border-red/25 bg-red/[0.05] text-red
                                    text-nano uppercase tracking-widest font-bold
                                    hover:bg-red/10 transition-colors
                                    disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                <span aria-hidden="true">&times;</span> Miss
                            </button>
                        </div>
                    @endif

                    @if ($showModelStrip)
                        @php
                            $edgeTone = $edgePct === null
                                ? 'text-text-mid'
                                : ($edgePct > 0 ? 'text-green'
                                    : ($edgePct < 0 ? 'text-red' : 'text-text-mid'));
                            $edgeSign = ($edgePct !== null && $edgePct > 0) ? '+' : '';
                        @endphp
                        <div
                            class="mt-1.5 flex items-center gap-2 font-mono text-mono-xs text-text-mid tracking-[0.04em] px-1"
                            data-testid="model-strip"
                            data-flag-id="{{ $flag->id }}"
                            aria-label="Model versus market"
                        >
                            <span>Model: <span class="text-text">{{ $modelPct }}%</span></span>
                            @if ($marketPct !== null)
                                <span class="text-slate-edge" aria-hidden="true">&middot;</span>
                                <span>Market: <span class="text-text">{{ $marketPct }}%</span></span>
                            @endif
                            @if ($edgePct !== null)
                                <span class="text-slate-edge" aria-hidden="true">&middot;</span>
                                <span class="{{ $edgeTone }}">Edge {{ $edgeSign }}{{ $edgePct }}%</span>
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </section>
    @endif

    {{-- ================================================================
         Empty state — the whole board is clear. Founder brief calls out:
         "the edge starts here." The <x-flag-empty-state /> partial owns
         the copy and CTA.
         ================================================================ --}}
    @if($this->todayFlags->isEmpty() && $this->inWindowFlags->isEmpty())
        <div class="px-6 pt-6">
            <x-flag-empty-state />
        </div>
    @endif
</div>
