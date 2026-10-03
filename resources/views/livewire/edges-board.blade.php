{{--
    Edge Board — rank every pick on today's slate by edge over the market.

    One row per pick across all four sports. Edge = model probability −
    book implied probability, in percentage points. Rows without a book
    line still render (dimmed) when the owner opts them in. Sort is edge
    DESC; the current filter chips narrow by sport, edge magnitude, and
    whether no-line rows are included at all.
--}}
@php
    /**
     * Chip pattern — mirrors MatchupsBoard / ParlayBuilder styling so the
     * owner reads the same control affordance across every surface.
     */
    $chipClass = static function (bool $active): string {
        return $active
            ? 'px-3 py-1.5 rounded-r7 text-xs font-mono font-medium tracking-widest uppercase border border-green/60 bg-green/[0.08] text-green shadow-[0_0_20px_-8px_rgba(0,255,135,0.5)] transition-colors'
            : 'px-3 py-1.5 rounded-r7 text-xs font-mono font-medium tracking-widest uppercase border border-border-soft bg-slate/40 text-text-mid hover:text-text hover:border-text-dim/50 transition-colors';
    };

    /** Sport pill color — one chip color per league in the row's own cell. */
    $sportPillClass = static function (string $sport): string {
        return match ($sport) {
            'MLB' => 'bg-amber-400/15 text-amber-300 border-amber-400/40',
            'NFL' => 'bg-rose-500/15 text-rose-300 border-rose-500/50',
            'NHL' => 'bg-sky-400/15 text-sky-300 border-sky-400/40',
            'NBA' => 'bg-purple-400/15 text-purple-300 border-purple-400/40',
            default => 'bg-slate/40 text-text-dim border-border-soft',
        };
    };

    /** Edge cell color — green for +, red for −, dim for null. */
    $edgeClass = static function (?float $edge): string {
        if ($edge === null) {
            return 'text-text-dim';
        }
        if ($edge > 0) {
            return 'text-green';
        }
        if ($edge < 0) {
            return 'text-rose-400';
        }
        return 'text-text-mid';
    };

    /** Format an American odds integer with its leading sign. */
    $fmtOdds = static function (?int $odds): string {
        if ($odds === null) {
            return '—';
        }
        return $odds > 0 ? '+'.$odds : (string) $odds;
    };

    /** Format a probability as "22.0%" rounded to 1 decimal. */
    $fmtProb = static function (?float $p): string {
        if ($p === null) {
            return '—';
        }
        return number_format($p * 100.0, 1).'%';
    };

    /** Format an edge in pp with sign (e.g. "+5.4pp"). */
    $fmtEdge = static function (?float $pp): string {
        if ($pp === null) {
            return '—';
        }
        $sign = $pp > 0 ? '+' : '';
        return $sign.number_format($pp, 1).'pp';
    };

    /** Format a Kelly stake percent as "1.2% bankroll". */
    $fmtKelly = static function (?float $pct): string {
        if ($pct === null) {
            return '—';
        }
        return number_format($pct, 1).'% bankroll';
    };
@endphp

