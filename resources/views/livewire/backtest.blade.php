{{--
    /backtest — "which filters have actually hit?"

    Left column (desktop) / top block (mobile): filter chips + sliders.
    Right column (desktop) / below (mobile): headline tile + breakdown
    table. Empty state when the current filter yields fewer than the
    minimum sample count. All filter state is Url-persisted via the
    component so a chip-combination link is shareable.
--}}
@php
    $r = $this->result;
    $samples = (int) ($r['samples'] ?? 0);
    $hits    = (int) ($r['hits'] ?? 0);
    $rate    = $r['hit_rate'] ?? null;
    $fair    = $r['implied_fair_odds'] ?? null;
    $avgBook = $r['avg_book_odds'] ?? null;
    $beats   = $r['beats_market'] ?? null;
    $trend   = $r['trend_inner'] ?? null;

    $positionOptions = $this->positionOptions;

    $hasEnough = $rate !== null && $samples >= \App\Services\Backtest\FilterCalibrationService::MIN_SAMPLES;

    $chipClass = static function (bool $active): string {
        return $active
            ? 'px-3 py-1.5 rounded-r7 text-xs font-mono font-medium tracking-widest uppercase border border-green/60 bg-green/[0.08] text-green shadow-[0_0_20px_-8px_rgba(0,255,135,0.5)] transition-colors'
            : 'px-3 py-1.5 rounded-r7 text-xs font-mono font-medium tracking-widest uppercase border border-border-soft bg-slate/40 text-text-mid hover:text-text hover:border-text-dim/50 transition-colors';
    };

    $fmtPct = static function (?float $r) {
        if ($r === null) {
            return '—';
        }
        return number_format($r * 100, 1).'%';
    };

    $tierLabel = ['elite' => 'Elite', 'target' => 'Target', 'watch' => 'Watch', 'avoid' => 'Avoid'];
    $sportLabel = ['mlb' => 'MLB', 'nfl' => 'NFL', 'nhl' => 'NHL', 'nba' => 'NBA'];
    $rankLabel = ['#1' => '#1 pick', '#2-3' => '#2-3', '#4-8' => '#4-8'];
    $impliedLabel = ['hot' => 'Hot', 'warm' => 'Warm', 'cool' => 'Cool', 'unknown' => 'Unknown'];

    $trendArrow = null;
    if ($trend !== null && $trend['hit_rate'] !== null && $rate !== null) {
        $delta = $trend['hit_rate'] - $rate;
        if ($delta > 0.03) {
            $trendArrow = ['glyph' => '↑', 'tone' => 'text-green'];
        } elseif ($delta < -0.03) {
            $trendArrow = ['glyph' => '↓', 'tone' => 'text-rose-400'];
        } else {
            $trendArrow = ['glyph' => '→', 'tone' => 'text-text-dim'];
        }
    }
@endphp

