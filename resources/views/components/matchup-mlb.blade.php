@props([
    'context' => null,   // App\Dtos\MlbMatchupContext | null
    'updatedAt' => null, // Carbon-like or ISO string; falls back to "now"
])

@php
    // Normalise the timestamp shown in the footer. We accept a Carbon, a
    // DateTimeInterface, an ISO string, or nothing — anything unparseable
    // silently degrades to "just now" so the panel never crashes on a bad
    // prop from the caller.
    $stamp = (function () use ($updatedAt): string {
        try {
            if ($updatedAt instanceof \DateTimeInterface) {
                return $updatedAt->format('g:i A');
            }
            if (is_string($updatedAt) && $updatedAt !== '') {
                return (new \DateTime($updatedAt))->format('g:i A');
            }
        } catch (\Throwable) {
            // fall through
        }
        return (new \DateTime('now'))->format('g:i A');
    })();

    // The DTO may be null (non-MLB flag, StatsAPI failure, no game today).
    // We surface a single empty-state row in that case — every downstream
    // calc below is guarded so a partial DTO also renders cleanly.
    $ctx = $context;
    $hasCtx = $ctx !== null;

    // Handedness chip glyph — displayed next to the pitcher name.
    $handLabel = null;
    if ($hasCtx && $ctx->starter_hand !== null) {
        $handLabel = $ctx->starter_hand === 'L' ? 'LHP' : 'RHP';
    }

    // Park index color pill: green ≥ 105, dim ≈ 100, red < 95. Same three
    // colors used across the rest of ScoutEdge — never introduce a new hue
    // here.
    $parkIdx = $hasCtx ? (int) $ctx->park_hr_index : 100;
    if ($parkIdx >= 105) {
        $parkPillClasses = 'bg-green/10 text-green border-green/25';
    } elseif ($parkIdx < 95) {
        $parkPillClasses = 'bg-red/10 text-red border-red/25';
    } else {
        $parkPillClasses = 'bg-slate-mid text-text-mid border-border';
    }

    // L4 delta triangle: shown when the L4 HR/9 is meaningfully worse than
    // the pitcher's season baseline (dangerous for the pitcher = green for
    // the hitter — the flag holder is scouting the hitter).
    $showL4Delta = $hasCtx && $ctx->l4WorseThanSeason();

    // Pre-format the two HR/9 values (or a dash) so the view stays declarative.
    $fmtHr9 = fn (?float $v): string => $v === null ? '—' : number_format($v, 2, '.', '');
@endphp

<article
    {{ $attributes->merge([
        'class' => 'relative bg-slate rounded-r12 border border-border p-4',
        'aria-label' => 'MLB matchup context',
    ]) }}
