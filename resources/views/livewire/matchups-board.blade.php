{{--
    Matchups Board, owner-only weekly NFL difficulty scan.

    One card per NFL game in the next 7 days. Each card has two columns,
    AWAY offense vs HOME defense and HOME offense vs AWAY defense, with
    four rows (QB / RB / WR / TE) showing the opposing D's EPA rank and
    difficulty tag. Clicking a row only navigates when the game is today
    (the drawer only lives inside /today's state).
--}}
@php
    /**
     * Tag → pill class map. Mirrors the EASY/NEUTRAL/TOUGH/BRUTAL palette
     * used by the pick-analysis drawer so the owner reads the same colors
     * everywhere in the app.
     */
    $pillClassFor = static function (?string $tag): string {
        return match ($tag) {
            'EASY'    => 'bg-green/15 text-green border-green/40',
            'TOUGH'   => 'bg-amber-400/15 text-amber-300 border-amber-400/40',
            'BRUTAL'  => 'bg-rose-500/15 text-rose-300 border-rose-500/50',
            'NEUTRAL' => 'bg-slate-500/15 text-text-mid border-slate-500/40',
            default   => 'bg-slate/40 text-text-dim border-border-soft',
        };
    };

    /** Chip pattern for the top filter row, matches ParlayBuilder's chip styling. */
    $chipClass = static function (bool $active): string {
        return $active
            ? 'px-3 py-1.5 rounded-r7 text-xs font-mono font-medium tracking-widest uppercase border border-green/60 bg-green/[0.08] text-green shadow-[0_0_20px_-8px_rgba(0,255,135,0.5)] transition-colors'
            : 'px-3 py-1.5 rounded-r7 text-xs font-mono font-medium tracking-widest uppercase border border-border-soft bg-slate/40 text-text-mid hover:text-text hover:border-text-dim/50 transition-colors';
    };
@endphp

<div class="space-y-6 md:space-y-8 px-4 md:px-0" data-testid="matchups-board">

    {{-- ====================================================
         Header
         ==================================================== --}}
    <header class="flex flex-col gap-2">
        <div class="font-mono text-[10px] text-text-dim tracking-[0.18em] uppercase">
            This Week's Matchups
        </div>
        <h1 class="text-2xl md:text-3xl font-semibold tracking-[-0.015em] text-text">
            NFL <span class="text-text-dim">·</span>
            <span class="text-text-mid font-normal">{{ $this->windowLabel }}</span>
        </h1>
        <p class="text-text-mid text-sm max-w-xl">
            Every game in the next 7 days, graded by position matchup. Soft defenses on top; brutal ones to avoid.
        </p>
    </header>

    {{-- ====================================================
         Difficulty legend
         ==================================================== --}}
    <div class="flex flex-wrap items-center gap-3 text-[11px] font-mono tracking-widest uppercase"
         data-testid="matchups-legend">
        <span class="text-text-dim">Legend</span>
        @foreach ([
            ['EASY',    'target the fade'],
            ['NEUTRAL', 'par'],
            ['TOUGH',   'capped upside'],
            ['BRUTAL',  'avoid'],
        ] as [$tag, $copy])
            <span class="inline-flex items-center gap-1.5 px-2 py-0.5 border rounded-r7 {{ $pillClassFor($tag) }}">
                <span>{{ $tag }}</span>
                <span class="opacity-70 normal-case font-sans text-[10px] tracking-normal">{{ $copy }}</span>
            </span>
        @endforeach
    </div>

    {{-- ====================================================
         Filter chips
         ==================================================== --}}
    <div class="flex flex-wrap gap-2" role="tablist" aria-label="Game filter">
        @foreach ([
            ['all',     'All',               $this->summary['total']],
            ['easy',    'EASY targets',      $this->summary['easy']],
            ['brutal',  'BRUTAL avoids',     $this->summary['brutal']],
            ['weekend', 'This weekend',      $this->summary['weekend']],
        ] as [$key, $label, $count])
            @php $active = $filter === $key; @endphp
            <button type="button"
                    wire:click="setFilter('{{ $key }}')"
                    role="tab"
                    aria-selected="{{ $active ? 'true' : 'false' }}"
                    data-testid="chip-{{ $key }}"
                    class="{{ $chipClass($active) }}">
                {{ $label }}
                <span class="ml-1 opacity-70">({{ $count }})</span>
            </button>
        @endforeach
    </div>

    {{-- ====================================================
         Games grid
         ==================================================== --}}
    @php $games = $this->games; @endphp

    @if ($games === [])
        <div class="rounded-r7 border border-border-soft bg-slate/30 p-8 md:p-10 text-center space-y-3"
             data-testid="matchups-empty-state">
            <div class="mx-auto w-10 h-10 grid place-items-center rounded-full bg-slate border border-border-soft">
                <svg viewBox="0 0 24 24" fill="none" class="w-5 h-5 text-text-mid" aria-hidden="true">
                    <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.5"/>
                    <path d="M8 12h8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                </svg>
            </div>
            <div class="text-text font-medium">No NFL games this week</div>
            <div class="text-text-mid text-sm">
                Either we're in a bye window or the filter you picked is empty, try "All".
            </div>
        </div>
    @else
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 md:gap-5" data-testid="matchups-games">
            @foreach ($games as $g)
                <article
                    data-testid="matchup-game"
                    data-game-id="{{ $g['game_id'] }}"
                    @class([
                        'rounded-r7 border bg-slate/30 overflow-hidden',
                        'border-green/40 shadow-[0_0_28px_-10px_rgba(0,255,135,0.35)]' => $g['is_today'],
                        'border-border-soft' => ! $g['is_today'],
                    ])>

                    {{-- Game header: AWAY @ HOME · kickoff --}}
                    <header class="flex items-center justify-between px-4 py-3 border-b border-border-soft">
                        <div class="flex items-center gap-2">
                            <span class="font-mono text-sm font-semibold text-text tracking-wide">
                                {{ $g['away_team'] }} <span class="text-text-dim">@</span> {{ $g['home_team'] }}
                            </span>
                            @if ($g['is_today'])
                                <span class="font-mono text-[10px] uppercase tracking-widest text-green border border-green/40 bg-green/[0.08] px-1.5 py-0.5 rounded-r7">
                                    Today
                                </span>
                            @endif
                        </div>
                        <div class="font-mono text-[11px] text-text-mid tracking-wide">
                            {{ $g['kickoff_label'] ?: '-' }}
                        </div>
                    </header>

                    {{-- Two-column body: AWAY offense | HOME offense --}}
                    <div class="grid grid-cols-1 sm:grid-cols-2 divide-y sm:divide-y-0 sm:divide-x divide-border-soft">
                        @foreach ([
                            ['side' => 'away', 'team' => $g['away_team'], 'vs' => $g['home_team'], 'panel' => $g['away_offense_panel']],
                            ['side' => 'home', 'team' => $g['home_team'], 'vs' => $g['away_team'], 'panel' => $g['home_offense_panel']],
                        ] as $col)
                            <div class="p-4 space-y-2">
                                <div class="flex items-baseline justify-between">
                                    <div class="font-mono text-[11px] uppercase tracking-widest text-text">
                                        {{ $col['team'] }} <span class="text-text-dim">OFF</span>
                                    </div>
                                    <div class="font-mono text-[10px] uppercase tracking-widest text-text-dim">
                                        vs {{ $col['vs'] }} D
                                    </div>
                                </div>

                                <ul class="space-y-1">
                                    @foreach (['QB', 'RB', 'WR', 'TE'] as $pos)
                                        @php
                                            $dto = $col['panel'][$pos] ?? null;
                                            $tag = $dto?->difficultyTag;
                                            $rank = $dto?->leagueRank;
                                            $clickable = $g['is_today'];
                                        @endphp
                                        <li
                                            @if ($clickable) wire:click="openTodayFor({{ (int) $g['game_id'] }})" @endif
                                            data-testid="matchup-row"
                                            data-position="{{ $pos }}"
                                            data-tag="{{ $tag ?? 'NONE' }}"
                                            @class([
                                                'flex items-center justify-between px-2.5 py-1.5 rounded-r7 text-[12.5px]',
                                                'cursor-pointer hover:bg-white/[0.03]' => $clickable,
                                                'opacity-70' => $dto === null,
                                            ])>
                                            <span class="font-mono text-text-mid tracking-wide">{{ $pos }}</span>
                                            @if ($dto === null)
                                                <span class="text-text-dim text-xs">, </span>
                                            @else
                                                <span class="flex items-center gap-2">
                                                    <span class="font-mono text-[11px] text-text-dim">
                                                        #{{ $rank }}
                                                    </span>
                                                    <span class="inline-flex items-center px-2 py-0.5 border rounded-r7 text-[10px] font-mono tracking-widest uppercase {{ $pillClassFor($tag) }}">
                                                        {{ $tag }}
                                                    </span>
                                                </span>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>
