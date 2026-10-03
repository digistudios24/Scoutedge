{{--
    /watchlist — today's starred picks across every sport. Row-level
    actions are "Flag this" (jumps into FlagLog with prefills) and
    "Dismiss" (removes from the watchlist). Nightly cleanup empties
    the list at 03:00 ET so this page is a TODAY-only surface.
--}}
@php
    $groups = $this->entriesBySport;
    $totalCount = $this->entries->count();

    $sportLabel = static fn (string $s) => match (strtoupper($s)) {
        'MLB' => 'Baseball',
        'NFL' => 'Football',
        'NHL' => 'Hockey',
        'NBA' => 'Basketball',
        default => $s,
    };

    $marketLabel = static fn (string $s) => match (strtoupper($s)) {
        'MLB' => 'Anytime HR',
        'NFL' => 'Anytime TD',
        'NHL' => 'Anytime Goal',
        'NBA' => 'First Basket',
        default => 'Prop',
    };

    $tierTone = static fn (?string $tier) => match ($tier) {
        'elite'  => 'text-green',
        'target' => 'text-amber',
        'avoid'  => 'text-red',
        default  => 'text-text',
    };

    $impliedChipFor = static fn (?string $t) => match ($t) {
        'hot'  => 'bg-green/15 text-green border-green/30',
        'warm' => 'bg-amber/15 text-amber border-amber/30',
        'cool' => 'bg-slate-mid/50 text-text-dim border-border-soft',
        default => null,
    };
@endphp