>
    {{-- Header: eyebrow + opponent chip -------------------------------------- --}}
    <header class="flex items-baseline justify-between mb-3">
        <div class="flex items-center gap-2">
            <span class="text-eyebrow uppercase text-text-mid">Tonight's Matchup</span>
        </div>
        @if($hasCtx && $ctx->opponent_team_abbr !== '')
            <span
                class="inline-flex items-center px-2 py-0.5 rounded-r10 border border-border bg-slate-mid text-micro font-mono text-text-strong"
                aria-label="Opponent {{ $ctx->opponent_team_abbr }}"
            >vs {{ $ctx->opponent_team_abbr }}</span>
        @endif
    </header>

    @if(! $hasCtx)
        {{-- Empty state — service returned null. Keep it quiet; the flag
             form still functions without the panel. --}}
        <div class="py-6 text-center text-meta text-text-dim">
            Matchup data unavailable
        </div>
    @else
        {{-- Pitcher line -------------------------------------------------- --}}
        <div class="flex items-baseline justify-between gap-3 mb-3">
            <div class="min-w-0">
                <div class="text-card text-text truncate">
                    {{ $ctx->starter_name ?? 'Starter TBA' }}
                </div>
                @if($handLabel)
                    <div class="mt-0.5 text-nano tracking-widest uppercase text-text-mid">
                        {{ $handLabel }}
                    </div>
                @endif
            </div>

            {{-- HR/9 stat block: season vs L4, with delta triangle when L4 worse --}}
            <div class="text-right shrink-0">
                <div class="flex items-baseline gap-2 justify-end">
                    <div>
                        <div class="text-nano uppercase tracking-widest text-text-dim">Season HR/9</div>
                        <div class="font-mono text-mono-md text-text">{{ $fmtHr9($ctx->season_hr9) }}</div>
                    </div>
                    <div>
                        <div class="text-nano uppercase tracking-widest text-text-dim">L4</div>
                        <div class="flex items-baseline gap-1 justify-end">
                            <div class="font-mono text-mono-md text-text">{{ $fmtHr9($ctx->l4_hr9) }}</div>
                            @if($showL4Delta)
                                <span
                                    class="text-green text-meta leading-none"
                                    aria-label="Last four starts worse than season baseline"
                                >▲</span>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Pitch-mix bars --------------------------------------------------- --}}
        @if(! empty($ctx->pitch_mix))
            <div class="mb-3">
                <div class="text-nano uppercase tracking-widest text-text-dim mb-2">Pitch Mix</div>
                <div class="space-y-1.5">
                    @foreach($ctx->pitch_mix as $row)
                        @php
                            $pct = max(0.0, min(100.0, (float) ($row['usage_pct'] ?? 0)));
                            $pitch = (string) ($row['pitch'] ?? '');
                        @endphp
                        <div class="flex items-center gap-2">
                            <div class="w-16 shrink-0 text-meta text-text-strong">{{ $pitch }}</div>
                            <div class="flex-1 h-1.5 rounded-full bg-slate-mid overflow-hidden">
                                <div
                                    class="h-full bg-green/80 rounded-full"
                                    style="width: {{ number_format($pct, 1, '.', '') }}%;"
                                    aria-hidden="true"
                                ></div>
                            </div>
                            <div class="w-10 shrink-0 text-right font-mono text-mono-sm text-text-mid">
                                {{ number_format($pct, 0) }}%
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        {{-- Splits vs LHB / RHB --------------------------------------------- --}}
        @if($ctx->vs_lhb !== null || $ctx->vs_rhb !== null)
            <div class="grid grid-cols-2 gap-2 mb-3">
                @foreach([['label' => 'vs LHB', 'data' => $ctx->vs_lhb], ['label' => 'vs RHB', 'data' => $ctx->vs_rhb]] as $split)
                    <div class="rounded-r10 border border-border bg-slate-mid px-2.5 py-2">
                        <div class="text-nano uppercase tracking-widest text-text-dim">{{ $split['label'] }}</div>
                        @if(is_array($split['data']))
                            <div class="mt-1 flex flex-wrap gap-x-2 gap-y-0.5">
                                @if(!empty($split['data']['avg']))
                                    <span class="font-mono text-mono-sm text-text">{{ $split['data']['avg'] }}</span>
                                @endif
                                @if(!empty($split['data']['ops']))
                                    <span class="font-mono text-mono-sm text-text-mid">{{ $split['data']['ops'] }} OPS</span>
                                @endif
                                @if(!empty($split['data']['hr9']))
                                    <span class="font-mono text-mono-sm text-text-mid">{{ $split['data']['hr9'] }} HR/9</span>
                                @endif
                            </div>
                        @else
                            <div class="mt-1 text-meta text-text-dim">—</div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Park HR index pill ---------------------------------------------- --}}
        <div class="flex items-center justify-between">
            <div class="text-nano uppercase tracking-widest text-text-dim">Park HR Index</div>
            <span
                class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-r10 border {{ $parkPillClasses }} font-mono text-mono-sm"
                aria-label="Park HR index {{ $parkIdx }}, 100 is neutral"
            >
                {{ $parkIdx }}
                <span class="text-nano tracking-widest opacity-70">
                    @if($parkIdx > 100)
                        (+{{ $parkIdx - 100 }})
                    @elseif($parkIdx < 100)
                        ({{ $parkIdx - 100 }})
                    @else
                        (neutral)
                    @endif
                </span>
            </span>
        </div>
    @endif

    {{-- Footer ----------------------------------------------------------- --}}
    <footer class="mt-3 pt-2 border-t border-border">
        <div class="text-nano tracking-widest uppercase text-text-dim">
            Source: MLB StatsAPI · updated {{ $stamp }}
        </div>
    </footer>
</article>
