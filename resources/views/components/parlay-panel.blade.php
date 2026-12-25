@props([
    'parlays'    => [],
    'pool'       => ['games' => [], 'started' => 0],
    'slip'       => null,
    'watched'    => [],
    'sport'      => 'NHL',
    'canAnalyze' => false,
])

{{-- One-leg-per-game parlay panel shared by /today (owner) and /pick
     (subscriber). Star / remove buttons call the host component's
     toggleWatch(gameIndex, playerIndex); analyze buttons call analyze()
     only when the host has the analysis drawer (canAnalyze). --}}
@php $gameParlays = $parlays; $mySlip = $slip; $parlayPool = $pool; @endphp
@if (! empty($gameParlays) || $mySlip !== null)
    @php
        $poolGames = $parlayPool['games'];
        $watchedSet = array_flip($watched);
        $slipCount = count($mySlip['legs'] ?? []);
        $firstTab = $slipCount > 0 ? 'mine' : (string) (array_key_first($gameParlays) ?? 'mine');
    @endphp
    <div x-data="{ tab: '{{ $firstTab }}' }"
         class="rounded-r10 border border-border-soft bg-slate/60 px-3 py-3"
         aria-label="Parlay builder, one leg per game">
        <div class="flex items-center justify-between gap-2 flex-wrap">
            <div>
                <div class="text-nano font-bold uppercase tracking-widest text-green">Parlay · one leg per game</div>
                <div class="text-nano text-text-dim mt-0.5">
                    Scanned all {{ count($poolGames) }} {{ count($poolGames) === 1 ? 'game' : 'games' }} on the slate, then took the strongest
                </div>
            </div>
            <div class="inline-flex rounded-r7 border border-border-soft overflow-hidden" role="tablist">
                @foreach ($gameParlays as $n => $gp)
                    <button type="button" role="tab" @click="tab = '{{ $n }}'"
                            :class="tab === '{{ $n }}' ? 'bg-green/15 text-green' : 'text-text-mid hover:text-text'"
                            class="px-2.5 py-1 text-nano font-semibold uppercase tracking-widest">{{ $n }} legs</button>
                @endforeach
                @if (count($poolGames) > 0)
                    <button type="button" role="tab" @click="tab = 'all'"
                            :class="tab === 'all' ? 'bg-green/15 text-green' : 'text-text-mid hover:text-text'"
                            class="px-2.5 py-1 text-nano font-semibold uppercase tracking-widest border-l border-border-soft">All games ({{ count($poolGames) }})</button>
                @endif
                <button type="button" role="tab" @click="tab = 'mine'"
                        :class="tab === 'mine' ? 'bg-green/15 text-green' : 'text-text-mid hover:text-text'"
                        class="px-2.5 py-1 text-nano font-semibold uppercase tracking-widest border-l border-border-soft">My slip ({{ $slipCount }})</button>
            </div>
        </div>

        @foreach ($gameParlays as $n => $gp)
            <div x-show="tab === '{{ $n }}'" @if ($n !== $firstTab) x-cloak @endif class="mt-3">
                <ol class="space-y-1.5">
                    @foreach ($gp['games'] as $g)
                        @php $b = $g['best']; $a = $g['alt']; @endphp
                        <li class="rounded-r7 bg-slate-mid/40 px-2.5 py-2">
                            <div class="flex items-center justify-between gap-2">
                                <button type="button" @if ($canAnalyze) wire:click=\"analyze({{ (int) $b['_flatIndex'] }})\" @endif class="min-w-0 text-left">
                                    <div class="font-mono text-mono-xs text-text-dim">{{ $b['_matchup'] }}@if ($g['started'] ?? false) <span class="ml-1 font-sans text-nano font-bold uppercase tracking-widest text-amber">Started</span>@endif</div>
                                    <div class="text-card text-text font-semibold truncate">{{ $b['name'] ?? '' }}
                                        <span class="text-nano font-normal uppercase tracking-widest text-text-dim">{{ $b['team'] ?? '' }} · {{ $b['position'] ?? '' }}</span>
                                    </div>
                                </button>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="text-nano font-semibold uppercase tracking-widest {{ ($b['insight']['risk'] ?? '') === 'SAFE' ? 'text-green' : 'text-amber' }}">{{ $b['insight']['risk'] ?? '' }}</span>
                                    <span class="font-mono text-mono-lg tabular-nums text-text">{{ (int) round($b['insight']['prob'] * 100) }}%</span>
                                </div>
                            </div>
                            @if ($a)
                                <button type="button" @if ($canAnalyze) wire:click=\"analyze({{ (int) $a['_flatIndex'] }})\" @endif
                                        class="mt-1 text-nano text-text-dim hover:text-text-mid text-left">
                                    Swap: {{ $a['name'] ?? '' }} <span class="font-mono">{{ (int) round($a['insight']['prob'] * 100) }}%</span>
                                </button>
                            @endif
                        </li>
                    @endforeach
                </ol>
                <div class="mt-2.5 flex items-baseline justify-between gap-2 flex-wrap">
                    <div class="text-meta text-text-strong">
                        All {{ $n }} hit
                        <span class="font-mono text-mono-lg text-green tabular-nums">{{ number_format($gp['prob'] * 100, 1) }}%</span>
                    </div>
                    <div class="font-mono text-mono-xs text-text-dim">
                        Fair <span class="text-text">{{ $gp['fair'] }}</span> · take it if your book pays more
                    </div>
                </div>
            </div>
        @endforeach

        @if (count($poolGames) > 0)
            <div x-show="tab === 'all'" x-cloak class="mt-3">
                <div class="text-nano text-text-dim mb-2">Best leg in every game, strongest first. Star any to build your own slip.</div>
                <ol class="space-y-1.5">
                    @foreach ($poolGames as $rank => $g)
                        @php $b = $g['best']; $a = $g['alt']; @endphp
                        <li class="rounded-r7 bg-slate-mid/40 px-2.5 py-2">
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="font-mono text-mono-xs text-text-dim w-5 shrink-0 tabular-nums">{{ $rank + 1 }}</span>
                                    <button type="button" @if ($canAnalyze) wire:click=\"analyze({{ (int) $b['_flatIndex'] }})\" @endif class="min-w-0 text-left">
                                        <div class="font-mono text-mono-xs text-text-dim">{{ $b['_matchup'] }}@if ($g['started'] ?? false) <span class="ml-1 font-sans text-nano font-bold uppercase tracking-widest text-amber">Started</span>@endif</div>
                                        <div class="text-card text-text font-semibold truncate">{{ $b['name'] ?? '' }}
                                            <span class="text-nano font-normal uppercase tracking-widest text-text-dim">{{ $b['team'] ?? '' }} · {{ $b['position'] ?? '' }}</span>
                                        </div>
                                    </button>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="text-nano font-semibold uppercase tracking-widest {{ ($b['insight']['risk'] ?? '') === 'SAFE' ? 'text-green' : 'text-amber' }}">{{ $b['insight']['risk'] ?? '' }}</span>
                                    <span class="font-mono text-mono-lg tabular-nums text-text">{{ (int) round($b['insight']['prob'] * 100) }}%</span>
                                    @php $starred = isset($watchedSet[$sport.'|'.($b['name'] ?? '')]); @endphp
                                    <button type="button" wire:click="toggleWatch({{ (int) $b['_gameIndex'] }}, {{ (int) $b['_playerIndex'] }})"
                                            class="px-1 text-meta {{ $starred ? 'text-amber' : 'text-text-dim hover:text-amber' }}"
                                            aria-label="{{ $starred ? 'Remove' : 'Add' }} {{ $b['name'] ?? '' }} {{ $starred ? 'from' : 'to' }} slip">{{ $starred ? '★' : '☆' }}</button>
                                </div>
                            </div>
                            @if ($a)
                                @php $altStarred = isset($watchedSet[$sport.'|'.($a['name'] ?? '')]); @endphp
                                <div class="mt-1 pl-7 flex items-center gap-2 text-nano text-text-dim">
                                    <button type="button" @if ($canAnalyze) wire:click=\"analyze({{ (int) $a['_flatIndex'] }})\" @endif class="hover:text-text-mid text-left">
                                        Swap: {{ $a['name'] ?? '' }} <span class="font-mono">{{ (int) round($a['insight']['prob'] * 100) }}%</span>
                                    </button>
                                    <button type="button" wire:click="toggleWatch({{ (int) $a['_gameIndex'] }}, {{ (int) $a['_playerIndex'] }})"
                                            class="{{ $altStarred ? 'text-amber' : 'hover:text-amber' }}"
                                            aria-label="{{ $altStarred ? 'Remove' : 'Add' }} {{ $a['name'] ?? '' }} {{ $altStarred ? 'from' : 'to' }} slip">{{ $altStarred ? '★' : '☆' }}</button>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </div>
        @endif

        <div x-show="tab === 'mine'" @if ($firstTab !== 'mine') x-cloak @endif class="mt-3">
            @if ($slipCount === 0)
                <div class="text-meta text-text-mid">
                    Tap the star on any pick to add it here. Take one player per game and your combined chance shows up live.
                </div>
            @else
                <ol class="space-y-1.5">
                    @foreach ($mySlip['legs'] as $leg)
                        <li class="flex items-center justify-between gap-2 rounded-r7 bg-slate-mid/40 px-2.5 py-2">
                            <button type="button" @if ($canAnalyze) wire:click=\"analyze({{ (int) $leg['_flatIndex'] }})\" @endif class="min-w-0 text-left">
                                <div class="font-mono text-mono-xs text-text-dim">{{ $leg['_matchup'] }}</div>
                                <div class="text-card text-text font-semibold truncate">{{ $leg['name'] ?? '' }}
                                    @if (($leg['insight']['leg'] ?? null) === 'BEST')
                                        <span class="text-nano font-bold uppercase tracking-widest text-green">Best leg</span>
                                    @endif
                                </div>
                            </button>
                            <div class="flex items-center gap-2 shrink-0">
                                <span class="font-mono text-mono-lg tabular-nums text-text">{{ (int) round($leg['insight']['prob'] * 100) }}%</span>
                                <button type="button" wire:click="toggleWatch({{ (int) $leg['_gameIndex'] }}, {{ (int) $leg['_playerIndex'] }})"
                                        class="text-text-dim hover:text-red text-meta px-1" aria-label="Remove {{ $leg['name'] ?? '' }} from slip">&times;</button>
                            </div>
                        </li>
                    @endforeach
                </ol>
                @if ($mySlip['same_game'])
                    <div class="mt-2 text-nano text-amber">
                        Two legs share a game. Their outcomes are linked, so the real chance and your book's price will differ from this estimate.
                    </div>
                @endif
                <div class="mt-2.5 flex items-baseline justify-between gap-2 flex-wrap">
                    <div class="text-meta text-text-strong">
                        All {{ $slipCount }} hit
                        <span class="font-mono text-mono-lg text-green tabular-nums">{{ number_format($mySlip['prob'] * 100, $mySlip['prob'] >= 0.1 ? 0 : 1) }}%</span>
                    </div>
                    <div class="font-mono text-mono-xs text-text-dim">
                        Fair <span class="text-text">{{ $mySlip['fair'] }}</span> · take it if your book pays more
                    </div>
                </div>
            @endif
        </div>
    </div>
@endif

