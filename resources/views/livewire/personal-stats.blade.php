@php
    use Illuminate\Support\Carbon;

    // --- Snapshot every computed once so the view reads consistent -----
    // per-render values and we don't re-invoke FlagService for repeated
    // usages inside the same template.
    $totals       = $this->totals;
    $overall      = $this->overallRate;
    $delta        = $this->delta;
    $bySport      = $this->bySport;
    $byConfidence = $this->byConfidence;
    $byWindow     = $this->byWindow;
    $byObsType    = $this->byObservationType;
    $byDayLag     = $this->byDayLag;
    $avgClv       = $this->averageCLV;
    $trend        = $this->trend;
    $streak       = $this->streak;
    $enough       = $this->hasEnoughData;

    // --- Sparkline shaping: strip to points-only + parallel labels. ----
    $sparkPoints = array_map(fn ($p) => $p['rate'], $trend);
    $sparkLabels = array_map(
        fn ($p) => $p['date'] ? Carbon::parse($p['date'])->isoFormat('MMM D') : '',
        $trend,
    );

    // --- By Confidence rows (design order). ----------------------------
    $confidenceRows = [
        ['key' => 'high',   'label' => 'High',   'tier' => 'high',   'fill' => '#00FF87', 'valueGreen' => true],
        ['key' => 'medium', 'label' => 'Medium', 'tier' => 'medium', 'fill' => '#FFB547', 'valueGreen' => false],
        ['key' => 'watch',  'label' => 'Watch',  'tier' => 'watch',  'fill' => '#6B7A99', 'valueGreen' => false],
    ];

    // --- Split-grid rows. ----------------------------------------------
    $sportRows = [
        ['label' => 'MLB', 'rate' => $bySport['MLB'] ?? null],
        ['label' => 'NBA', 'rate' => $bySport['NBA'] ?? null],
        ['label' => 'NFL', 'rate' => $bySport['NFL'] ?? null],
    ];
    // SSOT amended 2026-09-11: only 1-day and 2-day conversion windows exist.
    $windowRows = [
        ['label' => '1 day',  'rate' => $byWindow[1] ?? null],
        ['label' => '2 days', 'rate' => $byWindow[2] ?? null],
        ['label' => '3 days', 'rate' => $byWindow[3] ?? null],
    ];
    $obsRows = [
        ['label' => 'Both',      'rate' => $byObsType['both']          ?? null],
        ['label' => 'Eye test',  'rate' => $byObsType['eye_test_only'] ?? null],
        ['label' => 'Data',      'rate' => $byObsType['data_backed']   ?? null],
    ];
    $lagRows = [
        ['label' => '0 days',  'rate' => $byDayLag['0d']  ?? null],
        ['label' => '1 day',   'rate' => $byDayLag['1d']  ?? null],
        ['label' => '2+ days', 'rate' => $byDayLag['2d+'] ?? null],
    ];

    // --- Streak destructure (component handles enum + null copy). ------
    $streakType  = $streak['type']  ?? null;
    $streakCount = (int) ($streak['count'] ?? 0);
    $streakSport = $streak['sport'] ?? null;

    // --- Helper: format rate for split-grid values. --------------------
    $fmtPct = fn (?float $r) => $r === null ? '—' : number_format($r * 100, 0) . '%';
@endphp

