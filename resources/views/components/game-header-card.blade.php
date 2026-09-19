@props([
    'game' => [], // slate game row (see TodaySlateService docblock)
])

@php
    use App\Support\MlbAssets;

    $home  = (string) ($game['home_team'] ?? '');
    $away  = (string) ($game['away_team'] ?? '');
    $venue = $game['venue'] ?? null;
    $time  = $game['game_time'] ?? null;

    $starterHome     = $game['starter_home']      ?? null;
    $starterHomeHand = $game['starter_home_hand'] ?? null;
    $starterAway     = $game['starter_away']      ?? null;
    $starterAwayHand = $game['starter_away_hand'] ?? null;

    $homeLogo = MlbAssets::teamLogo($home);
    $awayLogo = MlbAssets::teamLogo($away);

    // Format 24h "HH:MM" to friendly "6:40 PM ET". Any other shape passes
    // through untouched.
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
@endphp

<header class="px-4 pt-4 pb-3 border-b border-border bg-slate/40">
    {{-- Matchup line: away logo AWAY @ home logo HOME --}}
    <div class="flex items-center gap-2.5">
        @if($awayLogo)
            <img src="{{ $awayLogo }}" alt="{{ $away }} logo" width="24" height="24"
                 loading="lazy" class="w-6 h-6 shrink-0" />
        @endif
        <span class="text-card-lg text-text font-semibold tracking-tight">{{ $away }}</span>
        <span class="text-meta text-text-dim">@</span>
        @if($homeLogo)
            <img src="{{ $homeLogo }}" alt="{{ $home }} logo" width="24" height="24"
                 loading="lazy" class="w-6 h-6 shrink-0" />
        @endif
        <span class="text-card-lg text-text-strong font-semibold tracking-tight">{{ $home }}</span>
    </div>

    {{-- Venue · time --}}
    @if($venue || $timeLabel)
        <div class="mt-1 text-meta text-text-mid">
            @if($venue){{ $venue }}@endif
            @if($venue && $timeLabel) · @endif
            @if($timeLabel){{ $timeLabel }}@endif
        </div>
    @endif

    {{-- Starters line --}}
    @if($starterAway || $starterHome)
        <div class="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-mono-sm font-mono text-text-mid">
            <span>{{ $starterAway ?? '—' }}</span>
            @if($starterAwayHand)
                <span class="inline-flex items-center px-1.5 rounded-r7 border border-border-soft text-nano font-semibold
                    {{ $starterAwayHand === 'L' ? 'text-red border-red/30 bg-red/10' : 'text-text-mid border-border-soft bg-slate-mid/60' }}">
                    {{ $starterAwayHand }}
                </span>
            @endif
            <span class="text-text-dim">vs</span>
            <span>{{ $starterHome ?? '—' }}</span>
            @if($starterHomeHand)
                <span class="inline-flex items-center px-1.5 rounded-r7 border border-border-soft text-nano font-semibold
                    {{ $starterHomeHand === 'L' ? 'text-red border-red/30 bg-red/10' : 'text-text-mid border-border-soft bg-slate-mid/60' }}">
                    {{ $starterHomeHand }}
                </span>
            @endif
        </div>
    @else
        <div class="mt-1.5 text-mono-sm font-mono text-text-dim">Starters TBA</div>
    @endif
</header>
