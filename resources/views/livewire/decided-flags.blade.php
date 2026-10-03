@php
    use Illuminate\Support\Carbon;

    // ---- One-shot lookups so the view is legible below ------------------
    $flags  = $this->flags;
    $counts = $this->counts;

    // ---- Factor label map (union of the three sports; label lookup only).
    // Kept inline because the labels are display-only and the source of
    // truth (FlagLog::factorKeys) is a render-order structure, not a map.
    // Plain-English labels aligned with FlagLog::factorKeys() so a factor
    // chip on the record reads the same as the toggle that produced it.
    $factorLabels = [
        // MLB
        'platoon_advantage'         => 'Platoon edge',
        'pitcher_fb_rate_favorable' => 'Fly-ball pitcher',
        'pitcher_hr9_favorable'     => 'HR-prone pitcher',
        'bullpen_favorable'         => 'Weak bullpen',
        'park_hr_factor_favorable'  => "Hitter's park",
        'wind_out'                  => 'Wind blowing out',
        'temperature_favorable'     => 'Warm weather',
        // NBA
        'opponent_dvp_favorable'    => 'Weak defense',
        'pace_favorable'            => 'Fast pace',
        'rest_favorable'            => 'Well-rested',
        'minutes_context_favorable' => 'More minutes',
        // NFL
        'opponent_def_favorable'    => 'Weak defense',
        'snap_trend_favorable'      => 'More snaps',
        'game_script_favorable'     => 'Game script fits',
        'share_trend_favorable'     => 'Bigger role',
        // Shared
        'matchup_notes_favorable'   => 'You saw something',
    ];

    // ---- Verdict-badge visuals (mirrors x-flag-card.verdict-badge but
    // rendered inline here so it can carry the mark glyph inside the badge).
    $verdictBadge = function (?string $v) {
        $map = [
            'hit'     => ['label' => 'Hit',     'glyph' => '✓', 'text' => 'text-green', 'bg' => 'bg-green/10',  'ring' => 'border-green/30'],
            'miss'    => ['label' => 'Miss',    'glyph' => '✕', 'text' => 'text-red',   'bg' => 'bg-red/10',    'ring' => 'border-red/25'],
            'expired' => ['label' => 'Expired', 'glyph' => '◦', 'text' => 'text-text-dim', 'bg' => 'bg-slate', 'ring' => 'border-border-soft'],
        ];
        return $map[$v] ?? null;
    };

    // ---- Chip color helpers for verdict chip row -----------------------
    $verdictChipCls = function (string $key, bool $active) {
        // Active: filled in the verdict's color. Inactive: outline in that
        // color's tint so the chip still reads as (hit|miss|expired) even
        // when idle.
        return match ([$key, $active]) {
            ['all',     true]  => 'bg-text text-canvas border-transparent',
            ['all',     false] => 'bg-transparent text-text-mid border-border-soft hover:text-text',
            ['hit',     true]  => 'bg-green/15 text-green border-green/40 font-semibold',
            ['hit',     false] => 'bg-transparent text-green/80 border-green/25 hover:text-green',
            ['miss',    true]  => 'bg-red/15 text-red border-red/40 font-semibold',
            ['miss',    false] => 'bg-transparent text-red/80 border-red/25 hover:text-red',
            ['expired', true]  => 'bg-slate text-text border-border-soft font-semibold',
            ['expired', false] => 'bg-transparent text-text-dim border-border-soft hover:text-text-mid',
        };
    };

    // ---- Chip color helpers for tier chip row --------------------------
    $tierChipCls = function (string $key, bool $active) {
        return match ([$key, $active]) {
            ['all',    true]  => 'bg-text text-canvas border-transparent',
            ['all',    false] => 'bg-transparent text-text-mid border-border-soft hover:text-text',
            ['high',   true]  => 'bg-green/15 text-green border-green/40 font-semibold',
            ['high',   false] => 'bg-transparent text-green/80 border-green/25 hover:text-green',
            ['medium', true]  => 'bg-amber/15 text-amber border-amber/40 font-semibold',
            ['medium', false] => 'bg-transparent text-amber/80 border-amber/25 hover:text-amber',
            ['watch',  true]  => 'bg-watch/15 text-watch border-watch/40 font-semibold',
            ['watch',  false] => 'bg-transparent text-watch/80 border-watch/25 hover:text-watch',
        };
    };
