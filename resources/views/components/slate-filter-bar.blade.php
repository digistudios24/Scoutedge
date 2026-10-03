@props([
    'sport'     => 'MLB',     // current Livewire sport prop (MLB | NFL | NHL)
    'gameCount' => 0,         // game count for the ACTIVE sport
    'minScore'  => 0,         // current Livewire minScore prop
    'sortBy'    => 'score',   // current Livewire sortBy prop
])

@php
    $sport = strtoupper((string) $sport);
@endphp

<div class="sticky top-0 z-30 -mx-6 px-6 py-3 bg-canvas/85 backdrop-blur border-b border-border-soft">
    <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">

        {{-- Sport tabs — MLB + NFL are wired; NBA is still stubbed. --}}
        <div class="flex items-center gap-1.5">
            <button
                type="button"
                wire:click="setSport('MLB')"
                @class([
                    'px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest font-semibold transition-colors',
                    'bg-green/15 text-green border border-green/40'          => $sport === 'MLB',
                    'bg-transparent text-text-mid border border-border-soft hover:border-border/80 hover:text-text' => $sport !== 'MLB',
                ])
                aria-pressed="{{ $sport === 'MLB' ? 'true' : 'false' }}"
            >MLB{{ $sport === 'MLB' ? ' · ' . $gameCount : '' }}</button>

            <button
                type="button"
                wire:click="setSport('NFL')"
                @class([
                    'px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest font-semibold transition-colors',
                    'bg-green/15 text-green border border-green/40'          => $sport === 'NFL',
                    'bg-transparent text-text-mid border border-border-soft hover:border-border/80 hover:text-text' => $sport !== 'NFL',
                ])
                aria-pressed="{{ $sport === 'NFL' ? 'true' : 'false' }}"
                title="Anytime TD picks"
            >NFL{{ $sport === 'NFL' ? ' · ' . $gameCount : '' }}</button>

            <button
                type="button"
                wire:click="setSport('NHL')"
                @class([
                    'px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest font-semibold transition-colors',
                    'bg-green/15 text-green border border-green/40'          => $sport === 'NHL',
                    'bg-transparent text-text-mid border border-border-soft hover:border-border/80 hover:text-text' => $sport !== 'NHL',
                ])
                aria-pressed="{{ $sport === 'NHL' ? 'true' : 'false' }}"
                title="Anytime goal picks"
            >NHL{{ $sport === 'NHL' ? ' · ' . $gameCount : '' }}</button>

            @if((bool) config('scoutedge.features.nba_slate', true))
                <button
                    type="button"
                    wire:click="setSport('NBA')"
                    @class([
                        'px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest font-semibold transition-colors',
                        'bg-green/15 text-green border border-green/40'          => $sport === 'NBA',
                        'bg-transparent text-text-mid border border-border-soft hover:border-border/80 hover:text-text' => $sport !== 'NBA',
                    ])
                    aria-pressed="{{ $sport === 'NBA' ? 'true' : 'false' }}"
                    title="First-basket + 20+ points picks"
                >NBA{{ $sport === 'NBA' ? ' · ' . $gameCount : '' }}</button>
            @endif
        </div>

        {{-- Filters --}}
        <div class="flex flex-col gap-3 md:flex-row md:items-center md:gap-4">

            {{-- Min score slider --}}
            <label class="flex items-center gap-2 min-w-0">
                <span class="text-nano uppercase tracking-widest text-text-mid shrink-0">Min score</span>
                <input
                    type="range"
                    min="0" max="100" step="5"
                    wire:model.live="minScore"
                    class="w-32 accent-green"
                    aria-label="Minimum score filter"
                />
                <span class="font-mono text-mono-sm text-text w-8 text-right shrink-0">
                    {{ (int) $minScore }}
                </span>
            </label>

            {{-- Sort dropdown — labels swap per sport but option values stay
                 stable so the Livewire wire model remains a single string. --}}
            <label class="flex items-center gap-2">
                <span class="text-nano uppercase tracking-widest text-text-mid shrink-0">Sort</span>
                <select
                    wire:model.live="sortBy"
                    class="bg-slate-mid border border-border-soft rounded-r7
                           text-meta text-text-strong pl-2 pr-6 py-1
                           focus:outline-none focus:ring-2 focus:ring-green/60"
                    aria-label="Sort picks by"
                >
                    <option value="score">Score (high &rarr; low)</option>
                    @if($sport === 'NFL')
                        <option value="recentHr">Recent TDs (high &rarr; low)</option>
                        <option value="splitOps" title="Opponent's defensive rank vs this position — worst defenses first">Opponent D rank (worst &rarr; best)</option>
                    @elseif($sport === 'NHL')
                        <option value="recentHr">Recent Goals (high &rarr; low)</option>
                        <option value="splitOps" title="Shots per game — higher means more goal-scoring volume">Shots per game (high &rarr; low)</option>
                    @elseif($sport === 'NBA')
                        <option value="recentHr">Recent First Baskets (high &rarr; low)</option>
                        <option value="splitOps" title="Usage rate — higher means more possessions owned">Usage rate (high &rarr; low)</option>
                    @else
                        <option value="recentHr">Recent HRs (high &rarr; low)</option>
                        <option value="splitOps" title="On-base Plus Slugging (OPS) vs the opposing pitcher's hand — higher is better">Batter OPS split (high &rarr; low)</option>
                    @endif
                </select>
            </label>
        </div>
    </div>
</div>
