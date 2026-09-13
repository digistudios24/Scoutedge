@props([
    'context' => null,   // App\Dtos\NflMatchupContext | null
])

@php
    /** @var \App\Dtos\NflMatchupContext|null $ctx */
    $ctx = $context;

    // -- Empty state ------------------------------------------------------
    // Rendered when the flag isn't NFL, opponent lookup failed, or ESPN
    // couldn't supply anything. Kept purposefully quiet — the form must
    // never look "broken" because a free feed 500'd.
    $hasContext = $ctx instanceof \App\Dtos\NflMatchupContext;

    if ($hasContext) {
        // Rank pill color: green for a soft defense (25+), amber average,
        // watch (teal) for an elite defense (1-11). Null → neutral.
        $rankColor = $ctx->rankColor();

        // Value strings pre-formatted so the view can echo directly. Any
        // null becomes "—" instead of an empty slot so the layout doesn't
        // collapse.
        $rankStr   = $ctx->opponent_def_rank_at_pos !== null
            ? (string) $ctx->opponent_def_rank_at_pos
            : '—';
        $ydsStr    = $ctx->opponent_yards_allowed_at_pos !== null
            ? number_format($ctx->opponent_yards_allowed_at_pos, 1)
            : '—';
        $lgAvgStr  = $ctx->league_avg_yards_at_pos !== null
            ? number_format($ctx->league_avg_yards_at_pos, 0)
            : null;

        $shareLabel = strtoupper((string) ($ctx->share_metric ?? ''));
        $shareArrow = $ctx->shareTrendArrow();
        $snapArrow  = $ctx->snapTrendArrow();

        // Bar heights: max of the (up to) 3 values sets the tallest bar to
        // 100% of the ~28px track, others scale proportionally. Missing
        // series → no bars, just a dim placeholder.
        $barHeights = function (?array $series): array {
            if (! is_array($series) || $series === []) {
                return [];
            }
            $max = max($series);
            if ($max <= 0) {
                return array_map(fn () => 8, $series); // flat non-zero stub
            }
            return array_map(
                fn ($v) => (int) max(6, round(($v / $max) * 28)),
                $series,
            );
        };

        $shareBars = $barHeights($ctx->share_trend_l3);
        $snapBars  = $barHeights($ctx->snap_share_l3);

        // Game-script risk chip color: 'low' is friendly (green), 'high'
        // is a warning (amber — not red; the flag isn't invalid, it's
        // just facing bad script), 'medium' neutral, null hidden.
        $riskColors = [
            'low'    => ['text' => 'text-green', 'border' => 'border-green/25', 'bg' => 'rgba(0,255,135,0.10)'],
            'medium' => ['text' => 'text-text-mid', 'border' => 'border-border-soft', 'bg' => 'rgba(255,255,255,0.03)'],
            'high'   => ['text' => 'text-amber', 'border' => 'border-amber/25', 'bg' => 'rgba(255,193,7,0.08)'],
        ];
        $risk = $ctx->game_script_risk;
        $riskStyle = $risk !== null ? ($riskColors[$risk] ?? null) : null;
    }
@endphp

@if(! $hasContext)
    {{-- Empty state — small, muted, single-line so it never dominates the
         form when the panel has nothing to show. --}}
    <div {{ $attributes->merge(['class' => 'bg-slate rounded-r12 px-4 py-3 border border-border']) }}>
        <div class="flex items-center gap-2">
            <x-eyebrow color="dim">Matchup</x-eyebrow>
            <span class="text-meta text-text-dim">No opponent data — check back closer to kickoff.</span>
        </div>
    </div>