@endphp

<x-slot name="header">
    <div class="flex justify-between items-start gap-4">
        <div>
            <x-eyebrow color="dim" class="mb-2">Record</x-eyebrow>
            <h1 class="text-title text-text">Past reads.</h1>
            <p class="text-meta text-text-mid mt-1 leading-snug">
                Model = your rule-based score at flag time.
                CLV = closing-line value (odds at flag vs. close). Green means you beat the market.
            </p>
        </div>
        <div class="text-right shrink-0">
            <x-mono-number size="xl" color="text" class="leading-none">
                {{ str_pad((string) $counts['all'], 2, '0', STR_PAD_LEFT) }}
            </x-mono-number>
            <div class="text-nano uppercase text-text-dim mt-1 tracking-widest">Decided</div>
        </div>
    </div>
</x-slot>

<div class="pt-4 pb-6 space-y-5">

    {{-- ================================================================
         Verdict chip row · All / Hit / Miss / Expired (color-coded).
         ================================================================ --}}
    <div class="overflow-x-auto -mx-6 px-6">
        <div class="flex items-center gap-2 min-w-max">
            @foreach (['all' => 'All', 'hit' => 'Hit', 'miss' => 'Miss', 'expired' => 'Expired'] as $key => $label)
                <button
                    type="button"
                    wire:click="setVerdictFilter('{{ $key }}')"
                    aria-pressed="{{ $verdictFilter === $key ? 'true' : 'false' }}"
                    class="inline-flex items-center whitespace-nowrap px-3 py-1.5 rounded-full text-meta border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-navy {{ $verdictChipCls($key, $verdictFilter === $key) }}"
                >
                    {{ $label }} &middot; {{ $counts[$key] ?? 0 }}
                </button>
            @endforeach
        </div>
    </div>

    {{-- ================================================================
         Sport chip row · All / MLB / NFL (neutral, plain chip look).
         ================================================================ --}}
    <div class="overflow-x-auto -mx-6 px-6">
        <div class="flex items-center gap-2 min-w-max">
            @foreach (['all' => 'All', 'MLB' => 'MLB', 'NBA' => 'NBA', 'NFL' => 'NFL', 'NHL' => 'NHL'] as $key => $label)
                <x-filter-chip
                    :active="$sportFilter === $key"
                    wire:click="setSportFilter('{{ $key }}')"
                    aria-pressed="{{ $sportFilter === $key ? 'true' : 'false' }}"
                >{{ $label }}</x-filter-chip>
            @endforeach
        </div>
    </div>

    {{-- ================================================================
         Tier chip row · All / High / Medium / Watch (color-coded).
         ================================================================ --}}
    <div class="overflow-x-auto -mx-6 px-6">
        <div class="flex items-center gap-2 min-w-max">
            @foreach (['all' => 'All', 'high' => 'High', 'medium' => 'Medium', 'watch' => 'Watch'] as $key => $label)
                <button
                    type="button"
                    wire:click="setTierFilter('{{ $key }}')"
                    aria-pressed="{{ $tierFilter === $key ? 'true' : 'false' }}"
                    class="inline-flex items-center whitespace-nowrap px-3 py-1.5 rounded-full text-meta border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-navy {{ $tierChipCls($key, $tierFilter === $key) }}"
                >
                    {{ $label }}
                </button>
            @endforeach
        </div>
    </div>

    {{-- ================================================================
         Search input · partial match against player_name.
         ================================================================ --}}
    <div class="px-6">
        <label for="decided-search" class="sr-only">Filter by player name</label>
        <div class="relative">
            <svg class="absolute left-3 top-1/2 -translate-y-1/2 text-text-dim pointer-events-none" width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                <circle cx="7" cy="7" r="4.5" stroke="currentColor" stroke-width="1.4"/>
                <path d="M10.5 10.5L14 14" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/>
            </svg>
            <input
                id="decided-search"
                type="search"
                wire:model.live.debounce.300ms="search"
                placeholder="Filter by player name…"
                autocomplete="off"
                class="w-full bg-slate border border-border-soft text-text placeholder:text-text-dim rounded-r10 pl-9 pr-3 py-2 text-meta focus:outline-none focus:border-green/50 focus:ring-1 focus:ring-green/40"
            />
        </div>
    </div>

    {{-- ================================================================
         Row list — this is the point of the page. observation_note is
         rendered in full (not truncated) so the review pass can see what
         the read actually said.
         ================================================================ --}}
    @if($flags->isEmpty())
        <div class="px-6 pt-6">
            <div class="rounded-r14 border border-border-soft bg-slate/60 px-5 py-8 text-center">
                <div class="text-text-mid text-body leading-relaxed mb-5">
                    No decided flags yet.<br />
                    File a few, mark some verdicts, come back.
                </div>
                <a
                    href="{{ route('flags.new') }}"
                    wire:navigate
                    class="inline-flex items-center justify-center gap-2 px-5 py-2.5 bg-green/15 text-green border border-green/40 rounded-r10 text-meta uppercase font-semibold tracking-widest hover:bg-green/25 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
                >
                    <span aria-hidden="true">+</span>
                    File your first flag
                </a>
            </div>
        </div>
    @else
        <section class="px-6 space-y-3" aria-label="Decided flags">
            @foreach($flags as $flag)
                @php
                    $sportVal = $flag->sport instanceof \BackedEnum ? $flag->sport->value : (string) $flag->sport;
                    $tierVal  = $flag->confidence_tier instanceof \BackedEnum ? $flag->confidence_tier->value : (string) $flag->confidence_tier;
                    $verdictVal = $flag->verdict instanceof \BackedEnum ? $flag->verdict->value : (string) $flag->verdict;
                    $vb = $verdictBadge($verdictVal);

                    // Lag = verdict_date - flagged_date, in whole days.
                    $lagDays = null;
                    try {
                        $flagged = $flag->flagged_date instanceof \DateTimeInterface
                            ? $flag->flagged_date
                            : new \DateTime((string) $flag->flagged_date);
                        $decided = $flag->verdict_date instanceof \DateTimeInterface
                            ? $flag->verdict_date
                            : new \DateTime((string) $flag->verdict_date);
                        $lagDays = max(0, (int) $flagged->diff($decided)->format('%r%a'));
                    } catch (\Throwable $e) {
                        $lagDays = null;
                    }

                    // Which factors were toggled ON at flag time.
                    $onFactors = [];
                    if (is_array($flag->sport_data)) {
                        foreach ($flag->sport_data as $k => $v) {
                            if ($v === true) {
                                $onFactors[] = $factorLabels[$k] ?? $k;
                            }
                        }
                    }

                    // Odds display + CLV delta (BR-016). Positive delta means
                    // you got a better American price than the closing line.
                    $oddsFlag  = $flag->odds_at_flag;
                    $oddsClose = $flag->odds_at_close;
                    $fmtOdds = fn ($n) => $n === null ? null : ($n > 0 ? '+' . $n : (string) $n);
                    $clv = ($oddsFlag !== null && $oddsClose !== null)
                        ? ((int) $oddsFlag) - ((int) $oddsClose)
                        : null;

                    $rowOpacity = $verdictVal === 'miss' ? 'opacity-70' : ($verdictVal === 'expired' ? 'opacity-60' : '');

                    $teamTag = trim(($flag->team ?? '') . ($flag->team && $flag->position ? ' · ' : '') . ($flag->position ?? ''));
                @endphp

                <article
                    wire:key="decided-{{ $flag->id }}"
                    class="bg-slate rounded-r12 px-4 py-3.5 border border-border {{ $rowOpacity }}"
                >
                    <div class="flex justify-between items-start gap-3">
                        {{-- Left column — verdict badge + player + note --}}
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2 flex-wrap mb-1.5">
                                @if($vb)
                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-r8 border text-nano uppercase font-semibold tracking-widest {{ $vb['text'] }} {{ $vb['bg'] }} {{ $vb['ring'] }}">
                                        <span aria-hidden="true">{{ $vb['glyph'] }}</span>
                                        {{ $vb['label'] }}
                                    </span>
                                @endif
                                <div class="text-card text-text truncate">{{ $flag->player_name }}</div>
                                @if($teamTag)
                                    <x-mono-number size="xs" color="watch">{{ $teamTag }}</x-mono-number>
                                @endif
                            </div>

                            <div class="flex items-center gap-1.5 mb-2">
                                <x-tier-dot :tier="$tierVal" :srLabel="false" size="5" />
                                <span class="text-micro text-text-mid font-medium">
                                    {{ $sportVal ? strtoupper($sportVal) . ' · ' : '' }}{{ ucfirst($tierVal) }}
                                </span>
                            </div>

                            @if($flag->observation_note)
                                <div class="text-body text-text-strong leading-normal whitespace-pre-wrap">
                                    {{ $flag->observation_note }}
                                </div>
                            @endif

                            @if(count($onFactors) > 0)
                                <div class="mt-2.5 flex flex-wrap gap-1.5">
                                    @foreach($onFactors as $label)
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-nano uppercase tracking-widest text-text-mid bg-navy/60 border border-border-soft">
                                            {{ $label }}
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        {{-- Right column — model + lag + odds + CLV --}}
                        <div class="text-right shrink-0 flex flex-col items-end gap-1.5">
                            @php
                                $modelProb = $this->probabilityForFlag($flag->id);
                                $modelPct = ($modelProb !== null && $modelProb->score !== null)
                                    ? (int) round($modelProb->score * 100)
                                    : null;
                            @endphp
                            @if($modelPct !== null)
                                <div data-testid="decided-model-pct" data-flag-id="{{ $flag->id }}">
                                    <x-mono-number size="md" color="text" class="leading-none">
                                        {{ $modelPct }}%
                                    </x-mono-number>
                                    <div class="text-nano uppercase text-text-dim mt-0.5">Model</div>
                                </div>
                            @endif
                            @if($lagDays !== null)
                                <div>
                                    <x-mono-number size="md" color="text" class="leading-none">
                                        {{ $lagDays }}d
                                    </x-mono-number>
                                    <div class="text-nano uppercase text-text-dim mt-0.5">Lag</div>
                                </div>
                            @endif
                            @if($oddsFlag !== null)
                                <span class="inline-flex items-center px-2 py-0.5 rounded-r8 border border-border-soft bg-navy/60 font-mono text-mono-xs text-text-mid">
                                    {{ $fmtOdds($oddsFlag) }}
                                </span>
                            @endif
                            {{-- Inline close-odds entry — the piece that finishes the
                                 CLV loop. User types the closing American line and
                                 blurs; DecidedFlags::updateCloseOdds validates +
                                 persists. Compact to fit the right-column rhythm. --}}
                            @if($oddsFlag !== null)
                                <label class="inline-flex items-center gap-1" title="Close odds — enter the American line at puck/first-pitch">
                                    <span class="font-mono text-nano uppercase text-text-dim tracking-widest">C</span>
                                    <input
                                        type="text"
                                        inputmode="numeric"
                                        value="{{ $oddsClose !== null ? $fmtOdds($oddsClose) : '' }}"
                                        placeholder="+/-"
                                        wire:change="updateCloseOdds({{ $flag->id }}, $event.target.value)"
                                        wire:key="close-odds-{{ $flag->id }}"
                                        class="w-16 px-1.5 py-0.5 rounded-r7 border border-border-soft bg-navy/60
                                               font-mono text-mono-xs text-text text-right
                                               placeholder:text-text-dim/60
                                               focus:outline-none focus:border-green/60 focus:bg-navy"
                                    />
                                </label>
                            @endif
                            @if($clv !== null)
                                @php
                                    $clvCls = $clv > 0 ? 'text-green border-green/25 bg-green/[0.06]'
                                            : ($clv < 0 ? 'text-red border-red/25 bg-red/[0.05]'
                                            : 'text-text-mid border-border-soft bg-navy/60');
                                    $clvGlyph = $clv > 0 ? '▲' : ($clv < 0 ? '▼' : '·');
                                @endphp
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-r8 border font-mono text-mono-xs {{ $clvCls }}"
                                      title="Closing-line value">
                                    <span aria-hidden="true">{{ $clvGlyph }}</span>
                                    CLV {{ $clv > 0 ? '+' . $clv : $clv }}
                                </span>
                            @endif
                        </div>
                    </div>
                </article>
            @endforeach
        </section>
    @endif
</div>
