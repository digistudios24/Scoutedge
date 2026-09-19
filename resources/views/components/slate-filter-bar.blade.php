@props([
    'gameCount' => 0,        // MLB game count (small chip)
    'minScore'  => 0,        // current Livewire minScore prop
    'sortBy'    => 'score',  // current Livewire sortBy prop
])

<div class="sticky top-0 z-30 -mx-6 px-6 py-3 bg-canvas/85 backdrop-blur border-b border-border-soft">
    <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">

        {{-- Sport tabs --}}
        <div class="flex items-center gap-1.5">
            <button
                type="button"
                class="px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest font-semibold
                    bg-green/15 text-green border border-green/40"
                aria-pressed="true"
            >MLB · {{ $gameCount }}</button>

            <span
                class="px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest
                    bg-transparent text-text-dim border border-border-soft cursor-not-allowed"
                aria-disabled="true"
                title="NBA opens Oct 22"
            >NBA · 0</span>

            <span
                class="px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest
                    bg-transparent text-text-dim border border-border-soft cursor-not-allowed"
                aria-disabled="true"
                title="NFL — Sundays"
            >NFL · 0</span>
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

            {{-- Sort dropdown --}}
            <label class="flex items-center gap-2">
                <span class="text-nano uppercase tracking-widest text-text-mid shrink-0">Sort</span>
                <select
                    wire:model.live="sortBy"
                    class="bg-slate-mid border border-border-soft rounded-r7
                           text-meta text-text-strong pl-2 pr-6 py-1
                           focus:outline-none focus:ring-2 focus:ring-green/60"
                    aria-label="Sort picks by"
                >
                    <option value="score">Score (high → low)</option>
                    <option value="recentHr">Recent HR (high → low)</option>
                    <option value="splitOps">Split OPS (high → low)</option>
                </select>
            </label>
        </div>
    </div>
</div>
