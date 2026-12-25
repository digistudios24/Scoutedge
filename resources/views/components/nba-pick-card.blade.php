@props([
    'item'        => [],   // NbaTodaySlateService player row + nbaScore
    'game'        => [],   // enclosing NBA game context
    'itemIndex'   => 0,
    'sport'       => 'NBA',
    'watchedKeys' => [],
    'gameIndex'   => null,
    'playerIndex' => null,
])

@php
    $name     = (string) ($item['name'] ?? 'Unknown');
    $team     = (string) ($item['team'] ?? '');
    $position = $item['position'] ?? null;
    $nbaId    = $item['nba_id'] ?? null;
    $isHome   = (bool) ($item['is_home'] ?? false);
    // Headshot, slate pre-fills from a.espncdn.com. Fall back
    // defensively if the field is missing (older cached rows).
    $headshot = (string) ($item['headshot'] ?? '');
    if ($headshot === '' && is_numeric($nbaId)) {
        $headshot = 'https://a.espncdn.com/i/headshots/nba/players/full/'.(int) $nbaId.'.png';
    }
    $initial = strtoupper(mb_substr($name, 0, 1));

    $opponent = $item['opponent'] ?? ($isHome ? ($game['away_team'] ?? null) : ($game['home_team'] ?? null));

    $ns       = is_array($item['nbaScore'] ?? null) ? $item['nbaScore'] : [];
    $score    = $ns['score']                  ?? null;
    $tier     = $ns['tier']                   ?? null;
    $medal    = $ns['medal']                  ?? null;
    $fbProb   = $ns['firstBasketProbPercent'] ?? null;
    $twentyProb = $ns['twentyPointProb']      ?? null;
    $isStarter = (bool) ($ns['startingLineup'] ?? ($item['is_starter'] ?? false));

    $usage    = $item['usage_rate']       ?? null;
    $fga      = $item['fga_per_game']     ?? null;
    $mpg      = $item['minutes_per_game'] ?? null;
    $ppg      = $item['ppg']              ?? null;

    $tierRing = match($tier) {
        'elite'  => 'ring-2 ring-green/50',
        'target' => 'ring-2 ring-amber/40',
        'avoid'  => 'ring-2 ring-red/40',
        default  => 'ring-1 ring-border-soft',
    };
    $scoreTone = match(true) {
        $tier === 'elite',  is_numeric($score) && $score >= 60 => 'text-green',
        $tier === 'target', is_numeric($score) && $score >= 48 => 'text-amber',
        $tier === 'avoid',  is_numeric($score) && $score < 36  => 'text-red',
        default => 'text-text',
    };

    $rank = $item['_rank'] ?? null;

    // CHEAT CODE for NBA, elite tier + confirmed starter + usage ≥ 30.
    // Mirrors the NHL cheat-code shape so the podium rail reads
    // uniformly across sports.
    $cheatCode = null;
    if ($tier === 'elite' && $isStarter) {
        $cheatCode = 1;
        if (is_numeric($usage) && (float) $usage >= 30.0) {
            $cheatCode = 2;
        }
    }
@endphp

<article
    class="relative rounded-r14 bg-slate/60 border border-border-soft {{ $tierRing }}
           p-4 transition-colors focus-within:border-green/40 hover:border-border/80"
    aria-label="{{ $name }} first-basket pick"
