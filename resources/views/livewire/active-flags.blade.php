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
                {{-- wire:key survives DOM re-order after a verdict lands. --}}
                <div wire:key="today-{{ $flag->id }}" class="relative">
                    {{-- Subtle edit affordance. Only active flags (verdict===null)
                         are ever in this list, so no guard needed — but keep the
                         @if for parity with the in-window band below. --}}
                    @if($flag->verdict === null)
                        <a
                            href="{{ route('flags.edit', $flag) }}"
                            wire:navigate
                            aria-label="Edit read for {{ $flag->player_name }}"
                            title="Edit"
                            class="absolute top-2 right-2 z-20 w-7 h-7 rounded-r7
                                border border-border-soft bg-slate/70 backdrop-blur
                                text-text-dim hover:text-text
                                flex items-center justify-center
                                transition-colors"
                        >
                            <svg width="12" height="12" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                                <path d="M11.5 2.5l2 2L5 13H3v-2l8.5-8.5z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>
                            </svg>
                        </a>
                    @endif
                    @if($index === 0)
                        {{-- Featured urgent card. showActions=false because the
                             anonymous shell's Hit/Miss buttons don't own the
                             wire:click bindings — the action row below wires
                             directly to markHit/markMiss on this component. --}}
                        <x-flag-card :flag="$flag" variant="urgent" :show-actions="false" />

                        <div class="grid grid-cols-2 gap-2 mt-2">
                            <button
                                type="button"
                                wire:click="markHit({{ $flag->id }})"
                                wire:loading.attr="disabled"
                                wire:target="markHit({{ $flag->id }}),markMiss({{ $flag->id }})"
                                class="py-2.5 rounded-r10 text-meta font-bold uppercase tracking-widest text-green border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green disabled:opacity-50"
                                style="background: rgba(0,255,135,0.10); border-color: rgba(0,255,135,0.30);"
                                aria-label="Mark {{ $flag->player_name }} as hit"
                            >
                                <span aria-hidden="true">&check;</span> Hit
                            </button>
                            <button
                                type="button"
                                wire:click="markMiss({{ $flag->id }})"
                                wire:loading.attr="disabled"
                                wire:target="markHit({{ $flag->id }}),markMiss({{ $flag->id }})"
                                class="py-2.5 rounded-r10 text-meta font-bold uppercase tracking-widest text-red border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red disabled:opacity-50"
                                style="background: rgba(255,92,92,0.05); border-color: rgba(255,92,92,0.25);"
                                aria-label="Mark {{ $flag->player_name }} as miss"
                            >
                                <span aria-hidden="true">&times;</span> Miss
                            </button>
                        </div>
                    @else
                        {{-- Compact secondary urgent card. No inline actions
                             per design; tapping the card would open detail
                             view (out of scope, Phase 3). --}}
                        <x-flag-card :flag="$flag" variant="urgent-secondary" />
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
                <div wire:key="in-window-{{ $flag->id }}" class="relative">
                    @if($flag->verdict === null)
                        <a
                            href="{{ route('flags.edit', $flag) }}"
                            wire:navigate
                            aria-label="Edit read for {{ $flag->player_name }}"
                            title="Edit"
                            class="absolute top-2 right-2 z-20 w-7 h-7 rounded-r7
                                border border-border-soft bg-slate/70 backdrop-blur
                                text-text-dim hover:text-text
                                flex items-center justify-center
                                transition-colors"
                        >
                            <svg width="12" height="12" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                                <path d="M11.5 2.5l2 2L5 13H3v-2l8.5-8.5z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>
                            </svg>
                        </a>
                    @endif
                    <x-flag-card :flag="$flag" variant="in-window" />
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