@else
    <article
        {{ $attributes->merge(['class' => 'bg-slate rounded-r12 px-4 py-3.5 border border-border']) }}
        aria-label="Opponent matchup panel"
    >
        {{-- Header: opponent + risk chip ------------------------------- --}}
        <div class="flex items-center justify-between mb-3">
            <div class="flex items-center gap-2">
                <x-eyebrow color="dim">Matchup</x-eyebrow>
                <span class="text-meta text-text-mid">vs</span>
                <x-mono-number size="xs" color="watch">{{ $ctx->opponent_team_abbr }}</x-mono-number>
            </div>
            @if($riskStyle !== null)
                <span
                    class="inline-flex items-center px-2 py-0.5 rounded-full text-nano uppercase font-semibold border {{ $riskStyle['text'] }} {{ $riskStyle['border'] }}"
                    style="background: {{ $riskStyle['bg'] }};"
                    aria-label="Game-script risk: {{ $risk }}"
                >
                    {{ $risk }} script
                </span>
            @endif
        </div>

        {{-- Row 1: defensive rank (big) + yards allowed (secondary) --- --}}
        <div class="flex items-end gap-4 mb-3.5">
            <div class="flex flex-col">
                <div class="font-mono text-mono-2xl leading-none text-{{ $rankColor }}">
                    {{ $rankStr }}
                </div>
                <div class="text-nano uppercase text-text-dim mt-1">
                    Def rank vs pos
                </div>
            </div>

            <div class="flex flex-col">
                <div class="flex items-baseline gap-1.5">
                    <x-mono-number size="md" color="text">{{ $ydsStr }}</x-mono-number>
                    <span class="text-meta text-text-mid">yds/g allowed</span>
                </div>
                @if($lgAvgStr !== null)
                    <div class="text-nano uppercase text-text-dim mt-1">
                        vs {{ $lgAvgStr }} lg avg
                    </div>
                @endif
            </div>
        </div>

        {{-- Row 2: snap share + opportunity share, three bars each ---- --}}
        <div class="grid grid-cols-2 gap-3">
            {{-- Snap share L3 --}}
            <div class="flex flex-col">
                <div class="flex items-center gap-1.5 mb-1.5">
                    <span class="text-nano uppercase text-text-dim">Snap share · L3</span>
                    @if($snapArrow !== '')
                        <span class="text-nano text-text-mid" aria-hidden="true">{{ $snapArrow }}</span>
                    @endif
                </div>
                @if($ctx->snap_share_l3 !== null && count($snapBars) > 0)
                    <div class="flex items-end gap-1.5" style="height: 30px;">
                        @foreach($ctx->snap_share_l3 as $i => $val)
                            <div class="flex flex-col items-center gap-0.5">
                                <div
                                    class="w-3 rounded-sm bg-text/70"
                                    style="height: {{ $snapBars[$i] ?? 6 }}px;"
                                    aria-hidden="true"
                                ></div>
                                <span class="font-mono text-mono-nano text-text-dim">{{ $val }}</span>
                            </div>
                        @endforeach
                    </div>
                @else
                    <span class="text-meta text-text-dim">Not available</span>
                @endif
            </div>

            {{-- Share trend L3 (targets/carries/attempts) --}}
            <div class="flex flex-col">
                <div class="flex items-center gap-1.5 mb-1.5">
                    <span class="text-nano uppercase text-text-dim">{{ $shareLabel !== '' ? $shareLabel : 'Share' }} · L3</span>
                    @if($shareArrow !== '')
                        <span class="text-nano text-text-mid" aria-hidden="true">{{ $shareArrow }}</span>
                    @endif
                </div>
                @if($ctx->share_trend_l3 !== null && count($shareBars) > 0)
                    <div class="flex items-end gap-1.5" style="height: 30px;">
                        @foreach($ctx->share_trend_l3 as $i => $val)
                            <div class="flex flex-col items-center gap-0.5">
                                <div
                                    class="w-3 rounded-sm bg-text/70"
                                    style="height: {{ $shareBars[$i] ?? 6 }}px;"
                                    aria-hidden="true"
                                ></div>
                                <span class="font-mono text-mono-nano text-text-dim">{{ $val }}</span>
                            </div>
                        @endforeach
                    </div>
                @else
                    <span class="text-meta text-text-dim">Not available</span>
                @endif
            </div>
        </div>

        {{-- Footer: attribution ---------------------------------------- --}}
        <div class="mt-3 pt-2.5 border-t border-border-soft">
            <span class="text-nano uppercase text-text-dim">Source · ESPN public feeds</span>
        </div>
    </article>
@endif
