<div class="space-y-6 md:space-y-8 px-4 md:px-0">

    {{-- ====================================================
         Header
         ==================================================== --}}
    <header class="flex flex-col gap-2">
        <div class="font-mono text-[10px] text-text-dim tracking-[0.18em] uppercase">
            Three legs. Four strategies. One ticket.
        </div>
        <h1 class="text-2xl md:text-3xl font-semibold tracking-[-0.015em] text-text">
            Parlay Builder
        </h1>
        <p class="text-text-mid text-sm max-w-xl">
            Pulls directly from today's slate, the same picks you see on /today, assembled into a 3-leg ticket.
        </p>
    </header>

    {{-- ====================================================
         Sport picker, 3 chips
         ==================================================== --}}
    <div class="flex gap-2" role="tablist" aria-label="Sport">
        @foreach (['MLB', 'NFL', 'NHL'] as $s)
            @php $active = $sport === $s; @endphp
            {{-- Rendered as a link with wire:click overlay — Livewire intercepts
                 the click for a fast partial update when JS is booted, and the
                 href is the no-JS fallback (query-string sport-switch). --}}
            <a href="{{ route('parlay.builder', ['sport' => $s, 'mode' => $mode]) }}"
                    wire:click.prevent="setSport('{{ $s }}')"
                    role="tab"
                    aria-selected="{{ $active ? 'true' : 'false' }}"
                    @class([
                        'px-4 py-2 rounded-r7 text-sm font-medium font-mono tracking-widest uppercase transition-colors border no-underline',
                        'border-green/60 bg-green/[0.08] text-green shadow-[0_0_20px_-8px_rgba(0,255,135,0.5)]' => $active,
                        'border-border-soft bg-slate/40 text-text-mid hover:text-text hover:border-text-dim/50' => ! $active,
                    ])>
                {{ $s }}
            </a>
        @endforeach
    </div>

    {{-- ====================================================
         Strategy picker, 4 chips
         ==================================================== --}}
    <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
        @foreach ($this->strategies as $key => $meta)
            @php $active = $mode === $key; @endphp
            <a href="{{ route('parlay.builder', ['sport' => $sport, 'mode' => $key]) }}"
                    wire:click.prevent="setMode('{{ $key }}')"
                    @class([
                        'text-left px-4 py-3 rounded-r7 border transition-colors no-underline block',
                        'border-green/60 bg-gradient-to-br from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87]' => $active,
                        'border-border-soft bg-slate/40 hover:border-text-dim/50 hover:bg-slate/60' => ! $active,
                    ])>
                <div @class([
                    'text-sm font-semibold',
                    'text-green' => $active,
                    'text-text' => ! $active,
                ])>{{ $meta['title'] }}</div>
                <div class="mt-1 text-[11.5px] text-text-mid leading-snug">
                    {{ $meta['blurb'] }}
                </div>
            </a>
        @endforeach
    </div>

    {{-- ====================================================
         Parlay body
         ==================================================== --}}
    @php $parlay = $this->parlay; @endphp

    @if ($parlay === null)
        {{-- Empty state --}}
        <div class="rounded-r7 border border-border-soft bg-slate/30 p-8 md:p-10 text-center space-y-3"
             data-testid="parlay-empty-state">
            <div class="mx-auto w-10 h-10 grid place-items-center rounded-full bg-slate border border-border-soft">
                <svg viewBox="0 0 24 24" fill="none" class="w-5 h-5 text-text-mid" aria-hidden="true">
                    <path d="M4 18L12 6l8 12H4z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
                    <path d="M12 11v4M12 17v.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                </svg>
            </div>
            <div class="text-text font-medium">Not enough qualifying picks on today's slate</div>
            <div class="text-text-mid text-sm">
                Try another strategy, or check back once lineups post.
            </div>
        </div>
    @else
        <div class="grid grid-cols-1 lg:grid-cols-[1fr_320px] gap-4 lg:gap-6">

            {{-- LEGS COLUMN --}}
            <div class="space-y-2">
                @foreach ($parlay['legs'] as $i => $leg)
                    <div class="flex items-center gap-3 md:gap-4 px-3 md:px-4 py-3 rounded-r7 border border-border-soft bg-slate/40">

                        {{-- Rank index --}}
                        <div class="w-6 h-6 shrink-0 grid place-items-center rounded-full font-mono text-[11px] font-semibold text-text-mid bg-slate border border-border-soft">
                            {{ $i + 1 }}
                        </div>

                        {{-- Headshot --}}
                        @if (! empty($leg['headshot']))
                            <img src="{{ $leg['headshot'] }}"
                                 alt=""
                                 width="40" height="40"
                                 class="w-10 h-10 shrink-0 rounded-full object-cover border border-border-soft bg-slate"
                                 loading="lazy"
                                 aria-hidden="true">
                        @else
                            <div class="w-10 h-10 shrink-0 rounded-full bg-slate border border-border-soft grid place-items-center text-text-dim font-mono text-xs" aria-hidden="true">
                                {{ strtoupper(mb_substr($leg['name'] ?? '?', 0, 1)) }}
                            </div>
                        @endif

                        {{-- Name + team + prop --}}
                        <div class="min-w-0 flex-1">
                            <div class="text-text text-[14.5px] font-medium truncate">
                                {{ $leg['name'] }}
                            </div>
                            <div class="font-mono text-[11px] text-text-dim tracking-wider uppercase">
                                {{ $leg['team'] }} · {{ $leg['prop'] }}
                            </div>
                        </div>

                        {{-- Fair odds --}}
                        <div class="shrink-0 text-right">
                            <div class="font-mono text-[13px] text-green font-semibold">
                                {{ $leg['american_odds'] }}
                            </div>
                            <div class="font-mono text-[10px] text-text-dim tracking-wider uppercase">
                                Fair · {{ number_format($leg['model_prob'] * 100, 1) }}%
                            </div>
                        </div>
                    </div>
                @endforeach

                {{-- CTA --}}
                <div class="pt-2">
                    <button type="button"
                            disabled
                            title="Coming next release"
                            class="w-full md:w-auto px-5 py-2.5 rounded-r7 border border-border-soft bg-slate/40 text-text-dim text-sm font-medium cursor-not-allowed opacity-60">
                        Log all 3 to flags
                    </button>
                </div>
            </div>

            {{-- SUMMARY RAIL --}}
            <aside class="rounded-r7 border border-border-soft bg-slate/40 p-4 md:p-5 space-y-4 h-fit"
                   aria-label="Parlay summary">
                <div>
                    <div class="font-mono text-[10px] text-text-dim tracking-[0.18em] uppercase">
                        Parlay summary
                    </div>
                    <div class="mt-1 text-text text-sm">
                        {{ $this->strategies[$mode]['title'] ?? '-' }} · {{ $sport }}
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div class="rounded-r7 bg-navy/60 border border-border-soft px-3 py-2">
                        <div class="font-mono text-[9.5px] text-text-dim uppercase tracking-wider">Decimal</div>
                        <div class="font-mono text-[18px] text-text font-semibold mt-0.5">
                            {{ number_format($parlay['combined_decimal'], 2) }}
                        </div>
                    </div>
                    <div class="rounded-r7 bg-navy/60 border border-border-soft px-3 py-2">
                        <div class="font-mono text-[9.5px] text-text-dim uppercase tracking-wider">American</div>
                        <div class="font-mono text-[18px] text-green font-semibold mt-0.5">
                            {{ $parlay['combined_american'] }}
                        </div>
                    </div>
                    <div class="rounded-r7 bg-navy/60 border border-border-soft px-3 py-2">
                        <div class="font-mono text-[9.5px] text-text-dim uppercase tracking-wider">Model prob</div>
                        <div class="font-mono text-[18px] text-text font-semibold mt-0.5">
                            {{ number_format($parlay['model_prob'] * 100, 2) }}%
                        </div>
                    </div>
                    <div class="rounded-r7 bg-navy/60 border border-border-soft px-3 py-2">
                        <div class="font-mono text-[9.5px] text-text-dim uppercase tracking-wider">Edge</div>
                        @php $edge = (float) $parlay['edge_pct']; @endphp
                        <div @class([
                            'font-mono text-[18px] font-semibold mt-0.5',
                            'text-green' => $edge > 0,
                            'text-text' => $edge === 0.0,
                            'text-red-400' => $edge < 0,
                        ])>
                            {{ $edge > 0 ? '+' : '' }}{{ number_format($edge, 1) }}%
                        </div>
                    </div>
                </div>

                {{-- Correlation transparency: show the bonus and the detected
                     stack pattern so the user understands why edge > 0 on a
                     stack and why it's zero on cross-game designs. --}}
                @php
                    $corrBonus   = (float) ($parlay['correlation_bonus_applied'] ?? 0.0);
                    $stackLabel  = (string) ($parlay['stack_pattern'] ?? 'Independent legs');
                @endphp
                <div class="text-[11.5px] text-text-dim font-mono tracking-wide"
                     data-testid="parlay-correlation-note">
                    @if ($corrBonus > 0)
                        +{{ number_format($corrBonus * 100, 0) }}% correlation bonus · {{ $stackLabel }}
                    @else
                        Legs independent · no correlation discount
                    @endif
                </div>

                <p class="text-[11.5px] text-text-dim leading-snug">
                    Combined odds from the product of each leg's fair price. Model prob adjusts
                    for same-team correlation, cross-game parlays stay independent, same-team
                    stacks get a book-style discount so edge % reflects real EV.
                </p>
            </aside>
        </div>
    @endif
</div>
