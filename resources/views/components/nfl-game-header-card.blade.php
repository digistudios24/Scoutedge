@props([
    'game' => [], // slate game row (see NflTodaySlateService::slateFor())
])

@php
    use App\Support\NflAssets;

    $home  = (string) ($game['home_team'] ?? '');
    $away  = (string) ($game['away_team'] ?? '');
    $venue = $game['venue'] ?? null;
    $time  = $game['game_time'] ?? null;

    $weather = $game['weather_summary'] ?? null;
    $script  = $game['game_script_hint'] ?? null;

    $homeLogo = NflAssets::teamLogo($home);
    $awayLogo = NflAssets::teamLogo($away);

    // Format 24h "HH:MM" to friendly "8:15 PM ET". Anything else passes through.
    $timeLabel = null;
    if (is_string($time) && preg_match('/^(\d{1,2}):(\d{2})/', $time, $m)) {
        $h  = (int) $m[1];
        $mm = $m[2];
        $suf = $h >= 12 ? 'PM' : 'AM';
        $h12 = $h % 12 === 0 ? 12 : $h % 12;
        $timeLabel = "{$h12}:{$mm} {$suf} ET";
    } elseif (is_string($time) && $time !== '') {
        $timeLabel = $time;
    }

    // Game-script pill styling — only render for non-neutral hints.
    $scriptShow = is_string($script) && strtoupper($script) !== 'NEUTRAL' && trim($script) !== '';
@endphp

<header class="px-4 pt-4 pb-3 border-b border-border bg-slate/40">
    {{-- Matchup line: away logo AWAY @ home logo HOME --}}
    <div class="flex items-center gap-2.5">
        @if($awayLogo)
            <img src="{{ $awayLogo }}" alt="{{ $away }} logo" width="24" height="24"
                 loading="lazy" class="w-6 h-6 shrink-0" />
        @endif
        <span class="text-card-lg text-text font-semibold tracking-tight font-mono">{{ $away }}</span>
        <span class="text-meta text-text-dim">@</span>
        @if($homeLogo)
            <img src="{{ $homeLogo }}" alt="{{ $home }} logo" width="24" height="24"
                 loading="lazy" class="w-6 h-6 shrink-0" />
        @endif
        <span class="text-card-lg text-text-strong font-semibold tracking-tight font-mono">{{ $home }}</span>
    </div>

    {{-- Venue · time --}}
    @if($venue || $timeLabel)
        <div class="mt-1 text-meta text-text-mid">
            @if($venue){{ $venue }}@endif
            @if($venue && $timeLabel) · @endif
            @if($timeLabel){{ $timeLabel }}@endif
        </div>
    @endif

    {{-- Weather — a dome / null skips the line entirely. --}}
    @if(is_string($weather) && trim($weather) !== '')
        <div class="mt-1 text-mono-sm font-mono text-text-mid">
            {{ $weather }}
        </div>
    @endif

    {{-- Game-script hint (only when non-neutral). --}}
    @if($scriptShow)
        <div class="mt-1.5">
            <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                text-nano uppercase tracking-widest font-semibold
                bg-slate-mid/70 text-text-mid border-border-soft">
                Game script: {{ $script }}
            </span>
        </div>
    @endif
</header>
