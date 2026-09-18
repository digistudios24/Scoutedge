@php
    $slate     = $this->slate;
    $dateLabel = $this->dateLabel;
    $gameCount = count($slate);

    // Score tone: green >= 25%, amber 15–24%, watch < 15%. Null (unsupported
    // sport / engine miss) reads as watch dim.
    $toneFor = function (?float $score): string {
        if ($score === null) return 'text-watch';
        if ($score >= 0.25)  return 'text-green';
        if ($score >= 0.15)  return 'text-amber';
        return 'text-watch';
    };

    $fmtScore = function (?float $s): string {
        if ($s === null) return '—';
        return number_format($s * 100, 1) . '%';
    };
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
         wire:loading.delay.long so cache-hit renders never flash it. Fires
         on the first computed `slate` resolve when the cache is cold, and
         on any subsequent Livewire round-trip that touches the slate.
         Matches the ScoutEdge eyebrow style used elsewhere on this page.
         ===================================================================== --}}
    <div wire:loading.delay.long class="text-center py-16">
        <div class="inline-flex items-center gap-3 text-text-mid">
            <div class="w-4 h-4 border-2 border-green border-t-transparent rounded-full animate-spin" aria-hidden="true"></div>
            <span class="text-meta uppercase tracking-widest">Loading tonight's slate…</span>
        </div>
    </div>

    <div wire:loading.delay.long.remove class="space-y-5">

    {{-- =====================================================================
         Sport chips — MLB active, others intentionally disabled.
         ===================================================================== --}}
    <div class="px-6">
        <div class="flex items-center gap-2">
            <button
                type="button"
                class="px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest font-semibold
                    bg-green/15 text-green border border-green/40"
                aria-pressed="true"
            >MLB</button>

            <span
                class="px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest
                    bg-transparent text-text-dim border border-border-soft cursor-not-allowed"
                aria-disabled="true"
                title="NBA opens Oct 22"
            >NBA · Oct 22</span>

            <span
                class="px-3 py-1.5 rounded-r7 text-micro uppercase tracking-widest
                    bg-transparent text-text-dim border border-border-soft cursor-not-allowed"
                aria-disabled="true"
                title="NFL — Sundays"
            >NFL · Sun</span>
        </div>
    </div>

    {{-- =====================================================================
         Empty state
         ===================================================================== --}}
    @if ($gameCount === 0)
        <div class="px-6">
            <div class="rounded-r14 border border-border-soft bg-slate/40 px-5 py-8 text-center">
                <div class="text-eyebrow uppercase text-text-dim mb-2 tracking-widest">No games</div>
                <div class="text-card text-text">No games on the slate.</div>
                <div class="text-meta text-text-mid mt-1">Check back tomorrow.</div>
            </div>
        </div>
    @else

    {{-- =====================================================================
         Game-grouped list — one section per game.
         Layout is intentionally NOT a grid of avatar cards. Each game is a
         header block followed by a mono-numbered player list — reads as a
         scouting sheet, not a leaderboard.
         ===================================================================== --}}
    <div class="space-y-6 px-6">
        @foreach ($slate as $game)
            @php
                $hasStarters = $game['starter_home'] !== null || $game['starter_away'] !== null;
            @endphp

            <section class="rounded-r14 border border-border-soft bg-slate/30 overflow-hidden">

                {{-- Game header --}}
                <header class="px-4 pt-4 pb-3 border-b border-border">
                    <div class="flex items-baseline gap-2">
                        <span class="text-card-lg text-text font-semibold tracking-tight">
                            {{ $game['home_team'] }}
                        </span>
                        <span class="text-meta text-text-dim">vs</span>
                        <span class="text-card-lg text-text-strong font-semibold tracking-tight">
                            {{ $game['away_team'] }}
                        </span>
                    </div>

                    @if ($hasStarters)
                        <div class="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-mono-sm font-mono text-text-mid">
                            <span>
                                {{ $game['starter_home'] ?? '—' }}@if($game['starter_home_hand']) ({{ $game['starter_home_hand'] }})@endif
                            </span>
                            <span class="text-text-dim">·</span>
                            <span>
                                {{ $game['starter_away'] ?? '—' }}@if($game['starter_away_hand']) ({{ $game['starter_away_hand'] }})@endif
                            </span>
                        </div>
                    @else
                        <div class="mt-1.5 text-mono-sm font-mono text-text-dim">
                            Starters TBA
                        </div>
                    @endif
                </header>

                {{-- Player list --}}
                <ul class="divide-y divide-border">
                    @foreach ($game['players'] as $player)
                        @php
                            $score = $player['probability_score'];
                            $tone  = $toneFor($score);
                        @endphp
                        <li class="px-4 py-3">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-baseline gap-2 flex-wrap">
                                        <span class="text-card text-text font-semibold tracking-tight truncate">
                                            {{ $player['name'] }}
                                        </span>
                                        <span class="text-micro uppercase tracking-widest text-text-dim">
                                            {{ $player['team'] }}@if($player['position']) · {{ $player['position'] }}@endif
                                        </span>
                                    </div>

                                    @php
                                        $batter = $player['batter'] ?? null;
                                        $powerTier = $batter['powerTier'] ?? null;
                                        $handEdge = $batter['handedness_edge'] ?? null;
                                        $hasBadges = ! empty($player['top_modifiers'])
                                            || in_array($powerTier, ['elite', 'plus'], true)
                                            || $handEdge !== null;
                                    @endphp

                                    @if ($hasBadges)
                                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                                            {{-- Power-tier badge — only when the tier itself is a signal.
                                                 'average' / 'below' / 'unknown' add no lift, so no pill. --}}
                                            @if ($powerTier === 'elite')
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7
                                                    text-nano uppercase tracking-widest font-semibold
                                                    bg-green/20 text-green border border-green/40">
                                                    Elite Power
                                                </span>
                                            @elseif ($powerTier === 'plus')
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7
                                                    text-nano uppercase tracking-widest font-semibold
                                                    bg-green/10 text-green border border-green/25">
                                                    Plus Power
                                                </span>
                                            @endif

                                            {{-- Handedness edge pill — the founder wants "L vs R" visible
                                                 when the platoon lift is firing. Same-handed matchups
                                                 (edge=null) render no pill. --}}
                                            @if ($handEdge !== null)
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7
                                                    text-nano uppercase tracking-widest font-mono
                                                    bg-amber/10 text-amber border border-amber/30">
                                                    {{ $handEdge }}
                                                </span>
                                            @endif

                                            @foreach ($player['top_modifiers'] as $mod)
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7
                                                    text-nano uppercase tracking-widest
                                                    bg-slate-mid/70 text-text-mid border border-border-soft">
                                                    {{ $mod }}
                                                </span>
                                            @endforeach
                                        </div>
                                    @else
                                        <div class="mt-1.5 text-nano uppercase tracking-widest text-text-dim">
                                            No factors aligned
                                        </div>
                                    @endif
                                </div>

                                <div class="text-right shrink-0">
                                    <div class="text-mono-lg font-mono {{ $tone }} leading-none">
                                        {{ $fmtScore($score) }}
                                    </div>
                                    <button
                                        type="button"
                                        wire:click="flagPlayer(
                                            @js($player['name']),
                                            @js($player['team']),
                                            @js($player['mlb_id'])
                                        )"
                                        class="mt-2 inline-flex items-center gap-1
                                            px-2.5 py-1 rounded-r7
                                            text-nano uppercase tracking-widest font-semibold
                                            bg-green/10 text-green border border-green/30
                                            hover:bg-green/20 hover:border-green/50
                                            transition-colors
                                            focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
                                        aria-label="Flag {{ $player['name'] }}"
                                    >
                                        <span aria-hidden="true">+</span>
                                        <span>Flag</span>
                                    </button>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
    @endif

    </div> {{-- /wire:loading.delay.long.remove wrapper --}}
</div>