<div>
    {{-- =============================================================
         Header block — eyebrow + accent-italic title + segmented control.
         Rendered inline (not via <x-slot name="header">) because the
         desktop layout composes its own top chrome; the page owns its
         own header row inside the main content column.
         ============================================================= --}}
    <div class="px-6 md:px-10 pt-6 md:pt-8 pb-4 md:pb-6">
        <div class="flex items-start justify-between gap-4 flex-wrap">
            <div>
                <div class="text-[10px] font-semibold tracking-[0.14em] uppercase text-[#00FF87]">
                    Performance
                </div>
                <h1 class="mt-1 text-[28px] md:text-[36px] leading-[1.05] tracking-[-0.02em] font-semibold text-[#F0F4FF]">
                    The <span class="font-['Instrument_Serif'] italic font-normal text-[#F0F4FF]">record.</span>
                </h1>
            </div>

            <div
                role="tablist"
                aria-label="Time range"
                class="inline-flex gap-0.5 p-[3px] rounded-[8px]"
                style="background: #141928; border: 1px solid rgba(255,255,255,0.05);"
            >
                @foreach ([30, 60, 90] as $option)
                    @php $isActive = $range === $option; @endphp
                    <button
                        type="button"
                        role="tab"
                        aria-selected="{{ $isActive ? 'true' : 'false' }}"
                        aria-label="Show last {{ $option }} days"
                        wire:click="setRange({{ $option }})"
                        class="px-[10px] py-[6px] rounded-[5px] text-[11px] font-semibold transition-colors
                               {{ $isActive
                                    ? 'bg-[#1E2538] text-[#F0F4FF]'
                                    : 'bg-transparent text-[#4D5568] hover:text-[#8892A4]' }}"
                    >
                        {{ $option }}d
                    </button>
                @endforeach
            </div>
        </div>
    </div>

    {{-- ============ Screen body ==================================== --}}
    <div class="px-6 md:px-10 pb-10 space-y-5">

        {{-- Row 1 (desktop 2-col): Headline card | Sparkline ---------- --}}
        <div class="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] gap-4">
            <x-stats-headline-card
                :range="$range"
                :overall="$overall"
                :delta="$delta"
                :logged="(int) $totals['logged']"
                :decided="(int) $totals['decided']"
                :pending="(int) $totals['pending']"
                :showDelta="$enough"
            />

            <x-stats-sparkline
                :points="$sparkPoints"
                :labels="$sparkLabels"
                label="Trend"
                meta="7-day rolling"
                :emptyState="! $enough"
                :emptyCopy="'Data building — ' . (int) $totals['decided'] . ' of 10 flags decided.'"
            />
        </div>

        {{-- Row 2: By Confidence table (full width) ------------------- --}}
        <section aria-label="Hit rate by confidence tier">
            <div class="mb-3">
                <div class="text-[10px] font-semibold tracking-[0.14em] uppercase text-[#4D5568]">By Confidence</div>
            </div>

            <div class="bg-[#141928] border border-white/5 rounded-xl overflow-hidden">
                @foreach ($confidenceRows as $i => $row)
                    @php
                        $rate = $byConfidence[$row['key']] ?? null;
                        $pct  = $rate === null ? 0 : max(0, min(100, $rate * 100));
                        $notLast = $i < count($confidenceRows) - 1;
                    @endphp
                    <div
                        class="grid items-center"
                        style="grid-template-columns: 90px minmax(0,1fr) 60px; gap: 12px; padding: 14px 18px;
                               {{ $notLast ? 'border-bottom: 1px solid rgba(255,255,255,0.05);' : '' }}"
                    >
                        <div class="flex items-center gap-2">
                            <x-tier-dot :tier="$row['tier']" :srLabel="false" />
                            <span class="text-[12px] font-medium text-[#F0F4FF]">{{ $row['label'] }}</span>
                        </div>

                        <div class="h-1 rounded-full overflow-hidden" style="background: #1E2538;">
                            <div
                                class="h-full rounded-full transition-all duration-500"
                                style="width: {{ number_format($pct, 2, '.', '') }}%; background: {{ $row['fill'] }};"
                            ></div>
                        </div>

                        <div class="text-right">
                            @if ($rate === null)
                                <span class="font-mono text-[14px] font-semibold text-[#4D5568]">—</span>
                            @else
                                <span
                                    class="font-mono text-[14px] font-semibold"
                                    style="color: {{ $row['valueGreen'] ? '#00FF87' : '#F0F4FF' }};"
                                >{{ number_format($rate * 100, 0) }}%</span>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Row 3 (split grid): By Sport | By Window | By Observation | By Day Lag
             2-col on mobile, 4-col from md up. ------------------------- --}}
        <section
            class="grid grid-cols-2 md:grid-cols-4"
            style="gap: 10px;"
            aria-label="Hit rate splits"
        >
            @foreach ([
                ['title' => 'By Sport',       'rows' => $sportRows,  'label' => 'By sport'],
                ['title' => 'By Window',      'rows' => $windowRows, 'label' => 'By window'],
                ['title' => 'By Observation', 'rows' => $obsRows,    'label' => 'By observation type'],
                ['title' => 'By Day Lag',     'rows' => $lagRows,    'label' => 'By day lag'],
            ] as $panel)
                <div
                    class="bg-[#141928] border border-white/5 rounded-xl"
                    style="padding: 14px;"
                    aria-label="{{ $panel['label'] }}"
                >
                    <div class="text-[10px] font-semibold tracking-[0.14em] uppercase text-[#4D5568] mb-3">
                        {{ $panel['title'] }}
                    </div>
                    <div class="flex flex-col" style="gap: 10px;">
                        @foreach ($panel['rows'] as $row)
                            @php
                                $rate = $row['rate'] ?? null;
                                $isBest = false;
                                if ($rate !== null) {
                                    $vals = array_filter(array_column($panel['rows'], 'rate'), fn ($v) => $v !== null);
                                    $isBest = ! empty($vals) && $rate === max($vals);
                                }
                            @endphp
                            <div class="flex justify-between items-baseline">
                                <span class="text-[11px] tracking-[0.04em] {{ $rate === null ? 'text-[#4D5568]' : 'text-[#8892A4]' }}">
                                    {{ $row['label'] }}
                                </span>
                                @if ($rate === null)
                                    <span class="font-mono text-[13px] font-semibold text-[#4D5568]">—</span>
                                @else
                                    <span
                                        class="font-mono text-[13px] font-semibold"
                                        style="color: {{ $isBest ? '#00FF87' : '#F0F4FF' }};"
                                    >{{ number_format($rate * 100, 0) }}%</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </section>

        {{-- Row 4 (split): Closing-line value | Streak strip ---------- --}}
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            {{-- Closing-line value card --}}
            <section
                class="flex justify-between items-center rounded-xl"
                style="padding: 16px 20px; background: rgba(0,255,135,0.04); border: 1px solid rgba(0,255,135,0.15);"
                aria-label="Average closing-line value"
            >
                <div>
                    <div class="text-[10px] font-semibold tracking-[0.14em] uppercase text-[#00FF87]">
                        Closing Line Value
                    </div>
                    <div class="text-[13px] text-[#B8C0D0] mt-1">
                        Avg delta vs closing line · {{ $range }}-day range
                    </div>
                    <div class="text-[10px] uppercase tracking-[0.08em] text-[#4D5568] mt-0.5">
                        Positive = you beat the market
                    </div>
                </div>

                <div class="text-right shrink-0">
                    @if ($avgClv === null)
                        <span class="font-mono text-[22px] font-semibold text-[#4D5568]">—</span>
                    @else
                        @php
                            $clvPositive = $avgClv >= 0;
                            $clvSign     = $clvPositive ? '+' : '';
                            $clvDisplay  = $clvSign . number_format($avgClv, 0);
                            $clvColor    = $clvPositive ? '#00FF87' : '#FF5C5C';
                        @endphp
                        <span
                            class="font-mono text-[22px] font-semibold"
                            style="color: {{ $clvColor }}; letter-spacing: -0.02em;"
                            aria-label="Average closing-line-value delta: {{ $clvDisplay }} American-odds points"
                        >{{ $clvDisplay }}</span>
                    @endif
                </div>
            </section>

            {{-- Streak strip --}}
            <x-stats-streak-strip
                :count="$streakCount"
                :type="$streakType"
                :sport="$streakSport"
            />
        </div>
    </div>
</div>
