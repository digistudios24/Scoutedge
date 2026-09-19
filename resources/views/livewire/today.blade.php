@php
    $slate     = $this->slate;
    $dateLabel = $this->dateLabel;
    $gameCount = count($slate);

    // Flat index for the ANALYSIS drawer hook so Agent 3's drawer can key
    // off a stable, session-scoped id per pick (game × player position).
    $flatIndex = 0;
@endphp

<x-slot name="header">
    <div class="flex justify-between items-start gap-4">
        <div>
            <x-eyebrow color="green" class="mb-2">Today's slate</x-eyebrow>
            <h1 class="text-title text-text">
                @if ($gameCount === 0)
                    Slate empty
                @else
                    {{ $gameCount }} {{ Str::plural('game', $gameCount) }} · {{ $dateLabel }}
                @endif
            </h1>
        </div>
        <div class="text-right shrink-0">
            <x-mono-number size="xl" color="text" class="leading-none">
                {{ str_pad((string) $gameCount, 2, '0', STR_PAD_LEFT) }}
            </x-mono-number>
            <div class="text-nano uppercase text-text-dim mt-1 tracking-widest">Games</div>
        </div>
    </div>
</x-slot>

<div class="pt-4 pb-6 space-y-5">

    {{-- =====================================================================
         Loading spinner — only shown for genuinely slow loads (>=750ms) via
         wire:loading.delay.long so cache-hit renders never flash it.
         ===================================================================== --}}
    <div wire:loading.delay.long class="text-center py-16">
        <div class="inline-flex items-center gap-3 text-text-mid">
            <div class="w-4 h-4 border-2 border-green border-t-transparent rounded-full animate-spin" aria-hidden="true"></div>
            <span class="text-meta uppercase tracking-widest">Loading tonight's slate…</span>
        </div>
    </div>

    <div wire:loading.delay.long.remove class="space-y-5">

        {{-- Sticky filter bar (sport tabs + min-score slider + sort). --}}
        <div class="px-6">
            <x-slate-filter-bar
                :game-count="$gameCount"
                :min-score="$minScore"
                :sort-by="$sortBy"
            />
        </div>

        {{-- =================================================================
             Empty state — no games at all (schedule empty or all-cut).
             ================================================================= --}}
        @if ($gameCount === 0)
            <div class="px-6">
                <div class="rounded-r14 border border-border-soft bg-slate/40 px-5 py-8 text-center">
                    <div class="text-eyebrow uppercase text-text-dim mb-2 tracking-widest">No games</div>
                    <div class="text-card text-text">No games on the slate.</div>
                    <div class="text-meta text-text-mid mt-1">Check back tomorrow.</div>
                </div>
            </div>
        @else

        {{-- =================================================================
             Game-grouped list — one section per game.
             Each game renders <x-game-header-card /> then a stack of
             <x-hr-pick-card /> for its filtered/sorted picks.
             ================================================================= --}}
        <div class="space-y-6 px-6">
            @foreach ($slate as $game)
                @php
                    $players = $game['players'] ?? [];
                @endphp

                <section class="rounded-r14 border border-border-soft bg-slate/30 overflow-hidden">

                    <x-game-header-card :game="$game" />

                    @if(empty($players))
                        <div class="px-4 py-6 text-center">
                            <div class="text-eyebrow uppercase text-text-dim tracking-widest">
                                No picks match filter
                            </div>
                            <div class="text-meta text-text-mid mt-1">
                                Lower the min score to see more.
                            </div>
                        </div>
                    @else
                        <div class="p-3 space-y-3">
                            @foreach ($players as $player)
                                <x-hr-pick-card
                                    :item="$player"
                                    :game="$game"
                                    :item-index="$flatIndex"
                                />
                                @php $flatIndex++; @endphp
                            @endforeach
                        </div>
                    @endif
                </section>
            @endforeach
        </div>
        @endif

    </div> {{-- /wire:loading.delay.long.remove wrapper --}}

    {{-- =====================================================================
         Analysis drawer — slide-in receipts for the pick currently under
         analyze(). Rendered only when the Livewire component has an open
         pick; the drawer itself owns close-on-ESC / close-on-backdrop.
         ===================================================================== --}}
    @if ($this->analyzingItem)
        <x-pick-analysis-drawer :item="$this->analyzingItem" />
    @endif
</div>