>
    <div class="flex items-start gap-3">

        @if(is_numeric($rank))
            <div class="shrink-0 w-10 text-center pt-1" aria-hidden="true">
                <div class="font-mono text-[26px] leading-none font-semibold
                            {{ $rank <= 3 ? 'text-green' : 'text-text-mid' }}
                            tabular-nums">{{ (int) $rank }}</div>
            </div>
        @endif

        <div class="shrink-0">
            @if($headshot !== '')
                <img
                    src="{{ $headshot }}"
                    alt="{{ $name }}"
                    width="56" height="56"
                    loading="lazy"
                    onerror="this.outerHTML='<div class=\'w-14 h-14 rounded-full bg-slate-mid flex items-center justify-center border border-border-soft\'><span class=\'font-mono text-mono-lg text-text-mid\'>{{ $initial }}</span></div>'"
                    class="w-14 h-14 rounded-full bg-slate-mid object-cover border border-border-soft"
                />
            @else
                <div class="w-14 h-14 rounded-full bg-slate-mid flex items-center justify-center
                            border border-border-soft">
                    <span class="font-mono text-mono-lg text-text-mid">{{ $initial }}</span>
                </div>
            @endif
        </div>

        <div class="min-w-0 flex-1">
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <div class="text-card text-text font-semibold tracking-tight truncate">
                        {{ $name }}
                    </div>
                    <div class="mt-0.5 flex flex-wrap items-center gap-1.5">
                        <span class="text-eyebrow uppercase text-text-mid tracking-widest">
                            <span class="font-mono">{{ $team }}</span>@if($position) · {{ $position }}@endif
                        </span>

                        @if($isStarter)
                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                         text-nano font-semibold uppercase tracking-widest
                                         bg-green/15 text-green border border-green/30"
                                  title="{{ match ($item['lineup'] ?? null) {
                                      'Confirmed' => 'Confirmed in the NBA.com starting lineup',
                                      'Expected'  => 'Expected starter on NBA.com (not yet confirmed)',
                                      default     => 'Projected starter: top 5 by minutes per game among players not ruled out',
                                  } }}">
                                {{ ($item['lineup'] ?? null) === 'Confirmed' ? 'Confirmed starter' : 'Starter' }}
                            </span>
                        @endif

                        @if(($item['injury']['status'] ?? null) === 'Day-To-Day')
                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                         text-nano font-semibold uppercase tracking-widest
                                         bg-amber/15 text-amber border border-amber/40"
                                  title="Listed day-to-day on the injury report">
                                DTD
                            </span>
                        @endif

                        @if(is_numeric($usage))
                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                         text-nano font-semibold uppercase tracking-widest
                                         bg-slate-mid/50 text-text-mid border border-border-soft"
                                  title="Usage rate, share of team possessions used">
                                USG {{ number_format((float) $usage, 1) }}%
                            </span>
                        @endif

                        @if($cheatCode !== null)
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-r7
                                         text-nano font-bold uppercase tracking-widest
                                         bg-green/20 text-green border border-green/50
                                         shadow-[0_0_12px_-6px_rgba(0,255,135,0.6)]">
                                <span aria-hidden="true">&#x25C6;</span>
                                <span>Cheat Code +{{ $cheatCode }}</span>
                            </span>
                        @endif
                    </div>
                </div>

                @if($medal)
                    <x-pick-medal :type="$medal" class="shrink-0" />
                @endif
            </div>

            {{-- vs Opponent line --}}
            @if($opponent)
                <div class="mt-2 flex items-center gap-2">
                    <span class="text-nano uppercase tracking-widest text-text-dim">
                        {{ $isHome ? 'vs' : '@' }}
                    </span>
                    <span class="text-meta text-text-strong truncate">
                        <span class="font-mono">{{ $opponent }}</span>
                    </span>
                </div>
            @endif
        </div>
    </div>

    {{-- Score + volume tiles --}}
    @php
        $tiles = [];
        if (is_numeric($score)) {
            $tiles[] = ['label' => 'Score', 'value' => (string) (int) $score, 'sub' => $tier ? strtoupper((string) $tier) : null, 'tone' => $scoreTone];
        }
        if (is_numeric($ppg)) {
            $tiles[] = ['label' => 'PPG', 'value' => number_format((float) $ppg, 1), 'sub' => 'per game', 'tone' => 'text-text'];
        }
        if (is_numeric($fga)) {
            $tiles[] = ['label' => 'FGA', 'value' => number_format((float) $fga, 1), 'sub' => 'per game', 'tone' => 'text-text'];
        }
        if (is_numeric($mpg)) {
            $tiles[] = ['label' => 'MIN', 'value' => number_format((float) $mpg, 1), 'sub' => 'per game', 'tone' => 'text-text'];
        }
    @endphp

    @if($tiles !== [])
        <div class="mt-3 grid gap-2" style="grid-template-columns: repeat({{ count($tiles) }}, minmax(0, 1fr));">
            @foreach($tiles as $tile)
                <div class="rounded-r10 border border-border-soft bg-slate-mid/40 px-2.5 py-2 text-center">
                    <div class="text-nano uppercase tracking-widest text-text-dim">{{ $tile['label'] }}</div>
                    <div class="mt-1 font-mono text-mono-lg {{ $tile['tone'] }} leading-none">
                        {{ $tile['value'] }}
                    </div>
                    @if(! empty($tile['sub']))
                        <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">
                            {{ $tile['sub'] }}
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    {{-- First-basket probability + fair odds strip --}}
    @if(is_numeric($score))
        @php
            $modelProb = \App\Support\MoneylineMath::nbaFirstBasketProbability((int) $score);
            $fairOdds  = \App\Support\MoneylineMath::probabilityToAmericanOdds($modelProb);
            $modelPct  = number_format($modelProb * 100, 1);
        @endphp
        <div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 font-mono text-mono-xs text-text-mid tracking-[0.04em] px-1"
             aria-label="First-basket probability and fair odds">
            <span>1st Basket <span class="text-text">{{ $modelPct }}%</span></span>
            <span class="text-slate-edge" aria-hidden="true">&middot;</span>
            <span>Fair <span class="text-text">{{ $fairOdds }}</span></span>
            @if(is_numeric($twentyProb))
                <span class="text-slate-edge" aria-hidden="true">&middot;</span>
                <span>20+ Pts <span class="text-text">{{ number_format((float) $twentyProb, 1) }}%</span></span>
            @endif
            <span class="text-slate-edge" aria-hidden="true">&middot;</span>
            <span class="text-text-dim">Beat this at your book</span>
        </div>
    @endif

    {{-- Historical Hit-Rate badge, see hr-pick-card for the full
         rationale. Fixed-threshold color so the eye lands on winners. --}}
    @if (! empty($item['historical_rate']))
        @php
            $hr      = $item['historical_rate'];
            $rate    = (float) $hr['rate'];
            $samples = (int) $hr['samples'];
            $hits    = (int) $hr['hits'];
            $histTone = $rate >= 0.40 ? 'text-green'
                : ($rate >= 0.25 ? 'text-amber' : 'text-text-dim');
        @endphp
        <div class="mt-2 px-1 text-nano text-text-mid tracking-wide"
             aria-label="Historical hit rate for picks like this">
            <span class="font-mono {{ $histTone }}">{{ number_format($rate * 100, 0) }}% hit</span>
            <span class="text-text-dim">&middot; {{ $hits }}/{{ $samples }} &middot; last 60d &middot; picks like this</span>
        </div>
    @endif

    {{-- The Read, two-line templated commentary. Only populated on
         the top-5 picks per sport; silently absent elsewhere. --}}
    @if (! empty($item['read']))
        <div class="mt-2 flex flex-col gap-1 text-nano text-text-mid italic px-1" aria-label="Daily read">
            <div>{{ $item['read']['volume_line'] }}</div>
            <div>{{ $item['read']['context_line'] }}</div>
        </div>
    @endif

    {{-- Action row --}}
    <div class="mt-4 flex items-center justify-between gap-2">
        <button
            type="button"
            wire:click="flagPlayer({{ \Illuminate\Support\Js::from($name) }}, {{ \Illuminate\Support\Js::from($team) }}, null, 'NBA', {{ \Illuminate\Support\Js::from($position) }}, null, null, {{ is_numeric($nbaId) ? (int) $nbaId : 'null' }})"
            class="inline-flex items-center gap-1 px-3 py-1.5 rounded-r7
                text-nano uppercase tracking-widest font-semibold
                bg-green/10 text-green border border-green/30
                hover:bg-green/20 hover:border-green/50
                transition-colors
                focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
            aria-label="Flag {{ $name }}"
        >
            <span aria-hidden="true">+</span>
            <span>Flag</span>
        </button>

        <div class="flex items-center gap-2">
            @php
                $watchKey = strtoupper((string) $sport).'|'.$name;
                $isWatched = in_array($watchKey, is_array($watchedKeys) ? $watchedKeys : [], true);
                $canToggle = $gameIndex !== null && $playerIndex !== null;
            @endphp
            <button
                type="button"
                @if($canToggle) wire:click="toggleWatch({{ (int) $gameIndex }}, {{ (int) $playerIndex }})" @else disabled @endif
                aria-label="{{ $isWatched ? 'Remove '.$name.' from watchlist' : 'Add '.$name.' to watchlist' }}"
                aria-pressed="{{ $isWatched ? 'true' : 'false' }}"
                class="inline-flex items-center justify-center w-9 h-9 rounded-r7 border transition-colors
                    focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green
                    {{ $isWatched
                        ? 'border-green/50 bg-green/10 text-green hover:bg-green/15'
                        : 'border-border-soft bg-slate/40 text-text-mid hover:text-text hover:border-text-dim/50' }}
                    {{ $canToggle ? '' : 'opacity-50 cursor-not-allowed' }}"
                title="{{ $isWatched ? 'On your watchlist today' : 'Save to today\'s watchlist' }}"
            >
                <svg viewBox="0 0 24 24" class="w-4 h-4" fill="currentColor" aria-hidden="true">
                    <path d="M12 2l3.09 6.26L22 9.27l-5 4.87L18.18 22 12 18.56 5.82 22 7 14.14l-5-4.87 6.91-1.01z"/>
                </svg>
            </button>

            <button
                type="button"
                wire:click="analyze({{ (int) $itemIndex }})"
                class="inline-flex items-center gap-1 px-3 py-1.5 rounded-r7
                    text-nano uppercase tracking-widest font-semibold
                    bg-transparent text-text-strong border border-border-soft
                    hover:border-border/80 hover:text-text
                    transition-colors
                    focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-text-mid"
                aria-label="Analysis for {{ $name }}"
            >
                <span aria-hidden="true">&#9432;</span>
                <span>Analysis</span>
            </button>
        </div>
    </div>
</article>