<div class="pt-2 md:pt-0 pb-24 px-4 md:px-0 md:px-6">

    {{-- Header --}}
    <div class="mb-1 font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
        The Scouting Log · Watch
    </div>
    <h1 class="text-[26px] md:text-[32px] font-semibold tracking-tight text-text">
        Today's watchlist
    </h1>
    <p class="mt-1 text-meta text-text-mid max-w-xl">
        Picks you're keeping an eye on — clears at midnight.
    </p>

    @if ($totalCount === 0)
        {{-- Empty state --}}
        <section class="mt-8">
            <div class="rounded-r14 border border-border-soft bg-slate/40 px-5 py-10 text-center max-w-lg mx-auto">
                <div class="flex items-center justify-center mb-3" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" class="w-8 h-8 text-amber">
                        <path d="M12 3l10 18H2L12 3z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
                        <path d="M12 10v4M12 17v.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                    </svg>
                </div>
                <div class="text-card text-text">Nothing on your watch yet</div>
                <div class="text-meta text-text-mid mt-1">
                    Tap the <span aria-hidden="true" class="text-amber">&#9733;</span> on any pick on
                    <a href="{{ route('today') }}" wire:navigate class="text-green hover:underline">/today</a>
                    to save it here.
                </div>
            </div>
        </section>
    @else
        <section class="mt-6 space-y-8">
            @foreach ($groups as $sport => $entries)
                <div>
                    <div class="flex items-baseline justify-between gap-3 mb-3">
                        <div>
                            <div class="text-eyebrow uppercase text-text-dim tracking-widest">
                                {{ $sportLabel($sport) }}
                            </div>
                            <div class="text-card text-text mt-0.5 font-mono">
                                {{ strtoupper($sport) }} · {{ $marketLabel($sport) }}
                            </div>
                        </div>
                        <div class="font-mono text-nano uppercase text-text-dim tracking-widest">
                            {{ $entries->count() }} {{ \Illuminate\Support\Str::plural('pick', $entries->count()) }}
                        </div>
                    </div>

                    <div class="space-y-3">
                        @foreach ($entries as $entry)
                            @php
                                $payload = is_array($entry->payload) ? $entry->payload : [];
                                $score   = is_numeric($payload['score'] ?? null) ? (int) $payload['score'] : null;
                                $tier    = isset($payload['tier']) ? (string) $payload['tier'] : null;
                                $teamImp = is_numeric($payload['team_implied'] ?? null) ? (float) $payload['team_implied'] : null;
                                $impTier = isset($payload['team_implied_tier']) ? (string) $payload['team_implied_tier'] : null;
                                $impChip = $impliedChipFor($impTier);
                                $headshot = isset($payload['headshot']) ? (string) $payload['headshot'] : '';
                                $initial = strtoupper(mb_substr((string) $entry->player_name, 0, 1));

                                // Fair-odds from score when we have it, matching the
                                // pick-card's strip. Keeps the watchlist feeling
                                // continuous with the slate.
                                $fairOdds = null;
                                $modelPct = null;
                                if ($score !== null) {
                                    try {
                                        $prob = match (strtoupper((string) $entry->sport)) {
                                            'MLB' => \App\Support\MoneylineMath::mlbHrProbability($score),
                                            'NFL' => \App\Support\MoneylineMath::nflTdProbability($score),
                                            'NHL' => \App\Support\MoneylineMath::nhlGoalProbability($score),
                                            'NBA' => \App\Support\MoneylineMath::nbaFirstBasketProbability($score),
                                            default => null,
                                        };
                                        if ($prob !== null) {
                                            $fairOdds = \App\Support\MoneylineMath::probabilityToAmericanOdds($prob);
                                            $modelPct = number_format($prob * 100, 1);
                                        }
                                    } catch (\Throwable) {
                                        // Snapshot math is best-effort — never
                                        // crash the watchlist page over it.
                                    }
                                }
                            @endphp

                            <article wire:key="watch-entry-{{ $entry->id }}"
                                     class="rounded-r14 border border-border-soft bg-slate/60 p-4"
                                     aria-label="{{ $entry->player_name }} on watchlist">
                                <div class="flex items-start gap-3">

                                    {{-- Headshot or initial fallback --}}
                                    <div class="shrink-0">
                                        @if($headshot !== '')
                                            <img
                                                src="{{ $headshot }}"
                                                alt="{{ $entry->player_name }}"
                                                width="48" height="48"
                                                loading="lazy"
                                                onerror="this.outerHTML='<div class=\'w-12 h-12 rounded-full bg-slate-mid flex items-center justify-center border border-border-soft\'><span class=\'font-mono text-mono-md text-text-mid\'>{{ $initial }}</span></div>'"
                                                class="w-12 h-12 rounded-full bg-slate-mid object-cover border border-border-soft"
                                            />
                                        @else
                                            <div class="w-12 h-12 rounded-full bg-slate-mid flex items-center justify-center border border-border-soft">
                                                <span class="font-mono text-mono-md text-text-mid">{{ $initial }}</span>
                                            </div>
                                        @endif
                                    </div>

                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-start justify-between gap-2">
                                            <div class="min-w-0">
                                                <div class="text-card text-text font-semibold tracking-tight truncate">
                                                    {{ $entry->player_name }}
                                                </div>
                                                <div class="mt-0.5 flex flex-wrap items-center gap-1.5">
                                                    <span class="text-eyebrow uppercase text-text-mid tracking-widest">
                                                        @if($entry->team)
                                                            <span class="font-mono">{{ $entry->team }}</span>@if($entry->position) · {{ $entry->position }}@endif
                                                        @elseif($entry->position)
                                                            {{ $entry->position }}
                                                        @endif
                                                    </span>

                                                    @if($teamImp !== null && $impChip !== null)
                                                        <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                                                     text-nano font-semibold uppercase tracking-widest border {{ $impChip }}">
                                                            <span aria-hidden="true">&#x25B2;</span>
                                                            <span>{{ number_format($teamImp, 1) }} imp</span>
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>

                                            @if($score !== null)
                                                <div class="shrink-0 text-right">
                                                    <div class="font-mono text-mono-lg leading-none {{ $tierTone($tier) }}">
                                                        {{ $score }}
                                                    </div>
                                                    @if($tier)
                                                        <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">
                                                            {{ strtoupper($tier) }}
                                                        </div>
                                                    @endif
                                                </div>
                                            @endif
                                        </div>

                                        {{-- Fair odds strip --}}
                                        @if($score !== null && $fairOdds !== null)
                                            <div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 font-mono text-mono-xs text-text-mid tracking-[0.04em]"
                                                 aria-label="Model probability and fair odds">
                                                <span>Model <span class="text-text">{{ $modelPct }}%</span></span>
                                                <span class="text-slate-edge" aria-hidden="true">&middot;</span>
                                                <span>Fair <span class="text-text">{{ $fairOdds }}</span></span>
                                            </div>
                                        @endif
                                    </div>
                                </div>

                                {{-- Actions --}}
                                <div class="mt-4 flex items-center justify-between gap-2">
                                    <button
                                        type="button"
                                        wire:click="flagEntry({{ (int) $entry->id }})"
                                        class="inline-flex items-center gap-1 px-3 py-1.5 rounded-r7
                                            text-nano uppercase tracking-widest font-semibold
                                            bg-green/10 text-green border border-green/30
                                            hover:bg-green/20 hover:border-green/50
                                            transition-colors
                                            focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
                                        aria-label="Flag {{ $entry->player_name }}"
                                    >
                                        <span aria-hidden="true">+</span>
                                        <span>Flag this</span>
                                    </button>

                                    <button
                                        type="button"
                                        wire:click="dismiss({{ (int) $entry->id }})"
                                        class="inline-flex items-center gap-1 px-3 py-1.5 rounded-r7
                                            text-nano uppercase tracking-widest font-semibold
                                            bg-transparent text-text-mid border border-border-soft
                                            hover:text-text hover:border-text-dim/50
                                            transition-colors
                                            focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-text-mid"
                                        aria-label="Dismiss {{ $entry->player_name }}"
                                    >
                                        <span aria-hidden="true">&times;</span>
                                        <span>Dismiss</span>
                                    </button>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </section>
    @endif
</div>
