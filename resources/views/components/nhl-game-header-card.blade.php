@props([
    'game' => [],
])

@php
    $home = (string) ($game['home_team'] ?? '');
    $away = (string) ($game['away_team'] ?? '');
    $time = (string) ($game['game_time'] ?? '');
    $venue = (string) ($game['venue'] ?? '');
    $homeImp = $game['vegas_home_implied'] ?? null;
    $awayImp = $game['vegas_away_implied'] ?? null;
    $total   = $game['vegas_total'] ?? null;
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

    @if(is_numeric($total) || is_numeric($homeImp) || is_numeric($awayImp))
        <div class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 font-mono text-nano uppercase tracking-widest text-text-dim">
            @if(is_numeric($total))
                <span>Total <span class="text-text-mid">{{ number_format((float) $total, 1) }}</span></span>
            @endif
            @if(is_numeric($awayImp))
                <span>{{ $away }} <span class="text-text-mid">{{ number_format((float) $awayImp, 1) }}</span></span>
            @endif
            @if(is_numeric($homeImp))
                <span>{{ $home }} <span class="text-text-mid">{{ number_format((float) $homeImp, 1) }}</span></span>
            @endif
            @if($venue !== '')
                <span class="opacity-70">· {{ $venue }}</span>
            @endif
        </div>
    @endif
</div>