<div class="space-y-6 md:space-y-8" data-testid="edge-board">

    {{-- ====================================================
         Header
         ==================================================== --}}
    <header class="flex flex-col gap-2">
        <div class="font-mono text-[10px] text-text-dim tracking-[0.18em] uppercase">
            The Scouting Log · Edge
        </div>
        <h1 class="text-2xl md:text-3xl font-semibold tracking-[-0.015em] text-text">
            Today's +EV board
        </h1>
        <p class="text-text-mid text-sm max-w-xl">
            Every pick, every sport — ranked by edge over the market.
        </p>
    </header>

    {{-- ====================================================
         Filter chips

         wire:loading.class disables + fades the chip bar while Livewire
         is refreshing so a quick second click doesn't queue a doubled
         request. The computed rows() is Cache::remember'd for 60s so
         after the first click of the session, every subsequent chip
         press should feel near-instant.
         ==================================================== --}}
    <div class="flex flex-col gap-3 transition-opacity"
         wire:loading.class="opacity-60 pointer-events-none"
         wire:target="setSportFilter,setEdgeFilter,toggleHideNoLine"
         aria-label="Edge Board filters">

        {{-- Sport chip row --}}
        <div class="flex flex-wrap gap-2" role="tablist" aria-label="Sport filter">
            @foreach ([
                ['all', 'All',  $this->summary['total']],
                ['MLB', 'MLB',  $this->summary['mlb']],
                ['NFL', 'NFL',  $this->summary['nfl']],
                ['NHL', 'NHL',  $this->summary['nhl']],
                ['NBA', 'NBA',  $this->summary['nba']],
            ] as [$key, $label, $count])
                @php $active = $sportFilter === $key; @endphp
                <button type="button"
                        wire:click="setSportFilter('{{ $key }}')"
                        role="tab"
                        aria-selected="{{ $active ? 'true' : 'false' }}"
                        data-testid="sport-chip-{{ $key }}"
                        class="{{ $chipClass($active) }}">
                    {{ $label }}
                    <span class="ml-1 opacity-70">({{ $count }})</span>
                </button>
            @endforeach
        </div>

        {{-- Edge chip row --}}
        <div class="flex flex-wrap gap-2" role="tablist" aria-label="Edge filter">
            @foreach ([
                ['all',       'All edges',           $this->summary['with_line']],
                ['positive',  'Positive only',       $this->summary['positive']],
                ['big',       'Big edge (≥3pp)',     $this->summary['big']],
                ['mispriced', 'Mispricing (≥5pp)',   $this->summary['mispriced']],
            ] as [$key, $label, $count])
                @php $active = $edgeFilter === $key; @endphp
                <button type="button"
                        wire:click="setEdgeFilter('{{ $key }}')"
                        role="tab"
                        aria-selected="{{ $active ? 'true' : 'false' }}"
                        data-testid="edge-chip-{{ $key }}"
                        class="{{ $chipClass($active) }}">
                    {{ $label }}
                    <span class="ml-1 opacity-70">({{ $count }})</span>
                </button>
            @endforeach
        </div>

        {{-- No-line toggle --}}
        <div class="flex items-center gap-3">
            <button type="button"
                    wire:click="toggleHideNoLine"
                    data-testid="toggle-noline"
                    aria-pressed="{{ $hideNoLine ? 'true' : 'false' }}"
                    @class([
                        'inline-flex items-center gap-2 px-3 py-1.5 rounded-r7 text-xs font-mono tracking-widest uppercase border transition-colors',
                        'border-green/60 bg-green/[0.08] text-green'      => $hideNoLine,
                        'border-border-soft bg-slate/40 text-text-mid hover:text-text hover:border-text-dim/50' => ! $hideNoLine,
                    ])>
                <span @class([
                    'w-3 h-3 rounded-sm border',
                    'border-green bg-green/70' => $hideNoLine,
                    'border-text-dim bg-transparent' => ! $hideNoLine,
                ])></span>
                Hide "no line" picks
            </button>
            <span class="font-mono text-[10px] text-text-dim">
                {{ $this->summary['no_line'] }} rows have no book price yet
            </span>
        </div>
    </div>

    {{-- ====================================================
         Legend
         ==================================================== --}}
    <div class="rounded-r7 border border-border-soft bg-slate/30 p-3 md:p-4 text-[11.5px] text-text-mid leading-relaxed"
         data-testid="edge-legend">
        <span class="text-text">Edge %</span> = Model probability − Book implied probability.
        <span class="text-green">Positive</span> means the model thinks the pick hits more often than the book pays.
        <span class="text-text">Kelly</span> stake uses quarter-Kelly for noise safety, capped at 5% of bankroll.
    </div>

    {{-- ====================================================
         Rows

         Inline loading indicator fires only while a filter chip call is
         in flight. The visible rows underneath are kept in place and
         faded; swap-flicker is gone because the row list never unmounts
         mid-request.
         ==================================================== --}}
    <div wire:loading.flex
         wire:target="setSportFilter,setEdgeFilter,toggleHideNoLine"
         class="hidden items-center gap-2 text-[11px] text-text-mid font-mono tracking-widest uppercase">
        <div class="w-3 h-3 border-2 border-green border-t-transparent rounded-full animate-spin" aria-hidden="true"></div>
        <span>Filtering…</span>
    </div>

    @php $rows = $this->filteredRows; @endphp

    @if ($rows === [])
        <div class="rounded-r7 border border-border-soft bg-slate/30 p-8 md:p-10 text-center space-y-3"
             data-testid="edge-empty-state">
            <div class="mx-auto w-10 h-10 grid place-items-center rounded-full bg-slate border border-border-soft">
                <svg viewBox="0 0 24 24" fill="none" class="w-5 h-5 text-text-mid" aria-hidden="true">
                    <circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="1.5"/>
                    <path d="M8 12h8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                </svg>
            </div>
            <div class="text-text font-medium">No picks match these filters</div>
            <div class="text-text-mid text-sm">
                Try toggling "Hide no-line picks" off, or widen the edge filter to "All edges".
            </div>
        </div>
    @else

        {{-- Mobile: stacked cards. Desktop: dense table. --}}
        <div class="md:hidden space-y-3" data-testid="edge-cards">
            @foreach ($rows as $i => $row)
                <article
                    data-testid="edge-row"
                    data-sport="{{ $row->sport }}"
                    @class([
                        'rounded-r7 border bg-slate/30 p-3',
                        'border-border-soft' => $row->hasBookLine(),
                        'border-border-soft/50 opacity-70' => ! $row->hasBookLine(),
                    ])>
                    <div class="flex items-center gap-3">
                        <div class="font-mono text-[11px] text-text-dim w-6 text-right">#{{ $i + 1 }}</div>
                        <span class="inline-flex items-center px-2 py-0.5 border rounded-r7 text-[10px] font-mono tracking-widest uppercase {{ $sportPillClass($row->sport) }}">
                            {{ $row->sport }}
                        </span>
                        <div class="flex-1 min-w-0">
                            <div class="text-sm text-text font-medium truncate">{{ $row->player_name }}</div>
                            <div class="text-[11px] text-text-dim font-mono tracking-wide">
                                {{ $row->team }}
                                @if ($row->position)
                                    · {{ $row->position }}
                                @endif
                                · {{ $row->market }}
                            </div>
                        </div>
                    </div>
                    <div class="mt-2 grid grid-cols-2 gap-y-1 text-[12px]">
                        <div class="text-text-dim">Model</div>
                        <div class="text-right font-mono text-text">{{ $fmtProb($row->model_probability) }} <span class="text-text-dim">({{ $row->model_american_odds }})</span></div>

                        <div class="text-text-dim">Best book</div>
                        <div class="text-right font-mono text-text">
                            @if ($row->hasBookLine())
                                {{ $row->best_book_name }} {{ $fmtOdds($row->best_book_american_odds) }}
                            @else
                                <span class="text-text-dim">No line</span>
                            @endif
                        </div>

                        <div class="text-text-dim">Edge</div>
                        <div class="text-right font-mono font-semibold {{ $edgeClass($row->edge_percentage_points) }}">
                            {{ $fmtEdge($row->edge_percentage_points) }}
                        </div>

                        <div class="text-text-dim">Kelly</div>
                        <div class="text-right font-mono text-text-mid">{{ $fmtKelly($row->kelly_stake_percent) }}</div>
                    </div>
                </article>
            @endforeach
        </div>

        <div class="hidden md:block overflow-x-auto" data-testid="edge-table-wrap">
            <table class="w-full text-sm" data-testid="edge-table">
                <thead>
                    <tr class="text-left text-[10px] font-mono tracking-widest uppercase text-text-dim">
                        <th class="py-2 pr-3 w-10">#</th>
                        <th class="py-2 pr-3 w-16">Sport</th>
                        <th class="py-2 pr-3">Player</th>
                        <th class="py-2 pr-3">Market</th>
                        <th class="py-2 pr-3 text-right">Model %</th>
                        <th class="py-2 pr-3">Best book</th>
                        <th class="py-2 pr-3 text-right">Edge</th>
                        <th class="py-2 pr-0 text-right">Kelly</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border-soft">
                    @foreach ($rows as $i => $row)
                        <tr
                            data-testid="edge-row"
                            data-sport="{{ $row->sport }}"
                            @class([
                                'hover:bg-white/[0.02]',
                                'opacity-70' => ! $row->hasBookLine(),
                            ])>
                            <td class="py-2 pr-3 font-mono text-[11px] text-text-dim">{{ $i + 1 }}</td>
                            <td class="py-2 pr-3">
                                <span class="inline-flex items-center px-2 py-0.5 border rounded-r7 text-[10px] font-mono tracking-widest uppercase {{ $sportPillClass($row->sport) }}">
                                    {{ $row->sport }}
                                </span>
                            </td>
                            <td class="py-2 pr-3">
                                <div class="flex items-center gap-2">
                                    @if ($row->headshot)
                                        <img src="{{ $row->headshot }}"
                                             alt=""
                                             width="28"
                                             height="28"
                                             style="width:28px;height:28px;flex:none;"
                                             class="w-7 h-7 rounded-full border border-border-soft bg-slate object-cover shrink-0"
                                             loading="lazy"
                                             aria-hidden="true">
                                    @else
                                        <div style="width:28px;height:28px;flex:none;"
                                             class="w-7 h-7 rounded-full border border-border-soft bg-slate grid place-items-center font-mono text-[10px] text-text-dim shrink-0"
                                             aria-hidden="true">
                                            {{ strtoupper(mb_substr($row->player_name, 0, 1)) }}
                                        </div>
                                    @endif
                                    <div class="min-w-0">
                                        <div class="text-text font-medium truncate">{{ $row->player_name }}</div>
                                        <div class="font-mono text-[10.5px] text-text-dim tracking-wide">
                                            {{ $row->team }}
                                            @if ($row->position)
                                                · {{ $row->position }}
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td class="py-2 pr-3 text-text-mid">{{ $row->market }}</td>
                            <td class="py-2 pr-3 text-right">
                                <div class="font-mono text-text">{{ $fmtProb($row->model_probability) }}</div>
                                <div class="font-mono text-[10.5px] text-text-dim">{{ $row->model_american_odds }}</div>
                            </td>
                            <td class="py-2 pr-3">
                                @if ($row->hasBookLine())
                                    <div class="font-mono text-text">{{ $fmtOdds($row->best_book_american_odds) }}</div>
                                    <div class="font-mono text-[10.5px] text-text-dim">{{ $row->best_book_name }}</div>
                                @else
                                    <span class="inline-flex items-center px-2 py-0.5 border rounded-r7 text-[10px] font-mono tracking-widest uppercase bg-slate/40 text-text-dim border-border-soft"
                                          data-testid="no-line-chip">
                                        No line
                                    </span>
                                @endif
                            </td>
                            <td class="py-2 pr-3 text-right font-mono font-semibold {{ $edgeClass($row->edge_percentage_points) }}"
                                data-testid="edge-cell">
                                {{ $fmtEdge($row->edge_percentage_points) }}
                            </td>
                            <td class="py-2 pr-0 text-right font-mono text-text-mid">{{ $fmtKelly($row->kelly_stake_percent) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
