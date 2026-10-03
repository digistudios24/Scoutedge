@props([
    'matchup' => null,
])

{{-- NHL matchup panel placeholder. The FlagLog form dynamically
     resolves <x-matchup-{sport}/> from strtolower($sportValue); without
     this file the Blade compiler throws "View component [matchup-nhl]
     not found" the moment the user flips to NHL. The panel is kept
     minimal until an NhlMatchupService ships: no inline fetches, no
     speculative sections — just a tasteful "coverage lands later" row
     so the form reads intentional. --}}
<div class="rounded-r12 border border-border-soft bg-slate-mid/30 px-4 py-3">
    <div class="font-mono text-nano uppercase text-text-dim tracking-widest mb-1">
        Matchup · NHL
    </div>
    <div class="text-meta text-text-mid">
        Opposing goalie + line context lands with the next NHL update.
        File the flag — the engine already uses the slate's goalie tag + Vegas implied.
    </div>
</div>