<div class="pt-2 md:pt-0 pb-24 px-4 md:px-6" data-testid="backtest-page">

    {{-- Header -------------------------------------------------------- --}}
    <div class="mb-1 font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
        The Scouting Log · Backtest
    </div>
    <h1 class="text-[26px] md:text-[32px] font-semibold tracking-tight text-text">
        Filter calibration
    </h1>
    <p class="mt-1 text-meta text-text-mid max-w-xl">
        Build a filter from the model's top-8 picks per sport and see what fraction of them actually hit over the window. Only graded picks count.
    </p>

    <div class="mt-6 grid grid-cols-1 lg:grid-cols-[320px_1fr] gap-6">

        {{-- =====================================================
             LEFT COLUMN — filter controls
             ===================================================== --}}
        <aside class="space-y-5" aria-label="Filters">

            {{-- Sport --}}
            <section>
                <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">Sport</div>
                <div class="flex flex-wrap gap-2">
                    @foreach (['all' => 'All', 'mlb' => 'MLB', 'nfl' => 'NFL', 'nhl' => 'NHL', 'nba' => 'NBA'] as $key => $label)
                        <button type="button" wire:click="setSport('{{ $key }}')"
                                class="{{ $chipClass($sport === $key) }}"
                                data-testid="chip-sport-{{ $key }}">
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- Window --}}
            <section>
                <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">Window</div>
                <div class="flex flex-wrap gap-2">
                    @foreach ([30, 60, 90, 180] as $d)
                        <button type="button" wire:click="setDays({{ $d }})"
                                class="{{ $chipClass($days === $d) }}"
                                data-testid="chip-days-{{ $d }}">
                            {{ $d }}d
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- Tier --}}
            <section>
                <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">Tier</div>
                <div class="flex flex-wrap gap-2">
                    @foreach ([
                        'all'          => 'All',
                        'elite'        => 'Elite only',
                        'elite_target' => 'Elite + Target',
                        'watch_plus'   => 'Watch+',
                    ] as $key => $label)
                        <button type="button" wire:click="setTier('{{ $key }}')"
                                class="{{ $chipClass($tier === $key) }}"
                                data-testid="chip-tier-{{ $key }}">
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- Min score --}}
            <section>
                <div class="flex items-center justify-between mb-2">
                    <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase">Minimum score</div>
                    <div class="font-mono text-xs text-text">{{ $minScore }}</div>
                </div>
                <input type="range" min="0" max="100" step="5"
                       wire:model.live="minScore"
                       class="w-full accent-green"
                       aria-label="Minimum model score">
            </section>

            {{-- Rank --}}
            <section>
                <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">Rank</div>
                <div class="flex flex-wrap gap-2">
                    @foreach (['top1' => 'Top-1 only', 'top3' => 'Top-3', 'top8' => 'Top-8'] as $key => $label)
                        <button type="button" wire:click="setRank('{{ $key }}')"
                                class="{{ $chipClass($rank === $key) }}"
                                data-testid="chip-rank-{{ $key }}">
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- Team-implied minimum --}}
            <section>
                <div class="flex items-center justify-between mb-2">
                    <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase">Team-implied floor</div>
                    <div class="font-mono text-xs text-text">{{ number_format($minImplied, 1) }}</div>
                </div>
                <input type="range" min="0" max="6" step="0.25"
                       wire:model.live="minImplied"
                       class="w-full accent-green"
                       aria-label="Team-implied minimum">
                <div class="mt-1 text-nano text-text-dim">
                    Picks with no team-implied value only count when the floor is 0.
                </div>
            </section>

            {{-- Medal --}}
            <section>
                <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">Medal</div>
                <div class="flex flex-wrap gap-2">
                    @foreach (['any' => 'Any', 'gold' => 'Gold only', 'any_medal' => 'Any medal'] as $key => $label)
                        <button type="button" wire:click="setMedal('{{ $key }}')"
                                class="{{ $chipClass($medal === $key) }}"
                                data-testid="chip-medal-{{ $key }}">
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </section>

            {{-- Position — only when a single sport is selected --}}
            @if (count($positionOptions) > 0)
                <section>
                    <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">Position</div>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" wire:click="setPosition('')"
                                class="{{ $chipClass($position === '') }}"
                                data-testid="chip-position-all">All</button>
                        @foreach ($positionOptions as $pos)
                            <button type="button" wire:click="setPosition('{{ $pos }}')"
                                    class="{{ $chipClass($position === $pos) }}"
                                    data-testid="chip-position-{{ strtolower($pos) }}">
                                {{ $pos }}
                            </button>
                        @endforeach
                    </div>
                </section>
            @endif

            {{-- Reset --}}
            <section class="pt-2 border-t border-border-soft">
                <button type="button" wire:click="resetFilters"
                        class="font-mono text-[11px] text-text-dim hover:text-text uppercase tracking-widest"
                        data-testid="reset-filters">
                    Reset filters
                </button>
            </section>
        </aside>

        {{-- =====================================================
             RIGHT COLUMN — results
             ===================================================== --}}
        <section class="space-y-6" aria-label="Results">

            @if (! $hasEnough)
                {{-- Empty / low-sample state ------------------------- --}}
                <div class="rounded-r14 border border-border-soft bg-slate/40 px-5 py-10 text-center" data-testid="empty-state">
                    <div class="flex items-center justify-center mb-3" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" class="w-8 h-8 text-amber">
                            <path d="M12 3l10 18H2L12 3z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
                            <path d="M12 10v4M12 17v.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                        </svg>
                    </div>
                    <div class="text-card text-text">Not enough samples under this filter</div>
                    <div class="text-meta text-text-mid mt-1">
                        Only {{ $samples }} graded pick{{ $samples === 1 ? '' : 's' }} match. Widen the criteria or extend the window to at least {{ \App\Services\Backtest\FilterCalibrationService::MIN_SAMPLES }} picks.
                    </div>
                </div>
            @else
                {{-- Headline tile ----------------------------------- --}}
                <div class="rounded-r14 border border-border-soft bg-gradient-to-br from-slate/60 to-slate/20 px-6 py-6" data-testid="headline-tile">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase">Hit rate</div>
                            <div class="mt-1 text-5xl md:text-6xl font-semibold tracking-tight text-text">
                                {{ $fmtPct($rate) }}
                            </div>
                            <div class="mt-1 text-meta text-text-mid">
                                {{ $hits }} of {{ $samples }} graded picks hit
                            </div>
                        </div>
                        <div class="text-right">
                            <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase">Model's fair line</div>
                            <div class="mt-1 text-2xl md:text-3xl font-mono font-semibold text-text"
                                 title="Hit rate converts to this American-odds line. Anything longer than this at your book is +EV for this filter."
                                 data-testid="fair-odds">
                                {{ $fair }}
                            </div>
                            <div class="mt-1 text-nano text-text-dim">
                                need {{ $fair }} or longer at your book
                            </div>
                        </div>
                    </div>

                    @if ($beats !== null)
                        <div class="mt-5 flex flex-wrap items-center gap-3">
                            @if ($beats)
                                <span class="inline-flex items-center gap-2 px-3 py-1.5 rounded-r7 border border-green/40 bg-green/[0.08] text-green text-xs font-mono tracking-widest uppercase"
                                      data-testid="beats-market">
                                    + beats market
                                </span>
                            @else
                                <span class="inline-flex items-center gap-2 px-3 py-1.5 rounded-r7 border border-rose-500/40 bg-rose-500/[0.08] text-rose-300 text-xs font-mono tracking-widest uppercase"
                                      data-testid="loses-market">
                                    − loses to market
                                </span>
                            @endif
                            <span class="text-nano text-text-dim">
                                vs avg {{ $avgBook }} on the typical anytime line · assumes avg book price for market
                            </span>
                        </div>
                    @endif

                    @if ($trendArrow !== null && $trend !== null)
                        <div class="mt-4 flex items-center gap-2 text-meta">
                            <span class="font-mono text-text-dim">30d inner window:</span>
                            <span class="font-mono {{ $trendArrow['tone'] }}">
                                {{ $trendArrow['glyph'] }} {{ $fmtPct($trend['hit_rate']) }}
                            </span>
                            <span class="text-text-dim">({{ (int) $trend['hits'] }}/{{ (int) $trend['samples'] }})</span>
                        </div>
                    @endif
                </div>

                {{-- Breakdown tables -------------------------------- --}}
                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">

                    {{-- By tier --}}
                    <div class="rounded-r14 border border-border-soft bg-slate/30 p-5" data-testid="breakdown-tier">
                        <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-3">By tier</div>
                        <div class="space-y-2">
                            @foreach ($r['breakdown_by_tier'] as $key => $row)
                                <div class="flex items-center justify-between text-sm">
                                    <span class="text-text-mid">{{ $tierLabel[$key] ?? ucfirst($key) }}</span>
                                    <span class="font-mono">
                                        <span class="text-text">{{ $fmtPct($row['hit_rate']) }}</span>
                                        <span class="text-text-dim ml-2">{{ $row['hits'] }}/{{ $row['samples'] }}</span>
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- By sport (only when "all" sport selected) --}}
                    @if ($sport === 'all')
                        <div class="rounded-r14 border border-border-soft bg-slate/30 p-5" data-testid="breakdown-sport">
                            <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-3">By sport</div>
                            <div class="space-y-2">
                                @foreach ($r['breakdown_by_sport'] as $key => $row)
                                    <div class="flex items-center justify-between text-sm">
                                        <span class="text-text-mid">{{ $sportLabel[$key] ?? strtoupper($key) }}</span>
                                        <span class="font-mono">
                                            <span class="text-text">{{ $fmtPct($row['hit_rate']) }}</span>
                                            <span class="text-text-dim ml-2">{{ $row['hits'] }}/{{ $row['samples'] }}</span>
                                        </span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- By rank --}}
                    <div class="rounded-r14 border border-border-soft bg-slate/30 p-5" data-testid="breakdown-rank">
                        <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-3">By rank slot</div>
                        <div class="space-y-2">
                            @foreach ($r['breakdown_by_rank'] as $key => $row)
                                <div class="flex items-center justify-between text-sm">
                                    <span class="text-text-mid">{{ $rankLabel[$key] ?? $key }}</span>
                                    <span class="font-mono">
                                        <span class="text-text">{{ $fmtPct($row['hit_rate']) }}</span>
                                        <span class="text-text-dim ml-2">{{ $row['hits'] }}/{{ $row['samples'] }}</span>
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- By team implied --}}
                    <div class="rounded-r14 border border-border-soft bg-slate/30 p-5" data-testid="breakdown-implied">
                        <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-3">By team-implied</div>
                        <div class="space-y-2">
                            @foreach ($r['breakdown_by_team_implied'] as $key => $row)
                                <div class="flex items-center justify-between text-sm">
                                    <span class="text-text-mid">{{ $impliedLabel[$key] ?? ucfirst($key) }}</span>
                                    <span class="font-mono">
                                        <span class="text-text">{{ $fmtPct($row['hit_rate']) }}</span>
                                        <span class="text-text-dim ml-2">{{ $row['hits'] }}/{{ $row['samples'] }}</span>
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div class="rounded-r14 border border-border-soft bg-slate/20 p-4 text-nano text-text-dim">
                    <strong class="text-text-mid">How to read this:</strong>
                    the hit rate here is empirical — the % of graded top-8 picks matching the filter that cashed.
                    "Fair line" converts that rate to American odds: anything longer at your book is positive EV for this filter.
                    "Beats market" compares that line to a rough average anytime-market price ({{ $avgBook }}) — we don't have per-pick book odds, so treat the badge as a directional sanity check, not a precise edge.
                </div>
            @endif
        </section>
    </div>
</div>
