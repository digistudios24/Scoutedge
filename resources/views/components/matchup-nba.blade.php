@props([
    'matchup' => null,
])

{{-- NBA matchup panel placeholder. The FlagLog form dynamically
     resolves <x-matchup-{sport}/> from strtolower($sportValue); without
     this file the Blade compiler throws "View component [matchup-nba]
     not found" the moment the user flips to NBA. The panel stays
     minimal in v1 — the NbaMatchupService already feeds the drawer
     with pace + usage; a dedicated matchup component ships with
     opponent-DRtg data in a follow-up. --}}
<div class="rounded-r12 border border-border-soft bg-slate-mid/30 px-4 py-3">
    <div class="font-mono text-nano uppercase text-text-dim tracking-widest mb-1">
        Matchup &middot; NBA
    </div>
    <div class="text-meta text-text-mid">
        Pace projection + usage context lands on the pick card above.
        File the flag — the engine uses starter-rotation + home-court + Vegas pace proxy.
    </div>
</div>
