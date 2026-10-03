@props([
    'game' => [],
])

@php
    $home = (string) ($game['home_team'] ?? '');
    $away = (string) ($game['away_team'] ?? '');
    $time = (string) ($game['game_time'] ?? '');
    $venue = (string) ($game['venue'] ?? '');
    $total   = $game['vegas_total'] ?? null;
    $spread  = $game['vegas_spread'] ?? null;
    $pace    = $game['implied_pace'] ?? null;
    $playerCount = count($game['players'] ?? []);
@endphp

<div class="px-4 pt-4 pb-3 border-b border-border-soft">
    <div class="flex items-center justify-between gap-3">
        <div class="min-w-0 flex items-baseline gap-2 font-mono">
            <span class="text-mono-lg text-text">{{ $away }}</span>
            <span class="text-nano uppercase text-text-dim tracking-widest">at</span>
            <span class="text-mono-lg text-text">{{ $home }}</span>
        </div>
        <div class="text-right shrink-0">
            @if($time !== '')
                <div class="font-mono text-mono-sm text-text-mid">{{ $time }} ET</div>
            @endif
            @if($playerCount > 0)
                <div class="text-nano uppercase tracking-widest text-text-dim mt-0.5">
                    {{ $playerCount }} {{ \Illuminate\Support\Str::plural('player', $playerCount) }}
                </div>
            @endif
        </div>
    </div>

    @if(is_numeric($total) || is_numeric($spread) || is_numeric($pace))
        <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 font-mono text-nano uppercase tracking-widest text-text-dim">
            @if(is_numeric($total))
                <span>Total <span class="text-text-mid">{{ number_format((float) $total, 1) }}</span></span>
            @endif
            @if(is_numeric($spread))
                <span>Spread <span class="text-text-mid">{{ number_format((float) $spread, 1) }}</span></span>
            @endif
            @if(is_numeric($pace))
                <span>Pace <span class="text-text-mid">{{ number_format((float) $pace, 1) }}</span></span>
            @endif
            @if($venue !== '')
                <span class="opacity-70">· {{ $venue }}</span>
            @endif
        </div>
    @endif
</div>
